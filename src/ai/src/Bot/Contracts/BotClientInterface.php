<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Contracts;

use Larmias\Ai\Bot\Message\IncomingEvent;
use Larmias\Ai\Bot\Message\IncomingMessage;
use Larmias\Ai\Bot\Message\MediaRef;
use Larmias\Ai\Bot\Reply\ImageItem;
use Larmias\Ai\Bot\Reply\StreamSession;
use Larmias\Ai\Bot\Reply\TemplateCard;

/**
 * 智能机器人客户端。
 */
interface BotClientInterface
{
    public function getBotId(): string;

    /**
     * 注册事件监听，可同时传入多个事件名。
     *
     * 事件：message、message.{type}、event、event.{eventtype}、
     * connected、authenticated、disconnected、reconnecting、error。
     *
     * @param array<int, string>|string $events
     */
    public function on(array|string $events, callable $listener): static;

    public function off(string $event, ?callable $listener = null): static;

    /**
     * 建立连接并完成订阅认证。
     */
    public function connect(): void;

    /**
     * 在协程中启动接收循环，非阻塞。
     */
    public function start(): void;

    /**
     * 阻塞运行接收循环，直到手动断开或重连次数耗尽。
     */
    public function run(?float $pollInterval = null): void;

    /**
     * 处理一次接收（短轮询），便于接入自定义定时器。
     */
    public function pump(?float $timeout = null): void;

    public function disconnect(): void;

    public function isConnected(): bool;

    public function isAuthenticated(): bool;

    /**
     * 发送命令并等待回执。
     *
     * @param null|array<string, mixed> $body
     * @return array<string, mixed> 回执帧
     */
    public function command(string $cmd, ?array $body = null, ?float $timeout = null): array;

    /**
     * 通过回调帧的 req_id 回复任意消息体。
     *
     * @param array<string, mixed>|IncomingEvent|IncomingMessage $source
     * @param array<string, mixed> $body
     */
    public function replyMessage(array|IncomingEvent|IncomingMessage $source, array $body, ?string $cmd = null): bool;

    /**
     * 流式回复。
     *
     * @param array<string, mixed>|IncomingEvent|IncomingMessage $source
     * @param array<int, array<string, mixed>|ImageItem|string> $imageItems
     */
    public function replyStream(
        array|IncomingEvent|IncomingMessage $source,
        string $streamId,
        string $content,
        bool $finish = false,
        array $imageItems = [],
        ?string $feedbackId = null,
    ): bool;

    /**
     * 创建流式会话，自动累积增量并结束。
     *
     * @param array<string, mixed>|IncomingEvent|IncomingMessage $source
     */
    public function stream(array|IncomingEvent|IncomingMessage $source, ?string $streamId = null): StreamSession;

    /**
     * 回复欢迎语（进入会话事件），支持文本或模板卡片。
     *
     * @param array<string, mixed>|IncomingEvent|IncomingMessage $source
     * @param array<string, mixed>|string|TemplateCard $content
     */
    public function replyWelcome(array|IncomingEvent|IncomingMessage $source, array|string|TemplateCard $content): bool;

    /**
     * 回复模板卡片。
     *
     * @param array<string, mixed>|IncomingEvent|IncomingMessage $source
     * @param array<string, mixed>|TemplateCard $card
     */
    public function replyTemplateCard(
        array|IncomingEvent|IncomingMessage $source,
        array|TemplateCard $card,
        ?string $feedbackId = null,
    ): bool;

    /**
     * 流式消息 + 模板卡片组合回复。
     *
     * options: image_items、feedback、card、card_feedback
     *
     * @param array<string, mixed>|IncomingEvent|IncomingMessage $source
     * @param array<string, mixed> $options
     */
    public function replyStreamWithCard(
        array|IncomingEvent|IncomingMessage $source,
        string $streamId,
        string $content,
        bool $finish = false,
        array $options = [],
    ): bool;

    /**
     * 更新模板卡片，task_id 必须与回调中的一致。
     *
     * @param array<string, mixed>|IncomingEvent|IncomingMessage $source
     * @param array<string, mixed>|TemplateCard $card
     * @param array<int, string> $userids
     */
    public function updateTemplateCard(
        array|IncomingEvent|IncomingMessage $source,
        array|TemplateCard $card,
        array $userids = [],
    ): bool;

    /**
     * 主动推送消息，chatid 单聊填 userid、群聊填 chatid。
     *
     * @param array<string, mixed>|TemplateCard $body
     */
    public function sendMessage(string $chatId, array|TemplateCard $body): bool;

    /**
     * 回复媒体消息（需先上传临时素材）。
     *
     * @param array<string, mixed>|IncomingEvent|IncomingMessage $source
     * @param array<string, string> $video title / description
     */
    public function replyMedia(
        array|IncomingEvent|IncomingMessage $source,
        string $type,
        string $mediaId,
        array $video = [],
    ): bool;

    /**
     * 主动推送媒体消息。
     *
     * @param array<string, string> $video
     */
    public function sendMediaMessage(string $chatId, string $type, string $mediaId, array $video = []): bool;

    /**
     * 上传临时素材（file/image/voice/video），返回 media_id。
     *
     * @return array{type: string, media_id: string, created_at: string}
     */
    public function uploadMedia(string $content, string $type, string $filename): array;

    /**
     * @return array{type: string, media_id: string, created_at: string}
     */
    public function uploadMediaFile(string $path, string $type = 'file', ?string $filename = null): array;

    /**
     * 下载并解密媒体资源。
     *
     * @return array{content: string, filename: null|string}
     */
    public function downloadFile(string $url, ?string $aesKey = null): array;

    /**
     * @return array{content: string, filename: null|string}
     */
    public function download(MediaRef $media): array;

    /**
     * 该回调是否有回复仍在等待回执（流式场景可用于跳过中间帧）。
     *
     * @param array<string, mixed>|IncomingEvent|IncomingMessage $source
     */
    public function hasPendingReply(array|IncomingEvent|IncomingMessage $source): bool;
}
