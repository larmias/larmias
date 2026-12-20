<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Support;

use function implode;
use function number_format;
use function preg_replace;
use function str_contains;
use function strtolower;
use function trim;

/**
 * 演示用示例价目表：报价完全由本地规则计算，不调用模型。
 */
final class PriceList
{
    /**
     * @var array<string, array{name: string, aliases: array<int, string>, spec: string, unit: string, price: float}>
     */
    private const ITEMS = [
        'A4打印纸' => [
            'name' => 'A4 打印纸',
            'aliases' => ['a4打印纸', 'a4纸', 'a4复印纸', '打印纸', '复印纸'],
            'spec' => '70g 500张/包',
            'unit' => '箱',
            'price' => 168.0,
        ],
        '硒鼓' => [
            'name' => '黑色硒鼓',
            'aliases' => ['硒鼓', '墨盒', '碳粉盒', '碳粉'],
            'spec' => '通用型',
            'unit' => '个',
            'price' => 260.0,
        ],
        '瓶装水' => [
            'name' => '瓶装水',
            'aliases' => ['瓶装水', '矿泉水', '饮用水'],
            'spec' => '550ml×24 瓶',
            'unit' => '箱',
            'price' => 36.0,
        ],
    ];

    /**
     * 计算一条报价。
     *
     * @return array{ok: bool, message?: string, product?: string, spec?: string, unit?: string, quantity?: int, unit_price?: float, total?: float}
     */
    public static function quote(string $product, int $quantity): array
    {
        $product = trim($product);

        if ($product === '') {
            return ['ok' => false, 'message' => '请告诉我要报价的产品名称。'];
        }

        if ($quantity <= 0) {
            return ['ok' => false, 'message' => '数量需要是大于 0 的整数。'];
        }

        $item = self::find($product);

        if ($item === null) {
            return [
                'ok' => false,
                'message' => '暂时没有找到「' . $product . '」的报价，目前可以报价的产品有：' . self::catalog() . '。',
            ];
        }

        return [
            'ok' => true,
            'product' => $item['name'],
            'spec' => $item['spec'],
            'unit' => $item['unit'],
            'quantity' => $quantity,
            'unit_price' => $item['price'],
            'total' => round($item['price'] * $quantity, 2),
        ];
    }

    /**
     * 可报价产品清单（用于提示）。
     */
    public static function catalog(): string
    {
        $items = [];

        foreach (self::ITEMS as $item) {
            $items[] = $item['name'] . '（¥' . number_format($item['price'], 2) . '/' . $item['unit'] . '）';
        }

        return implode('、', $items);
    }

    /**
     * @return null|array{name: string, aliases: array<int, string>, spec: string, unit: string, price: float}
     */
    private static function find(string $product): ?array
    {
        $needle = self::normalize($product);

        if ($needle === '') {
            return null;
        }

        foreach (self::ITEMS as $item) {
            foreach ($item['aliases'] as $alias) {
                $haystack = self::normalize($alias);

                if ($haystack === '') {
                    continue;
                }

                if ($needle === $haystack || str_contains($needle, $haystack) || str_contains($haystack, $needle)) {
                    return $item;
                }
            }
        }

        return null;
    }

    private static function normalize(string $value): string
    {
        $value = strtolower(trim($value));

        return (string) preg_replace('/[\s　、,，。.\/／-]+/u', '', $value);
    }
}