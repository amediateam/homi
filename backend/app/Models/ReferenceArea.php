<?php

namespace App\Models;

use Database\Factories\ReferenceAreaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A district or a zone of a city of HOMI's reference data (WP-96).
 *
 * @property int $id
 * @property int $reference_city_id
 * @property string $kind
 * @property string $code
 * @property string $name_ru
 * @property string $name_uz
 * @property string $name_en
 * @property int $position
 */
class ReferenceArea extends Model
{
    /** @use HasFactory<ReferenceAreaFactory> */
    use HasFactory;

    public const string DISTRICT = 'district';

    public const string ZONE = 'zone';

    protected $fillable = ['reference_city_id', 'kind', 'code', 'name_ru', 'name_uz', 'name_en', 'position'];

    /** @return BelongsTo<ReferenceCity, $this> */
    public function city(): BelongsTo
    {
        return $this->belongsTo(ReferenceCity::class, 'reference_city_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['reference_city_id' => 'integer', 'position' => 'integer'];
    }
}
