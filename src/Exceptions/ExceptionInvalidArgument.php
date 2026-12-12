<?php

/*
 * Thrown when the handler is given something it can't accept, e.g. an empty table name, a lock timeout below 1 second,
 * or a session ID that PHP couldn't have made.
 */

declare(strict_types=1);

namespace Programster\MySqlSessionHandler\Exceptions;


final class ExceptionInvalidArgument extends \InvalidArgumentException
{
}
