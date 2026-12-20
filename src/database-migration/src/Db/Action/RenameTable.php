<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Db\Action;

use Larmias\Database\Migration\Db\Table\Table;

class RenameTable extends Action
{
    /**
     * The new name for the table.
     */
    protected string $newName;

    /**
     * Constructor.
     *
     * @param Table $table The table to be renamed
     * @param string $newName The new name for the table
     */
    public function __construct(Table $table, string $newName)
    {
        parent::__construct($table);
        $this->newName = $newName;
    }

    /**
     * Return the new name for the table.
     */
    public function getNewName(): string
    {
        return $this->newName;
    }
}
