# 集合

集合组件提供 `Arr` 数组工具类、`Collection` 对象集合、`LazyCollection` 惰性集合，以及一组全局辅助函数，风格类似 Laravel 的 `Illuminate\Support\Collection`。

## 安装

```bash
composer require larmias/collection
```

全局辅助函数通过 `autoload.files` 自动加载，用 `use function` 导入即可。`Arr` 与 `Collection` 都使用 `Macroable`，可分别通过 `Arr::macro()` / `Collection::macro()` 扩展。

## Arr 数组工具

`Arr` 全部为静态方法，点号路径支持嵌套数组，多数方法也接受 `ArrayAccess` 对象。

### 读取与判断

```php
use Larmias\Collection\Arr;

Arr::get($array, 'user.profile.name', 'default'); // 点号读取，支持默认值
Arr::has($array, ['a.b', 'c']);                   // 判断一个或多个路径存在
Arr::exists($array, 'key');                       // 顶层键是否存在（array_key_exists）
Arr::accessible($value);                          // 是否数组或 ArrayAccess
Arr::isAssoc($array);                             // 是否关联数组
Arr::isList($array);                              // 是否列表
Arr::isTwoDimension($array);                      // 是否二维数组
```

### 写入与删除

```php
Arr::set($array, 'a.b.c', $value);   // 按引用写入，自动创建中间数组
Arr::add($array, 'a.b', $value);     // 仅当不存在时写入
Arr::forget($array, 'a.b');          // 按引用删除，支持多个键
Arr::pull($array, 'a.b', 'default'); // 取值并删除
Arr::except($array, ['a', 'b']);     // 排除指定键
Arr::only($array, ['a', 'b']);       // 仅保留指定键
```

::: warning 引用参数
`set()` / `forget()` / `pull()` 的第一个参数是**按引用传递**的，会修改原数组，不能传表达式或字面量。
:::

### 转换与提取

```php
Arr::dot($array);                    // 多维数组扁平化为点号键
Arr::flatten($array, $depth = INF);  // 拉平为一维，可限制深度
Arr::collapse($arrayOfArrays);       // 合并多个数组
Arr::pluck($array, 'name', 'id');    // 提取字段列，可指定键
Arr::divide($array);                 // [键数组, 值数组]
Arr::crossJoin($a, $b);              // 交叉组合
Arr::query($array);                  // http_build_query（RFC3986）
Arr::wrap($value);                   // 非数组非 null 包装为数组
Arr::prepend($array, $value, $key);  // 头部插入
Arr::where($array, $callback);       // 回调过滤，保留键值
```

### 排序与取值

```php
Arr::first($array, $callback, $default);
Arr::last($array, $callback, $default);
Arr::random($array, 3);              // 取 1 个或多个随机值
Arr::shuffle($array, $seed);         // 打乱，可指定种子
Arr::sort($array, $callback);        // 排序
Arr::sortRecursive($array);          // 递归按键/值排序
```

## 全局函数

| 函数 | 说明 |
| --- | --- |
| `collect($value)` | 创建 `Collection`（返回 `CollectionInterface`） |
| `lazy_collect($value)` | 创建 `LazyCollection` |
| `data_get($target, $key, $default)` | 数组或对象按点号取值，支持 `*` 通配符；`$key` 为 `null` 时返回整个目标；默认值可为闭包 |
| `data_set(&$target, $key, $value, $overwrite = true)` | 按引用写入，支持 `*` 通配符 |
| `data_fill(&$target, $key, $value)` | 仅缺失时写入（等价于 `data_set(..., false)`） |
| `value($value)` | 闭包则执行并取返回值，否则原样返回 |
| `head($array)` / `last($array)` | 首个 / 最后一个元素，空数组返回 `false` |

### data_get / data_set 的通配符

