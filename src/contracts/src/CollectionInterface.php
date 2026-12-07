<?php

declare(strict_types=1);

namespace Larmias\Contracts;

use ArrayAccess;
use CachingIterator;
use Countable;
use IteratorAggregate;
use JsonSerializable;

/**
 * Collection interface
 */
interface CollectionInterface extends ArrayAccess, Arrayable, Countable, IteratorAggregate, Jsonable, JsonSerializable
{
    /**
     * Fill the collection with items.
     *
     * @param mixed $items
     * @return static
     */
    public function fill(mixed $items = []): static;

    /**
     * Create a new collection instance if the value isn't one already.
     *
     * @param mixed $items
     * @return static
     */
    public static function make(mixed $items = []): static;

    /**
     * Wrap the given value in a collection if applicable.
     *
     * @param mixed $value
     * @return static
     */
    public static function wrap(mixed $value): static;

    /**
     * Get the underlying items from the given collection if applicable.
     *
     * @param mixed $value
     * @return array
     */
    public static function unwrap(mixed $value): array;

    /**
     * Create a new collection by invoking the callback a given amount of times.
     *
     * @param int $number
     * @param callable|null $callback
     * @return static
     */
    public static function times(int $number, ?callable $callback = null): static;

    /**
     * Get all of the items in the collection.
     *
     * @return array
     */
    public function all(): array;

    /**
     * Get the average value of a given key.
     *
     * @param callable|string|null $callback
     * @return float|int|null
     */
    public function avg(callable|string|null $callback = null): float|int|null;

    /**
     * Alias for the "avg" method.
     *
     * @param callable|string|null $callback
     * @return float|int|null
     */
    public function average(callable|string|null $callback = null): float|int|null;

    /**
     * Get the median of a given key.
     *
     * @param array|string|null $key
     * @return mixed
     */
    public function median(array|string|null $key = null): mixed;

    /**
     * Get the mode of a given key.
     *
     * @param array|string|null $key
     * @return array|null
     */
    public function mode(array|string|null $key = null): ?array;

    /**
     * Collapse the collection of items into a single array.
     *
     * @return static
     */
    public function collapse(): static;

    /**
     * Determine if an item exists in the collection.
     *
     * @param mixed $key
     * @param mixed $operator
     * @param mixed $value
     * @return bool
     */
    public function contains(mixed $key, mixed $operator = null, mixed $value = null): bool;

    /**
     * Determine if an item exists in the collection using strict comparison.
     *
     * @param mixed $key
     * @param mixed $value
     * @return bool
     */
    public function containsStrict(mixed $key, mixed $value = null): bool;

    /**
     * Cross join with the given lists, returning all possible permutations.
     *
     * @param mixed ...$lists
     * @return static
     */
    public function crossJoin(mixed ...$lists): static;

    /**
     * Dump the collection.
     *
     * @param mixed ...$args
     * @return static
     */
    public function dump(mixed ...$args): static;

    /**
     * Get the items in the collection that are not present in the given items.
     *
     * @param mixed $items
     * @return static
     */
    public function diff(mixed $items): static;

    /**
     * Get the items in the collection that are not present in the given items.
     *
     * @param mixed $items
     * @param callable $callback
     * @return static
     */
    public function diffUsing(mixed $items, callable $callback): static;

    /**
     * Get the items in the collection whose keys and values are not present in the given items.
     *
     * @param mixed $items
     * @return static
     */
    public function diffAssoc(mixed $items): static;

    /**
     * Get the items in the collection whose keys and values are not present in the given items.
     *
     * @param mixed $items
     * @param callable $callback
     * @return static
     */
    public function diffAssocUsing(mixed $items, callable $callback): static;

    /**
     * Get the items in the collection whose keys are not present in the given items.
     *
     * @param mixed $items
     * @return static
     */
    public function diffKeys(mixed $items): static;

    /**
     * Get the items in the collection whose keys are not present in the given items.
     *
     * @param mixed $items
     * @param callable $callback
     * @return static
     */
    public function diffKeysUsing(mixed $items, callable $callback): static;

    /**
     * Execute a callback over each item.
     *
     * @param callable $callback
     * @return static
     */
    public function each(callable $callback): static;

    /**
     * Execute a callback over each nested chunk of items.
     *
     * @param callable $callback
     * @return static
     */
    public function eachSpread(callable $callback): static;

    /**
     * Determine if all items in the collection pass the given test.
     *
     * @param mixed $key
     * @param mixed $operator
     * @param mixed $value
     * @return bool
     */
    public function every(mixed $key, mixed $operator = null, mixed $value = null): bool;

