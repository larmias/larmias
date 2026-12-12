<?php

declare(strict_types=1);

namespace LarmiasTest\Codec;

use InvalidArgumentException;
use Larmias\Codec\Xml;
use Larmias\Contracts\Arrayable;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class XmlTest extends TestCase
{
    public function testToXml(): void
    {
        $xml = Xml::toXml(['name' => 'larmias', 'nested' => ['key' => 'value']]);

        $this->assertStringContainsString('<root>', $xml);
        $this->assertStringContainsString('<name>larmias</name>', $xml);
        $this->assertStringContainsString('<nested><key>value</key></nested>', $xml);
    }

    public function testToXmlWithNumericKeys(): void
    {
        $xml = Xml::toXml(['list' => [['x' => 1], ['x' => 2]], 'items' => ['a', 'b']]);

        $this->assertStringContainsString('<item0><x>1</x></item0>', $xml);
        $this->assertStringContainsString('<item1><x>2</x></item1>', $xml);
        $this->assertStringContainsString('<item0>a</item0>', $xml);
        $this->assertStringContainsString('<item1>b</item1>', $xml);
    }

    public function testToXmlWithArrayableAndCustomRoot(): void
    {
        $xml = Xml::toXml(new XmlArrayableFixture(), root: 'response');

        $this->assertStringContainsString('<response>', $xml);
        $this->assertStringContainsString('<name>larmias</name>', $xml);
    }

    public function testToXmlEscapesValues(): void
    {
        $xml = Xml::toXml(['name' => '<larmias>&']);

        $this->assertStringContainsString('&lt;larmias&gt;&amp;', $xml);
    }

    public function testToArray(): void
    {
        $this->assertSame(['name' => 'larmias'], Xml::toArray('<root><name>larmias</name></root>'));
    }

    public function testToArrayWithCdata(): void
    {
        $data = Xml::toArray('<root><note><![CDATA[a < b]]></note></root>');

        $this->assertSame('a < b', $data['note']);
    }

    public function testToArrayWithInvalidXmlThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Syntax error.');

        Xml::toArray('<root><unclosed></root>');
    }
}

class XmlArrayableFixture implements Arrayable
{
    public function toArray(): array
    {
        return ['name' => 'larmias'];
    }
}
