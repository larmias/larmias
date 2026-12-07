# 命令行组件

命令行组件提供了强大的命令行工具，支持自定义命令、参数解析、交互式输入和事件系统。

## 安装与配置

命令行组件通常作为框架核心组件的一部分，无需额外安装。在使用前，需要进行相关配置：

```php
// 配置文件 config/command.php
return [
    CustomCommand::class,
];
```

## 基本使用

### 创建命令

创建自定义命令需要继承 `Command` 基类：

```php
use Larmias\Command\Command;

class GreetCommand extends Command
{
    protected string $name = 'greet';

    protected string $description = '向用户打招呼';

    protected string $help = '这个命令会向指定的用户打招呼';

    public function handle(): void
    {
        $name = $this->input->getArgument('name', 'World');
        $this->info("Hello, {$name}!");
    }

    protected function getArguments(): array
    {
        return [
            ['name', InputArgument::OPTIONAL, '要打招呼的用户名', 'World'],
        ];
    }
}
```

### 注册命令

在应用中注册命令：

```php
use Larmias\Command\Application;

$application = new Application($container);

// 添加命令
$application->add(new GreetCommand());

// 运行应用
$application->run();
```

## 命令参数

### 定义参数

```php
use Larmias\Command\Command;
use Symfony\Component\Console\Input\InputArgument;

class MyCommand extends Command
{
    protected function getArguments(): array
    {
        return [
            // 必需参数
            ['file', InputArgument::REQUIRED, '要处理的文件'],

            // 可选参数
            ['output', InputArgument::OPTIONAL, '输出文件路径', 'output.txt'],

            // 数组参数
            ['files', InputArgument::IS_ARRAY, '要处理的文件列表'],
        ];
    }
}
```

### 获取参数值

```php
public function handle(): void
{
    // 获取必需参数
    $file = $this->input->getArgument('file');

    // 获取可选参数（带默认值）
    $output = $this->input->getArgument('output', 'default.txt');

    // 获取数组参数
    $files = $this->input->getArgument('files', []);

    // 检查参数是否存在
    if ($this->input->hasArgument('file')) {
        // 处理文件
    }
}
```

## 命令选项

### 定义选项

```php
use Larmias\Command\Command;
use Symfony\Component\Console\Input\InputOption;

class MyCommand extends Command
{
    protected function getOptions(): array
    {
        return [
            // 短选项
            ['verbose', 'v', InputOption::VALUE_NONE, '显示详细输出'],

            // 带值的选项
            ['format', 'f', InputOption::VALUE_REQUIRED, '输出格式', 'json'],

            // 可选值的选项
            ['level', 'l', InputOption::VALUE_OPTIONAL, '日志级别', 'info'],

            // 数组选项
            ['tags', 't', InputOption::VALUE_IS_ARRAY | InputOption::VALUE_OPTIONAL, '标签列表'],
        ];
    }
}
```

### 获取选项值

```php
public function handle(): void
{
    // 获取选项值
    $verbose = $this->input->getOption('verbose');
    $format = $this->input->getOption('format', 'json');
    $level = $this->input->getOption('level', 'info');
    $tags = $this->input->getOption('tags', []);

    // 检查选项是否存在
    if ($this->input->hasOption('verbose')) {
        // 显示详细输出
    }
}
```

## 交互式输入

### 确认操作

```php
public function handle(): void
{
    if ($this->confirm('确定要删除这个文件吗？', false)) {
        $this->info('文件已删除');
    } else {
        $this->comment('操作已取消');
    }
}
```

### 询问输入

```php
public function handle(): void
{
    $name = $this->ask('请输入您的姓名：');
    $this->info("你好，{$name}！");
}
```

### 选择输入

```php
public function handle(): void
{
    $framework = $this->choice(
        '请选择您使用的框架：',
        ['Laravel', 'Symfony', 'CodeIgniter', 'Yii'],
        'Laravel'
    );

    $this->info("您选择了：{$framework}");
}
```

### 多选输入

```php
public function handle(): void
{
    $features = $this->choiceMultiple(
        '请选择需要的功能：',
        ['用户管理', '权限管理', '日志管理', '缓存管理'],
        ['用户管理', '权限管理']
    );

    $this->info('您选择了以下功能：');
    foreach ($features as $feature) {
        $this->line("  - {$feature}");
    }
}
```

### 自动补全

```php
public function handle(): void
{
    $command = $this->anticipate(
        '请输入要执行的命令：',
        ['cache:clear', 'cache:flush', 'cache:forget', 'config:cache'],
        'cache:clear'
    );

    $this->info("执行命令：{$command}");
}
```

### 密码输入

```php
public function handle(): void
{
    $password = $this->secret('请输入密码：');
    $this->info('密码已设置');
}
```

## 输出格式化

### 基本输出

```php
public function handle(): void
{
    // 普通输出
    $this->line('这是一行文本');

    // 信息输出（绿色）
    $this->info('这是一条信息');

    // 注释输出（黄色）
    $this->comment('这是一条注释');

    // 问题输出（蓝色）
    $this->question('这是一个问题');

    // 错误输出（红色）
    $this->error('这是一个错误');

    // 警告输出（黄色）
    $this->warn('这是一个警告');
}
```

