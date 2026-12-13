<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Client;

use Larmias\Client\Constants;
use Larmias\Client\TcpClient;
use Larmias\Codec\Protocol\FrameProtocol;
use Larmias\SharedMemory\Client\Command\Queue;
use Larmias\SharedMemory\Client\Command\Str;
use Larmias\SharedMemory\Client\Command\Channel;
use Larmias\SharedMemory\Message\Command;
use Larmias\SharedMemory\Message\Result;
use Throwable;
use function array_key_exists;
use function in_array;
use function is_array;
use function uniqid;

class Connection extends TcpClient
{
    use Str, Queue, Channel;

    /**
     * @var int
     */
    protected int $requestId = 0;

    /**
     * @param array $options
     */
    public function __construct(array $options = [])
    {
        $defaultOptions = [
            'ping_interval' => 30000,
            'auto_connect' => true,
            'break_reconnect' => true,
            'password' => '',
            'select' => 'default',
            'recv_timeout' => 3.0,
            'protocol' => FrameProtocol::class,
        ];
        parent::__construct(array_merge($defaultOptions, $options));
    }

    /**
     * @param string $password
     * @return bool
     * @throws Throwable
     */
    public function auth(string $password): bool
    {
        if ($this->isAsync()) {
            $this->options['password'] = $password;
            return $this->sendCommand(__FUNCTION__, [$password]);
        }

        $result = $this->command(__FUNCTION__, [$password]);
        if ($result && $result->success) {
            $this->options['password'] = $password;
            return true;
        }
        return false;
    }

    /**
     * @param string $name
     * @return bool
     * @throws Throwable
     */
    public function select(string $name): bool
    {
        if ($this->isAsync()) {
            $this->options['select'] = $name;
            return $this->sendCommand(__FUNCTION__, [$name]);
        }

        $result = $this->command(__FUNCTION__, [$name]);
        if ($result && $result->success) {
            $this->options['select'] = $name;
            return true;
        }
        return false;
    }

    /**
     * @return bool
     * @throws Throwable
     */
    public function ping(): bool
    {
        if ($this->isAsync()) {
            // 异步模式下回包交给事件回调，避免挂起的读取抢占后续推送消息
            return $this->sendCommand(Command::COMMAND_PING);
        }
        return (bool)$this->command(Command::COMMAND_PING)?->success;
    }

    /**
     * @param string $name
     * @param array $args
     * @return Result|null
     * @throws Throwable
     */
    public function command(string $name, array $args = []): ?Result
    {
        $id = $this->nextRequestId();
        if (!$this->sendCommand($name, $args, $id)) {
            return null;
        }
        if ($this->isAsync()) {
            // 异步连接不在这里等待响应，响应由事件回调处理
            return null;
        }

        // 只认自己这单的响应；旧版服务端不回写 id，此时兼容无 id 的非推送帧
        return $this->read(fn(Result $frame): bool => $frame->id === $id
            || ($frame->id === null && !$this->isPushResult($frame)));
    }

    /**
     * @param string $name
     * @param array $args
     * @param string|null $id
     * @return bool
     */
    public function sendCommand(string $name, array $args = [], ?string $id = null): bool
    {
        return (bool)$this->send(Command::build($name, $args, $id));
    }

    /**
     * @param callable|null $match 只返回匹配的帧，其余帧交给 EVENT_DATA 订阅方
     * @return Result|null
     * @throws Throwable
     */
    public function read(?callable $match = null): ?Result
    {
        while (true) {
            $buffer = $this->recv(['timeout' => (float)($this->options['recv_timeout'] ?? 0)]);
            if (!$buffer) {
                return null;
            }

            $result = Result::parse($buffer);
            if ($match === null || $this->isMatched($match, $result)) {
                return $result;
            }
            $this->fireEvent(Constants::EVENT_DATA, $result);
        }
    }

    /**
     * @return string
     */
    protected function nextRequestId(): string
    {
        return uniqid((string)++$this->requestId, true);
    }

    /**
     * 取出结果中的业务负载：队列/频道命令返回 ['type' => ..., 'data' => ...] 信封，这里统一解包
     * @param Result|null $result
     * @return mixed
     */
    protected function payload(?Result $result): mixed
    {
        if ($result === null) {
            return null;
        }

        $data = $result->data;
        if (is_array($data) && array_key_exists('data', $data)) {
            return $data['data'];
        }

        return $data;
    }

    /**
     * 是否为服务端主动推送帧（频道消息 / 队列投递），这类帧没有请求 id
     * @param Result $result
     * @return bool
     */
    protected function isPushResult(Result $result): bool
    {
        $data = $result->data;
        if (!is_array($data) || !isset($data['type'])) {
            return false;
        }

        return in_array($data['type'], ['message', 'consume'], true);
    }

    /**
     * @return void
     * @throws Throwable
     */
    protected function onConnectAfter(): void
    {
        $password = (string)$this->options['password'];
        if ($password !== '') {
            $this->auth($password);
        }

        $select = (string)$this->options['select'];
        if ($select !== 'default') {
            $this->select($select);
        }
    }
}