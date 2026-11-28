<?php

declare(strict_types=1);

namespace LombokClarion\Console\BuiltIn;

use LombokClarion\Console\Command;

/**
 * Generates a cryptographically random APP_KEY and writes it into the
 * project-root .env. This is the Windows-friendly replacement for the
 * guard's `openssl rand -hex 32` instruction: openssl is NOT on PATH in a
 * default Windows shell, and it was the only documented way to satisfy the
 * #44 production guard — which made "fresh clone, run the dev server"
 * impossible without tooling the user may not have.
 *
 *   lombokclarion key:generate            write APP_KEY to .env (refuses to overwrite)
 *   lombokclarion key:generate --force    replace an existing APP_KEY
 *   lombokclarion key:generate --show     generate and print (for pipelining
 *                                         into a real env var / secret manager;
 *                                         nothing is written)
 *
 * The key is 64 hex chars (32 random bytes) — comfortably above the guard's
 * 32-char minimum and free of shell-hostile characters.
 *
 * Two deliberate behaviours:
 *  - If .env does not exist, it is CREATED with APP_ENV=local and the key.
 *    A bare `key:generate` must leave a fresh clone able to boot a local dev
 *    server — that is the whole point of the command. Deployments set
 *    APP_ENV=production themselves (real env var / secret manager), and the
 *    guard still checks the key there.
 *  - An existing APP_KEY is never silently replaced without --force, and an
 *    overwrite says what it invalidates: every HMAC signed with the old key
 *    (auth tokens, CSRF) stops verifying. That is the correct outcome when
 *    rotating a leaked key, and a catastrophe when done by accident.
 *
 * The generated secret is NOT echoed back by default: terminal scrollback
 * and CI logs outlive sessions. Use --show when it is genuinely needed.
 */
final class KeyGenerateCommand implements Command
{
    public function __construct(
        private readonly string $envFilePath,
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
        return 'key:generate';
    }

    public function run(array $arguments): int
    {
        $show = false;
        $force = false;

        foreach ($arguments as $argument) {
            switch ($argument) {
                case '--show':
                    $show = true;
                    break;
                case '--force':
                    $force = true;
                    break;
                default:
                    fwrite($this->err(), "Unknown argument \"$argument\". Usage: key:generate [--show] [--force]\n");
                    return 1;
            }
        }

        try {
            $key = bin2hex(random_bytes(32));
        } catch (\Random\RandomException $e) {
            fwrite($this->err(), "Entropy source unavailable: {$e->getMessage()}\n");
            return 1;
        }

        if ($show) {
            fwrite($this->out(), $key . PHP_EOL);
            return 0;
        }

        $env = is_file($this->envFilePath) ? (file_get_contents($this->envFilePath) ?: '') : '';
        $existing = $this->envValue($env, 'APP_KEY');

        if ($existing !== null && !$force) {
            fwrite($this->err(), "APP_KEY already exists in {$this->envFilePath} — refusing to overwrite.\n");
            fwrite($this->err(), "Rotate deliberately with --force: every token/CSRF HMAC signed with the old key stops verifying.\n");
            return 1;
        }

        if ($existing !== null) {
            fwrite($this->err(), "WARNING: overwriting APP_KEY invalidates every auth token and CSRF HMAC signed with the old key.\n");
        }

        $env = $this->writeValue($env, 'APP_KEY', $key);
        // A created-from-scratch .env must leave the machine bootable in a
        // local context; a deployment replaces APP_ENV itself. An existing
        // APP_ENV line is left exactly as its author wrote it.
        if ($this->envValue($env, 'APP_ENV') === null) {
            $env = $this->writeValue($env, 'APP_ENV', 'local');
        }

        if (@file_put_contents($this->envFilePath, $env) === false) {
            fwrite($this->err(), "Could not write {$this->envFilePath} — check filesystem permissions.\n");
            return 1;
        }

        // Best effort only: file ownership on Windows ignores this call and
        // a shared dev checkout should stay group-readable.
        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($this->envFilePath, 0600);
        }

        fwrite($this->out(), "APP_KEY written to {$this->envFilePath} (64 hex chars).\n");
        if ($existing !== null) {
            fwrite($this->out(), "Old key was replaced. Restart any running dev server so it picks up the new key.\n");
        }
        fwrite($this->out(), "Next: php bin/lombokclarion doctor\n");
        return 0;
    }

    /**
     * @return string|null the current value, or null when the key is absent
     *         (a bare `APP_KEY=` counts as absent: it carries no secret)
     */
    private function envValue(string $env, string $name): ?string
    {
        if (preg_match('/^' . preg_quote($name, '/') . '=(.*)$/m', $env, $m) === 1) {
            $value = trim($m[1], "\"' \t");
            return $value === '' ? null : $value;
        }

        return null;
    }

    private function writeValue(string $env, string $name, string $value): string
    {
        $line = $name . '=' . $value;

        if (preg_match('/^' . preg_quote($name, '/') . '=.*$/m', $env) === 1) {
            return (string) preg_replace('/^' . preg_quote($name, '/') . '=.*$/m', $line, $env);
        }

        $env = rtrim($env);
        return $env === '' ? $line . "\n" : $env . "\n" . $line . "\n";
    }
}
