<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Db\Plan;

use Larmias\Database\Migration\Db\Action\Action;

/**
 * An intent is a collection of actions for many tables.
 */
class Intent
{
    /**
     * List of actions to be executed.
     *
     * @var Action[]
     */
    protected array $actions = [];

    /**
     * Adds a new action to the collection.
     *
     * @param Action $action The action to add
     */
    public function addAction(Action $action): void
    {
        $this->actions[] = $action;
    }

    /**
     * Returns the full list of actions.
     *
     * @return Action[]
     */
    public function getActions(): array
    {
        return $this->actions;
    }

    /**
     * Merges another Intent object with this one.
     *
     * @param Intent $another The other intent to merge in
     */
    public function merge(Intent $another): void
    {
        $this->actions = array_merge($this->actions, $another->getActions());
    }
}
