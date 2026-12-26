<?php

declare(strict_types=1);

namespace RunResq\Php;

use Closure;
use ErrorException;
use Exception;
use ReflectionProperty;
use RunResq\Php\Core\Capture\CaptureException;
use RunResq\Php\Core\Capture\Pipeline;
use RunResq\Php\Core\Counters\FileCounter;
use RunResq\Php\Core\Platform;
use RunResq\Php\Core\Release\CommitReader;
use RunResq\Php\Core\Scrub\PiiRulesStore;
use RunResq\Php\Core\Scrub\Scrubber;
use RunResq\Php\Core\Sensor as Package;
use RunResq\Php\Core\Wire\EventEncoder;
use Throwable;

/**
 * Sees what PHP treats as an error: an uncaught exception, a fatal error, and `E_USER_ERROR` or a recoverable error. Warnings, notices and deprecations are not errors here; an app that turns one into an
 * exception is seen as that exception. It only watches: the app's own handler, PHP's own message, the status and the exit code stay as they were.
 */
final class ErrorCatcher
{
    private const FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    private ?Closure $previous = null;

    /** @var list<Throwable> the failures already reported, so that PHP or a framework telling of one again is not a second event */
    private array $reported = [];

    /** Freed first at shutdown, so an app that ran out of memory leaves room to report it. */
    private ?string $reserve = null;

    public function __construct(public readonly Settings $settings) {}

    public function register(): void
    {
        $previous = set_exception_handler($this->exception(...));
        // A private method as the app's handler: PHP cannot call it either. It is left in place, so PHP says so itself.
        if ($previous !== null && ! is_callable($previous)) {
            restore_exception_handler();
            $previous = null;
        }
        $this->previous = $previous === null ? null : Closure::fromCallable($previous);

        // An app handler that is already there keeps the error slot: PHP cannot say which levels it asked for, so it cannot be wrapped without changing what it receives.
        $handler = set_error_handler($this->error(...), E_USER_ERROR | E_RECOVERABLE_ERROR);
        if ($handler !== null) {
            restore_error_handler();
        }
        $this->watchShutdown();
    }

    private bool $watching = false;

    public function watchShutdown(): void
    {
        if ($this->watching) {
            return;
        }
        $this->watching = true;
        // Where the memory limit cannot be raised, the reserve is all the room there is to report running out of it.
        $this->reserve ??= str_repeat('x', function_exists('ini_set') ? 32768 : 768 * 1024);
        register_shutdown_function($this->shutdown(...));
    }

    public function capture(Throwable $e, ?PhpRequest $request, int $status): void
    {
        if (str_contains($e->getMessage(), 'Allowed memory size')) {
            $this->roomToReport();
        }
        if (! in_array($e, $this->reported, true)) {
            $this->report($e, $request, $status);
        }
    }

    public function exception(Throwable $e): void
    {
        // PHP calls with nothing above; a handler registered after the sensor's calls it as "the one before".
        $calledByPhp = count(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)) === 1;
        if (! in_array($e, $this->reported, true)) {
            $this->report($e);
        }
        if ($this->previous !== null) {
            ($this->previous)($e);

            return;
        }
        // The handler that called finishes as it would have: nothing is thrown inside it.
        if (! $calledByPhp) {
            return;
        }
        // No handler before this one: hand it back to PHP, which prints and exits as it always did.
        set_exception_handler(null);

        throw $e;
    }

    public function error(int $severity, string $message, string $file, int $line): bool
    {
        // The levels again: a handler the app registers later may pass every error on to this one.
        if (($severity & (E_USER_ERROR | E_RECOVERABLE_ERROR)) !== 0 && (error_reporting() & $severity) !== 0) {
            $this->report(new ErrorException($message, 0, $severity, $file, $line));
        }

        return false; // PHP carries on as if there were no handler
    }

    public function shutdown(): void
    {
        $this->reserve = null;
        $error = error_get_last();
        if ($error === null || ($error['type'] & self::FATAL) === 0 || (error_reporting() & $error['type']) === 0) {
            return;
        }
        if (str_starts_with($error['message'], 'Allowed memory size')) {
            $this->roomToReport();
        }
        if ($this->alreadyReported($error)) {
            return;
        }
        // PHP's message for an uncaught exception carries the whole trace, argument values included: only its first part is kept.
        $message = explode("\nStack trace:", $error['message'], 2)[0];
        $fatal = new ErrorException(str_replace($this->settings->root.'/', '', $message), 0, $error['type'], $error['file'], $error['line']);
        (new ReflectionProperty(Exception::class, 'trace'))->setValue($fatal, []); // the trace here is the sensor's own
        $this->report($fatal);
    }

    /** @param  array{type: int, message: string, file: string, line: int}  $error */
    private function alreadyReported(array $error): bool
    {
        foreach ($this->reported as $e) {
            if ($error['file'] !== $e->getFile() || $error['line'] !== $e->getLine()) {
                continue;
            }
            // For a wrapped exception PHP names the inner one first and this one after "Next". A framework's own fatal error class puts its words in front of PHP's message.
            if (str_starts_with($error['message'], 'Uncaught ')
                ? str_starts_with($error['message'], 'Uncaught '.$e::class) || str_contains($error['message'], "\n\nNext ".$e::class)
                : str_contains($e->getMessage(), $error['message'])) {
                return true;
            }
        }

        return false;
    }

    private function roomToReport(): void
    {
        if (function_exists('ini_set')) {
            @ini_set('memory_limit', (string) (memory_get_usage(true) + 16 * 1024 * 1024));
        }
    }

    /** Cleaned and written to disk. It raises nothing, prints nothing and leaves `error_get_last()` as the app will read it. */
    private function report(Throwable $e, ?PhpRequest $request = null, int $status = 500): void
    {
        // The last few are enough, and a long-running worker must not keep every one.
        $this->reported = [...array_slice($this->reported, -7), $e];
        set_error_handler(static fn (): bool => true); // the sensor's own warnings reach neither the app's handler nor error_get_last()
        try {
            Platform::answered($e, $status);
            $this->settings->asStoreOwner(fn () => $this->pipeline()?->handle($e, PHP_SAPI === 'cli' ? null : $request ?? new PhpRequest));
        } catch (Throwable) {
            // Never into the app.
        } finally {
            restore_error_handler();
        }
    }

    private function pipeline(): ?Pipeline
    {
        $store = $this->settings->store();
        if ($store === null) {
            return null;
        }
        $counter = new FileCounter($store.'/counters.json');
        $rules = (new PiiRulesStore($store.'/pii-rules.json', fn (): float => microtime(true)))->rules();

        return new Pipeline(
            new CaptureException,
            new Scrubber(rules: $rules),
            new EventEncoder(CommitReader::resolve($this->settings->releaseCommit, $this->settings->root)['commit']),
            new BufferSink($store.'/buffer', $counter, function () use ($store): void {
                // Out of memory where the limit cannot be raised: there is room to keep the error, not to send it. Cron or the next request does.
                if (function_exists('ini_set') || ! str_starts_with(error_get_last()['message'] ?? '', 'Allowed memory size')) {
                    (new Sender($this->settings, $store))->sendAtShutdown();
                }
            }),
            $counter,
            $this->settings->environment,
            $this->settings->release,
            $this->settings->root,
            null,
            $this->settings->instance,
            $this->settings->fingerprintKey,
            Package::reportsFrom($this->settings->environment, $this->settings->reportEnvironments),
        );
    }
}
