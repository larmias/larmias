<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Console\Command;

use Exception;
use InvalidArgumentException;
use Larmias\Database\Migration\Config\Config;
use Larmias\Database\Migration\Config\NamespaceAwareInterface;
use Larmias\Database\Migration\Util\Util;
use RuntimeException;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\ConfirmationQuestion;

use function array_shift;
use function count;
use function file_put_contents;
use function in_array;
use function is_file;
use function realpath;
use function sprintf;
use function strtolower;

class CreateCommand extends AbstractCommand
{
    /**
     * The name of the interface that any external template creation class is required to implement.
     */
    public const CREATION_INTERFACE = 'Larmias\Database\Migration\Migration\CreationInterface';

    protected string $name = 'migrate:create';

    protected string $description = 'Create a new database migration';

    /**
     * PHP keywords from https://www.php.net/manual/en/reserved.keywords.php.
     *
     * @var string[]
     */
    private array $keywords = [
        'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch', 'class', 'clone', 'const',
        'continue', 'declare', 'default', 'die', 'do', 'echo', 'else', 'elseif', 'empty', 'enddeclare', 'endfor',
        'endforeach', 'endif', 'endswitch', 'endwhile', 'eval', 'exit', 'extends', 'final', 'finally', 'for', 'foreach',
        'function', 'global', 'goto', 'if', 'implements', 'include', 'include_once', 'instanceof', 'insteadof', 'interface',
        'isset', 'list', 'namespace', 'new', 'or', 'parent', 'private', 'protected', 'public', 'return', 'static',
    ];

