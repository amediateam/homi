<?php

use App\Http\ApiExceptionRenderer;
use App\Http\Middleware\AnswerNativeStubs;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\CountListingOpens;
use App\Http\Middleware\EnsureAccessGranted;
use App\Http\Middleware\EnsureIntakeSource;
use App\Http\Middleware\EnsureOwnerCabinetEnabled;
use App\Http\Middleware\EnsureRadarsEnabled;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RecordWebhookMetrics;
use App\Http\Middleware\SetRequestLocale;
use App\Services\Owner\PersonalWrites;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function (): void {
            // Third-party webhooks served by the hook.* vhost (master prompt §8); no session, no CSRF.
            Route::middleware('hooks')->group(__DIR__.'/../routes/hooks.php');

            // HOMI's public pages on the API host (WP-43: the call page); no session, no cookie, no Inertia.
            Route::middleware('public-pages')->group(__DIR__.'/../routes/pages.php');

            // The link of HOMI's Meta ads (WP-63); no middleware at all, so no session and no cookie.
            Route::group([], __DIR__.'/../routes/ads.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AssignRequestId::class);

        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        // RecordWebhookMetrics first, so every answer of the group is counted, the limiter's 429 too (WP-50).
        $middleware->group('hooks', [
            RecordWebhookMetrics::class,
            ThrottleRequests::class.':telegram-webhook',
            SubstituteBindings::class,
        ]);

        // Only the limiter: the call page reads its token itself (WP-43).
        $middleware->group('public-pages', [
            ThrottleRequests::class.':call-page',
        ]);

        $middleware->alias([
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
            'access' => EnsureAccessGranted::class,
            'listing-opens' => CountListingOpens::class,
        ]);

        // The framework sorts only the middleware of its priority list. These follow the end of its list (after
        // authentication, the limiters and route model binding) in this order, each after the one before: the request
        // locale, the access gate (so a refused user hears its reason on every route), then the route's own checks, the
        // daily cap on opening full cards (it counts only a card that is answered), and the stub answer of
        // `SOURCES_NATIVE_STUBS` always last (WP-40).
        $middleware->appendToPriorityList(Authorize::class, SetRequestLocale::class);
        $middleware->appendToPriorityList(SetRequestLocale::class, EnsureAccessGranted::class);
        $middleware->appendToPriorityList(EnsureAccessGranted::class, CheckForAnyAbility::class);
        $middleware->appendToPriorityList(CheckForAnyAbility::class, CheckAbilities::class);
        $middleware->appendToPriorityList(CheckAbilities::class, EnsureIntakeSource::class);
        $middleware->appendToPriorityList(EnsureIntakeSource::class, EnsureRadarsEnabled::class);
        $middleware->appendToPriorityList(EnsureRadarsEnabled::class, EnsureOwnerCabinetEnabled::class);
        $middleware->appendToPriorityList(EnsureOwnerCabinetEnabled::class, CountListingOpens::class);
        $middleware->appendToPriorityList(CountListingOpens::class, AnswerNativeStubs::class);

        // api/* has no login route. The framework default calls route('login') while building
        // AuthenticationException, so a guest request that does not expect JSON becomes a 500.
        $middleware->redirectGuestsTo(
            fn (Request $request): ?string => $request->is('api/*') ? null : route('login'),
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The Telegram launch data never reaches the session's old input (SEC-REQ-047).
        $exceptions->dontFlash(['init_data']);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('telegram/*') || $request->expectsJson(),
        );

        // A failed query on a table of the owner cabinet carries an owner's number or true point in its message: it is
        // reported and rendered as `PersonalDataWriteFailed`, the SQL's placeholders and SQLSTATE only (WP-84).
        $exceptions->map(fn (QueryException $e): Throwable => PersonalWrites::map($e));

        $exceptions->render(fn (Throwable $e, Request $request) => ApiExceptionRenderer::render($e, $request));
    })->create();
