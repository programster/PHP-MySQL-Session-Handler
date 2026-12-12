<?php

/*
 * Waits up to 2 minutes for the test database (in the TEST_DB_ environment variables) to accept connections, as a
 * MySQL or MariaDB container takes a while to set itself up when it starts. Used by testing/test-functions.sh.
 * Exits with 0 once it can connect, or 1 if it couldn't in time.
 */

declare(strict_types=1);

require_once(__DIR__ . '/../vendor/autoload.php');

use Programster\MySqlSessionHandler\Testing\TestDatabase;


$isConnected = false;
$numAttempts = 0;
$lastError = '';

# The images only listen on the network once they've finished setting up the database, so a connection means it's ready.
while (!$isConnected && $numAttempts < 120)
{
    try
    {
        TestDatabase::createConnection()->close();
        $isConnected = true;
    }
    catch (mysqli_sql_exception $exception)
    {
        $lastError = $exception->getMessage();
        $numAttempts++;
        sleep(1);
    }
}

if (!$isConnected)
{
    echo "The test database didn't accept connections within 2 minutes: {$lastError}\n";
}

exit($isConnected ? 0 : 1);
