<?php

declare(strict_types=1);

namespace LombokClarion\Console\BuiltIn;

use LombokClarion\Console\Command;
use LombokClarion\Persistence\ConnectionManager;
use LombokClarion\Persistence\Factory;
use LombokClarion\Persistence\SeedContext;
use LombokClarion\Persistence\SeederRunner;

/**
 * Runs the seeder manifest against a connection.
 *
 *   lombokclarion seed
 *   lombokclarion seed --connection=reporting
 *   lombokclarion seed --seed=12345                 # reproduce a prior run
 *   lombokclarion seed --only=DemoWidgetsSeeder
 *   lombokclarion seed --only=DemoWidgetsSeeder --force
 *
 * Pending-only by default (see SeederRunner's docblock for why seeders are
 * tracked at all), so this is safe to put in a deploy pipeline next to
 * `migrate`.
 *
 * --force REQUIRES --only, and that is deliberate. Re-running a seeder
 * duplicates its rows unless the seeder itself is idempotent, and nothing in
 * the type system can promise that it is. Requiring the name makes the
 * operator state which duplication they are choosing; a bare `seed --force`
 * that re-ran the whole manifest would make the destructive case the shortest
 * thing to type.
 *
 * --seed=N sets the Factory seed for this run and is echoed back on every run
 * whether or not it was passed, because a run whose seed was not printed
 * cannot be reproduced. Like MigrateCommand this takes the ConnectionManager
 * rather than a pre-built runner, so --connection= is still free to choose at
 * run() time.
 */
final class SeedCommand implements Command
{
    /**
     * @param list<class-string<\LombokClarion\Persistence\Seeder>> $manifest
     * @param array<class-string<\LombokClarion\Persistence\Seeder>, callable> $factories
     *
     * $factories (finding LK-D12, same shape as MigrateCommand's): the
     * LK-B03 factory map existed on SeederRunner since round 2 but nothing
     * passed it from the CLI. Wire it in bootstrap/console.php:
     *
     *   new SeedCommand($connections, require bootstrap/seeders.php, 1, factories: [
     *       InitialUsersSeeder::class => fn () => new InitialUsersSeeder($hasher),
     *   ]);
     */
    public function __construct(
        private readonly ConnectionManager $connections,
        private readonly array $manifest,
        private readonly int $defaultSeed = 1,
        private readonly array $factories = [],
    ) {
    }

    public static function signature(): string
    {
        return 'seed';
    }

