<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Model;

use Closure;
use Larmias\Contracts\ContainerInterface;
use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\DbManager;
use Larmias\Database\Exceptions\ResourceNotFoundException;
use Larmias\Database\Model;
use Larmias\Database\Model\Collection;
use Larmias\Database\Model\Contracts\CollectionInterface;
use Larmias\Database\Model\Contracts\QueryInterface;
use Larmias\Database\Model\Pivot;
use Larmias\Database\Model\Query as ModelQuery;
use Larmias\Database\Query\BaseQuery;
use Larmias\Database\Query\Builder\SqliteBuilder;
use LarmiasTest\Database\ArrayContext;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

use function collect;

class ContractTestModel extends Model
{
    protected ?string $table = 'users';

    public function __construct(array $data = [])
    {
    }
}

class ContractTestPivot extends Pivot
{
    protected ?string $table = 'user_role';

    protected ?string $name = 'user_role';

    protected ?string $connection = 'sqlite';

    protected array $cast = ['flag' => 'int'];

    public function __construct(array $data = [], ?string $name = null)
    {
    }
}

class CustomModelQuery extends BaseQuery implements QueryInterface
{
    protected Model $model;

    public function scope(array|string|Closure $scope, ...$args): static
    {
        return $this;
    }

    public function setModel(Model $model): static
    {
        $this->model = $model;
        return $this;
    }

    public function getModel(): Model
    {
        return $this->model;
    }

    public function get(): CollectionInterface
    {
        return new Collection();
    }

    public function first(): ?Model
    {
        return null;
    }

    public function firstOrFail(): Model
    {
        throw new ResourceNotFoundException('not found');
    }

    public function find(int|string $id): ?Model
    {
        return null;
    }

    public function findOrFail(int|string $id): Model
    {
        throw new ResourceNotFoundException('not found');
    }

    public function value(string $name, mixed $default = null): mixed
    {
        return $default;
    }

    public function pluck(?string $value, ?string $key = null): CollectionInterface
    {
        return new Collection();
    }
}

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ModelQueryContractTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function testContractDeclaresSetModel(): void
    {
        $reflection = new ReflectionClass(QueryInterface::class);

        $this->assertTrue($reflection->hasMethod('setModel'));
        $method = $reflection->getMethod('setModel');
        $this->assertSame(1, $method->getNumberOfParameters());
        $this->assertSame(Model::class, (string)$method->getParameters()[0]->getType());
    }

    public function testCustomModelQueryWorksThroughModelQueryClassConfig(): void
    {
        $connection = Mockery::mock(ConnectionInterface::class);
        $connection->shouldReceive('getConfig')->andReturnUsing(function (?string $name = null, mixed $default = null) {
            return match ($name) {
                'model_query_class' => CustomModelQuery::class,
                'builder_class' => '',
                'type' => 'sqlite',
                default => $default,
            };
        });

        $manager = new DbManager(Mockery::mock(ContainerInterface::class), []);
        $query = $manager->newModelQuery($connection);

        $this->assertInstanceOf(CustomModelQuery::class, $query);

        $model = new ContractTestModel();
        $this->assertSame($query, $query->setModel($model));
        $this->assertSame($model, $query->getModel());
    }

    public function testCustomPivotHydrationPreservesClassAndContext(): void
    {
        $prototype = new ContractTestPivot();
        $connection = Mockery::mock(ConnectionInterface::class);
        $query = new ModelQuery();
        $query->setConnection($connection);
        $query->setBuilder(new SqliteBuilder());
        $query->setModel($prototype);

        $collection = $query->toModelCollection([['id' => 1, 'flag' => '5']]);

        $this->assertCount(1, $collection);
        $pivot = $collection->first();
        $this->assertInstanceOf(ContractTestPivot::class, $pivot);
        $this->assertSame('user_role', $pivot->getTable());
        $this->assertSame(5, $pivot->flag);
        $this->assertSame([], $prototype->getData());
    }

    public function testPlainModelHydrationPreservesContext(): void
    {
        $prototype = new ContractTestModel();
        $connection = Mockery::mock(ConnectionInterface::class);
        $query = new ModelQuery();
        $query->setConnection($connection);
        $query->setBuilder(new SqliteBuilder());
        $query->setModel($prototype);

        $collection = $query->toModelCollection([['id' => 7, 'name' => 'x']]);

        $model = $collection->first();
        $this->assertInstanceOf(ContractTestModel::class, $model);
        $this->assertSame('users', $model->getTable());
        $this->assertSame('x', $model->name);
        $this->assertSame([], $prototype->getData());
    }
}
