<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Support;

use NeuronAI\StructuredOutput\SchemaProperty;

/**
 * 分诊结果：判断这句话是不是询价，并抽取报价需要的槽位。
 */
final class RouteIntent
{
    #[SchemaProperty(title: '意图', description: 'quote 表示在询价（问价格、要报价单、要报价）；other 表示其它', required: true)]
    public string $intent = 'other';

    #[SchemaProperty(title: '产品', description: '要报价的产品名称，如 A4打印纸、硒鼓、瓶装水；没有提到填空字符串', required: false)]
    public string $product = '';

    #[SchemaProperty(title: '数量', description: '要报价的数量（整数）；没有提到填 0', required: false)]
    public int $quantity = 0;

    #[SchemaProperty(title: '规格', description: '用户提到的额外规格要求；没有提到填空字符串', required: false)]
    public string $spec = '';
}