<?php

/*
 * Connects the tests to the test database, whose details come from the TEST_DB_ environment variables, which
 * run-all-php-versions.sh and run-all-database-versions.sh set, and sets up the tables the tests use.
 */

declare(strict_types=1);

namespace Programster\MySqlSessionHandler\Testing;

use Programster\MySqlSessionHandler\MySqlSessionHandler;


final class TestDatabase
{
    /**
     * Create a new connection to the test database. Each test makes its own, as MySQL's locks belong to a
     * connection, so two connections act as two requests.
     *
     * @return \mysqli
     *
     * @throws \RuntimeException - if a setting is missing, or the database's name doesn't end in "_test".
     */
    public static function createConnection() : \mysqli
    {
        $databaseName = self::getSetting('NAME');

        # The tests drop and create tables, so they refuse to run against a database that isn't clearly for testing.
        if (!str_ends_with($databaseName, '_test'))
        {
            throw new \RuntimeException("TEST_DB_NAME must end in \"_test\", so the tests never touch a live one.");
        }

        return new \mysqli(
            self::getSetting('HOST'),
            self::getSetting('USER'),
            self::getSetting('PASSWORD'),
            $databaseName,
            (int)self::getSetting('PORT', '3306')
        );
    }


    /**
     * Drop the table if it exists, and create it again with getCreateTableSql(), so each test starts with it empty.
     * @param \mysqli $connection - the connection to create it on.
     * @param string $tableName - the table's name.
     * @return void
     */
    public static function recreateTable(\mysqli $connection, string $tableName) : void
    {
        self::dropTable($connection, $tableName);
        $connection->query(MySqlSessionHandler::getCreateTableSql($tableName));
    }


    /**
     * Drop a table, if it exists.
     * @param \mysqli $connection - the connection to drop it on.
     * @param string $tableName - the table's name.
     * @return void
     */
    public static function dropTable(\mysqli $connection, string $tableName) : void
    {
        $connection->query("DROP TABLE IF EXISTS `" . str_replace('`', '``', $tableName) . "`");
    }


    /**
     * Insert a session's row directly, e.g. one last used long ago.
     * @param \mysqli $connection - the connection to insert it on.
     * @param string $tableName - the table's name, which must not need escaping.
     * @param string $id - the session's ID.
     * @param string $data - its data.
     * @param int $updatedAt - when it was last used, as a Unix timestamp.
     * @return void
     */
    public static function insertRow(
        \mysqli $connection,
        string $tableName,
        string $id,
        string $data,
        int $updatedAt
    ) : void
    {
        $sql = "INSERT INTO `{$tableName}` (`id`, `data`, `updated_at`) VALUES (?, ?, ?)";
        $connection->execute_query($sql, [$id, $data, $updatedAt]);
    }


    /**
     * Fetch every row of a sessions table, keyed by ID, to check what the handler saved.
     * @param \mysqli $connection - the connection to read it on.
     * @param string $tableName - the table's name, which must not need escaping.
     * @return array<string, array{data: string, updated_at: int}>
     */
    public static function fetchRows(\mysqli $connection, string $tableName) : array
    {
        $result = $connection->execute_query("SELECT `id`, `data`, `updated_at` FROM `{$tableName}`");
        $rows = [];

        if (!($result instanceof \mysqli_result))
        {
            throw new \RuntimeException("Couldn't read the {$tableName} table.");
        }

        # A prepared statement gives each column as its own type.
        foreach ($result->fetch_all(MYSQLI_NUM) as [$id, $data, $updatedAt])
        {
            if (!is_string($id) || !is_string($data) || !is_int($updatedAt))
            {
                throw new \RuntimeException("The {$tableName} table has a row with the wrong types.");
            }

            $rows[$id] = ['data' => $data, 'updated_at' => $updatedAt];
        }

        return $rows;
    }


    /**
     * Check another request (a handler on a connection of its own) can have a session straight away, with the lock
     * timeout's 1 second, so nothing holds its lock.
     *
     * @param string $tableName - the sessions table.
     *
     * @param string $id - the session's ID.
     *
     * @return void
     *
     * @throws \Programster\MySqlSessionHandler\Exceptions\ExceptionLockTimeout - if the session is locked.
     */
    public static function assertUnlocked(string $tableName, string $id) : void
    {
        $connection = self::createConnection();
        $otherRequest = new MySqlSessionHandler($connection, $tableName, 1);
        $otherRequest->read($id);
        $otherRequest->close();
        $connection->close();
    }


    /**
     * Describe the database server, e.g. "MySQL 8.4.7" or "MariaDB 11.4.5", for the results.
     * @return string
     */
    public static function describeServer() : string
    {
        $connection = self::createConnection();
        $version = $connection->server_info;
        $connection->close();

        if (stripos($version, 'mariadb') !== false)
        {
            $description = "MariaDB " . explode('-', $version)[0];
        }
        else
        {
            $description = "MySQL {$version}";
        }

        return $description;
    }


    /**
     * Put the test database's details in DB_HOST, DB_PORT, DB_USER, DB_PASSWORD and DB_NAME, which the
     * documentation's examples connect with, as a project might, so they can run against it.
     *
     * @return void
     */
    public static function exportForExamples() : void
    {
        # Check it's a test database first.
        self::createConnection()->close();

        foreach (['HOST', 'PORT', 'USER', 'PASSWORD', 'NAME'] as $name)
        {
            putenv("DB_{$name}=" . self::getSetting($name, $name === 'PORT' ? '3306' : null));
        }
    }


    /**
     * Get one of the TEST_DB_ settings.
     *
     * @param string $name - the setting's name, after "TEST_DB_", e.g. "HOST".
     *
     * @param string|null $default - the value to use if it isn't set, or null if it must be set.
     *
     * @return string
     *
     * @throws \RuntimeException - if it isn't set, and has no default.
     */
    private static function getSetting(string $name, ?string $default = null) : string
    {
        $value = getenv("TEST_DB_{$name}");

        if ($value !== false && $value !== '')
        {
            $setting = $value;
        }
        elseif ($default !== null)
        {
            $setting = $default;
        }
        else
        {
            throw new \RuntimeException(
                "TEST_DB_{$name} isn't set. Run the tests with testing/run-all-php-versions.sh, which sets it."
            );
        }

        return $setting;
    }
}
