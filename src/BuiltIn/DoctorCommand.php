<?php

declare(strict_types=1);

namespace LombokClarion\Console\BuiltIn;

use LombokClarion\Console\Command;
use LombokClarion\Persistence\EnvConnection;
use LombokClarion\Security\InMemoryRateLimitStore;
use LombokClarion\View\AssetManifest;
use PDO;
use Throwable;

/**
 * `lombokclarion doctor` — the first-responder for "my dev server 500s".
 *
 * The #44 production guard is fail-safe by design: an UNSET APP_ENV counts
 * as production, and a missing/default APP_KEY refuses to boot. When a fresh
 * clone hits that guard over HTTP, the exception message lands in
 * storage/logs — invisible to someone staring at a generic 500 page in a
 * browser. A CLI checklist that names every failure and its fix closes that
 * gap WITHOUT moving any detail onto the HTTP error page (the page must stay
 * leak-free in production; this command runs on the operator's terminal,
 * where paths and env state are not secrets).
 *
 * Checks (each names its fix inline):
 *  - PHP version and the extensions the ACTIVE DRIVER actually loads — the
 *    pdo_* requirement follows DB_DRIVER (finding D7: pdo_mysql used to be
 *    never checked while pdo_sqlite was demanded even for a MySQL setup)
 *  - .env presence (the file bootstrap/env.php loads — without it, only the
 *    process environment configures the app)
 *  - APP_ENV / APP_KEY, judged against the SAME rules as
 *    ServiceFactories::appKey() so doctor's verdict and the runtime guard's
 *    verdict can never disagree. The key value is NEVER printed — pass/fail
 *    only.
 *  - SQLite database file: exists + writable (created by `migrate`)
 *  - Server drivers: TWO LIVE PROBES with a 3-second timeout (finding D7):
 *    (a) the SERVER answers (DSN without dbname — failure = server down /
 *        host wrong), (b) the DATABASE exists and the credentials match
 *        (DSN with dbname — failure = CREATE DATABASE / wrong password).
 *        Both wrapped in try/catch — doctor never crashes mid-run, and it
 *        runs with the DB fully down because boot binds PDO lazily
 *        (finding D18).
 *  - storage/ + storage/logs writable (logs die silently otherwise)
 *  - compiled artifacts from `optimize` (their absence is a WARN, not a
 *    FAIL: the dev container boots fine without them)
 *
 * `doctor --deep` adds the staleness class of checks (findings D9/D13):
 *  - the live route table fingerprint vs storage/routes.compiled.php —
 *    a mismatch means every request 500s on the stale-index guard;
 *  - asset manifest vs resource mtimes — stale hashed assets load OLD css/js
 *    with no error anywhere;
 *  - (the third D9 item, the sub-directory check, runs per-request in
 *    DevInstallGuard — a CLI process has no REQUEST_URI to judge.)
 *
 * Exit code 0 when nothing FAILED — warnings are advisory. Suitable for CI
 * smoke jobs that want to assert a deploy environment is coherent.
 */
final class DoctorCommand implements Command
{
    /** Extensions the framework code paths load regardless of driver. */
    private const REQUIRED_EXTENSIONS = [
        'openssl', 'mbstring', 'fileinfo', 'tokenizer', 'dom', 'json',
    ];

    /** Same family appKey()/debugEnabled() accept as non-production. */
    private const LOCAL_ENVS = ['local', 'dev', 'development', 'testing'];

    public function __construct(
        private readonly string $rootDir,
        /** @var resource|null */
        private readonly mixed $stdout = null,
        /** @var resource|null */
        private readonly mixed $stderr = null,
        /** Returns the live route-table fingerprint; null = unavailable (e.g. container cannot build routes). */
        private readonly ?\Closure $routeFingerprint = null,
        /** Directories whose source mtimes decide asset-manifest staleness. */
        private readonly ?array $assetSourceDirs = null,
        /** Returns the bound RateLimitStore; null = unavailable. Powers the LK-B02 warning. */
        private readonly ?\Closure $rateLimitStoreProbe = null,
        /** Overrides how rootDir/.env reaches the process environment; null = resolve bootstrap/env.php at run() time. */
        private readonly ?\Closure $envLoader = null,
    ) {
    }

