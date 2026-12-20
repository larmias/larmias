<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Migration;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Migration interface.
 */
interface CreationInterface
{
    /**
     * @param null|InputInterface $input Input
     * @param null|OutputInterface $output Output
     */
    public function __construct(?InputInterface $input = null, ?OutputInterface $output = null);

    /**
     * @param InputInterface $input Input
     * @return $this
     */
    public function setInput(InputInterface $input);

    /**
     * @param OutputInterface $output Output
     * @return $this
     */
    public function setOutput(OutputInterface $output);

    public function getInput(): InputInterface;

    public function getOutput(): OutputInterface;

    /**
     * Get the migration template.
     *
     * This will be the content that Phinx will amend to generate the migration file.
     *
     * @return string the content of the template for Phinx to amend
     */
    public function getMigrationTemplate(): string;

    /**
     * Post Migration Creation.
     *
     * Once the migration file has been created, this method will be called, allowing any additional
     * processing, specific to the template to be performed.
     *
     * @param string $migrationFilename the name of the newly created migration
     * @param string $className the class name
     * @param string $baseClassName the name of the base class
     */
    public function postMigrationCreation(string $migrationFilename, string $className, string $baseClassName): void;
}
