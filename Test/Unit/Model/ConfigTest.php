<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Test\Unit\Model;

use DmLab\ProfitMeta\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase
{
    /**
     * @param array $changes Values by path that differ from complete settings
     * @param array $scope Type and code of the scope that has them; store view 2 belongs to website 5
     * @return Config
     */
    private function config(array $changes = [], array $scope = ['website', 5]): Config
    {
        $values = $changes + [
            Config::XML_PATH_ENABLED => '1',
            Config::XML_PATH_DATASET_ID => '123456789012345',
            Config::XML_PATH_ACCESS_TOKEN => '0:3:' . strrev('EAAtoken'),
        ];
        $read = static fn (string $path, string $type, $code) => [$type, $code] === $scope
            ? $values[$path] ?? null
            : null;
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback($read);
        $scopeConfig->method('isSetFlag')->willReturnCallback(
            static fn (string $path, string $type, $code): bool => (bool)$read($path, $type, $code)
        );
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('decrypt')->willReturnCallback(
            static fn (string $text): string => strrev(substr($text, 4))
        );

        $stores = [];
        foreach ([0 => 0, 1 => 1, 2 => 5] as $storeId => $websiteId) {
            $stores[$storeId] = $this->createStub(StoreInterface::class);
            $stores[$storeId]->method('getWebsiteId')->willReturn($websiteId);
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);

        return new Config($scopeConfig, $encryptor, $storeManager);
    }

    public function testValues(): void
    {
        $config = $this->config([
            Config::XML_PATH_DATASET_ID => ' 123456789012345 ',
            Config::XML_PATH_ACCESS_TOKEN => '0:3:' . strrev(" EAAtoken\n"),
            Config::XML_PATH_TEST_MODE => '1',
            Config::XML_PATH_TEST_EVENT_CODE => ' TEST123 ',
            Config::XML_PATH_SEND_PHONE => '1',
        ]);
        self::assertSame(
            ['123456789012345', 'EAAtoken', 'TEST123'],
            [$config->getDatasetId(2), $config->getAccessToken(2), $config->getTestEventCode(2)]
        );
        self::assertSame(
            [true, true, false, false, true],
            [$config->isEnabled(2), $config->isTestMode(2), $config->isIpSent(2), $config->isEmailSent(2),
                $config->isPhoneSent(2)]
        );
        self::assertSame(
            [false, false, '', '', ''],
            [$config->isEnabled(1), $config->isTestMode(1), $config->getDatasetId(1), $config->getAccessToken(1),
                $config->getTestEventCode(1)]
        );
        $config = $this->config([Config::XML_PATH_SEND_IP => '1', Config::XML_PATH_SEND_EMAIL => '1']);
        self::assertSame(
            [true, true, false],
            [$config->isIpSent(2), $config->isEmailSent(2), $config->isPhoneSent(2)]
        );
    }

    public function testATokenFromAVariableIsNotEncrypted(): void
    {
        $config = $this->config([Config::XML_PATH_ACCESS_TOKEN => " EAAtoken\n"]);
        self::assertSame('EAAtoken', $config->getAccessToken(2));
        self::assertTrue($config->isEnabled(2));
    }

    public function testEnabledOnlyWhenComplete(): void
    {
        self::assertFalse($this->config([Config::XML_PATH_ENABLED => '0'])->isEnabled(2));
        self::assertTrue($this->config([Config::XML_PATH_ENABLED => '0'])->isComplete(2));
        $cases = [
            [Config::XML_PATH_DATASET_ID => null], [Config::XML_PATH_DATASET_ID => '1234'],
            [Config::XML_PATH_DATASET_ID => str_repeat('1', 21)], [Config::XML_PATH_DATASET_ID => '12345/events'],
            [Config::XML_PATH_ACCESS_TOKEN => ''], [Config::XML_PATH_ACCESS_TOKEN => ' '],
            [Config::XML_PATH_ACCESS_TOKEN => "\x01damaged\xff"],
            [Config::XML_PATH_ACCESS_TOKEN => "0:3:\x01damaged\xff"],
        ];
        foreach ($cases as $index => $case) {
            $config = $this->config($case);
            self::assertSame([false, false], [$config->isEnabled(2), $config->isComplete(2)], (string)$index);
        }
    }

    public function testTheWebsiteDecidesNotTheStoreView(): void
    {
        self::assertFalse($this->config([], ['store', 2])->isEnabled(2));
        foreach ([0 => 'admin', 9 => 'deleted'] as $storeId => $name) {
            self::assertTrue($this->config([], ['default', null])->isEnabled($storeId), $name);
        }
    }
}
