<?php

/*
 * Runs the smoke tests in testing/tests/, which call every public method of the package, and report any that
 * fail, throw an error, or raise a warning/deprecation. This is used by run-all-php-versions.sh and
 * run-all-database-versions.sh, which run it against a database in Docker, but it can also be run directly, with the
 * TEST_DB_ environment variables set (see docs/testing.md): php -d zend.assertions=1 testing/main.php
 * Exits with 0 if everything passed, or 1 if anything failed.
 */

require_once(__DIR__ . '/../vendor/autoload.php');

use Programster\MySqlSessionHandler\Testing\SmokeTest;
use Programster\MySqlSessionHandler\Testing\TestDatabase;


# The tests check things with assert(), which does nothing when zend.assertions is 0 or -1, so every test would pass
# without checking anything. It can be switched from 0 to 1 here, but -1 (the usual production setting) can only be
# changed in php.ini or on the command line.
if (ini_get('zend.assertions') !== '1' && @ini_set('zend.assertions', '1') === false)
{
    echo "zend.assertions must be 1 for the tests to check anything. Run: php -d zend.assertions=1 " . __FILE__ . "\n";
    exit(1);
}

ini_set('assert.exception', '1');

# The tests use sessions in the CLI, with the ID given by session_id() rather than a cookie, and run gc() themselves.
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
ini_set('session.gc_probability', '0');

# PHP 8.6 turns session.use_strict_mode on by default. The tests turn it on only to test it.
ini_set('session.use_strict_mode', '0');
$smoke = new SmokeTest();
$testFiles = glob(__DIR__ . '/tests/*Test.php');

if ($testFiles === false)
{
    echo "Couldn't list the test files in " . __DIR__ . "/tests.\n";
    exit(1);
}

sort($testFiles);

foreach ($testFiles as $testFile)
{
    require $testFile;
}

$failures = $smoke->getFailures();

# With MYSQL_SESSION_HANDLER_TEST_ONLY, a name that matches nothing would otherwise pass without checking anything.
$only = getenv("MYSQL_SESSION_HANDLER_TEST_ONLY");

if ($only !== false && $only !== "" && $smoke->getNumPassed() === 0 && count($failures) === 0)
{
    $failures[] = "MYSQL_SESSION_HANDLER_TEST_ONLY: no test's name contains \"{$only}\", so nothing was run.";
}

printf(
    "PHP %s, %s: %d passed, %d failed\n",
    PHP_VERSION,
    TestDatabase::describeServer(),
    $smoke->getNumPassed(),
    count($failures)
);

foreach ($failures as $failure)
{
    echo "  FAIL {$failure}\n";
}

exit(count($failures) === 0 ? 0 : 1);
