<?php

/*
|--------------------------------------------------------------------------
| Intake module (ADR-0009): collectors push listings into HOMI
|--------------------------------------------------------------------------
| The contract for a collector is `docs/api/intake.md`; `App\Services\Intake\IntakeItemRules` checks one item against
| the values of this file.
*/

return [

    // Current payload schema version accepted by /api/v1/intake/*; see docs/api/intake.md.
    'schema_version' => 1,

    'batch_max' => 100,

    // The largest body of one push; a longer one answers `413 payload_too_large`.
    'max_body_bytes' => 5 * 1024 * 1024,

    // Sanctum ability granted to collector tokens (intake:token command), and how long a token lives by default.
    'ability' => 'intake:write',
    'token_days' => 365,

    // Lifecycle events a collector may send for an already known listing.
    'event_types' => ['created', 'updated', 'withdrawn', 'duplicate_changed', 'media_added'],

    // Accepted enum values for classification fields (payload v1).
    'deal_types' => ['sale', 'rent', 'buy', 'rent_wanted'],
    'rent_terms' => ['long', 'daily'],
    'property_types' => ['apartment', 'house', 'land', 'commercial', 'room'],
    'currencies' => ['UZS', 'USD', 'EUR'],
    'price_types' => ['fixed', 'from', 'range', 'negotiable_no_price', 'on_request'],
    'contact_roles' => ['owner', 'agent', 'agency', 'unknown'],
    'media_types' => ['photo', 'video'],
    'moderation_statuses' => ['pending', 'needs_review', 'auto_approved', 'approved', 'rejected', 'spam'],
    'lifecycle_statuses' => ['active', 'published', 'sold', 'rented', 'stale', 'withdrawn', 'archived', 'deleted'],

    // Limits of one item.
    'max_text' => 12_000,
    'max_contacts' => 10,
    'max_media' => 30,

    // The first number of a channel listing (WP-103): above every number of the stub catalogue and of the old product,
    // below `owner.native_number_floor`.
    'number_start' => 1_000_000,

    // Days since the last accepted event before the listing leaves the feed.
    'expire_after_days' => 60,

    // How long the text, the phone and the photos of a listing that left the feed are kept (`intake:purge`).
    'purge_after_days' => 90,

    // Normalisation of the stored events runs on this queue.
    'queue' => 'ingest',

    // Collector spellings, after the district codes and translated names have been tried.
    'district_aliases' => [
        'chilanzar' => 'chilonzor',
        'mirabad' => 'mirobod',
        'mirzo-ulugbek' => 'mirzo_ulugbek',
        'almazar' => 'olmazor',
        'shaykhantahur' => 'shayxontohur',
        'shaykhantakhur' => 'shayxontohur',
        'shaikhantakhur' => 'shayxontohur',
        'yakkasaray' => 'yakkasaroy',
        'yangikhayot' => 'yangihayot',
        'yashnabad' => 'yashnobod',
        'yunusabad' => 'yunusobod',
    ],

    'renovations' => [
        'euro' => 'euro', 'euro_remont' => 'euro', 'евроремонт' => 'euro',
        'cosmetic' => 'cosmetic', 'косметический' => 'cosmetic',
        'none' => 'none', 'no_renovation' => 'none', 'без ремонта' => 'none',
        'shell' => 'shell', 'коробка' => 'shell',
    ],

];
