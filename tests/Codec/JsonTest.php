<?php

declare(strict_types=1);

namespace LarmiasTest\Codec;

use InvalidArgumentException;
use Larmias\Codec\Json;
use Larmias\Contracts\Arrayable;
use Larmias\Contracts\Jsonable;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class JsonTest extends TestCase
{
    public function testEncodeAndDecode(): void
    {
        $json = Json::encode(['name' => '张三', 'age' => 18]);

        $this->assertSame('{"name":"张三","age":18}', $json);
        $this->assertSame(['name' => '张三', 'age' => 18], Json::decode($json));
        $this->assertSame('张三', Json::decode($json, false)->name);
    }

    public function testEncodeArrayable(): void
    {
        $this->assertSame('{"name":"larmias"}', Json::encode(new JsonArrayableFixture()));
    }

    public function testEncodeJsonableWithFlags(): void
    {
        $jsonable = new JsonJsonableFixture(['name' => '张三']);

        $this->assertSame('{"name":"张三"}', Json::encode($jsonable));
        $this->assertSame('{"name":"\u5f20\u4e09"}', Json::encode($jsonable, 0));
    }

    public function testEncodeWrapsJsonableException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot encode');

        Json::encode(new JsonThrowingFixture());
    }

    public function testEncodeInvalidValueThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Json::encode(INF);
    }

    public function testDecodeInvalidJsonThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Json::decode('{"broken":');
    }

    public function testDecodeDepthLimitThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Json::decode('[[[1]]]', true, 2);
    }
}

class JsonArrayableFixture implements Arrayable
{
    public function toArray(): array
    {
        return ['name' => 'larmias'];
    }
}

class JsonJsonableFixture implements Jsonable
{
    public function __construct(private array $data)
    {
    }

    public function toJson(int $options = JSON_UNESCAPED_UNICODE): string
    {
        return json_encode($this->data, $options);
    }
}

class JsonThrowingFixture implements Jsonable
{
    public function toJson(int $options = JSON_UNESCAPED_UNICODE): string
    {
        throw new RuntimeException('cannot encode');
    }
}
