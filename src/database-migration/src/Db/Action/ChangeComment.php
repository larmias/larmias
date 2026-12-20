<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Db\Action;

use Larmias\Database\Migration\Db\Table\Table;

class ChangeComment extends Action
{
    /**
     * The new comment for the table.
     */
    protected ?string $newComment = null;

    /**
     * Constructor.
     *
     * @param Table $table The table to be changed
     * @param null|string $newComment The new comment for the table
     */
    public function __construct(Table $table, ?string $newComment)
    {
        parent::__construct($table);
        $this->newComment = $newComment;
    }

    /**
     * Return the new comment for the table.
     */
    public function getNewComment(): ?string
    {
        return $this->newComment;
    }
}