    /**
     * Get all items except for those with the specified keys.
     *
     * @param mixed $keys
     * @return static
     */
    public function except(mixed $keys): static;

    /**
     * Run a filter over each of the items.
     *
     * @param callable|null $callback
     * @return static
     */
    public function filter(?callable $callback = null): static;

    /**
     * Apply the callback if the value is truthy.
     *
     * @param bool $value
     * @param callable $callback
     * @param callable|null $default
     * @return static
     */
    public function when(bool $value, callable $callback, ?callable $default = null): static;

    /**
     * Apply the callback if the value is falsy.
     *
     * @param bool $value
     * @param callable $callback
     * @param callable|null $default
     * @return static
     */
    public function unless(bool $value, callable $callback, ?callable $default = null): static;

    /**
     * Filter items by the given key value pair.
     *
     * @param string $key
     * @param mixed $operator
     * @param mixed $value
     * @return static
     */
    public function where(string $key, mixed $operator = null, mixed $value = null): static;

    /**
     * Filter items by the given key value pair using strict comparison.
     *
     * @param string $key
     * @param mixed $value
     * @return static
     */
    public function whereStrict(string $key, mixed $value): static;

    /**
     * Filter items by the given key value pair.
     *
     * @param string $key
     * @param mixed $values
     * @param bool $strict
     * @return static
     */
    public function whereIn(string $key, mixed $values, bool $strict = false): static;

    /**
     * Filter items by the given key value pair using strict comparison.
     *
     * @param string $key
     * @param mixed $values
     * @return static
     */
    public function whereInStrict(string $key, mixed $values): static;

    /**
     * Filter items by the given key value pair.
     *
     * @param string $key
     * @param mixed $values
     * @param bool $strict
     * @return static
     */
    public function whereNotIn(string $key, mixed $values, bool $strict = false): static;

    /**
     * Filter items by the given key value pair using strict comparison.
     *
     * @param string $key
     * @param mixed $values
     * @return static
     */
    public function whereNotInStrict(string $key, mixed $values): static;

    /**
     * Filter the items, removing any items that don't match the given type.
     *
     * @param string $type
     * @return static
     */
    public function whereInstanceOf(string $type): static;

    /**
     * Get the first item from the collection.
     *
     * @param callable|null $callback
     * @param mixed $default
     * @return mixed
     */
    public function first(?callable $callback = null, mixed $default = null): mixed;

    /**
     * Get the first item by the given key value pair.
     *
     * @param string $key
     * @param mixed $operator
     * @param mixed $value
     * @return mixed
     */
    public function firstWhere(string $key, mixed $operator, mixed $value = null): mixed;

    /**
     * Get a flattened array of the items in the collection.
     *
     * @param float|int $depth
     * @return static
     */
    public function flatten(float|int $depth = INF): static;

    /**
     * Flip the items in the collection.
     *
     * @return static
     */
    public function flip(): static;

    /**
     * Remove an item from the collection by key.
     *
     * @param array|string|int $keys
     * @return static
     */
    public function forget(array|string|int $keys): static;

    /**
     * Get an item from the collection by key.
     *
     * @param mixed $key
     * @param mixed $default
     * @return mixed
     */
    public function get(mixed $key, mixed $default = null): mixed;

    /**
     * Group an associative array by a field or using a callback.
     *
     * @param callable|array|string $groupBy
     * @param bool $preserveKeys
     * @return static
     */
    public function groupBy(callable|array|string $groupBy, bool $preserveKeys = false): static;

    /**
     * Key an associative array by a field or using a callback.
     *
     * @param callable|array|string $keyBy
     * @return static
     */
    public function keyBy(callable|array|string $keyBy): static;

    /**
     * Determine if an item exists in the collection by key.
     *
     * @param array|string|int $key
     * @return bool
     */
    public function has(array|string|int $key): bool;

    /**
     * Concatenate values of a given key as a string.
     *
     * @param string $value
     * @param string|null $glue
     * @return string
     */
    public function implode(string $value, ?string $glue = null): string;

    /**
     * Intersect the collection with the given items.
     *
     * @param mixed $items
     * @return static
     */
    public function intersect(mixed $items): static;

    /**
     * Intersect the collection with the given items by key.
     *
     * @param mixed $items
     * @return static
     */
    public function intersectByKeys(mixed $items): static;

    /**
     * Determine if the collection is empty or not.
     *
     * @return bool
     */
    public function isEmpty(): bool;

