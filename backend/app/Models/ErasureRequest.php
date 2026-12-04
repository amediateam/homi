<?php

namespace App\Models;

use App\Enums\Privacy\PostHogDeletionStatus;
use Carbon\CarbonImmutable;
use Database\Factories\ErasureRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A row of the erasure ledger `erasure_requests` (WP-47): one erased subject, keyed by the HMAC of its Telegram id
 * (`App\Services\Privacy\SubjectKey`), never by a Telegram id or a user id. Written only by
 * `App\Services\Privacy\ErasureService` and `App\Jobs\Privacy\RequestPostHogPersonDeletion`; read by
 * `App\Services\Identity\UserResolver` for the blocks that survive an erasure (DEC-116 `blocked_at`, DEC-125
 * `requests_blocked_at`) and by `App\Services\Requests\RequestAnswers` for the owners' marks that count towards its
 * warning (DEC-125 `seeker_marks`: the Unix times of the realtor or late marks of the warning's window, no owner).
 *
 * `posthog_pending` holds the analytics distinct ids whose PostHog deletion is not confirmed yet, encrypted with the
 * application key; it is null once PostHog took their second deletion (`posthog_first_pass_at` is the first one's
 * time). `key_id` names the `ERASURE_SUBJECT_KEY` that made the hash (`SubjectKey::keyId()`).
 *
 * @property int $id
 * @property string $subject_hash
 * @property string|null $key_id
 * @property string $source
 * @property CarbonImmutable $requested_at
 * @property CarbonImmutable $db_erased_at
 * @property CarbonImmutable|null $blocked_at
 * @property CarbonImmutable|null $requests_blocked_at
 * @property list<int>|null $seeker_marks
 * @property PostHogDeletionStatus $posthog_status
 * @property list<string>|null $posthog_pending
 * @property CarbonImmutable|null $posthog_first_pass_at
 * @property CarbonImmutable|null $posthog_done_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ErasureRequest extends Model
{
    /** @use HasFactory<ErasureRequestFactory> */
    use HasFactory;

    protected $fillable = [
        'subject_hash', 'key_id', 'source', 'requested_at', 'db_erased_at', 'blocked_at', 'requests_blocked_at', 'seeker_marks',
        'posthog_status', 'posthog_pending',
        'posthog_first_pass_at', 'posthog_done_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'requested_at' => 'immutable_datetime',
            'db_erased_at' => 'immutable_datetime',
            'blocked_at' => 'immutable_datetime',
            'requests_blocked_at' => 'immutable_datetime',
            'seeker_marks' => 'array',
            'posthog_status' => PostHogDeletionStatus::class,
            'posthog_pending' => 'encrypted:array',
            'posthog_first_pass_at' => 'immutable_datetime',
            'posthog_done_at' => 'immutable_datetime',
        ];
    }

    /** Whether the subject of the hash was blocked at its last erasure (DEC-116). */
    public static function blockedSubject(string $subjectHash): bool
    {
        return self::query()->where('subject_hash', $subjectHash)->whereNotNull('blocked_at')->exists();
    }
}
