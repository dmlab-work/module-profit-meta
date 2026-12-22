<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Model\Api;

use Psr\Log\LoggerInterface;

/**
 * One line per request that failed: codes and the order ID, never a text or a value of Meta.
 */
class FailureLog
{
    /**
     * @param LoggerInterface $logger
     */
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /**
     * A request Meta refused or did not answer.
     *
     * @param string $action
     * @param Response $response
     * @param int $storeId
     * @param int|null $orderId
     * @return void
     */
    public function add(string $action, Response $response, int $storeId, ?int $orderId = null): void
    {
        $this->logger->warning(sprintf(
            'Meta, store view %d: %s failed: HTTP status %d, cURL error %d, code %s, subcode %s, trace ID %s%s',
            $storeId,
            $action,
            $response->status,
            $response->curlError,
            $response->getErrorCode() ?? '-',
            $response->getErrorSubcode() ?? '-',
            $response->getTraceId() ?: '-',
            $orderId === null ? '' : '; order ID ' . $orderId
        ));
    }
}