    /**
     * Determine if the collection is not empty.
     *
     * @return bool
     */
    public function isNotEmpty(): bool;

    /**
     * Get the keys of the collection items.
     *
     * @return static
     */
    public function keys(): static;

    /**
     * Get the last item from the collection.
     *
     * @param callable|null $callback
     * @param mixed $default
     * @return mixed
     */
    public function last(?callable $callback = null, mixed $default = null): mixed;

    /**
     * Get the values of a given key.
     *
     * @param array|string|null $value
     * @param string|null $key
     * @return static
     */
    public function pluck(array|string|null $value, ?string $key = null): static;

    /**
     * Run a map over each of the items.
     *
     * @param callable $callback
     * @return static
     */
    public function map(callable $callback): static;

    /**
     * Run a map over each nested chunk of items.
     *
     * @param callable $callback
     * @return static
     */
    public function mapSpread(callable $callback): static;

    /**
     * Run a dictionary map over the items.
     *
     * @param callable $callback
     * @return static
     */
    public function mapToDictionary(callable $callback): static;

    /**
     * Run a grouping map over the items.
     *
     * @param callable $callback
     * @return static
     */
    public function mapToGroups(callable $callback): static;

    /**
     * Run an associative map over each of the items.
     *
     * @param callable $callback
     * @return static
     */
    public function mapWithKeys(callable $callback): static;

    /**
     * Map a collection and flatten the result by a single level.
     *
     * @param callable $callback
     * @return static
     */
    public function flatMap(callable $callback): static;

    /**
     * Map the values into a new class.
     *
     * @param string $class
     * @return static
     */
    public function mapInto(string $class): static;

    /**
     * Get the max value of a given key.
     *
     * @param callable|string|null $callback
     * @return mixed
     */
    public function max(callable|string|null $callback = null): mixed;

    /**
     * Merge the collection with the given items.
     *
     * @param mixed $items
     * @return static
     */
    public function merge(mixed $items): static;

    /**
     * Create a collection by using this collection for keys and another for its values.
     *
     * @param mixed $values
     * @return static
     */
    public function combine(mixed $values): static;

    /**
     * Union the collection with the given items.
     *
     * @param mixed $items
     * @return static
     */
    public function union(mixed $items): static;

    /**
     * Get the min value of a given key.
     *
     * @param callable|string|null $callback
     * @return mixed
     */
    public function min(callable|string|null $callback = null): mixed;

    /**
     * Create a new collection consisting of every n-th element.
     *
     * @param int $step
     * @param int $offset
     * @return static
     */
    public function nth(int $step, int $offset = 0): static;

    /**
     * Get the items with the specified keys.
     *
     * @param array|CollectionInterface|string|null $keys
     * @return static
     */
    public function only(array|CollectionInterface|string|null $keys): static;

    /**
     * "Paginate" the collection by slicing it into a smaller collection.
     *
     * @param int $page
     * @param int $perPage
     * @return static
     */
    public function forPage(int $page, int $perPage): static;

    /**
     * Partition the collection into two arrays using the given callback or key.
     *
     * @param callable|string $key
     * @param mixed $operator
     * @param mixed $value
     * @return static
     */
    public function partition(callable|string $key, mixed $operator = null, mixed $value = null): static;

    /**
     * Pass the collection to the given callback and return the result.
     *
     * @param callable $callback
     * @return mixed
     */
    public function pipe(callable $callback): mixed;

    /**
     * Get and remove the last item from the collection.
     *
     * @return mixed
     */
    public function pop(): mixed;

    /**
     * Push an item onto the beginning of the collection.
     *
     * @param mixed $value
     * @param mixed $key
     * @return static
     */
    public function prepend(mixed $value, mixed $key = null): static;

    /**
     * Push an item onto the end of the collection.
     *
     * @param mixed $value
     * @return static
     */
    public function push(mixed $value): static;

    /**
     * Push all of the given items onto the collection.
     *
     * @param iterable $source
     * @return static
     */
    public function concat(iterable $source): static;

    /**
     * Get and remove an item from the collection.
     *
     * @param mixed $key
     * @param mixed $default
     * @return mixed
     */
    public function pull(mixed $key, mixed $default = null): mixed;

    /**
     * Put an item in the collection by key.
     *
     * @param mixed $key
     * @param mixed $value
     * @return static
     */
    public function put(mixed $key, mixed $value): static;

    /**
     * Get one or a specified number of items randomly from the collection.
     *
     * @param int|null $number
     * @return mixed
     */
    public function random(?int $number = null): mixed;