### 表格输出

```php
public function handle(): void
{
    $headers = ['ID', '姓名', '邮箱', '状态'];
    $rows = [
        [1, '张三', 'zhangsan@example.com', '活跃'],
        [2, '李四', 'lisi@example.com', '禁用'],
        [3, '王五', 'wangwu@example.com', '活跃'],
    ];

    $this->table($headers, $rows);
}
```

### 自定义表格样式

```php
use Symfony\Component\Console\Helper\TableStyle;

public function handle(): void
{
    $headers = ['ID', '姓名', '邮箱'];
    $rows = [
        [1, '张三', 'zhangsan@example.com'],
        [2, '李四', 'lisi@example.com'],
    ];

    // 创建自定义表格样式
    $tableStyle = new TableStyle();
    $tableStyle
        ->setHorizontalBorderChars('<fg=magenta>|</>')
        ->setVerticalBorderChars('<fg=magenta>-</>')
        ->setCrossingChars('<fg=magenta>+</>');

    $this->table($headers, $rows, $tableStyle);
}
```

### 警告框输出

```php
public function handle(): void
{
    $this->alert('重要提示：此操作不可撤销！');
}
```

## 事件系统

命令行组件提供了完整的事件系统，可以在命令执行的不同阶段触发事件：

### 可用事件

```php
use Larmias\Command\Events\BeforeHandle;
use Larmias\Command\Events\AfterHandle;
use Larmias\Command\Events\AfterExecute;
use Larmias\Command\Events\FailToHandle;
```

### 监听事件

```php
use Larmias\Command\Events\BeforeHandle;
use Larmias\Command\Events\AfterHandle;

// 监听命令执行前事件
$eventDispatcher->listen(BeforeHandle::class, function (BeforeHandle $event) {
    $command = $event->getCommand();
    echo "命令 {$command->getName()} 即将执行\n";
});

// 监听命令执行后事件
$eventDispatcher->listen(AfterHandle::class, function (AfterHandle $event) {
    $command = $event->getCommand();
    echo "命令 {$command->getName()} 已执行完成\n";
});

// 监听命令执行完毕事件
$eventDispatcher->listen(AfterExecute::class, function (AfterExecute $event) {
    $command = $event->getCommand();
    echo "命令 {$command->getName()} 执行完毕\n";
});

// 监听命令失败事件
$eventDispatcher->listen(FailToHandle::class, function (FailToHandle $event) {
    $command = $event->getCommand();
    $exception = $event->getException();
    echo "命令 {$command->getName()} 执行失败：{$exception->getMessage()}\n";
});
```

## 调用其他命令

```php
public function handle(): void
{
    // 调用其他命令
    $this->call('cache:clear', ['--force']);

    // 带参数调用
    $this->call('user:create', [
        'name' => 'john',
        '--email' => 'john@example.com',
        '--admin' => true,
    ]);
}
```

## 异常处理

### 基本异常处理

```php
use Larmias\Command\Command;
use Exception;

class MyCommand extends Command
{
    public function handle(): void
    {
        try {
            // 执行可能抛出异常的代码
            $this->processFile();
        } catch (Exception $e) {
            $this->error("处理失败：{$e->getMessage()}");
            return self::FAILURE;
        }
    }

    protected function processFile(): void
    {
        // 文件处理逻辑
    }
}
```

### 自定义异常处理器

```php
use Larmias\ExceptionHandler\Contracts\ExceptionHandlerDispatcherInterface;

class CustomExceptionHandler implements ExceptionHandlerDispatcherInterface
{
    public function dispatch(Throwable $exception, array $handlers, Command $command): int
    {
        foreach ($handlers as $handler) {
            if ($handler instanceof CustomHandler) {
                $result = $handler->handle($exception, $command);
                if ($result !== null) {
                    return $result;
                }
            }
        }

        // 默认处理
        return self::FAILURE;
    }
}
```

## 高级用法

### 命令调度

```php
use Larmias\Command\Command;

class ScheduleCommand extends Command
{
    protected string $name = 'schedule:run';

    protected string $description = '运行计划任务';

    public function handle(): void
    {
        // 获取调度器
        $scheduler = $this->getContainer()->get(Scheduler::class);

        // 运行计划任务
        $scheduler->run();
    }
}
```

### 批量操作

```php
use Larmias\Command\Command;
use Larmias\Collection\Arr;

class BatchCommand extends Command
{
    protected string $name = 'batch:process';

    protected string $description = '批量处理数据';

    public function handle(): void
    {
        $files = $this->input->getArgument('files', []);

        $progress = $this->output->createProgressBar(count($files));

        foreach ($files as $file) {
            // 处理文件
            $this->processFile($file);
            $progress->advance();
        }

        $progress->finish();
        $this->info('批量处理完成');
    }
}
```

### 命令链

```php
use Larmias\Command\Command;

class ChainCommand extends Command
{
    protected string $name = 'chain:execute';

    protected string $description = '执行命令链';

    public function handle(): void
    {
        $commands = [
            'cache:clear',
            'config:cache',
            'optimize:clear',
        ];

        foreach ($commands as $command) {
            $this->call($command);
        }
    }
}
```