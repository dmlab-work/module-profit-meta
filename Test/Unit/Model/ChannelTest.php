<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Test\Unit\Model;

use DmLab\ProfitCore\Api\AttributionInterface;
use DmLab\ProfitCore\Api\ConversionInterface;
use DmLab\ProfitCore\Api\CustomerDataInterface;
use DmLab\ProfitCore\Api\SendResult;
use DmLab\ProfitMeta\Model\Api\FailureLog;
use DmLab\ProfitMeta\Model\Api\ResultMapper;
use DmLab\ProfitMeta\Model\Channel;
use DmLab\ProfitMeta\Model\Config;
use DmLab\ProfitMeta\Model\Payload\EventBuilder;
use DmLab\ProfitMeta\Test\Fake\MemoryLogger;
use DmLab\ProfitMeta\Test\Fake\Meta;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class ChannelTest extends TestCase
{
    private const TOKEN = 'EAAsecret-token';
    private const CLICK = 'secret-click';
    private const DATASET = '123456789012345';

    /**
     * @var Meta|null
     */
    private ?Meta $meta = null;

    /**
     * @var MemoryLogger|null
     */
    private ?MemoryLogger $logger = null;

    /**
     * @var array Return values of the settings by method
     */
    private array $settings = [];

    protected function setUp(): void
    {
        $this->meta = new Meta();
        $this->logger = new MemoryLogger();
        $this->settings = [
            'isEnabled' => true, 'isComplete' => true, 'isTestMode' => false, 'getDatasetId' => self::DATASET,
            'getAccessToken' => self::TOKEN, 'getTestEventCode' => 'TEST123', 'isIpSent' => false,
            'isEmailSent' => true, 'isPhoneSent' => false,
        ];
    }

    /**
     * Whatever a test did, the log holds nothing secret or personal and the token is in no address of an event.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $log = implode("\n", $this->logger?->lines ?? []);
        foreach (['secret', self::DATASET, 'https:', 'access_token', '203.0.113.7', 'Mozilla'] as $secret) {
            self::assertStringNotContainsString($secret, $log);
        }
        foreach ($this->meta?->requests() ?? [] as $request) {
            if ($request->getMethod() === 'POST') {
                self::assertStringNotContainsString(self::TOKEN, (string)$request->getUri());
            }
        }
    }

    private function channel(): Channel
    {
        $config = $this->createStub(Config::class);
        foreach ($this->settings as $method => $value) {
            $config->method($method)->willReturn($value);
        }
        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturn('https://shop.example/');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);

        return new Channel(
            $config,
            new EventBuilder($stores),
            $this->meta->client(),
            new ResultMapper(),
            new FailureLog($this->logger)
        );
    }

    private function conversion(int $id, string $consent = 'granted'): ConversionInterface
    {
        $attribution = $this->createStub(AttributionInterface::class);
        $attribution->method('getClickId')->willReturn(self::CLICK);
        $attribution->method('getClickTime')->willReturn(1766000000);
        $attribution->method('getUserAgent')->willReturn('Mozilla/5.0');
        $attribution->method('getIp')->willReturn('203.0.113.7');
        $attribution->method('getConsent')->willReturn($consent);
        $conversion = $this->createStub(ConversionInterface::class);
        $conversion->method('getConversionId')->willReturn('1-' . $id);
        $conversion->method('getOccurredAt')->willReturn(new \DateTimeImmutable('-1 hour'));
        $conversion->method('getValue')->willReturn(12.34);
        $conversion->method('getCurrency')->willReturn('EUR');
        $conversion->method('getAttribution')->willReturn($attribution);
        $conversion->method('getCustomerData')->willReturn($this->createStub(CustomerDataInterface::class));

        return $conversion;
    }

    /**
     * @param int ...$ids
     * @return ConversionInterface[]
     */
    private function batch(int ...$ids): array
    {
        return array_map(fn (int $id): ConversionInterface => $this->conversion($id), array_combine($ids, $ids));
    }

    /**
     * @param SendResult[] $results
     * @return string[]
     */
    private static function format(array $results): array
    {
        return array_map(
            static fn (SendResult $result): string => trim(
                $result->outcome . ' ' . $result->reason . ' ' . $result->providerCode
            ),
            $results
        );
    }

    public function testPolicy(): void
    {
        $channel = $this->channel();
        self::assertSame(['meta', 'Meta'], [$channel->getCode(), $channel->getLabel()]);
        $policy = $channel->getPolicy(1);
        self::assertSame(
            [true, false, 'ads', ['fbclid'], ['_fbc', '_fbp'], ['_fbp'], ['user_agent'],
                ['click.fbclid', 'cookie._fbc', 'cookie._fbp', 'email', 'phone'],
                ['ad_storage', 'ad_user_data', 'ad_personalization']],
            [$policy->enabled, $policy->testMode, $policy->kind, $policy->urlParams, $policy->cookies,
                $policy->browserCookies, $policy->requiredAll, $policy->requiredAny, $policy->consentSignals]
        );
        self::assertSame(
            [true, false, false, true, 'basic', 'digits'],
            [$policy->email, $policy->phone, $policy->ip, $policy->userAgent, $policy->emailProfile,
                $policy->phoneProfile]
        );
        self::assertSame(
            [601200, 0, 169200, 0, 0, 0, 1, self::DATASET],
            [$policy->maxAgeSeconds, $policy->correctionMaxAgeSeconds, $policy->dedupSeconds,
                $policy->correctionDedupSeconds, $policy->sendDelaySeconds, $policy->confirmDelaySeconds,
                $policy->batchSize, $policy->destination]
        );
        $this->settings = ['isEnabled' => false, 'isComplete' => false, 'isTestMode' => true, 'isIpSent' => true,
            'isEmailSent' => false, 'isPhoneSent' => true] + $this->settings;
        $policy = $this->channel()->getPolicy(1);
        self::assertSame(
            [false, true, true, false, true, ''],
            [$policy->enabled, $policy->testMode, $policy->ip, $policy->email, $policy->phone, $policy->destination]
        );
    }

    public function testEveryOrderHasItsRequest(): void
    {
        $this->meta->receive(2);
        $batch = $this->batch(7, 9);
        $batch[8] = $this->conversion(8, 'denied');
        self::assertSame(
            [7 => 'ok', 9 => 'ok', 8 => 'skip consent_denied'],
            self::format($this->channel()->send($batch, 1))
        );
        self::assertSame(['1-7', '1-9'], array_column($this->meta->events(), 'event_id'));
        self::assertSame(['OrderProfit', 'OrderProfit'], array_column($this->meta->events(), 'event_name'));
        self::assertSame(
            ['data', 'access_token'],
            array_keys($this->meta->forms()[0]),
            'no test event code outside of the test mode'
        );
        self::assertSame(
            '/v27.0/' . self::DATASET . '/events',
            $this->meta->requests()[0]->getUri()->getPath()
        );
        self::assertSame([], $this->logger->lines);
    }

    public function testTestModeUsesAnotherEvent(): void
    {
        $this->settings['isTestMode'] = true;
        $this->meta->receive();
        self::assertSame([7 => 'ok'], self::format($this->channel()->send($this->batch(7), 1)));
        self::assertSame('TEST123', $this->meta->forms()[0]['test_event_code']);
        self::assertSame('OrderProfitTest', $this->meta->events()[0]['event_name']);

        $this->settings['getTestEventCode'] = '';
        self::assertSame(
            [7 => 'reject incomplete', 8 => 'reject incomplete'],
            self::format($this->channel()->send($this->batch(7, 8), 1))
        );
        self::assertCount(1, $this->meta->requests());
    }

    public function testARefusedEventDoesNotHoldUpTheOthers(): void
    {
        $this->meta->refuse(100)->refuse(2, 500)->answer(503)->refuse(999)->receive();
        self::assertSame(
            [1 => 'reject invalid 100', 2 => 'retry http_error 2', 3 => 'unknown http_error',
                4 => 'reject rejected OTHER', 5 => 'ok'],
            self::format($this->channel()->send($this->batch(1, 2, 3, 4, 5), 1))
        );
        self::assertCount(4, $this->logger->lines);
    }

    public function testWithoutATokenNothingIsSent(): void
    {
        foreach (['getAccessToken', 'getDatasetId'] as $setting) {
            $this->setUp();
            $this->settings[$setting] = '';
            self::assertSame([7 => 'retry auth'], self::format($this->channel()->send($this->batch(7), 1)));
            self::assertSame([], $this->meta->requests());
        }
    }

    public function testAFailureIsLoggedWithCodesOnly(): void
    {
        $this->meta->answer(400, Meta::file('error-190'))->fail(28)->answer(400, ['error' => [
            'code' => 100, 'message' => 'secret', 'error_user_msg' => 'secret', 'error_subcode' => 'secret',
            'fbtrace_id' => 'a secret',
        ]]);
        $channel = $this->channel();
        foreach ([7, 8, 9] as $id) {
            $channel->send($this->batch($id), 2);
        }
        self::assertSame(
            [
                'warning Meta, store view 2: an event failed: HTTP status 400, cURL error 0, code 190, subcode 460, '
                    . 'trace ID EJplcsCHuLu; order ID 7',
                'warning Meta, store view 2: an event failed: HTTP status 0, cURL error 28, code -, subcode -, '
                    . 'trace ID -; order ID 8',
                'warning Meta, store view 2: an event failed: HTTP status 400, cURL error 0, code 100, subcode -, '
                    . 'trace ID -; order ID 9',
            ],
            $this->logger->lines
        );
    }

    public function testConnection(): void
    {
        $this->meta->answer(200, Meta::file('dataset-quality'))->answer(400, Meta::file('error-190'));
        self::assertSame(['ok'], self::format([$this->channel()->testConnection(1)]));
        self::assertSame(['retry auth 190'], self::format([$this->channel()->testConnection(1)]));
        self::assertSame(
            ['warning Meta, store view 1: the connection test failed: HTTP status 400, cURL error 0, code 190, '
                . 'subcode 460, trace ID EJplcsCHuLu'],
            $this->logger->lines
        );
        self::assertSame(['GET', 'GET'], array_map(
            static fn ($request): string => $request->getMethod(),
            $this->meta->requests()
        ));

        foreach ([['isComplete' => false], ['isTestMode' => true, 'getTestEventCode' => '']] as $settings) {
            $this->settings = $settings + $this->settings;
            self::assertSame(['reject incomplete'], self::format([$this->channel()->testConnection(1)]));
            $this->settings['isComplete'] = true;
        }
        self::assertCount(2, $this->meta->requests());
    }
}
