<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Builder;

use Larmias\Database\Entity\Expression;
use Larmias\Database\Exceptions\QueryException;
use Larmias\Database\Query\Builder\MysqlBuilder;
use PHPUnit\Framework\TestCase;

class MysqlBuilderTest extends TestCase
{
    private function newBuilder(): MysqlBuilder
    {
        return new MysqlBuilder();
    }

    /**
     * @return void
     */
    public function testEscape(): void
    {
        $builder = $this->newBuilder();
        $str = $builder->escapeField('name');
        $this->assertSame($str, '`name`');
        $str = $builder->escapeField('t1.name');
        $this->assertSame($str, '`t1`.`name`');
        $str = $builder->escapeField('t1.name as tname');
        $this->assertSame($str, '`t1`.`name` as `tname`');
        $str = $builder->escapeField('*');
        $this->assertSame($str, '*');
        $str = $builder->escapeField('t1.*');
        $this->assertSame($str, '`t1`.*');
    }

    public function testEscapeRejectsInvalidIdentifier(): void
    {
        $this->expectException(QueryException::class);

        $this->newBuilder()->escapeField('name;drop table users');
    }

    /**
     * @return void
     */
    public function testParseField(): void
    {
        $builder = $this->newBuilder();
        $field = $builder->parseField([
            new Expression('?', ['a1']),
            ['a6', 'a9'],
            's1',
            1,
            ['a12' => 'as12', 'a16' => 'as19']
        ]);
        $this->assertSame($field, '?,`a6`,`a9`,`s1`,1,`a12` AS `as12`,`a16` AS `as19`');
    }

    /**
     * @return void
     */
    public function testParseTable(): void
    {
        $builder = $this->newBuilder();
        $table = $builder->parseTable('test');
        $this->assertSame($table, '`test`');
        $tableAlias = $builder->parseTable('test', ['test' => 't']);
        $this->assertSame($tableAlias, '`test` AS `t`');
        $this->assertSame($builder->parseTable(['a' => 'b', 'test' => 't']), '`a` AS `b`,`test` AS `t`');
        $this->assertSame($builder->parseTable(['a', 'b', 'c']), '`a`,`b`,`c`');
        $this->assertSame($builder->parseTable(['a a1', 'b b1']), '`a` `a1`,`b` `b1`');
        $this->assertSame($builder->parseTable(['(select * from a)' => 'a1']), '(select * from a) AS `a1`');
    }

    /**
     * @return void
     */
    public function testParseSubTable(): void
    {
        $builder = $this->newBuilder();
        $table = $builder->parseTable([
            '(select * from `page`)' => 'page'
        ]);

        $this->assertSame($table, '(select * from `page`) AS `page`');
    }

    /**
     * @return void
     */
    public function testParseWhere(): void
    {
        $builder = $this->newBuilder();
        $result = $builder->parseWhere([
            'AND' => [
                ['username', '=', 'test'],
                ['integral', '>', 10],
                ['status', '<', 1],
            ],
            'OR' => [
                ['password', '=', '']
            ]
        ]);
        $this->assertSame($result, ' WHERE `username` = ? AND `integral` > ? AND `status` < ? OR `password` = ?');
    }

    /**
     * @return void
     */
    public function testParseJoin(): void
    {
        $builder = $this->newBuilder();
        $result = $builder->parseJoin([
            ['user_info i', ['i.user_id', '=', 'u.id'], 'LEFT'],
            ['article a', ['a.user_id', 'u.id'], 'LEFT'],
        ]);
        $this->assertSame($result, ' LEFT JOIN `user_info` `i` ON `i`.`user_id` = `u`.`id` LEFT JOIN `article` `a` ON `a`.`user_id` = `u`.`id`');
    }

    /**
     * @return void
     */
    public function testParseGroup(): void
    {
        $builder = $this->newBuilder();
        $result = $builder->parseGroup(['a', 'b', 'c']);
        $this->assertSame($result, ' GROUP BY `a`,`b`,`c`');
    }

    /**
     * @return void
     */
    public function testParseOrder(): void
    {
        $builder = $this->newBuilder();
        $result = $builder->parseOrder([
            ['a' => 'DESC'],
            ['b' => 'ASC'],
        ]);
        $this->assertSame($result, ' ORDER BY `a` DESC,`b` ASC');
    }

    public function testParseOrderRejectsInvalidDirection(): void
    {
        $this->expectException(QueryException::class);

        $this->newBuilder()->parseOrder([
            ['id' => 'DESC; DROP TABLE users'],
        ]);
    }