    private function out(): mixed
    {
        return $this->stdout ?? STDOUT;
    }

    private function err(): mixed
    {
        return $this->stderr ?? STDERR;
    }

    /**
     * bootstrap/env.php — the same .env loader autoload.php runs at boot.
     * First the diagnosed root's own copy (the app being checked owns the
     * semantics), then the monorepo's (tests and audit jobs build temp app
     * roots that have a .env but no bootstrap/). Neither present = split
     * package without a bootstrap/ — process environment only, which is the
     * behaviour doctor had before this mirror existed.
     */
    private function defaultEnvLoader(): ?\Closure
    {
        foreach ([$this->rootDir . '/bootstrap/env.php', dirname(__DIR__, 4) . '/bootstrap/env.php'] as $candidate) {
            if (is_file($candidate)) {
                return require $candidate;
            }
        }

        return null;
    }

    public static function signature(): string
    {
        return 'doctor';
    }

    public function run(array $arguments): int
    {
        $out = $this->out();
        $err = $this->err();

        $deep = false;
        foreach ($arguments as $argument) {
            if ($argument === '--deep') {
                $deep = true;
                continue;
            }

            fwrite($err, "Usage: doctor [--deep]\n");
            return 1;
        }

        // doctor judges APP_ENV/APP_KEY/DB_* "against the SAME rules as the
        // runtime guard" (#44) — but the guard always runs AFTER autoload.php
        // has loaded the project .env into the process environment. A doctor
        // pointed at a root other than the boot cwd (CI job, deploy-box check,
        // tests that build a temp app root) therefore ignored .env entirely
        // and reported verdicts the real boot would never reach. Mirror the
        // boot here: the same loader, the same "the real environment always
        // wins" semantics (bootstrap/env.php) — an exported secret still
        // beats the file, and a missing .env stays a normal state.
        $envLoader = $this->envLoader ?? $this->defaultEnvLoader();
        if ($envLoader !== null) {
            $envLoader($this->rootDir . '/.env');
        }

        $failures = 0;

        // ── PHP ──────────────────────────────────────────────────────────
        $phpOk = version_compare(PHP_VERSION, '8.3.0', '>=');
        $this->verdict(
            $phpOk,
            sprintf('PHP %s (framework requires >= 8.3)', PHP_VERSION),
            $phpOk ? null : 'Upgrade PHP (Laragon: Menu > PHP > Version > Add).',
        ) === 'FAIL' ? $failures++ : null;

        foreach (self::REQUIRED_EXTENSIONS as $extension) {
            $this->verdict(extension_loaded($extension), "extension $extension", null);
        }

        // Password hashing — finding LK-B05: the check must match what
        // Argon2idPasswordHasher ACTUALLY requires, which is the
        // PASSWORD_ARGON2ID constant. The sodium extension alone does NOT
        // provide it (sodium ships its own pwhash API; PHP's PASSWORD_*
        // constants come from libargon2), so the old
        // `|| extension_loaded('sodium')` let a sodium-but-no-libargon2
        // build pass doctor and still die mid-pipeline — `migrate` already
        // ran, `seed` then throws. WARN, not FAIL: the web app boots and
        // serves without it; only password hashing throws.
        $this->verdict(
            defined('PASSWORD_ARGON2ID'),
            defined('PASSWORD_ARGON2ID')
                ? 'Argon2id password hashing (PASSWORD_ARGON2ID available)'
                : 'Argon2id password hashing (PASSWORD_ARGON2ID NOT defined in this PHP build)',
            'Without it `user:create` and any seeder that hashes a password throw after `migrate` already ran — a half-run pipeline. Fix the PHP build: pick a build with libargon2 (Laragon: Menu > PHP > Version), or enable ext sodium AND a build where PASSWORD_ARGON2ID exists. Verify: php bin/lombokclarion doctor',
            warnOnly: true,
        );

        // ── .env ─────────────────────────────────────────────────────────
        $envPath = $this->rootDir . '/.env';
        $examplePath = $this->rootDir . '/.env.example';
        $hasEnv = is_file($envPath);

        $this->verdict(
            $hasEnv || is_file($examplePath),
            $hasEnv
                ? ".env present ($envPath)"
                : (is_file($examplePath)
                    ? '.env absent (the process environment configures the app; .env.example is available to copy)'
                    : '.env missing (no .env.example to copy either)'),
            $hasEnv ? null : 'Run `php bin/lombokclarion key:generate` (creates a bootable .env) or copy .env.example to .env.',
        ) === 'FAIL' ? $failures++ : null;

        // ── APP_ENV / APP_KEY — same verdicts as the runtime guard ───────
        $env = getenv('APP_ENV') ?: '';
        $isLocal = in_array($env, self::LOCAL_ENVS, true);
        $key = getenv('APP_KEY') ?: '';

        if ($env === '') {
            $this->verdict(
                false,
                'APP_ENV is UNSET — the guard treats this as production (fail-safe, by design)',
                'Set APP_ENV=local in .env for development, or APP_ENV=production + a real APP_KEY for deploy.',
            ) === 'FAIL' ? $failures++ : null;
        } else {
            $this->verdict(true, "APP_ENV=$env", null);
        }

        $keyBroken = $key === ''
            || $key === 'dev-secret-change-me'
            || str_starts_with($key, 'change-me')
            || strlen($key) < 32;

        if (!$keyBroken) {
            $this->verdict(true, 'APP_KEY is set and passes the #44 guard (value not printed)', null);
        } elseif ($isLocal && $key !== '') {
            $this->verdict(
                true,
                'APP_KEY is a placeholder — booting works locally, but deploy will refuse it',
                'Run `php bin/lombokclarion key:generate` before deploying.',
            );
        } else {
            $this->verdict(
                false,
                'APP_KEY missing, repo-default, or shorter than 32 chars '
                . ($env === '' ? 'while APP_ENV is unset (= production)' : "while APP_ENV=$env"),
                'Run `php bin/lombokclarion key:generate` or set a real APP_KEY via the environment/secret manager.',
            ) === 'FAIL' ? $failures++ : null;
        }

        // ── database ─────────────────────────────────────────────────────
        $dbEnv = EnvConnection::environment();
        $driver = EnvConnection::driverFrom($dbEnv);

        // The pdo_* extension follows the ACTIVE driver — one mapping shared
        // with boot, so doctor and runtime can never disagree (finding D7).
        if ($driver !== '' && $driver !== 'sqlite' && !EnvConnection::isServerDriver($driver)) {
            $this->verdict(
                false,
                "DB_DRIVER=$driver is not supported",
                'Supported values: sqlite (default), mysql, mariadb, pgsql. Fix .env, then re-run doctor.',
            ) === 'FAIL' ? $failures++ : null;
        } else {
            $extension = EnvConnection::requiredExtension($driver);
            $this->verdict(
                extension_loaded($extension),
                "extension $extension (required by DB_DRIVER=" . ($driver === '' ? 'sqlite' : $driver) . ')',
                'Enable it in php.ini (Laragon: Menu > PHP > php.ini), then restart PHP.',
            ) === 'FAIL' ? $failures++ : null;

            if ($driver === 'sqlite') {
                $this->verdict(
                    extension_loaded('sqlite3'),
                    'extension sqlite3',
                    null,
                );
            }
        }

        if ($driver === 'sqlite' || $driver === '') {
            $dbPath = getenv('DB_PATH') ?: ($this->rootDir . '/storage/database.sqlite');

            $this->verdict(
                is_file($dbPath),
                "database file exists: $dbPath",
                'Run `php bin/lombokclarion migrate` to create it.',
            ) === 'FAIL' ? $failures++ : null;

            $this->verdict(
                !is_file($dbPath) || is_writable($dbPath),
                "database file writable: $dbPath",
                'Check filesystem permissions on the storage directory.',
            ) === 'FAIL' ? $failures++ : null;
        } elseif (EnvConnection::isServerDriver($driver)) {
            $failures += $this->probeServerDriver($driver, $dbEnv);
        }

        // ── writable storage ─────────────────────────────────────────────
        foreach (['storage', 'storage/logs'] as $relative) {
            $dir = $this->rootDir . '/' . $relative;
            $this->verdict(
                is_dir($dir) && is_writable($dir),
                "writable directory: $relative",
                'Create it (mkdir -p storage/logs) and grant write access — without it the logger cannot record the crash you are diagnosing.',
            ) === 'FAIL' ? $failures++ : null;
        }

        // ── compiled artifacts (WARN only — dev container boots without) ─
        foreach (['services.compiled.php', 'config.compiled.php', 'routes.compiled.php'] as $artifact) {
            $this->verdict(
                is_file($this->rootDir . '/storage/' . $artifact),
                "compiled artifact: storage/$artifact",
                'Run `php bin/lombokclarion optimize`.',
                warnOnly: true,
            ) === 'FAIL' ? $failures++ : null;
        }

        // ── --deep: staleness class of checks (findings D9 / D13) ───────
        if ($deep) {
            $failures += $this->deepChecks();
        }

        // ── summary ──────────────────────────────────────────────────────
        if ($failures > 0) {
            fwrite($err, "\ndoctor: $failures check(s) FAILED — fix the [FAIL] items above, then re-run.\n");
            return 1;
        }

        fwrite($out, "\ndoctor: all checks passed.\n");
        return 0;
    }

