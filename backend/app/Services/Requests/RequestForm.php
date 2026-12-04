<?php

namespace App\Services\Requests;

use App\Enums\RequestWho;
use App\Http\Requests\Api\V1\Listings\StoreContactRequestRequest;

/**
 * The seeker's answers of the request sheet (WP-80, BR-API-183): who and how many, when and a message. The raw
 * `init_data` is not part of it: it goes to `SeekerFirstName` and nowhere else.
 */
final readonly class RequestForm
{
    public function __construct(
        public RequestWho $who,
        public int $people,
        public ?string $moveIn,
        public ?string $message,
    ) {}

    public static function fromRequest(StoreContactRequestRequest $request): self
    {
        $text = static fn (string $key): ?string => is_string($value = $request->validated($key)) && trim($value) !== '' ? trim($value) : null;

        return new self(
            who: $request->enum('who', RequestWho::class) ?? RequestWho::One,
            people: $request->integer('people'),
            moveIn: $text('move_in'),
            message: $text('message'),
        );
    }
}
