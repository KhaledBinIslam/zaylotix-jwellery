<?php

namespace App\Support\Safety;

use RuntimeException;

/**
 * Thrown when the application is about to run SQL against a database that is
 * not an approved Zaylotix Jewellery ERP database. It is deliberately NOT a
 * QueryException: it fires before any connection is opened, so callers and
 * tests can tell "the guard refused" apart from "MySQL refused".
 */
class DatabaseSafetyException extends RuntimeException
{
}
