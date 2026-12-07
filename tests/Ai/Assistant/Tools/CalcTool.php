<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Tools;

use InvalidArgumentException;
use Larmias\Ai\Agent\Tools\Tool;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;
use Throwable;

use function count;
use function implode;
use function is_numeric;
use function number_format;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function rtrim;
use function trim;

/**
 * 四则运算工具：自己解析表达式，不把模型给的字符串交给 eval。
 */
class CalcTool extends Tool
{
    protected string $name = 'calculate';

    protected ?string $description = '计算四则运算表达式，支持 + - * / 与括号，例如 (12 + 8) * 3。';

    /**
     * @var array<int, string>
     */
    protected array $tokens = [];

    protected int $pos = 0;

    public function __invoke(string $expression): string
    {
        $expression = trim($expression);

        if ($expression === '') {
            return '表达式为空。';
        }

        if (preg_match('/[^0-9+\-*\/().\s]/', $expression) === 1) {
            return '表达式无效：只支持数字、+ - * / 和括号。';
        }

        try {
            $value = $this->parse($expression);
        } catch (Throwable $e) {
            return '计算失败：' . $e->getMessage();
        }

        return $expression . ' = ' . $this->format($value);
    }

    protected function properties(): array
    {
        return [
            ToolProperty::make(
                name: 'expression',
                type: PropertyType::STRING,
                description: '要计算的表达式，例如 (12 + 8) * 3',
                required: true,
            ),
        ];
    }

    protected function parse(string $expression): float
    {
        $normalized = (string) preg_replace('/\s+/', '', $expression);

        preg_match_all('/\d+(?:\.\d+)?|[+\-*\/()]/', $normalized, $matches);

        if (implode('', $matches[0]) !== $normalized) {
            throw new InvalidArgumentException('存在无法识别的字符');
        }

        $this->tokens = $matches[0];
        $this->pos = 0;

        $value = $this->expression();

        if ($this->pos !== count($this->tokens)) {
            throw new InvalidArgumentException('表达式不完整');
        }

        return $value;
    }

    protected function expression(): float
    {
        $value = $this->term();

        while (($token = $this->peek()) === '+' || $token === '-') {
            ++$this->pos;
            $right = $this->term();
            $value = $token === '+' ? $value + $right : $value - $right;
        }

        return $value;
    }

    protected function term(): float
    {
        $value = $this->factor();

        while (($token = $this->peek()) === '*' || $token === '/') {
            ++$this->pos;
            $right = $this->factor();

            if ($token === '/' && $right === 0.0) {
                throw new InvalidArgumentException('不能除以 0');
            }

            $value = $token === '*' ? $value * $right : $value / $right;
        }

        return $value;
    }

    protected function factor(): float
    {
        $token = $this->peek();

        if ($token === '(') {
            ++$this->pos;
            $value = $this->expression();

            if ($this->peek() !== ')') {
                throw new InvalidArgumentException('括号不匹配');
            }

            ++$this->pos;

            return $value;
        }

        if ($token === '-') {
            ++$this->pos;

            return -$this->factor();
        }

        if ($token === '+') {
            ++$this->pos;

            return $this->factor();
        }

        if ($token === null || ! is_numeric($token)) {
            throw new InvalidArgumentException('表达式不完整');
        }

        ++$this->pos;

        return (float) $token;
    }

    protected function peek(): ?string
    {
        return $this->tokens[$this->pos] ?? null;
    }

    protected function format(float $value): string
    {
        // 去掉多余的零，同时避免大数出现千分位
        return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
    }
}
