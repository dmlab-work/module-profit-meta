<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Test\Unit\Model\Api;

use DmLab\ProfitMeta\Test\Fake\Meta;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\TestCase;

class ClientTest extends TestCase
{
    public function testAnEventIsAFormWithoutTheTokenInTheAddress(): void
    {
        $meta = (new Meta())->receive(2);
        $client = $meta->client();
        $response = $client->sendEvent('12345', ['event_source_url' => 'https://a.test/ü', 'value' => 12.34], 'a&b=c');
        self::assertSame([200, 1, 0], [$response->status, $response->body['events_received'], $response->curlError]);
        $client->sendEvent('12345', [], 'token', 'TEST123');

        [$first] = $meta->requests();
        self::assertSame(
            ['POST', 'https://graph.test/v27.0/12345/events', 'application/x-www-form-urlencoded'],
            [$first->getMethod(), (string)$first->getUri(), $first->getHeaderLine('Content-Type')]
        );
        [$form, $test] = $meta->forms();
        self::assertSame(
            ['data' => [['event_source_url' => 'https://a.test/ü', 'value' => 12.34]], 'access_token' => 'a&b=c'],
            $form
        );
        self::assertSame('TEST123', $test['test_event_code']);
        foreach ($meta->options() as $options) {
            self::assertSame(
                [5, 10, false, false, true],
                [$options['connect_timeout'], $options['timeout'], $options['allow_redirects'],
                    $options['http_errors'], $options['verify']]
            );
        }
    }

    public function testTheDatasetIsOnlyRead(): void
    {
        $meta = (new Meta())->answer(200, Meta::file('dataset-quality'));
        $meta->client()->getDatasetQuality('12345', 'a&b');
        [$request] = $meta->requests();
        self::assertSame(['GET', '/v27.0/dataset_quality'], [$request->getMethod(), $request->getUri()->getPath()]);
        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame(
            ['dataset_id' => '12345', 'fields' => 'web{event_name}', 'access_token' => 'a&b'],
            $query
        );
    }

    public function testAnswersThatAreNoSuccess(): void
    {
        $meta = (new Meta())->refuse(190, 401)->answer(502, '<html>')->answer(200, '"text"')
            ->answer(302, '', ['Location' => 'https://elsewhere.test/']);
        $client = $meta->client();
        $answers = [];
        for ($i = 0; $i < 4; $i++) {
            $response = $client->sendEvent('12345', [], 'token');
            $answers[] = [$response->status, $response->body['error']['code'] ?? $response->body];
        }
        self::assertSame([[401, 190], [502, null], [200, null], [302, null]], $answers);
        self::assertCount(4, $meta->requests(), 'neither repeated nor redirected');
    }

    public function testNoAnswerKeepsTheErrorNumber(): void
    {
        $request = new Request('POST', Meta::API_URL);
        $meta = (new Meta())->fail(7)->fail(28)
            ->throw(new RequestException('partial', $request, null, null, ['errno' => 18]))
            ->throw(new RequestException('no context', $request))
            ->throw(new TransferException('other'));
        $client = $meta->client();
        foreach ([7, 28, 18, 0, 0] as $number) {
            $response = $client->sendEvent('12345', [], 'token');
            self::assertSame([0, null, $number], [$response->status, $response->body, $response->curlError]);
        }
    }
}
