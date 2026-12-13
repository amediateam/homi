<?php

namespace App\Models;

use App\Enums\Delivery\BroadcastStatus;
use Carbon\CarbonImmutable;
use Database\Factories\BroadcastFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $audience
 * @property array{ru: string, uz: string, en: string} $texts
 * @property string $created_by
 * @property int|null $dry_run_count
 * @property string|null $confirm_token_hash
 * @property CarbonImmutable|null $confirm_token_expires_at
 * @property CarbonImmutable|null $confirmed_at
 * @property BroadcastStatus $status
 * @property int $dispatch_generation
 * @property int $dispatch_cursor
 */
class Broadcast extends Model
{
    /** @use HasFactory<BroadcastFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'audience', 'texts', 'created_by', 'dry_run_count', 'confirm_token_hash', 'confirm_token_expires_at',
        'confirmed_at', 'status', 'dispatch_generation', 'dispatch_cursor',
    ];

    protected $attributes = [
        'status' => BroadcastStatus::Draft->value,
        'dispatch_generation' => 0,
        'dispatch_cursor' => 0,
    ];

    protected $hidden = ['texts', 'confirm_token_hash'];

    /** @return HasMany<BroadcastRecipient, $this> */
    public function recipients(): HasMany
    {
        return $this->hasMany(BroadcastRecipient::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'texts' => 'array',
            'dry_run_count' => 'integer',
            'confirm_token_expires_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'status' => BroadcastStatus::class,
            'dispatch_generation' => 'integer',
            'dispatch_cursor' => 'integer',
        ];
    }
}
