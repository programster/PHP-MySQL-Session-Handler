<?php

/*
 * Tests the handler as PHP uses it, through session_set_save_handler() and session_start(), with the session's ID
 * given by session_id() rather than a cookie (main.php turns cookies off).
 */

declare(strict_types=1);

use Programster\MySqlSessionHandler\Exceptions\ExceptionLockTimeout;
use Programster\MySqlSessionHandler\MySqlSessionHandler;
use Programster\MySqlSessionHandler\Testing\SmokeTest;
use Programster\MySqlSessionHandler\Testing\TestDatabase;

/** @var SmokeTest $smoke */

/**
 * Create a handler on a connection of its own, for an empty test_sessions table, and make it PHP's session handler.
 * @return MySqlSessionHandler
 */
$useNewHandler = function () : MySqlSessionHandler {
    $connection = TestDatabase::createConnection();
    TestDatabase::recreateTable($connection, 'test_sessions');
    $handler = new MySqlSessionHandler($connection, 'test_sessions', 1);
    session_set_save_handler($handler, false);
    return $handler;
};

/**
 * Get a value from the session that's been started, or null if it isn't there. Reading $_SESSION through this stops
 * PHPStan assuming it still holds what a test put in it before starting the session again.
 *
 * @param string $key - the value's key.
 *
 * @return mixed
 */
$getSessionValue = function (string $key) : mixed {
    return $_SESSION[$key] ?? null;
};

/**
 * End the session, if a failed test left it open, so the next test can start one.
 * @return void
 */
$endSession = function () : void {
    if (session_status() === PHP_SESSION_ACTIVE)
    {
        session_abort();
    }

    $_SESSION = [];
};

$testRoundTrip = function () use ($useNewHandler, $getSessionValue, $endSession) : void {
    $useNewHandler();

    try
    {
        session_start();
        $id = session_id();
        assert(is_string($id) && $id !== '', "PHP made a session ID.");
        $_SESSION['user'] = ['name' => "O'Brien \"Bob\" \\ \0", 'id' => 42];
        session_write_close();
        TestDatabase::assertUnlocked('test_sessions', $id);

        session_id($id);
        session_start();
        SmokeTest::assertSame(['name' => "O'Brien \"Bob\" \\ \0", 'id' => 42], $getSessionValue('user'), "the user");
        $_SESSION['count'] = 1;
        session_write_close();

        session_id($id);
        session_start();
        SmokeTest::assertSame(1, $getSessionValue('count'), "the count, from the second request");
        session_write_close();
        TestDatabase::assertUnlocked('test_sessions', $id);
    }
    finally
    {
        $endSession();
    }
};

$smoke->run("PHP session: data saved in one request is there in the next", $testRoundTrip);

$testLazyWrite = function () use ($useNewHandler, $getSessionValue, $endSession) : void {
    $handler = $useNewHandler();
    $connection = TestDatabase::createConnection();
    TestDatabase::insertRow($connection, 'test_sessions', 'lazySession', 'count|i:5;', time() - 60);
    $before = time();

    try
    {
        session_id('lazySession');
        session_start();
        SmokeTest::assertSame(5, $getSessionValue('count'), "the count");
        # Nothing's changed, so PHP calls updateTimestamp(), rather than write().
        session_write_close();
        $row = TestDatabase::fetchRows($connection, 'test_sessions')['lazySession'];
        SmokeTest::assertSame('count|i:5;', $row['data'], "the data");
        assert($row['updated_at'] >= $before, "The session was marked as used now, so it won't expire.");
    }
    finally
    {
        $endSession();
        $handler->close();
    }
};

$smoke->run("PHP session: an unchanged session is kept alive (session.lazy_write)", $testLazyWrite);

$testStrictMode = function () use ($useNewHandler, $getSessionValue, $endSession) : void {
    $useNewHandler();
    $connection = TestDatabase::createConnection();
    TestDatabase::insertRow($connection, 'test_sessions', 'realSession', 'count|i:7;', time());
    ini_set('session.use_strict_mode', '1');

    try
    {
        # An ID PHP didn't make is replaced with a new one.
        session_id('madeUpSession');
        session_start();
        assert(session_id() !== 'madeUpSession', "PHP refused the made-up ID.");
        SmokeTest::assertSame([], $_SESSION, "the new session's data");
        session_write_close();

        # A real one is used.
        session_id('realSession');
        session_start();
        SmokeTest::assertSame('realSession', session_id(), "the session's ID");
        SmokeTest::assertSame(7, $getSessionValue('count'), "the count");
        session_write_close();
    }
    finally
    {
        $endSession();
        ini_set('session.use_strict_mode', '0');
    }
};

$smoke->run("PHP session: session.use_strict_mode refuses IDs that aren't in the table", $testStrictMode);

$testRegenerate = function () use ($useNewHandler, $endSession) : void {
    $useNewHandler();
    $connection = TestDatabase::createConnection();

    try
    {
        foreach ([true, false] as $deleteOldSession)
        {
            TestDatabase::recreateTable($connection, 'test_sessions');
            session_id('oldSession');
            session_start();
            $_SESSION['user'] = 'bob';
            session_regenerate_id($deleteOldSession);
            $newId = session_id();
            assert(is_string($newId) && $newId !== 'oldSession', "There's a new ID.");
            session_write_close();
            TestDatabase::assertUnlocked('test_sessions', 'oldSession');
            TestDatabase::assertUnlocked('test_sessions', $newId);

            $rows = TestDatabase::fetchRows($connection, 'test_sessions');
            SmokeTest::assertSame('user|s:3:"bob";', $rows[$newId]['data'] ?? null, "the new session's data");
            SmokeTest::assertSame(!$deleteOldSession, isset($rows['oldSession']), "whether the old session is kept");
        }
    }
    finally
    {
        $endSession();
    }
};

$smoke->run("PHP session: session_regenerate_id() moves the data, and leaves neither session locked", $testRegenerate);

$testSessionDestroy = function () use ($useNewHandler, $endSession) : void {
    $useNewHandler();
    $connection = TestDatabase::createConnection();
    TestDatabase::insertRow($connection, 'test_sessions', 'loggedIn', 'user|s:3:"bob";', time());

    try
    {
        session_id('loggedIn');
        session_start();
        session_destroy();
        SmokeTest::assertSame([], TestDatabase::fetchRows($connection, 'test_sessions'), "the sessions left");
        TestDatabase::assertUnlocked('test_sessions', 'loggedIn');
    }
    finally
    {
        $endSession();
    }
};

$smoke->run("PHP session: session_destroy() deletes the session, and leaves it unlocked", $testSessionDestroy);

$testSessionStartTimesOut = function () use ($useNewHandler, $endSession) : void {
    $useNewHandler();
    $otherRequest = new MySqlSessionHandler(TestDatabase::createConnection(), 'test_sessions', 1);
    $otherRequest->read('busySession');

    $startSession = function () : void {
        session_id('busySession');
        session_start();
    };

    try
    {
        SmokeTest::expectException(ExceptionLockTimeout::class, $startSession);
        SmokeTest::assertSame(PHP_SESSION_NONE, session_status(), "the session's status");
    }
    finally
    {
        $endSession();
        $otherRequest->close();
    }
};

$smoke->run("PHP session: session_start() throws ExceptionLockTimeout while it is locked", $testSessionStartTimesOut);
