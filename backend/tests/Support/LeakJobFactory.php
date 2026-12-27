<?php

namespace Tests\Support;

use App\Enums\ContactRequestStatus;
use App\Enums\Delivery\BroadcastRecipientStatus;
use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Enums\Identity\BotChatState;
use App\Enums\NoticeKind;
use App\Features\LlmQueryParsing;
use App\Features\LlmVoiceQueries;
use App\Jobs\Ads\SendMetaConversion;
use App\Jobs\Analytics\CapturePostHogEvents;
use App\Jobs\Delivery\EditCardWithdrawn;
use App\Jobs\Delivery\EditDigestWithdrawn;
use App\Jobs\Delivery\RepeatTakedownFanOut;
use App\Jobs\Delivery\SendBroadcastBatch;
use App\Jobs\Delivery\SendBroadcastMessage;
use App\Jobs\Intake\ProcessIntakeEvent;
use App\Jobs\Listings\ResolveListingRef;
use App\Jobs\Matching\MatchChannelListing;
use App\Jobs\Media\GenerateImageVariantsJob;
use App\Jobs\Notices\EditBotNotice;
use App\Jobs\Notices\EraseBotNotice;
use App\Jobs\Notices\SendBotNotice;
use App\Jobs\Notices\SendContactQuotaAlert;
use App\Jobs\Owner\WritePublicPhotos;
use App\Jobs\Photos\FetchChannelPhoto;
use App\Jobs\Privacy\EraseUserFromBot;
use App\Jobs\Privacy\PurgeLateActionRows;
use App\Jobs\Privacy\RequestPostHogPersonDeletion;
use App\Jobs\Radar\DeliverRadarItems;
use App\Jobs\Radar\PollFilterSet;
use App\Jobs\Requests\FinalizeDecline;
use App\Jobs\Telegram\ParseUserQuery;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Jobs\Telegram\SendStarterList;
use App\Jobs\Telegram\SyncChatCommands;
use App\Jobs\Telegram\TranscribeVoiceQuery;
use App\Models\ActionLogEntry;
use App\Models\AdClick;
use App\Models\BotDigestSnapshot;
use App\Models\BotListingMessage;
use App\Models\BotNotice;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\ChannelListing;
use App\Models\ChannelListingPhoto;
use App\Models\ContactRequest;
use App\Models\ErasureRequest;
use App\Models\Favorite;
use App\Models\IntakeEvent;
use App\Models\ListingMark;
use App\Models\MediaFile;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\Radar;
use App\Models\RadarFilterSet;
use App\Models\RadarOutboxItem;
use App\Models\ReferenceCity;
use App\Models\Source;
use App\Models\SourceListing;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Ads\MetaEvent;
use App\Services\Parsing\LlmAgent;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Prompts\TranscriptionPrompt;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TranscriptionUsage;
use Laravel\Ai\Responses\TranscriptionResponse;
use Laravel\Ai\Transcription;
use Laravel\Pennant\Feature;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\Telegram\UpdateFactory;

/**
 * One job of each queued class under `app/Jobs` with work to do, over rows that hold the planted values of `LeakValues`
 * (WP-70, `FailedJobLeakTest`). A class without a row here fails that test.
 */
final class LeakJobFactory
{
    public const int TELEGRAM_ID = 7419263805;

    /** The classes whose job here calls the Bot API. */
    public const array BOT_JOBS = [
        EditCardWithdrawn::class, EditDigestWithdrawn::class, SendBroadcastMessage::class, EditBotNotice::class,
        EraseBotNotice::class, SendBotNotice::class, SendContactQuotaAlert::class, EraseUserFromBot::class,
        DeliverRadarItems::class,
        ParseUserQuery::class, ProcessTelegramUpdateJob::class, SendStarterList::class, SyncChatCommands::class,
        TranscribeVoiceQuery::class,
    ];

    private const int NUMBER = 100001;

    /** @return list<class-string<ShouldQueue>> every queued class of the folder, sorted */
    public static function classes(): array
    {
        $classes = [];

        foreach (Finder::create()->files()->in(dirname(__DIR__, 2).'/app/Jobs')->name('*.php') as $file) {
            $class = 'App\\Jobs\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            $reflection = new ReflectionClass($class);

            if ($reflection->implementsInterface(ShouldQueue::class) && $reflection->isInstantiable()) {
                $classes[] = $class;
            }
        }

        sort($classes);

        return $classes;
    }

