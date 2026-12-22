<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Model\Api;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\RequestOptions;

/**
 * Conversions API. It repeats nothing and logs nothing.
 *
 * Guzzle instead of the client of the framework: that one loses the cURL error number, which tells a request that was
 * never sent from one that may have arrived.
 */
class Client
{
    private const VERSION = 'v27.0';
    private const CONNECT_TIMEOUT = 5;
    private const TIMEOUT = 10;

    /**
     * @param ClientInterface $http
     * @param string $apiUrl
     */
    public function __construct(
        private readonly ClientInterface $http,
        private readonly string $apiUrl
    ) {
    }

    /**
     * Send one event.
     *
     * @param string $datasetId
     * @param array $event
     * @param string $token
     * @param string $testEventCode Empty = none
     * @return Response
     * @throws \JsonException
     */
    public function sendEvent(
        string $datasetId,
        array $event,
        #[\SensitiveParameter] string $token,
        string $testEventCode = ''
    ): Response {
        return $this->request('POST', $datasetId . '/events', [
            RequestOptions::FORM_PARAMS => [
                'data' => json_encode([$event], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'access_token' => $token,
            ] + ($testEventCode === '' ? [] : ['test_event_code' => $testEventCode]),
        ]);
    }

    /**
     * Read the names of the events of a dataset.
     *
     * @param string $datasetId
     * @param string $token
     * @return Response
     */
    public function getDatasetQuality(string $datasetId, #[\SensitiveParameter] string $token): Response
    {
        return $this->request('GET', 'dataset_quality', [
            RequestOptions::QUERY => [
                'dataset_id' => $datasetId,
                'fields' => 'web{event_name}',
                'access_token' => $token,
            ],
        ]);
    }

    /**
     * One request, without redirects.
     *
     * @param string $method
     * @param string $path
     * @param array $options
     * @return Response
     */
    private function request(string $method, string $path, #[\SensitiveParameter] array $options): Response
    {
        try {
            $response = $this->http->request($method, $this->apiUrl . '/' . self::VERSION . '/' . $path, $options + [
                RequestOptions::CONNECT_TIMEOUT => self::CONNECT_TIMEOUT,
                RequestOptions::TIMEOUT => self::TIMEOUT,
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::VERIFY => true,
            ]);
            $body = json_decode((string)$response->getBody(), true);

            return new Response($response->getStatusCode(), is_array($body) ? $body : null);
        } catch (ConnectException | RequestException $e) {
            return new Response(0, null, (int)($e->getHandlerContext()['errno'] ?? 0));
        } catch (GuzzleException) {
            return new Response(0);
        }
    }
}
