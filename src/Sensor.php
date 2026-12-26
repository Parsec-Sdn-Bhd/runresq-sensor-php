<?php

declare(strict_types=1);

namespace RunResq\Php;

use Throwable;

/**
 * The plain PHP sensor. Call `\RunResq\Php\Sensor::start();` once, after Composer's autoloader and AFTER the app has registered its own error and exception handlers: a handler the app registers
 * later replaces the sensor's, and PHP then never tells the sensor about an uncaught exception (fatal errors are still seen).
 *
 * Errors are cleaned and kept on this server's disk; nothing is sent yet. With no settings, wrong settings or any failure of its own the sensor does nothing and the app runs as before.
 */
final class Sensor
{
    private static ?ErrorCatcher $catcher = null;

    private static bool $handlers = false;

    private static bool $shutdown = false;

    /** @param  string|null  $appDir  the folder that holds the app's `.env` and `vendor`; found from where this package is installed when not given */
    public static function start(?string $appDir = null): void
    {
        try {
            $catcher = self::catcher($appDir);
            if ($catcher !== null && ! self::$handlers) {
                self::$handlers = true;
                $catcher->register();
                self::time();
            }
        } catch (Throwable) {
            // Never into the app.
        }
    }

    /**
     * Times this request; a framework hook says which route it was ({@see RequestTimer::pattern()}).
     *
     * @internal
     */
    public static function time(?string $appDir = null): void
    {
        try {
            $catcher = self::catcher($appDir);
            if ($catcher !== null) {
                RequestTimer::watch($catcher->settings);
            }
        } catch (Throwable) {
            // Never into the app.
        }
    }

    /**
     * For a framework hook whose framework owns PHP's handlers: only fatal errors the framework did not hand to the hook are watched.
     *
     * @internal
     */
    public static function watchFatals(?string $appDir = null): void
    {
        try {
            $catcher = self::catcher($appDir);
            if ($catcher !== null && ! self::$handlers && ! self::$shutdown) {
                self::$shutdown = true;
                $catcher->watchShutdown();
            }
        } catch (Throwable) {
            // Never into the app.
        }
    }

    /**
     * What a framework hook hands over: an error the framework caught. A status under 500 is the visitor's doing, not a failure, and is left out.
     *
     * @internal
     */
    public static function capture(Throwable $e, ?PhpRequest $request, int $status = 500, ?string $appDir = null): void
    {
        try {
            if ($status >= 400 && $status < 500) {
                return;
            }
            self::catcher($appDir)?->capture($e, $request, $status);
        } catch (Throwable) {
            // Never into the app.
        }
    }

    /** Null when there are no usable settings. */
    private static function catcher(?string $appDir): ?ErrorCatcher
    {
        if (self::$catcher === null) {
            // <app>/vendor/runresq/sensor-php/src
            $settings = Settings::load($appDir ?? dirname(__DIR__, 4));
            self::$catcher = $settings === null ? null : new ErrorCatcher($settings);
        }

        return self::$catcher;
    }
}
