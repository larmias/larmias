<?php

declare(strict_types=1);

namespace Larmias\JsonRpc;

use Larmias\Codec\Json;
use Larmias\JsonRpc\Contracts\ParserInterface;
use Larmias\JsonRpc\Contracts\RequestInterface;
use Larmias\JsonRpc\Contracts\ResponseInterface;
use Larmias\JsonRpc\Exceptions\JsonRpcException;
use Larmias\JsonRpc\Message\Error;
use Larmias\JsonRpc\Message\Request;
use Larmias\JsonRpc\Message\Response;
use Throwable;

class JsonParser implements ParserInterface
{
    public const VERSION = '2.0';

    public function encodeResponse(ResponseInterface $response): string
    {
        $error = $response->getError();
        $data = [
            'id' => $response->getId(),
            'jsonrpc' => $response->getJsonrpc() ?: self::VERSION,
        ];
        if ($error) {
            $data['error'] = $error;
        } else {
            $data['result'] = $response->getResult();
        }
        return Json::encode($data);
    }

    public function decodeResponse(string $contents): ResponseInterface
    {
        $data = $this->decode($contents);
        if (! is_array($data)) {
            throw new JsonRpcException('Invalid Response', ErrorCode::INTERNAL_ERROR);
        }

        $id = $data['id'] ?? null;
        if ($id !== null && ! is_int($id) && ! is_string($id)) {
            throw new JsonRpcException('Invalid Response id', ErrorCode::INTERNAL_ERROR);
        }
        $jsonrpc = $data['jsonrpc'] ?? self::VERSION;
        if (! is_string($jsonrpc)) {
            $jsonrpc = self::VERSION;
        }

        $response = new Response(jsonrpc: $jsonrpc, id: $id);

        if (array_key_exists('error', $data) && $data['error'] !== null) {
            $error = $data['error'];
            if (! is_array($error)) {
                throw new JsonRpcException('Invalid Response error', ErrorCode::INTERNAL_ERROR);
            }
            $response->setError(new Error(
                (int) ($error['code'] ?? ErrorCode::INTERNAL_ERROR),
                (string) ($error['message'] ?? ''),
                $error['data'] ?? null
            ));
        } elseif (array_key_exists('result', $data)) {
            $response->setResult($data['result']);
        } else {
            throw new JsonRpcException('Invalid Response: missing result or error', ErrorCode::INTERNAL_ERROR);
        }

        return $response;
    }

    public function encodeRequest(RequestInterface $request): string
    {
        $data = [
            'jsonrpc' => $request->getJsonRpc(),
            'method' => $request->getMethod(),
            'params' => $request->getParams(),
        ];
        // notification 不能携带 id 键，否则服务端会按需要回包的请求处理
        if (! $request->isNotification()) {
            $data = ['id' => $request->getId()] + $data;
        }

        return Json::encode($data);
    }

    public function decodeRequest(string $contents): RequestInterface
    {
        $data = $this->decode($contents);
        if (! is_array($data)) {
            throw new JsonRpcException('Invalid Request', ErrorCode::INVALID_REQUEST);
        }

        if ($data === []) {
            throw new JsonRpcException('Invalid Request: empty request', ErrorCode::INVALID_REQUEST);
        }

        if (array_is_list($data)) {
            throw new JsonRpcException('Batch requests are not supported', ErrorCode::INVALID_REQUEST);
        }

        if (array_key_exists('jsonrpc', $data) && $data['jsonrpc'] !== self::VERSION) {
            throw new JsonRpcException('Invalid Request: unsupported jsonrpc version', ErrorCode::INVALID_REQUEST);
        }

        // 先解析 id，后续错误才能按规范回显请求 id
        $id = $data['id'] ?? null;
        if ($id !== null && ! is_int($id) && ! is_string($id)) {
            throw new JsonRpcException('Invalid Request id', ErrorCode::INVALID_REQUEST);
        }

        $method = $data['method'] ?? null;
        if (! is_string($method) || $method === '') {
            throw new JsonRpcException('Invalid Request: method is required', ErrorCode::INVALID_REQUEST, null, $id);
        }

        $params = $data['params'] ?? [];
        if (! is_array($params)) {
            throw new JsonRpcException('Invalid params', ErrorCode::INVALID_PARAMS, null, $id);
        }

        $request = new Request($method, $params, self::VERSION, $id);
        if (! array_key_exists('id', $data)) {
            $request->setHasId(false);
        }

        return $request;
    }

    protected function decode(string $contents): mixed
    {
        try {
            return Json::decode($contents);
        } catch (Throwable $e) {
            throw new JsonRpcException('Parse error: ' . $e->getMessage(), ErrorCode::PARSE_ERROR, $e);
        }
    }
}
