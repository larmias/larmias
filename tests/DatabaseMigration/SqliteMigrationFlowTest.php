<?php

declare(strict_types=1);

namespace LarmiasTest\DatabaseMigration;

use Larmias\Database\Migration\Console\Command\BreakpointCommand;
use Larmias\Database\Migration\Console\Command\CreateCommand;
use Larmias\Database\Migration\Console\Command\InitCommand;
use Larmias\Database\Migration\Console\Command\RollbackCommand;
use Larmias\Database\Migration\Console\Command\RunCommand;
use Larmias\Database\Migration\Console\Command\SeedCreateCommand;
use Larmias\Database\Migration\Console\Command\SeedRunCommand;
use Larmias\Database\Migration\Console\Command\StatusCommand;
use Larmias\Database\Migration\Console\Command\TestCommand;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Output\OutputInterface;

use function array_filter;
use function array_values;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function json_decode;
use function preg_replace;
use function sprintf;
use function strtolower;
use function trim;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class SqliteMigrationFlowTest extends TestCase
{
    public function testSqliteCommandLifecycle(): void
    {
        $dbFile = $this->useSqliteConfig();

        // init
        [$code, $output] = $this->runCommand(InitCommand::class);
        self::assertSame(0, $code, $output);
        self::assertDirectoryExists($this->tempDir . '/database/migrations');
        self::assertDirectoryExists($this->tempDir . '/database/seeds');
        self::assertStringContainsString('vendor:publish', $output);

        // create migration 1
        [$code, $output] = $this->runCommand(CreateCommand::class, ['name' => 'CreateUsers']);
        self::assertSame(0, $code, $output);
        $file1 = $this->findGeneratedFile('/database/migrations', '*_create_users.php');
        $content1 = (string) file_get_contents($file1);
        self::assertStringContainsString('use Larmias\Database\Migration\Migration\AbstractMigration;', $content1);
        self::assertStringContainsString('namespace Database\Migrations;', $content1);
        self::assertStringContainsString('class CreateUsers extends AbstractMigration', $content1);
        file_put_contents($file1, $this->migrationCode('CreateUsers', <<<'PHP'
        $this->table('users')
            ->addColumn('name', 'string', ['limit' => 100, 'null' => false])
            ->addColumn('email', 'string', ['limit' => 190, 'null' => false])
            ->create();
PHP, <<<'PHP'
        $this->table('users')->drop()->save();
PHP));

        // create migration 2 (addColumn + renameTable DDL on SQLite)
        [$code, $output] = $this->runCommand(CreateCommand::class, ['name' => 'AlterUsers']);
        self::assertSame(0, $code, $output);
        $file2 = $this->findGeneratedFile('/database/migrations', '*_alter_users.php');
        file_put_contents($file2, $this->migrationCode('AlterUsers', <<<'PHP'
        $this->table('users')->addColumn('age', 'integer', ['null' => true])->update();
        $this->table('users')->rename('accounts')->update();
PHP, <<<'PHP'
        $this->table('accounts')->removeColumn('age')->update();
        $this->table('accounts')->rename('users')->update();
PHP));

        // run migrations
        [$code, $output] = $this->runCommand(RunCommand::class);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('All Done.', $output);
        self::assertStringContainsString('using database ' . $dbFile, $output);
        self::assertStringNotContainsString($dbFile . '.sqlite3', $output);

        $pdo = new PDO('sqlite:' . $dbFile);
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        self::assertContains('migrations', $tables);
        self::assertContains('accounts', $tables);
        self::assertNotContains('users', $tables);
        $columns = $pdo->query('PRAGMA table_info(accounts)')->fetchAll(PDO::FETCH_ASSOC);
        $columnNames = array_values(array_filter(array_map(static fn (array $row): string => (string) $row['name'], $columns)));
        self::assertContains('name', $columnNames);
        self::assertContains('email', $columnNames);
        self::assertContains('age', $columnNames);
        self::assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM migrations')->fetchColumn());

        // status text
        [$code, $output] = $this->runCommand(StatusCommand::class);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('CreateUsers', $output);
        self::assertStringContainsString('AlterUsers', $output);

        // status json: stdout must be pure JSON, informational output goes to stderr
        [$code, $output, $errorOutput] = $this->runCommandWithStderr(StatusCommand::class, ['--format' => 'json']);
        self::assertSame(0, $code, $output);
        self::assertStringNotContainsString('using connection', $output);
        self::assertStringContainsString('using connection', $errorOutput);
        $json = json_decode(trim($output), true);
        self::assertIsArray($json);
        self::assertSame(0, $json['pending_count']);
        self::assertSame(0, $json['missing_count']);
        self::assertSame(2, $json['total_count']);

        // second run does nothing, verbose output includes environment details
        [$code, $output] = $this->runCommand(RunCommand::class, [], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('using migration table migrations', $output);
        self::assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM migrations')->fetchColumn());

        // seed create
        [$code, $output] = $this->runCommand(SeedCreateCommand::class, ['name' => 'UserSeeder']);
        self::assertSame(0, $code, $output);
        $seedFile = $this->findGeneratedFile('/database/seeds', 'UserSeeder.php');
        $seedContent = (string) file_get_contents($seedFile);
        self::assertStringContainsString('use Larmias\Database\Migration\Seed\AbstractSeed;', $seedContent);
        self::assertStringContainsString('namespace Database\Migrations;', $seedContent);
        file_put_contents($seedFile, <<<'PHP'
<?php

declare(strict_types=1);

namespace Database\Migrations;

use Larmias\Database\Migration\Seed\AbstractSeed;

class UserSeeder extends AbstractSeed
{
    public function run(): void
    {
        $this->insert('accounts', [
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'age' => 20,
        ]);
    }
}
PHP);

        // seed run
        [$code, $output] = $this->runCommand(SeedRunCommand::class);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('All Done.', $output);
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM accounts')->fetchColumn());
        self::assertSame('Alice', $pdo->query('SELECT name FROM accounts LIMIT 1')->fetchColumn());

        // breakpoint + rollback
        $latestVersion = (string) $pdo->query('SELECT version FROM migrations ORDER BY version DESC LIMIT 1')->fetchColumn();
        [$code, $output] = $this->runCommand(BreakpointCommand::class, ['--set' => true, '--target' => $latestVersion]);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Breakpoint set', $output);

        [$code, $output] = $this->runCommand(RollbackCommand::class);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Breakpoint reached', $output);
        self::assertContains(
            'accounts',
            $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN)
        );

        [$code, $output] = $this->runCommand(RollbackCommand::class, ['--force' => true]);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('All Done.', $output);

        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        self::assertContains('users', $tables);
        self::assertNotContains('accounts', $tables);
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM migrations')->fetchColumn());

        [$code, $output] = $this->runCommand(StatusCommand::class);
        self::assertSame(3, $code, $output);
    }

    public function testMigrateTestReachable(): void
    {
        $this->useSqliteConfig();
        [$code] = $this->runCommand(InitCommand::class);
        self::assertSame(0, $code);

        [$code, $output] = $this->runCommand(TestCommand::class);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('success!', $output);
    }

    public function testMigrateTestUnreachable(): void
    {
        $this->useSqliteConfig($this->tempDir . '/missing_dir/test.sqlite');
        [$code, $output] = $this->runCommand(TestCommand::class);
        self::assertNotSame(0, $code, $output);
    }

    public function testSeedRunByShortAndFullClassName(): void
    {
        $dbFile = $this->useSqliteConfig();
        [$code] = $this->runCommand(InitCommand::class);
        self::assertSame(0, $code);

        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->exec('CREATE TABLE demo (name TEXT NOT NULL)');

        [$code] = $this->runCommand(SeedCreateCommand::class, ['name' => 'DemoSeeder']);
        self::assertSame(0, $code);
        $seedFile = $this->findGeneratedFile('/database/seeds', 'DemoSeeder.php');
        file_put_contents($seedFile, <<<'PHP'
<?php

declare(strict_types=1);

namespace Database\Migrations;

use Larmias\Database\Migration\Seed\AbstractSeed;

class DemoSeeder extends AbstractSeed
{
    public function run(): void
    {
        $this->insert('demo', ['name' => 'Alice']);
    }
}
PHP);

        [$code, $output] = $this->runCommand(SeedRunCommand::class, ['--seed' => ['DemoSeeder']]);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('All Done.', $output);
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM demo')->fetchColumn());

        [$code, $output] = $this->runCommand(SeedRunCommand::class, ['--seed' => ['Database\Migrations\DemoSeeder']]);
        self::assertSame(0, $code, $output);
        self::assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM demo')->fetchColumn());
    }

    public function testRunCountValidationAndClamping(): void
    {
        $dbFile = $this->useSqliteConfig();
        [$code] = $this->runCommand(InitCommand::class);
        self::assertSame(0, $code);
        [$code] = $this->runCommand(CreateCommand::class, ['name' => 'CreateCountDemo']);
        self::assertSame(0, $code);

        $file = $this->findGeneratedFile('/database/migrations', '*_create_count_demo.php');
        file_put_contents($file, $this->migrationCode('CreateCountDemo', <<<'PHP'
        $this->table('count_demo')
            ->addColumn('name', 'string', ['limit' => 50])
            ->create();
PHP, <<<'PHP'
        $this->table('count_demo')->drop()->save();
PHP));

        [$code, $output] = $this->runCommand(RunCommand::class, ['--count' => 0]);
        self::assertNotSame(0, $code, $output);

        [$code, $output] = $this->runCommand(RunCommand::class, ['--count' => 99]);
        self::assertSame(0, $code, $output);

        $pdo = new PDO('sqlite:' . $dbFile);
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM migrations')->fetchColumn());
        self::assertContains(
            'count_demo',
            $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN)
        );
    }

    public function testRollbackToSpecificTargetWithMultipleMigrations(): void
    {
        $dbFile = $this->useSqliteConfig();
        [$code] = $this->runCommand(InitCommand::class);
        self::assertSame(0, $code);

        foreach ([['CreateTableOne', 'table_one'], ['CreateTableTwo', 'table_two'], ['CreateTableThree', 'table_three']] as [$class, $table]) {
            [$code] = $this->runCommand(CreateCommand::class, ['name' => $class]);
            self::assertSame(0, $code);
            $pattern = '*_' . strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $class)) . '.php';
            $file = $this->findGeneratedFile('/database/migrations', $pattern);
            file_put_contents($file, $this->migrationCode(
                $class,
                "        \$this->table('{$table}')->addColumn('name', 'string', ['limit' => 50])->create();",
                "        \$this->table('{$table}')->drop()->save();",
            ));
        }

        [$code, $output] = $this->runCommand(RunCommand::class);
        self::assertSame(0, $code, $output);

        $pdo = new PDO('sqlite:' . $dbFile);
        $versions = $pdo->query('SELECT version FROM migrations ORDER BY version ASC')->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame(3, count($versions));

        // rollback to the second version: only the third migration is rolled back
        [$code, $output] = $this->runCommand(RollbackCommand::class, ['--target' => (string) $versions[1]]);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('All Done.', $output);
        self::assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM migrations')->fetchColumn());
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        self::assertContains('table_one', $tables);
        self::assertContains('table_two', $tables);
        self::assertNotContains('table_three', $tables);

        // rollback to the first version: only the second migration is rolled back
        [$code, $output] = $this->runCommand(RollbackCommand::class, ['--target' => (string) $versions[0]]);
        self::assertSame(0, $code, $output);
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM migrations')->fetchColumn());
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        self::assertContains('table_one', $tables);
        self::assertNotContains('table_two', $tables);
    }

    public function testSqliteFlowWithTablePrefix(): void
    {
        $dbFile = $this->useSqliteConfig('', 'pre_');
        [$code] = $this->runCommand(InitCommand::class);
        self::assertSame(0, $code);
        [$code] = $this->runCommand(CreateCommand::class, ['name' => 'CreateOrders']);
        self::assertSame(0, $code);

        $file = $this->findGeneratedFile('/database/migrations', '*_create_orders.php');
        file_put_contents($file, $this->migrationCode('CreateOrders', <<<'PHP'
        $this->table('orders')
            ->addColumn('title', 'string', ['limit' => 50])
            ->create();
PHP, <<<'PHP'
        $this->table('orders')->drop()->save();
PHP));

        [$code, $output] = $this->runCommand(RunCommand::class);
        self::assertSame(0, $code, $output);

        $pdo = new PDO('sqlite:' . $dbFile);
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        self::assertContains('pre_migrations', $tables);
        self::assertContains('pre_orders', $tables);
        self::assertNotContains('pre_pre_migrations', $tables);
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM pre_migrations')->fetchColumn());

        [$code, $output] = $this->runCommand(StatusCommand::class);
        self::assertSame(0, $code, $output);

        [$code, $output] = $this->runCommand(RollbackCommand::class, ['--force' => true]);
        self::assertSame(0, $code, $output);
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        self::assertContains('pre_migrations', $tables);
        self::assertNotContains('pre_orders', $tables);
    }

    private function findGeneratedFile(string $relativeDir, string $pattern): string
    {
        $files = glob($this->tempDir . $relativeDir . '/' . $pattern) ?: [];
        self::assertNotEmpty($files, sprintf('No file matched %s in %s', $pattern, $relativeDir));

        return $files[0];
    }

    private function migrationCode(string $class, string $up, string $down): string
    {
        return sprintf(<<<'PHP'
<?php

declare(strict_types=1);

namespace Database\Migrations;

use Larmias\Database\Migration\Migration\AbstractMigration;

final class %s extends AbstractMigration
{
    public function up(): void
    {
%s
    }

    public function down(): void
    {
%s
    }
}
PHP, $class, $up, $down);
    }
}
