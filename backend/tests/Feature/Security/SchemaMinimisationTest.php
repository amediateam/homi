<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SchemaRegistry;

/*
 * WP-70, "Tests" row 6 and SEC-REQ-036: no column for a name, a phone, a username, a contact or an address of a person
 * beyond the ones a decision allows. The erasable tables with their exceptions are `PrivacyPromisesTest` ("row 1 …
 * (R6)"), the one list of them; this test scans every other table of the schema, so together they read all of it, and
 * looks in all tables with a user link for the words that list never had to name.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    /**
     * The `table.column` names of the tables that hold one of the words as a whole part.
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    $this->columnsNamed = function (array $tables, string $words): array {
        $found = [];

        foreach ($tables as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                if (preg_match('/(^|_)('.$words.')(_|$)/', $column) === 1) {
                    $found[] = $table.'.'.$column;
                }
            }
        }

        return $found;
    };

    /** The tables `PrivacyPromisesTest` does not read. */
    $this->notErasable = fn (): array => array_values(array_diff(SchemaRegistry::tables(), array_keys(config('erasure.tables'))));
});

it('has no name, phone, username, contact or e-mail column in a table with a user link that no erasure reads', function (): void {
    $linked = array_values(array_intersect(array_keys(SchemaRegistry::userLinked()), ($this->notErasable)()));

    expect($linked)->toEqualCanonicalizing(['media_files', 'support_operators'])
        ->and(($this->columnsNamed)($linked, 'name|phone|username|contact|email|vcard'))->toBe([]);
});

it('has such a column in a table without a user link only where a reason names it', function (): void {
    $exceptions = [
        'channel_listings.contact_username' => 'WP-103: the public contact a channel\'s post names; intake:purge clears it',
        'channel_listings.phone' => 'WP-103: the advertiser\'s number of a public post, encrypted, shown only through POST …/contact; intake:purge clears it',
        'features.name' => 'Pennant: the class name of a feature flag',
        'job_batches.name' => 'the framework\'s label of a job batch',
        'owner_phone_denials.phone_author_key' => 'DEC-77: the keyed hash of a number the operators refuse, never the number',
        'password_reset_tokens.email' => 'starter-kit table of the frozen web UI; no Telegram user has an address',
        'reference_areas.name_ru' => 'WP-96: the name of a district or a zone, not of a person',
        'reference_areas.name_uz' => 'WP-96: the name of a district or a zone, not of a person',
        'reference_areas.name_en' => 'WP-96: the name of a district or a zone, not of a person',
        'reference_cities.name_ru' => 'WP-96: the name of a city or a region, not of a person',
        'reference_cities.name_uz' => 'WP-96: the name of a city or a region, not of a person',
        'reference_cities.name_en' => 'WP-96: the name of a city or a region, not of a person',
        'source_channels.username' => 'WP-103: the public name of a channel, not of a person',
        'sources.name' => 'the name of a listing source, not of a person',
    ];

    expect(($this->columnsNamed)(($this->notErasable)(), 'name|phone|username|contact|email|vcard'))->toEqualCanonicalizing(array_keys($exceptions));
});

it('has no column for a surname, a birthday, a document, an avatar or a home address of a user in any table with a user link but the web session\'s', function (): void {
    expect(($this->columnsNamed)(array_keys(SchemaRegistry::userLinked()), 'surname|firstname|lastname|fullname|nickname|nick|bio|birthday|birthdate|birth|passport|gender|avatar|tel|whatsapp|address|city_of_birth'))
        ->toBe(['sessions.ip_address']);
});

it('finds a new personal column in a new table with a user link', function (string $column): void {
    Schema::create('minimisation_probe', function (Blueprint $table) use ($column): void {
        $table->id();
        $table->foreignId('user_id');
        $table->string($column)->nullable();
    });

    expect(($this->columnsNamed)(array_intersect(array_keys(SchemaRegistry::userLinked()), ($this->notErasable)()), 'name|phone|username|contact|email|vcard'))
        ->toBe(['minimisation_probe.'.$column]);
})->with(['name', 'first_name', 'phone', 'contact_phone', 'username', 'email', 'contact']);
