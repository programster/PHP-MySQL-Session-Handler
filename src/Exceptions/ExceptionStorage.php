<?php

/*
 * Thrown when the sessions table can't be read or written, or a session's lock can't be taken or released, e.g. the
 * table doesn't exist, or the connection has dropped. MySQL's own exception, if there was one, is its previous
 * exception. Its message never holds the session's ID or data, as they're secrets.
 */

declare(strict_types=1);

namespace Programster\MySqlSessionHandler\Exceptions;


final class ExceptionStorage extends \RuntimeException
{
}