    /**
     * Two live probes for mysql / mariadb / pgsql, three seconds each, both
     * try/catch-wrapped: doctor is the tool you reach for WHEN the database
     * is down, so it must survive exactly that state (findings D7, D18).
     *
     * @return int number of FAILs raised
     */
    private function probeServerDriver(string $driver, array $dbEnv): int
    {
        $conn = EnvConnection::forDriver($driver, $dbEnv);
        $failures = 0;

        $attempt = static function (string $dsn) use ($conn): void {
            $pdo = new PDO($dsn, $conn->username, $conn->password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 3,
            ]);
            $pdo->closeCursor();
        };

        // Probe (a): server reachable? DSN WITHOUT the database name — a
        // failure here means the server is down or DB_HOST/DB_PORT is wrong,
        // and the fix is different from (b)'s.
        $serverDsn = $conn->serverDsn();
        if ($serverDsn !== $conn->dsn) {
            try {
                $attempt($serverDsn);
                fwrite($this->out(), "[OK]   database server answers ($driver, no dbname — server-level probe)\n");
            } catch (Throwable $e) {
                fwrite($this->out(), "[FAIL] database server not reachable ($driver): {$e->getMessage()}\n");
                fwrite($this->out(), "       -> Start the server (Laragon: tray menu > Start All) and check DB_HOST/DB_PORT in .env.\n");
                $failures++;
            }
        }

