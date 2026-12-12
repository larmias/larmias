<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Bot;

use Larmias\Ai\Bot\BotClient;
use Larmias\Ai\Bot\Exceptions\BotException;
use Larmias\Ai\Bot\Protocol;
use LarmiasTest\Ai\Bot\Stub\FakeTransport;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function base64_decode;
use function str_repeat;
use function strlen;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class MediaUploaderTest extends TestCase
{
    private FakeTransport $transport;

    private BotClient $client;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->client = new BotClient([
            'bot_id' => 'bot-1',
            'secret' => 'secret-1',
            'request_timeout' => 1,
        ], $this->transport);

        $this->transport->responses[Protocol::CMD_UPLOAD_INIT] = ['upload_id' => 'up-1'];
        $this->transport->responses[Protocol::CMD_UPLOAD_FINISH] = [
            'media_id' => 'media-1',
            'type' => 'file',
            'created_at' => '2026-01-01T00:00:00Z',
        ];
    }

    public function testUploadSplitsIntoChunksAndFinishes(): void
    {
        $content = str_repeat('x', Protocol::CHUNK_SIZE + 10);

        $result = $this->client->uploadMedia($content, Protocol::MSG_FILE, 'big.bin');

        self::assertSame('media-1', $result['media_id']);
        self::assertSame('file', $result['type']);
        self::assertSame('2026-01-01T00:00:00Z', $result['created_at']);

        $inits = $this->transport->framesOf(Protocol::CMD_UPLOAD_INIT);
        self::assertCount(1, $inits);
        self::assertSame(Protocol::CHUNK_SIZE + 10, $inits[0]['body']['total_size']);
        self::assertSame(2, $inits[0]['body']['total_chunks']);
        self::assertSame('big.bin', $inits[0]['body']['filename']);

        $chunks = $this->transport->framesOf(Protocol::CMD_UPLOAD_CHUNK);
        self::assertCount(2, $chunks);
        self::assertSame(0, $chunks[0]['body']['chunk_index']);
        self::assertSame(1, $chunks[1]['body']['chunk_index']);
        self::assertSame(Protocol::CHUNK_SIZE, strlen(base64_decode($chunks[0]['body']['base64_data'], true) ?: ''));
        self::assertSame(10, strlen(base64_decode($chunks[1]['body']['base64_data'], true) ?: ''));

        $finish = $this->transport->framesOf(Protocol::CMD_UPLOAD_FINISH);
        self::assertCount(1, $finish);
        self::assertSame('up-1', $finish[0]['body']['upload_id']);
    }

    public function testUploadRejectsUnsupportedType(): void
    {
        $this->expectException(BotException::class);

        $this->client->uploadMedia('content', 'mixed', 'a.bin');
    }

    public function testUploadRejectsEmptyContent(): void
    {
        $this->expectException(BotException::class);

        $this->client->uploadMedia('', Protocol::MSG_FILE, 'empty.bin');
    }

    public function testUploadFailsWithoutUploadId(): void
    {
        $this->transport->responses[Protocol::CMD_UPLOAD_INIT] = [];

        $this->expectException(BotException::class);
        $this->expectExceptionMessage('upload_id');

        $this->client->uploadMedia('content', Protocol::MSG_FILE, 'a.bin');
    }

    public function testUploadSendsSubscribeBeforeUpload(): void
    {
        $this->client->uploadMedia('content', Protocol::MSG_FILE, 'a.bin');

        self::assertCount(1, $this->transport->framesOf(Protocol::CMD_SUBSCRIBE));
        self::assertSame(Protocol::CMD_SUBSCRIBE, $this->transport->sent[0]['cmd']);
    }
}
