# Upgrading

- [2.0.0](#200)

What changed in each release, and what, if anything, you need to change in your code when upgrading.

## 2.0.0
A rewrite, as 1.x had serious bugs, up to and including 1.0.2: the session's ID and data were put into its SQL
unescaped (SQL injection), `close()` closed your app's database connection, garbage collection always failed (and
`destroy()` did too, before 1.0.1), sessions weren't locked, so requests at the same time overwrote each other's
changes, and IDs that differed only in case were the same session. It needs PHP 8.2 or later, with the `mysqli`
extension, and MySQL 8.4 or later, or MariaDB 10.11 or later.

### What changed
- **The class and namespace**: `Programster\SessionHandler\SessionHandler` is now
  `Programster\MySqlSessionHandler\MySqlSessionHandler`.
- **The constructor** is now `(mysqli $connection, string $tableName = 'sessions', int $lockTimeoutSeconds = 30)`. The
  `$maxAge` parameter has gone: how long a session lasts is now PHP's own `session.gc_maxlifetime` (24 minutes by
  default), which an expired session is never read back after.
- **The table** is different (a case-sensitive ID, the data as a BLOB, and the time it was last used as a UTC Unix
  timestamp), and **is no longer created by the handler**. Create it in a migration, with
  `MySqlSessionHandler::getCreateTableSql()`.
- **Sessions are locked** from `session_start()` until the session is closed. A request that waits longer than the lock
  timeout for the session gets an `ExceptionLockTimeout` from `session_start()`.
- **Failures are thrown as exceptions** (see [Exceptions](exceptions.md)), rather than returned as `false`.
- **Expired sessions are deleted by PHP's garbage collection** (`gc()`), rather than on every request.
- **`close()` no longer closes the connection.**
- **The connection should be one of its own**, rather than your app's (see [Using it](usage.md#creating-the-handler)).

### How to upgrade
1. Require the new version: `composer require programster/mysql-session-handler:^2.0`.

2. Add a migration that creates the new table:

   ```sql
   -- The SQL from MySqlSessionHandler::getCreateTableSql('sessions').
   CREATE TABLE `sessions` (
       `id` VARCHAR(256) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
       `data` LONGBLOB NOT NULL,
       `updated_at` BIGINT NOT NULL,
       PRIMARY KEY (`id`),
       INDEX `updated_at` (`updated_at`)
   ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
   ```

   If your old table is already called `sessions`, give the new one another name, or drop the old one first.

3. Change where the handler is created, e.g. from
   `new \Programster\SessionHandler\SessionHandler($db, 'my_sessions_table', 86400)` to:

   ```php
   // Assuming a connection of its own for the sessions, in $sessionConnection, and 'sessions' created as above.
   use Programster\MySqlSessionHandler\MySqlSessionHandler;

   ini_set('session.gc_maxlifetime', '86400');
   session_set_save_handler(new MySqlSessionHandler($sessionConnection, 'sessions'), true);
   session_start();
   ```

   Set `session.gc_maxlifetime` to the `$maxAge` you gave 1.x (86400 seconds, a day, if you didn't give one), to keep
   sessions for as long, ideally in `php.ini` rather than with `ini_set()`. Check that PHP's garbage collection runs
   (see [Expired sessions](usage.md#expired-sessions)).

4. Make sure nothing else uses the connection you give it, and that nothing relied on `close()` closing it.

5. Once it's deployed, drop the old table.

**Everyone is logged out once**, as the sessions in the old table aren't moved to the new one. That's deliberate: 1.x's
SQL injection means the old table's contents can't be trusted, and PHP unserialises a session's data, which could be
used to attack the app, so it's safest to start again.
