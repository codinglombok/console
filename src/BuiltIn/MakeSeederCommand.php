<?php

declare(strict_types=1);

namespace LombokClarion\Console\BuiltIn;

use LombokClarion\Console\Command;

/**
 * Writes a seeder class file from a stub.
 *
 *   lombokclarion make:seeder DemoWidgetsSeeder
 *   lombokclarion make:seeder DemoWidgetsSeeder --table=widgets
 *
 * WHAT THIS DELIBERATELY DOES NOT DO — the same rule as make:migration, and
 * for the same reason: it does not touch bootstrap/seeders.php. Registration
 * is explicit (§2.5) and seeder ORDER is a decision the generator cannot make
 * (rows referencing a parent table must be seeded after it). It prints the
 * lines to paste and stops.
 *
 * Target directory and namespace are constructor arguments, not runtime
 * discovery: this command has no opinion about where an application keeps its
 * seeders and no way to guess wrong.
 *
 * Finding LK-D02 — modular apps: select a configured named target
 * (--target=MODULE, configured in bootstrap/console.php wiring via
 * `targets: [...]`), or pass the pair inline (--dir=PATH --namespace=NS,
 * both required together). Same contract as make:migration.
 */
final class MakeSeederCommand implements Command
{
    /**
     * @param array<string, array{dir: string, namespace: string}> $targets
     */
    public function __construct(
        private readonly string $targetDirectory,
        private readonly string $namespace,
        private readonly string $manifestPathForMessage = 'bootstrap/seeders.php',
        private readonly array $targets = [],
    ) {
    }

    public static function signature(): string
    {
        return 'make:seeder';
    }