```php
use function Larmias\Collection\data_get;
use function Larmias\Collection\data_set;

$data = ['users' => [
    ['name' => 'Tom'],
    ['name' => 'Jerry'],
]];

data_get($data, 'users.*.name');       // ['Tom', 'Jerry']
data_get($data, 'users.*.name', 'NA'); // 缺失项使用默认值
data_set($data, 'users.*.active', true); // 批量写入每个用户的 active

data_get($user, 'profile.email');      // 也支持对象属性
```

## Collection

`Collection` 实现 `CollectionInterface`，是可链式调用的数组包装器，支持数组式访问与 `count()` / 迭代 / `json_encode()`。

### 创建

```php
use function Larmias\Collection\collect;
use Larmias\Collection\Collection;

$collection = collect([1, 2, 3]);
$collection = Collection::make([1, 2, 3]);
$collection = Collection::wrap($value);              // 非集合值包装为集合
$collection = Collection::times(5, fn($i) => $i * 2); // [0, 2, 4, 6, 8]
```

### 常用方法

按用途分类（完整签名见源码 `CollectionInterface`）：

- **聚合**：`all()`、`avg()` / `average()`、`median()`、`mode()`、`min()`、`max()`、`sum()`、`count()`
- **筛选**：`filter()`、`reject()`、`where()` / `whereStrict()`、`whereIn()` / `whereNotIn()`、`whereInstanceOf()`、`first()` / `firstWhere()`、`last()`、`every()`、`contains()` / `containsStrict()`
- **转换**：`map()`、`mapSpread()`、`mapWithKeys()`、`mapToGroups()`、`mapToDictionary()`、`flatMap()`、`mapInto()`、`each()` / `eachSpread()`、`pluck()`、`keyBy()`、`groupBy()`、`transform()`
- **集合运算**：`diff()` / `diffAssoc()` / `diffKeys()`（及对应 `Using` 变体）、`intersect()` / `intersectByKeys()`、`union()`、`merge()`、`concat()`、`collapse()`、`flatten()`、`unique()` / `uniqueStrict()`、`except()`、`only()`
- **排序与切片**：`sort()`、`sortBy()` / `sortByDesc()`、`sortKeys()` / `sortKeysDesc()`、`reverse()`、`slice()`、`splice()`、`take()`、`nth()`、`forPage()`、`chunk()`、`split()`、`partition()`
- **首尾操作**：`push()`、`pop()`、`shift()`、`prepend()`、`put()`、`pull()`、`forget()`、`get()`、`has()`
- **其他**：`search()`、`values()`、`keys()`、`flip()`、`combine()`、`zip()`、`pad()`、`crossJoin()`、`random()`、`reduce()`、`toBase()`
- **输出**：`toArray()`、`toJson()`、`implode()`、`__toString()`
- **条件与管道**：`when()`、`unless()`、`pipe()`、`tap()`、`dump()`

```php
$result = collect([1, 2, 3, 4])
    ->filter(fn($n) => $n % 2 === 0)
    ->map(fn($n) => $n * 10)
    ->values()
    ->all();
// [20, 40]
```

::: tip
`mode()` 返回包含众数及其出现次数的数组，`search()` 找不到时返回 `false`，`get()` 允许点号键。
:::

## LazyCollection

`LazyCollection` 基于 `Generator` 惰性求值，适合处理大文件或数据流：只在遍历时才执行映射/过滤，内存占用更低。

```php
use function Larmias\Collection\lazy_collect;

$lines = lazy_collect(fopen('large.log', 'r'))
    ->filter(fn($line) => str_contains($line, 'ERROR'))
    ->take(10)
    ->all();
```

主要方法：`each()`、`map()`、`filter()`、`reject()`、`values()`、`keys()`、`take()`、`skip()`、`slice()`、`forPage()`、`nth()`、`concat()`、`pluck()`、`where()` / `whereIn()`、`flatMap()`、`collapse()`、`chunk()`、`first()`、`count()`、`sum()`、`collect()`（转为普通 `Collection`）、`toArray()`、`toJson()`。

`LazyCollection` 实现 `JsonSerializable`，可直接 `json_encode()`。
