<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Test\Integration;

use DmLab\ProfitCore\Model\Attribution\Binder;
use DmLab\ProfitCore\Model\Attribution\Browser;
use DmLab\ProfitCore\Model\Attribution\Collector;
use DmLab\ProfitCore\Model\Attribution\StorageCookie;
use DmLab\ProfitCore\Model\Channel\ChannelPool;
use DmLab\ProfitCore\Test\Integration\OutboxTestCase;
use DmLab\ProfitMeta\Model\Api\Client;
use DmLab\ProfitMeta\Model\Api\FailureLog;
use DmLab\ProfitMeta\Model\Channel;
use DmLab\ProfitMeta\Model\Config;
use DmLab\ProfitMeta\Test\Fake\MemoryLogger;
use DmLab\ProfitMeta\Test\Fake\Meta;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Test\Fixture\Group as GroupFixture;
use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\Store\Test\Fixture\Website as WebsiteFixture;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;

/**
 * Orders on their way to a made-up Meta.
 */
#[AppArea('adminhtml'), DbIsolation(false)]
class MetaTest extends OutboxTestCase
{
    private const CONSENT_MODE = 'dmlab_profit/consent/mode';
    private const DATASET = '123456789012345';
    private const TOKEN = 'EAAintegration-token';
    private const CLICK = 'IwAR_integration-1';
    private const FBP = 'fb.1.1558571054389.1098115397';
    private const SIGNALS = ['ad_storage', 'ad_user_data', 'ad_personalization'];

    /**
     * @var Meta|null
     */
    private ?Meta $meta = null;

    /**
     * @var MemoryLogger|null
     */
    private ?MemoryLogger $logger = null;

    /**
     * @var array[]|null Settings to put back: path, value, scope type and code
     */
    private ?array $changed = null;

