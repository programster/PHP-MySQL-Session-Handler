<?php

/*
 * Tests each of the handler's methods directly, as PHP would call them, checking what ends up in the table.
 */

declare(strict_types=1);

use Programster\MySqlSessionHandler\Exceptions\ExceptionInvalidArgument;
use Programster\MySqlSessionHandler\Exceptions\ExceptionStorage;
use Programster\MySqlSessionHandler\MySqlSessionHandler;
use Programster\MySqlSessionHandler\Testing\SmokeTest;
use Programster\MySqlSessionHandler\Testing\TestDatabase;

/** @var SmokeTest $smoke */

$testOpenAndClose = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');
    $handler = new MySqlSessionHandler($connection, 'test_sessions', 1);

    SmokeTest::assertSame(true, $handler->open('', 'PHPSESSID'), "open()");
    SmokeTest::assertSame(true, $handler->close(), "close() without a lock");
    $handler->read('abc');
    SmokeTest::assertSame(true, $handler->close(), "close() with a lock");

    # The connection is still open and usable.
    $result = $connection->execute_query("SELECT 1 AS `one`");
    assert($result instanceof mysqli_result);
    SmokeTest::assertSame([['one' => 1]], $result->fetch_all(MYSQLI_ASSOC), "a query after close()");
};

$smoke->run("handler: open() and close() succeed, and close() leaves the connection usable", $testOpenAndClose);

$testWriteAndRead = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');
    $handler = new MySqlSessionHandler($connection, 'test_sessions', 1);
    $id = bin2hex(random_bytes(16));

    SmokeTest::assertSame('', $handler->read($id), "a session that doesn't exist yet");
    $before = time();
    SmokeTest::assertSame(true, $handler->write($id, 'first'), "write()");
    SmokeTest::assertSame(true, $handler->write($id, 'second'), "write() again, over the first");
    $handler->close();

    $rows = TestDatabase::fetchRows($connection, 'test_sessions');
    SmokeTest::assertSame([$id], array_keys($rows), "the IDs saved");
    SmokeTest::assertSame('second', $rows[$id]['data'], "the data saved");
    assert($rows[$id]['updated_at'] >= $before && $rows[$id]['updated_at'] <= time(), "updated_at is now, in UTC.");
    SmokeTest::assertSame('second', $handler->read($id), "the data read back");
    $handler->close();
};

$smoke->run("handler: write() creates the session, then replaces its data, and read() returns it", $testWriteAndRead);

$testAwkwardData = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');
    $handler = new MySqlSessionHandler($connection, 'test_sessions', 1);
    $id = bin2hex(random_bytes(16));
    $data = "it's \"quoted\", back\\slashed\\\\, null\0byte, '); DROP TABLE test_sessions; -- " . random_bytes(256);

    $handler->read($id);
    $handler->write($id, $data);
    $handler->close();
    SmokeTest::assertSame(bin2hex($data), bin2hex($handler->read($id)), "the data read back");
    $handler->close();
    $savedData = TestDatabase::fetchRows($connection, 'test_sessions')[$id]['data'];
    SmokeTest::assertSame(bin2hex($data), bin2hex($savedData), "the data in the table");
};

$smoke->run("handler: data with quotes, backslashes, null bytes and any other bytes survives", $testAwkwardData);

$testMultiByteCharacterSet = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');

    # Setting the character set with a query, rather than set_charset(), leaves mysqli escaping as if it were the old
    # one, so with GBK, the byte 0xBF before an escaped quote makes one character with the backslash, freeing the
    # quote. The data mustn't be able to use that to end its string early.
    $connection->query("SET NAMES gbk");
    $handler = new MySqlSessionHandler($connection, 'test_sessions', 1);
    $id = bin2hex(random_bytes(16));
    $data = "\xbf', `updated_at` = 0; -- \xbf\\' \xbf\0";

    $handler->read($id);
    $handler->write($id, $data);
    $handler->close();
    $rows = TestDatabase::fetchRows($connection, 'test_sessions');
    SmokeTest::assertSame([$id], array_keys($rows), "the IDs saved");
    SmokeTest::assertSame(bin2hex($data), bin2hex($rows[$id]['data']), "the data in the table");
    SmokeTest::assertSame(true, $rows[$id]['updated_at'] > 0, "whether updated_at was left alone");
};

$smoke->run("handler: data can't escape its string, even with a GBK connection", $testMultiByteCharacterSet);

$testCaseSensitiveIds = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');
    $handler = new MySqlSessionHandler($connection, 'test_sessions', 1);

    $handler->read('abcdef');
    $handler->write('abcdef', 'lower');
    $handler->close();
    $handler->read('ABCDEF');
    SmokeTest::assertSame('', $handler->read('ABCDEF'), "an ID differing only in case, before it's written");
    $handler->write('ABCDEF', 'upper');
    $handler->close();

    SmokeTest::assertSame('lower', $handler->read('abcdef'), "the lower case session");
    $handler->close();
    SmokeTest::assertSame('upper', $handler->read('ABCDEF'), "the upper case session");
    $handler->close();
    SmokeTest::assertSame(2, count(TestDatabase::fetchRows($connection, 'test_sessions')), "the number of rows");
};

