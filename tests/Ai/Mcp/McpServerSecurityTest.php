<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Closure;
use Larmias\Ai\Mcp\Server\Http\Auth\SignatureVerifier;
use Larmias\Ai\Mcp\Server\Http\Middleware\McpAuthMiddleware;
use Larmias\Ai\Mcp\Server\Http\Middleware\McpRateLimitMiddleware;
use Larmias\Ai\Mcp\Server\Http\RateLimit\RateLimiter;
use Larmias\Ai\Mcp\Server\Protocol\ErrorCode;
use Larmias\Config\Config;
use Larmias\Cache\Cache;
use Larmias\Cache\Driver\Memory;
use Larmias\Di\Container;
use Larmias\Http\Message\ServerRequest;
use Larmias\Http\Message\ServerResponse;
use Larmias\Http\Message\Uri;
use Larmias\HttpServer\Message\Response;
use LarmiasTest\Ai\Mcp\Server\Fixtures\ArrayCache;
use LarmiasTest\HttpServer\Stub\MemoryContext;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface as PsrResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

use function dirname;
use function hash_hmac;
use function json_decode;
use function time;

use const JSON_THROW_ON_ERROR;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class McpServerSecurityTest extends TestCase
{
    protected const BODY = '{"jsonrpc":"2.0","id":1,"method":"ping"}';

    public function testSignatureAcceptsValidHmac(): void
    {
        $timestamp = (string) time();
        $signature = $this->sign($timestamp, self::BODY, 'secret');
        $verifier = new SignatureVerifier('secret', 300);

        $this->assertTrue($verifier->verify(self::BODY, $timestamp, $signature));
        $this->assertTrue($verifier->verify(self::BODY, $timestamp, 'sha256=' . $signature));
    }

    public function testSignatureRejectsTamperedBody(): void
    {
        $timestamp = (string) time();
        $verifier = new SignatureVerifier('secret', 300);

        $this->assertFalse($verifier->verify(self::BODY . ' ', $timestamp, $this->sign($timestamp, self::BODY, 'secret')));
        $this->assertFalse($verifier->verify(self::BODY, $timestamp, $this->sign($timestamp, self::BODY, 'other')));
    }

    public function testSignatureRejectsExpiredTimestamp(): void
    {
        $timestamp = (string) (time() - 600);
        $signature = $this->sign($timestamp, self::BODY, 'secret');

        $this->assertFalse((new SignatureVerifier('secret', 300))->verify(self::BODY, $timestamp, $signature));
        // window 为 0 时不校验时间偏差
        $this->assertTrue((new SignatureVerifier('secret', 0))->verify(self::BODY, $timestamp, $signature));
    }

    public function testSignatureRejectsInvalidInput(): void
    {
        $timestamp = (string) time();
        $verifier = new SignatureVerifier('secret', 300);

        $this->assertFalse($verifier->verify(self::BODY, 'abc', 'whatever'));
        $this->assertFalse((new SignatureVerifier('', 300))->verify(self::BODY, $timestamp, 'whatever'));
    }

    public function testAuthMiddlewareAllowsWhenModeIsNone(): void
    {
        $response = $this->auth($this->config(['mode' => 'none']))->process($this->request(), $this->handler());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', (string) $response->getBody());
    }

    public function testAuthMiddlewareAcceptsValidSignature(): void
    {
        $timestamp = (string) time();
        $request = $this->request(headers: [
            'X-MCP-Timestamp' => $timestamp,
            'X-MCP-Signature' => $this->sign($timestamp, self::BODY, 'secret'),
        ]);

        $response = $this->auth($this->config([
            'mode' => 'signature',
            'signature_secret' => 'secret',
            'signature_window' => 300,
        ]))->process($request, $this->handler());

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testAuthMiddlewareRejectsInvalidSignature(): void
    {
        $request = $this->request(headers: [
            'X-MCP-Timestamp' => (string) time(),
            'X-MCP-Signature' => 'sha256=deadbeef',
        ]);

        $response = $this->auth($this->config([
            'mode' => 'signature',
            'signature_secret' => 'secret',
        ]))->process($request, $this->handler());

        $this->assertSame(401, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(-32000, $payload['error']['code']);
    }

    public function testAuthMiddlewareRejectsMissingSignature(): void
    {
        $response = $this->auth($this->config([
            'mode' => 'signature',
            'signature_secret' => 'secret',
        ]))->process($this->request(), $this->handler());

        $this->assertSame(401, $response->getStatusCode());
    }

    public function testAuthMiddlewareFailsWhenSecretMissing(): void
    {
        $response = $this->auth($this->config(['mode' => 'signature']))->process($this->request(), $this->handler());

        $this->assertSame(500, $response->getStatusCode());
    }

    public function testRateLimiterBlocksAfterMax(): void
    {
        $limiter = new RateLimiter();

        $this->assertTrue($limiter->attempt('10.0.0.1', 2, 60));
        $this->assertTrue($limiter->attempt('10.0.0.1', 2, 60));
        $this->assertFalse($limiter->attempt('10.0.0.1', 2, 60));
        // 不同 key 互不影响
        $this->assertTrue($limiter->attempt('10.0.0.2', 2, 60));
        // max <= 0 表示不限制
        $this->assertTrue($limiter->attempt('10.0.0.3', 0, 60));
    }

    public function testRateLimiterSharesCounterViaCache(): void
    {
        $cache = new ArrayCache();
        $first = new RateLimiter($cache);
        $second = new RateLimiter($cache);

        $this->assertTrue($first->attempt('10.0.0.1', 2, 60));
        $this->assertTrue($second->attempt('10.0.0.1', 2, 60));
        $this->assertFalse($first->attempt('10.0.0.1', 2, 60));
    }

    public function testRateLimiterDoesNotLoseConcurrentFirstIncrement(): void
    {
        $driver = new class(Container::getInstance(), ['prefix' => 'mcp-rate-race:']) extends Memory {
            public ?Closure $duringWrite = null;

            public function increment(string $key, int $step = 1): ?int
            {
                $count = parent::increment($key, $step);
                $this->interleave();
                return $count;
            }

            public function compareAndSwap(string $key, ?string $expected, ?string $replacement, int $ttl): bool
            {
                $this->interleave();
                return parent::compareAndSwap($key, $expected, $replacement, $ttl);
            }

            private function interleave(): void
            {
                if ($this->duringWrite === null) {
                    return;
                }
                $callback = $this->duringWrite;
                $this->duringWrite = null;
                $callback();
            }
        };
        $cache = new Cache($driver);
        $first = new RateLimiter($cache, 'mcp:rate:race:');
        $concurrent = new RateLimiter($cache, 'mcp:rate:race:');
        $driver->duringWrite = static function () use ($concurrent): void {
            self::assertTrue($concurrent->attempt('10.0.0.1', 2, 60));
        };

        $this->assertTrue($first->attempt('10.0.0.1', 2, 60));
        $this->assertFalse($first->attempt('10.0.0.1', 2, 60));
    }

    public function testRateLimitMiddlewareReturnsTooManyRequests(): void
    {
        $middleware = $this->rateLimit(['enabled' => true, 'max' => 1, 'window' => 30]);
        $request = $this->request(ip: '10.0.0.9');

        $this->assertSame(200, $middleware->process($request, $this->handler())->getStatusCode());

        $response = $middleware->process($request, $this->handler());

        $this->assertSame(429, $response->getStatusCode());
        $this->assertSame('30', $response->getHeaderLine('Retry-After'));
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(ErrorCode::RATE_LIMITED, $payload['error']['code']);
    }

    public function testRateLimitMiddlewarePassesWhenDisabled(): void
    {
        $middleware = $this->rateLimit(['enabled' => false, 'max' => 1]);
        $request = $this->request(ip: '10.0.0.9');

        $this->assertSame(200, $middleware->process($request, $this->handler())->getStatusCode());
        $this->assertSame(200, $middleware->process($request, $this->handler())->getStatusCode());
    }

    public function testPublishedConfigUsesTheNamespaceReadByTheServer(): void
    {
        $config = $this->published();

        $this->assertTrue($config->has('ai.mcp.server.auth.mode'));
        $this->assertFalse($config->has('mcp.server.auth.mode'));
    }

    public function testAuthModeFromPublishedConfigIsEnforced(): void
    {
        $config = $this->published();
        $config->set('ai.mcp.server.auth.mode', 'token');
        $config->set('ai.mcp.server.auth.token', 'secret');

        $middleware = $this->auth($config);

        $this->assertSame(401, $middleware->process($this->request(), $this->handler())->getStatusCode());
        $this->assertSame(
            200,
            $middleware->process($this->request(['Authorization' => 'Bearer secret']), $this->handler())->getStatusCode()
        );
    }

    /**
     * 按发布配置的真实命名空间加载，避免代码与 config/ai.php 的键再次错位.
     */
    protected function published(): Config
    {
        $config = new Config();
        $config->load(dirname(__DIR__, 3) . '/src/ai/publish/ai.php');

        return $config;
    }

    protected function sign(string $timestamp, string $body, string $secret): string
    {
        return hash_hmac('sha256', $timestamp . "\n" . $body, $secret);
    }

    /**
     * @param array<string, mixed> $auth
     */
    protected function config(array $auth): Config
    {
        return new Config(['ai' => ['mcp' => ['server' => ['auth' => $auth]]]]);
    }

    /**
     * @param array<string, mixed> $rateLimit
     */
    protected function rateLimit(array $rateLimit): McpRateLimitMiddleware
    {
        $config = new Config(['ai' => ['mcp' => ['server' => ['rate_limit' => $rateLimit]]]]);

        return new McpRateLimitMiddleware($config, $this->response(), new RateLimiter());
    }

    protected function auth(Config $config): McpAuthMiddleware
    {
        return new McpAuthMiddleware($config, $this->response());
    }

    /**
     * @param array<string, string> $headers
     */
    protected function request(array $headers = [], string $ip = '127.0.0.1'): ServerRequestInterface
    {
        return ServerRequest::create([
            'method' => 'POST',
            'uri' => (new Uri())->withScheme('https')->withHost('example.com')->withPath('/mcp'),
            'header' => $headers,
            'rawBody' => self::BODY,
            'protocolVersion' => '1.1',
            'server' => ['remote_addr' => $ip],
        ]);
    }

    protected function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): PsrResponseInterface
            {
                return (new Response(new MemoryContext(), new ServerResponse()))->raw('ok');
            }
        };
    }

    protected function response(): Response
    {
        return new Response(new MemoryContext(), new ServerResponse());
    }
}
