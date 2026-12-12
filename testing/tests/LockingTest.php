<?php

/*
 * Tests that a session is locked from read() until close(), as each request has its own connection, and that nothing
 * leaves a lock held.
 */

declare(strict_types=1);

use Programster\MySqlSessionHandler\Exceptions\ExceptionLockTimeout;
use Programster\MySqlSessionHandler\MySqlSessionHandler;
use Programster\MySqlSessionHandler\Testing\SmokeTest;
use Programster\MySqlSessionHandler\Testing\TestDatabase;

/** @var SmokeTest $smoke */

$testLocked = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');
    $firstRequest = new MySqlSessionHandler($connection, 'test_sessions', 1);
    $secondRequest = new MySqlSessionHandler(TestDatabase::createConnection(), 'test_sessions', 1);
    $id = 'lockedSession123';

    $firstRequest->read($id);

    $readWhileLocked = function () use ($secondRequest, $id) : void {
        $secondRequest->read($id);
    };

    $startedAt = microtime(true);
    SmokeTest::expectException(ExceptionLockTimeout::class, $readWhileLocked);
    assert(microtime(true) - $startedAt >= 0.9, "It waited for the lock timeout, of 1 second.");

    # Another session isn't locked by it.
    TestDatabase::assertUnlocked('test_sessions', 'otherSession123');

    $firstRequest->write($id, 'from the first request');
    $firstRequest->close();
    SmokeTest::assertSame('from the first request', $secondRequest->read($id), "the data, once the lock is free");
    $secondRequest->close();
    TestDatabase::assertUnlocked('test_sessions', $id);
};

$smoke->run("locking: a session is locked from read() until close()", $testLocked);

$testLockTimeoutMessage = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');
    $firstRequest = new MySqlSessionHandler($connection, 'test_sessions', 1);
    $secondRequest = new MySqlSessionHandler(TestDatabase::createConnection(), 'test_sessions', 1);
    $id = 'secretSessionId456';
    $firstRequest->read($id);

    try
    {
        $secondRequest->read($id);
        throw new Exception("The second read() should have timed out.");
    }
    catch (ExceptionLockTimeout $exception)
    {
        assert(!str_contains($exception->getMessage(), $id), "The message doesn't hold the ID.");
    }

    $firstRequest->close();
};

$smoke->run("locking: the lock timeout's message doesn't hold the session's ID", $testLockTimeoutMessage);

$testDestroyReleases = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');
    $handler = new MySqlSessionHandler($connection, 'test_sessions', 1);
    $id = 'destroyedSession123';

    $handler->read($id);
    $handler->write($id, 'data');
    $handler->destroy($id);
    $handler->close();
    TestDatabase::assertUnlocked('test_sessions', $id);
};

$smoke->run("locking: destroy() then close() leaves no lock held", $testDestroyReleases);

$testOneLockPerHandler = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');
    $handler = new MySqlSessionHandler($connection, 'test_sessions', 1);

    # Reading the same session twice takes its lock once, so one close() releases it.
    $handler->read('sameSession');
    $handler->read('sameSession');
    $handler->close();
    TestDatabase::assertUnlocked('test_sessions', 'sameSession');

    # Reading another session releases the first one's lock.
    $handler->read('firstSession');
    $handler->read('secondSession');
    TestDatabase::assertUnlocked('test_sessions', 'firstSession');
    $handler->close();
    TestDatabase::assertUnlocked('test_sessions', 'secondSession');
};

$smoke->run("locking: a handler holds at most one lock, once", $testOneLockPerHandler);

$testTablesLockedSeparately = function () : void {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');
    TestDatabase::recreateTable($connection, 'test_other_sessions');
    $handler = new MySqlSessionHandler($connection, 'test_sessions', 1);
    $otherTableHandler = new MySqlSessionHandler(TestDatabase::createConnection(), 'test_other_sessions', 1);

    $handler->read('sharedId');
    $otherTableHandler->read('sharedId');
    $otherTableHandler->close();
    $handler->close();
    TestDatabase::dropTable($connection, 'test_other_sessions');
};

$smoke->run("locking: the same ID in another table is a different lock", $testTablesLockedSeparately);