$smoke->run("handler: IDs that differ only in case are separate sessions", $testCaseSensitiveIds);

$testExpiredSession = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');
    $handler = new MySqlSessionHandler($connection, 'test_sessions', 1);
    ini_set('session.gc_maxlifetime', '100');
    TestDatabase::insertRow($connection, 'test_sessions', 'expired', 'old data', time() - 101);
    TestDatabase::insertRow($connection, 'test_sessions', 'live', 'new data', time() - 50);

    SmokeTest::assertSame('', $handler->read('expired'), "an expired session's data");
    $handler->close();
    SmokeTest::assertSame('new data', $handler->read('live'), "a live session's data");
    $handler->close();
    SmokeTest::assertSame(false, $handler->validateId('expired'), "validateId() of an expired session");
    SmokeTest::assertSame(true, $handler->validateId('live'), "validateId() of a live session");
    SmokeTest::assertSame(false, $handler->validateId('missing'), "validateId() of a session that doesn't exist");
    SmokeTest::assertSame(false, $handler->validateId('LIVE'), "validateId() of a live session's ID in upper case");
    SmokeTest::assertSame(false, $handler->validateId("live' OR '1'='1"), "validateId() of an ID PHP couldn't make");
    SmokeTest::assertSame(false, $handler->validateId(''), "validateId() of an empty ID");
    ini_restore('session.gc_maxlifetime');
};

$smoke->run("handler: an expired session reads as empty and fails validateId(), before gc()", $testExpiredSession);

$testGc = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');
    $handler = new MySqlSessionHandler($connection, 'test_sessions', 1);
    TestDatabase::insertRow($connection, 'test_sessions', 'old1', 'a', time() - 1000);
    TestDatabase::insertRow($connection, 'test_sessions', 'old2', 'b', time() - 101);
    TestDatabase::insertRow($connection, 'test_sessions', 'recent', 'c', time() - 50);
    TestDatabase::insertRow($connection, 'test_sessions', 'now', 'd', time());

    SmokeTest::assertSame(2, $handler->gc(100), "the number of sessions gc() deleted");
    $remaining = array_keys(TestDatabase::fetchRows($connection, 'test_sessions'));
    sort($remaining);
    SmokeTest::assertSame(['now', 'recent'], $remaining, "the sessions left");
    SmokeTest::assertSame(0, $handler->gc(100), "the number deleted when there are none to delete");
};

$smoke->run("handler: gc() deletes only the expired sessions, and returns how many", $testGc);

$testDestroy = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');
    $handler = new MySqlSessionHandler($connection, 'test_sessions', 1);
    TestDatabase::insertRow($connection, 'test_sessions', 'doomed', 'a', time());
    TestDatabase::insertRow($connection, 'test_sessions', 'kept', 'b', time());

    $handler->read('doomed');
    SmokeTest::assertSame(true, $handler->destroy('doomed'), "destroy()");
    $handler->close();
    $remaining = array_keys(TestDatabase::fetchRows($connection, 'test_sessions'));
    SmokeTest::assertSame(['kept'], $remaining, "the sessions left");
    SmokeTest::assertSame(true, $handler->destroy('never-existed'), "destroy() of a session that doesn't exist");
};

$smoke->run("handler: destroy() deletes only its session", $testDestroy);

$testUpdateTimestamp = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');
    $handler = new MySqlSessionHandler($connection, 'test_sessions', 1);
    TestDatabase::insertRow($connection, 'test_sessions', 'touched', 'original', time() - 60);
    TestDatabase::insertRow($connection, 'test_sessions', 'untouched', 'other', time() - 60);
    $before = time();

    $handler->read('touched');
    # It's only given the data in case the row has gone, so it isn't written over a row that's there.
    SmokeTest::assertSame(true, $handler->updateTimestamp('touched', 'not written'), "updateTimestamp()");
    $handler->close();
    $rows = TestDatabase::fetchRows($connection, 'test_sessions');
    SmokeTest::assertSame('original', $rows['touched']['data'], "the data, which isn't written");
    assert($rows['touched']['updated_at'] >= $before, "updated_at is now.");
    assert($rows['untouched']['updated_at'] < $before, "the other session's updated_at is unchanged.");

    # A session that isn't in the table yet (e.g. a new, empty one) is written, so it isn't lost.
    $handler->read('new');
    $handler->updateTimestamp('new', 'new data');
    $handler->close();
    $newData = TestDatabase::fetchRows($connection, 'test_sessions')['new']['data'];
    SmokeTest::assertSame('new data', $newData, "a new session's data");
};

