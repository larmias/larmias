<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Console\Command;

use InvalidArgumentException;
use Symfony\Component\Console\Input\InputOption;

class BreakpointCommand extends AbstractCommand
{
    protected string $name = 'migrate:breakpoint';

    protected string $description = 'Manage migration breakpoints';

    /**
     * @return array<int, array<int, mixed>>
     */
    public function getOptions(): array
    {
        return [
            ...parent::getOptions(),
            ['target', 't', InputOption::VALUE_REQUIRED, 'The version number to target for the breakpoint'],
            ['set', 's', InputOption::VALUE_NONE, 'Set the breakpoint'],
            ['unset', 'u', InputOption::VALUE_NONE, 'Unset the breakpoint'],
            ['remove-all', 'r', InputOption::VALUE_NONE, 'Remove all breakpoints'],
        ];
    }

    public function handle(): void
    {
        $connection = $this->connectionName();
        if (! $this->writeEnvironmentOutput($connection)) {
            $this->exitCode = self::CODE_ERROR;

            return;
        }

        $version = (int) $this->input->getOption('target') ?: null;
        $removeAll = (bool) $this->input->getOption('remove-all');
        $set = (bool) $this->input->getOption('set');
        $unset = (bool) $this->input->getOption('unset');

        if ($version && $removeAll) {
            throw new InvalidArgumentException('Cannot toggle a breakpoint and remove all breakpoints at the same time.');
        }

        if (($set && $unset) || ($set && $removeAll) || ($unset && $removeAll)) {
            throw new InvalidArgumentException('Cannot use more than one of --set, --unset, or --remove-all at the same time.');
        }

        $manager = $this->manager();
        if ($removeAll) {
            $manager->removeBreakpoints($connection);
        } elseif ($set) {
            $manager->setBreakpoint($connection, $version);
        } elseif ($unset) {
            $manager->unsetBreakpoint($connection, $version);
        } else {
            $manager->toggleBreakpoint($connection, $version);
        }
    }
}
