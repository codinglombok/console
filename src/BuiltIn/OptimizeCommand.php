<?php

declare(strict_types=1);

namespace LombokClarion\Console\BuiltIn;

use LombokClarion\Console\Command;
use LombokClarion\Container\Container;
use LombokClarion\Container\ContainerCompiler;
use LombokClarion\Container\CompiledContainer;
use LombokClarion\Bus\CommandBus;
use LombokClarion\Bus\QueryBus;
use LombokClarion\Config\ConfigCompiler;
use LombokClarion\View\AssetPublisher;

/**
 * `lombokclarion optimize` — the single build step that produces
 * services.compiled.php and config.compiled.php ahead of deploy, so
 * request-time boot does zero reflection and zero schema parsing (§5).
 *
 * Finding LK-D10 (feedback round 4) — boot parity. The dev container autowires
 * concrete classes; the compiled container only knows what it compiled.
 * CommandBus/QueryBus handlers are resolved at request time through the
 * bus, so a handler registered on the bus but listed nowhere else used to
 * work in dev and throw NotFoundException in production — a gap only
 * visible on the optimized path. OptimizeCommand now closes it three ways:
 *  1. Bus handler registrations are read (from the explicit $commandBus/
 *     $queryBus params, or by resolving the bus from the dev container)
 *     and their handler ids are added to the compile roots automatically.
 *  2. CompiledContainer throws a CONCRETE-class-specific NotFoundException
 *     naming the real fixes (see NotFoundException::forConcreteClass()).
 *  3. A parity probe resolves every candidate id (bindings + roots + bus
 *     handlers) from BOTH containers and reports mismatches instead of
 *     staying silent. It runs by default; pass --no-parity-probe if your
 *     factories do heavy work at construction (the probe instantiates
 *     each service once at optimize time, deploy machine side effects).
 */
final class OptimizeCommand implements Command
{
    /**
     * @param list<class-string> $extraRootIds classes only referenced from
     *        the route table (controllers), so the container compiler
     *        knows to compile them too
     * @param list<class-string> $externallyProvided ids supplied via
     *        CompiledContainer::instance() at request boot (e.g. PDO) —
     *        see ContainerCompiler
     * @param CommandBus|null $commandBus explicit bus whose handler
     *        registrations become compile roots (finding LK-D10). Optional:
     *        when null, the bus is resolved from $devContainer — only pass
     *        it if your bus is NOT reachable from the dev container.
     * @param QueryBus|null $queryBus same, for the query side
     */
    public function __construct(
        private readonly Container $devContainer,
        private readonly string $servicesOutputPath,
        private readonly array $extraRootIds = [],
        private readonly array $externallyProvided = [],
        private readonly ?array $configSchema = null,
        private readonly ?string $configOutputPath = null,
        /** @var array<string, string> logical name => source path */
        private readonly array $assets = [],
        private readonly ?string $publicAssetsDir = null,
        private readonly ?string $assetManifestPath = null,
        // Stage 11: when both are given, emit the compiled route match index.
        private readonly ?\LombokClarion\Routing\Router $router = null,
        private readonly ?string $routesOutputPath = null,
        private readonly ?CommandBus $commandBus = null,
        private readonly ?QueryBus $queryBus = null,
    ) {
    }

    public static function signature(): string
    {
        return 'optimize';
    }

