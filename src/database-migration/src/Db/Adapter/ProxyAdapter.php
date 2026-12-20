<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Db\Adapter;

use Larmias\Database\Migration\Db\Action\Action;
use Larmias\Database\Migration\Db\Action\AddColumn;
use Larmias\Database\Migration\Db\Action\AddForeignKey;
use Larmias\Database\Migration\Db\Action\AddIndex;
use Larmias\Database\Migration\Db\Action\CreateTable;
use Larmias\Database\Migration\Db\Action\DropForeignKey;
use Larmias\Database\Migration\Db\Action\DropIndex;
use Larmias\Database\Migration\Db\Action\DropTable;
use Larmias\Database\Migration\Db\Action\RemoveColumn;
use Larmias\Database\Migration\Db\Action\RenameColumn;
use Larmias\Database\Migration\Db\Action\RenameTable;
use Larmias\Database\Migration\Db\Plan\Intent;
use Larmias\Database\Migration\Db\Plan\Plan;
use Larmias\Database\Migration\Db\Table\Table;
use Larmias\Database\Migration\Migration\IrreversibleMigrationException;

/**
 * Phinx Proxy Adapter.
 *
 * Used for recording migration commands to automatically reverse them.
 */
class ProxyAdapter extends AdapterWrapper
{
    /**
     * @var Action[]
     */
    protected array $commands = [];

    public function getAdapterType(): string
    {
        return 'ProxyAdapter';
    }

    public function createTable(Table $table, array $columns = [], array $indexes = []): void
    {
        $this->commands[] = new CreateTable($table);
    }

    public function executeActions(Table $table, array $actions): void
    {
        $this->commands = array_merge($this->commands, $actions);
    }

    /**
     * Gets an array of the recorded commands in reverse.
     *
     * @throws IrreversibleMigrationException if a command cannot be reversed
     */
    public function getInvertedCommands(): Intent
    {
        $inverted = new Intent();

        foreach (array_reverse($this->commands) as $command) {
            switch (true) {
                case $command instanceof CreateTable:
                    /* @var \Larmias\Database\Migration\Db\Action\CreateTable $command */
                    $inverted->addAction(new DropTable($command->getTable()));
                    break;
                case $command instanceof RenameTable:
                    /* @var \Larmias\Database\Migration\Db\Action\RenameTable $command */
                    $inverted->addAction(new RenameTable(new Table($command->getNewName()), $command->getTable()->getName()));
                    break;
                case $command instanceof AddColumn:
                    /* @var \Larmias\Database\Migration\Db\Action\AddColumn $command */
                    $inverted->addAction(new RemoveColumn($command->getTable(), $command->getColumn()));
                    break;
                case $command instanceof RenameColumn:
                    /** @var RenameColumn $command */
                    $column = clone $command->getColumn();
                    $name = $column->getName();
                    $column->setName($command->getNewName());
                    $inverted->addAction(new RenameColumn($command->getTable(), $column, $name));
                    break;
                case $command instanceof AddIndex:
                    /* @var \Larmias\Database\Migration\Db\Action\AddIndex $command */
                    $inverted->addAction(new DropIndex($command->getTable(), $command->getIndex()));
                    break;
                case $command instanceof AddForeignKey:
                    /* @var \Larmias\Database\Migration\Db\Action\AddForeignKey $command */
                    $inverted->addAction(new DropForeignKey($command->getTable(), $command->getForeignKey()));
                    break;
                default:
                    throw new IrreversibleMigrationException(sprintf(
                        'Cannot reverse a "%s" command',
                        get_class($command),
                    ));
            }
        }

        return $inverted;
    }

    /**
     * Execute the recorded commands in reverse.
     */
    public function executeInvertedCommands(): void
    {
        $plan = new Plan($this->getInvertedCommands());
        $plan->executeInverse($this->getAdapter());
    }
}
