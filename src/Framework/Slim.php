<?php

declare(strict_types=1);

namespace RunResq\Php\Framework;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RunResq\Php\PhpRequest;
use RunResq\Php\RequestTimer;
use RunResq\Php\Sensor;
use Slim\App;
use Slim\Exception\HttpException;
use Slim\Middleware\ErrorMiddleware;
use Throwable;

/**
 * Slim 4. One line, and it comes LAST: after `addErrorMiddleware()` and after `setDefaultErrorHandler()` where the app sets one. A default handler set after it replaces the sensor's, and nothing is then seen.
 *
 *     $errors = $app->addErrorMiddleware(false, true, true);
 *     \RunResq\Php\Framework\Slim::register($app, $errors);
 *
 * It also times every request under the route's pattern. It wraps the default error handler, which still writes the response. An error type the app gives its own handler (`setErrorHandler()`) does not pass through it and is not seen.
 */
final class Slim
{
    public static function register(App $app, ErrorMiddleware $errors): void
    {
        try {
            Sensor::start();
            RequestTimer::pattern(static function () use ($app): ?string {
                $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

                return is_string($path) ? self::pattern($app, $path, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) : null;
            });
            $handler = $errors->getDefaultErrorHandler();
            $errors->setDefaultErrorHandler(function (ServerRequestInterface $request, Throwable $e, bool $details, bool $log, bool $logDetails) use ($app, $handler): ResponseInterface {
                Sensor::capture($e, new PhpRequest(self::pattern($app, $request->getUri()->getPath(), $request->getMethod())), $e instanceof HttpException ? $e->getCode() : 500);

                return $handler($request, $e, $details, $log, $logDetails);
            });
        } catch (Throwable) {
            // Never into the app.
        }
    }

    private static function pattern(App $app, string $path, string $method): ?string
    {
        try {
            $resolver = $app->getRouteResolver();
            $found = $resolver->computeRoutingResults($path, $method)->getRouteIdentifier();

            return $found === null ? null : $resolver->resolveRoute($found)->getPattern();
        } catch (Throwable) {
            return null;
        }
    }
}
