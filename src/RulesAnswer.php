<?php

declare(strict_types=1);

namespace RunResq\Php;

use RunResq\Php\Core\Contracts\RelayTransport;
use RunResq\Php\Core\Transport\Result;

/** Passes the rules request on and keeps the hub's answer, so that one call both stores the rules and says why they could not be had. */
final class RulesAnswer implements RelayTransport
{
    public ?Result $answer = null;

    public function __construct(private readonly RelayTransport $inner) {}

    public function config(): Result
    {
        return $this->answer = $this->inner->config();
    }

    public function submitReport(array $report, string $idempotencyKey): Result
    {
        return $this->inner->submitReport($report, $idempotencyKey);
    }
}