    public function run(array $arguments): int
    {
        // Finding LK-B01: a class used as INSTANCE middleware
        // (Authorize::role('audit.read'), RateLimit::perMinute(5), …) in
        // extraRootIds used to fatal `optimize` with a message suggesting the
        // wrong fix (bind the scalar). Instance middleware is a per-route
        // VALUE, not a container service — RouteCompiler deliberately never
        // compiles it. Detect it from the route table and auto-skip with a
        // warning instead of a fatal.
        [$rootIds, $skipped] = $this->excludeInstanceMiddleware($this->extraRootIds);
        foreach ($skipped as $class) {
            echo "[skip] $class is used as INSTANCE middleware in the route table — removed from extraRootIds.\n"
                . "       Instance middleware is not a container service and is not compiled; listing it\n"
                . "       used to fatal optimize with a misleading \"bind the scalar\" hint (finding LK-B01).\n";
        }

        // Finding LK-D10 — collect CommandBus/QueryBus handler ids so the
        // compiled container knows every class the bus will resolve at
        // request time. Without this, a handler registered only on the bus
        // worked on dev boot (autowire) and threw NotFoundException on
        // compiled boot — parity differing silently, in production only.
        $noProbe = in_array('--no-parity-probe', $arguments, true);
        [$busHandlerIds, $busSources] = $this->collectBusHandlers();
        foreach ($busHandlerIds as $handlerId) {
            if (!in_array($handlerId, $rootIds, true)) {
                $rootIds[] = $handlerId;
                echo "[root] $handlerId is registered as a {$busSources[$handlerId]} handler — added to compiled roots\n"
                    . "       automatically (finding LK-D10: dev boot autowires it, compiled boot must know it).\n";
            }
        }

        (new ContainerCompiler())->compileToFile(
            $this->devContainer,
            $this->servicesOutputPath,
            $rootIds,
            $this->externallyProvided
        );
        echo "Wrote {$this->servicesOutputPath}\n";

        if ($noProbe) {
            echo "Container parity probe skipped (--no-parity-probe).\n";
        } else {
            $this->parityProbe($rootIds, $busHandlerIds);
        }

        if ($this->configSchema !== null && $this->configOutputPath !== null) {
            (new ConfigCompiler())->compileToFile($this->configSchema, $this->configOutputPath);
            echo "Wrote {$this->configOutputPath}\n";
        }

        if ($this->router !== null && $this->routesOutputPath !== null) {
            (new \LombokClarion\Routing\RouteCompiler())->compileToFile($this->router, $this->routesOutputPath);
            echo "Wrote {$this->routesOutputPath}\n";
        }

        if ($this->assets !== [] && $this->publicAssetsDir !== null && $this->assetManifestPath !== null) {
            $manifest = (new AssetPublisher())->publish($this->assets, $this->publicAssetsDir, $this->assetManifestPath);
            foreach ($manifest as $logical => $hashed) {
                echo "Published asset: $logical => $hashed\n";
            }
            echo "Wrote {$this->assetManifestPath}\n";
        }

        return 0;
    }

    /**
     * Bus handler registrations → compile roots (finding LK-D10). Sources,
     * in order: the explicit $commandBus/$queryBus constructor params; then
     * the bus resolved from the dev container (the common case — the demo
     * and project ERP both register the bus as a singleton whose factory registers
     * handlers). Resolution is wrapped: a bus that cannot be built at
     * optimize time must not break `optimize`, it must say WHY it was not
     * collected and how to keep the parity by hand.
     *
     * @return array{0: list<class-string>, 1: array<string, string>} handler ids + handler id => bus label
     */
    private function collectBusHandlers(): array
    {
        $handlers = [];
        $sources = [];

        $buses = [
            ['CommandBus', CommandBus::class, $this->commandBus],
            ['QueryBus', QueryBus::class, $this->queryBus],
        ];

        foreach ($buses as [$label, $class, $explicitBus]) {
            if ($explicitBus !== null) {
                foreach (array_values($explicitBus->handlers()) as $handlerId) {
                    $handlers[] = $handlerId;
                    $sources[$handlerId] = $label;
                }
                continue;
            }

            // Explicit param absent — try the dev container.
            try {
                /** @var CommandBus|QueryBus $resolved */
                $resolved = $this->devContainer->get($class);
            } catch (\Throwable $e) {
                echo "[skip] $label is not reachable from the dev container ({$e->getMessage()}) — its handler\n"
                    . "       registrations are NOT collected (finding LK-D10). Pass the bus to OptimizeCommand\n"
                    . "       explicitly or list handler ids in extraRootIds to keep dev/compiled parity.\n";
                continue;
            }

            foreach (array_values($resolved->handlers()) as $handlerId) {
                $handlers[] = $handlerId;
                $sources[$handlerId] = $label;
            }
        }

        return [array_values(array_unique($handlers)), $sources];
    }

