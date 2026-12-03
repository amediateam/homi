<?php

namespace Database\Factories;

use App\Enums\Privacy\PostHogDeletionStatus;
use App\Models\ErasureRequest;
use App\Services\Privacy\SubjectKey;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An erasure made by the bot an hour ago under the subject key in use, its PostHog deletion done, of a subject that was not blocked. The hash is a
 * random 64-hex value, not the HMAC of any Telegram id; `subject()` sets a real one.
 *
 * @extends Factory<ErasureRequest>
 */
class ErasureRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'subject_hash' => hash('sha256', $this->faker->unique()->uuid()),
            'key_id' => fn (): ?string => SubjectKey::keyId(),
            'source' => 'bot',
            'requested_at' => now()->subHour(),
            'db_erased_at' => now()->subHour(),
            'blocked_at' => null,
            'posthog_status' => PostHogDeletionStatus::Done,
            'posthog_pending' => null,
            'posthog_done_at' => now()->subHour(),
        ];
    }

    public function subject(string $subjectHash): static
    {
        return $this->state(fn (): array => ['subject_hash' => $subjectHash]);
    }

    public function blocked(): static
    {
        return $this->state(fn (): array => ['blocked_at' => now()->subHour()]);
    }

    /** @param  list<string>  $distinctIds */
    public function pending(array $distinctIds, PostHogDeletionStatus $status = PostHogDeletionStatus::Pending): static
    {
        return $this->state(fn (): array => ['posthog_status' => $status, 'posthog_pending' => $distinctIds, 'posthog_done_at' => null]);
    }
}