    /** @return array<class-string<ShouldQueue>, Closure(User): ShouldQueue> */
    public static function rows(): array
    {
        return [
            SendMetaConversion::class => self::adEvent(...),
            CapturePostHogEvents::class => self::events(...),
            EditCardWithdrawn::class => self::cardEdit(...),
            EditDigestWithdrawn::class => self::digestEdit(...),
            RepeatTakedownFanOut::class => self::takedown(...),
            SendBroadcastBatch::class => fn (User $user): SendBroadcastBatch => new SendBroadcastBatch(self::recipient($user)->broadcast_id, 0),
            SendBroadcastMessage::class => fn (User $user): SendBroadcastMessage => new SendBroadcastMessage(self::recipient($user)->id, $user->id),
            ProcessIntakeEvent::class => self::intakeEvent(...),
            ResolveListingRef::class => self::listingRef(...),
            GenerateImageVariantsJob::class => self::imageVariants(...),
            EditBotNotice::class => fn (User $user): EditBotNotice => new EditBotNotice(self::notice($user, 'sent')->id, $user->id),
            EraseBotNotice::class => fn (User $user): EraseBotNotice => new EraseBotNotice(self::notice($user, BotNotice::ERASING)->id, $user->id),
            SendBotNotice::class => fn (User $user): SendBotNotice => new SendBotNotice(NoticeKind::RequestNew, self::request($user)->id, '', $user->id),
            SendContactQuotaAlert::class => self::quotaAlert(...),
            WritePublicPhotos::class => self::publicPhotos(...),
            EraseUserFromBot::class => self::erasure(...),
            PurgeLateActionRows::class => self::lateRows(...),
            RequestPostHogPersonDeletion::class => self::personDeletion(...),
            FetchChannelPhoto::class => self::channelPhoto(...),
            MatchChannelListing::class => self::channelMatch(...),
            DeliverRadarItems::class => self::delivery(...),
            PollFilterSet::class => self::poll(...),
            FinalizeDecline::class => self::decline(...),
            ParseUserQuery::class => self::typedQuery(...),
            ProcessTelegramUpdateJob::class => self::update(...),
            RefreshWelcomeCounters::class => fn (User $user): RefreshWelcomeCounters => new RefreshWelcomeCounters,
            SendStarterList::class => fn (User $user): SendStarterList => new SendStarterList($user->id, Radar::factory()->for($user)->create()->id, [self::NUMBER, 100002], withTip: true),
            SyncChatCommands::class => fn (User $user): SyncChatCommands => new SyncChatCommands($user->id, force: true),
            TranscribeVoiceQuery::class => self::voiceQuery(...),
        ];
    }

    /** The user the rows belong to. */
    public static function user(): User
    {
        return User::factory()->telegram()->create(['telegram_user_id' => self::TELEGRAM_ID, 'bot_chat_state' => BotChatState::Active]);
    }

    private static function adEvent(User $user): SendMetaConversion
    {
        AdFixtures::on();
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

        return new SendMetaConversion(AdClick::factory()->started($user)->create()->id, MetaEvent::Start);
    }

    private static function events(User $user): CapturePostHogEvents
    {
        config(['analytics.posthog.host' => 'https://eu.i.posthog.com', 'analytics.posthog.project_key' => 'phc_synthetic']);
        Http::fake(['eu.i.posthog.com/*' => Http::response(['status' => 1])]);

        return new CapturePostHogEvents($user->id, [['event' => 'bot_started', 'uuid' => '0192d6a1-7c3e-7b2a-9f10-3c5d7e9a1b2c', 'timestamp' => '2026-12-24T07:00:00Z', 'properties' => ['kind' => 'text']]], 'leak-request');
    }

    private static function cardEdit(User $user): EditCardWithdrawn
    {
        ListingMark::factory()->create(['listing_number' => self::NUMBER, 'rented_at' => null, 'taken_down_at' => now()]);

        return new EditCardWithdrawn(self::copy($user)->id, $user->id, 'takedown');
    }

    private static function digestEdit(User $user): EditDigestWithdrawn
    {
        BotDigestSnapshot::factory()->for($user)->create(['chat_id' => self::TELEGRAM_ID, 'message_id' => 40, 'body' => [
            'header' => LeakValues::PHRASE, 'rows' => [['number' => self::NUMBER, 'html' => LeakValues::PHONE]], 'headings' => [], 'footer' => null, 'keyboard' => [],
        ]]);
        self::copy($user, ['message_id' => 40, 'origin' => CardOrigin::Digest, 'is_photo' => false, 'state' => CardMessageState::WithdrawPending]);

        return new EditDigestWithdrawn(self::TELEGRAM_ID, 40);
    }

    private static function takedown(User $user): RepeatTakedownFanOut
    {
        ListingMark::factory()->create(['listing_number' => self::NUMBER, 'rented_at' => null, 'taken_down_at' => now()]);
        self::copy($user);

        return new RepeatTakedownFanOut(self::NUMBER);
    }

