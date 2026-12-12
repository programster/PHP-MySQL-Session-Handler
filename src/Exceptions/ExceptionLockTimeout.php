<?php

/*
 * Thrown by read() when another request has had the session locked for longer than the handler's lock timeout, e.g.
 * a slow request, or one that didn't close its session. Its message never holds the session's ID, as it's a secret.
 */

declare(strict_types=1);

namespace Programster\MySqlSessionHandler\Exceptions;


final class ExceptionLockTimeout extends \RuntimeException
{
}