    public function run(array $arguments): int
    {
        // Finding D15: `seed --help` names every registered seeder and what
        // it writes — the manifest lives in bootstrap/seeders.php, and until
        // now nothing told a new developer it existed or that a plain `seed`
        // is deterministic (defaultSeed). Needs no DB connection.
        if (in_array('--help', $arguments, true)) {
            $this->printHelp();
            return 0;
        }

        $connection = null;
        $seedValue = $this->defaultSeed;
        $force = false;

        /** @var list<string> $only */
        $only = [];

        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '--connection=')) {
                $connection = substr($argument, strlen('--connection='));

                if ($connection === '') {
                    fwrite(STDERR, "--connection= requires a name, e.g. --connection=reporting\n");
                    return 1;
                }

                continue;
            }

            if (str_starts_with($argument, '--only=')) {
                $name = substr($argument, strlen('--only='));

                if ($name === '') {
                    fwrite(STDERR, "--only= requires a seeder class name.\n");
                    return 1;
                }

                $only[] = $name;
                continue;
            }

            if (str_starts_with($argument, '--seed=')) {
                $raw = substr($argument, strlen('--seed='));

                // A seed that silently became 0 because it was not a number
                // would reproduce nothing and say nothing.
                if (preg_match('/^-?[0-9]+$/', $raw) !== 1) {
                    fwrite(STDERR, sprintf("--seed= requires an integer, got \"%s\".\n", $raw));
                    return 1;
                }

                $seedValue = (int) $raw;
                continue;
            }

            if ($argument === '--force') {
                $force = true;
                continue;
            }

            fwrite(STDERR, sprintf(
                "Unknown argument \"%s\". Usage: seed [--connection=NAME] [--only=Class] [--force] [--seed=N]\n",
                $argument
            ));
            return 1;
        }

        if ($force && $only === []) {
            fwrite(STDERR, "--force requires --only=ClassName: re-running the whole manifest would duplicate every seeder's rows.\n");
            return 1;
        }

        if ($connection !== null && !$this->connections->has($connection)) {
            fwrite(STDERR, sprintf(
                "Unknown connection \"%s\". Defined: %s\n",
                $connection,
                implode(', ', $this->connections->names())
            ));
            return 1;
        }

        $name = $connection ?? $this->connections->defaultName();

        // The write side, matching MigrateCommand: seeding a read replica is
        // not a thing that can succeed, and failing at the first INSERT is a
        // worse message than never offering the option.
        $pdo = $this->connections->write($name);
        $runner = new SeederRunner($pdo, $this->connections->driver($name), $this->factories);

        $context = new SeedContext(
            $this->connections,
            new Factory($seedValue),
            $connection
        );

        // Resolve short names against the manifest so an operator can type
        // --only=DemoWidgetsSeeder without the namespace.
        $resolved = [];

        foreach ($only as $requested) {
            $match = $this->resolve($requested);

            if ($match === null) {
                fwrite(STDERR, sprintf(
                    "Unknown seeder \"%s\". Manifest: %s\n",
                    $requested,
                    $this->manifest === [] ? '(empty)' : implode(', ', $this->manifest)
                ));
                return 1;
            }

            $resolved[] = $match;
        }

        try {
            $ran = $resolved === []
                ? $runner->seed($this->manifest, $context)
                : $runner->seedOnly($this->manifest, $resolved, $context, $force);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'Seeding failed on "' . $name . '": ' . $e->getMessage() . "\n");

            // A forced re-run at the SAME seed regenerates the SAME values, so
            // any unique column the seeder fills collides and the transaction
            // rolls back — nothing was duplicated. That is the deterministic
            // Factory working, not a bug, but the driver's message says only
            // "constraint violation" and leaves the operator to infer it.
            if ($force) {
                fwrite(
                    STDERR,
                    "This was a --force re-run at seed=$seedValue. A re-run at the same seed regenerates "
                    . "identical values, so a unique column will collide and the whole seeder rolls back — "
                    . "no rows were duplicated. Pass a different --seed=N to add a second, distinct set of "
                    . "rows, or delete the existing rows first if you meant to replace them.\n"
                );
            }

            return 1;
        }

        if ($ran === []) {
            echo "Nothing to seed on \"$name\" (seed=$seedValue).\n";
            return 0;
        }

        foreach ($ran as $seederClass) {
            echo "Seeded: $seederClass (on \"$name\")\n";
        }

        // Printed unconditionally: a run whose seed was never shown cannot be
        // reproduced, and the run that turns out to need reproducing is never
        // the one you thought to record.
        echo "Factory seed: $seedValue — pass --seed=$seedValue to reproduce this data.\n";

        // Finding D6 — chain the next step, the way `git` does. The command a
        // new developer forgets here is `optimize`: seeded data with a stale
        // asset manifest looks like a broken app.
        echo "Next: lombokclarion optimize (asset hashes + compiled container), then lombokclarion serve.\n";

        return 0;
    }

    /**
     * `seed --help` — usage plus the registered manifest with each seeder's
     * one-line description (Seeder::description()). Listing must not touch
     * the database, so descriptions are read statically off the classes.
     */
    private function printHelp(): void
    {
        echo "Usage: seed [--connection=NAME] [--only=Class] [--force] [--seed=N]\n";
        echo "\nPending-only by default: seeders already recorded in the `seeders` table are skipped, so re-running is safe.\n";
        echo "--seed=N sets the Factory seed (default {$this->defaultSeed}) — the SAME N always regenerates the SAME data.\n";
        echo "--force requires --only=Class and re-runs that seeder on top of existing rows.\n";
        echo "\nRegistered seeders (bootstrap/seeders.php — ORDER MATTERS, parents run before children):\n";

        if ($this->manifest === []) {
            echo "  (none — add your seeder class to bootstrap/seeders.php)\n";
            return;
        }

        foreach ($this->manifest as $seederClass) {
            $short = substr((string) strrchr('\\' . $seederClass, '\\'), 1);
            echo "  $short — {$seederClass::description()}\n";
        }

        echo "\nAlso: seed:status shows what has run on each connection; make:seeder creates a stub (register it by hand).\n";
    }

    /**
     * @return class-string<\LombokClarion\Persistence\Seeder>|null
     */
    private function resolve(string $requested): ?string
    {
        foreach ($this->manifest as $seederClass) {
            if ($seederClass === $requested) {
                return $seederClass;
            }

            $short = substr((string) strrchr('\\' . $seederClass, '\\'), 1);

            if ($short === $requested) {
                return $seederClass;
            }
        }

        return null;
    }
}
