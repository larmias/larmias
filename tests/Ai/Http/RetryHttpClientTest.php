<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Http;

use Larmias\Ai\Http\RetryHttpClient;
use LarmiasTest\Ai\Fixtures\SequenceHttpClient;
use NeuronAI\Exceptions\HttpException;
use NeuronAI\HttpClient\HttpRequest;
use NeuronAI\HttpClient\HttpResponse;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class RetryHttpClientTest extends TestCase
{
    public function testRetriesRetryableStatus(): void
    {
        $request = HttpRequest::get('https://example.com/v1/models');
        $client = new SequenceHttpClient();
        $client->outcomes = [
            HttpException::statusError($request, new HttpResponse(503, 'busy')),
            HttpException::statusError($request, new HttpResponse(429, 'slow down')),
            new HttpResponse(200, 'ok'),
        ];

        $retry = new RetryHttpClient($client, 2, 0.0, 0.0, [429, 503]);

        self::assertSame('ok', $retry->request($request)->body);
        self::assertSame(3, $client->requests);
    }

    public function testRetriesNetworkError(): void
    {
        $request = HttpRequest::get('https://example.com/v1/models');
        $client = new SequenceHttpClient();
        $client->outcomes = [
            HttpException::networkError($request, 'connection reset'),
            new HttpResponse(200, 'ok'),
        ];

        $retry = new RetryHttpClient($client, 1, 0.0, 0.0, []);

        self::assertSame('ok', $retry->request($request)->body);
        self::assertSame(2, $client->requests);
    }

    public function testDoesNotRetryNonRetryableStatus(): void
    {
        $request = HttpRequest::get('https://example.com/v1/models');
        $client = new SequenceHttpClient();
        $client->outcomes = [HttpException::statusError($request, new HttpResponse(400, 'bad request'))];

        $retry = new RetryHttpClient($client, 3, 0.0, 0.0, [429, 503]);

        try {
            $retry->request($request);
            self::fail('A 400 response must not be retried.');
        } catch (HttpException) {
            self::assertSame(1, $client->requests);
        }
    }

    public function testDoesNotRetryNonIdempotentMethodByDefault(): void
    {
        $request = HttpRequest::post('https://example.com/v1/chat');
        $client = new SequenceHttpClient();
        $client->outcomes = [HttpException::networkError($request, 'connection reset')];

        $retry = new RetryHttpClient($client, 3, 0.0, 0.0, []);

        try {
            $retry->request($request);
            self::fail('A POST must not be retried by default.');
        } catch (HttpException) {
            self::assertSame(1, $client->requests);
        }
    }

    public function testRetriesExplicitlyAllowedMethod(): void
    {
        $request = HttpRequest::post('https://example.com/v1/chat');
        $client = new SequenceHttpClient();
        $client->outcomes = [
            HttpException::networkError($request, 'connection reset'),
            new HttpResponse(200, 'ok'),
        ];

        $retry = new RetryHttpClient($client, 1, 0.0, 0.0, [], null, ['POST']);

        self::assertSame('ok', $retry->request($request)->body);
        self::assertSame(2, $client->requests);
    }

    public function testGivesUpAfterConfiguredRetries(): void
    {
        $request = HttpRequest::get('https://example.com/v1/models');
        $client = new SequenceHttpClient();
        $client->outcomes = [
            HttpException::statusError($request, new HttpResponse(503, 'busy')),
            HttpException::statusError($request, new HttpResponse(503, 'busy')),
        ];

        $retry = new RetryHttpClient($client, 1, 0.0, 0.0, [503]);

        try {
            $retry->request($request);
            self::fail('Retries exhausted should throw.');
        } catch (HttpException) {
            self::assertSame(2, $client->requests);
        }
    }

    public function testWaitsForRetryAfterHeader(): void
    {
        $request = HttpRequest::get('https://example.com/v1/models');
        $client = new SequenceHttpClient();
        $client->outcomes = [
            HttpException::statusError($request, new HttpResponse(429, 'slow down', ['Retry-After' => '2'])),
            new HttpResponse(200, 'ok'),
        ];

        $startedAt = microtime(true);
        $retry = new RetryHttpClient($client, 1, 0.0, 0.0, [429]);

        self::assertSame('ok', $retry->request($request)->body);
        // 指数退避是 0 秒，Retry-After 要求等 2 秒
        self::assertGreaterThanOrEqual(1.9, microtime(true) - $startedAt);
    }

    public function testStopsWhenBudgetIsExceeded(): void
    {
        $request = HttpRequest::get('https://example.com/v1/models');
        $client = new SequenceHttpClient();
        $client->outcomes = [
            HttpException::statusError($request, new HttpResponse(429, 'slow down', ['Retry-After' => '5'])),
            new HttpResponse(200, 'ok'),
        ];

        $retry = new RetryHttpClient($client, 1, 0.0, 0.0, [429], null, RetryHttpClient::IDEMPOTENT_METHODS, 1.0);

        try {
            $retry->request($request);
            self::fail('The budget must stop the retry.');
        } catch (HttpException) {
            self::assertSame(1, $client->requests);
        }
    }

    public function testStreamIsNotRetried(): void
    {
        $request = HttpRequest::post('https://example.com/v1/chat');
        $client = new SequenceHttpClient();
        $retry = new RetryHttpClient($client, 3, 0.0, 0.0, [503]);

        try {
            $retry->stream($request);
            self::fail('Stream failures are not retried.');
        } catch (HttpException) {
            self::assertSame(1, $client->streams);
        }
    }
}
