<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Model\Api;

use DmLab\ProfitCore\Api\SendReason;
use DmLab\ProfitCore\Api\SendResult;

/**
 * Result of a request from the answer of Meta.
 */
class ResultMapper
{
    /**
     * Codes that may be logged; a permission error of 201 to 299 counts as 200.
     */
    public const CODES = ['1', '2', '3', '4', '10', '17', '32', '100', '102', '190', '200', '341', '368', '613',
        '80004', self::OTHER];

    private const OTHER = 'OTHER';
    private const PERMISSION = 200;
    private const INVALID_PARAMETER = 100;
    private const TEMPORARY = [1, 2];
    private const ACCESS = [3, 10, 102, 190, self::PERMISSION];
    private const LIMITS = [4, 17, 32, 341, 368, 613, 80004];

    private const COULD_NOT_RESOLVE_HOST = 6;
    private const COULD_NOT_CONNECT = 7;
    private const TIMED_OUT = 28;

    /**
     * Result of the event of a request.
     *
     * @param Response $response
     * @return SendResult
     */
    public function mapEvent(Response $response): SendResult
    {
        $received = $response->body['events_received'] ?? null;

        return $this->isSuccess($response) && is_int($received) && $received > 0
            ? SendResult::ok(null, $response->status)
            : $this->getFailure($response);
    }

    /**
     * Result of a request that only reads.
     *
     * @param Response $response
     * @return SendResult
     */
    public function mapRead(Response $response): SendResult
    {
        return $this->isSuccess($response) && $response->body !== null && !isset($response->body['error'])
            ? SendResult::ok(null, $response->status)
            : $this->getFailure($response);
    }

    /**
     * Whether the status is one of success.
     *
     * @param Response $response
     * @return bool
     */
    private function isSuccess(Response $response): bool
    {
        return $response->status >= 200 && $response->status < 300;
    }

    /**
     * What an answer without success means.
     *
     * @param Response $response
     * @return SendResult
     */
    private function getFailure(Response $response): SendResult
    {
        $status = $response->status;
        $number = $response->getErrorCode();
        $number = $number >= 200 && $number <= 299 ? self::PERMISSION : $number;
        $known = in_array((string)$number, self::CODES, true) ? (string)$number : self::OTHER;
        $code = $number === null ? null : $known;

        return match (true) {
            $status === 0 => match ($response->curlError) {
                self::COULD_NOT_RESOLVE_HOST, self::COULD_NOT_CONNECT => SendResult::retry(SendReason::NETWORK),
                self::TIMED_OUT => SendResult::unknown(SendReason::TIMEOUT),
                default => SendResult::unknown(SendReason::NETWORK),
            },
            $status === 429, in_array($number, self::LIMITS, true)
                => SendResult::retry(SendReason::RATE_LIMITED, $code, $status),
            in_array($number, self::ACCESS, true), $status === 401 && $number === null
                => SendResult::retry(SendReason::AUTH, $code, $status),
            in_array($number, self::TEMPORARY, true) => SendResult::retry(SendReason::HTTP_ERROR, $code, $status),
            $number === self::INVALID_PARAMETER => SendResult::reject(SendReason::INVALID, $code, $status),
            $number !== null => SendResult::reject(SendReason::REJECTED, $code, $status),
            $this->isSuccess($response) => SendResult::unknown(SendReason::OTHER, null, $status),
            // Not from the API itself. A 408 comes from something in between that may have passed the request on.
            $status >= 400 && $status < 500 && $status !== 408
                => SendResult::retry(SendReason::HTTP_ERROR, null, $status),
            default => SendResult::unknown(SendReason::HTTP_ERROR, null, $status),
        };
    }
}
