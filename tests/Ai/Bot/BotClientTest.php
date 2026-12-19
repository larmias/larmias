<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Bot;

use Larmias\Ai\Bot\BotClient;
use Larmias\Ai\Bot\Exceptions\BotAuthException;
use Larmias\Ai\Bot\Exceptions\BotException;
use Larmias\Ai\Bot\Message\IncomingEvent;
use Larmias\Ai\Bot\Message\IncomingMessage;
use Larmias\Ai\Bot\Protocol;
use Larmias\Ai\Bot\Reply\ImageItem;
use Larmias\Ai\Bot\Reply\TemplateCard;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\TimerInterface;
use LarmiasTest\Ai\Bot\Stub\FakeCoroutine;
use LarmiasTest\Ai\Bot\Stub\FakeCoroutineCallable;
use LarmiasTest\Ai\Bot\Stub\FakeTransport;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

use function array_filter;
use function array_values;
use function mb_check_encoding;
use function str_repeat;
use function strlen;
use function usleep;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class BotClientTest extends TestCase
{
    private FakeTransport $transport;

    private BotClient $client;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->client = new BotClient([
            'bot_id' => 'bot-1',
            'secret' => 'secret-1',
            'heartbeat_interval' => 30000,
            'request_timeout' => 1,
        ], $this->transport);
    }

    public function testConnectSendsSubscribeWithCredentials(): void
    {
        $events = [];
        $this->client->on('connected', static function () use (&$events): void {
            $events[] = 'connected';
        });
        $this->client->on('authenticated', static function () use (&$events): void {
            $events[] = 'authenticated';
        });

        $this->client->connect();

        $frames = $this->transport->framesOf(Protocol::CMD_SUBSCRIBE);
        self::assertCount(1, $frames);
        self::assertSame('bot-1', $frames[0]['body']['bot_id']);
        self::assertSame('secret-1', $frames[0]['body']['secret']);
        self::assertSame(['connected', 'authenticated'], $events);
        self::assertTrue($this->client->isConnected());
        self::assertTrue($this->client->isAuthenticated());
    }

    public function testConnectReportsAuthFailure(): void
    {
        $this->transport->ackOverrides[Protocol::CMD_SUBSCRIBE] = ['errcode' => 40001, 'errmsg' => 'invalid secret'];

        $this->expectException(BotAuthException::class);
        $this->expectExceptionMessage('invalid secret');

        try {
            $this->client->connect();
        } finally {
            self::assertFalse($this->client->isConnected());
            self::assertFalse($this->client->isAuthenticated());
        }
    }

    public function testPumpDispatchesTextMessage(): void
    {
        $this->client->connect();

        $received = [];
        $this->client->on('message.text', static function (IncomingMessage $message, array $frame) use (&$received): void {
            $received[] = [$message, $frame];
        });

        $this->transport->push([
            'cmd' => Protocol::CMD_MSG_CALLBACK,
            'headers' => ['req_id' => 'req-1'],
            'body' => [
                'msgid' => 'm-1',
                'aibotid' => 'bot-1',
                'chatid' => 'chat-1',
                'chattype' => 'group',
                'from' => ['userid' => 'u-1'],
                'msgtype' => 'text',
                'text' => ['content' => '@robot hello'],
            ],
        ]);

        $this->client->pump();

        self::assertCount(1, $received);
        [$message, $frame] = $received[0];
        self::assertSame('req-1', $message->reqId());
        self::assertSame('@robot hello', $message->content());
        self::assertSame('chat-1', $message->chatId());
        self::assertTrue($message->isGroup());
        self::assertSame('text', $frame['body']['msgtype']);
    }

    public function testPumpDispatchesEventCallback(): void
    {
        $this->client->connect();

        $events = [];
        $this->client->on('event.template_card_event', static function (IncomingEvent $event) use (&$events): void {
            $events[] = $event;
        });

        $this->transport->push([
            'cmd' => Protocol::CMD_EVENT_CALLBACK,
            'headers' => ['req_id' => 'evt-1'],
            'body' => [
                'msgid' => 'e-1',
                'aibotid' => 'bot-1',
                'from' => ['userid' => 'u-1'],
                'msgtype' => 'event',
                'event' => [
                    'eventtype' => Protocol::EVENT_TEMPLATE_CARD,
                    'event_key' => 'approve',
                    'task_id' => 'task-1',
                ],
            ],
        ]);

        $this->client->pump();

        self::assertCount(1, $events);
        self::assertSame('approve', $events[0]->eventKey());
        self::assertSame('task-1', $events[0]->taskId());
        self::assertSame('evt-1', $events[0]->reqId());
    }

    public function testReplyStreamKeepsFullContentAndRespectsByteLimit(): void
    {
        $this->client->connect();
        $source = ['headers' => ['req_id' => 'cb-1']];

        $this->client->replyStream($source, 'stream-1', '第一段', false);

        $frame = $this->transport->lastFrame();
        self::assertSame(Protocol::CMD_RESPOND_MSG, $frame['cmd']);
        self::assertSame('cb-1', $frame['headers']['req_id']);
        self::assertSame(Protocol::REPLY_STREAM, $frame['body']['msgtype']);
        self::assertSame('stream-1', $frame['body']['stream']['id']);
        self::assertFalse($frame['body']['stream']['finish']);
        self::assertSame('第一段', $frame['body']['stream']['content']);

        $long = str_repeat('中', 10000);
        $this->client->replyStream(['headers' => ['req_id' => 'cb-2']], 'stream-2', $long, true, [
            ImageItem::fromContent('png-bytes'),
        ]);

        $stream = $this->transport->lastFrame()['body']['stream'];
        self::assertLessThanOrEqual(Protocol::MAX_STREAM_BYTES, strlen($stream['content']));
        self::assertTrue(mb_check_encoding($stream['content'], 'UTF-8'));
        self::assertTrue($stream['finish']);
        self::assertCount(1, $stream['msg_item']);
        self::assertSame('image', $stream['msg_item'][0]['msgtype']);
    }

    public function testRepliesWithSameReqIdAreSerializedUntilAck(): void
    {
        $this->client->connect();
        $source = ['headers' => ['req_id' => 'cb-q']];

        $this->client->replyStream($source, 'stream', 'a', false);
        $this->client->replyStream($source, 'stream', 'ab', false);

        self::assertCount(1, $this->transport->framesOf(Protocol::CMD_RESPOND_MSG));
        self::assertTrue($this->client->hasPendingReply($source));

        $this->transport->push(['headers' => ['req_id' => 'cb-q'], 'errcode' => 0, 'errmsg' => 'ok']);
        $this->client->pump();

        $frames = $this->transport->framesOf(Protocol::CMD_RESPOND_MSG);
        self::assertCount(2, $frames);
        self::assertSame('ab', $frames[1]['body']['stream']['content']);

        $this->transport->push(['headers' => ['req_id' => 'cb-q'], 'errcode' => 0, 'errmsg' => 'ok']);
        $this->client->pump();

        self::assertFalse($this->client->hasPendingReply($source));
    }

    public function testTemplateCardAndUpdatePayload(): void
    {
        $this->client->connect();
        $source = ['headers' => ['req_id' => 'cb-card']];
        $card = TemplateCard::buttonInteraction()
            ->mainTitle('审批')
            ->subTitleText('请选择处理方式')
            ->addButton('通过', 'approve', 1)
            ->taskId('task-1');

        $this->client->replyTemplateCard($source, $card, 'fb-1');

        $body = $this->transport->lastFrame()['body'];
        self::assertSame(Protocol::REPLY_TEMPLATE_CARD, $body['msgtype']);
        self::assertSame('button_interaction', $body['template_card']['card_type']);
        self::assertSame('task-1', $body['template_card']['task_id']);
        self::assertSame('fb-1', $body['template_card']['feedback']['id']);

        $this->transport->push(['headers' => ['req_id' => 'cb-card'], 'errcode' => 0, 'errmsg' => 'ok']);
        $this->client->pump();

        $this->client->updateTemplateCard(['headers' => ['req_id' => 'evt-card']], $card, ['u-1']);

        $frame = $this->transport->lastFrame();
        self::assertSame(Protocol::CMD_RESPOND_UPDATE, $frame['cmd']);
        self::assertSame('update_template_card', $frame['body']['response_type']);
        self::assertSame(['u-1'], $frame['body']['userids']);
    }

    public function testWelcomeAndActivePushPayload(): void
    {
        $this->client->connect();

        $this->client->replyWelcome(['headers' => ['req_id' => 'evt-w']], '欢迎使用');

        $frame = $this->transport->lastFrame();
        self::assertSame(Protocol::CMD_RESPOND_WELCOME, $frame['cmd']);
        self::assertSame(['msgtype' => 'text', 'text' => ['content' => '欢迎使用']], $frame['body']);

        $this->client->sendMessage('u-1', ['msgtype' => 'markdown', 'markdown' => ['content' => '**hi**']]);

        $frame = $this->transport->lastFrame();
        self::assertSame(Protocol::CMD_SEND_MSG, $frame['cmd']);
        self::assertSame('u-1', $frame['body']['chatid']);
        self::assertSame('markdown', $frame['body']['msgtype']);
    }

    public function testMediaReplyPayload(): void
    {
        $this->client->connect();
        $source = ['headers' => ['req_id' => 'cb-media']];

        $this->client->replyMedia($source, Protocol::MSG_FILE, 'media-1');
        self::assertSame(['msgtype' => 'file', 'file' => ['media_id' => 'media-1']], $this->transport->lastFrame()['body']);

        $this->transport->push(['headers' => ['req_id' => 'cb-media'], 'errcode' => 0, 'errmsg' => 'ok']);
        $this->client->pump();

        $this->client->sendMediaMessage('chat-1', Protocol::MSG_VIDEO, 'media-2', ['title' => '演示']);
        $body = $this->transport->lastFrame()['body'];
        self::assertSame('chat-1', $body['chatid']);
        self::assertSame('演示', $body['video']['title']);
    }

    public function testHeartbeatIsSentAndAckResetsMissedCount(): void
    {
        $transport = new FakeTransport();
        $client = new BotClient([
            'bot_id' => 'bot-1',
            'secret' => 'secret-1',
            'heartbeat_interval' => 0,
            'heartbeat_miss_limit' => 2,
            'request_timeout' => 1,
        ], $transport);

        $client->connect();
        $client->pump();
        self::assertCount(1, $transport->framesOf(Protocol::CMD_PING));

        // 读取心跳回执，missedPings 归零，随后继续发送下一次心跳
        $client->pump();
        self::assertCount(2, $transport->framesOf(Protocol::CMD_PING));

        // 回执丢失后累计未响应次数，达到上限即判定连接不可用
        $transport->autoAck = false;
        $client->pump();
        $client->pump();

        $this->expectException(BotException::class);
        $client->pump();
    }

    public function testStreamSessionAccumulatesDeltas(): void
    {
        $this->client->connect();
        $source = ['headers' => ['req_id' => 'cb-s']];

        $session = $this->client->stream($source, 'session-1');
        $session->push('一');
        $this->transport->push(['headers' => ['req_id' => 'cb-s'], 'errcode' => 0, 'errmsg' => 'ok']);
        $this->client->pump();

        $session->push('二');
        $this->transport->push(['headers' => ['req_id' => 'cb-s'], 'errcode' => 0, 'errmsg' => 'ok']);
        $this->client->pump();

        self::assertSame('一二', $session->content());
        self::assertTrue($session->isStarted());

        $session->finish();
        $this->transport->push(['headers' => ['req_id' => 'cb-s'], 'errcode' => 0, 'errmsg' => 'ok']);
        $this->client->pump();

        $stream = $this->transport->lastFrame()['body']['stream'];
        self::assertSame('一二', $stream['content']);
        self::assertTrue($stream['finish']);
        self::assertTrue($session->isFinished());
    }

    public function testPumpSendsHeartbeatEvenWhenFrameArrives(): void
    {
        $transport = new FakeTransport();
        $client = new BotClient([
            'bot_id' => 'bot-1',
            'secret' => 'secret-1',
            'heartbeat_interval' => 0,
            'heartbeat_miss_limit' => 5,
            'request_timeout' => 1,
        ], $transport);

        $client->connect();
        $transport->push($this->textFrame('req-hb'));
        $client->pump();

        self::assertCount(1, $transport->framesOf(Protocol::CMD_PING));
    }

    public function testPumpExpiresAckTimeoutEvenWhenFrameArrives(): void
    {
        $transport = new FakeTransport();
        $client = new BotClient([
            'bot_id' => 'bot-1',
            'secret' => 'secret-1',
            'ack_timeout' => 0.001,
            'request_timeout' => 1,
        ], $transport);

        $client->connect();
        $source = ['headers' => ['req_id' => 'cb-expire']];
        $errors = [];
        $client->on('error', static function (BotException $error) use (&$errors): void {
            $errors[] = $error->getMessage();
        });
        $client->replyStream($source, 'stream', 'a', false);
        $client->replyStream($source, 'stream', 'ab', false);
        self::assertCount(1, $transport->framesOf(Protocol::CMD_RESPOND_MSG));

        usleep(2000);
        $transport->push($this->textFrame('req-expire'));
        $client->pump();

        self::assertCount(1, $transport->framesOf(Protocol::CMD_RESPOND_MSG));
        self::assertCount(1, $errors);
        self::assertStringContainsString('cb-expire', $errors[0]);
        self::assertFalse($client->replyStream($source, 'stream', 'abc'));
        $transport->push(['headers' => $source['headers'], 'errcode' => 0]);
        $client->pump();
        self::assertCount(1, $transport->framesOf(Protocol::CMD_RESPOND_MSG));
        self::assertTrue($client->replyStream($source, 'stream', 'new'));
    }

    public function testAuthenticatedListenerCanSendWithAnImmediateAck(): void
    {
        $transport = new class extends FakeTransport {
            public ?BotClient $client = null;

            public function send(string $payload): bool
            {
                $sent = parent::send($payload);
                if ($this->lastFrame()['cmd'] === Protocol::CMD_SEND_MSG) {
                    $this->client->pump();
                }
                return $sent;
            }
        };
        $client = new BotClient(['bot_id' => 'test', 'secret' => 'test', 'request_timeout' => 0.1], $transport);
        $transport->client = $client;
        $sent = false;
        $client->on('authenticated', function () use ($client, &$sent): void {
            $sent = $client->sendMessage('chat', ['msgtype' => 'markdown']);
        });
        $client->connect();
        self::assertTrue($sent);
    }

    public function testStreamUpdatesReplaceQueuedFrameAndFinishIsNeverDropped(): void
    {
        $transport = new FakeTransport();
        $client = new BotClient(['bot_id' => 'test', 'secret' => 'test', 'max_reply_queue' => 1], $transport);
        $client->connect();
        $source = ['headers' => ['req_id' => 'busy']];
        $session = $client->stream($source);
        self::assertTrue($session->push('a'));
        self::assertTrue($session->push('b'));
        // 队列满时新的流式帧取代较早的未完成流式帧，不再被拒绝
        self::assertTrue($session->update('abc'));
        self::assertSame('abc', $session->content());
        // 结束帧同样不会被丢弃
        self::assertTrue($session->finish('final'));
        self::assertTrue($session->isFinished());
        $transport->push(['headers' => $source['headers'], 'errcode' => 0]);
        $client->pump();
        self::assertCount(2, $transport->framesOf(Protocol::CMD_RESPOND_MSG));
        self::assertTrue($transport->lastFrame()['body']['stream']['finish']);
        self::assertSame('final', $transport->lastFrame()['body']['stream']['content']);
    }

    public function testStreamFinishSurvivesReplyQueueFlood(): void
    {
        $transport = new FakeTransport();
        $client = new BotClient(['bot_id' => 'test', 'secret' => 'test', 'max_reply_queue' => 3], $transport);
        $client->connect();
        $source = ['headers' => ['req_id' => 'flood']];
        $session = $client->stream($source);

        foreach (['1', '2', '3', '4', '5'] as $delta) {
            self::assertTrue($session->push($delta));
        }

        self::assertTrue($session->finish());
        self::assertTrue($session->isFinished());
        self::assertCount(1, $transport->framesOf(Protocol::CMD_RESPOND_MSG));

        for ($i = 0; $i < 4; ++$i) {
            $transport->push(['headers' => $source['headers'], 'errcode' => 0]);
            $client->pump();
        }

        $frames = $transport->framesOf(Protocol::CMD_RESPOND_MSG);
        self::assertCount(4, $frames);
        $finishes = array_values(array_filter(
            $frames,
            static fn (array $frame): bool => ($frame['body']['stream']['finish'] ?? false) === true
        ));
        self::assertCount(1, $finishes);
        self::assertSame('12345', $finishes[0]['body']['stream']['content']);
    }

    public function testEarlyMessagesRunInOrderAndCanSendCommandsAfterAuthentication(): void
    {
        $events = [];
        $this->client->on('authenticated', function () use (&$events) {
            $events[] = 'authenticated';
        });
        $this->client->on('message.text', function (IncomingMessage $message) use (&$events) {
            $events[] = $message->reqId();
            $this->client->sendMessage('chat', ['msgtype' => 'markdown']);
        });
        $this->transport->push($this->textFrame('first'));
        $this->transport->push($this->textFrame('second'));
        $this->client->connect();
        self::assertSame(['authenticated', 'first', 'second'], $events);
        self::assertCount(2, $this->transport->framesOf(Protocol::CMD_SEND_MSG));
    }

    public function testFailedAuthenticationDiscardsEarlyCallbacks(): void
    {
        $received = [];
        $this->client->on('message.text', function (IncomingMessage $message) use (&$received) {
            $received[] = $message->reqId();
        });
        $this->transport->push($this->textFrame('stale'));
        $this->transport->ackOverrides[Protocol::CMD_SUBSCRIBE] = ['errcode' => 1];
        try {
            $this->client->connect();
            self::fail('Expected subscription rejection');
        } catch (BotAuthException) {
            $this->transport->ackOverrides = [];
        }
        $this->client->connect();
        self::assertSame([], $received);
    }

    public function testExpiredReplyLimitClosesTheOldConnection(): void
    {
        $client = new BotClient([
            'bot_id' => 'test', 'secret' => 'test', 'ack_timeout' => 0.001, 'max_expired_replies' => 2,
        ], $this->transport);
        $client->connect();
        foreach (['a', 'b', 'c'] as $id) {
            $client->replyStream(['headers' => ['req_id' => $id]], 'stream', 'first');
        }
        usleep(5000);
        try {
            $client->pump();
            self::fail('Expected the saturated connection to close');
        } catch (BotException) {
            self::assertFalse($client->isConnected());
            self::assertFalse($client->isAuthenticated());
        }
        $client->connect();
        self::assertTrue($client->replyStream(['headers' => ['req_id' => 'a']], 'new-stream', 'fresh'));
    }

    public function testStartDefersAuthenticationToTheCoroutine(): void
    {
        $coroutine = $this->createMock(CoroutineInterface::class);
        $task = null;
        $coroutine->method('create')->willReturnCallback(function (callable $callback) use (&$task) {
            $task = $callback;
            return new FakeCoroutineCallable();
        });
        $client = new BotClient(['bot_id' => 'test', 'secret' => 'test'], $this->transport, coroutine: $coroutine);
        $client->on('authenticated', fn () => $client->disconnect());
        $client->start();
        self::assertSame([], $this->transport->sent);
        self::assertIsCallable($task);
        $task();
        self::assertCount(1, $this->transport->framesOf(Protocol::CMD_SUBSCRIBE));
        self::assertFalse($client->isConnected());
    }

    public function testStartResetsRunningWhenLoopThrows(): void
    {
        $transport = new FakeTransport();
        $timer = $this->createMock(TimerInterface::class);
        $timer->method('sleep')->willThrowException(new RuntimeException('timer is down'));

        $client = new BotClient([
            'bot_id' => 'bot-1',
            'secret' => 'secret-1',
            'heartbeat_interval' => 0,
            'heartbeat_miss_limit' => 0,
            'request_timeout' => 1,
        ], $transport, null, new FakeCoroutine(), $timer);

        $client->start();

        $running = new ReflectionProperty(BotClient::class, 'running');

        // 消费协程异常退出后必须复位运行状态，否则 start() 会永远认为已经在运行
        self::assertFalse($running->getValue($client));
    }

    public function testRunClosesTransportWhenLoopEnds(): void
    {
        $transport = new FakeTransport();
        $client = new BotClient([
            'bot_id' => 'bot-1',
            'secret' => 'secret-1',
            'heartbeat_interval' => 0,
            'heartbeat_miss_limit' => 0,
            'max_reconnect_attempts' => 0,
            'request_timeout' => 1,
        ], $transport);

        $client->run(0.01);

        self::assertFalse($transport->connected);
        self::assertFalse($client->isConnected());
        self::assertFalse($client->isAuthenticated());
    }

    public function testReconnectClearsPendingCommandState(): void
    {
        $transport = new FakeTransport();
        $client = new BotClient([
            'bot_id' => 'bot-1',
            'secret' => 'secret-1',
            'heartbeat_interval' => 0,
            'heartbeat_miss_limit' => 0,
            'max_reconnect_attempts' => 1,
            'reconnect_interval' => 0,
            'request_timeout' => 1,
        ], $transport);

        $client->connect();

        $waiting = new ReflectionProperty(BotClient::class, 'waiting');
        $waiting->setValue($client, ['stale-req' => true]);

        $reconnect = new ReflectionMethod(BotClient::class, 'reconnect');
        $running = new ReflectionProperty(BotClient::class, 'running');
        $running->setValue($client, true);

        self::assertTrue($reconnect->invoke($client));
        self::assertSame([], $waiting->getValue($client));
    }

    /**
     * @return array<string, mixed>
     */
    private function textFrame(string $reqId): array
    {
        return [
            'cmd' => Protocol::CMD_MSG_CALLBACK,
            'headers' => ['req_id' => $reqId],
            'body' => [
                'msgid' => 'm-' . $reqId,
                'aibotid' => 'bot-1',
                'chatid' => 'chat-1',
                'chattype' => 'single',
                'from' => ['userid' => 'u-1'],
                'msgtype' => 'text',
                'text' => ['content' => 'hello'],
            ],
        ];
    }
}