    /**
     * @return array<int, array<int, mixed>>
     */
    public function getArguments(): array
    {
        return [
            ['name', InputArgument::OPTIONAL, 'Class name of the migration (in CamelCase)'],
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function getOptions(): array
    {
        return [
            ...parent::getOptions(),
            ['template', 't', InputOption::VALUE_REQUIRED, 'Use an alternative template'],
            ['class', 'l', InputOption::VALUE_REQUIRED, 'Use a class implementing "' . self::CREATION_INTERFACE . '" to generate the template'],
            ['path', null, InputOption::VALUE_REQUIRED, 'Specify the path in which to create this migration'],
            ['style', null, InputOption::VALUE_REQUIRED, 'Specify the style of migration to create'],
        ];
    }

    /**
     * @throws Exception
     */
    public function handle(): void
    {
        $path = $this->getMigrationPath();

        if (! file_exists($path)) {
            /** @var QuestionHelper $helper */
            $helper = $this->getHelper('question');
            if ($helper->ask($this->input, $this->output, $this->getCreateMigrationDirectoryQuestion())) {
                $this->ensureDirectory($path);
            }
        }

        $this->verifyMigrationDirectory($path);

        $config = $this->config();
        $namespace = $config instanceof NamespaceAwareInterface ? $config->getMigrationNamespaceByPath($path) : null;

        $realPath = realpath($path);
        if ($realPath !== false) {
            $path = $realPath;
        }

        $className = $this->input->getArgument('name');
        if ($className !== null && in_array(strtolower((string) $className), $this->keywords)) {
            throw new InvalidArgumentException(sprintf(
                'The migration class name "%s" is a reserved PHP keyword. Please choose a different class name.',
                $className,
            ));
        }

        $offset = 0;
        do {
            $timestamp = Util::getCurrentTimestamp($offset++);
        } while (! Util::isUniqueTimestamp($path, $timestamp));

        if ($className === null) {
            $className = 'V' . $timestamp;
            $fileName = '';
        } else {
            $className = (string) $className;
            if (! Util::isValidPhinxClassName($className)) {
                throw new InvalidArgumentException(sprintf(
                    'The migration class name "%s" is invalid. Please use CamelCase format.',
                    $className,
                ));
            }

            $fileName = Util::toSnakeCase($className);
        }
        $fileName = $timestamp . $fileName . '.php';

        if (! Util::isUniqueMigrationClassName($className, $path)) {
            throw new InvalidArgumentException(sprintf(
                'The migration class name "%s%s" already exists',
                $namespace ? $namespace . '\\' : '',
                $className,
            ));
        }

        $filePath = $path . DIRECTORY_SEPARATOR . $fileName;

        if (is_file($filePath)) {
            throw new InvalidArgumentException(sprintf('The file "%s" already exists', $filePath));
        }

        // Get the alternative template and static class options from the config, but only allow one of them.
        $defaultAltTemplate = $config->getTemplateFile();
        $defaultCreationClassName = $config->getTemplateClass();
        $defaultStyle = $config->getTemplateStyle();
        if ($defaultAltTemplate && $defaultCreationClassName) {
            throw new InvalidArgumentException('Cannot define template:class and template:file at the same time');
        }

        // Get the alternative template and static class options from the command line, but only allow one of them.
        /** @var null|string $altTemplate */
        $altTemplate = $this->input->getOption('template');
        /** @var null|string $creationClassName */
        $creationClassName = $this->input->getOption('class');
        /** @var null|string $style */
        $style = $this->input->getOption('style');

        if ($altTemplate && $creationClassName) {
            throw new InvalidArgumentException('Cannot use --template and --class at the same time');
        }

        if ($style && ! in_array($style, [Config::TEMPLATE_STYLE_CHANGE, Config::TEMPLATE_STYLE_UP_DOWN])) {
            throw new InvalidArgumentException('--style should be one of ' . Config::TEMPLATE_STYLE_CHANGE . ' or ' . Config::TEMPLATE_STYLE_UP_DOWN);
        }

        // If no commandline options then use the defaults.
        if (! $altTemplate && ! $creationClassName) {
            $altTemplate = $defaultAltTemplate;
            $creationClassName = $defaultCreationClassName;
        }

        // Verify the alternative template file's existence.
        if ($altTemplate && ! is_file($altTemplate)) {
            throw new InvalidArgumentException(sprintf('The alternative template file "%s" does not exist', $altTemplate));
        }

        // Verify that the template creation class (or the aliased class) exists and that it implements the required interface.
        $aliasedClassName = null;
        if ($creationClassName) {
            // Supplied class does not exist, is it aliased?
            if (! class_exists($creationClassName)) {
                $aliasedClassName = $config->getAlias($creationClassName);
                if ($aliasedClassName && ! class_exists($aliasedClassName)) {
                    throw new InvalidArgumentException(sprintf(
                        'The class "%s" via the alias "%s" does not exist',
                        $aliasedClassName,
                        $creationClassName,
                    ));
                }
                if (! $aliasedClassName) {
                    throw new InvalidArgumentException(sprintf('The class "%s" does not exist', $creationClassName));
                }
            }

            // Does the class implement the required interface?
            if (! $aliasedClassName && ! is_subclass_of($creationClassName, self::CREATION_INTERFACE)) {
                throw new InvalidArgumentException(sprintf(
                    'The class "%s" does not implement the required interface "%s"',
                    $creationClassName,
                    self::CREATION_INTERFACE,
                ));
            }
            if ($aliasedClassName && ! is_subclass_of($aliasedClassName, self::CREATION_INTERFACE)) {
                throw new InvalidArgumentException(sprintf(
                    'The class "%s" via the alias "%s" does not implement the required interface "%s"',
                    $aliasedClassName,
                    $creationClassName,
                    self::CREATION_INTERFACE,
                ));
            }
        }

        // Use the aliased class.
        $creationClassName = $aliasedClassName ?: $creationClassName;

        // Determine the appropriate mechanism to get the template
        if ($creationClassName) {
            // Get the template from the creation class
            $creationClass = new $creationClassName($this->input, $this->output);
            $contents = $creationClass->getMigrationTemplate();
        } else {
            // Load the alternative template if it is defined.
            $contents = file_get_contents($altTemplate ?: $this->getMigrationTemplateFilename($style ?: $defaultStyle));
        }

        // inject the class names appropriate to this migration
        $classes = [
            '$namespaceDefinition' => $namespace !== null ? (PHP_EOL . 'namespace ' . $namespace . ';' . PHP_EOL) : '',
            '$namespace' => (string) $namespace,
            '$useClassName' => $config->getMigrationBaseClassName(false),
            '$className' => $className,
            '$version' => Util::getVersionFromFileName($fileName),
            '$baseClassName' => $config->getMigrationBaseClassName(true),
        ];
        $contents = strtr((string) $contents, $classes);

        if (file_put_contents($filePath, $contents) === false) {
            throw new RuntimeException(sprintf('The file "%s" could not be written to', $path));
        }

        // Do we need to do the post creation call to the creation class?
        if (isset($creationClass)) {
            /* @var \Larmias\Database\Migration\Migration\CreationInterface $creationClass */
            $creationClass->postMigrationCreation($filePath, $className, $config->getMigrationBaseClassName());
        }

        $this->output->writeln('<info>using migration base class</info> ' . $classes['$useClassName'], $this->verbosityLevel);

        if (! empty($altTemplate)) {
            $this->output->writeln('<info>using alternative template</info> ' . $altTemplate, $this->verbosityLevel);
        } elseif (! empty($creationClassName)) {
            $this->output->writeln('<info>using template creation class</info> ' . $creationClassName, $this->verbosityLevel);
        } else {
            $this->output->writeln('<info>using default template</info>', $this->verbosityLevel);
        }

        $this->output->writeln('<info>created</info> ' . Util::relativePath($filePath), $this->verbosityLevel);
    }

    protected function getCreateMigrationDirectoryQuestion(): ConfirmationQuestion
    {
        return new ConfirmationQuestion('Create migrations directory? [y]/n ', true);
    }

    /**
     * @param string[] $paths
     */
    protected function getSelectMigrationPathQuestion(array $paths): ChoiceQuestion
    {
        return new ChoiceQuestion('Which migrations path would you like to use?', $paths, 0);
    }

    /**
     * Returns the migration path to create the migration in.
     *
     * @throws Exception
     */
    protected function getMigrationPath(): string
    {
        // First, try the non-interactive option:
        $path = $this->input->getOption('path');

        if (! empty($path)) {
            return (string) $path;
        }

        $paths = $this->config()->getMigrationPaths();

        // No paths? That's a problem.
        if (empty($paths)) {
            throw new Exception('No migration paths set in your migration configuration file.');
        }

        $paths = Util::globAll($paths);

        if (empty($paths)) {
            throw new Exception(
                'You probably used curly braces to define migration path in your migration configuration file, '
                . 'but no directories have been matched using this pattern. '
                . 'You need to create a migration directory manually.',
            );
        }

        // Only one path set, so select that:
        if (count($paths) === 1) {
            return (string) array_shift($paths);
        }

        /** @var QuestionHelper $helper */
        $helper = $this->getHelper('question');
        $question = $this->getSelectMigrationPathQuestion($paths);

        return (string) $helper->ask($this->input, $this->output, $question);
    }
}
