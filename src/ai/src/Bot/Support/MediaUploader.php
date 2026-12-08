<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Support;

use Larmias\Ai\Bot\Contracts\BotClientInterface;
use Larmias\Ai\Bot\Exceptions\BotException;
use Larmias\Ai\Bot\Protocol;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\TimerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function base64_encode;
use function ceil;
use function is_array;
use function md5;
use function sprintf;
use function strlen;
use function substr;
use function usleep;

/**
 * 临时素材分片上传器。
 *
 * 通过长连接执行 init → chunk × N → finish 三步上传，
 * 单个分片 512KB（Base64 编码前），最多 100 个分片（约 50MB）。
 */
class MediaUploader
{
    public function __construct(
        private readonly BotClientInterface $client,
        private readonly ?LoggerInterface $logger = null,
        private readonly int $maxRetries = 2,
        private readonly ?TimerInterface $timer = null,
        private readonly ?CoroutineInterface $coroutine = null,
    ) {
    }

    /**
     * @return array{type: string, media_id: string, created_at: string}
     */
    public function upload(string $content, string $type, string $filename): array
    {
        if (! Protocol::isMediaType($type)) {
            throw new BotException('不支持的素材类型: ' . $type);
        }

        $totalSize = strlen($content);

        if ($totalSize === 0) {
            throw new BotException('素材内容为空。');
        }

        $totalChunks = (int) ceil($totalSize / Protocol::CHUNK_SIZE);

        if ($totalChunks > Protocol::MAX_CHUNKS) {
            throw new BotException(sprintf(
                '素材过大：需要 %d 个分片，超过上限 %d（约 50MB）。',
                $totalChunks,
                Protocol::MAX_CHUNKS
            ));
        }

        $init = $this->client->command(Protocol::CMD_UPLOAD_INIT, [
            'type' => $type,
            'filename' => $filename,
            'total_size' => $totalSize,
            'total_chunks' => $totalChunks,
            'md5' => md5($content),
        ]);

        $body = is_array($init['body'] ?? null) ? $init['body'] : [];
        $uploadId = (string) ($body['upload_id'] ?? '');

        if ($uploadId === '') {
            throw new BotException('上传初始化失败，未返回 upload_id。');
        }

        $this->logger?->debug(sprintf(
            '素材上传开始: type=%s, filename=%s, size=%d, chunks=%d, upload_id=%s',
            $type,
            $filename,
            $totalSize,
            $totalChunks,
            $uploadId
        ));

        for ($index = 0; $index < $totalChunks; ++$index) {
            $this->sendChunk($uploadId, $index, substr($content, $index * Protocol::CHUNK_SIZE, Protocol::CHUNK_SIZE));
        }

        $finish = $this->client->command(Protocol::CMD_UPLOAD_FINISH, ['upload_id' => $uploadId]);
        $body = is_array($finish['body'] ?? null) ? $finish['body'] : [];
        $mediaId = (string) ($body['media_id'] ?? '');

        if ($mediaId === '') {
            throw new BotException('上传完成失败，未返回 media_id。');
        }

        $this->logger?->info(sprintf('素材上传完成: media_id=%s', $mediaId));

        return [
            'type' => (string) ($body['type'] ?? $type),
            'media_id' => $mediaId,
            'created_at' => (string) ($body['created_at'] ?? ''),
        ];
    }

    /**
     * 分片下标从 0 开始，与官方 SDK 实现保持一致。
     */
    private function sendChunk(string $uploadId, int $index, string $chunk): void
    {
        $attempt = 0;

        while (true) {
            try {
                $this->client->command(Protocol::CMD_UPLOAD_CHUNK, [
                    'upload_id' => $uploadId,
                    'chunk_index' => $index,
                    'base64_data' => base64_encode($chunk),
                ]);

                return;
            } catch (Throwable $e) {
                if (++$attempt > $this->maxRetries) {
                    throw $e;
                }

                $this->logger?->warning(sprintf('分片 %d 上传失败，第 %d 次重试: %s', $index, $attempt, $e->getMessage()));
                $this->sleep(0.5 * $attempt);
            }
        }
    }

    /**
     * 重试等待：协程环境让出执行权，否则退回阻塞等待。
     */
    private function sleep(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        if ($this->timer !== null && $this->coroutine !== null && $this->coroutine->isCoroutine()) {
            $this->timer->sleep($seconds);

            return;
        }

        usleep((int) ($seconds * 1000000));
    }
}
