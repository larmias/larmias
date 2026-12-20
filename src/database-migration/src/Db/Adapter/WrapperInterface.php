<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Db\Adapter;

use RuntimeException;

/**
 * Wrapper Interface.
 */
interface WrapperInterface
{
    /**
     * Class constructor, must always wrap another adapter.
     *
     * @param AdapterInterface $adapter Adapter
     */
    public function __construct(AdapterInterface $adapter);

    /**
     * Sets the database adapter to proxy commands to.
     *
     * @param AdapterInterface $adapter Adapter
     */
    public function setAdapter(AdapterInterface $adapter): AdapterInterface;

    /**
     * Gets the database adapter.
     *
     * @throws RuntimeException if the adapter has not been set
     */
    public function getAdapter(): AdapterInterface;
}
