<?php

declare(strict_types=1);

namespace Larmias\Validation;

use Closure;

class Rule
{
    /**
     * 验证规则别名
     * @var array
     */
    protected array $alias = [
        '>' => 'gt', '>=' => 'egt', '<' => 'lt', '<=' => 'elt', '=' => 'eq',
    ];

    /**
     * @param string $name
     * @param array|Closure $args
     */
    public function __construct(protected string $name, protected array|Closure $args = [])
    {
        if (isset($this->alias[$this->name])) {
            $this->name = $this->alias[$this->name];
        }
    }

    public static function make(string $name, array|Closure $args): static
    {
        return new static($name, $args);
    }

    /**
     * @return string
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return string
     */
    public function format(): string
    {
        $args = $this->getArgs();
        return is_array($args) ? implode(',', $args) : '';
    }

    /**
     * @return array|Closure
     */
    public function getArgs(): array|Closure
    {
        return $this->args;
    }
}
