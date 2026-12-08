# 命令行组件

命令行组件（`larmias/command`）基于 Symfony Console 封装，提供自定义命令、参数/选项解析、交互式输入输出、事件与异常处理。它是框架核心组件之一，通常无需单独安装。

## 创建命令

继承 `Larmias\Command\Command`，声明 `$name` / `$description`，实现 `handle()`：

```php
use Larmias\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

class GreetCommand extends Command
{
    protected string $name = 'greet';
    protected string $description = '向用户打招呼';
    protected string $help = '这个命令会向指定的用户打招呼';

    // 定义参数与选项（configure() 会读取这两个方法并注册到 Symfony Command）
    protected function getArguments(): array
    {
        return [
            ['name', InputArgument::OPTIONAL, '要打招呼的用户名', 'World'],
        ];
    }

    protected function getOptions(): array
    {
        return [
            ['upper', 'u', InputOption::VALUE_NONE, '转为大写'],
        ];
    }

    public function handle(): void
    {
        $name = $this->input->getArgument('name');
        $text = "Hello, {$name}!";
        $this->info($this->input->getOption('upper') ? strtoupper($text) : $text);
    }
}
```

`handle()` 的返回类型是 **`void`**，返回结果用输出方法或异常表达；不能 `return self::FAILURE`（那是 Symfony `execute()` 的返回值语义，由基类封装）。

### 注册命令

用 `Command\Application` 注册并运行，注意 `addCommand()` 接收**类名字符串**：

```php
use Larmias\Command\Application;

$application = new Application($container, $eventDispatcher);
$application->addCommand(GreetCommand::class);        // 使用命令类上声明的 name
$application->addCommand(GreetCommand::class, 'hi');  // 运行时改名
$application->run();
```

`addCommand(string $commandClass, string $name = '')` 会由容器 `make()` 创建命令实例、注入容器与事件派发器，再交给 Symfony Application。

实际框架应用中，命令通常由服务发现（service discover）通过 `#[Larmias\Command\Annotation\Command]` 类注解自动收集注册，无需手动 `addCommand`。该注解是空标记（`TARGET_CLASS`），只用于被扫描识别。

### 配置文件

发布后为 `config/commands.php`，默认是一个空数组：

```php
return [
];
```

命令注册不依赖这个数组（靠注解/服务发现），它只是发布出来的占位文件。

## 参数与选项

`getArguments()` / `getOptions()` 返回定义数组，元素会被 `call_user_func_array([$this, 'addArgument'/'addOption'], $item)` 注册，格式与 Symfony Console 的 `addArgument` / `addOption` 一致：

```php
protected function getArguments(): array
{
    return [
        ['file', InputArgument::REQUIRED, '要处理的文件'],
        ['output', InputArgument::OPTIONAL, '输出文件路径', 'output.txt'],
        ['files', InputArgument::IS_ARRAY, '要处理的文件列表'],
    ];
}

protected function getOptions(): array
{
    return [
        ['verbose', 'v', InputOption::VALUE_NONE, '显示详细输出'],
        ['format', 'f', InputOption::VALUE_REQUIRED, '输出格式', 'json'],
        ['level', 'l', InputOption::VALUE_OPTIONAL, '日志级别', 'info'],
        ['tags', 't', InputOption::VALUE_IS_ARRAY | InputOption::VALUE_OPTIONAL, '标签列表'],
    ];
}
```

读取（`Symfony\Component\Console\Input\InputInterface`）：

```php
$file = $this->input->getArgument('file');
$output = $this->input->getArgument('output', 'default.txt');
$files = $this->input->getArgument('files', []);

$verbose = $this->input->getOption('verbose');
$format = $this->input->getOption('format', 'json');
$tags = $this->input->getOption('tags', []);

$this->input->hasArgument('file');
$this->input->hasOption('verbose');
```

## 交互式输入

`Command` 提供这些交互方法（底层是 SymfonyStyle）：

| 方法 | 说明 |
| --- | --- |
| `confirm(string $question, bool $default = false): bool` | 确认（y/n） |
| `ask(string $question, mixed $default = null): mixed` | 自由输入 |
| `secret(string $question, bool $fallback = true): mixed` | 密码输入（不回显） |
| `choice(string $question, array $choices, mixed $default = null): mixed` | 单选 |
| `choiceMultiple(...)` | 多选 |
| `anticipate(string $question, array $choices, mixed $default = null): mixed` | 带自动补全的输入 |
| `askWithCompletion(...)` | 自动补全的另一入口 |

