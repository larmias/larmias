<?php

declare(strict_types=1);

namespace Larmias\Collection;

use ArrayIterator;
use CachingIterator;
use Generator;
use InvalidArgumentException;
use IteratorAggregate;
use JsonSerializable;
use Larmias\Contracts\Arrayable;
use Larmias\Contracts\Jsonable;
use Larmias\Macroable\Macroable;
use Traversable;

/**
 * Lazy collection backed by an iterable factory.
 */
class LazyCollection implements Arrayable, IteratorAggregate, Jsonable, JsonSerializable
{
    use Macroable;

    protected mixed $source;

    public function __construct(mixed $source = [])
    {
        if ($source instanceof Generator) {
            throw new InvalidArgumentException('Generators should not be passed directly to LazyCollection. Pass a generator factory closure instead.');
        }

        if ($source instanceof self) {
            $source = static fn() => $source->getIterator();
        }

        if ($source instanceof Collection) {
            $source = $source->all();
        }

        if ($source instanceof Arrayable && !$source instanceof self) {
            $source = $source->toArray();
        }

        if (!is_array($source) && !$source instanceof Traversable && !is_callable($source)) {
            $source = Arr::wrap($source);
        }

        $this->source = $source;
    }

    public function __toString(): string
    {
        return $this->toJson();
    }

    public static function make(mixed $source = []): static
    {
        return new static($source);
    }

    public static function wrap(mixed $value): static
    {
        return $value instanceof self ? $value : new static(Arr::wrap($value));
    }

    public static function times(int $number, ?callable $callback = null): static
    {
        return new static(static function () use ($number, $callback) {
            for ($i = 1; $i <= $number; ++$i) {
                yield $i => $callback ? $callback($i) : $i;
            }
        });
    }

    public function all(): array
    {
        return iterator_to_array($this->getIterator());
    }

    public function collect(): Collection
    {
        return new Collection($this->all());
    }

    public function each(callable $callback): static
    {
        foreach ($this as $key => $value) {
            if ($callback($value, $key) === false) {
                break;
            }
        }

        return $this;
    }

    public function map(callable $callback): static
    {
        return new static(function () use ($callback) {
            foreach ($this as $key => $value) {
                yield $key => $callback($value, $key);
            }
        });
    }

    public function filter(?callable $callback = null): static
    {
        return new static(function () use ($callback) {
            foreach ($this as $key => $value) {
                if ($callback ? $callback($value, $key) : (bool)$value) {
                    yield $key => $value;
                }
            }
        });
    }

    public function reject(mixed $callback): static
    {
        if (is_callable($callback) && !is_string($callback)) {
            return $this->filter(fn($value, $key) => !$callback($value, $key));
        }

        return $this->filter(fn($value) => $value != $callback);
    }

    public function values(): static
    {
        return new static(function () {
            foreach ($this as $value) {
                yield $value;
            }
        });
    }

    public function keys(): static
    {
        return new static(function () {
            foreach ($this as $key => $_) {
                yield $key;
            }
        });
    }

    public function take(int $limit): static
    {
        return new static(function () use ($limit) {
            if ($limit <= 0) {
                return;
            }

            $count = 0;
            foreach ($this as $key => $value) {
                if ($count++ >= $limit) {
                    break;
                }
                yield $key => $value;
            }
        });
    }

    public function skip(int $count): static
    {
        return new static(function () use ($count) {
            $position = 0;
            foreach ($this as $key => $value) {
                if ($position++ < $count) {
                    continue;
                }
                yield $key => $value;
            }
        });
    }

    public function slice(int $offset, ?int $length = null): static
    {
        return new static(function () use ($offset, $length) {
            $position = 0;
            $taken = 0;
            foreach ($this as $key => $value) {
                if ($position++ < $offset) {
                    continue;
                }
                if ($length !== null && $taken++ >= $length) {
                    break;
                }
                yield $key => $value;
            }
        });
    }

    public function forPage(int $page, int $perPage): static
    {
        return $this->slice(max(0, ($page - 1) * $perPage), $perPage);
    }

    public function nth(int $step, int $offset = 0): static
    {
        if ($step < 1) {
            throw new InvalidArgumentException('Step must be greater than zero.');
        }
        if ($offset < 0) {
            throw new InvalidArgumentException('Offset must be zero or greater.');
        }

        return new static(function () use ($step, $offset) {
            $position = 0;
            foreach ($this as $key => $value) {
                if ($position % $step === $offset) {
                    yield $key => $value;
                }
                ++$position;
            }
        });
    }

    public function concat(iterable $source): static
    {
        return new static(function () use ($source) {
            foreach ($this as $key => $value) {
                yield $key => $value;
            }
            foreach ($source as $value) {
                yield $value;
            }
        });
    }

