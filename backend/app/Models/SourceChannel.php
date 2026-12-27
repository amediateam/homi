<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\SourceChannelFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A public Telegram channel whose posts a collector pushes (WP-103). `city` is taken for a post that names none;
 * `opted_out_at` keeps the channel out for good.
 *
 * @property int|null $source_id the collector that named the channel first; only it renames it
 * @property int $id
 * @property int $tg_id
 * @property string|null $username lower-cased, without `@`
 * @property string|null $title
 * @property string|null $city
 * @property CarbonImmutable|null $opted_out_at
 */
class SourceChannel extends Model
{
    /** @use HasFactory<SourceChannelFactory> */
    use HasFactory;

    protected $fillable = ['tg_id', 'username', 'title', 'city', 'opted_out_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['tg_id' => 'integer', 'opted_out_at' => 'immutable_datetime'];
    }
}
