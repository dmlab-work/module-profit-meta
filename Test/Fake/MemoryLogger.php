<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Test\Fake;

use Psr\Log\AbstractLogger;

/**
 * Keeps the log lines.
 */
class MemoryLogger extends AbstractLogger
{
    /**
     * @var string[]
     */
    public array $lines = [];

    /**
     * @param mixed $level
     * @param string|\Stringable $message
     * @param array $context
     * @return void
     */
    public function log($level, $message, array $context = []): void
    {
        $this->lines[] = $level . ' ' . $message . ($context ? ' ' . print_r($context, true) : '');
    }
}
