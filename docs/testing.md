# Testing

The package is tested with smoke tests (in `testing/`), rather than PHPUnit, so there's no test framework to install
or keep working on every version of PHP. They call every public method, both directly and through PHP's own session
functions (`session_start()`, `session_regenerate_id()` and so on), and check that every way of misusing one is
rejected. A test fails if it throws, fails an `assert()`, or raises any warning, notice or deprecation.

The tests need a real database server, which the scripts below start in Docker, on an internal Docker network of their
own, which connects only the test containers to it, with no way out to anywhere else. Its password is made up for each
run, and given to the containers in files only you can read, never on a command line.

## Running them on every supported version of PHP
This lints every file and runs the tests on PHP 8.2, 8.3, 8.4, 8.5 and 8.6, each in its own Docker container, against
MySQL 8.4, then runs PHPStan once, on the lowest version.

```bash
composer install
testing/run-all-php-versions.sh
```

- To test only some versions, pass them, e.g. `testing/run-all-php-versions.sh 8.2 8.6`.
- To rebuild the Docker images first, e.g. to pick up the latest patch releases, pass `--rebuild`.

## Running them on every supported version of MySQL and MariaDB
This runs the tests on PHP 8.2 against MySQL 8.4, 9.7 and 26.10, and MariaDB 10.11, 11.4, 11.8 and 12.3, each in its
own Docker container. The list is kept in `testing/database-versions.sh`.

```bash
composer install
testing/run-all-database-versions.sh
```

- To test only some versions, pass their Docker images, e.g. `testing/run-all-database-versions.sh mariadb:11.8`.

The GitHub workflow runs both scripts, so a pass here means a pass there. It also writes the results as annotations
(with `testing/github-annotations.sh`), which can be read on the workflow's page without logging in to GitHub.

## Running them on your own PHP
Point the tests at a MySQL or MariaDB database with the `TEST_DB_HOST`, `TEST_DB_PORT` (3306 by default),
`TEST_DB_USER`, `TEST_DB_PASSWORD` and `TEST_DB_NAME` environment variables, and run:

```bash
php -d zend.assertions=1 testing/main.php
```

The tests drop and create tables, so they refuse to run unless the database's name ends in `_test`. `zend.assertions`
must be 1, or the `assert()` checks would silently do nothing, so the tests refuse to run without it. To run only the
tests whose name contains some text, set `MYSQL_SESSION_HANDLER_TEST_ONLY`, e.g.
`MYSQL_SESSION_HANDLER_TEST_ONLY=locking php -d zend.assertions=1 testing/main.php`.

## PHPStan
```bash
vendor/bin/phpstan
```

It runs at the highest level, 10, set in `phpstan.neon.dist`. The only errors it ignores are two in the test runner,
whose one-line accessor can't say its array holds strings.

## The documentation's examples
`testing/tests/DocsTest.php` runs the PHP examples in the README and every page in `docs/`, so the documentation can't
drift from what the code does. Each document's examples run in order, as one script, in a separate PHP process, with a
`use` statement for every class in the package added. See `testing/DocsExampleRunner.php`. The examples connect with
the `DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASSWORD` and `DB_NAME` environment variables, as a project might, which the
test sets to the test database's details.

- An example whose first line is `// Throws SomeException` must throw that exception.
- An example whose first line starts `// Assuming`, e.g. `// Assuming a connection of its own, in $sessionConnection.`,
  is left out, as it needs something the tests don't have, which the comment tells the reader.

## Adding a test
Each part of the package has a file of tests in `testing/tests/`, e.g. `LockingTest.php`. A test is a named callback,
which `$smoke` runs. `TestDatabase` connects to the test database, and sets up the tables:

```php
use Programster\MySqlSessionHandler\Testing\SmokeTest;
use Programster\MySqlSessionHandler\Testing\TestDatabase;

$testRoundTrip = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');
    $handler = new MySqlSessionHandler($connection, 'test_sessions', 1);

    $handler->read('someSessionId');
    $handler->write('someSessionId', 'some data');
    $handler->close();
    SmokeTest::assertSame('some data', $handler->read('someSessionId'), "the data read back");
    $handler->close();
    TestDatabase::dropTable($connection, 'test_sessions');
};

$smoke->run("a session's data can be read back", $testRoundTrip);
```
