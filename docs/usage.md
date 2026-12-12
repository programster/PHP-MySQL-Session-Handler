# Using it

- [Creating the table](#creating-the-table)
- [Creating the handler](#creating-the-handler)
- [Locking](#locking)
- [Expired sessions](#expired-sessions)
- [PHP's session settings](#phps-session-settings)
- [What it keeps](#what-it-keeps)

## Creating the table
The handler never creates its table, so your app's database user doesn't need to be allowed to create tables, and
nothing is checked on every request. Create it in one of your project's migrations, with the SQL from
`getCreateTableSql()`, giving it the table's name if you don't want the default, `sessions`:

```php
use Programster\MySqlSessionHandler\MySqlSessionHandler;

$sessionConnection = new mysqli(
    getenv('DB_HOST'),
    getenv('DB_USER'),
    getenv('DB_PASSWORD'),
    getenv('DB_NAME'),
    (int)getenv('DB_PORT')
);

$sessionConnection->query(MySqlSessionHandler::getCreateTableSql('sessions'));
```

It makes this table, with the name escaped:

```sql
CREATE TABLE `sessions` (
    `id` VARCHAR(256) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `data` LONGBLOB NOT NULL,
    `updated_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    INDEX `updated_at` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
```

- `id` is the session's ID, compared case-sensitively (`ascii_bin`), so IDs that differ only in case are different
  sessions.
- `data` is the session's data, as PHP serialised it. It's a BLOB, as it can hold any bytes, e.g. a null byte.
- `updated_at` is when the session was last used, as a UTC Unix timestamp, from the web server's clock.

## Creating the handler
```php
session_set_save_handler(new MySqlSessionHandler($sessionConnection, 'sessions', 30), true);
session_start();
$_SESSION['basket'] = ['apples' => 3];
session_write_close();
```

- **`$connection`**: a `mysqli` connection of its own, rather than your app's. The session is written at the end of the
  request, so on the app's connection it would be part of whatever that was doing, e.g. a transaction that's rolled
  back, and the session's lock would be held by a connection that the app might close. It must be in autocommit mode,
  which is the default. The handler never closes it. Don't use a persistent connection (a host starting `p:`): a
  session's lock belongs to the connection, so if a request ended without closing the session, a persistent
  connection would keep the lock, and that visitor's later requests would wait for it, then time out.
- **`$tableName`**: the table, `sessions` by default. It's a single name (1 to 64 characters, not ending with a space),
  which is escaped, so it can't include the database, as in `mydb.sessions`. Connect to the right database instead.
- **`$lockTimeoutSeconds`**: how long a request waits for the session's lock, 30 seconds by default, and at least 1.
  See [Locking](#locking).

Pass `true` as `session_set_save_handler()`'s second argument, so the session is written and closed when the script
ends, before the connection is.

## Locking
`session_start()` locks the session, and the lock is held until the session is closed: by `session_write_close()`,
`session_abort()`, `session_destroy()`, or at the end of the request. Another request using the same session (e.g. the
same user's next click, or an AJAX call) waits at its `session_start()` until then, as with PHP's own file sessions, so
neither can overwrite what the other saved.

If it waits longer than the lock timeout, `session_start()` throws an `ExceptionLockTimeout`, rather than carrying on
without the lock. So a request that takes a while, and has finished with the session, should close it early:

```php
session_start();
$userId = $_SESSION['user_id'] ?? null;

// let the user's other requests have the session, while this one does something slow.
session_write_close();
```

The locks are MySQL's named locks (`GET_LOCK()`), which belong to the connection, so they're released if the
connection drops. Their names are made from a hash of the table's name and the session's ID, and are shared by every
database on the server, so a different table name keeps two apps' sessions apart, even if they have the same ID.

```php
// Throws ExceptionLockTimeout
$firstRequest = new MySqlSessionHandler($sessionConnection, 'sessions', 1);
$secondRequest = new MySqlSessionHandler(
    new mysqli(getenv('DB_HOST'), getenv('DB_USER'), getenv('DB_PASSWORD'), getenv('DB_NAME'), (int)getenv('DB_PORT')),
    'sessions',
    1
);

$firstRequest->read('someSessionId');

// the first request still has it, so this waits for a second, then throws.
$secondRequest->read('someSessionId');
```

## Expired sessions
A session has expired once it hasn't been used for `session.gc_maxlifetime` seconds (24 minutes by default). An expired
session reads as empty, so it's never brought back, even if it's still in the table.

PHP deletes the expired sessions now and then by calling `gc()`, on 1 in 100 requests by default
(`session.gc_probability` over `session.gc_divisor`). **Debian and Ubuntu's PHP packages turn this off**
(`session.gc_probability = 0`), as they delete old session files with a cron job instead, which doesn't know about this
table. Either turn it back on, or delete them yourself, e.g. from a cron job:

```php
$handler = new MySqlSessionHandler($sessionConnection);
$numDeleted = $handler->gc((int)ini_get('session.gc_maxlifetime'));
```

## PHP's session settings
- **`session.use_strict_mode`**: make sure it's on (the default from PHP 8.6, but off before), so PHP refuses a
  session ID that isn't in the table (or has expired), rather than starting a session with an ID chosen by whoever sent
  it. The handler's `validateId()` is what checks.
- **`session.lazy_write`**: on by default. When a request doesn't change the session, PHP calls `updateTimestamp()`,
  which only marks the session as used, rather than writing its data again.
- **`session.gc_maxlifetime`**: how long a session lasts since it was last used. See
  [Expired sessions](#expired-sessions).

## What it keeps
The session's data is kept as PHP serialised it, unencrypted, so anyone who can read the table can read every session,
and anyone who can write to it can change them. Give the table the same protection as the rest of your database, and
don't keep anything in the session that you wouldn't keep there. A session's ID is as good as a password while it's
live, so the handler never puts it in an exception's message.
