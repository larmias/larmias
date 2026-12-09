<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Concerns;

use Larmias\Contracts\Castable;
use Larmias\Database\Model;
use Larmias\Database\Model\Contracts\CollectionInterface;
use Larmias\Stringable\Str;
use function array_keys;
use function array_merge;
use function in_array;
use function json_encode;

/**
 * @mixin Model
 */
trait Conversion
{
    /**
     * 输出隐藏的属性
     * @var array
     */
    protected array $hidden = [];

    /**
     * 输出显示的属性
     * @var array
     */
    protected array $visible = [];

    /**
     * 输出要追加的属性
     * @var array
     */
    protected array $append = [];

    /**
     * 属性输出命名转换（1：下划线 2：小驼峰 3：大驼峰）
     * @var int|null
     */
    protected ?int $convertNameType = null;

    /**
     * 设置属性输出命名转换
     * @param int|null $convertNameType
     * @return Conversion|Model
     */
    public function convertNameType(?int $convertNameType = null): self
    {
        $this->convertNameType = $convertNameType;
        return $this;
    }

    /**
     * 设置需要隐藏的输出属性
     * @param array $hidden
     * @param bool $merge
     * @return Conversion|Model
     */
    public function hidden(array $hidden = [], bool $merge = false): self
    {
        $this->hidden = $merge ? array_merge($this->hidden, $hidden) : $hidden;
        return $this;
    }


    /**
     * 设置需要输出的属性
     * @param array $visible
     * @param bool $merge
     * @return Conversion|Model
     */
    public function visible(array $visible = [], bool $merge = false): self
    {
        $this->visible = $merge ? array_merge($this->visible, $visible) : $visible;
        return $this;
    }

    /**
     * 设置需要追加的属性
     * @param array $append
     * @param bool $merge
     * @return Conversion|Model
     */
    public function append(array $append = [], bool $merge = false): self
    {
        $this->append = $merge ? array_merge($this->append, $append) : $append;
        return $this;
    }


    /**
     * @return array
     */
    public function toArray(): array
    {
        $data = $this->getData();
        $result = [];
        foreach (array_keys($data) as $key) {
            if (!$this->isVisible($key)) {
                continue;
            }

            $result[$key] = $this->normalizeOutputValue($this->getAttribute($key));

            $mapName = $this->getMappingName($key);
            if ($mapName !== $key) {
                $result[$mapName] = $result[$key];
                unset($result[$key]);
            }
        }

        foreach ($this->relations as $key => $relation) {
            if (!$this->isVisible($key)) {
                continue;
            }

            $result[$key] = $this->normalizeOutputValue($relation);
        }

        foreach ($this->append as $name) {
            $result[$name] = $this->normalizeOutputValue($this->getAttribute($name));
        }

        if ($this->convertNameType) {
            foreach ($result as $key => $value) {
                $name = Str::convertNameByType($key, $this->convertNameType);
                if ($name !== $key) {
                    $result[$name] = $value;
                    unset($result[$key]);
                }
            }
        }

        return $result;
    }

    /**
     * @param int $options
     * @return string
     */
    public function toJson(int $options = JSON_UNESCAPED_UNICODE): string
    {
        return json_encode($this->toArray(), $options | JSON_THROW_ON_ERROR);
    }

    /**
     * 是否是显示输出的属性
     * @param string $key
     * @return bool
     */
    public function isVisible(string $key): bool
    {
        if (in_array($key, $this->visible)) {
            return true;
        }
        return !$this->isHidden($key) && empty($this->visible);
    }

    /**
     * 是否是隐藏输出的属性
     * @param string $key
     * @return bool
     */
    public function isHidden(string $key): bool
    {
        return !empty($this->hidden) && in_array($key, $this->hidden);
    }

    /**
     * 输出值归一化
     *
     * 模型/集合递归转换，时间对象等可转换的值统一输出为标量，保证 toArray / toJson 结构稳定。
     * @param mixed $value
     * @return mixed
     */
    protected function normalizeOutputValue(mixed $value): mixed
    {
        if ($value instanceof Model || $value instanceof CollectionInterface) {
            return $value->toArray();
        }

        return $value instanceof Castable ? $value->castValue() : $value;
    }

    /**
     * @return string
     */
    public function __toString(): string
    {
        return $this->toJson();
    }

    // JsonSerializable
    #[\ReturnTypeWillChange]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}