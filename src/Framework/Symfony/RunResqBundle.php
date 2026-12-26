<?php

declare(strict_types=1);

namespace RunResq\Php\Framework\Symfony;

use RunResq\Php\PhpRequest;
use RunResq\Php\Sensor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\ErrorHandler\ErrorHandler;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Throwable;

/**
 * Symfony. One line in `config/bundles.php`:
 *
 *     RunResq\Php\Framework\Symfony\RunResqBundle::class => ['all' => true],
 *
 * It listens to the kernel's, the console's and Messenger's worker events. Symfony keeps PHP's error and exception handlers: none is replaced. List it last: a crash before it has booted (the container cannot be
 * built, or a bundle listed before it fails to boot) is not seen.
 */
final class RunResqBundle extends AbstractBundle
{
    public function boot(): void
    {
        $dir = $this->container?->getParameter('kernel.project_dir');
        Sensor::watchFatals($dir);
        Sensor::time($dir);
        try {
            self::watchUncaught($dir);
        } catch (Throwable) {
            // Never into the app.
        }
    }

    /**
     * An exception outside the kernel's own handling (while it is still booting) goes to Symfony's error handler and raises no event: it is told through the handler's `setExceptionHandler()`, and then handled as before.
     * Symfony replaces this with its own once a request or command starts.
     */
    private static function watchUncaught(?string $dir): void
    {
        $current = set_exception_handler(null);
        restore_exception_handler();
        if (! is_array($current) || ! $current[0] instanceof ErrorHandler) {
            return;
        }
        $handler = $current[0];
        $previous = $handler->setExceptionHandler(null);
        $handler->setExceptionHandler(static function (Throwable $e) use ($handler, $previous, $dir): void {
            Sensor::capture($e, PHP_SAPI === 'cli' ? null : new PhpRequest, 500, $dir);
            $handler->setExceptionHandler($previous);
            // In a plain front controller `$previous` is the handler's own private renderer, which cannot be called from here: thrown back, the handler renders it itself.
            if (! is_callable($previous)) {
                throw $e;
            }
            $previous($e);
        });
    }

    /** @param  array<mixed>  $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->register(RouteMapWarmer::class, RouteMapWarmer::class)
            ->setArguments([new Reference('router', ContainerInterface::NULL_ON_INVALID_REFERENCE)])
            ->addTag('kernel.cache_warmer');
        $builder->register(ErrorListener::class, ErrorListener::class)
            ->setArguments(['%kernel.build_dir%', '%kernel.cache_dir%', '%kernel.project_dir%'])
            // First to see the exception, so that no listener of the app can hide it; the report waits for the response, whose status says whether it was a failure.
            ->addTag('kernel.event_listener', ['event' => 'kernel.exception', 'method' => 'onException', 'priority' => 2048])
            ->addTag('kernel.event_listener', ['event' => 'kernel.response', 'method' => 'onResponse', 'priority' => -1024])
            ->addTag('kernel.event_listener', ['event' => 'console.error', 'method' => 'onConsoleError'])
            // After Symfony's own listener has said whether it will try the message again. Without Messenger the event never comes.
            ->addTag('kernel.event_listener', ['event' => 'Symfony\\Component\\Messenger\\Event\\WorkerMessageFailedEvent', 'method' => 'onMessageFailed', 'priority' => -1024]);
    }
}
