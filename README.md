MySQL Session Handler
=====================

[![Tests](https://github.com/programster/PHP-MySQL-Session-Handler/actions/workflows/tests.yml/badge.svg?branch=master)](https://github.com/programster/PHP-MySQL-Session-Handler/actions/workflows/tests.yml)

## Contents
- [About](#about)
- [Requirements](#requirements)
- [Installation](#installation)
- [Quick start](#quick-start)
- [Using it](docs/usage.md)
- [Exceptions](docs/exceptions.md)
- [Upgrading](docs/upgrading.md) (2.0.0 is a rewrite, with a new table)
- [Testing](docs/testing.md)
- [Design principles](#design-principles)
- [Authors](#authors)
- [Licence](#licence)

## About
A PHP session handler that keeps sessions in a MySQL or MariaDB table, rather than in files, e.g. so that several web
servers can share them.

- **Each session is locked while a request has it open**, as PHP's own file sessions are, so two requests at once
  (e.g. two AJAX calls) can't overwrite each other's changes.
- **Expired sessions are never read back**, even before garbage collection has removed them.
- **It works with PHP's session settings**, including `session.use_strict_mode` (it checks the IDs) and
  `session.lazy_write`.
- **It's protected against SQL injection, without prepared statements.** It doesn't use prepared statements, as each
  would take two round trips to the database (one to prepare it, and one to run it), where a query takes one. Instead,
  the handler quotes every value itself, in a way that's safe for that value:
  - **The session's data** is sent as a hexadecimal literal (`X'...'`), which only holds hexadecimal digits, so nothing
    in the data can end it early, whatever the bytes, and whatever the connection's character set. That includes one
    set with a `SET NAMES` query, such as GBK, which can fool ordinary escaping.
  - **Session IDs** are checked to be only letters, digits, commas and hyphens, as PHP makes them, before any query,
    and are escaped as well.
  - **Numbers** are typed as integers, and **the table name** is escaped as an identifier.

  The tests check each of these, including data written through a GBK connection.
- **Anything that goes wrong is thrown as an exception**, rather than PHP's easily missed `false`, and an exception's
  message never holds the session's ID or data.

## Requirements
- PHP 8.2, 8.3, 8.4, 8.5 or 8.6, with the `mysqli` extension.
- MySQL 8.4 or later, or MariaDB 10.11 or later. It's tested on MySQL 8.4, 9.7 and 26.10, and MariaDB 10.11, 11.4, 11.8
  and 12.3.

## Installation
```bash
composer require programster/mysql-session-handler:^2.0
```

Upgrading from 1.x? The class, its namespace and the table have all changed: see [Upgrading](docs/upgrading.md).

## Quick start
Give the handler a connection of its own, rather than the one your app uses, as the session is written at the end of
the request, so it would otherwise be caught up in whatever the app's connection was doing (e.g. a transaction that's
rolled back):

```php
use Programster\MySqlSessionHandler\MySqlSessionHandler;

$sessionConnection = new mysqli(
    getenv('DB_HOST'),
    getenv('DB_USER'),
    getenv('DB_PASSWORD'),
    getenv('DB_NAME'),
    (int)getenv('DB_PORT')
);
```

Create the table once, in one of your project's migrations, rather than on every request:

```php
$sessionConnection->query(MySqlSessionHandler::getCreateTableSql());
```

Then, on every request, make it PHP's session handler before starting the session:

```php
session_set_save_handler(new MySqlSessionHandler($sessionConnection), true);
session_start();

$_SESSION['user_id'] = 42;
```

The session is locked from `session_start()` until it's closed, at the end of the request, so a request that takes a
while, and is finished with the session, should close it early, with `session_write_close()`, to let the user's other
requests carry on. See [Using it](docs/usage.md) for the table name, the lock timeout, and removing expired sessions.

## Design principles
- **Safe by default.** Sessions are locked, IDs are case-sensitive, data is kept as bytes, so nothing is mangled, and
  every value in a query is quoted safely. Mistakes, such as an empty table name, are rejected when the handler is
  created.
- **Fail loudly.** Every failure is an exception, which PHP passes out of `session_start()` and
  `session_write_close()`, rather than a `false` that's easily missed.
- **Nothing extra on each request.** The table is created by your migration, not checked for on every request.
- **Small.** One class, which does what PHP's `SessionHandlerInterface`, `SessionIdInterface` and
  `SessionUpdateTimestampHandlerInterface` ask, and nothing else.

## Authors
- [Stuart Page (Programster)](https://github.com/Programster).

The 1.x handler was based on code by [Jamie Cressey](https://github.com/JamieCressey). 2.0.0 is a rewrite.

## Licence
MIT, see [LICENSE](LICENSE).
