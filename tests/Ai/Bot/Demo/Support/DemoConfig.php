<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Bot\Demo\Support;

use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;

use function extension_loaded;
use function getenv;
use function trim;

/**
 * 案例配置：凭证只从环境变量读取，不做任何本地模拟。
 *
 * 需要的环境变量：
 *   WECOM_BOT_ID       企业微信智能机器人 BotID
 *   WECOM_BOT_SECRET   长连接专用 Secret
 * 可选：
 *   WECOM_BOT_WS_URL   私有部署的长连接地址
 *   BOT_DEMO_HOST      监听地址，默认 127.0.0.1
 *   BOT_DEMO_PORT      页面端口，默认 9603
 *   BOT_DEMO_WS_PORT   控制台 WebSocket 端口，默认 9604
 */
final class DemoConfig
{
    /** ai.bot.bots 下的机器人名称 */
    public const BOT = 'demo';

    public static function host(): string
    {
        $host = trim((string) getenv('BOT_DEMO_HOST'));

        return $host !== '' ? $host : '127.0.0.1';
    }

    public static function port(): int
    {
        return self::intEnv('BOT_DEMO_PORT', 9603);
    }

    public static function wsPort(): int
    {
        return self::intEnv('BOT_DEMO_WS_PORT', 9604);
    }

    public static function botId(): string
    {
        return trim((string) getenv('WECOM_BOT_ID'));
    }

    public static function secret(): string
    {
        return trim((string) getenv('WECOM_BOT_SECRET'));
    }

    public static function wsUrl(): string
    {
        $url = trim((string) getenv('WECOM_BOT_WS_URL'));

        return $url !== '' ? $url : 'wss://openws.work.weixin.qq.com';
    }

    /**
     * 收到的媒体文件落盘目录，默认 tests/App/runtime/bot-demo/media。
     */
    public static function mediaPath(): string
    {
        $path = trim((string) getenv('BOT_DEMO_MEDIA'));

        return $path !== '' ? $path : dirname(__DIR__, 4) . '/App/runtime/bot-demo/media';
    }

    /**
     * 启动前校验，返回错误说明；通过时返回 null。
     */
    public static function validate(): ?string
    {
        if (! extension_loaded('swoole')) {
            return '未安装 swoole 扩展，本案例只支持 Swoole 引擎运行。';
        }

        if (self::botId() === '' || self::secret() === '') {
            return "缺少企业微信智能机器人凭证，请先设置环境变量：\n"
                . "  export WECOM_BOT_ID=你的机器人ID\n"
                . "  export WECOM_BOT_SECRET=你的长连接密钥\n"
                . '（企业微信管理后台 → 智能机器人 → API 模式 → 长连接）';
        }

        return null;
    }

    /**
     * 把案例配置写进全局配置，不修改 tests/App 下的共享文件。
     */
    public static function register(ContainerInterface $container): void
    {
        /** @var ConfigInterface $config */
        $config = $container->get(ConfigInterface::class);

        $config->set([
            'ai.bot.default' => self::BOT,
            'ai.bot.bots.' . self::BOT => [
                'driver' => 'wecom',
                'bot_id' => self::botId(),
                'secret' => self::secret(),
                'ws_url' => self::wsUrl(),
                'heartbeat_interval' => 30000,
                'heartbeat_miss_limit' => 2,
                'reconnect_interval' => 1000,
                'reconnect_max_delay' => 30000,
                'max_reconnect_attempts' => 10,
                'request_timeout' => 10,
                'ack_timeout' => 5,
                'max_expired_replies' => 1024,
                'max_reply_queue' => 500,
                // 必须显式开启：传输在构造时若拿不到 Runtime 的事件循环会退回同步阻塞模式
                'transport' => ['async' => true],
            ],
        ]);
    }

    private static function intEnv(string $name, int $default): int
    {
        $value = trim((string) getenv($name));

        return $value === '' ? $default : (int) $value;
    }
}
