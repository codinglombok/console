<?php

declare(strict_types=1);

namespace LombokClarion\Console\BuiltIn;

use LombokClarion\Console\Command;
use LombokClarion\Persistence\EnvConnection;

/**
 * `lombokclarion serve` — the zero-flag cross-platform dev server
 * (finding D4).
 *
 * The documented alternative was one bash-flavoured line:
 *
 *   APP_ENV=local APP_KEY=$(openssl rand -hex 32) php -S localhost:8000 -t public
 *
 * Three Windows/Laragon traps in a single line: inline `VAR=x cmd` is bash
 * syntax (fails in CMD and PowerShell), `$(...)` is bash too, and a forgotten
 * or reversed `-t public` starts a server whose every route 404s. This
 * command replaces the line with one invocation that works identically in
 * bash, CMD and PowerShell; `key:generate` + `.env` already cover the env
 * part, so `serve` needs no inline env at all.
 *
 * Implementation is deliberately thin: proc_open PHP_BINARY -S host:port
 * -t public bin/serve-router.php, stdio inherited so request logs stream to
 * the terminal. The router script returns false for real files under
 * public/ (php -S streams them itself) and hands everything else to the
 * front controller — the standard `php -S` pattern.
 *
 * DEV ONLY, and it says so in its banner: `php -S` is single-threaded, has
 * no TLS, and no real web server hardening. Production stays nginx+FPM /
 * Docker / serverless (docs/DEPLOYMENT.md).
 *
 *   lombokclarion serve
 *   lombokclarion serve --host=127.0.0.1 --port=8080
 */
final class ServeCommand implements Command
{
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
        return 'serve';
    }

    public function run(array $arguments): int
    {
        $out = $this->out();
        $err = $this->err();
        $host = '127.0.0.1';
        $port = 8080;

        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '--host=')) {
                $host = trim(substr($argument, strlen('--host=')));

                if ($host === '') {
                    fwrite($err, "--host= requires a hostname, e.g. --host=127.0.0.1\n");
                    return 1;
                }

                continue;
            }

            if (str_starts_with($argument, '--port=')) {
                $raw = substr($argument, strlen('--port='));

                if (preg_match('/^[0-9]{1,5}$/', $raw) !== 1 || (int) $raw < 1 || (int) $raw > 65535) {
                    fwrite($err, sprintf("--port= requires a number between 1 and 65535, got \"%s\".\n", $raw));
                    return 1;
                }

                $port = (int) $raw;
                continue;
            }

            fwrite($err, sprintf(
                "Unknown argument \"%s\". Usage: serve [--host=HOST] [--port=PORT]\n",
                $argument
            ));
            return 1;
        }

        $docroot = $this->rootDir . '/public';
        $router = $this->rootDir . '/bin/serve-router.php';

        if (!is_file($docroot . '/index.php')) {
            fwrite($err, "public/index.php not found at $docroot — run this from a LombokClarion project root.\n");
            return 1;
        }

        if (!is_file($router)) {
            fwrite($err, "Router script missing: $router — re-install or restore bin/serve-router.php.\n");
            return 1;
        }

        // Pre-flight: name the classic first-run failures BEFORE the server
        // starts, so the operator sees the fix in the same screen as the
        // symptom (finding D6 — chain the next step, every time).
        $env = getenv('APP_ENV');
        if ($env === false || $env === '') {
            fwrite($err, "[warn] APP_ENV is unset — HTTP requests will be refused on purpose (#44 guard).\n       Fix: php bin/lombokclarion key:generate   (creates a local .env)\n");
        } elseif (in_array((string) getenv('APP_KEY'), ['', 'change-me-to-a-random-32-byte-secret', 'dev-secret-change-me'], true)) {
            fwrite($err, "[warn] APP_KEY is a placeholder — deploy will refuse it.\n       Fix: php bin/lombokclarion key:generate\n");
        }

        if (EnvConnection::driverFrom(EnvConnection::environment()) === 'sqlite'
            && !is_file($this->rootDir . '/storage/database.sqlite')
        ) {
            fwrite($err, "[warn] storage/database.sqlite does not exist yet — pages will 500 on DB access.\n       Fix: php bin/lombokclarion migrate   (then optionally: seed for demo data)\n");
        }

        // Local dev server is intentionally plain HTTP on loopback/LAN —
        // production TLS terminates at nginx/FPM/serverless edge (docs/DEPLOYMENT.md).
        $url = sprintf('http://%s:%d', $host, $port); // NOSONAR php:S5332

        fwrite($out, "\n  LombokClarion dev server\n  URL:     $url\n  Docroot: $docroot\n");
        fwrite($out, "  DEV ONLY — single-threaded php -S. Production: nginx/FPM, Docker or serverless (docs/DEPLOYMENT.md).\n  Press Ctrl-C to stop.\n\n");

        // stdio inherited: request logs stream straight to this terminal, and
        // Ctrl-C propagates to the child on every supported platform.
        $process = proc_open(
            [PHP_BINARY, '-S', sprintf('%s:%d', $host, $port), '-t', $docroot, $router],
            [0 => STDIN, 1 => STDOUT, 2 => STDERR],
            $pipes,
            $this->rootDir
        );

        if (!is_resource($process)) {
            fwrite($err, "Could not start the dev server (proc_open failed). Check that PHP has process-spawn permissions.\n");
            return 1;
        }

        while (true) {
            $status = proc_get_status($process);

            if (!$status['running']) {
                proc_close($process);

                // php -S exits immediately when the port is taken — turn that
                // into the one hint that matters instead of a silent prompt.
                fwrite($err, sprintf(
                    "Dev server exited (code %d). A common cause: port %d is already in use — try --port=%d.\n",
                    $status['exitcode'],
                    $port,
                    $port + 1
                ));

                return $status['exitcode'] === 0 ? 0 : 1;
            }

            usleep(250_000);
        }
    }
}