    public function testParseCommentStripsCommentTerminators(): void
    {
        $comment = $this->newBuilder()->parseComment('safe */ DROP TABLE users /*');

        $this->assertSame(' /* safe  DROP TABLE users  */', $comment);
    }

    public function testParseForceIndexEscapesIndexNames(): void
    {
        $result = $this->newBuilder()->parseForceIndex(['idx_users_name', 'idx_users_email']);

        $this->assertSame(' FORCE INDEX ( `idx_users_name`,`idx_users_email` ) ', $result);
    }

    public function testParseForceIndexRejectsInvalidIdentifier(): void
    {
        $this->expectException(QueryException::class);

        $this->newBuilder()->parseForceIndex('idx) USE INDEX (bad');
    }

    public function testParseWhereRejectsInvalidOperator(): void
    {
        $this->expectException(QueryException::class);

        $this->newBuilder()->parseWhere([
            'AND' => [
                ['id', '= 1 OR 1=1 --', 1],
            ],
        ]);
    }

    public function testParseBetweenRequiresTwoValues(): void
    {
        $this->expectException(QueryException::class);

        $this->newBuilder()->parseWhere([
            'AND' => [
                ['id', 'BETWEEN', [1]],
            ],
        ]);
    }

    /**
     * @return void
     */
    public function testParseHaving(): void
    {
        $builder = $this->newBuilder();
        $result = $builder->parseHaving([
            'AND' => [
                'count > 10'
            ],
            'OR' => [
                'num = 10'
            ]
        ]);

        $this->assertSame($result, ' Having count > 10 OR num = 10');
    }

    /**
     * @return void
     */
    public function testParseLimit(): void
    {
        $builder = $this->newBuilder();
        $result = $builder->parseLimit(10, 20);
        $this->assertSame($result, ' LIMIT ?,?');
        $this->assertSame($builder->parseLimit(10), ' LIMIT ?');
    }

    public function testParseWhereOpColumnEscapesIdentifiers(): void
    {
        $builder = $this->newBuilder();

        $this->assertSame(
            '(`created_at` = `update_time`)',
            $builder->parseWhereOp(['created_at', 'COLUMN', ['=', 'update_time']])
        );
        $this->assertSame(
            '(`u`.`created_at` > `u`.`update_time`)',
            $builder->parseWhereOp(['u.created_at', 'COLUMN', ['>', 'u.update_time']])
        );
    }

    public function testParseWhereOpColumnKeepsRawExpression(): void
    {
        $this->assertSame(
            '(DATE(created_at) < `update_time`)',
            $this->newBuilder()->parseWhereOp(['DATE(created_at)', 'COLUMN', ['<', 'update_time']])
        );
    }

    public function testParseWhereOpColumnRejectsUnsupportedExpression(): void
    {
        $this->expectException(QueryException::class);

        $this->newBuilder()->parseWhereOp(['created_at + 1', 'COLUMN', ['<', 'update_time']]);
    }

    public function testParseWhereInInlinesIntegerList(): void
    {
        $builder = $this->newBuilder();

        $this->assertSame('`id` IN (1,2,3)', $builder->parseWhereOp(['id', 'IN', [1, 2, 3]]));
        $this->assertSame([], $builder->getBindings());
    }

    public function testParseWhereInBindsNonIntegerList(): void
    {
        $builder = $this->newBuilder();

        $this->assertSame('`id` IN (?,?)', $builder->parseWhereOp(['id', 'IN', ['a', 'b']]));
        $this->assertSame(['a', 'b'], $builder->getBindings());
    }

    public function testParseOrderStringItems(): void
    {
        $this->assertSame(
            ' ORDER BY `name` DESC,`id`',
            $this->newBuilder()->parseOrder(['name DESC', 'id'])
        );
    }

    public function testParseOrderArrayWithMultipleFields(): void
    {
        $this->assertSame(
            ' ORDER BY `a`,`b` DESC',
            $this->newBuilder()->parseOrder([['a,b' => 'DESC']])
        );
    }

    public function testParseWhereOrderedStructure(): void
    {
        $result = $this->newBuilder()->parseWhere([
            ['logic' => 'AND', 'condition' => ['name', '=', 'John']],
            ['logic' => 'OR', 'condition' => ['status', '=', 'active']],
        ]);

        $this->assertSame(' WHERE `name` = ? OR `status` = ?', $result);
    }

    public function testAggregateEscapesFieldAndName(): void
    {
        $this->assertSame('COUNT(`id`) `total`', $this->newBuilder()->aggregate('count', 'id', 'total'));
    }
}
