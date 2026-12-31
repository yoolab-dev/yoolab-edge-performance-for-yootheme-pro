<?php

declare(strict_types=1);

namespace EdgePerf\Tests\Doubles;

use EdgePerf\Profile\WriteBudget;

/** A write budget that allows a fixed number of writes. */
final class FixedBudget implements WriteBudget
{
    public function __construct(private int $left) {}

    public function take(): bool
    {
        return $this->left-- > 0;
    }
}
