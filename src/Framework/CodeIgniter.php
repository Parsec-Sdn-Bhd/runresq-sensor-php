<?php

declare(strict_types=1);

namespace RunResq\Php\Framework;

use Config\Services;
use RunResq\Php\PhpRequest;
use RunResq\Php\RequestTimer;
use RunResq\Php\Sensor;
use Throwable;

/**
 * CodeIgniter 4. One line, first in `handler()` of `app/Config/Exceptions.php`, where CodeIgniter lets an app choose who handles an error (uncaught exceptions and fatal errors both pass there):
 *
 *     \RunResq\Php\Framework\CodeIgniter::capture($exception, $statusCode);
 *
 * It only looks: the handler the method returns, the page and the status are CodeIgniter's. A page that is not found never reaches it.
 *
 * For the timings, one more line at the end of `app/Config/Events.php`; without it only errors are sent:
 *
 *     \RunResq\Php\Framework\CodeIgniter::register();
 */
final class CodeIgniter
{
    /** Times every request under the matched route: one line in `app/Config/Events.php`. */
    public static function register(): void
    {
        try {
            Sensor::time();
            RequestTimer::pattern(static fn (): ?string => self::pattern());
        } catch (Throwable) {
            // Never into the app.
        }
    }

    public static function capture(Throwable $exception, int $statusCode): void
    {
        Sensor::capture($exception, new PhpRequest(self::pattern()), $statusCode);
        // After a fatal error CodeIgniter calls this from its shutdown function and then exits.
        if (((error_get_last()['type'] ?? 0) & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) !== 0) {
            RequestTimer::finish();
        }
    }

    /** The matched route's key with each captured part named `{param}`: CodeIgniter keeps `(:num)` as its regular expression. */
    private static function pattern(): ?string
    {
        try {
            $route = Services::router()->getMatchedRoute()[0] ?? null;

            return is_string($route) ? preg_replace('/\((?:[^()]|(?R))*\)/', '{param}', $route) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
