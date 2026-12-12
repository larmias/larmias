<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Bot;

use Larmias\Ai\Bot\Exceptions\BotException;
use Larmias\Ai\Bot\Reply\ImageItem;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function base64_encode;
use function md5;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class ImageItemTest extends TestCase
{
    public function testFromContentUsesMd5OfRawBytes(): void
    {
        self::assertSame([
            'msgtype' => 'image',
            'image' => ['base64' => base64_encode('png-bytes'), 'md5' => md5('png-bytes')],
        ], ImageItem::fromContent('png-bytes')->toArray());
    }

    public function testFromContentRejectsEmptyContent(): void
    {
        $this->expectException(BotException::class);

        ImageItem::fromContent('');
    }

    public function testFromBase64ComputesMd5OfDecodedBytes(): void
    {
        $item = ImageItem::fromBase64(base64_encode('png-bytes'));

        self::assertSame(md5('png-bytes'), $item->toArray()['image']['md5']);
    }

    public function testFromBase64KeepsExplicitMd5(): void
    {
        $item = ImageItem::fromBase64(base64_encode('png-bytes'), 'given-md5');

        self::assertSame('given-md5', $item->toArray()['image']['md5']);
    }

    public function testFromBase64RejectsInvalidBase64(): void
    {
        $this->expectException(BotException::class);

        ImageItem::fromBase64('!!!not-base64!!!');
    }

    public function testNormalizeAcceptsInstanceStringAndArray(): void
    {
        self::assertSame(
            md5('png-bytes'),
            ImageItem::normalize(ImageItem::fromContent('png-bytes'))['image']['md5']
        );
        self::assertSame(md5('png-bytes'), ImageItem::normalize(base64_encode('png-bytes'))['image']['md5']);
        self::assertSame(
            md5('png-bytes'),
            ImageItem::normalize(['base64' => base64_encode('png-bytes')])['image']['md5']
        );
        self::assertSame('given-md5', ImageItem::normalize([
            'base64' => base64_encode('png-bytes'),
            'md5' => 'given-md5',
        ])['image']['md5']);
    }

    public function testNormalizeSkipsInvalidItems(): void
    {
        self::assertNull(ImageItem::normalize('!!!not-base64!!!'));
        self::assertNull(ImageItem::normalize(['base64' => '!!!not-base64!!!']));
        self::assertNull(ImageItem::normalize(123));
        self::assertNull(ImageItem::normalize(''));
        self::assertNull(ImageItem::normalize(['md5' => 'x']));
    }
}
