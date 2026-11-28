<?php

declare(strict_types=1);

namespace LombokClarion\Console\BuiltIn;

use LombokClarion\Console\Command;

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
 *  - PHP version and the extensions the framework actually loads
 *  - .env presence (the file bootstrap/env.php loads — without it, only the
 *    process environment configures the app)
 *  - APP_ENV / APP_KEY, judged against the SAME rules as
 *    ServiceFactories::appKey() so doctor's verdict and the runtime guard's
 *    verdict can never disagree. The key value is NEVER printed — pass/fail
 *    only.
 *  - SQLite database file: exists + writable (created by `migrate`)
 *  - storage/ + storage/logs writable (logs die silently otherwise)
 *  - compiled artifacts from `optimize` (their absence is a WARN, not a
 *    FAIL: the dev container boots fine without them)
 *
 * Exit code 0 when nothing FAILED — warnings are advisory. Suitable for CI
 * smoke jobs that want to assert a deploy environment is coherent.
 */
final class DoctorCommand implements Command
{
    /** Extensions the framework code paths load unconditionally. */
    private const REQUIRED_EXTENSIONS = [
        'pdo_sqlite', 'sqlite3', 'openssl', 'mbstring', 'fileinfo', 'tokenizer', 'dom', 'json',
    ];

    /** Same family appKey()/debugEnabled() accept as non-production. */
    private const LOCAL_ENVS = ['local', 'dev', 'development', 'testing'];

    public function __construct(
        private readonly string $rootDir,
        /** @var resource|null */
        private readonly mixed $stdout = null,
        /** @var resource|null */
        private readonly mixed $stderr = null,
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

    public static function signature(): string
    {
        return 'doctor';
    }

    public function run(array $arguments): int
    {
        $out = $this->out();
        $err = $this->err();

        if ($arguments !== []) {
            fwrite($err, "Usage: doctor\n");
            return 1;
        }

        $failures = 0;

        // ── PHP ──────────────────────────────────────────────────────────
        $this->verdict(
            version_compare(PHP_VERSION, '8.3.0', '>='),
            sprintf('PHP %s (framework requires >= 8.3)', PHP_VERSION),
            'Upgrade PHP (Laragon: Menu > PHP > Version > Add).',
        ) === 'FAIL' ? $failures++ : null;

        foreach (self::REQUIRED_EXTENSIONS as $extension) {
            $this->verdict(
                extension_loaded($extension),
                "extension $extension",
                'Enable it in php.ini (Laragon: Menu > PHP > php.ini), then restart PHP.',
            ) === 'FAIL' ? $failures++ : null;
        }

        // Password hashing: libargon2 ships inside most PHP 8.x builds; the
        // sodium extension is also checked because some static builds route
        // Argon2id support through it. WARN, not FAIL: the web app boots and
        // serves without it — only argon2id-based account creation/login
        // hashing throws (verified: the full test suite skips exactly these
        // paths on a build without libargon2).
        $this->verdict(
            defined('PASSWORD_ARGON2ID') || extension_loaded('sodium'),
            'Argon2id password hashing (libargon2/sodium)',
            'Without it `lombokclarion user:create` throws SecurityException. Enable ext sodium or a PHP build with libargon2.',
            warnOnly: true,
        );

        // ── .env ─────────────────────────────────────────────────────────
        $envPath = $this->rootDir . '/.env';
        $examplePath = $this->rootDir . '/.env.example';
        $hasEnv = is_file($envPath);

        $this->verdict(
            $hasEnv || is_file($examplePath),
            $hasEnv ? ".env present ($envPath)" : '.env missing (no .env.example to copy either)',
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
        $driver = strtolower((string) (getenv('DB_DRIVER') ?: 'sqlite'));
        $dbPath = getenv('DB_PATH') ?: ($this->rootDir . '/storage/database.sqlite');

        if ($driver === 'sqlite') {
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
        } else {
            $this->verdict(true, "DB_DRIVER=$driver (external DSN — connectivity not probed)", null);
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

        // ── summary ──────────────────────────────────────────────────────
        if ($failures > 0) {
            fwrite($err, "\ndoctor: $failures check(s) FAILED — fix the [FAIL] items above, then re-run.\n");
            return 1;
        }

        fwrite($out, "\ndoctor: all checks passed.\n");
        return 0;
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
            // a local env boots fine — the hint is the whole point of the line).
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
