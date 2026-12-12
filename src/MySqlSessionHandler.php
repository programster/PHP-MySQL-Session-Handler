<?php

/*
 * Keeps PHP's sessions in a MySQL or MariaDB table, with each session locked while a request has it open, as PHP's own
 * file sessions are, so two requests at once can't overwrite each other's changes.
 */

declare(strict_types=1);

namespace Programster\MySqlSessionHandler;

use Programster\MySqlSessionHandler\Exceptions\ExceptionInvalidArgument;
use Programster\MySqlSessionHandler\Exceptions\ExceptionLockTimeout;
use Programster\MySqlSessionHandler\Exceptions\ExceptionStorage;


final class MySqlSessionHandler implements
    \SessionHandlerInterface,
    \SessionIdInterface,
    \SessionUpdateTimestampHandlerInterface
{
    private readonly \mysqli $m_connection;
    private readonly string $m_tableName;
    private readonly string $m_escapedTableName;
    private readonly int $m_lockTimeoutSeconds;

    # The name of the lock this handler holds, from read() until close(), or null when it holds none.
    private ?string $m_heldLockName = null;


    /**
     * Create the session handler, to give to session_set_save_handler().
     *
     * @param \mysqli $connection - the connection to keep the sessions in. Give it a connection of its own, rather than
     * the one the app uses, as the session is written at the end of the request, so it would be caught up in whatever
     * the app's connection was doing, e.g. a transaction that is then rolled back. It must be in autocommit mode (the
     * default), and not persistent (a host starting "p:"), as a persistent connection would keep a session's lock after
     * a request that ended without closing the session.
     *
     * @param string $tableName - the table the sessions are kept in, which must already exist: create it with
     * getCreateTableSql(), in a migration. It's a single table name, which is escaped, so it can't be "db.table".
     *
     * @param int $lockTimeoutSeconds - how long read() waits for another request using the same session to finish
     * with it, before throwing an ExceptionLockTimeout. At least 1.
     *
     * @throws ExceptionInvalidArgument - if the table name isn't a valid MySQL table name, or the timeout is below 1.
     */
    public function __construct(\mysqli $connection, string $tableName = 'sessions', int $lockTimeoutSeconds = 30)
    {
        self::validateTableName($tableName);

        if ($lockTimeoutSeconds < 1)
        {
            $timeout = $lockTimeoutSeconds;
            throw new ExceptionInvalidArgument("The lock timeout must be at least 1 second, but was {$timeout}.");
        }

        $this->m_connection = $connection;
        $this->m_tableName = $tableName;
        $this->m_escapedTableName = self::escapeIdentifier($tableName);
        $this->m_lockTimeoutSeconds = $lockTimeoutSeconds;
    }


    /**
     * Get the SQL that creates the sessions table, to run in your project's migration. It isn't created by the
     * handler itself, so the app's database user needn't be able to create tables, and nothing is checked on every
     * request.
     *
     * @param string $tableName - the table's name, which is escaped. Give the handler the same name.
     *
     * @return string
     *
     * @throws ExceptionInvalidArgument - if the table name isn't a valid MySQL table name.
     */
    public static function getCreateTableSql(string $tableName = 'sessions') : string
    {
        self::validateTableName($tableName);
        $table = self::escapeIdentifier($tableName);

        # The ID is ASCII with a binary collation, so IDs that differ only in case are different sessions. The data is
        # a BLOB, as a session can hold any bytes (e.g. a null byte), and updated_at is a UTC Unix timestamp.
        return "CREATE TABLE {$table} (\n"
            . "    `id` VARCHAR(256) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,\n"
            . "    `data` LONGBLOB NOT NULL,\n"
            . "    `updated_at` BIGINT NOT NULL,\n"
            . "    PRIMARY KEY (`id`),\n"
            . "    INDEX `updated_at` (`updated_at`)\n"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }


    /**
     * Called by PHP when a session starts. There's nothing to do, as the table already exists, and old sessions are
     * removed by gc().
     *
     * @param string $path - session.save_path, which isn't used.
     *
     * @param string $name - the session's name, which isn't used.
     *
     * @return bool - always true. The interface returns a bool, but anything that goes wrong is thrown.
     */
    public function open(string $path, string $name) : bool
    {
        return true;
    }


    /**
     * Called by PHP when the session is closed: releases the session's lock, so the next request using the session
     * can have it. It never closes the connection.
     *
     * @return bool - always true. The interface returns a bool, but anything that goes wrong is thrown.
     *
     * @throws ExceptionStorage - if the lock can't be released, or had already been lost, e.g. the connection dropped.
     */
    public function close() : bool
    {
        if ($this->m_heldLockName !== null)
        {
            $this->releaseLock();
        }

        return true;
    }


    /**
     * Called by PHP when a session starts: locks the session, waiting for any other request that has it to close it,
     * then reads its data. The lock is held until close().
     *
     * @param string $id - the session's ID.
     *
     * @return string - the session's data, or an empty string if there is no such session, or it has expired (it's
     * older than session.gc_maxlifetime), even if gc() hasn't removed it yet. The interface allows false for a
     * failure, but a failure is thrown instead.
     *
     * @throws ExceptionInvalidArgument - if the ID isn't one PHP could have made.
     * @throws ExceptionLockTimeout - if another request held the session for longer than the lock timeout.
     * @throws ExceptionStorage - if the database can't be read.
     */
    public function read(string $id) : string
    {
        self::validateSessionId($id);
        $this->lock($id);
        $oldestLive = self::getOldestLiveTimestamp(self::getMaxLifetime());

        $sql = "SELECT `data` FROM {$this->m_escapedTableName}"
            . " WHERE `id` = {$this->quoteString($id)} AND `updated_at` >= {$oldestLive}";

        $rows = $this->fetchRows($sql);

        if (count($rows) === 0)
        {
            $data = '';
        }
        else
        {
            $data = self::getStringColumn($rows[0], 'data');
        }

        return $data;
    }


    /**
     * Called by PHP when the session is written, at the end of the request or by session_write_close(): saves its
     * data, creating it if it doesn't exist.
     *
     * @param string $id - the session's ID.
     *
     * @param string $data - the session's data, as PHP has serialised it.
     *
     * @return bool - always true. The interface returns a bool, but anything that goes wrong is thrown.
     *
     * @throws ExceptionInvalidArgument - if the ID isn't one PHP could have made.
     * @throws ExceptionStorage - if the database can't be written.
     */
    public function write(string $id, string $data) : bool
    {
        self::validateSessionId($id);
        $now = time();

        $quotedData = self::quoteBinary($data);

        # The values are given twice, rather than using VALUES() (deprecated by MySQL) or a row alias (which MariaDB
        # doesn't have), so it works on both without warnings.
        $sql = "INSERT INTO {$this->m_escapedTableName} (`id`, `data`, `updated_at`)"
            . " VALUES ({$this->quoteString($id)}, {$quotedData}, {$now})"
            . " ON DUPLICATE KEY UPDATE `data` = {$quotedData}, `updated_at` = {$now}";

        $this->runQuery($sql);
        return true;
    }


    /**
     * Called by PHP when the session is destroyed, e.g. by session_destroy(), or session_regenerate_id(true): deletes
     * the session. Its lock, if this handler holds it, is released by close(), which PHP calls next.
     *
     * @param string $id - the session's ID.
     *
     * @return bool - always true, even if there was no such session. The interface returns a bool, but anything that
     * goes wrong is thrown.
     *
     * @throws ExceptionInvalidArgument - if the ID isn't one PHP could have made.
     * @throws ExceptionStorage - if the database can't be written.
     */
    public function destroy(string $id) : bool
    {
        self::validateSessionId($id);
        $this->runQuery("DELETE FROM {$this->m_escapedTableName} WHERE `id` = {$this->quoteString($id)}");
        return true;
    }


    /**
     * Called by PHP now and then (see session.gc_probability), to delete the sessions that have expired.
     *
     * @param int $maxLifetime - session.gc_maxlifetime: the seconds since a session was last used after which it has
     * expired.
     *
     * @return int - the number of sessions deleted. The interface allows false for a failure, but a failure is thrown
     * instead.
     *
     * @throws ExceptionStorage - if the database can't be written.
     */
    public function gc(int $maxLifetime) : int
    {
        $oldestLive = self::getOldestLiveTimestamp($maxLifetime);
        return $this->runQuery("DELETE FROM {$this->m_escapedTableName} WHERE `updated_at` < {$oldestLive}");
    }


    /**
     * Called by PHP when it needs a new session ID, e.g. for a new session, or by session_regenerate_id(). PHP 8.6
     * deprecates handlers without this method, and its name is PHP's, not this package's. The ID is 128 random bits,
     * as 32 hexadecimal characters. It isn't made with session_create_id(), which can call back into the handler.
     *
     * @return string - the new ID.
     *
     * @throws \Random\RandomException - if there's no source of randomness.
     */
    public function create_sid() : string
    {
        return bin2hex(random_bytes(16));
    }


    /**
     * Called by PHP when session.use_strict_mode is on, to check that a session ID it has been given (e.g. in a
     * cookie) belongs to a session that exists and hasn't expired, so that it can refuse IDs it didn't make.
     *
     * @param string $id - the session's ID.
     *
     * @return bool - true if the session exists and hasn't expired, otherwise false, including for an ID PHP couldn't
     * have made.
     *
     * @throws ExceptionStorage - if the database can't be read.
     */
    public function validateId(string $id) : bool
    {
        $isValid = false;

        if (self::isValidSessionId($id))
        {
            $oldestLive = self::getOldestLiveTimestamp(self::getMaxLifetime());

            $sql = "SELECT 1 FROM {$this->m_escapedTableName}"
                . " WHERE `id` = {$this->quoteString($id)} AND `updated_at` >= {$oldestLive}";

            $isValid = (count($this->fetchRows($sql)) > 0);
        }

        return $isValid;
    }


    /**
     * Called by PHP instead of write() when session.lazy_write is on (the default) and the data hasn't changed: marks
     * the session as used now, so it doesn't expire, without writing its data again. If the session isn't in the
     * table (e.g. it was new and empty), has expired (so read() gave PHP an empty session, and the old data mustn't
     * come back), or was already marked in the same second, the data is written as write() does instead.
     *
     * @param string $id - the session's ID.
     *
     * @param string $data - the session's data, which hasn't changed since read().
     *
     * @return bool - always true. The interface returns a bool, but anything that goes wrong is thrown.
     *
     * @throws ExceptionInvalidArgument - if the ID isn't one PHP could have made.
     * @throws ExceptionStorage - if the database can't be written.
     */
    public function updateTimestamp(string $id, string $data) : bool
    {
        self::validateSessionId($id);
        $oldestLive = self::getOldestLiveTimestamp(self::getMaxLifetime());
        $now = time();

        $sql = "UPDATE {$this->m_escapedTableName} SET `updated_at` = {$now}"
            . " WHERE `id` = {$this->quoteString($id)} AND `updated_at` >= {$oldestLive}";

        $numUpdated = $this->runQuery($sql);

        # MySQL counts only the rows that changed, so 0 is no such live row, or one already marked this second.
        if ($numUpdated === 0)
        {
            $this->write($id, $data);
        }

        return true;
    }


    /**
     * Take the lock for a session, waiting up to the lock timeout for another connection to release it. MySQL's
     * locks are server-wide and their names are at most 64 characters, so the name is a hash of the table and ID.
     *
     * @param string $id - the session's ID.
     *
     * @return void
     *
     * @throws ExceptionLockTimeout - if the lock wasn't free in time.
     * @throws ExceptionStorage - if the lock can't be taken.
     */
    private function lock(string $id) : void
    {
        $lockName = 'session:' . sha1($this->m_tableName . "\0" . $id);

        # Taking a lock this connection already holds would count it twice, so one release wouldn't free it, and any
        # other lock is released first, so a handler only ever holds one.
        if ($this->m_heldLockName !== $lockName)
        {
            if ($this->m_heldLockName !== null)
            {
                $this->releaseLock();
            }

            $timeout = $this->m_lockTimeoutSeconds;
            $rows = $this->fetchRows("SELECT GET_LOCK({$this->quoteString($lockName)}, {$timeout}) AS `got_lock`");
            $gotLock = self::getIntColumn($rows[0] ?? [], 'got_lock');

            # GET_LOCK() gives 1 for got it, 0 for timed out, and NULL (-1 here) for an error.
            if ($gotLock === 1)
            {
                $this->m_heldLockName = $lockName;
            }
            elseif ($gotLock === 0)
            {
                throw new ExceptionLockTimeout(
                    "The session is still locked by another request after waiting {$timeout} seconds for it."
                );
            }
            else
            {
                throw new ExceptionStorage("The session's lock couldn't be taken, as GET_LOCK() failed.");
            }
        }
    }


    /**
     * Release the lock this handler holds.
     * @return void
     * @throws ExceptionStorage - if it can't be released, or this connection no longer held it.
     */
    private function releaseLock() : void
    {
        $lockName = $this->m_heldLockName;

        # Forget it first, so a failure isn't repeated by every later call.
        $this->m_heldLockName = null;
        $rows = $this->fetchRows("SELECT RELEASE_LOCK({$this->quoteString((string)$lockName)}) AS `released`");

        if (self::getIntColumn($rows[0] ?? [], 'released') !== 1)
        {
            throw new ExceptionStorage(
                "The session's lock couldn't be released, as this connection no longer held it (e.g. it reconnected)."
            );
        }
    }


    /**
     * Run a query that returns rows, and return them.
     * @param string $sql - the query, with every value already quoted (see quoteString() and quoteBinary()).
     * @return array<array<mixed>>
     * @throws ExceptionStorage - if the query fails.
     */
    private function fetchRows(string $sql) : array
    {
        $result = $this->sendQuery($sql);

        if ($result === true)
        {
            throw new ExceptionStorage("A query on the sessions table {$this->m_escapedTableName} gave no rows.");
        }

        $rows = $result->fetch_all(MYSQLI_ASSOC);
        $result->free();
        return $rows;
    }


    /**
     * Run a query that changes rows, e.g. an INSERT, UPDATE or DELETE.
     * @param string $sql - the query, with every value already quoted (see quoteString() and quoteBinary()).
     * @return int - the number of rows it changed.
     * @throws ExceptionStorage - if the query fails.
     */
    private function runQuery(string $sql) : int
    {
        $result = $this->sendQuery($sql);

        if ($result !== true)
        {
            $result->free();
        }

        return (int)$this->m_connection->affected_rows;
    }


    /**
     * Send a query, in one round trip to the database, whether mysqli is set to throw exceptions (PHP's default since
     * 8.1) or to return false. Every value in it must already be quoted. Only MySQL's error number is put in the
     * exception's message, never its text, which can quote the query, as session IDs and data are secrets. MySQL's own
     * exception, with its text, is kept as the previous exception.
     *
     * @param string $sql - the query.
     *
     * @return \mysqli_result|true - the result, for a query that returns rows, or true for one that doesn't.
     *
     * @throws ExceptionStorage - if the query fails.
     */
    private function sendQuery(string $sql) : \mysqli_result|true
    {
        $failure = "A query on the sessions table {$this->m_escapedTableName} failed";

        try
        {
            $result = $this->m_connection->query($sql);
        }
        catch (\mysqli_sql_exception $exception)
        {
            throw new ExceptionStorage("{$failure} (MySQL error {$exception->getCode()}).", 0, $exception);
        }

        if ($result === false)
        {
            throw new ExceptionStorage("{$failure} (MySQL error {$this->m_connection->errno}).");
        }

        return $result;
    }


    /**
     * Quote a string for a query, escaped by the connection. It's only used for values that can't hold a quote, a
     * backslash or anything outside ASCII anyway (session IDs, which are checked first, and lock names), so they're
     * safe whatever character set the connection uses. Escaping them as well is a second line of defence.
     *
     * @param string $value - the value.
     *
     * @return string - the value, in single quotes.
     *
     * @throws ExceptionStorage - if the connection can't escape it, e.g. it has been closed.
     */
    private function quoteString(string $value) : string
    {
        try
        {
            $quoted = "'" . $this->m_connection->real_escape_string($value) . "'";
        }
        catch (\Error $error)
        {
            $problem = "The session's connection couldn't escape a value, e.g. it has been closed.";
            throw new ExceptionStorage($problem, 0, $error);
        }

        return $quoted;
    }


    /**
     * Quote any bytes, e.g. a session's data, for a query, as a hexadecimal literal (X'...'). It only holds hexadecimal
     * digits, so it can't end early, whatever the bytes or the connection's character set are.
     *
     * @param string $value - the bytes.
     *
     * @return string
     */
    private static function quoteBinary(string $value) : string
    {
        return "X'" . bin2hex($value) . "'";
    }


    /**
     * Get a column of a row as an int, as the text protocol gives numbers as strings.
     * @param array<mixed> $row - the row.
     * @param string $column - the column's name.
     * @return int - its value, or -1 if it's NULL or isn't a number.
     */
    private static function getIntColumn(array $row, string $column) : int
    {
        $value = $row[$column] ?? null;
        return is_numeric($value) ? (int)$value : -1;
    }


    /**
     * Get the oldest updated_at a session can have and still be live.
     * @param int $maxLifetime - the seconds a session lasts since it was last used.
     * @return int
     */
    private static function getOldestLiveTimestamp(int $maxLifetime) : int
    {
        return time() - $maxLifetime;
    }


    /**
     * Get session.gc_maxlifetime, the seconds since a session was last used after which it has expired.
     * @return int
     * @throws ExceptionStorage - if it isn't set, e.g. the session extension isn't loaded.
     */
    private static function getMaxLifetime() : int
    {
        $maxLifetime = ini_get('session.gc_maxlifetime');

        if ($maxLifetime === false || !is_numeric($maxLifetime))
        {
            throw new ExceptionStorage("session.gc_maxlifetime isn't set to a number of seconds.");
        }

        return (int)$maxLifetime;
    }


    /**
     * Get a column of a row as a string.
     * @param array<mixed> $row - the row.
     * @param string $column - the column's name.
     * @return string
     * @throws ExceptionStorage - if the column isn't a string.
     */
    private static function getStringColumn(array $row, string $column) : string
    {
        $value = $row[$column] ?? null;

        if (!is_string($value))
        {
            throw new ExceptionStorage("The sessions table's {$column} column didn't hold a string.");
        }

        return $value;
    }


    /**
     * Check a table name is one MySQL accepts: 1 to 64 characters of valid UTF-8, with no null byte, and not ending
     * with a space.
     *
     * @param string $tableName - the name.
     *
     * @return void
     *
     * @throws ExceptionInvalidArgument - if it isn't.
     */
    private static function validateTableName(string $tableName) : void
    {
        if (preg_match('/\A[^\x00]{1,64}(?<! )\z/u', $tableName) !== 1)
        {
            throw new ExceptionInvalidArgument(
                "The table name must be 1 to 64 characters of UTF-8, with no null bytes, and not end with a space."
            );
        }
    }


    /**
     * Check a session ID is one PHP could have made, so it can't be mistaken for anything else, and so the database
     * can't quote it back in an error message. The ID itself is never put in the message, as it's a secret.
     *
     * @param string $id - the session's ID.
     *
     * @return void
     *
     * @throws ExceptionInvalidArgument - if it isn't.
     */
    private static function validateSessionId(string $id) : void
    {
        if (!self::isValidSessionId($id))
        {
            throw new ExceptionInvalidArgument(
                "The session ID must be 1 to 256 characters, each a letter, digit, comma or hyphen, as PHP's are."
            );
        }
    }


    /**
     * Check whether a session ID is one PHP could have made: 1 to 256 letters, digits, commas and hyphens.
     * @param string $id - the session's ID.
     * @return bool
     */
    private static function isValidSessionId(string $id) : bool
    {
        return (preg_match('/\A[a-zA-Z0-9,-]{1,256}\z/', $id) === 1);
    }


    /**
     * Quote a name for use as a MySQL identifier, doubling any backticks in it.
     * @param string $name - the name.
     * @return string
     */
    private static function escapeIdentifier(string $name) : string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }
}
