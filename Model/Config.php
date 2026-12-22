<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Settings of the channel for the website of a store view. Values of the store view itself do not count.
 */
class Config
{
    public const XML_PATH_ENABLED = 'dmlab_profit/meta/enabled';
    public const XML_PATH_TEST_MODE = 'dmlab_profit/meta/test_mode';
    public const XML_PATH_DATASET_ID = 'dmlab_profit/meta/dataset_id';
    public const XML_PATH_ACCESS_TOKEN = 'dmlab_profit/meta/access_token';
    public const XML_PATH_TEST_EVENT_CODE = 'dmlab_profit/meta/test_event_code';
    public const XML_PATH_SEND_IP = 'dmlab_profit/meta/send_ip';
    public const XML_PATH_SEND_EMAIL = 'dmlab_profit/meta/send_email';
    public const XML_PATH_SEND_PHONE = 'dmlab_profit/meta/send_phone';

    public const DATASET_ID_PATTERN = '/^\d{5,20}$/D';

    private const ENCRYPTED_PATTERN = '/^\d+:\d+:/';
    private const TOKEN_PATTERN = '/^[\x21-\x7E]+$/D';

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param EncryptorInterface $encryptor
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly EncryptorInterface $encryptor,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Switched on and complete.
     *
     * @param int $storeId
     * @return bool
     */
    public function isEnabled(int $storeId): bool
    {
        return $this->isSet(self::XML_PATH_ENABLED, $storeId) && $this->isComplete($storeId);
    }

    /**
     * Whether the dataset ID and the access token are usable.
     *
     * @param int $storeId
     * @return bool
     */
    public function isComplete(int $storeId): bool
    {
        return $this->getDatasetId($storeId) !== '' && $this->getAccessToken($storeId) !== '';
    }

    /**
     * Whether orders are sent as test events.
     *
     * @param int $storeId
     * @return bool
     */
    public function isTestMode(int $storeId): bool
    {
        return $this->isSet(self::XML_PATH_TEST_MODE, $storeId);
    }

    /**
     * Dataset that receives the profit.
     *
     * @param int $storeId
     * @return string Empty when it is missing or not valid
     */
    public function getDatasetId(int $storeId): string
    {
        $id = $this->getText(self::XML_PATH_DATASET_ID, $storeId);

        return preg_match(self::DATASET_ID_PATTERN, $id) === 1 ? $id : '';
    }

    /**
     * Access token in plain text; one from an environment variable is not encrypted.
     *
     * @param int $storeId
     * @return string Empty when it is missing or not readable
     */
    public function getAccessToken(int $storeId): string
    {
        $token = $this->getText(self::XML_PATH_ACCESS_TOKEN, $storeId);
        if (preg_match(self::ENCRYPTED_PATTERN, $token) === 1) {
            $token = trim((string)$this->encryptor->decrypt($token));
        }

        return preg_match(self::TOKEN_PATTERN, $token) === 1 ? $token : '';
    }

    /**
     * Code that makes an event show up under "Test events".
     *
     * @param int $storeId
     * @return string
     */
    public function getTestEventCode(int $storeId): string
    {
        return $this->getText(self::XML_PATH_TEST_EVENT_CODE, $storeId);
    }

    /**
     * Whether the IP address is sent.
     *
     * @param int $storeId
     * @return bool
     */
    public function isIpSent(int $storeId): bool
    {
        return $this->isSet(self::XML_PATH_SEND_IP, $storeId);
    }

    /**
     * Whether the hashed email is sent.
     *
     * @param int $storeId
     * @return bool
     */
    public function isEmailSent(int $storeId): bool
    {
        return $this->isSet(self::XML_PATH_SEND_EMAIL, $storeId);
    }

    /**
     * Whether the hashed phone number is sent.
     *
     * @param int $storeId
     * @return bool
     */
    public function isPhoneSent(int $storeId): bool
    {
        return $this->isSet(self::XML_PATH_SEND_PHONE, $storeId);
    }

    /**
     * Scope of the settings of a store view; the default one for the admin and for a deleted store view.
     *
     * @param int $storeId
     * @return array Type and code
     */
    private function getScope(int $storeId): array
    {
        $websiteId = (int)($this->storeManager->getStores(true)[$storeId] ?? null)?->getWebsiteId();

        return $websiteId === 0
            ? [ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null]
            : [ScopeInterface::SCOPE_WEBSITE, $websiteId];
    }

    /**
     * Value of a switch.
     *
     * @param string $path
     * @param int $storeId
     * @return bool
     */
    private function isSet(string $path, int $storeId): bool
    {
        return $this->scopeConfig->isSetFlag($path, ...$this->getScope($storeId));
    }

    /**
     * Value of a text field.
     *
     * @param string $path
     * @param int $storeId
     * @return string
     */
    private function getText(string $path, int $storeId): string
    {
        return trim((string)$this->scopeConfig->getValue($path, ...$this->getScope($storeId)));
    }
}
