<?php

/*
 * Turns a document's examples into a script and runs it, so the docs can't drift from what the code does:
 *
 * - its php code blocks run in order, as one script, in a separate PHP process (so each document can declare its own
 *   classes), with a use statement added for every class in the package. Each block's own use statements are moved to
 *   the top of the script, once each, so every block can have the ones it needs, for readers who copy just that one.
 *
 * - a php block whose first line is "// Throws SomeException" must throw that exception (which can be given by its
 *   short name, for the package's own exceptions).
 *
 * - a php block whose first line starts "// Assuming" (e.g. "// Assuming you have a Slim 4 app, in $app.") is left
 *   out, as it needs something the tests don't have, which the comment tells the reader. Each should be followed by a
 *   block that does the same thing in a way that runs.
 *
 * - $smoke is a SmokeTest, as in a test file, for the examples of writing a test. If any of its tests fail, so does
 *   the document.
 */

namespace Programster\MySqlSessionHandler\Testing;


final readonly class DocsExampleRunner
{
    private string $m_repositoryDirectory;


    /**
     * @param string $repositoryDirectory - the package's root folder, which holds vendor/autoload.php.
     */
    public function __construct(string $repositoryDirectory)
    {
        $this->m_repositoryDirectory = $repositoryDirectory;
    }


    /**
     * Count the php code blocks in a document, so a test can tell whether there's anything to run.
     * @param string $documentPath - the Markdown file.
     * @return int
     */
    public function countExamples(string $documentPath): int
    {
        return count($this->getPhpBlocks($documentPath));
    }


    /**
     * Run a document's examples, and throw if they fail.
     * @param string $documentPath - the Markdown file.
     * @return void
     * @throws \Exception - if the script fails, with its output.
     */
    public function run(string $documentPath): void
    {
        $script = $this->buildScript($this->getPhpBlocks($documentPath));
        $scriptPath = tempnam(sys_get_temp_dir(), 'mysql-session-handler-docs-');

        if ($scriptPath === false)
        {
            throw new \Exception("Couldn't create a temporary file for the examples in {$documentPath}.");
        }

        file_put_contents($scriptPath, $script);
        $command = escapeshellarg(PHP_BINARY) . ' -d zend.assertions=1 -d assert.exception=1 '
            . escapeshellarg($scriptPath) . ' 2>&1';

        exec($command, $outputLines, $exitCode);
        unlink($scriptPath);

        if ($exitCode !== 0)
        {
            $output = implode("\n", array_slice($outputLines, -20));
            $name = basename($documentPath);
            throw new \Exception("The examples in {$name} failed (exit code {$exitCode}):\n{$output}");
        }
    }


    /**
     * Get the contents of a document's php code blocks that are run (not starting "// Assuming"), in order.
     * @param string $documentPath - the Markdown file.
     * @return list<string>
     * @throws \Exception - if the document can't be read.
     */
    private function getPhpBlocks(string $documentPath): array
    {
        $markdown = file_get_contents($documentPath);

        if ($markdown === false)
        {
            throw new \Exception("Couldn't read {$documentPath}.");
        }

        preg_match_all('/^```php\n(.*?)^```/ms', $markdown, $matches);

        $isRun = function (string $block) : bool {
            return (preg_match('#^\s*// Assuming #', $block) !== 1);
        };

        return array_values(array_filter($matches[1], $isRun));
    }


    /**
     * Build the script for a document's examples.
     * @param list<string> $blocks - the php code blocks.
     * @return string
     */
    private function buildScript(array $blocks): string
    {
        $packageUses = $this->getPackageUseStatements();
        $blockUses = [];

        foreach ($blocks as $block)
        {
            preg_match_all('/^use [^;]+;$/m', $block, $matches);
            $blockUses = array_merge($blockUses, $matches[0]);
        }

        $uses = array_values(array_unique(array_merge($packageUses, $blockUses)));
        $script = "<?php\n\nrequire_once(" . var_export($this->m_repositoryDirectory . '/vendor/autoload.php', true)
            . ");\n\n" . implode("\n", $uses) . "\n\n"
            . "\$smoke = new \\Programster\\MySqlSessionHandler\\Testing\\SmokeTest();\n\n";

        foreach ($blocks as $block)
        {
            $script .= $this->prepareBlock($block, $uses) . "\n\n";
        }

        $script .= "if (count(\$smoke->getFailures()) > 0)\n{\n"
            . "    fwrite(STDERR, implode(\"\\n\", \$smoke->getFailures()) . \"\\n\");\n    exit(1);\n}\n";

        return $script;
    }


    /**
     * Prepare one block to go in the script: remove what the script already has (the opening tag, the autoloader and
     * the use statements), and if it should throw, check that it does.
     * @param string $block - the block's code.
     * @param list<string> $uses - the use statements the script already has.
     * @return string
     */
    private function prepareBlock(string $block, array $uses): string
    {
        $keptLines = [];

        foreach (explode("\n", $block) as $line)
        {
            $isOpeningTag = (trim($line) === '<?php');
            $isAutoloader = str_contains($line, 'vendor/autoload.php');
            $isUse = (str_starts_with($line, 'use ') && in_array(trim($line), $uses, true));

            if (!$isOpeningTag && !$isAutoloader && !$isUse)
            {
                $keptLines[] = $line;
            }
        }

        $code = implode("\n", $keptLines);

        if (preg_match('#^\s*// Throws (\S+)#', $code, $matches) === 1)
        {
            $exception = var_export($matches[1], true);

            $code = "\$threw = false;\ntry\n{\n{$code}\n}\ncatch (\\Throwable \$e)\n{\n"
                . "    \$expected = class_exists({$exception}) ? {$exception} "
                . ": 'Programster\\\\MySqlSessionHandler\\\\Exceptions\\\\' . {$exception};\n"
                . "    if (!(\$e instanceof \$expected)) { throw \$e; }\n"
                . "    \$threw = true;\n}\n"
                . "if (!\$threw) { throw new \\Exception('Expected ' . {$exception} . ' to be thrown.'); }";
        }

        return $code;
    }


    /**
     * Get a use statement for every class, interface, trait and enum in the package's src/ folder, apart from the
     * internal ones.
     * @return list<string>
     */
    private function getPackageUseStatements(): array
    {
        $directory = new \RecursiveDirectoryIterator($this->m_repositoryDirectory . '/src');
        $uses = [];

        foreach (new \RecursiveIteratorIterator($directory) as $file)
        {
            if (!($file instanceof \SplFileInfo))
            {
                throw new \Exception("Couldn't list the package's classes in its src/ folder.");
            }

            $relativePath = substr($file->getPathname(), strlen($this->m_repositoryDirectory . '/src/'));
            $isPhp = str_ends_with($relativePath, '.php');
            $isInternal = str_starts_with($relativePath, 'Internal/');

            if ($isPhp && !$isInternal)
            {
                $className = str_replace('/', '\\', substr($relativePath, 0, -strlen('.php')));
                $uses[] = "use Programster\\MySqlSessionHandler\\{$className};";
            }
        }

        sort($uses);
        return $uses;
    }
}
