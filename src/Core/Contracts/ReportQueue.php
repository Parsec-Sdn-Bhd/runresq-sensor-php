<?php

declare(strict_types=1);

namespace RunResq\Php\Core\Contracts;

/** Reports that wait beside the event buffer (the widget's), sent by the same flush. */
interface ReportQueue
{
    public function drain(int $budgetSeconds): void;
}