    /**
     * Reduce the collection to a single value.
     *
     * @param callable $callback
     * @param mixed $initial
     * @return mixed
     */
    public function reduce(callable $callback, mixed $initial = null): mixed;

    /**
     * Create a collection of all elements that do not pass a given truth test.
     *
     * @param mixed $callback
     * @return static
     */
    public function reject(mixed $callback): static;

    /**
     * Reverse items order.
     *
     * @return static
     */
    public function reverse(): static;

    /**
     * Search the collection for a given value and return the corresponding key if successful.
     *
     * @param mixed $value
     * @param bool $strict
     * @return bool|int|string
     */
    public function search(mixed $value, bool $strict = false): bool|int|string;

    /**
     * Get and remove the first item from the collection.
     *
     * @return mixed
     */
    public function shift(): mixed;

    /**
     * Shuffle the items in the collection.
     *
     * @param int|null $seed
     * @return static
     */
    public function shuffle(?int $seed = null): static;

    /**
     * Slice the underlying collection array.
     *
     * @param int $offset
     * @param int|null $length
     * @return static
     */
    public function slice(int $offset, ?int $length = null): static;

    /**
     * Split a collection into a certain number of groups.
     *
     * @param int|null $numberOfGroups
     * @return static
     */
    public function split(?int $numberOfGroups): static;

    /**
     * Chunk the underlying collection array.
     *
     * @param int $size
     * @return static
     */
    public function chunk(int $size): static;

    /**
     * Sort through each item with a callback.
     *
     * @param callable|null $callback
     * @return static
     */
    public function sort(?callable $callback = null): static;

    /**
     * Sort the collection using the given callback.
     *
     * @param callable|string|array $callback
     * @param int $options
     * @param bool $descending
     * @return static
     */
    public function sortBy(callable|string|array $callback, int $options = SORT_REGULAR, bool $descending = false): static;

    /**
     * Sort the collection in descending order using the given callback.
     *
     * @param callable|string $callback
     * @param int $options
     * @return static
     */
    public function sortByDesc(callable|string $callback, int $options = SORT_REGULAR): static;

    /**
     * Sort the collection keys.
     *
     * @param int $options
     * @param bool $descending
     * @return static
     */
    public function sortKeys(int $options = SORT_REGULAR, bool $descending = false): static;

    /**
     * Sort the collection keys in descending order.
     *
     * @param int $options
     * @return static
     */
    public function sortKeysDesc(int $options = SORT_REGULAR): static;

    /**
     * Splice a portion of the underlying collection array.
     *
     * @param int $offset
     * @param int|null $length
     * @param mixed $replacement
     * @return static
     */
    public function splice(int $offset, ?int $length = null, mixed $replacement = []): static;

    /**
     * Get the sum of the given values.
     *
     * @param callable|string|null $callback
     * @return mixed
     */
    public function sum(callable|string|null $callback = null): mixed;

    /**
     * Take the first or last {$limit} items.
     *
     * @param int $limit
     * @return static
     */
    public function take(int $limit): static;

    /**
     * Pass the collection to the given callback and then return it.
     *
     * @param callable $callback
     * @return static
     */
    public function tap(callable $callback): static;

    /**
     * Transform each item in the collection using a callback.
     *
     * @param callable $callback
     * @return static
     */
    public function transform(callable $callback): static;

    /**
     * Return only unique items from the collection array.
     *
     * @param callable|string|null $key
     * @param bool $strict
     * @return static
     */
    public function unique(callable|string|null $key = null, bool $strict = false): static;

    /**
     * Return only unique items from the collection array using strict comparison.
     *
     * @param callable|string|null $key
     * @return static
     */
    public function uniqueStrict(callable|string|null $key = null): static;

    /**
     * Reset the keys on the underlying array.
     *
     * @return static
     */
    public function values(): static;

    /**
     * Zip the collection together with one or more arrays.
     *
     * @param mixed ...$items
     * @return static
     */
    public function zip(mixed ...$items): static;

    /**
     * Pad collection to the specified length with a value.
     *
     * @param int $size
     * @param mixed $value
     * @return static
     */
    public function pad(int $size, mixed $value): static;

    /**
     * Get a CachingIterator instance.
     *
     * @param int $flags
     * @return CachingIterator
     */
    public function getCachingIterator(int $flags = CachingIterator::CALL_TOSTRING): CachingIterator;

    /**
     * Get a base Support collection instance from this collection.
     *
     * @return static
     */
    public function toBase(): static;
}