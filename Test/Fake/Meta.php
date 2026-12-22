<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Test\Fake;

use DmLab\ProfitMeta\Model\Api\Client;
use GuzzleHttp\Client as Http;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Plays the answers of Meta in the order they were added and remembers the requests. Nothing leaves the test.
 */
class Meta
{
    public const API_URL = 'https://graph.test';

    /**
     * @var MockHandler
     */
    private MockHandler $handler;

    /**
     * @var array[] Requests with their options
     */
    private array $history = [];

    public function __construct()
    {
        $this->handler = new MockHandler();
    }

    public function client(): Client
    {
        $stack = HandlerStack::create($this->handler);
        $stack->push(Middleware::history($this->history));

        return new Client(new Http(['handler' => $stack]), self::API_URL);
    }

    /**
     * Content of a file in Test/_files/meta.
     *
     * @param string $name
     * @return array
     */
    public static function file(string $name): array
    {
        return json_decode(
            (string)file_get_contents(dirname(__DIR__) . '/_files/meta/' . $name . '.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    /**
     * Add an answer.
     *
     * @param int $status
     * @param array|string $body Text for an answer that is not JSON
     * @param array $headers
     * @return $this
     */
    public function answer(int $status, array|string $body = [], array $headers = []): self
    {
        $this->handler->append(new Response($status, $headers, is_array($body) ? (string)json_encode($body) : $body));

        return $this;
    }

    /**
     * Add answers that take an event.
     *
     * @param int $number
     * @return $this
     */
    public function receive(int $number = 1): self
    {
        for ($i = 0; $i < $number; $i++) {
            $this->answer(200, self::file('received'));
        }

        return $this;
    }

    /**
     * Add an error with a code.
     *
     * @param int $code
     * @param int $status
     * @return $this
     */
    public function refuse(int $code, int $status = 400): self
    {
        return $this->answer($status, ['error' => ['message' => 'secret text', 'code' => $code]]);
    }

    /**
     * Add a connection that fails with a cURL error.
     *
     * @param int $curlError
     * @return $this
     */
    public function fail(int $curlError): self
    {
        return $this->throw(new ConnectException(
            'cURL error ' . $curlError,
            new Request('POST', self::API_URL),
            null,
            ['errno' => $curlError]
        ));
    }

    /**
     * Add any failure.
     *
     * @param \Throwable $error
     * @return $this
     */
    public function throw(\Throwable $error): self
    {
        $this->handler->append($error);

        return $this;
    }

    /**
     * @return RequestInterface[]
     */
    public function requests(): array
    {
        return array_column($this->history, 'request');
    }

    /**
     * @return array[] Options of the requests
     */
    public function options(): array
    {
        return array_column($this->history, 'options');
    }

    /**
     * Form fields of the requests; "data" is decoded.
     *
     * @return array[]
     */
    public function forms(): array
    {
        return array_map(static function (RequestInterface $request): array {
            parse_str((string)$request->getBody(), $form);

            return ['data' => json_decode((string)($form['data'] ?? ''), true)] + $form;
        }, $this->requests());
    }

    /**
     * The only event of each request.
     *
     * @return array[]
     */
    public function events(): array
    {
        return array_map(static fn (array $form): array => $form['data'][0], $this->forms());
    }
}
