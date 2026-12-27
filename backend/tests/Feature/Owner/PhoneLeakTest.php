<?php

use App\Events\Owner\OwnerListingPublished;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\User;
use App\Services\Owner\OwnerPhone;
use App\Services\Owner\PhoneWindow;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Finder\Finder;
use Tests\Support\DatabaseScan;
use Tests\Support\OwnerPhotoBytes;

/*
 * WP-84 part B, SEC-REQ-051 / DEC-72: the owner's number leaves the column only through `phoneForOwnerView()` and
 * `phoneForDisclosure()`. The scan of `app/` pins every read of a `phone` property or key and every call of `reveal(`
 * to the files below, so a new one fails here and is reviewed; the flow test drives a confirmation, a publish and a
 * show and finds no digit run of the number in the log, the queued payloads or any other column of the database —
 * the update ledger (`telegram_updates`) and the action log of the analytics (`user_action_log`) among them; the
 * queued payloads hold any `CapturePostHogEvents`. Nothing of the owner flow writes either table yet: the webhook is a
 * stub and the bot's contact branch is WP-88's.
 */

const LEAK_PHONE = '+998937182645';

/** @return list<string> the digit runs of the number a leak would show, with separators between digits removed */
function leakNeedles(): array
{
    return ['998937182645', '937182645', '7182645'];
}

function leakFound(string $haystack): bool
{
    $joined = (string) preg_replace('/(?<=\d)[\s\-().]+(?=\d)/', '', $haystack);

    return array_any(leakNeedles(), fn (string $needle): bool => str_contains($haystack, $needle) || str_contains($joined, $needle));
}

it('reads the owner number only on its paths, and calls reveal() nowhere else', function (): void {
    $patterns = [
        'reveal' => '/->reveal\(/',
        'phone property' => '/->phone\b/',
        'phone key' => '/\[\s*[\'"]phone[\'"]\s*\]|(?:getAttribute|getRawOriginal|getOriginal|getAttributeValue)\(\s*[\'"]phone[\'"]/',
        'raw column' => '/(?:pluck|value)\(\s*[\'"](?:owner_listings\.)?phone[\'"]|->select\([^)]*[\'"](?:owner_listings\.)?phone[\'"]|DB::table\(\s*[\'"]owner_listings[\'"]\)/',
    ];
    $expected = [
        'reveal' => [
            'app/Casts/OwnerPhoneCast.php' => 1, // the cast writes the column
            'app/Console/Commands/Owner/NamesOwnerPhone.php' => 1, // the author key of the number an operator types
            'app/Models/OwnerListing.php' => 2, // phoneForOwnerView(), phoneForDisclosure()
            'app/Services/Owner/OwnerPhone.php' => 3, // its own checks and comparison
            'app/Services/Owner/PhoneWindow.php' => 1, // the author key of a confirmed number
        ],
        'phone property' => [
            'app/Models/OwnerListing.php' => 3, // hasPhone() and the two paths
            // The contact object every source answers (since WP-85 the owner's number too, read by NativeContact), not
            // the owner column:
            'app/Http/Controllers/Pages/CallPageController.php' => 1,
            'app/Http/Resources/Api/V1/ContactResource.php' => 1,
            'app/Services/Listings/ContactService.php' => 3,
            'app/Services/Sources/Legacy/LegacyContact.php' => 8,
            // A channel listing's number (WP-103): its author key at publication; the contact, and the label of a
            // blocked author, which holds the last two digits.
            'app/Services/Intake/ChannelListingWriter.php' => 2,
            'app/Services/Listings/Channel/ChannelListingSource.php' => 2,
            'app/Services/Sources/Legacy/LegacyListingSource.php' => 2,
            'app/Services/Sources/Legacy/Translators/ListingDetailsTranslator.php' => 1,
        ],
        'phone key' => [
            'app/Services/Owner/PhoneWindow.php' => 1, // a refused new number puts the old one back, as an OwnerPhone
            // Legacy and stub cards, not the owner column:
            'app/Services/Listings/AuthorKey.php' => 1,
            // The number a collector pushed (WP-103), and the one query that reads it:
            // Only turned into author keys, for the list of removed phones (WP-105):
            'app/Services/Intake/ChannelPrivacy.php' => 1,
            'app/Services/Intake/ListingNormaliser.php' => 2,
            'app/Services/Listings/Channel/ChannelListingSource.php' => 1,
            'app/Services/Sources/Legacy/LegacyContact.php' => 1,
            'app/Services/Sources/Legacy/LegacyFakeServer.php' => 1,
            'app/Services/Sources/Legacy/Translators/ListingDetailsTranslator.php' => 1,
            'app/Services/Sources/Stub/StubListingSource.php' => 2,
        ],
        // The owner's column read past the cast (the base query, a plucked or selected column): none. The one here selects
        // a channel listing's encrypted number through its model, for `contact()` (WP-103).
        'raw column' => ['app/Services/Listings/Channel/ChannelListingSource.php' => 1],
    ];
    $found = array_fill_keys(array_keys($patterns), []);

    foreach (Finder::create()->files()->in(base_path('app'))->name('*.php') as $file) {
        $path = 'app/'.str_replace('\\', '/', $file->getRelativePathname());

        foreach ($patterns as $name => $pattern) {
            $count = preg_match_all($pattern, $file->getContents());

            if ($count > 0) {
                $found[$name][$path] = $count;
            }
        }
    }

    foreach ($found as $name => $files) {
        ksort($files);
        ksort($expected[$name]);
        expect($files)->toBe($expected[$name], "The {$name} reads changed: review each new one against DEC-72, then update this list.");
    }
});

