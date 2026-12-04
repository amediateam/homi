<?php

namespace App\Exceptions\Owner;

use App\Exceptions\Sources\SourceUnavailable;
use Illuminate\Database\QueryException;

/**
 * A failed query on a table of the owner cabinet (WP-84, "Leak protections"; DEC-72, SEC-REQ-051): what
 * `PersonalWrites` makes of a `QueryException` whose SQL names one of its tables. A `QueryException`'s message holds
 * the query with its bindings — an owner's number, the true point, a request's text — and its previous `PDOException`
 * the same; this exception keeps only the SQL with its placeholders and the SQLSTATE, has no previous exception, and
 * answers `503 source_unavailable` like any source that cannot answer. The report carries both through `context()`.
 */
final class PersonalDataWriteFailed extends SourceUnavailable
{
    public function __construct(public readonly string $sql, public readonly ?string $sqlState)
    {
        parent::__construct();
    }

    /** The mapped form of a failed query: its placeholders and SQLSTATE, never its bindings. */
    public static function from(QueryException $e): self
    {
        $state = $e->errorInfo[0] ?? null;

        if (! is_string($state) || $state === '') {
            $code = $e->getCode();
            $state = is_string($code) && $code !== '' ? $code : null;
        }

        return new self($e->getSql(), $state);
    }

    /**
     * What the exception handler adds to the report of this exception.
     *
     * @return array{sql: string, sqlstate: string|null}
     */
    public function context(): array
    {
        return ['sql' => $this->sql, 'sqlstate' => $this->sqlState];
    }
}
