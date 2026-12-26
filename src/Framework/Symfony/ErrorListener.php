<?php

declare(strict_types=1);

namespace RunResq\Php\Framework\Symfony;

use RunResq\Php\PhpRequest;
use RunResq\Php\RequestTimer;
use RunResq\Php\Sensor;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleUsage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Throwable;

/** What Symfony caught, reported once it has answered. */
final class ErrorListener
{
    /** @var array<int, array{Request, Throwable}> what Symfony caught and has not answered, by request */
    private array $caught = [];

    /** @var array<array-key, mixed>|null route name => pattern, as {@see RouteMapWarmer} wrote it */
    private ?array $map = null;

    public function __construct(private readonly string $buildDir, private readonly string $cacheDir, private readonly string $appDir)
    {
        // A crash that never gets a response (the error page or a listener broke too) is still here when PHP ends.
        register_shutdown_function($this->reportUnanswered(...));
    }

    public function onException(ExceptionEvent $event): void
    {
        $this->caught[spl_object_id($event->getRequest())] ??= [$event->getRequest(), $event->getThrowable()];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if ($event->isMainRequest()) {
            RequestTimer::pattern(fn (): ?string => $this->pattern($request));
        }
        [, $error] = $this->caught[spl_object_id($request)] ?? [null, null];
        if ($error === null) {
            return;
        }
        unset($this->caught[spl_object_id($request)]);
        $status = $event->getResponse()->getStatusCode();
        // A response under 500 means the app or Symfony treats it as the visitor's doing (not found, not allowed, a form sent wrong).
        if ($status >= 500) {
            Sensor::capture($error, new PhpRequest($this->pattern($request)), $status, $this->appDir);
        }
    }

    /** The first one is the cause; what broke while answering it follows from it. */
    public function reportUnanswered(): void
    {
        $first = reset($this->caught);
        $this->caught = [];
        if ($first !== false) {
            Sensor::capture($first[1], new PhpRequest($this->pattern($first[0])), 500, $this->appDir);
        }
    }

    public function onConsoleError(ConsoleErrorEvent $event): void
    {
        $error = $event->getError();
        // A mistyped command or option is not a failure of the app.
        if (! $error instanceof ConsoleUsage) {
            Sensor::capture($error, null, $error instanceof HttpExceptionInterface ? $error->getStatusCode() : 500, $this->appDir);
        }
    }

    /** A message a worker gave up on; one that will be tried again has not failed yet. */
    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        if ($event->willRetry()) {
            return;
        }
        $error = $event->getThrowable();
        // Messenger wraps what the handler threw.
        Sensor::capture($error instanceof HandlerFailedException ? $error->getPrevious() ?? $error : $error, null, 500, $this->appDir);
    }

    /** From the map alone, by the route's name; a route written for several languages is in it as `name.locale`. No map or no entry: no pattern. */
    private function pattern(Request $request): ?string
    {
        try {
            $name = $request->attributes->get('_route');
            if (! is_string($name)) {
                return null;
            }
            $this->map ??= $this->read();
            $locale = $request->attributes->get('_locale');
            $path = $this->map[$name] ?? (is_string($locale) ? $this->map[$name.'.'.$locale] ?? null : null);

            return is_string($path) ? $path : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<array-key, mixed> */
    private function read(): array
    {
        foreach ([$this->buildDir, $this->cacheDir] as $dir) {
            $file = $dir.'/'.RouteMapWarmer::FILE;
            if (is_file($file)) {
                $map = include $file;

                return is_array($map) ? $map : [];
            }
        }

        return [];
    }
}
