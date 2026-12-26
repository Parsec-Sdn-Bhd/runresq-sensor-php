<?php

declare(strict_types=1);

namespace RunResq\Php\Core;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use RunResq\Php\Core\Contracts\CapturedRequest;
use RunResq\Php\Core\Contracts\HttpClient;
use RunResq\Php\CurlHttpClient;
use RunResq\Php\Framework;
use Throwable;
use WeakMap;

/** What the shared code needs from where it runs, for plain PHP. The Laravel sensor has its own copy of this class. */
final class Platform
{
    /** Where a visitor is waiting: the moment (`microtime(true)`) by which every call to the hub must be over, all of them together. Null for the transport's own timeouts. */
    public static ?float $httpDeadline = null;

    /** Set by a call that could not resolve the hub's name, or ran past the deadline: cURL's limit does not cover the name lookup in every build. */
    public static bool $httpOverran = false;

    public static function http(): HttpClient
    {
        return new CurlHttpClient(self::$httpDeadline);
    }

    public static function request(?object $request): ?CapturedRequest
    {
        return $request instanceof CapturedRequest ? $request : null;
    }

    /** @var WeakMap<Throwable, int>|null the status a framework answered an error with */
    private static ?WeakMap $answered = null;

    public static function answered(Throwable $e, int $status): void
    {
        self::$answered ??= new WeakMap;
        self::$answered[$e] = $status;
    }

    public static function statusOf(Throwable $e): int
    {
        return self::$answered[$e] ?? 500;
    }

    public static function now(): DateTimeInterface
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** A version 7 UUID: 48 bits of milliseconds, then random. */
    public static function uuid7(): string
    {
        $b = substr(pack('J', (int) (microtime(true) * 1000)), 2).random_bytes(10);
        $b[6] = chr((ord($b[6]) & 0x0F) | 0x70);
        $b[8] = chr((ord($b[8]) & 0x3F) | 0x80);
        $h = bin2hex($b);

        return substr($h, 0, 8).'-'.substr($h, 8, 4).'-'.substr($h, 12, 4).'-'.substr($h, 16, 4).'-'.substr($h, 20);
    }

    public static function critical(string $message): void
    {
        self::log($message);
    }

    public static function warning(string $message): void
    {
        self::log($message);
    }

    /** Set when a line was NOT written (below), so that an alarm is not held to have been given. */
    public static bool $unlogged = false;

    /** Whether a line written now reaches a log and not the app's own output. */
    public static function canLog(): bool
    {
        return function_exists('error_log') && (PHP_SAPI !== 'cli' || (string) ini_get('error_log') !== '');
    }

    /** To the server's error log. On the command line with no log file set, `error_log()` prints into the app's own output, which must stay as it was: cron's `send` and `verify` say it there instead. */
    private static function log(string $message): void
    {
        if (self::canLog()) {
            error_log($message);
        } else {
            self::$unlogged = true;
        }
    }

    /** No framework is named yet: the event says "unknown". */
    public static function frameworkVersion(): string
    {
        return Framework::detect()['framework'] ?? '';
    }

    public static function doctorHint(): string
    {
        return '';
    }

    public static function databaseDriver(): ?string
    {
        return null;
    }
}
