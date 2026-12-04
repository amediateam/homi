<?php

namespace App\Services\Delivery;

use App\Exceptions\Owner\PersonalDataWriteFailed;
use PDOException;
use Throwable;

/**
 * The SQLSTATE of a database failure (WP-46): of the first PDO exception in the chain — `errorInfo[0]`, where
 * `pdo_pgsql` puts it, else its code — so a `QueryException` and Laravel's `DeadlockException`, whose previous
 * exception is the query's, answer the same; `PersonalDataWriteFailed`, which replaces a failed query on a personal
 * table without its previous exception, answers the state it kept (WP-50: an erasure step through `PersonalWrites` is
 * retried after a deadlock too); null when the chain holds no five-character state. Read by the code, never by the
 * message.
 */
final class SqlState
{
    public static function of(Throwable $failure): ?string
    {
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof PersonalDataWriteFailed && $cause->sqlState !== null) {
                return $cause->sqlState;
            }

            if ($cause instanceof PDOException) {
                $state = $cause->errorInfo[0] ?? $cause->getCode();

                if (is_string($state) && strlen($state) === 5) {
                    return $state;
                }
            }
        }

        return null;
    }
}
