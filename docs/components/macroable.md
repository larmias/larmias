# 宏扩展（Macroable）

`larmias/macroable` 提供 `Macroable` trait，让类在运行时动态添加方法（宏）。框架内多个类（如 [`Str`](./stringable.md)、[`Collection`](./collection.md)）都使用了它。

## 安装

```bash
composer require larmias/macroable
```

## 基本用法

在类中引入 trait：

```php
use Larmias\Macroable\Macroable;

class Foo
{
    use Macroable;
}
```

注册并调用宏：

```php
Foo::macro('hello', fn (string $name) => 'Hello, ' . $name);

$foo = new Foo();
$foo->hello('Larmias');  // 'Hello, Larmias'（实例调用，宏内可用 $this）
Foo::hello('World');     // 'Hello, World'（静态调用，宏内无 $this）
```

调用未注册的宏抛 `BadMethodCallException: Method Foo::xxx does not exist.`

## API

| 方法 | 说明 |
|---|---|
| `macro(string $name, Closure\|callable $macro): void` | 注册单个宏 |
| `hasMacro(string $name): bool` | 判断宏是否已注册 |
| `mixin(object\|string $mixin, bool $replace = true): void` | 把另一个对象的方法混入为宏 |
| `__call()` / `__callStatic()` | 分别处理实例 / 静态宏调用 |

### 混入（mixin）

`mixin()` 读取目标对象的 `public` 与 `protected` 方法，把每个方法的返回值注册为同名宏：

```php
class FooMacros
{
    public function greet(): Closure
    {
        return fn (string $name) => 'Hi ' . $name;
    }
}

Foo::mixin(new FooMacros());
(new Foo())->greet('Larmias'); // 'Hi Larmias'
Foo::greet('World');           // 'Hi World'
```

- 目标方法必须返回 `Closure` 或 callable，否则抛 `TypeError`；
- 第二个参数 `$replace = true` 表示覆盖同名宏，传 `false` 时只在宏不存在时注册；
- **只能传对象实例**：虽然签名允许 `string`，但传类名会抛 `TypeError`（反射调用需要对象）。

### 宏的绑定规则

- **实例调用**：Closure 绑定到当前对象及类作用域，宏内可用 `$this` 访问实例成员；
- **静态调用**：Closure 只绑定到类作用域，宏内无 `$this`；
- 非 Closure 的 callable（函数名、静态方法数组等）直接调用，不做绑定。

## 注意事项

- 每个使用 trait 的类各自持有一份宏表，互不影响；
- 宏注册是进程内运行时的，不会持久化——每次请求/进程启动都需重新注册（通常在服务提供者的 `boot()` 中做）；
- 宏名大小写敏感；
- 类中已真实存在的方法优先，同名宏不会覆盖它，也不会走 `__call()`；
- 组件不提供移除单个宏或清空宏表的方法。