    /** @param array<string, mixed> $attributes */
    private static function copy(User $user, array $attributes = []): BotListingMessage
    {
        return BotListingMessage::factory()->for($user)->create(['listing_number' => self::NUMBER, 'chat_id' => self::TELEGRAM_ID, ...$attributes]);
    }

    private static function recipient(User $user): BroadcastRecipient
    {
        UserSetting::factory()->for($user)->create(['service_news' => true]);
        $broadcast = Broadcast::factory()->create(['status' => 'running', 'texts' => ['ru' => LeakValues::PHRASE, 'uz' => LeakValues::PHRASE, 'en' => LeakValues::PHRASE]]);

        return BroadcastRecipient::factory()->for($user)->create(['broadcast_id' => $broadcast->id, 'status' => BroadcastRecipientStatus::Pending]);
    }

    private static function intakeEvent(User $user): ProcessIntakeEvent
    {
        ReferenceCity::factory()->create(['code' => 'tashkent']);
        $source = Source::factory()->create();
        $listing = SourceListing::factory()->for($source)->create(['source_version' => 1]);
        $item = IntakeApi::intakeItem([
            'text' => LeakValues::PHRASE.' '.LeakValues::PHONE,
            'location' => ['city' => 'tashkent', 'landmark' => LeakValues::PHRASE],
            'contacts' => [['phone' => LeakValues::PHONE, 'role' => 'owner']],
        ]);

        return new ProcessIntakeEvent(IntakeEvent::factory()->create([
            'source_id' => $source->id, 'source_listing_id' => $listing->id, 'source_version' => 1, 'payload' => $item,
        ])->id);
    }

    /** The address does not resolve here, so the job ends as a failed photo; the leak test refuses its queries. */
    private static function channelPhoto(User $user): FetchChannelPhoto
    {
        config(['photos.hosts' => ['media.example.test']]);

        return new FetchChannelPhoto(ChannelListingPhoto::factory()->create(['source_url' => 'https://media.example.test/'.rawurlencode(LeakValues::PHRASE).'.jpg'])->id);
    }

    private static function channelMatch(User $user): MatchChannelListing
    {
        $main = ChannelListing::factory()->create(['text' => LeakValues::PHRASE, 'posted_at' => now()->subDay()]);

        return new MatchChannelListing(ChannelListing::factory()->create(['text' => LeakValues::PHRASE, 'author_key' => $main->author_key])->id);
    }

    private static function listingRef(User $user): ResolveListingRef
    {
        Favorite::factory()->for($user)->create(['listing_number' => self::NUMBER, 'source_channel' => null, 'source_post_id' => null]);

        return new ResolveListingRef(self::NUMBER);
    }

    private static function imageVariants(User $user): GenerateImageVariantsJob
    {
        $file = MediaFile::factory()->create(['uploaded_by' => $user->id]);
        Storage::disk($file->disk)->put($file->key, OwnerPhotoBytes::jpeg());

        return new GenerateImageVariantsJob($file);
    }

    private static function listing(User $user): OwnerListing
    {
        return OwnerListing::factory()->for($user)->active()->withPhone(LeakValues::PHONE)->create(['description' => LeakValues::PHRASE]);
    }

    /** @param array<string, mixed> $attributes */
    private static function request(User $owner, array $attributes = []): ContactRequest
    {
        $seeker = User::factory()->telegram()->create(['bot_chat_state' => BotChatState::Active]);

        return ContactRequest::factory()->on(self::listing($owner))->for($seeker, 'seeker')->create(['message' => LeakValues::PHRASE.' '.LeakValues::PHONE, 'move_in' => LeakValues::PHRASE, ...$attributes]);
    }

    private static function notice(User $user, string $status): BotNotice
    {
        return BotNotice::factory()->create(['user_id' => $user->id, 'subject' => self::request($user)->id, 'status' => $status, 'chat_id' => self::TELEGRAM_ID, 'message_id' => 71]);
    }

    private static function quotaAlert(User $user): SendContactQuotaAlert
    {
        config(['owner.moderator_ids' => [self::TELEGRAM_ID]]);

        return new SendContactQuotaAlert(User::factory()->telegram()->create()->id, 61, '2026-12-24', $user->id);
    }

    private static function publicPhotos(User $user): WritePublicPhotos
    {
        $listing = self::listing($user);
        Storage::disk('local')->put("originals/{$listing->id}.jpg", OwnerPhotoBytes::jpeg());
        OwnerListingPhoto::factory()->for($listing, 'listing')->create(['position' => 1, 'original_path' => "originals/{$listing->id}.jpg"]);

        return new WritePublicPhotos($listing->id);
    }

