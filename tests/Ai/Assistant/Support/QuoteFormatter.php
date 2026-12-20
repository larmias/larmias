<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Support;

use function date;
use function implode;
use function number_format;

/**
 * 报价相关的文字模板：先出文字版报价，确认后生成正式报价单。
 */
final class QuoteFormatter
{
    /**
     * @param array{product: string, spec: string, unit: string, quantity: int, unit_price: float, total: float} $quote
     */
    public static function quote(array $quote, string $quoteNo, int $createdAt, int $expiresAt, string $remark = ''): string
    {
        $lines = [
            '【报价】' . $quoteNo,
            '产品：' . $quote['product'] . '（' . $quote['spec'] . '）',
            '数量：' . $quote['quantity'] . ' ' . $quote['unit'] . ' × ¥' . self::money($quote['unit_price']),
            '合计：¥' . self::money($quote['total']),
            '报价有效期至：' . date('Y-m-d H:i', $expiresAt),
        ];

        if ($remark !== '') {
            $lines[] = '规格备注：' . $remark;
        }

        $lines[] = '请确认后生成正式报价单，取消则不生成。';

        return implode("\n", $lines);
    }

    /**
     * @param array{quote_no: string, product: string, spec: string, unit: string, quantity: int, unit_price: float, total: float} $quote
     */
    public static function quotation(array $quote, int $confirmedAt): string
    {
        return implode("\n", [
            '【正式报价单】' . $quote['quote_no'],
            '生成时间：' . date('Y-m-d H:i', $confirmedAt),
            '产品：' . $quote['product'] . '（' . $quote['spec'] . '）',
            '数量：' . $quote['quantity'] . ' ' . $quote['unit'] . ' × ¥' . self::money($quote['unit_price']),
            '合计：¥' . self::money($quote['total']),
            '状态：已确认（发起人本人）',
        ]);
    }

    private static function money(float $value): string
    {
        return number_format($value, 2);
    }
}