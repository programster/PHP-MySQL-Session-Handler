<?php

/*
 * Tests creating the handler and its table: the constructor rejects what it can't use, where the mistake is made, and
 * getCreateTableSql() makes a table that the handler works with, whatever its name.
 */

declare(strict_types=1);

use Programster\MySqlSessionHandler\Exceptions\ExceptionInvalidArgument;
use Programster\MySqlSessionHandler\MySqlSessionHandler;
use Programster\MySqlSessionHandler\Testing\SmokeTest;
use Programster\MySqlSessionHandler\Testing\TestDatabase;

/** @var SmokeTest $smoke */

$testBadNames = function () : void {
    $connection = TestDatabase::createConnection();

    $badNames = [
        'empty' => '',
        '65 characters' => str_repeat('a', 65),
        'ending with a space' => 'sessions ',
        'a null byte' => "sess\0ions",
        'invalid UTF-8' => "sessions\xC3",
    ];

    foreach ($badNames as $badName)
    {
        $createHandler = function () use ($connection, $badName) : void {
            new MySqlSessionHandler($connection, $badName);
        };

        $getSql = function () use ($badName) : void {
            MySqlSessionHandler::getCreateTableSql($badName);
        };

        SmokeTest::expectException(ExceptionInvalidArgument::class, $createHandler);
        SmokeTest::expectException(ExceptionInvalidArgument::class, $getSql);
    }
};

$smoke->run("construction: bad table names are rejected, by the constructor and getCreateTableSql()", $testBadNames);

$testRejectsBadTimeouts = function () : void {
    $connection = TestDatabase::createConnection();

    foreach ([0, -1, PHP_INT_MIN] as $badTimeout)
    {
        $createHandler = function () use ($connection, $badTimeout) : void {
            new MySqlSessionHandler($connection, 'sessions', $badTimeout);
        };

        SmokeTest::expectException(ExceptionInvalidArgument::class, $createHandler, "at least 1 second");
    }

    # The smallest allowed doesn't throw.
    new MySqlSessionHandler($connection, 'sessions', 1);
};

$smoke->run("construction: a lock timeout below 1 second is rejected", $testRejectsBadTimeouts);

$testTableNameEscaped = function () : void {
    $connection = TestDatabase::createConnection();
    $tableName = "test_odd`name; DROP TABLE x; -- é";
    TestDatabase::dropTable($connection, $tableName);
    $sql = MySqlSessionHandler::getCreateTableSql($tableName);

    assert(str_contains($sql, "CREATE TABLE `test_odd``name; DROP TABLE x; -- é` ("), "The name is escaped: {$sql}");
    $connection->query($sql);

    try
    {
        $sql = "SELECT 1 FROM information_schema.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ?";
        $result = $connection->execute_query($sql, [$tableName]);
        assert($result instanceof mysqli_result && $result->num_rows === 1, "The table has exactly the name given.");

        # The handler escapes it the same way, so it can use the table.
        $handler = new MySqlSessionHandler($connection, $tableName, 1);
        $id = bin2hex(random_bytes(16));
        $handler->read($id);
        $handler->write($id, 'kept');
        $handler->close();
        SmokeTest::assertSame('kept', $handler->read($id), "the data in the oddly named table");
        $handler->destroy($id);
        $handler->close();
    }
    finally
    {
        TestDatabase::dropTable($connection, $tableName);
    }
};

$smoke->run("construction: getCreateTableSql() and the handler escape the table name", $testTableNameEscaped);

$testLongestTableName = function () : void {
    $connection = TestDatabase::createConnection();
    $tableName = 'test_' . str_repeat('x', 59);
    TestDatabase::recreateTable($connection, $tableName);
    $handler = new MySqlSessionHandler($connection, $tableName, 1);
    $handler->read('abc');
    $handler->write('abc', 'data');
    $handler->close();
    TestDatabase::dropTable($connection, $tableName);
};

$smoke->run("construction: a 64 character table name is accepted", $testLongestTableName);

$testDefaultTableName = function () : void {
    assert(str_starts_with(MySqlSessionHandler::getCreateTableSql(), "CREATE TABLE `sessions` ("), "The default.");
};

$smoke->run("construction: the table is called sessions by default", $testDefaultTableName);

$testSchema = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');

    $sql = "SELECT `COLUMN_NAME`, `COLUMN_TYPE`, `IS_NULLABLE`, `COLLATION_NAME` FROM information_schema.`COLUMNS`"
        . " WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'test_sessions' ORDER BY `ORDINAL_POSITION`";

    $result = $connection->query($sql);
    assert($result instanceof mysqli_result);
    $columns = [];

    # The collation is NULL for the columns that aren't text.
    $toText = function (mixed $value) : string {
        return is_string($value) ? $value : '';
    };

    foreach ($result->fetch_all(MYSQLI_NUM) as $row)
    {
        $columns[] = implode(' ', array_map($toText, $row));
    }

    $expected = [
        "id varchar(256) NO ascii_bin",
        "data longblob NO ",
        "updated_at bigint(20) NO ",
    ];

    # MySQL 8 no longer shows a display width for integers, but MariaDB does.
    $columns = str_replace('bigint NO', 'bigint(20) NO', $columns);
    SmokeTest::assertSame($expected, $columns, "the table's columns");
};

$smoke->run("construction: the table has a case-sensitive ID, a BLOB for the data and an integer time", $testSchema);
