<?php

/*
 * Runs the examples in the README and every page in docs/, so the documentation can't drift from what the code does.
 * These are run by testing/main.php, which provides $smoke. See DocsExampleRunner for how a document's examples run.
 *
 * The examples connect to the database with the DB_HOST, DB_PORT, DB_USER, DB_PASSWORD and DB_NAME environment
 * variables, as a project might, so they're set to the test database's details, and each document starts without the
 * sessions table, as its examples create it.
 */

declare(strict_types=1);

use Programster\MySqlSessionHandler\Testing\DocsExampleRunner;
use Programster\MySqlSessionHandler\Testing\TestDatabase;

/** @var \Programster\MySqlSessionHandler\Testing\SmokeTest $smoke */

$repositoryDirectory = dirname(__DIR__, 2);
$docsRunner = new DocsExampleRunner($repositoryDirectory);
$documents = array_merge([$repositoryDirectory . '/README.md'], glob($repositoryDirectory . '/docs/*.md') ?: []);
TestDatabase::exportForExamples();

foreach ($documents as $document)
{
    if ($docsRunner->countExamples($document) > 0)
    {
        $runExamples = function () use ($docsRunner, $document): void {
            $connection = TestDatabase::createConnection();
            TestDatabase::dropTable($connection, 'sessions');
            $docsRunner->run($document);
            TestDatabase::dropTable($connection, 'sessions');
            $connection->close();
        };

        $smoke->run("docs: the examples in " . basename(dirname($document)) . "/" . basename($document), $runExamples);
    }
}
