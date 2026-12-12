<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Bot;

use Larmias\Ai\Bot\Message\IncomingEvent;
use Larmias\Ai\Bot\Message\IncomingMessage;
use Larmias\Ai\Bot\Protocol;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class MessageTest extends TestCase
{
    public function testTextMessageAccessors(): void
    {
        $message = IncomingMessage::fromFrame($this->frame([
            'msgid' => 'm-1',
            'aibotid' => 'bot-1',
            'chatid' => 'u-1',
            'chattype' => 'single',
            'from' => ['userid' => 'u-1'],
            'msgtype' => 'text',
            'text' => ['content' => '你好'],
            'response_url' => 'https://example.test/reply',
            'create_time' => 1700000000,
        ]));

        self::assertNotNull($message);
        self::assertSame('m-1', $message->id());
        self::assertSame('你好', $message->content());
        self::assertSame('你好', $message->text());
        self::assertNull($message->voiceText());
        self::assertTrue($message->isSingle());
        self::assertFalse($message->isGroup());
        self::assertSame('u-1', $message->userId());
        self::assertSame('https://example.test/reply', $message->responseUrl());
        self::assertSame(1700000000, $message->createdAt());
        self::assertSame('cb-1', $message->reqId());
    }

    public function testImageMessageCarriesAesKey(): void
    {
        $message = IncomingMessage::fromFrame($this->frame([
            'msgtype' => 'image',
            'image' => ['url' => 'https://example.test/a.png', 'aeskey' => 'a2V5'],
        ]));

        $image = $message?->image();
        self::assertNotNull($image);
        self::assertSame(Protocol::MSG_IMAGE, $image->type());
        self::assertSame('https://example.test/a.png', $image->url());
        self::assertSame('a2V5', $image->aesKey());
        self::assertTrue($image->isEncrypted());
        self::assertSame(['url' => 'https://example.test/a.png', 'aeskey' => 'a2V5'], $image->toArray());
    }

    public function testMixedMessageJoinsTextItems(): void
    {
        $message = IncomingMessage::fromFrame($this->frame([
            'msgtype' => 'mixed',
            'mixed' => [
                'msg_item' => [
                    ['msgtype' => 'text', 'text' => ['content' => '第一段']],
                    ['msgtype' => 'image', 'image' => ['url' => 'https://example.test/1.png', 'aeskey' => 'k']],
                    ['msgtype' => 'text', 'text' => ['content' => '第二段']],
                ],
            ],
        ]));

        self::assertSame('第一段第二段', $message?->content());
        self::assertCount(1, $message?->mixed()?->images() ?? []);
    }

    public function testVoiceMessageUsesRecognizedText(): void
    {
        $message = IncomingMessage::fromFrame($this->frame([
            'msgtype' => 'voice',
            'voice' => ['content' => '语音转写内容'],
        ]));

        self::assertSame('语音转写内容', $message?->content());
        self::assertNull($message?->text());
    }

    public function testQuoteIsParsed(): void
    {
        $message = IncomingMessage::fromFrame($this->frame([
            'msgtype' => 'text',
            'text' => ['content' => '回复这句话'],
            'quote' => [
                'msgtype' => 'text',
                'text' => ['content' => '被引用的内容'],
            ],
        ]));

        $quote = $message?->quote();
        self::assertNotNull($quote);
        self::assertSame('text', $quote->type());
        self::assertSame('被引用的内容', $quote->content());
    }

    public function testInvalidFrameReturnsNull(): void
    {
        self::assertNull(IncomingMessage::fromFrame(['headers' => ['req_id' => 'x']]));
        self::assertNull(IncomingEvent::fromFrame(['body' => ['msgtype' => 'event']]));
    }

    public function testEventAccessors(): void
    {
        $event = IncomingEvent::fromFrame([
            'headers' => ['req_id' => 'evt-1'],
            'body' => [
                'msgid' => 'e-1',
                'aibotid' => 'bot-1',
                'chatid' => 'chat-1',
                'chattype' => 'group',
                'from' => ['userid' => 'u-1'],
                'msgtype' => 'event',
                'event' => ['eventtype' => Protocol::EVENT_ENTER_CHAT],
            ],
        ]);

        self::assertNotNull($event);
        self::assertSame(Protocol::EVENT_ENTER_CHAT, $event->type());
        self::assertTrue($event->is(Protocol::EVENT_ENTER_CHAT));
        self::assertTrue($event->isGroup());
        self::assertSame('u-1', $event->userId());
        self::assertNull($event->eventKey());
        self::assertSame('evt-1', $event->reqId());
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function frame(array $body): array
    {
        return [
            'cmd' => Protocol::CMD_MSG_CALLBACK,
            'headers' => ['req_id' => 'cb-1'],
            'body' => $body,
        ];
    }
}
