<?php

declare(strict_types=1);

namespace RunResq\Php\Framework\Symfony;

use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;
use Symfony\Component\Routing\RouterInterface;
use Throwable;

/**
 * Writes route name => path pattern into the kernel's cache folder when the cache is built, for {@see ErrorListener} to look up. Reading the route collection parses every route, so no request does it.
 * Nothing here may break `cache:clear` or a deploy: with no map the requests are counted as `/unmatched`. In development the map is as old as the last cache build: a route added since is `/unmatched`, a changed
 * one keeps its earlier pattern.
 */
final class RouteMapWarmer implements CacheWarmerInterface
{
    public const FILE = 'runresq_sensor_routes.php';

    public function __construct(private readonly ?RouterInterface $router) {}

    /** Not optional: it runs wherever the cache is built. */
    public function isOptional(): bool
    {
        return false;
    }

    /** @return list<string> */
    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        try {
            $paths = [];
            foreach ($this->router?->getRouteCollection()->all() ?? [] as $name => $route) {
                $paths[$name] = $route->getPath();
            }
            $file = ($buildDir ?? $cacheDir).'/'.self::FILE;
            $tmp = $file.'.'.bin2hex(random_bytes(4));
            // Whole or not at all: a request never reads a half-written map.
            if (@file_put_contents($tmp, '<?php return '.var_export($paths, true).";\n") !== false && @rename($tmp, $file) && function_exists('opcache_invalidate')) {
                @opcache_invalidate($file, true);
            }
            @unlink($tmp);
        } catch (Throwable) {
            // Never into the build.
        }

        return [];
    }
}
