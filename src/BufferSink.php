<?php

declare(strict_types=1);

namespace RunResq\Php;

use Closure;
use RunResq\Php\Core\Buffer\RingBuffer;
use RunResq\Php\Core\Capture\Pipeline;
use RunResq\Php\Core\Contracts\Counter;
use RunResq\Php\Core\Contracts\Sink;

/** Keeps the event on disk; sending it is {@see Sender}'s. */
final class BufferSink implements Sink
{
    /** @param  Closure(): void|null  $kept  told when an event is on disk */
    public function __construct(private readonly string $dir, private readonly Counter $counter, private readonly ?Closure $kept = null) {}

    public function deliver(array $event): void
    {
        if (! (new RingBuffer($this->dir))->push($event)) {
            $this->counter->increment(Pipeline::DROPPED);

            return;
        }
        if ($this->kept !== null) {
            ($this->kept)();
        }
    }
}