$smoke->run("handler: updateTimestamp() changes only updated_at, or writes a missing session", $testUpdateTimestamp);

$testUpdateTimestampExpired = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');
    $handler = new MySqlSessionHandler($connection, 'test_sessions', 1);
    ini_set('session.gc_maxlifetime', '100');
    TestDatabase::insertRow($connection, 'test_sessions', 'expired', 'old data', time() - 101);

    # PHP read an empty session, so with nothing changed, a lazy write gives updateTimestamp() the empty data.
    SmokeTest::assertSame('', $handler->read('expired'), "the expired session's data");
    $handler->updateTimestamp('expired', '');
    $handler->close();
    SmokeTest::assertSame('', $handler->read('expired'), "the data after updateTimestamp()");
    $handler->close();
    $rowData = TestDatabase::fetchRows($connection, 'test_sessions')['expired']['data'];
    SmokeTest::assertSame('', $rowData, "the row's data");
    ini_restore('session.gc_maxlifetime');
};

$smoke->run("handler: updateTimestamp() never brings an expired session's data back", $testUpdateTimestampExpired);

$testBadIds = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');
    $handler = new MySqlSessionHandler($connection, 'test_sessions', 1);
    $badIds = ['', str_repeat('a', 257), "abc' OR '1'='1", "abc\0def", 'abc def', 'abç'];
    $methods = ['read', 'write', 'destroy', 'updateTimestamp'];

    foreach ($badIds as $badId)
    {
        foreach ($methods as $method)
        {
            $call = function () use ($handler, $method, $badId) : void {
                match ($method) {
                    'read' => $handler->read($badId),
                    'write' => $handler->write($badId, 'data'),
                    'destroy' => $handler->destroy($badId),
                    'updateTimestamp' => $handler->updateTimestamp($badId, 'data'),
                };
            };

            SmokeTest::expectException(ExceptionInvalidArgument::class, $call);

            try
            {
                $call();
            }
            catch (ExceptionInvalidArgument $exception)
            {
                $hasId = ($badId !== '' && str_contains($exception->getMessage(), $badId));
                assert(!$hasId, "The {$method}() exception's message doesn't hold the ID.");
            }
        }
    }

    # The longest ID PHP can make is accepted.
    $longestId = str_repeat('a', 256);
    $handler->read($longestId);
    $handler->write($longestId, 'data');
    $handler->close();
    SmokeTest::assertSame('data', $handler->read($longestId), "the longest ID's data");
    $handler->close();
};

$smoke->run("handler: IDs PHP couldn't have made are rejected, without being put in the message", $testBadIds);

$testStorageErrors = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::dropTable($connection, 'test_missing_table');
    $handler = new MySqlSessionHandler($connection, 'test_missing_table', 1);
    $id = 'secretSessionId123';
    $data = 'secret data';
    $previousReportMode = (new mysqli_driver())->report_mode;
    $methods = ['read', 'write', 'destroy', 'gc', 'validateId', 'updateTimestamp'];

    # Whether mysqli throws (PHP's default since 8.1) or returns false, the handler throws.
    foreach ([MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT, MYSQLI_REPORT_OFF] as $reportMode)
    {
        mysqli_report($reportMode);

        foreach ($methods as $method)
        {
            $threw = false;

            try
            {
                match ($method) {
                    'read' => $handler->read($id),
                    'write' => $handler->write($id, $data),
                    'destroy' => $handler->destroy($id),
                    'gc' => $handler->gc(100),
                    'validateId' => $handler->validateId($id),
                    'updateTimestamp' => $handler->updateTimestamp($id, $data),
                };
            }
            catch (ExceptionStorage $exception)
            {
                $threw = true;
                $message = $exception->getMessage();
                assert(!str_contains($message, $id), "The {$method}() message doesn't hold the ID: {$message}");
                assert(!str_contains($message, $data), "The {$method}() message doesn't hold the data: {$message}");
                $isMySqls = ($exception->getPrevious() instanceof mysqli_sql_exception);
                $isWrapped = ($reportMode === MYSQLI_REPORT_OFF || $isMySqls);
                assert($isWrapped, "The {$method}() exception has MySQL's as its previous.");
            }

            assert($threw, "{$method}() threw an ExceptionStorage, with report mode {$reportMode}.");
        }

        $handler->close();
    }

    mysqli_report($previousReportMode);
};

$smoke->run("handler: database errors throw ExceptionStorage, without the session's ID or data", $testStorageErrors);

$testCreateSid = function () : void {
    $handler = new MySqlSessionHandler(TestDatabase::createConnection(), 'test_sessions', 1);
    $first = $handler->create_sid();
    $second = $handler->create_sid();

    assert(preg_match('/\A[0-9a-f]{32}\z/', $first) === 1, "The ID is 128 random bits, in hexadecimal: {$first}");
    assert($first !== $second, "Each ID is new.");
};

$smoke->run("handler: create_sid() makes a new random ID each time", $testCreateSid);