    public function run(array $arguments): int
    {
        $className = null;
        $table = null;
        $targetName = null;
        $dirFlag = null;
        $nsFlag = null;

        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '--table=')) {
                $table = substr($argument, strlen('--table='));

                if ($table === '') {
                    fwrite(STDERR, "--table= requires a name, e.g. --table=widgets\n");
                    return 1;
                }

                continue;
            }

            if (str_starts_with($argument, '--target=')) {
                $targetName = substr($argument, strlen('--target='));

                if ($targetName === '') {
                    fwrite(STDERR, "--target= requires a configured target name.\n");
                    return 1;
                }

                continue;
            }

            if (str_starts_with($argument, '--dir=')) {
                $dirFlag = substr($argument, strlen('--dir='));

                if ($dirFlag === '') {
                    fwrite(STDERR, "--dir= requires a directory path.\n");
                    return 1;
                }

                continue;
            }

            if (str_starts_with($argument, '--namespace=')) {
                $nsFlag = substr($argument, strlen('--namespace='));

                if ($nsFlag === '') {
                    fwrite(STDERR, "--namespace= requires a PHP namespace.\n");
                    return 1;
                }

                continue;
            }

            if (str_starts_with($argument, '--')) {
                fwrite(STDERR, sprintf(
                    "Unknown argument \"%s\". Usage: make:seeder ClassName [--table=NAME] [--target=MODULE] | [--dir=PATH --namespace=NS]\n",
                    $argument
                ));
                return 1;
            }

            if ($className !== null) {
                fwrite(STDERR, "make:seeder takes exactly one class name.\n");
                return 1;
            }

            $className = $argument;
        }

        [$targetDirectory, $namespace, $resolutionError] = $this->resolveTarget($targetName, $dirFlag, $nsFlag);
        if ($resolutionError !== null) {
            fwrite(STDERR, $resolutionError . "\n");
            return 1;
        }

        if ($className === null) {
            fwrite(STDERR, "Usage: make:seeder ClassName [--table=NAME] [--target=MODULE] | [--dir=PATH --namespace=NS]\n");
            return 1;
        }

        // A class name, not a path and not a namespace — so the declared
        // namespace and the file's location cannot disagree, and no path
        // escape is expressible.
        if (preg_match('/^[A-Z][A-Za-z0-9]*$/', $className) !== 1) {
            fwrite(STDERR, sprintf(
                "\"%s\" is not a valid seeder class name (PascalCase, letters and digits only).\n",
                $className
            ));
            return 1;
        }

        if ($table !== null && preg_match('/^[a-z_][a-z0-9_]*$/', $table) !== 1) {
            fwrite(STDERR, sprintf(
                "\"%s\" is not a valid table name (lowercase, digits and underscores).\n",
                $table
            ));
            return 1;
        }

        if (!is_dir($targetDirectory)) {
            fwrite(STDERR, sprintf(
                "Target directory does not exist: %s\n",
                $targetDirectory
            ));
            return 1;
        }

        $path = rtrim($targetDirectory, '/') . '/' . $className . '.php';

        // Never clobber: an authored seeder that has already been applied
        // somewhere cannot be recovered from a stub.
        if (file_exists($path)) {
            fwrite(STDERR, sprintf("Refusing to overwrite existing file: %s\n", $path));
            return 1;
        }

        $written = file_put_contents($path, $this->stub($className, $table, $namespace));

        if ($written === false) {
            fwrite(STDERR, sprintf("Could not write %s\n", $path));
            return 1;
        }

        $fqcn = $namespace . '\\' . $className;

        echo "Created: $path\n";
        echo "\nRegister it yourself in {$this->manifestPathForMessage} — order matters:\n";
        echo "    use $fqcn;\n";
        echo "    // ... then add to the returned list, in the position it must run:\n";
        echo "    $className::class,\n";

        if ($table === null) {
            echo "\nThe stub's seed() is empty: fill it in before seeding.\n";
        }

        return 0;
    }

    /**
     * LK-D02 resolution — identical contract to MakeMigrationCommand.
     *
     * @return array{0: string, 1: string, 2: string|null}
     */
    private function resolveTarget(?string $targetName, ?string $dirFlag, ?string $nsFlag): array
    {
        if ($dirFlag !== null || $nsFlag !== null) {
            if ($dirFlag === null || $nsFlag === null) {
                return ['', '', '--dir= and --namespace= must be passed TOGETHER — a generated file '
                    . 'whose declared namespace disagrees with its location is the bug this pair exists to prevent.'];
            }

            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $nsFlag) !== 1) {
                return ['', '', sprintf('"%s" is not a valid PHP namespace.', $nsFlag)];
            }

            $dir = is_dir($dirFlag) ? $dirFlag : (getcwd() . '/' . ltrim($dirFlag, '/'));
            if (!is_dir($dir)) {
                return ['', '', sprintf("Target directory does not exist: %s\n", $dir)];
            }

            return [$dir, $nsFlag, null];
        }

        if ($targetName !== null) {
            if ($this->targets === []) {
                return ['', '', sprintf(
                    '--target=%s but no targets are configured. Configure named targets in bootstrap/console.php '
                    . '(targets: [...]), or pass --dir= and --namespace= inline.',
                    $targetName
                )];
            }

            if (!isset($this->targets[$targetName])) {
                return ['', '', sprintf(
                    'Unknown target "%s". Configured: %s',
                    $targetName,
                    implode(', ', array_keys($this->targets))
                )];
            }

            $target = $this->targets[$targetName];

            return [$target['dir'], $target['namespace'], null];
        }

        return [$this->targetDirectory, $this->namespace, null];
    }

    private function stub(string $className, ?string $table, string $namespace): string
    {
        $body = $table === null
            ? "        // TODO: insert this seeder's rows, e.g.\n"
                . "        // \$context->table('example')->insert([\n"
                . "        //     'id' => \$context->factory()->id(),\n"
                . "        // ]);"
            : "        \$factory = \$context->factory();\n\n"
                . "        \$context->table('$table')->insert([\n"
                . "            'id' => \$factory->id(),\n"
                . "        ]);";

        return <<<PHP
        <?php

        declare(strict_types=1);

        namespace {$namespace};

        use LombokClarion\\Persistence\\SeedContext;
        use LombokClarion\\Persistence\\Seeder;

        final class $className implements Seeder
        {
            public static function description(): string
            {
                return '(describe what this seeder inserts — shown by `seed --help`)';
            }

            public function seed(SeedContext \$context): void
            {
        $body
            }
        }

        PHP;
    }
}
