<?php

declare(strict_types=1);

namespace RunResq\Php;

use RunResq\Php\Core\Contracts\Transport;
use RunResq\Php\Core\Transport\Result;

/**
 * Stands in for the events' transport while the client's privacy rules cannot be had: NOTHING leaves. It answers as the rules request was answered, so a refused key (401/403), an old version (426) and a
 * request to wait (429) are dealt with exactly as for events; any other answer is "no answer", which keeps the events and tries later.
 */
final class HeldTransport implements Transport
{
    public function __construct(private readonly Result $rulesAnswer) {}

    public function send(array $batch): Result
    {
        return in_array($this->rulesAnswer->status, [401, 403, 426, 429], true) ? $this->rulesAnswer : new Result(0);
    }
}
