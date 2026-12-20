<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Support;

use Larmias\Contracts\CacheInterface;

use function count;
use function date;
use function sprintf;

/**
 * 手动模拟推送收货用的示例订单：每次按序轮换商品，订单号带日期与序号。
 */
final class SampleOrders
{
    private const COUNTER_KEY = 'ai:assistant:delivery:seq';

    /**
     * @var array<int, array{product: string, spec: string, unit: string, quantity: int}>
     */
    private const ITEMS = [
        ['product' => 'A4 打印纸', 'spec' => '70g 500张/包', 'unit' => '箱', 'quantity' => 20],
        ['product' => '黑色硒鼓', 'spec' => '通用型', 'unit' => '个', 'quantity' => 5],
        ['product' => '瓶装水', 'spec' => '550ml×24 瓶', 'unit' => '箱', 'quantity' => 30],
    ];

    /**
     * 取下一单示例订单。
     *
     * @return array{order_no: string, product: string, spec: string, unit: string, quantity: int, status: string, delivered_at: string}
     */
    public static function next(CacheInterface $cache): array
    {
        $seq = (int) ($cache->increment(self::COUNTER_KEY) ?? 1);
        $seq = $seq > 0 ? $seq : 1;
        $item = self::ITEMS[(int) (($seq - 1) % count(self::ITEMS))];

        return [
            'order_no' => sprintf('SO-%s-%03d', date('Ymd'), (($seq - 1) % 999) + 1),
            'product' => $item['product'],
            'spec' => $item['spec'],
            'unit' => $item['unit'],
            'quantity' => $item['quantity'],
            'status' => '已送达',
            'delivered_at' => date('Y-m-d H:i'),
        ];
    }
}