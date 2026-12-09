<?php

declare(strict_types=1);

namespace Larmias\Database\Exceptions;

/** The connection was lost after execution started. */
class StatementOutcomeUnknownException extends PDOException
{
}
