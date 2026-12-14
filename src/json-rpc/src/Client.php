<?php

declare(strict_types=1);

namespace Larmias\JsonRpc;

use Larmias\Client\Proxy\TcpClient;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\JsonRpc\Contracts\ParserInterface;
use Larmias\JsonRpc\Contracts\ProtocolInterface;
use Larmias\JsonRpc\Contracts\RequestInterface;
use Larmias\JsonRpc\Contracts\ResponseInterface;
use Larmias\JsonRpc\Exceptions\JsonRpcResponseException;
use Larmias\JsonRpc\Message\Request;
use Larmias\JsonRpc\Protocol\FrameProtocol;
use Throwable;

class Client
{
    /**
     * @var int 接收响应默认超时（秒），避免永久等待
     */
    protected const DEFAULT_RECV_TIMEOUT = 3;

    /**
     * @var int 默认单帧上限（2MB），防止异常长度导致无限缓冲
     */
    protected const DEFAULT_MAX_PACKAGE_SIZE = 2097152;

    protected TcpClient $client;

    protected ParserInterface $parser;

    /**
     * @var int 未显式指定 id 时自增生成，用于响应匹配
     */
    protected int $nextId = 0;

    /**
     * @throws Throwable
     */
    public function __construct(protected ContainerInterface $container)
    {
        $this->parser = $this->container->get(ParserInterface::class);

        /** @var ConfigInterface $config */
        $config = $this->container->get(ConfigInterface::class);

        $options = [
            'protocol' => $this->resolveProtocol(),
            'recv_timeout' => self::DEFAULT_RECV_TIMEOUT,
            'max_package_size' => self::DEFAULT_MAX_PACKAGE_SIZE,
        ];

        $this->client = new TcpClient($this->container, array_merge($options, (array) $config->get('jsonRpc', [])));
    }

    public function callRequest(RequestInterface $request): ResponseInterface
    {
        $request = clone $request;
        $id = $request->getId() ?? ++$this->nextId;
        $request->setId($id);
        $data = $this->parser->encodeRequest($request);

        // 整个请求-响应在同一租约连接内完成，并按 id 过滤迟到的旧响应
        $result = $this->client->use(function (mixed $connection) use ($data, $id): mixed {
            if ($connection->send($data) === false) {
                return false;
            }

            return $connection->recv([
                'match' => fn (mixed $frame): bool => $this->matchId($frame, $id),
            ]);
        });

        if ($result === false || $result === null || $result === '') {
            throw new JsonRpcResponseException('Service call failed');
        }

        return $this->parser->decodeResponse((string) $result);
    }

    public function call(string $method, mixed ...$args): mixed
    {
        $response = $this->callRequest(new Request($method, $args));

        if ($response->getError()) {
            throw new JsonRpcResponseException($response->getError()->getMessage(), (int) $response->getError()->getCode());
        }

        return $response->getResult();
    }

    /**
     * 允许通过容器替换协议实现，未绑定时回退到默认帧协议.
     * @throws Throwable
     */
    protected function resolveProtocol(): string
    {
        try {
            return get_class($this->container->get(ProtocolInterface::class));
        } catch (Throwable) {
            return FrameProtocol::class;
        }
    }

    protected function matchId(mixed $frame, int|string $id): bool
    {
        if (! is_string($frame) || $frame === '') {
            return false;
        }

        try {
            $response = $this->parser->decodeResponse($frame);
        } catch (Throwable) {
            return false;
        }

        // 只接受 id 完全匹配的响应，避免把上一次超时遗留的 id=null 错误帧
        // 错配给当前调用；本客户端发出的请求都会回显 id
        return $response->getId() === $id;
    }
}
