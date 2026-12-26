<?php

declare(strict_types=1);

namespace RunResq\Php;

use Closure;
use RunResq\Php\Core\Counters\FileCounter;
use RunResq\Php\Core\Metrics\RequestKeys;
use RunResq\Php\Core\Metrics\RequestRecorder;
use Throwable;

/**
 * One line for each web request: the route, the status class and how long it took. The route is the PATTERN a framework declares (`/orders/{id}`), never the address: an address can carry a person's name
 * (`/profile/ahmad-bin-ali`), so without a pattern the request is counted as `/unmatched`. Cron folds the lines into the timings; without cron nothing is kept after two hours.
 */
final class RequestTimer
{
    public const UNMATCHED = '/unmatched';

    /** One five-minute window of lines. With 26 windows at most on disk, about 52 MB when cron never runs. */
    private const MAX_WINDOW_BYTES = 2 * 1024 * 1024;

    private static bool $watching = false;

    /** The settings while the line is still to be written. */
    private static ?Settings $pending = null;

    /** @var (Closure(): ?string)|null */
    private static ?Closure $pattern = null;

    /** Asked for by the sensor or a framework hook; the line is written when the request is over. On the command line there is no request. */
    public static function watch(Settings $settings): void
    {
        if (self::$watching || PHP_SAPI === 'cli') {
            return;
        }
        self::$watching = true;
        self::$pending = $settings;
        register_shutdown_function(self::finish(...));
    }

    /** Writes the line now, once: for a framework that ends PHP from its own shutdown function, so that later ones never run. */
    public static function finish(): void
    {
        $settings = self::$pending;
        self::$pending = null;
        if ($settings !== null) {
            self::record($settings);
        }
    }

    /**
     * How a framework says which route was matched; asked only once, when the request is over.
     *
     * @param  Closure(): ?string  $pattern  the route's declared pattern, or null when none was matched
     */
    public static function pattern(Closure $pattern): void
    {
        self::$pattern = $pattern;
    }

    private static function record(Settings $settings): void
    {
        set_error_handler(static fn (): bool => true); // nothing of the sensor's reaches the app's handler
        try {
            $error = error_get_last();
            $fatal = $error !== null && ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR)) !== 0;
            $status = http_response_code();
            // PHP may have printed the fatal error before it could set the status.
            $class = RequestKeys::classOf($fatal && (! is_int($status) || $status < 500) ? 500 : (is_int($status) ? $status : 200));
            $store = $class === null ? null : $settings->storeForAppending();
            if ($store === null) {
                return;
            }
            $route = self::UNMATCHED;
            $pattern = self::$pattern === null ? null : (self::$pattern)();
            if (is_string($pattern) && $pattern !== '') {
                $key = RequestKeys::template($pattern);
                $route = RequestKeys::route($key) ? $key : $route;
            }
            $started = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? 0);
            $ms = $started > 0 ? (int) round((microtime(true) - $started) * 1000) : 0;
            (new RequestRecorder($store.'/requests', new FileCounter($store.'/counters.json'), maxFileBytes: self::MAX_WINDOW_BYTES))->record($route, $class, max(0, $ms));
        } catch (Throwable) {
            // Never into the app.
        } finally {
            restore_error_handler();
        }
    }
}