    private static function erasure(User $user): EraseUserFromBot
    {
        self::request($user);
        self::copy($user);
        Favorite::factory()->for($user)->create();

        return new EraseUserFromBot($user->id, self::TELEGRAM_ID, 7001, 'ru', 'leak-erasure-token');
    }

    private static function lateRows(User $user): PurgeLateActionRows
    {
        ActionLogEntry::factory()->create(['user_id' => $user->id]);

        return new PurgeLateActionRows($user->id);
    }

    private static function personDeletion(User $user): RequestPostHogPersonDeletion
    {
        config(['analytics.posthog.api_host' => 'https://eu.posthog.com', 'analytics.posthog.project_id' => '4242', 'analytics.posthog.personal_api_key' => 'phx_synthetic']);
        Http::fake(['eu.posthog.com/*' => Http::response([], 202)]);

        return new RequestPostHogPersonDeletion(ErasureRequest::factory()->pending([$user->analytics_distinct_id])->create()->subject_hash);
    }

    private static function delivery(User $user): DeliverRadarItems
    {
        CardFixtures::media();
        config(['radar.matching_enabled' => true, 'radar.require_chat' => true]);
        RadarOutboxItem::factory()->radar(Radar::factory()->for($user)->create())->create(['listing_number' => self::NUMBER]);

        return new DeliverRadarItems($user->id);
    }

    private static function poll(User $user): PollFilterSet
    {
        config(['legacy.media.public_url' => LegacyFixtures::MEDIA, 'legacy.rate.per_second' => 1000, 'radar.matching_enabled' => true, 'radar.require_chat' => false]);
        NativeListings::onLegacy();
        NativeListings::legacyFeed([]);
        Radar::factory()->for($user)->filters(['price_max' => 700, 'posted_days' => 3])->create();
        self::listing($user)->forceFill(['published_at' => now()->subMinute()])->save();
        $set = RadarFilterSet::factory()->filters(['price_max' => 700])->create(['baseline_at' => now()->subMinutes(5), 'last_polled_at' => now()->subMinutes(5), 'watermark_at' => now()->subMinutes(5)]);

        return new PollFilterSet($set->key);
    }

    private static function decline(User $user): FinalizeDecline
    {
        $request = self::request($user, ['status' => ContactRequestStatus::Declined, 'answered_at' => now()->subHour(), 'undo_until' => now()->subMinutes(50)]);

        return new FinalizeDecline($request->id, now()->subHour()->getTimestamp());
    }

    /** The queue manager is put back after the wizard's setup, whose fake a worker cannot take a job from. */
    private static function languageModel(): void
    {
        $queue = Queue::getFacadeRoot();
        WizardHarness::installReview();
        Queue::swap($queue);
        config(['ai.default' => 'openai', 'ai.text_model' => 'model-a', 'ai.default_for_transcription' => 'openai', 'ai.transcription_model' => 'stt-a', 'ai.providers.openai.key' => 'test-key-a']);
        Feature::globally()->activate(LlmQueryParsing::class);
        Feature::globally()->activate(LlmVoiceQueries::class);
        LlmAgent::fake(fn (): array => ['types' => ['apartment'], 'rooms_min' => 2, 'rooms_max' => 2, 'city' => 'tashkent', 'price_max' => 600, 'price_currency' => 'USD']);
        Transcription::fake(fn (TranscriptionPrompt $prompt): TranscriptionResponse => new TranscriptionResponse(LeakValues::PHRASE, collect(), new TranscriptionUsage(audioSeconds: null), new Meta($prompt->provider->name(), $prompt->model)));
    }

    private static function typedQuery(User $user): ParseUserQuery
    {
        self::languageModel();

        return new ParseUserQuery($user, self::TELEGRAM_ID, 31, 'ru', LeakValues::PHRASE.' '.LeakValues::PHONE);
    }

    private static function voiceQuery(User $user): TranscribeVoiceQuery
    {
        self::languageModel();

        return new TranscribeVoiceQuery($user, self::TELEGRAM_ID, 32, 'ru', 'leak-voice-file-id', 3, 'audio/ogg');
    }

    private static function update(User $user): ProcessTelegramUpdateJob
    {
        $payload = (new UpdateFactory)->fromUser(self::TELEGRAM_ID)->contact(phone: LeakValues::PHONE);
        $row = TelegramUpdate::factory()->forChat(self::TELEGRAM_ID)->create([
            'bot_id' => (int) config()->string('telegram.bot.token'), 'update_id' => $payload['update_id'], 'payload' => $payload,
        ]);

        return new ProcessTelegramUpdateJob($row->bot_id, $row->update_id);
    }
}
