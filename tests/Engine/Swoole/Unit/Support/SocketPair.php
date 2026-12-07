<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole\Unit\Support;

/**
 * 跨平台的全双工 socket 对辅助。
 *
 * Unix 下使用 stream_socket_pair(AF_UNIX)，Windows 下 AF_UNIX 不可用，
 * 退化为本机 TCP loopback：监听一个随机端口并接受一个连接。
 */
final class SocketPair
{
    /**
     * @return array{0: resource, 1: resource}
     */
    public static function make(): array
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            if ($pair !== false) {
                return $pair;
            }
        }

        // Windows / AF_UNIX 不可用：用 TCP loopback 建立一对互通连接
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($listener === false) {
            throw new \RuntimeException('Cannot create loopback server: ' . $errstr);
        }
        $name = stream_socket_get_name($listener, false);
        $client = stream_socket_client('tcp://' . $name, $errno, $errstr, 1);
        if ($client === false) {
            fclose($listener);
            throw new \RuntimeException('Cannot connect loopback server: ' . $errstr);
        }
        $server = stream_socket_accept($listener, 1);
        fclose($listener);
        if ($server === false) {
            fclose($client);
            throw new \RuntimeException('Cannot accept loopback connection.');
        }
        stream_set_blocking($server, false);
        stream_set_blocking($client, false);

        return [$server, $client];
    }
}
