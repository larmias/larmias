# 宏扩展（Macroable）

`larmias/macroable` 提供一个 `Macroable` trait，让类可以在运行时动态添加方法（宏）。它源自 Laravel 的 `illuminate/macroable`，被框架内多个类（如 [`Str`](./stringable.md)）使用。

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
// 注册宏（接受 Closure 或 callable）
Foo::macro('hello', fn (string $name) => 'Hello, ' . $name);

// 实例调用 —— Closure 会绑定到 $this，作用域为该类
$foo = new Foo();
$foo->hello('Larmias');  // 'Hello, Larmias'

// 静态调用 —— Closure 绑定到 null，作用域为该类
Foo::hello('World');     // 'Hello, World'
```

宏通过 `__call()` / `__callStatic()` 拦截不存在的方法调用；未注册时抛 `BadMethodCallException`。

## API

| 方法 | 说明 |
|---|---|
| `macro(string $name, Closure\|callable $macro): void` | 注册单个宏 |
| `hasMacro(string $name): bool` | 判断宏是否已注册 |
| `mixin(object\|string $mixin, bool $replace = true): void` | 把另一个对象/类的公开与protected方法混入为宏 |
| `__call(string $method, array $parameters): mixed` | 实例方式调用宏 |
| `__callStatic(string $method, array $parameters): mixed` | 静态方式调用宏 |

### 混入（mixin）

`mixin()` 通过反射读取目标对象的 `public` 与 `protected` 方法，逐个调用后把返回值注册为宏：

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
```

- 目标方法可以返回 `Closure` 或任意可调用值；
- 第二个参数 `$replace = true` 表示同名宏会被覆盖；传 `false` 时仅在当前没有该宏时注册。

### 宏的作用域绑定

Closure 类型的宏在调用前会被重新绑定：

- **实例调用**：`bindTo($this, static::class)` —— 可用 `$this` 访问实例成员；
- **静态调用**：`bindTo(null, static::class)` —— 无 `$this`，但仍能访问类作用域内的私有/保护静态成员。

非 Closure 的 callable（如函数名、静态方法数组）直接调用，不做绑定。

## 注意事项

- 宏表 `protected static array $macros` 定义在 trait 中，**每个使用 trait 的类各自持有一份**，互不影响；
- 宏的注册是进程内全局的、运行时的，不会持久化——每次请求/进程启动都需要重新注册（通常在服务提供者的 `boot()` 中做）；
- 宏名大小写敏感，且不能覆盖类中已真实存在的方法（真实方法优先，不会走 `__call`）。
