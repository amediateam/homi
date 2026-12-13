<?php

use Symfony\Component\Finder\Finder;

/** @return list<string> function scopes, with nested functions represented by placeholders in their parent */
function requestDeleteScopes(string $source): array
{
    $scopes = [];
    $parents = [];
    $body = '';
    $depth = 0;
    $functionDepth = null;

    foreach (PhpToken::tokenize($source) as $token) {
        if ($token->is(T_FUNCTION)) {
            $parents[] = [$body.' closure ', $functionDepth];
            $body = '';
            $functionDepth = $depth;

            continue;
        }

        $body .= $token->text;
        if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
            $depth++;
        } elseif ($token->is('}')) {
            $depth--;
        }

        if ($depth === $functionDepth && $token->is(['}', ';'])) {
            $scopes[] = $body;
            [$body, $functionDepth] = array_pop($parents);
        }
    }

    $scopes[] = $body;

    return $scopes;
}

/** @return list<array{site: string, guarded: bool}> */
function requestDeleteSites(string $source): array
{
    $sites = [];
    $models = '(?:ContactRequest|OwnerListing|User)';
    $tables = '(?:contact_requests|owner_listings|users)';
    $tableName = $tables.'(?:\s+as\s+\w+)?';
    $tableArgument = '(?:[\'"]'.$tableName.'[\'"]|\(\s*new\s+'.$models.'\s*(?:\(\s*\))?\s*\)\s*->\s*getTable\(\s*\))';
    $terminal = '(?:delete|deleteQuietly|deleteOrFail|forceDelete|forceDeleteQuietly|truncate)';
    $relations = '(?:ownerListings|ownerListing|contactRequests|users|user|owner|seeker|listing)';
    $direct = [
        '/\b'.$models.'\s*::\s*(?:destroy|forceDestroy|'.$terminal.')\s*\(/i',
        '/\b'.$models.'\s*::[^;{}]*?->'.$terminal.'\s*\(/is',
        '/(?:->|::)table\(\s*'.$tableArgument.'\s*\)[^;{}]*?->'.$terminal.'\s*\(/is',
        '/->'.$relations.'(?:\([^)]*\)[^;{}]*?)?->(?:each->)?'.$terminal.'\s*\(/is',
        '/(?:->|::)(?:delete|statement|unprepared|affectingStatement)\(\s*[\'"].*?\b'.$tables.'\b[^;]*?[\'"]/is',
        '/(?:->|::)select\(\s*[\'"]\s*delete\s+from\s+"?'.$tables.'\b/is',
        '/DB::table\(\$table\)[^;{}]*?->'.$terminal.'\s*\(/is',
    ];

    foreach (requestDeleteScopes($source) as $body) {
        $offsets = [];
        foreach ($direct as $pattern) {
            preg_match_all($pattern, $body, $found, PREG_OFFSET_CAPTURE);
            foreach ($found[0] as [$site, $offset]) {
                $offsets[$offset] = $site;
            }
        }

        preg_match_all('/\$(\w+)\s*=\s*(?:(?:new\s+)?'.$models.'\b|DB::table\(\s*'.$tableArgument.'\s*\))|\b'.$models.'\s+\$(\w+)|foreach\s*\([^{}]*?\b'.$models.'::[^{}]*?\bas\s+\$(\w+)/is', $body, $matches);
        $tracked = array_unique(array_filter([...$matches[1], ...$matches[2], ...$matches[3]]));
        foreach ($tracked as $variable) {
            preg_match_all('/foreach\s*\(\s*\$'.$variable.'\s+as\s+\$(\w+)/i', $body, $aliases);
            array_push($tracked, ...$aliases[1]);
        }
        foreach (array_unique($tracked) as $variable) {
            $receiver = '(?:\(clone\s+\$'.$variable.'\s*\)|\$'.$variable.')';
            preg_match_all('/'.$receiver.'(?:->(?:newQuery|toBase|where\w*|orderBy\w*|get|limit)\([^;{}]*?\))*(?:->each)?->'.$terminal.'\s*\(/is', $body, $found, PREG_OFFSET_CAPTURE);
            foreach ($found[0] as [$site, $offset]) {
                $offsets[$offset] = $site;
            }
        }

        foreach ($offsets as $offset => $site) {
            $before = substr($body, 0, $offset);
            $sites[] = [
                'site' => trim(preg_replace('/\s+/', ' ', $site) ?? $site),
                'guarded' => str_contains($before, '->forRequests('),
            ];
        }
    }

    return $sites;
}

