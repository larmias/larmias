<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Closure;
use NeuronAI\Testing\FakeMcpTransport;

use function array_is_list;
use function is_string;

/**
 * 按 JSON-RPC 方法名应答的假传输，用于客户端 resources / prompts 测试。
 */
class StubMcpTransport extends FakeMcpTransport
{
    /**
     * @var array<string, callable(array<string, mixed>): (array<int, array<string, mixed>>|array<string, mixed>)>
     */
    public array $handlers = [];

    /**
     * 下一次 receive() 之前的钩子，用来模拟等待响应期间发生的事件。
     */
    public ?Closure $beforeReceive = null;

    public function __construct()
    {
        parent::__construct();

        $this->on('initialize', static fn (array $request): array => self::reply($request, [
            'protocolVersion' => '2025-06-18',
            'capabilities' => ['tools' => [], 'resources' => [], 'prompts' => []],
            'serverInfo' => ['name' => 'stub', 'version' => '1.0.0'],
        ]));
    }

    /**
     * @param callable(array<string, mixed>): (array<int, array<string, mixed>>|array<string, mixed>) $handler
     */
    public function on(string $method, callable $handler): self
    {
        $this->handlers[$method] = $handler;

        return $this;
    }

    public function send(array $data): void
    {
        parent::send($data);

        $method = $data['method'] ?? null;

        if (! is_string($method) || ! isset($this->handlers[$method])) {
            return;
        }

        $responses = ($this->handlers[$method])($data);

        // 列表表示一次请求会产生多条消息（先通知后响应），否则只有一条响应
        if (array_is_list($responses)) {
            $this->addResponses(...$responses);

            return;
        }

        $this->addResponses($responses);
    }

    /**
     * @return array<string, mixed>
     */
    public function receive(): array
    {
        $hook = $this->beforeReceive;
        $this->beforeReceive = null;

        if ($hook !== null) {
            $hook();
        }

        return parent::receive();
    }

    /**
     * @param array<string, mixed> $request
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    public static function reply(array $request, array $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'result' => $result];
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function fail(array $request, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $request['id'] ?? null,
            'error' => ['code' => $code, 'message' => $message],
        ];
    }
}
