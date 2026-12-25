<?php

namespace App\Services\Audit;

use App\Models\OperatorAction;
use InvalidArgumentException;

/**
 * Writes the operator audit (WP-57, G6): one append-only `operator_actions` row per state-changing operator command —
 * `delivery:withdraw`, `delivery:pause` and the state-changing actions of `telegram:broadcast`. A row names the action,
 * its subject (a listing number, a broadcast id, `delivery`), the operator and an optional reason; never a user id or any
 * user's data.
 */
final class OperatorAudit
{
    /** Whether an operator handle can be written: 1–64 characters, no control characters. */
    public function validOperator(?string $operator): bool
    {
        return is_string($operator) && OperatorAction::validOperator($operator);
    }

    /** Whether a reason can be written: 1–255 characters, no control characters. */
    public function validReason(?string $reason): bool
    {
        return is_string($reason) && OperatorAction::validReason($reason);
    }

    /** @throws InvalidArgumentException when the action, subject, operator or reason cannot be written */
    public function record(string $action, string $subject, string $operator, ?string $reason = null): OperatorAction
    {
        $operator = trim($operator);
        $reason = $reason === null ? null : trim($reason);

        if (preg_match('/^[a-z_.]{1,32}$/D', $action) !== 1 || $subject === '' || mb_strlen($subject) > 64
            || ! OperatorAction::validOperator($operator) || ($reason !== null && ! OperatorAction::validReason($reason))) {
            throw new InvalidArgumentException('The operator action cannot be recorded.');
        }

        return OperatorAction::query()->create([
            'action' => $action,
            'subject' => $subject,
            'operator' => $operator,
            'reason' => $reason,
        ]);
    }
}
