<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Model;

use DmLab\ProfitCore\Api\ChannelInterface;
use DmLab\ProfitCore\Api\ChannelPolicy;
use DmLab\ProfitCore\Api\SendReason;
use DmLab\ProfitCore\Api\SendResult;
use DmLab\ProfitMeta\Model\Api\Client;
use DmLab\ProfitMeta\Model\Api\FailureLog;
use DmLab\ProfitMeta\Model\Api\ResultMapper;
use DmLab\ProfitMeta\Model\Payload\EventBuilder;

/**
 * Sends the profit of orders to a Meta dataset through the Conversions API, as an event of its own.
 */
class Channel implements ChannelInterface
{
    public const CODE = 'meta';

    /**
     * @param Config $config
     * @param EventBuilder $eventBuilder
     * @param Client $client
     * @param ResultMapper $resultMapper
     * @param FailureLog $failureLog
     */
    public function __construct(
        private readonly Config $config,
        private readonly EventBuilder $eventBuilder,
        private readonly Client $client,
        private readonly ResultMapper $resultMapper,
        private readonly FailureLog $failureLog
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return self::CODE;
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return 'Meta';
    }

    /**
     * @inheritDoc
     */
    public function getPolicy(int $storeId): ChannelPolicy
    {
        return new ChannelPolicy(
            enabled: $this->config->isEnabled($storeId),
            testMode: $this->config->isTestMode($storeId),
            urlParams: [EventBuilder::CLICK_ID],
            cookies: [EventBuilder::CLICK_COOKIE, EventBuilder::BROWSER_COOKIE],
            requiredAll: ['user_agent'],
            requiredAny: [
                'click.' . EventBuilder::CLICK_ID,
                'cookie.' . EventBuilder::CLICK_COOKIE,
                'cookie.' . EventBuilder::BROWSER_COOKIE,
                'email',
                'phone',
            ],
            consentSignals: EventBuilder::CONSENT_SIGNALS,
            email: $this->config->isEmailSent($storeId),
            phone: $this->config->isPhoneSent($storeId),
            ip: $this->config->isIpSent($storeId),
            userAgent: true,
            phoneProfile: ChannelPolicy::PHONE_DIGITS,
            // One hour is left for the way.
            maxAgeSeconds: EventBuilder::MAX_AGE - 3600,
            // Meta keeps the first of two events with the same ID for 48 hours; it has no way to change a value.
            dedupSeconds: 47 * 3600,
            providerCodes: ResultMapper::CODES,
            // Every order is a request of its own; after a crash only the one in progress is unknown.
            batchSize: 1,
            destination: $this->config->isComplete($storeId) ? $this->config->getDatasetId($storeId) : '',
            browserCookies: [EventBuilder::BROWSER_COOKIE]
        );
    }

    /**
     * @inheritDoc
     */
    public function send(array $batch, int $storeId): array
    {
        $datasetId = $this->config->getDatasetId($storeId);
        $token = $this->config->getAccessToken($storeId);
        $isTest = $this->config->isTestMode($storeId);
        $testCode = $isTest ? $this->config->getTestEventCode($storeId) : '';
        $results = [];
        foreach ($batch as $orderId => $conversion) {
            $event = $this->eventBuilder->build($conversion, time(), $isTest);
            $results[$orderId] = match (true) {
                $event instanceof SendResult => $event,
                $isTest && $testCode === '' => SendResult::reject(SendReason::INCOMPLETE),
                $datasetId === '' || $token === '' => SendResult::retry(SendReason::AUTH),
                default => null,
            };
            if ($results[$orderId] !== null) {
                continue;
            }
            $response = $this->client->sendEvent($datasetId, $event, $token, $testCode);
            $result = $this->resultMapper->mapEvent($response);
            if ($result->outcome !== SendResult::OK) {
                $this->failureLog->add('an event', $response, $storeId, (int)$orderId);
            }
            $results[$orderId] = $result;
        }

        return $results;
    }

    /**
     * @inheritDoc
     */
    public function testConnection(int $storeId): SendResult
    {
        if (!$this->config->isComplete($storeId)
            || $this->config->isTestMode($storeId) && $this->config->getTestEventCode($storeId) === ''
        ) {
            return SendResult::reject(SendReason::INCOMPLETE);
        }
        // Sends no event.
        $response = $this->client->getDatasetQuality(
            $this->config->getDatasetId($storeId),
            $this->config->getAccessToken($storeId)
        );
        $result = $this->resultMapper->mapRead($response);
        if ($result->outcome !== SendResult::OK) {
            $this->failureLog->add('the connection test', $response, $storeId);
        }

        return $result;
    }
}
