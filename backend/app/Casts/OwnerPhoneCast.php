<?php

namespace App\Casts;

use App\Services\Owner\OwnerPhone;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * `owner_listings.phone` as an `OwnerPhone` (WP-84 part B, DEC-72): the column holds the E.164 number in plain text, the
 * model holds an object that prints as `[hidden]`. Only an `OwnerPhone` or `null` is written, so no plain number passes
 * through a setter.
 *
 * @implements CastsAttributes<OwnerPhone|null, mixed>  the setter takes anything and refuses all but an `OwnerPhone`
 */
class OwnerPhoneCast implements CastsAttributes
{
    /** @param  array<string, mixed>  $attributes */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?OwnerPhone
    {
        return is_string($value) && $value !== '' ? OwnerPhone::stored($value) : null;
    }

    /** @param  array<string, mixed>  $attributes */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! $value instanceof OwnerPhone) {
            throw new InvalidArgumentException("The value of [{$key}] must be an owner phone.");
        }

        return $value->reveal();
    }
}
