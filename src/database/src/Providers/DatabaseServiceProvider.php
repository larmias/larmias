<?php

declare(strict_types=1);

namespace Larmias\Database\Providers;

use Larmias\Contracts\ConfigInterface;
use Larmias\Database\Contracts\DbManagerInterface;
use Larmias\Database\DbManager;
use Larmias\Database\Model;
use Larmias\Framework\ServiceProvider;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;

class DatabaseServiceProvider extends ServiceProvider
{
    /**
     * @return void
     */
    public function register(): void
    {
        $this->container->bindIf(DbManagerInterface::class, DbManager::class);
    }

    /**
     * @return void
     * @throws Throwable
     */
    public function boot(): void
    {
        $this->publishes(static::class, [
            __DIR__ . '/../../publish/database.php' => $this->app->getConfigPath() . DIRECTORY_SEPARATOR . 'database.php',
        ]);

        $config = $this->container->get(ConfigInterface::class);

        /** @var DbManagerInterface $manager */
        $manager = $this->container->make(DbManagerInterface::class, ['config' => $config->get('database', [])]);
        $manager->setEventDispatcher($this->container->get(EventDispatcherInterface::class));

        Model::maker(function (Model $model) use ($manager) {
            $model->setManager($manager);
            $schemaInfo = $model->getConnection()->getSchemaInfo($model->getTable());
            $model->schema($schemaInfo['type'], true);
        });
    }
}