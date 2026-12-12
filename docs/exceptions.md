# Exceptions

Every exception is in `Programster\MySqlSessionHandler\Exceptions`. The handler throws them rather than returning
`false`, and PHP passes them out of the function that called the handler, e.g. `session_start()` or
`session_write_close()`. No exception's message holds a session's ID or data, as they're secrets.

| Exception | Extends | Thrown when |
|---|---|---|
| `ExceptionInvalidArgument` | `InvalidArgumentException` | The handler is created with a table name MySQL wouldn't accept (empty, over 64 characters, or ending with a space), or a lock timeout below 1 second, or `getCreateTableSql()` is given such a name. It's also thrown for a session ID that PHP couldn't have made (1 to 256 letters, digits, commas and hyphens), except by `validateId()`, which returns `false`. |
| `ExceptionLockTimeout` | `RuntimeException` | Another request has had the session locked for longer than the lock timeout, so `session_start()` couldn't have it. See [Locking](usage.md#locking). |
| `ExceptionStorage` | `RuntimeException` | The table can't be read or written, or a lock can't be taken or released, e.g. the table doesn't exist, or the connection has dropped. Its message has MySQL's error number, and MySQL's own `mysqli_sql_exception`, with the full error, is its previous exception (`getPrevious()`). |

```php
// Throws ExceptionInvalidArgument
use Programster\MySqlSessionHandler\MySqlSessionHandler;

$sessionConnection = new mysqli(
    getenv('DB_HOST'),
    getenv('DB_USER'),
    getenv('DB_PASSWORD'),
    getenv('DB_NAME'),
    (int)getenv('DB_PORT')
);

// a lock timeout of 0 would make every request that has to wait for the session fail.
new MySqlSessionHandler($sessionConnection, 'sessions', 0);
```
