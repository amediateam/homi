<?php

use Symfony\Component\Finder\Finder;

/*
 * WP-89, P17: every code path in `app/` that deletes `contact_requests` rows, directly or through the `owner_listings`
 * cascade, calls the owner notice redactor first, in the same function body. A delete whose body has no
 * `->forRequests(` (or, in `ContactRequestEraser`, the `SeekerNoticeEraser` call `->notices->erase(`) before it fails
 * here. The `users` cascade is covered by the erasure registry's order (`NoticeRedactionTest`).
 */

/**
 * The deletes of requests or owner listings in a stripped PHP source, each with whether a redactor call precedes it in
 * the same function body (closures are bodies of their own).
 *
 * @return list<array{site: string, guarded: bool}>
 */
function requestDeleteSites(string $source): array
{
    $sites = [];
    $direct = [
        '/ContactRequest::(?:query\(\)[^;]*?->delete\(|destroy\()/s',
        '/OwnerListing::(?:query\(\)[^;]*?->delete\(|destroy\()/s',
        '/DB::table\(\s*[\'"](?:contact_requests|owner_listings)[\'"]\s*\)[^;]*?->delete\(/s',
        '/->(?:ownerListings|contactRequests)\(\)[^;]*?->delete\(/s',
    ];

    foreach (preg_split('/\bfunction\b/', $source) ?: [] as $body) {
        $offsets = [];
        foreach ($direct as $pattern) {
            preg_match_all($pattern, $body, $found, PREG_OFFSET_CAPTURE);
            foreach ($found[0] as [$text, $offset]) {
                $offsets[$offset] = $text;
            }
        }

        preg_match_all('/\$(\w+)\s*=\s*OwnerListing::|foreach\s*\(\s*OwnerListing::[^{]*?\bas\s+\$(\w+)/s', $body, $listings);
        foreach (array_filter([...$listings[1], ...$listings[2]]) as $variable) {
            preg_match_all('/\$'.$variable.'->delete\(/', $body, $found, PREG_OFFSET_CAPTURE);
            foreach ($found[0] as [$text, $offset]) {
                $offsets[$offset] = $text;
            }
        }

        foreach ($offsets as $offset => $text) {
            $before = substr($body, 0, $offset);
            $sites[] = [
                'site' => trim(preg_replace('/\s+/', ' ', $text) ?? $text),
                'guarded' => str_contains($before, '->forRequests(') || str_contains($before, '->notices->erase('),
            ];
        }
    }

    return $sites;
}

it('finds an unguarded delete and accepts a guarded one', function (): void {
    $unguarded = '<?php function a() { ContactRequest::query()->where("owner_listing_id", 1)->delete(); }'
        .' function b() { $listing = OwnerListing::query()->first(); $listing->delete(); }'
        .' function c() { DB::table("contact_requests")->where("id", 1)->delete(); }';
    $guarded = '<?php function a() { $this->redactor->forRequests($ids, $cause); ContactRequest::query()->whereKey($ids)->delete(); }';

    expect(array_column(requestDeleteSites($unguarded), 'guarded'))->toBe([false, false, false])
        ->and(array_column(requestDeleteSites($guarded), 'guarded'))->toBe([true]);
});

it('calls the owner notice redactor before every delete of contact requests or owner listings in app', function (): void {
    $found = [];

    foreach (Finder::create()->files()->name('*.php')->in(__DIR__.'/../../app') as $file) {
        foreach (requestDeleteSites(php_strip_whitespace($file->getPathname())) as $site) {
            $found[] = $file->getRelativePathname().': '.$site['site'];

            expect($site['guarded'])->toBeTrue("{$file->getRelativePathname()} deletes without the redactor: {$site['site']}");
        }
    }

    expect(count($found))->toBeGreaterThanOrEqual(5)
        ->and(implode("\n", $found))->toContain(
            'Services/Privacy/Erasers/ContactRequestEraser.php',
            'Services/Privacy/Erasers/OwnerListingEraser.php',
            'Services/Owner/OwnerRetention.php: ContactRequest::query()',
            'Services/Owner/OwnerRetention.php: $listing->delete(',
            'Services/Owner/OwnerListingService.php: $locked->delete(',
        );
});