it('discloses the owner number to a seeker through NativeContact only (WP-85)', function (): void {
    $callers = [];

    foreach (Finder::create()->files()->in(base_path('app'))->name('*.php') as $file) {
        $count = preg_match_all('/->phoneForDisclosure\(/', $file->getContents());

        if ($count > 0) {
            $callers['app/'.str_replace('\\', '/', $file->getRelativePathname())] = $count;
        }
    }

    expect($callers)->toBe(['app/Services/Requests/NativeContact.php' => 1]);
});

it('prints the number as [hidden] in every form a string or a dump takes', function (): void {
    $phone = OwnerPhone::stored(LEAK_PHONE);

    expect((string) $phone)->toBe('[hidden]')
        ->and(json_encode($phone))->toBe('"[hidden]"')
        ->and(leakFound(print_r($phone, true).var_export($phone, true).serialize($phone).json_encode(['p' => $phone])))->toBeFalse();
});

it('leaves no digit run of the number in the log, the queued payloads or another column after a confirmation, a publish and a show', function (): void {
    ini_set('zend.exception_ignore_args', '0');
    Queue::fake();
    Storage::fake('local');
    Storage::fake('public');
    Event::fake([OwnerListingPublished::class]);
    config(['contacts.author_key_secret' => str_repeat('k', 32), 'media.disks.private' => 'local', 'media.disks.public' => 'public', 'logging.default' => 'null']);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });
    $user = User::factory()->create(['telegram_user_id' => 7000700]);
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    $draft = OwnerListing::factory()->for($user)->filled()->create();
    Storage::disk('local')->put('originals/'.$draft->id.'.jpg', OwnerPhotoBytes::jpeg());
    OwnerListingPhoto::factory()->for($draft, 'listing')->create(['position' => 1, 'original_path' => 'originals/'.$draft->id.'.jpg']);

    $this->postJson("/api/v1/owner/listings/{$draft->id}/phone-request")->assertOk();
    expect(app(PhoneWindow::class)->accept(7000700, 7000700, OwnerPhone::fromContact(LEAK_PHONE) ?? throw new LogicException))->not->toBeNull();
    $this->postJson("/api/v1/owner/listings/{$draft->id}/publish")->assertOk()->assertJsonPath('data.status', 'active');
    $this->getJson("/api/v1/owner/listings/{$draft->id}")->assertOk()->assertJsonPath('data.phone_set', true);

    config(['contacts.author_key_secret' => '']);
    $trace = '';

    try {
        app(PhoneWindow::class)->accept(7000700, 7000700, OwnerPhone::fromContact(LEAK_PHONE) ?? throw new LogicException);
    } catch (Throwable $failed) {
        $trace = $failed->getTraceAsString();
    }

    $payloads = collect(Queue::pushedJobs())->flatten()->map(fn (mixed $job): string => serialize($job))->implode("\n");
    $columns = array_values(array_filter(DatabaseScan::find(leakNeedles()), fn (string $hit): bool => ! str_starts_with($hit, 'owner_listings.phone ')));

    expect(leakFound(implode("\n", $logged)))->toBeFalse()
        ->and($payloads)->not->toBe('')->and(leakFound($payloads))->toBeFalse()
        ->and($columns)->toBe([])
        ->and(array_column(Schema::getTables(), 'name'))->toContain('telegram_updates', 'user_action_log')
        ->and(leakFound($trace))->toBeFalse();
});
