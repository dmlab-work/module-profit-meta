<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Model\Payload;

use DmLab\ProfitCore\Api\AttributionInterface;
use DmLab\ProfitCore\Api\ConversionInterface;
use DmLab\ProfitCore\Api\SendReason;
use DmLab\ProfitCore\Api\SendResult;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Event of the Conversions API for one order.
 */
class EventBuilder
{
    public const EVENT = 'OrderProfit';
    public const TEST_EVENT = 'OrderProfitTest';

    public const CLICK_ID = 'fbclid';
    public const CLICK_COOKIE = '_fbc';
    public const BROWSER_COOKIE = '_fbp';

    /**
     * One refusal of these is enough, in every consent mode.
     */
    public const CONSENT_SIGNALS = ['ad_storage', 'ad_user_data', 'ad_personalization'];

    /**
     * Meta refuses an event that is older.
     */
    public const MAX_AGE = 604800;

    /**
     * Version, subdomain index, time in milliseconds and ID.
     */
    private const COOKIE_PATTERN = '/^fb\.\d\.(\d{1,15})\.([\x21-\x7E]{1,500})$/D';

    /**
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(private readonly StoreManagerInterface $storeManager)
    {
    }

    /**
     * Event, or the result of a message that is not worth a request.
     *
     * @param ConversionInterface $conversion
     * @param int $now Unix time
     * @param bool $isTest
     * @return array|SendResult
     * @throws NoSuchEntityException
     */
    public function build(ConversionInterface $conversion, int $now, bool $isTest): array|SendResult
    {
        $attribution = $conversion->getAttribution();
        foreach (self::CONSENT_SIGNALS as $signal) {
            if ($attribution->getConsent($signal) === AttributionInterface::DENIED) {
                return SendResult::skip(SendReason::CONSENT_DENIED);
            }
        }
        // The clock of the database can be ahead, and Meta refuses the future.
        $time = min($conversion->getOccurredAt()->getTimestamp(), $now);
        if ($now - $time >= self::MAX_AGE) {
            return SendResult::reject(SendReason::TOO_OLD);
        }
        $identifiers = $this->getIdentifiers($conversion);
        if (!$identifiers
            || $attribution->getUserAgent() === null
            || preg_match('/^[A-Z]{3}$/D', $conversion->getCurrency()) !== 1
            || $conversion->getValue() < 0
        ) {
            return SendResult::reject(SendReason::INVALID);
        }

        return [
            'event_name' => $isTest ? self::TEST_EVENT : self::EVENT,
            'event_time' => $time,
            'event_id' => $conversion->getConversionId(),
            'action_source' => 'website',
            'event_source_url' => $this->getSuccessPageUrl($conversion->getStoreId()),
            'user_data' => $identifiers + array_filter([
                'client_ip_address' => $attribution->getIp(),
                'client_user_agent' => $attribution->getUserAgent(),
            ]),
            'custom_data' => ['value' => $conversion->getValue(), 'currency' => $conversion->getCurrency()],
        ];
    }

    /**
     * What Meta can find the person by. IP address and user agent alone are too weak.
     *
     * @param ConversionInterface $conversion
     * @return array
     */
    private function getIdentifiers(ConversionInterface $conversion): array
    {
        $attribution = $conversion->getAttribution();
        $browser = (string)$attribution->getCookie(self::BROWSER_COOKIE);
        $customer = $conversion->getCustomerData();

        return array_filter([
            'fbc' => $this->getClick($attribution),
            'fbp' => preg_match(self::COOKIE_PATTERN, $browser) === 1 ? $browser : null,
            'em' => array_filter([$customer->getEmailHash()]),
            'ph' => array_filter([$customer->getPhoneHash()]),
        ]);
    }

    /**
     * The later one of the click in the cookie of the pixel and the one from the landing page.
     *
     * A repeated visit with the same click does not change its time.
     *
     * @param AttributionInterface $attribution
     * @return string|null
     */
    private function getClick(AttributionInterface $attribution): ?string
    {
        $cookie = (string)$attribution->getCookie(self::CLICK_COOKIE);
        $cookieTime = preg_match(self::COOKIE_PATTERN, $cookie, $match) === 1 ? (int)$match[1] : null;
        $clickId = $attribution->getClickId(self::CLICK_ID);
        $clickTime = (int)$attribution->getClickTime(self::CLICK_ID) * 1000;
        if ($clickId !== null && $clickId !== ($match[2] ?? null) && $clickTime > (int)$cookieTime) {
            return 'fb.1.' . $clickTime . '.' . $clickId;
        }

        return $cookieTime === null ? null : $cookie;
    }

    /**
     * Address of the page the order ended on. The base URL for links can contain the name of the script in cron.
     *
     * @param int $storeId
     * @return string
     * @throws NoSuchEntityException
     */
    private function getSuccessPageUrl(int $storeId): string
    {
        $store = $this->storeManager->getStore($storeId);

        return $store->getBaseUrl(UrlInterface::URL_TYPE_WEB, true)
            . ($store->isUseStoreInUrl() ? $store->getCode() . '/' : '')
            . 'checkout/onepage/success/';
    }
}
