<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\OperatorActionFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One operator action of the append-only audit (WP-57, G6), written only by `App\Services\Audit\OperatorAudit`. No
 * user id; retention `kept`. No seeder: an audit log has no seed data.
 *
 * @property string $id
 * @property string $action
 * @property string $subject
 * @property string $operator
 * @property string|null $reason
 * @property CarbonImmutable $created_at
 */
class OperatorAction extends Model
{
    /** @use HasFactory<OperatorActionFactory> */
    use HasFactory;

    use HasUlids;

    public const UPDATED_AT = null;

    protected $fillable = ['action', 'subject', 'operator', 'reason'];

    /** The audit is append-only: a model update or delete is refused. */
    protected static function booted(): void
    {
        static::updating(static fn (): never => throw new LogicException('The operator audit is append-only.'));
        static::deleting(static fn (): never => throw new LogicException('The operator audit is append-only.'));
    }

    public static function validOperator(string $operator): bool
    {
        return self::validText($operator, 64);
    }

    public static function validReason(string $reason): bool
    {
        return self::validText($reason, 255);
    }

    private static function validText(string $text, int $max): bool
    {
        return trim($text) !== '' && mb_check_encoding($text, 'UTF-8') && mb_strlen($text) <= $max
            && preg_match('/[[:cntrl:]]/', $text) !== 1;
    }
}