    public function pluck(array|string|null $value, array|string|null $key = null): static
    {
        return new static(function () use ($value, $key) {
            foreach ($this as $item) {
                $itemValue = data_get($item, $value);
                if ($key === null) {
                    yield $itemValue;
                    continue;
                }
                yield data_get($item, $key) => $itemValue;
            }
        });
    }

    public function where(string $key, mixed $operator = null, mixed $value = null): static
    {
        return $this->filter($this->operatorForWhere(...func_get_args()));
    }

    public function whereIn(string $key, mixed $values, bool $strict = false): static
    {
        $values = $this->getArrayableItems($values);
        return $this->filter(fn($item) => in_array(data_get($item, $key), $values, $strict));
    }

    public function flatMap(callable $callback): static
    {
        return $this->map($callback)->collapse();
    }

    public function collapse(): static
    {
        return new static(function () {
            foreach ($this as $items) {
                foreach ($this->getArrayableItems($items) as $value) {
                    yield $value;
                }
            }
        });
    }

    public function chunk(int $size): static
    {
        if ($size < 1) {
            return new static();
        }

        return new static(function () use ($size) {
            $chunk = [];
            foreach ($this as $key => $value) {
                $chunk[$key] = $value;
                if (count($chunk) === $size) {
                    yield new Collection($chunk);
                    $chunk = [];
                }
            }
            if ($chunk !== []) {
                yield new Collection($chunk);
            }
        });
    }

    public function first(?callable $callback = null, mixed $default = null): mixed
    {
        foreach ($this as $key => $value) {
            if ($callback === null || $callback($value, $key)) {
                return $value;
            }
        }

        return value($default);
    }

    public function count(): int
    {
        $count = 0;
        foreach ($this as $_) {
            ++$count;
        }

        return $count;
    }

    public function sum(callable|string|null $callback = null): mixed
    {
        $callback = $callback === null ? fn($value) => $value : $this->valueRetriever($callback);
        $sum = 0;
        foreach ($this as $key => $value) {
            $sum += $callback($value, $key);
        }

        return $sum;
    }

    public function getIterator(): Traversable
    {
        if (is_array($this->source)) {
            return new ArrayIterator($this->source);
        }

        if ($this->source instanceof Traversable) {
            return $this->source;
        }

        $iterator = ($this->source)();

        if (is_array($iterator)) {
            return new ArrayIterator($iterator);
        }

        if (!$iterator instanceof Traversable) {
            throw new InvalidArgumentException('LazyCollection source must return an iterable value.');
        }

        return $iterator;
    }

    public function getCachingIterator(int $flags = CachingIterator::CALL_TOSTRING): CachingIterator
    {
        return new CachingIterator($this->getIterator(), $flags);
    }

    public function toArray(): array
    {
        return array_map(fn($value) => $value instanceof Arrayable ? $value->toArray() : $value, $this->all());
    }

    public function jsonSerialize(): array
    {
        return array_map(function ($value) {
            if ($value instanceof JsonSerializable) {
                return $value->jsonSerialize();
            }
            if ($value instanceof Jsonable) {
                return json_decode((string)$value, true, 512, JSON_THROW_ON_ERROR);
            }
            if ($value instanceof Arrayable) {
                return $value->toArray();
            }
            return $value;
        }, $this->all());
    }

    public function toJson(int $options = 0): string
    {
        return json_encode($this->jsonSerialize(), $options | JSON_THROW_ON_ERROR);
    }

    protected function valueRetriever(mixed $value): callable
    {
        if (!is_string($value) && is_callable($value)) {
            return $value;
        }

        return fn($item) => data_get($item, $value);
    }

    protected function operatorForWhere(string $key, mixed $operator = null, mixed $value = null): callable
    {
        if (func_num_args() === 1) {
            $value = true;
            $operator = '=';
        }
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }

        return function ($item) use ($key, $operator, $value) {
            $retrieved = data_get($item, $key);

            return match ($operator) {
                '!=', '<>' => $retrieved != $value,
                '<' => $retrieved < $value,
                '>' => $retrieved > $value,
                '<=' => $retrieved <= $value,
                '>=' => $retrieved >= $value,
                '===' => $retrieved === $value,
                '!==' => $retrieved !== $value,
                default => $retrieved == $value,
            };
        };
    }

    protected function getArrayableItems(mixed $items): array
    {
        if (is_array($items)) {
            return $items;
        }
        if ($items instanceof Collection) {
            return $items->all();
        }
        if ($items instanceof self) {
            return $items->all();
        }
        if ($items instanceof Arrayable) {
            return $items->toArray();
        }
        if ($items instanceof Jsonable) {
            $items = json_decode((string)$items, true, 512, JSON_THROW_ON_ERROR);
            return is_array($items) ? $items : [$items];
        }
        if ($items instanceof JsonSerializable) {
            $items = $items->jsonSerialize();
            return is_array($items) ? $items : [$items];
        }
        if ($items instanceof Traversable) {
            return iterator_to_array($items);
        }

        return (array)$items;
    }
}
