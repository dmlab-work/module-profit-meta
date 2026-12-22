<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Model\Api;

/**
 * Answer of Meta, or none. The texts of its errors are left out: they can repeat values.
 */
class Response
{
    private const TRACE_ID = '/^[A-Za-z0-9_-]{1,64}$/D';

    /**
     * @param int $status HTTP status; 0 without an answer
     * @param array|null $body Decoded JSON; null for anything else
     * @param int $curlError cURL error number; 0 = none or unknown
     */
    public function __construct(
        public readonly int $status,
        public readonly ?array $body = null,
        public readonly int $curlError = 0
    ) {
    }

    /**
     * Code of the error.
     *
     * @return int|null
     */
    public function getErrorCode(): ?int
    {
        return $this->getNumber('code');
    }

    /**
     * Its more exact code.
     *
     * @return int|null
     */
    public function getErrorSubcode(): ?int
    {
        return $this->getNumber('error_subcode');
    }

    /**
     * ID by which the support of Meta finds the request; empty without one.
     *
     * @return string
     */
    public function getTraceId(): string
    {
        $id = $this->body['error']['fbtrace_id'] ?? null;

        return is_string($id) && preg_match(self::TRACE_ID, $id) === 1 ? $id : '';
    }

    /**
     * Number in the error.
     *
     * @param string $name
     * @return int|null
     */
    private function getNumber(string $name): ?int
    {
        $number = $this->body['error'][$name] ?? null;

        return is_int($number) ? $number : null;
    }
}
