<?php

declare(strict_types=1);

namespace LombokClarion\Console\BuiltIn;

use LombokClarion\Console\Command;
use LombokClarion\Container\Container;
use LombokClarion\Container\ContainerCompiler;
use LombokClarion\Config\ConfigCompiler;
use LombokClarion\View\AssetPublisher;

/**
 * `lombokclarion optimize` — the single build step that produces
 * services.compiled.php and config.compiled.php ahead of deploy, so
 * request-time boot does zero reflection and zero schema parsing (§5).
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

        (new ContainerCompiler())->compileToFile(
            $this->devContainer,
            $this->servicesOutputPath,
            $rootIds,
            $this->externallyProvided
        );
        echo "Wrote {$this->servicesOutputPath}\n";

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
