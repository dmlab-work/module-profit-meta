<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Test\Unit\Model\Payload;

use DmLab\ProfitCore\Api\AttributionInterface;
use DmLab\ProfitCore\Api\ConversionInterface;
use DmLab\ProfitCore\Api\CustomerDataInterface;
use DmLab\ProfitCore\Api\SendResult;
use DmLab\ProfitMeta\Model\Payload\EventBuilder;
use DmLab\ProfitMeta\Test\Fake\Meta;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class EventBuilderTest extends TestCase
{
    private const TIME = 1766398530;
    private const FBC = 'fb.1.1554763741205.AbCdEfGhIjKlMnOpQrStUvWxYz1234567890';
    private const FBP = 'fb.1.1558571054389.1098115397';

    /**
     * @param array $data Values that differ from a complete message
     * @param int $age Seconds since the order
     * @param bool $isTest
     * @return array|SendResult
     */
    private function build(array $data = [], int $age = 60, bool $isTest = false): array|SendResult
    {
        $expected = Meta::file('event');
        $data += [
            'click' => null, 'clickTime' => null, 'cookies' => ['_fbc' => self::FBC, '_fbp' => self::FBP],
            'consent' => [], 'agent' => 'Mozilla/5.0', 'ip' => '203.0.113.7', 'value' => 12.34, 'currency' => 'EUR',
            'email' => $expected['user_data']['em'][0], 'phone' => $expected['user_data']['ph'][0], 'store' => 3,
        ];
        $attribution = $this->createStub(AttributionInterface::class);
        $attribution->method('getClickId')->willReturnCallback(
            static fn (string $param): ?string => $param === 'fbclid' ? $data['click'] : null
        );
        $attribution->method('getClickTime')->willReturnCallback(
            static fn (string $param): ?int => $param === 'fbclid' ? $data['clickTime'] : null
        );
        $attribution->method('getCookie')->willReturnCallback(
            static fn (string $name): ?string => $data['cookies'][$name] ?? null
        );
        $attribution->method('getConsent')->willReturnCallback(
            static fn (string $signal): string => $data['consent'][$signal] ?? 'granted'
        );
        $attribution->method('getUserAgent')->willReturn($data['agent']);
        $attribution->method('getIp')->willReturn($data['ip']);
        $customer = $this->createStub(CustomerDataInterface::class);
        $customer->method('getEmailHash')->willReturn($data['email']);
        $customer->method('getPhoneHash')->willReturn($data['phone']);
        $conversion = $this->createStub(ConversionInterface::class);
        $conversion->method('getConversionId')->willReturn('3-000000123');
        $conversion->method('getStoreId')->willReturn($data['store']);
        $conversion->method('getOccurredAt')->willReturn(new \DateTimeImmutable('@' . self::TIME));
        $conversion->method('getValue')->willReturn($data['value']);
        $conversion->method('getCurrency')->willReturn($data['currency']);
        $conversion->method('getAttribution')->willReturn($attribution);
        $conversion->method('getCustomerData')->willReturn($customer);

        return (new EventBuilder($this->stores()))->build($conversion, self::TIME + $age, $isTest);
    }

    private function stores(): StoreManagerInterface
    {
        $stores = [];
        $views = [3 => ['https://shop.example/', 'en', false], 4 => ['https://shop.example/', 'de', true]];
        foreach ($views as $id => $data) {
            $stores[$id] = $this->createStub(Store::class);
            $stores[$id]->method('getBaseUrl')->willReturnCallback(
                static fn (string $type, ?bool $isSecure): string => $type === 'web' && $isSecure ? $data[0] : ''
            );
            $stores[$id]->method('getCode')->willReturn($data[1]);
            $stores[$id]->method('isUseStoreInUrl')->willReturn($data[2]);
        }
        $manager = $this->createStub(StoreManagerInterface::class);
        $manager->method('getStore')->willReturnCallback(static fn (int $id): Store => $stores[$id]);

        return $manager;
    }

    private static function assertResult(string $expected, mixed $result, string $message = ''): void
    {
        self::assertInstanceOf(SendResult::class, $result, $message);
        self::assertSame($expected, $result->outcome . ' ' . $result->reason, $message);
    }

    public function testAnEventWithEveryIdentifier(): void
    {
        self::assertEquals(Meta::file('event'), $this->build());
        self::assertSame(0.0, $this->build(['value' => 0.0])['custom_data']['value']);
        self::assertSame('OrderProfitTest', $this->build([], 60, true)['event_name']);
    }

    public function testWhatIsSwitchedOffIsLeftOut(): void
    {
        self::assertSame(
            ['fbp' => self::FBP, 'client_user_agent' => 'Mozilla/5.0'],
            $this->build(
                ['cookies' => ['_fbp' => self::FBP], 'ip' => null, 'email' => null, 'phone' => null]
            )['user_data']
        );
    }

    public function testTheAddressOfTheStoreView(): void
    {
        self::assertSame(
            'https://shop.example/de/checkout/onepage/success/',
            $this->build(['store' => 4])['event_source_url']
        );
    }

    public function testTheLaterClick(): void
    {
        $cookie = ['_fbc' => 'fb.1.1766000000500.cookie'];
        $cases = [
            'only the cookie' => [['cookies' => $cookie], 'fb.1.1766000000500.cookie'],
            'only the landing page' => [
                ['click' => 'Ab_C-1', 'clickTime' => 1766000000, 'cookies' => []], 'fb.1.1766000000000.Ab_C-1',
            ],
            'the cookie is later' => [
                ['click' => 'Ab', 'clickTime' => 1766000000, 'cookies' => $cookie], 'fb.1.1766000000500.cookie',
            ],
            'the landing page is later' => [
                ['click' => 'Ab', 'clickTime' => 1766000001, 'cookies' => $cookie], 'fb.1.1766000001000.Ab',
            ],
            'the cookie has the same click' => [
                ['click' => 'cookie', 'clickTime' => 1766000001, 'cookies' => $cookie], 'fb.1.1766000000500.cookie',
            ],
            'an ID with the same beginning is another click' => [
                ['click' => 'cook', 'clickTime' => 1766000001, 'cookies' => $cookie], 'fb.1.1766000001000.cook',
            ],
            'the cookie is damaged' => [
                ['click' => 'Ab', 'clickTime' => 1766000000, 'cookies' => ['_fbc' => 'fb.1.x.cookie']],
                'fb.1.1766000000000.Ab',
            ],
        ];
        foreach ($cases as $name => [$data, $expected]) {
            self::assertSame($expected, $this->build($data)['user_data']['fbc'] ?? null, $name);
        }
    }

    public function testDamagedCookiesAreIgnored(): void
    {
        $values = ['x', 'fb.1.123', 'fb.1.123.', 'fb.12.123.a', 'ga.1.123.a', "fb.1.123.a\n", 'fb.1.123.a b',
            'fb.1.1234567890123456.a'];
        foreach ($values as $value) {
            $event = $this->build(['cookies' => ['_fbc' => $value, '_fbp' => $value]]);
            self::assertSame([], array_intersect_key($event['user_data'], ['fbc' => 1, 'fbp' => 1]), $value);
            self::assertResult('reject invalid', $this->build(
                ['cookies' => ['_fbc' => $value, '_fbp' => $value], 'email' => null, 'phone' => null]
            ), $value);
        }
    }

    public function testConsent(): void
    {
        foreach (['ad_storage', 'ad_user_data', 'ad_personalization'] as $signal) {
            self::assertResult('skip consent_denied', $this->build(['consent' => [$signal => 'denied']]), $signal);
            self::assertIsArray($this->build(['consent' => [$signal => 'unknown']]), $signal);
        }
        self::assertIsArray($this->build(['consent' => ['analytics_storage' => 'denied']]));
    }

    public function testAnOrderIsSentForSevenDays(): void
    {
        self::assertIsArray($this->build([], 604799));
        self::assertResult('reject too_old', $this->build([], 604800));
    }

    public function testWhatMetaWouldRefuseIsNotSent(): void
    {
        foreach ([['agent' => null], ['currency' => 'eur'], ['currency' => ''], ['value' => -0.01]] as $case) {
            self::assertResult('reject invalid', $this->build($case), (string)json_encode($case));
        }
    }

    public function testAnOrderAheadOfTheClockIsSentWithTheCurrentTime(): void
    {
        foreach ([1 => self::TIME, 0 => self::TIME, -5 => self::TIME - 5] as $age => $time) {
            self::assertSame($time, $this->build([], $age)['event_time'] ?? null, (string)$age);
        }
    }
}