    /**
     * @var int|null Time of the click of every visit
     */
    private ?int $clickedAt = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->meta = new Meta();
        $this->logger = new MemoryLogger();
        $this->clickedAt = time() - 7200;
        $manager = Bootstrap::getObjectManager();
        foreach ([Channel::class, Client::class . '\Proxy'] as $class) {
            $manager->removeSharedInstance($class);
        }
        $manager->addSharedInstance($this->meta->client(), Client::class);
        $manager->addSharedInstance(new FailureLog($this->logger), FailureLog::class);
        $this->install([$this->get(Channel::class)]);
        $this->configure('base', self::DATASET);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach (array_reverse($this->changed ?? []) as [$path, $value, $scope, $code]) {
            $this->get(MutableScopeConfigInterface::class)->setValue($path, $value, $scope, $code);
        }
        foreach ([Channel::class, Client::class . '\Proxy', Client::class, FailureLog::class] as $class) {
            Bootstrap::getObjectManager()->removeSharedInstance($class);
        }
        $this->db()->delete('dmlab_profit_attribution');
    }

    /**
     * Change a setting until the end of the test.
     *
     * @param string $path
     * @param string $value
     * @param string $code
     * @param string $scope
     * @return void
     */
    private function setting(string $path, string $value, string $code = 'base', string $scope = 'website'): void
    {
        $config = $this->get(MutableScopeConfigInterface::class);
        $this->changed[] = [$path, $config->getValue($path, $scope, $code), $scope, $code];
        $config->setValue($path, $value, $scope, $code);
    }

    /**
     * Complete settings of a website.
     *
     * @param string $website
     * @param string $dataset
     * @return void
     */
    private function configure(string $website, string $dataset): void
    {
        $this->setting(Config::XML_PATH_ENABLED, '1', $website);
        $this->setting(Config::XML_PATH_DATASET_ID, $dataset, $website);
        $token = $this->get(EncryptorInterface::class)->encrypt(self::TOKEN);
        $this->setting(Config::XML_PATH_ACCESS_TOKEN, $token, $website);
    }

    /**
     * Visit with a click; all signals have the same state unless one is named.
     *
     * @param int $id
     * @param string $consent
     * @param string|null $signal The only one with this state, the others are granted
     * @return void
     */
    protected function visit(int $id, string $consent, ?string $signal = null): void
    {
        $value = fn (string $text): array => ['v' => $text, 't' => $this->clickedAt];
        $states = $signal === null
            ? array_fill_keys(self::SIGNALS, $consent)
            : [$signal => $consent] + array_fill_keys(self::SIGNALS, 'g');
        $this->db()->insertOnDuplicate('dmlab_profit_attribution', [
            'order_id' => $id, 'store_id' => 1, 'expires_at' => self::ago(-864000),
            'data' => json_encode([
                'click' => ['fbclid' => $value(self::CLICK)], 'cookie' => ['_fbp' => $value(self::FBP)],
                'ua' => $value('Browser'), 'ip' => $value('192.0.2.1'),
            ]),
            'consent' => json_encode(['ok' => true, 'n' => $this->clickedAt, 'cs' => $states]),
        ]);
    }

    public function testTheModuleRegistersItsChannel(): void
    {
        $channel = Bootstrap::getObjectManager()->create(ChannelPool::class)->get('meta');
        self::assertInstanceOf(Channel::class, $channel);
    }

    public function testAnOrderIsSentOnceAndNotCorrected(): void
    {
        $id = $this->message();
        self::assertSame(['pending', 60.0], $this->columns($id, ['status', 'value']));
        $this->meta->receive();
        self::assertSame(1, $this->dispatch());
        self::assertSame(['sent', 60.0], $this->columns($id, ['status', 'acked_value']));

        $order = $this->load($id);
        self::assertEquals(
            [
                'event_name' => 'OrderProfit',
                'event_time' => strtotime($order->getCreatedAt() . ' UTC'),
                'event_id' => '1-' . $order->getIncrementId(),
                'action_source' => 'website',
                'event_source_url' => 'http://localhost/checkout/onepage/success/',
                'user_data' => [
                    'fbc' => 'fb.1.' . $this->clickedAt . '000.' . self::CLICK,
                    'fbp' => self::FBP,
                    'client_user_agent' => 'Browser',
                ],
                'custom_data' => ['value' => 60, 'currency' => 'USD'],
            ],
            $this->meta->events()[0]
        );
        self::assertSame(self::TOKEN, $this->meta->forms()[0]['access_token']);
        self::assertSame('/v27.0/' . self::DATASET . '/events', $this->meta->requests()[0]->getUri()->getPath());

        $this->correct($id);
        self::assertSame(0, $this->dispatch());
        self::assertSame(['sent', 60.0], $this->columns($id, ['status', 'acked_value']));
        self::assertSame(['sent:'], $this->log($id));
        self::assertCount(1, $this->meta->requests());
        self::assertSame([], $this->logger->lines);
    }

    public function testARefusalOfAnySignalCountsInEveryMode(): void
    {
        foreach (self::SIGNALS as $signal) {
            $id = $this->message();
            $this->visit($id, 'd', $signal);
            $this->requeue($id);
            $this->calculate();
            $this->assertState('blocked', 'consent_denied', $id, $signal);
        }
        $this->setting(self::CONSENT_MODE, 'always', 'default', 'store');
        foreach (self::SIGNALS as $signal) {
            $id = $this->message();
            $this->visit($id, 'd', $signal);
            self::assertSame(1, $this->dispatch(), $signal);
            $this->assertState('skipped', 'consent_denied', $id, $signal);
        }
        $id = $this->message();
        $this->visit($id, 'd');
        $this->db()->update('dmlab_profit_attribution', ['store_id' => 0], ['order_id = ?' => $id]);
        self::assertSame(1, $this->dispatch());
        $this->assertState('skipped', 'consent_denied', $id, 'refused in another store view');
        self::assertSame([], $this->meta->requests());
    }

    public function testAnUnknownOutcomeIsRepeatedWhileMetaKnowsTheEvent(): void
    {
        $id = $this->message();
        $this->meta->fail(28)->receive();
        self::assertSame(1, $this->dispatch());
        $this->assertState('unknown', 'timeout', $id);
        $this->wait($id);
        self::assertSame(1, $this->dispatch());
        $this->assertState('sent', '', $id);
        [$first, $second] = $this->meta->events();
        self::assertSame($first, $second);

        $id = $this->message();
        $this->meta->fail(28);
        self::assertSame(1, $this->dispatch());
        $this->wait($id);
        $this->set($id, ['sent_at' => self::ago(47 * 3600 + 60)]);
        self::assertSame(0, $this->dispatch());
        self::assertSame('unknown', $this->columns($id, ['status'])[0]);
        self::assertCount(3, $this->meta->requests());
        self::assertCount(2, $this->logger->lines);
    }

    public function testAnOutageTouchesOneOrder(): void
    {
        [$first, $second] = [$this->message(), $this->message()];
        $this->set($first, ['available_at' => self::ago(10)]);
        $this->set($second, ['available_at' => self::ago(5)]);
        $this->meta->fail(28);
        self::assertSame(1, $this->dispatch());
        $this->assertState('unknown', 'timeout', $first);
        self::assertSame(['pending', null], $this->columns($second, ['status', 'sent_at']));

        $this->setting(Config::XML_PATH_TEST_MODE, '1');
        $this->setting(Config::XML_PATH_TEST_EVENT_CODE, 'TEST123');
        $third = $this->message();
        $this->meta->fail(7);
        self::assertSame(1, $this->dispatch());
        $this->assertState('skipped', 'test_mode', $second);
        $this->assertState('pending', '', $third, 'closed only after a request of its own');
        self::assertCount(2, $this->meta->requests());
    }

    public function testARepeatNeverGoesToAnotherDataset(): void
    {
        $id = $this->message();
        $this->meta->fail(28);
        $this->dispatch();
        $this->setting(Config::XML_PATH_DATASET_ID, '99999');
        $this->wait($id);
        self::assertSame(0, $this->dispatch());
        $this->assertState('unknown', 'destination_changed', $id);
        self::assertCount(1, $this->meta->requests());
    }

    public function testTestModeSendsNothingLater(): void
    {
        $this->setting(Config::XML_PATH_TEST_MODE, '1');
        $this->setting(Config::XML_PATH_TEST_EVENT_CODE, 'TEST123');
        $id = $this->message();
        $this->meta->receive();
        self::assertSame(1, $this->dispatch());
        $this->assertState('skipped', 'test_mode', $id);
        self::assertSame('TEST123', $this->meta->forms()[0]['test_event_code']);
        self::assertSame('OrderProfitTest', $this->meta->events()[0]['event_name']);

        $this->setting(Config::XML_PATH_TEST_MODE, '0');
        $this->requeue($id);
        $this->calculate();
        self::assertSame(0, $this->dispatch());
        $this->assertState('skipped', 'test_mode', $id);
    }

    public function testOptionalData(): void
    {
        foreach ([Config::XML_PATH_SEND_EMAIL, Config::XML_PATH_SEND_PHONE, Config::XML_PATH_SEND_IP] as $path) {
            $this->setting($path, '1');
        }
        $this->message(['customer_email' => 'Pat.Profit+shop@Gmail.com']);
        $this->meta->receive();
        $this->dispatch();
        self::assertEquals(
            [
                'em' => [hash('sha256', 'pat.profit+shop@gmail.com')],
                'ph' => [hash('sha256', '13345550100')],
                'client_ip_address' => '192.0.2.1',
            ],
            array_diff_key(
                $this->meta->events()[0]['user_data'],
                ['fbc' => 1, 'fbp' => 1, 'client_user_agent' => 1]
            )
        );
    }

    public function testAReturningVisitorIsFoundByTheBrowser(): void
    {
        $before = $_COOKIE;
        $old = time() - 100 * 86400;
        $click = 'fb.1.' . $old . '000.' . self::CLICK;
        $manager = Bootstrap::getObjectManager();
        $quote = $manager->get(QuoteFactory::class)->create()->setStoreId(1)->save();
        try {
            $_COOKIE = [
                $this->get(StorageCookie::class)->getName(1) => base64_encode((string)json_encode([
                    'v' => 1, 's' => 1, 't' => 'abcdefghijklmnopqrstu1', 'ok' => true, 'n' => time() - 60, 'c' => [],
                    'cs' => array_fill_keys(self::SIGNALS, 'g'),
                ])),
                '_fbc' => $click,
                '_fbp' => self::FBP,
                'dmlab_pk_1' => json_encode(
                    ['_fbc' => [hash('fnv1a32', $click), $old], '_fbp' => [hash('fnv1a32', self::FBP), $old]]
                ),
            ];
            $this->get(Http::class)->getServer()->set('HTTP_USER_AGENT', 'Browser');
            $manager->removeSharedInstance(Browser::class);
            $this->get(Collector::class)->collect($quote);
        } finally {
            $_COOKIE = $before;
        }
        $id = $this->message([], null);
        $this->assertState('blocked', 'no_attribution', $id);
        $this->get(Binder::class)->bind((int)$quote->getId(), $id);
        $this->calculate();
        $this->meta->receive();
        self::assertSame(1, $this->dispatch());
        self::assertSame(
            ['fbp' => self::FBP, 'client_user_agent' => 'Browser'],
            $this->meta->events()[0]['user_data']
        );
    }

    #[
        DataFixture(WebsiteFixture::class, ['code' => 'profit_meta_second'], 'website'),
        DataFixture(GroupFixture::class, ['website_id' => '$website.id$'], 'group'),
        DataFixture(StoreFixture::class, ['store_group_id' => '$group.id$'], 'second')
    ]
    public function testEveryWebsiteHasItsDataset(): void
    {
        $store = (int)DataFixtureStorageManager::getStorage()->get('second')->getId();
        $this->configure('profit_meta_second', '99999');
        $ids = [$this->message(), $this->message(['store_id' => $store])];
        $this->db()->update('dmlab_profit_attribution', ['store_id' => $store], ['order_id = ?' => $ids[1]]);
        $this->requeue($ids[1]);
        $this->calculate();
        $this->meta->receive(2);
        self::assertSame(2, $this->dispatch());

        $datasets = [];
        foreach ($this->meta->requests() as $index => $request) {
            $datasets[$this->meta->events()[$index]['event_id']] = $request->getUri()->getPath();
        }
        self::assertEquals(
            [
                '1-' . $this->load($ids[0])->getIncrementId() => '/v27.0/' . self::DATASET . '/events',
                $store . '-' . $this->load($ids[1])->getIncrementId() => '/v27.0/99999/events',
            ],
            $datasets
        );
    }
}