it('finds direct, model, builder, relationship and raw SQL deletes', function (string $expression): void {
    expect(array_column(requestDeleteSites('<?php function a(User $user) { '.$expression.'; }'), 'guarded'))->toBe([false])
        ->and(array_column(requestDeleteSites('<?php function a(User $user) { $redactor->forRequests($ids, $cause); '.$expression.'; }'), 'guarded'))->toBe([true]);
})->with([
    'ContactRequest::query()->whereKey($ids)->delete()',
    'OwnerListing::forceDestroy($ids)',
    'User::whereKey($id)->forceDelete()',
    '$user->forceDelete()',
    '$listing = OwnerListing::query()->first(); $listing->delete()',
    '$request = ContactRequest::find($id); $request->delete()',
    '$user->ownerListings()->delete()',
    '$table = DB::table("users"); $table->whereKey($id)->delete()',
    '$listings = OwnerListing::query()->get(); foreach ($listings as $listing) { $listing->forceDelete(); }',
    'DB::table("contact_requests")->where("id", 1)->delete()',
    'DB::table("users")->truncate()',
    'User::truncate()',
    'DB::delete("delete from contact_requests where id = ?", [$id])',
    'DB::statement("truncate owner_listings")',
    'DB::unprepared("DELETE FROM users")',
    '$user->deleteQuietly()',
    'OwnerListing::whereKey($id)->deleteOrFail()',
    'ContactRequest::query()->get()->each->delete()',
    '$requests = ContactRequest::query()->get(); $requests->each->delete()',
    '$q = ContactRequest::query(); (clone $q)->whereKey($id)->delete()',
    '$request->user->delete()',
    '$request->user()->delete()',
    'DB::affectingStatement("DELETE FROM contact_requests WHERE id = ?", [$id])',
    'DB::table("contact_requests as r")->where("r.id", $id)->delete()',
    '$q = DB::table("contact_requests AS r"); $q->delete()',
    '$q = ContactRequest::query(); $q->delete($id)',
    '$q = ContactRequest::query(); $q->limit(1)->delete()',
    '$q = ContactRequest::query(); $q->where(function ($builder) use ($id) { $builder->whereKey($id); })->delete()',
    '$user->forceDeleteQuietly()',
    'DB::select("DELETE FROM contact_requests WHERE id = ?", [$id])',
    'DB::table((new ContactRequest)->getTable())->delete()',
    '$q = DB::table((new ContactRequest)->getTable()); $q->delete()',
]);

it('calls the owner notice redactor before deletes of contact requests, owner listings and users', function (): void {
    $allowed = [
        "Services/Privacy/Erasers/ContactRequestEraser.php: ContactRequest::query()->where('seeker_id', \$id)->orWhere('owner_id', \$id)->delete(" => 'BotNoticeEraser locks these requests and redacts both sides earlier in the same registry transaction.',
        "Services/Analytics/PartitionManager.php: DB::table(\$table)->where(self::COLUMN, '<', \$cutoff)->delete(" => 'Only the configured analytics partitions reach this query.',
        'Services/Privacy/ErasureService.php: DB::table($table)->where(is_string($entry[\'column\'] ?? null) ? $entry[\'column\'] : \'user_id\', $userId)->delete(' => 'Generic registry deletion; users uses the last strategy and the request and listing entries use custom erasers.',
        'Services/Privacy/ErasureService.php: DB::table($table)->where(\'id\', $userId)->delete(' => 'The registry deletes the users row last, after all three notice/request/listing erasers.',
    ];
    $found = [];
    $unguarded = [];

    $root = dirname(__DIR__, 2).'/';
    $files = Finder::create()->files()->name('*.php')->sortByName()
        ->in([$root.'app', $root.'routes', $root.'database'])->exclude('migrations');

    foreach ($files as $file) {
        foreach (requestDeleteSites(php_strip_whitespace($file->getPathname())) as $site) {
            $path = substr($file->getPathname(), strlen($root));
            $location = (str_starts_with($path, 'app/') ? substr($path, 4) : $path).': '.$site['site'];
            $found[] = $location;
            if (! $site['guarded'] && ! isset($allowed[$location])) {
                $unguarded[] = $location;
            }
        }
    }

    expect($unguarded)->toBe([])
        ->and(implode("\n", $found))->toContain(
            'Services/Privacy/Erasers/ContactRequestEraser.php',
            'Services/Privacy/Erasers/OwnerListingEraser.php',
            'Services/Owner/OwnerRetention.php: ContactRequest::query()',
            'Services/Owner/OwnerRetention.php: $listing->delete(',
            'Services/Owner/OwnerListingService.php: $locked->delete(',
            ...array_keys($allowed),
        );
});