        // Probe (b): database + credentials? Full DSN — a failure here with
        // (a) passing means CREATE DATABASE or wrong DB_USERNAME/DB_PASSWORD.
        try {
            $attempt($conn->dsn);
            fwrite($this->out(), "[OK]   database exists and credentials match (DB_DATABASE accepted)\n");
        } catch (Throwable $e) {
            fwrite($this->out(), "[FAIL] database/credentials check failed ($driver): {$e->getMessage()}\n");
            fwrite($this->out(), "       -> Create the database once: CREATE DATABASE <name> CHARACTER SET utf8mb4; then check DB_DATABASE/DB_USERNAME/DB_PASSWORD in .env.\n");
            $failures++;
        }

        return $failures;
    }

    /**
     * `--deep` staleness checks: compiled route index vs the live table,
     * and asset manifest vs resource mtimes (findings D9, D13).
     *
     * @return int number of FAILs raised
     */
    private function deepChecks(): int
    {
        $failures = 0;

        // Route fingerprint: the compiled index refuses a stale table at
        // runtime with a loud boot error — which is a 500 on EVERY request.
        // Naming it here turns "every page 500s" into "re-run optimize".
        $compiledPath = $this->rootDir . '/storage/routes.compiled.php';
        if (!is_file($compiledPath)) {
            fwrite($this->out(), "[SKIP] route fingerprint — storage/routes.compiled.php absent (dev boot matches live; run `optimize` before deploying)\n");
        } elseif ($this->routeFingerprint === null) {
            fwrite($this->out(), "[SKIP] route fingerprint — live route table unavailable in this context\n");
        } else {
            try {
                $live = ($this->routeFingerprint)();
                /** @var array{fingerprint?: string} $compiled */
                $compiled = require $compiledPath;
                $this->verdict(
                    ($compiled['fingerprint'] ?? null) === $live,
                    'route fingerprint: storage/routes.compiled.php matches the live route table',
                    'Routes changed since the last `php bin/lombokclarion optimize` — re-run it (every request would 500 on the stale-index guard).',
                ) === 'FAIL' ? $failures++ : null;
            } catch (Throwable $e) {
                fwrite($this->out(), "[SKIP] route fingerprint — could not compare: {$e->getMessage()}\n");
            }
        }

        // Asset freshness: hashed assets are content-addressed, so a stale
        // manifest does not error — pages just silently load OLD css/js, and
        // developers spend the difference fighting browser caches (finding
        // D9.2/D13). mtime compare, same heuristic OptimizeCommand's
        // publisher uses to decide a rehash.
        $manifestPath = $this->rootDir . '/storage/assets.manifest.php';
        if (is_file($manifestPath)) {
            $stale = AssetManifest::isManifestStale($manifestPath, $this->assetSourceDirs ?? [$this->rootDir . '/resources']);
            $this->verdict(
                !$stale,
                $stale
                    ? 'asset manifest is STALE — a file under resources/ is newer than storage/assets.manifest.php'
                    : 'asset manifest is fresh (storage/assets.manifest.php newer than resources/)',
                'Edited css/js without re-running `php bin/lombokclarion optimize` — pages are loading the OLD hashed assets. Run `optimize`.',
                warnOnly: true,
            );
        } else {
            fwrite($this->out(), "[SKIP] asset freshness — storage/assets.manifest.php absent (dev fallback serves unhashed; run `optimize` before deploying)\n");
        }

        // Rate-limit reality check (finding LK-B02): the in-memory store
        // resets on EVERY request when the container is rebuilt per request
        // (FPM / php -S / cgi) — the limiter looks wired and is a silent
        // no-op. Verifying the same factory the app resolves keeps doctor's
        // verdict and the runtime's behaviour from disagreeing.
        if ($this->rateLimitStoreProbe === null) {
            fwrite($this->out(), "[SKIP] rate-limit store — container unavailable in this context\n");
        } else {
            try {
                $store = ($this->rateLimitStoreProbe)();
                $memoryBacked = $store instanceof InMemoryRateLimitStore;
                $longRunningRuntime = in_array(PHP_SAPI, ['swoole', 'roadrunner', 'workerman', 'frankenphp'], true);
                $this->verdict(
                    !$memoryBacked || $longRunningRuntime,
                    $memoryBacked
                        ? 'rate-limit store: IN-MEMORY — on FPM / php -S it resets EVERY request, so limits and lockouts are silently ineffective (LK-B02)'
                        : 'rate-limit store: DB-backed (rate_limit_buckets) — counters survive across requests',
                    $memoryBacked
                        ? 'Run `php bin/lombokclarion migrate` to create rate_limit_buckets, or serve the app on a long-running runtime (Swoole/Roadrunner).'
                        : null,
                    warnOnly: true,
                );
            } catch (Throwable $e) {
                fwrite($this->out(), "[SKIP] rate-limit store — could not probe: {$e->getMessage()}\n");
            }
        }

        return $failures;
    }

    /**
     * Prints one verdict line and returns its severity.
     *
     * @return 'OK'|'WARN'|'FAIL'
     */
    private function verdict(bool $pass, string $subject, ?string $fix, bool $warnOnly = false): string
    {
        $out = $this->out();

        if ($pass) {
            fwrite($out, "[OK]   $subject\n");
            // A passing check can still carry an advisory (placeholder key in
            // a local env boots fine — the hint is the whole point of the
            // line). Callers pass null when a pass means exactly what it says
            // (finding D18.4: "[OK] extension openssl" used to be followed by
            // "-> Enable it in php.ini", a contradiction that read like a bug).
            if ($fix !== null) {
                fwrite($out, "       -> $fix\n");
            }
            return 'OK';
        }

        if ($warnOnly) {
            fwrite($out, "[WARN] $subject\n" . ($fix !== null ? "       -> $fix\n" : ''));
            return 'WARN';
        }

        fwrite($out, "[FAIL] $subject\n" . ($fix !== null ? "       -> $fix\n" : ''));
        return 'FAIL';
    }
}
