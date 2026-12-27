<?php

use App\Models\Source;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryModel;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\Watchers\RequestWatcher;
use Tests\Support\IntakeApi;

it('keeps intake requests out of Telescope even when all requests are recorded', function (): void {
    config(['telescope.record_all' => true]);
    $source = Source::factory()->create();
    $item = IntakeApi::intakeItem();
    $watcher = new RequestWatcher;
    $watcher->register(app());
    Telescope::startRecording(loadMonitoredTags: false);

    try {
        IntakeApi::pushIntake($source, [$item])->assertAccepted();
        IntakeApi::pushIntake($source, [$item], null)->assertUnprocessable();

        app('auth')->forgetGuards();
        $this->withToken($source->createToken('collector', ['intake:write'])->plainTextToken)
            ->getJson('/api/v1/intake/listings/'.$item['external_id'])->assertOk();
        $this->getJson('/api/v1/cities')->assertOk();
        Telescope::store(app(EntriesRepository::class));
    } finally {
        Telescope::stopRecording();
        Telescope::flushEntries();
    }

    $uris = EntryModel::query()->where('type', EntryType::REQUEST)->get()
        ->map(fn (EntryModel $entry): mixed => $entry->getAttribute('content')['uri'])->all();

    expect($uris)->toBe(['/api/v1/cities']);
});
