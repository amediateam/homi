<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\SupportRelayFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Maps a relayed message or header in an operator's private chat back to its support thread.
 *
 * @property int $id
 * @property int $thread_id
 * @property int $operator_chat_id
 * @property int $operator_message_id
 * @property int|null $source_update_id
 * @property string|null $purpose
 * @property CarbonImmutable $created_at
 */
final class SupportRelay extends Model
{
    /** @use HasFactory<SupportRelayFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['thread_id', 'operator_chat_id', 'operator_message_id', 'source_update_id', 'purpose', 'created_at'];
}
