<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Support;

use Larmias\Ai\Bot\Exceptions\BotException;

use function base64_decode;
use function chr;
use function ord;
use function str_repeat;
use function strlen;
use function substr;

/**
 * 企业微信多媒体资源解密。
 *
 * 长连接模式下 image / file / video 结构体会返回独立 aeskey，
 * 加密方式为 AES-256-CBC，IV 取 aeskey 前 16 字节，
 * 数据使用 PKCS#7 填充至 32 字节的倍数（与官方 SDK 一致，填充值最大 32）。
 */
final class Crypto
{
    public static function decrypt(string $encrypted, string $aesKey): string
    {
        $key = $aesKey !== '' ? base64_decode($aesKey . str_repeat('=', (4 - strlen($aesKey) % 4) % 4), true) : false;

        if ($key === false || strlen($key) !== 32) {
            throw new BotException('无效的 aeskey，需要 Base64 编码的 32 字节密钥。');
        }

        if ($encrypted === '') {
            throw new BotException('待解密内容为空。');
        }

        // AES 分组为 16 字节，服务端按 32 字节对齐；补零只会掩盖密文被截断的事实并解出错误数据
        if (strlen($encrypted) % 16 !== 0) {
            throw new BotException('文件解密失败，密文长度不是 16 字节的倍数。');
        }

        $decrypted = openssl_decrypt(
            $encrypted,
            'AES-256-CBC',
            $key,
            OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
            substr($key, 0, 16)
        );

        if ($decrypted === false) {
            throw new BotException('文件解密失败，aeskey 或密文可能不正确。');
        }

        return self::stripPadding($decrypted);
    }

    /**
     * 去除 PKCS#7 填充，填充值范围 1~32。
     */
    private static function stripPadding(string $data): string
    {
        $length = strlen($data);

        if ($length === 0) {
            return $data;
        }

        $pad = ord($data[$length - 1]);

        if ($pad < 1 || $pad > 32 || $pad > $length) {
            throw new BotException('文件解密失败，PKCS#7 填充不合法。');
        }

        $expected = str_repeat(chr($pad), $pad);
        if (substr($data, -$pad) !== $expected) {
            throw new BotException('文件解密失败，PKCS#7 填充不一致。');
        }

        return substr($data, 0, $length - $pad);
    }
}