```php
public function handle(): void
{
    if ($this->confirm('确定继续吗？', false)) {
        $name = $this->ask('请输入姓名：', '匿名');
        $framework = $this->choice('选择框架：', ['Larmias', 'Laravel'], 'Larmias');
        $password = $this->secret('请输入密码：');
        $this->info("你好 {$name}，你选择了 {$framework}");
    } else {
        $this->comment('操作已取消');
    }
}
```

## 输出

```php
$this->line('普通文本');
$this->info('信息（绿色）');
$this->comment('注释（黄色）');
$this->question('问题（蓝色）');
$this->error('错误（红色）');
$this->warn('警告（黄色）');
$this->alert('重要提示：此操作不可撤销！');

$this->table(['ID', '姓名'], [[1, '张三'], [2, '李四']]);
```

`table(array $headers, Arrayable|array $rows, string|TableStyle $tableStyle = 'default', array $columnStyles = [])` 支持传入 `Symfony\Component\Console\Helper\TableStyle` 自定义样式。

## 调用其他命令

`call(string $command, array $arguments = []): int` 返回退出码：

```php
$this->call('cache:clear');
$this->call('user:create', [
    'name' => 'john',
    '--email' => 'john@example.com',
    '--admin' => true,
]);
```

## 事件

命令执行过程会派发四个事件（构造时经 `Application` 注入 `EventDispatcherInterface` 才会派发）：

| 事件 | 触发时机 | 属性 |
| --- | --- | --- |
| `BeforeHandle` | `handle()` 执行前 | `$command` |
| `AfterHandle` | `handle()` 成功后 | `$command` |
| `FailToHandle` | `handle()` 抛异常时 | `$command`、`$throwable` |
| `AfterExecute` | 无论成败，finally 中 | `$command` |

事件都继承 `Larmias\Command\Events\Event`。监听器实现 `ListenerInterface`，用公共**属性**访问（不是 getter）：

```php
use Larmias\Command\Events\BeforeHandle;
use Larmias\Event\Contracts\ListenerInterface;

class MyCommandListener implements ListenerInterface
{
    public function listen(): array
    {
        return [BeforeHandle::class];
    }

    public function process(object $event): void
    {
        echo "命令 {$event->command->getName()} 即将执行\n";
    }
}
```

::: warning
事件对象是公共属性 `$command`（`FailToHandle` 另有 `$throwable`），**没有** `getCommand()` / `getException()` 方法。
:::

## 异常处理

`execute()` 捕获 `handle()` 抛出的 `Throwable`，派发 `FailToHandle`，然后由 `ExceptionHandlerDispatcherInterface` 处理：

- 处理器列表 = `config('exceptions.handler.command', [])` 的配置项 + 默认 `Larmias\Command\Exceptions\Handler\ExceptionHandler`；
- 自定义处理器实现 `Larmias\Command\Contracts\ExceptionHandlerInterface`，其 `render(Command $command, Throwable $e): int` 返回命令退出码；
- 默认处理器打印格式化异常并返回 `$e->getCode()`；
- 无论成败都在 `finally` 派发 `AfterExecute`。

```php
use Larmias\Command\Contracts\ExceptionHandlerInterface;
use Larmias\Command\Command;
use Throwable;

class MyCommandHandler implements ExceptionHandlerInterface
{
    public function render(Command $command, Throwable $e): int
    {
        return 1;   // 自定义退出码
    }

    public function handle(Throwable $e, mixed $result, mixed $args = null): int
    {
        return $this->render($args, $e);
    }
}
```

配置：

```php
// config/exceptions.php
'exceptions' => [
    'handler' => [
        'command' => [\App\Command\MyCommandHandler::class],
    ],
],
```

## 容器访问

命令基类提供 `getContainer()` / `setContainer()`、`getEventDispatcher()` / `setEventDispatcher()`，可在 `handle()` 中取依赖：

```php
$service = $this->getContainer()->get(MyService::class);
```
