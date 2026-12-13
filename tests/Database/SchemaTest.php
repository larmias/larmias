<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use Larmias\Database\Connections\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class SchemaTest extends TestCase
{
    #[DataProvider('typeProvider')]
    public function testGetFieldType(string $type, string $expected): void
    {
        $this->assertSame($expected, Schema::getFieldType($type));
    }

    public static function typeProvider(): array
    {
        return [
            'mysql int' => ['int(11)', Schema::TYPE_INT],
            'mysql integer' => ['integer', Schema::TYPE_INT],
            'mysql bigint unsigned' => ['bigint(20) unsigned', Schema::TYPE_INT],
            'mysql tinyint' => ['tinyint(1)', Schema::TYPE_INT],
            'mysql smallint' => ['smallint(6)', Schema::TYPE_INT],
            'mysql mediumint' => ['mediumint(9)', Schema::TYPE_INT],
            'mysql bit' => ['bit(1)', Schema::TYPE_INT],
            'mysql serial alias' => ['serial', Schema::TYPE_INT],
            'mysql decimal' => ['decimal(10,2)', Schema::TYPE_FLOAT],
            'mysql varchar' => ['varchar(50)', Schema::TYPE_STRING],
            'mysql enum' => ["enum('a','b')", Schema::TYPE_STRING],
            'mysql datetime' => ['datetime', Schema::TYPE_DATETIME],
            'mysql date' => ['date', Schema::TYPE_DATE],
            'mysql point' => ['point', Schema::TYPE_STRING],
            'pgsql integer' => ['integer', Schema::TYPE_INT],
            'pgsql bigint' => ['bigint', Schema::TYPE_INT],
            'pgsql smallint' => ['smallint', Schema::TYPE_INT],
            'pgsql bit varying' => ['bit varying', Schema::TYPE_INT],
            'pgsql interval' => ['interval', Schema::TYPE_STRING],
            'pgsql numeric' => ['numeric(10,2)', Schema::TYPE_FLOAT],
            'pgsql double precision' => ['double precision', Schema::TYPE_FLOAT],
            'pgsql real' => ['real', Schema::TYPE_FLOAT],
            'pgsql boolean' => ['boolean', Schema::TYPE_BOOL],
            'pgsql timestamp' => ['timestamp without time zone', Schema::TYPE_TIMESTAMP],
            'pgsql timestamptz' => ['timestamp with time zone', Schema::TYPE_TIMESTAMP],
            'pgsql date' => ['date', Schema::TYPE_DATE],
            'pgsql varchar' => ['character varying', Schema::TYPE_STRING],
            'pgsql text' => ['text', Schema::TYPE_STRING],
            'pgsql jsonb' => ['jsonb', Schema::TYPE_STRING],
            'pgsql uuid' => ['uuid', Schema::TYPE_STRING],
        ];
    }
}
