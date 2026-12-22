<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Test\Integration;

use DmLab\ProfitCore\Model\Channel\ChannelPool;
use DmLab\ProfitMeta\Model\Api\Client;
use DmLab\ProfitMeta\Model\Channel;
use DmLab\ProfitMeta\Model\Config;
use DmLab\ProfitMeta\Test\Fake\Meta;
use Magento\Config\Model\Config\Factory;
use Magento\Config\Model\Config\TypePool;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\TestFramework\TestCase\AbstractBackendController;

/**
 * Settings and the connection test in the admin.
 */
#[AppArea('adminhtml')]
class AdminTest extends AbstractBackendController
{
    private const TOKEN = 'EAAadmin-test-token';

    protected function tearDown(): void
    {
        parent::tearDown();
        Bootstrap::getObjectManager()->get(ReinitableConfigInterface::class)->reinit();
    }

    /**
     * Save fields of the group the way the form does.
     *
     * @param array $values
     * @return void
     */
    private function save(array $values): void
    {
        $this->_objectManager->get(Factory::class)->create(['data' => [
            'section' => 'dmlab_profit', 'website' => null, 'store' => null,
            'groups' => ['meta' => ['fields' => array_map(
                static fn ($value): array => ['value' => $value],
                $values
            )]],
        ]])->save();
        $this->_objectManager->get(ReinitableConfigInterface::class)->reinit();
    }

    private function saveAll(): void
    {
        $this->save(['enabled' => '1', 'dataset_id' => ' 123456789012345', 'access_token' => ' ' . self::TOKEN . ' ']);
    }

    /**
     * Stored text of the token; empty without one.
     *
     * @return string
     */
    private function storedToken(): string
    {
        $resource = $this->_objectManager->get(ResourceConnection::class);

        return (string)$resource->getConnection()->fetchOne(
            $resource->getConnection()->select()
                ->from($resource->getTableName('core_config_data'), ['value'])
                ->where('path = ?', Config::XML_PATH_ACCESS_TOKEN)
        );
    }

    public function testTheTokenIsStoredEncryptedAndKept(): void
    {
        $this->saveAll();
        $stored = $this->storedToken();
        self::assertNotSame('', $stored);
        self::assertStringNotContainsString(self::TOKEN, $stored);
        $config = $this->_objectManager->create(Config::class);
        self::assertSame(
            ['123456789012345', self::TOKEN, true],
            [$config->getDatasetId(1), $config->getAccessToken(1), $config->isEnabled(1)]
        );

        $this->save(['dataset_id' => '99999', 'access_token' => '******']);
        self::assertSame($stored, $this->storedToken());
        self::assertSame('99999', $this->_objectManager->create(Config::class)->getDatasetId(1));

        $this->save(['access_token' => '']);
        self::assertFalse($this->_objectManager->create(Config::class)->isEnabled(1));
    }

    public function testAnInvalidDatasetIdIsRefused(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('A dataset ID has 5 to 20 digits. Copy it from Events Manager.');
        $this->save(['dataset_id' => 'My pixel']);
    }

    public function testThePageNeverShowsTheToken(): void
    {
        $this->saveAll();
        $this->dispatch('backend/admin/system_config/edit/section/dmlab_profit');
        $body = html_entity_decode($this->getResponse()->getBody(), ENT_QUOTES | ENT_HTML5);
        self::assertStringContainsString('groups[meta][fields][access_token][value]', $body);
        self::assertStringNotContainsString($this->storedToken(), $body);
        self::assertStringNotContainsString(self::TOKEN, $body);

        $types = $this->_objectManager->get(TypePool::class);
        foreach ([TypePool::TYPE_SENSITIVE, TypePool::TYPE_ENVIRONMENT] as $type) {
            self::assertTrue($types->isPresent(Config::XML_PATH_ACCESS_TOKEN, $type));
        }
    }

    public function testConnectionTest(): void
    {
        $classes = [ChannelPool::class, Channel::class, Client::class . '\Proxy', Client::class];
        foreach ($classes as $class) {
            $this->_objectManager->removeSharedInstance($class);
        }
        $meta = new Meta();
        $this->_objectManager->addSharedInstance($meta->client(), Client::class);
        try {
            self::assertSame([false, 'The settings are not complete.'], $this->connect());
            self::assertSame([], $meta->requests(), 'nothing is saved yet');

            $this->saveAll();
            $meta->answer(200, Meta::file('dataset-quality'))->answer(400, Meta::file('error-190'))->refuse(100);
            self::assertSame([true, 'The connection works.'], $this->connect());
            self::assertSame(
                [false, 'The provider refuses the access data. Check the keys and permissions. (190)'],
                $this->connect()
            );
            self::assertSame(
                [false, 'The provider refuses the settings. Check the IDs. (100)'],
                $this->connect()
            );
            parse_str($meta->requests()[0]->getUri()->getQuery(), $query);
            self::assertSame(['123456789012345', self::TOKEN], [$query['dataset_id'], $query['access_token']]);
        } finally {
            foreach ($classes as $class) {
                $this->_objectManager->removeSharedInstance($class);
            }
        }
    }

    /**
     * Press the button in the default scope.
     *
     * @return array Success and message
     */
    private function connect(): array
    {
        $this->getRequest()->setMethod(HttpRequest::METHOD_POST)
            ->setParams(['channel' => 'meta', 'store' => '', 'website' => '']);
        $this->getResponse()->clearBody();
        $this->dispatch('backend/dmlab_profit/channel/test');

        return array_values(json_decode($this->getResponse()->getBody(), true));
    }
}
