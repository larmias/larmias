<?php

declare(strict_types=1);

namespace Larmias\JsonRpc;

use Larmias\Contracts\Tcp\ConnectionInterface;
use Larmias\Contracts\Tcp\OnReceiveInterface;
use Larmias\JsonRpc\Contracts\ParserInterface;
use Larmias\JsonRpc\Contracts\ResponseInterface;
use Larmias\JsonRpc\Contracts\ServiceCollectorInterface;
use Larmias\JsonRpc\Exceptions\JsonRpcException;
use Larmias\JsonRpc\Message\Error;
use Larmias\JsonRpc\Message\Response;
use Throwable;

use function ltrim;
use function Larmias\Support\format_exception;
use function Larmias\Support\println;
use function preg_match;
use function str_starts_with;

class TcpServer implements OnReceiveInterface
{
    public function __construct(
        protected ParserInterface $parser,
        protected ServiceCollectorInterface $collector,
    ) {
    }

    /**
     * 接收数据事件.
     */
    public function onReceive(ConnectionInterface $connection, mixed $data): void
    {
        try {
            $request = $this->parser->decodeRequest((string) $data);
        } catch (Throwable $e) {
            $this->sendResponse($connection, $this->errorResponse($e), $this->isBatchPayload($data));
            return;
        }

        try {
            if ($request->isNotification()) {
                $this->collector->dispatch($request);
                return;
            }

            $this->sendResponse($connection, $this->collector->dispatch($request));
        } catch (Throwable $e) {
            // 自定义收集器实现可能抛出异常，notification 也不回包
            println(format_exception($e));
            if (! $request->isNotification()) {
                $this->sendResponse($connection, $this->errorResponse($e));
            }
        }
    }

    /**
     * 编码失败时降级为内部错误响应，复用原响应 id，避免调用方无法关联.
     */
    protected function sendResponse(ConnectionInterface $connection, ResponseInterface $response, bool $batch = false): void
    {
        try {
            $payload = $this->parser->encodeResponse($response);
        } catch (Throwable $e) {
            println(format_exception($e));
            try {
                $payload = $this->parser->encodeResponse(new Response(
                    error: new Error(ErrorCode::INTERNAL_ERROR, 'Internal error'),
                    id: $response->getId(),
                ));
            } catch (Throwable $fallback) {
                println(format_exception($fallback));
                return;
            }
        }

        // 批量请求的响应必须是数组；当前不支持批量时返回单项错误数组
        if ($batch) {
            $payload = '[' . $payload . ']';
        }

        if ($connection->send($payload) === false) {
            println('json-rpc response send failed');
        }
    }

    protected function errorResponse(Throwable $e): Response
    {
        $code = $e instanceof JsonRpcException ? (int) $e->getCode() : ErrorCode::INTERNAL_ERROR;
        $id = $e instanceof JsonRpcException ? $e->requestId : null;

        return new Response(error: new Error($code, $e->getMessage()), id: $id);
    }

    protected function isBatchPayload(mixed $data): bool
    {
        if (! is_string($data)) {
            return false;
        }

        $data = ltrim($data);

        // 空数组批次按规范回单个错误对象，只有非空数组才需要数组形态
        return str_starts_with($data, '[') && preg_match('/^\[\s*[^\s\]]/', $data) === 1;
    }
}
