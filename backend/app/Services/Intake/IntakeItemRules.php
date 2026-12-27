<?php

namespace App\Services\Intake;

use App\Enums\IntakeEventType;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The fields of one pushed listing (WP-102, `docs/api/intake.md`). Every event but `withdrawn` carries the whole listing
 * as it is now, so HOMI never needs an earlier event to read a later one. Unknown fields are allowed and kept.
 */
final class IntakeItemRules
{
    public const string EXTERNAL_ID = '[A-Za-z0-9._:-]{1,64}';

    /**
     * @param  array<array-key, mixed>  $item
     * @return array<string, list<string>> field => messages, empty for a valid item
     */
    public static function errors(#[\SensitiveParameter] array $item): array
    {
        $rules = self::identity();

        if (($item['event'] ?? null) !== IntakeEventType::Withdrawn->value) {
            $rules += self::listing(data_get($item, 'post.message_id'));
        }

        /** @var array<string, list<string>> $errors */
        $errors = Validator::make($item, $rules)->errors()->toArray();

        return $errors;
    }

    /** @return array<string, list<mixed>> */
    private static function identity(): array
    {
        return [
            'event' => ['required', 'string', Rule::in(Config::array('intake.event_types'))],
            'external_id' => ['required', 'string', 'regex:/^'.self::EXTERNAL_ID.'$/D'],
            'source_version' => ['required', 'integer', 'min:1'],
            'occurred_at' => ['nullable', 'date'],
            'lifecycle_status' => ['nullable', 'string', Rule::in(Config::array('intake.lifecycle_statuses'))],
        ];
    }

    /** @return array<string, list<mixed>> */
    private static function listing(#[\SensitiveParameter] mixed $messageId): array
    {
        $messageId = filter_var($messageId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $messageIdPattern = $messageId === false ? '[0-9]+' : '0*'.$messageId;

        return [
            'moderation_status' => ['nullable', 'string', Rule::in(Config::array('intake.moderation_statuses'))],

            'post' => ['required', 'array'],
            'post.channel' => ['required', 'array'],
            'post.channel.tg_id' => ['required', 'integer'],
            'post.channel.username' => ['nullable', 'string', 'regex:/^[A-Za-z][A-Za-z0-9_]{3,31}$/D'],
            'post.channel.title' => ['nullable', 'string', 'max:255'],
            'post.message_id' => ['required', 'integer', 'min:1'],
            'post.segment_index' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'post.url' => ['nullable', 'string', 'max:255', 'regex:~\Ahttps://t\.me/(?:[A-Za-z][A-Za-z0-9_]{3,31}|c/[0-9]+)/(?:[0-9]+/)?'.$messageIdPattern.'\z~'],
            'post.posted_at' => ['required', 'date'],
            'post.edited_at' => ['nullable', 'date'],

            'text' => ['present', 'nullable', 'string', 'max:'.Config::integer('intake.max_text')],
            'language' => ['nullable', 'string', 'max:16'],

            'deal_type' => ['required', 'string', Rule::in(Config::array('intake.deal_types'))],
            'rent_term' => ['nullable', 'required_if:deal_type,rent', 'string', Rule::in(Config::array('intake.rent_terms'))],
            'property_type' => ['required', 'string', Rule::in(Config::array('intake.property_types'))],
            'rooms' => ['nullable', 'integer', 'between:0,100'],
            'area_total_m2' => ['nullable', 'numeric', 'between:1,1000000'],
            'area_living_m2' => ['nullable', 'numeric', 'between:1,1000000'],
            'area_land_sotka' => ['nullable', 'numeric', 'between:0.01,1000000'],
            'floor' => ['nullable', 'integer', 'between:-5,200'],
            'floors_total' => ['nullable', 'integer', 'between:1,200'],
            'condition' => ['nullable', 'string', 'max:64'],
            'building_type' => ['nullable', 'string', 'max:64'],
            'has_furniture' => ['nullable', 'boolean'],
            'has_appliances' => ['nullable', 'boolean'],
            'pets' => ['nullable', 'boolean'],

            'price' => ['nullable', 'array'],
            'price.amount_minor' => ['nullable', 'required_if:price.type,fixed,from,range', 'integer', 'min:1', 'max:1000000000000000'],
            'price.currency' => ['nullable', 'required_with:price.amount_minor', 'string', Rule::in(Config::array('intake.currencies'))],
            'price.type' => ['required_with:price', 'string', Rule::in(Config::array('intake.price_types'))],
            'price.negotiable' => ['nullable', 'boolean'],

            'location' => ['nullable', 'array'],
            'location.city' => ['nullable', 'string', 'max:64'],
            'location.district' => ['nullable', 'string', 'max:64'],
            'location.landmark' => ['nullable', 'string', 'max:255'],
            'location.lat' => ['nullable', 'required_with:location.lng', 'numeric', 'between:-90,90'],
            'location.lng' => ['nullable', 'required_with:location.lat', 'numeric', 'between:-180,180'],

            'contacts' => ['nullable', 'array', 'list', 'max:'.Config::integer('intake.max_contacts')],
            'contacts.*' => ['array'],
            'contacts.*.phone' => ['nullable', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/D'],
            'contacts.*.role' => ['nullable', 'string', Rule::in(Config::array('intake.contact_roles'))],
            'contacts.*.telegram_username' => ['nullable', 'string', 'regex:/^[A-Za-z][A-Za-z0-9_]{3,31}$/D'],
            'contacts.*.is_primary' => ['nullable', 'boolean'],

            'media' => ['nullable', 'array', 'list', 'max:'.Config::integer('intake.max_media')],
            'media.*' => ['array'],
            'media.*.type' => ['required', 'string', Rule::in(Config::array('intake.media_types'))],
            'media.*.url' => ['required', 'string', 'url:https', 'max:2048'],
            'media.*.sha256' => ['nullable', 'string', 'regex:/^[0-9a-f]{64}$/D'],
            'media.*.order' => ['nullable', 'integer', 'min:0', 'max:1000'],

            'duplicate' => ['nullable', 'array'],
            'duplicate.group' => ['nullable', 'string', 'max:64'],
            'duplicate.master_external_id' => ['nullable', 'string', 'regex:/^'.self::EXTERNAL_ID.'$/D'],
        ];
    }
}