    /**
     * The report, not the silence (finding LK-D10, project ERP suggestion 3): every
     * candidate id — bindings, roots, bus handlers — is resolved from BOTH
     * containers and mismatches are printed. The probe instantiates each
     * service once on the deploy machine; factories that must not run there
     * can skip it with --no-parity-probe. Report-only: exit code stays 0,
     * because an unbound-interface id is a legitimate, matching pair of
     * failures and a gap is better fixed loudly than breaking deploys whose
     * operator cannot see this terminal.
     *
     * @param list<class-string> $rootIds
     * @param list<class-string> $busHandlerIds
     */
    private function parityProbe(array $rootIds, array $busHandlerIds): void
    {
        $skip = array_flip($this->externallyProvided);
        $ids = array_values(array_unique([
            ...array_keys($this->devContainer->bindings()),
            ...$rootIds,
            ...$busHandlerIds,
        ]));

        $compiled = CompiledContainer::fromFile($this->servicesOutputPath);

        // Install the externally-provided ids exactly as optimized request
        // boot does (public/index.php instance()s them from externals.php).
        // Without this, every service that transitively depends on a live
        // handle (PDO, ConnectionManager) would report a FALSE parity
        // mismatch: dev boot binds them lazily, compiled boot expects them
        // supplied per boot. If the deploy machine cannot build one, the
        // services depending on it fail on BOTH sides and count as
        // consistent — a real gap still shows, because both sides failing
        // is exactly what request time would experience.
        foreach ($this->externallyProvided as $externalId) {
            try {
                $compiled->instance($externalId, $this->devContainer->get($externalId));
            } catch (\Throwable $e) {
                // Intentionally swallowed: see the comment above.
            }
        }

        $checked = 0;
        $mismatches = 0;

        foreach ($ids as $id) {
            if (isset($skip[$id])) {
                continue;
            }
            $checked++;

            $devError = null;
            $compiledError = null;
            try {
                $this->devContainer->get($id);
            } catch (\Throwable $e) {
                $devError = $e;
            }
            try {
                $compiled->get($id);
            } catch (\Throwable $e) {
                $compiledError = $e;
            }

            if ($devError === null && $compiledError !== null) {
                $mismatches++;
                echo "[parity] \"$id\" resolves in DEV boot but FAILS in compiled boot: {$compiledError->getMessage()}\n"
                    . "         This is exactly the LK-D10 gap: after optimize, request-time resolution of this id\n"
                    . "         throws. If it is a CommandBus/QueryBus handler, make the bus reachable from the dev\n"
                    . "         container (it is then collected automatically); otherwise add it to extraRootIds or\n"
                    . "         bind it explicitly in bootstrap/services.php.\n";
            } elseif ($devError !== null && $compiledError === null) {
                $mismatches++;
                echo "[parity] \"$id\" resolves in COMPILED boot but throws in DEV boot: {$devError->getMessage()}\n"
                    . "         Unexpected — a binding that compiles but does not dev-resolve usually means a\n"
                    . "         factory differs from the class it claims to produce.\n";
            }
            // Both throw, or both resolve: the pair agrees — nothing to report.
        }

        if ($mismatches === 0) {
            echo "Container parity probe: $checked ids checked, 0 mismatches — dev and compiled boot agree.\n";
        } else {
            echo "Container parity probe: $checked ids checked, $mismatches MISMATCH(ES) — see [parity] lines above.\n";
        }
    }

    /**
     * @param list<class-string> $rootIds
     * @return array{0: list<class-string>, 1: list<class-string>} filtered ids + skipped classes
     */
    private function excludeInstanceMiddleware(array $rootIds): array
    {
        if ($this->router === null) {
            return [$rootIds, []];
        }

        /** @var list<class-string> $instanceMiddleware */
        $instanceMiddleware = [];
        foreach ($this->router->routes() as $route) {
            foreach ($route->middleware as $middleware) {
                if (is_object($middleware)) {
                    $instanceMiddleware[] = get_class($middleware);
                }
            }
        }

        if ($instanceMiddleware === []) {
            return [$rootIds, []];
        }

        $flip = array_flip($instanceMiddleware);
        $skipped = array_values(array_intersect($rootIds, $instanceMiddleware));
        $filtered = array_values(array_filter(
            $rootIds,
            static fn (string $id): bool => !isset($flip[$id])
        ));

        return [$filtered, $skipped];
    }
}
