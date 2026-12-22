<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Test\Unit\Model\Api;

use DmLab\ProfitCore\Api\SendResult;
use DmLab\ProfitMeta\Model\Api\Response;
use DmLab\ProfitMeta\Model\Api\ResultMapper;
use DmLab\ProfitMeta\Test\Fake\Meta;
use PHPUnit\Framework\TestCase;

class ResultMapperTest extends TestCase
{
    private static function format(SendResult $result): string
    {
        return implode(' ', [
            $result->outcome, $result->reason ?: '-', $result->providerCode ?? '-', $result->httpStatus ?? '-',
        ]);
    }

    private static function event(int $status, ?array $body = null, int $curlError = 0): string
    {
        return self::format((new ResultMapper())->mapEvent(new Response($status, $body, $curlError)));
    }

    public function testAnEventIsSentOnlyWhenMetaCountsIt(): void
    {
        self::assertSame('ok - - 200', self::event(200, Meta::file('received')));
        self::assertSame('ok - - 201', self::event(201, ['events_received' => 1]));
        foreach ([null, [], ['events_received' => 0], ['events_received' => 'x']] as $index => $body) {
            self::assertSame('unknown other - 200', self::event(200, $body), "$index");
        }
    }

    public function testEveryCode(): void
    {
        $expected = [
            'retry http_error' => [1, 2],
            'retry auth' => [3, 10, 102, 190, 200],
            'retry rate_limited' => [4, 17, 32, 341, 368, 613, 80004],
            'reject invalid' => [100],
        ];
        $codes = ['OTHER'];
        foreach ($expected as $result => $numbers) {
            foreach ($numbers as $number) {
                self::assertSame("$result $number 400", self::event(400, ['error' => ['code' => $number]]));
                $codes[] = (string)$number;
            }
        }
        self::assertEqualsCanonicalizing(ResultMapper::CODES, $codes);
        self::assertSame('retry auth 190 400', self::event(400, Meta::file('error-190')));
        self::assertSame('retry rate_limited 32 403', self::event(403, Meta::file('error-32')));
        foreach ([201, 299] as $number) {
            self::assertSame('retry auth 200 403', self::event(403, ['error' => ['code' => $number]]));
        }
        foreach ([0, 199, 300, 506] as $number) {
            self::assertSame('reject rejected OTHER 400', self::event(400, ['error' => ['code' => $number]]));
        }
        self::assertSame('retry http_error 2 500', self::event(500, ['error' => ['code' => 2]]), 'not the status');
        self::assertSame('retry auth 190 200', self::event(200, ['error' => ['code' => 190]]));
    }

    public function testAnswersWithoutACode(): void
    {
        $cases = [
            'retry auth - 401' => [401, null],
            'retry rate_limited - 429' => [429, null],
            'retry http_error - 403' => [403, null],
            'retry http_error - 400' => [400, ['error' => ['code' => 'x']]],
            'retry http_error - 404' => [404, ['error' => 'x']],
            'unknown http_error - 408' => [408, null],
            'unknown http_error - 503' => [503, null],
            'unknown http_error - 302' => [302, null],
            'retry network - -' => [0, null, 7],
            'unknown timeout - -' => [0, null, 28],
            'unknown network - -' => [0, null, 56],
        ];
        foreach ($cases as $expected => $answer) {
            self::assertSame($expected, self::event(...$answer));
        }
        self::assertSame('retry network - -', self::event(0, null, 6));
        self::assertSame('unknown network - -', self::event(0));
        self::assertSame('retry rate_limited OTHER 429', self::event(429, ['error' => ['code' => 99]]));
    }

    public function testARead(): void
    {
        $cases = [
            'ok - - 200' => new Response(200, Meta::file('dataset-quality')),
            'unknown other - 200' => new Response(200),
            'retry auth 190 400' => new Response(400, Meta::file('error-190')),
            'reject invalid 100 200' => new Response(200, ['error' => ['code' => 100]]),
            'unknown timeout - -' => new Response(0, null, 28),
        ];
        foreach ($cases as $expected => $response) {
            self::assertSame($expected, self::format((new ResultMapper())->mapRead($response)));
        }
        self::assertSame(
            'ok - - 200',
            self::format((new ResultMapper())->mapRead(new Response(200, []))),
            'a dataset without events'
        );
    }
}
