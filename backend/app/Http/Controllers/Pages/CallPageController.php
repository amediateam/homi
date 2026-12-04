<?php

namespace App\Http\Controllers\Pages;

use App\Exceptions\ApiException;
use App\Exceptions\Listings\ContactUnavailable;
use App\Exceptions\Sources\SourceNotFound;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Listings\CallLinkClaims;
use App\Services\Listings\CallLinkService;
use App\Services\Listings\ListingNumber;
use App\Services\Requests\NativeContact;
use App\Services\Sources\Data\ListingContact;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /call/{token}` (WP-43, RES-005, KV-BE-037, SEC-REQ-026): HOMI's call page of variant A, opened in the external
 * browser from a link of `POST …/contact` (no Telegram launch data, no session, no cookie; the token is the only
 * credential). Opening it is not a second disclosure: its token was issued by one.
 *
 * | Case                                                        | Answer                                        |
 * | ----------------------------------------------------------- | --------------------------------------------- |
 * | valid token, the listing has a phone                        | `200` `call/show`: HOMI's name, the listing's title (masked), the number and one `tel:` link |
 * | expired (more than 60 s after `x`)                          | `410` `call/expired`, in the token's language |
 * | bad signature, unknown listing, no phone, erased user       | `404` `call/missing`                           |
 * | the listing source cannot answer                            | `503` `call/unavailable`                       |
 * | more than 30 pages a minute from one address (`call-page`)  | `429` `call/unavailable`                       |
 *
 * HOMI's own listing (`ListingNumber::isNative()`, WP-85) is read through `NativeContact` with its mode rule for the
 * token's user instead, on every visit. Any other number comes from `ListingSource::contact()` and then the title from
 * `ListingSource::preview()` on every visit,
 * so a withdrawn listing is `404` at once and a token for one listing never shows another; in that order a cold page
 * costs legacy one card read (the contact entry's refill caches the card, whose preview the title then reads). Both
 * are read in `SourceContext::foreground()` of the token's language: no user and no scenario, as a system context —
 * the page applies no overlay, records no view and reads nothing personal — but a person waits, so its legacy calls
 * wait for the outbound limiter as a user's do instead of taking only the background share. The drivers are chosen
 * for the token's user, so the page reads the source the link was issued from. Every answer carries `HEADERS`. The
 * page is rendered to a string, so no view data (the number) reaches Telescope's request entry, which
 * `TelescopeServiceProvider` drops anyway.
 */
class CallPageController extends Controller
{
    /** The headers of every answer of the call page. */
    public const array HEADERS = [
        'X-Robots-Tag' => 'noindex',
        'Cache-Control' => 'no-store',
        'Referrer-Policy' => 'no-referrer',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __invoke(Request $request, #[\SensitiveParameter] string $token, CallLinkService $links, SourceManager $sources, NativeContact $native): Response
    {
        $claims = $links->verify($token);

        if ($claims === null) {
            return self::page('call.missing', 404, SourceContext::localeOf($request));
        }

        if ($claims->expired()) {
            return self::page('call.expired', 410, $claims->locale);
        }

        return $this->callPage($claims, $sources, $native);
    }

    /**
     * A page of the call link, with the headers of the call page.
     *
     * @param  view-string  $view  one of `call/*`
     * @param  array<string, mixed>  $data
     * @param  array<string, string|int>  $headers  added to `HEADERS` (a limiter's `Retry-After`)
     */
    public static function page(string $view, int $status, string $locale, #[\SensitiveParameter] array $data = [], array $headers = []): Response
    {
        $html = view($view, ['locale' => $locale] + $data)->render();

        return new Response($html, $status, ['Content-Type' => 'text/html; charset=UTF-8'] + self::HEADERS + $headers);
    }

    private function callPage(CallLinkClaims $claims, SourceManager $sources, NativeContact $native): Response
    {
        $user = User::query()->find($claims->userId);

        if (! $user instanceof User) {
            return self::page('call.missing', 404, $claims->locale);
        }

        try {
            [$contact, $title] = ListingNumber::isNative($claims->number)
                ? self::native($claims, $user, $native)
                : self::sourced($claims, $user, $sources);
        } catch (SourceNotFound|ContactUnavailable) {
            return self::page('call.missing', 404, $claims->locale);
        } catch (ApiException) {
            return self::page('call.unavailable', 503, $claims->locale);
        }

        $phone = $contact->phone;

        if ($phone === null || preg_match('/^\+\d{8,15}$/', $phone) !== 1) {
            return self::page('call.missing', 404, $claims->locale);
        }

        return self::page('call.show', 200, $claims->locale, [
            'title' => $title,
            'phone' => $phone,
            'display' => $contact->phoneDisplay ?? $phone,
        ]);
    }

    /**
     * A legacy (or stub) listing: the number from `ListingSource::contact()`, then the title from its preview.
     *
     * @return array{0: ListingContact, 1: string}
     */
    private static function sourced(CallLinkClaims $claims, User $user, SourceManager $sources): array
    {
        $drivers = new SourceContext($claims->locale, 'USD', $user);
        $page = SourceContext::foreground($claims->locale);
        $contact = $sources->listings('source.listings.contact', $drivers)->source->contact($claims->number, $page);

        return [$contact, $sources->listings('source.listings.card', $drivers)->source->preview($claims->number, $page)->title];
    }

    /**
     * HOMI's own listing (WP-85): `NativeContact::forCaller()` for the token's user on every visit — so a let or
     * withdrawn listing, an undone `give` or the owner's realtor mark closes a link already issued — then its number;
     * the title is the listing's number until WP-86 gives owner listings their card title.
     *
     * @return array{0: ListingContact, 1: string}
     */
    private static function native(CallLinkClaims $claims, User $user, NativeContact $native): array
    {
        $contact = $native->read($native->forCaller($user, $claims->number)['listing']);

        $title = __('call.listing', ['number' => $claims->number], $claims->locale);

        return [$contact, is_string($title) ? $title : (string) $claims->number];
    }
}
