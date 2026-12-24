<?php

namespace Tests\Support;

use App\Enums\Personal\ReportReason;
use App\Models\AccessGrant;
use App\Models\ActionLogEntry;
use App\Models\AdClick;
use App\Models\BlockedAuthor;
use App\Models\BotListingMessage;
use App\Models\ContactRequest;
use App\Models\Favorite;
use App\Models\FoundAnswer;
use App\Models\HiddenListing;
use App\Models\ListingMark;
use App\Models\ListingView;
use App\Models\ListingVote;
use App\Models\MediaFile;
use App\Models\MediaFileReference;
use App\Models\OwnerListing;
use App\Models\OwnerListingOpen;
use App\Models\OwnerListingPhoto;
use App\Models\OwnerSeekerBlock;
use App\Models\OwnerVerification;
use App\Models\OwnerWaitlistEntry;
use App\Models\Radar;
use App\Models\RadarDelivery;
use App\Models\RadarHideRule;
use App\Models\RadarOutboxItem;
use App\Models\RequestBlock;
use App\Models\User;
use App\Models\UserAttribution;
use App\Models\UserSetting;

/**
 * The erased user of the erasure tests (WP-47): a distinctive internal id and Telegram id, so the database-wide scan
 * (`DatabaseScan::find()`) can look for them, and the analytics id, anywhere. The tests set `votes.thresholds.rented`
 * to 2 and `votes.min_voters.rented` to 2, so the rented mark of `VOTED` depends on the user's vote.
 */
final class ErasureFixtures
{
    public const int USER_ID = 987654321;

    public const int TELEGRAM_ID = 5550001234;

    public const string KEY = 'erasure-test-key-0123456789abcdef0123456789';

    public const int VOTED = 4_200_001;

    /**
     * A user with every relation of Wave 1: settings, an owner verification (WP-56), grant, token, favourite, view, hidden listing, blocked author, a
     * vote that a rented mark depends on, a survey answer, a linked ad click (WP-63), a radar with a hide rule, a delivery to his chat, an outbox
     * row, two action log rows and two media references (one file his alone, one shared with another user).
     *
     * @return array{user: User, other: User, voted: int, alone: MediaFile, shared: MediaFile}
     */
    public static function fullUser(): array
    {
        $user = User::factory()->telegram()->create(['id' => self::USER_ID, 'telegram_user_id' => self::TELEGRAM_ID]);
        $other = User::factory()->telegram()->create();
        UserSetting::factory()->for($user)->create();
        OwnerVerification::factory()->for($user)->create();
        AccessGrant::factory()->for($user)->create();
        $user->createToken('miniapp', ['app:read']);
        Favorite::factory()->for($user)->create();
        ListingView::factory()->for($user)->create(['last_viewed_at' => now()->subMinute()]);
        HiddenListing::factory()->for($user)->create();
        BlockedAuthor::factory()->for($user)->create();
        ListingVote::factory()->for($user)->create(['listing_number' => self::VOTED, 'reason' => ReportReason::Rented]);
        ListingVote::factory()->for($other)->create(['listing_number' => self::VOTED, 'reason' => ReportReason::Rented]);
        ListingMark::factory()->create(['listing_number' => self::VOTED]);
        FoundAnswer::factory()->for($user)->create();
        UserAttribution::factory()->for($user)->create(['raw_payload' => 's_web_erased', 'visit_id' => 'erasedvis1']);
        AdClick::factory()->started($user)->create();
        BotListingMessage::factory()->for($user)->create(['chat_id' => $user->telegram_user_id, 'message_id' => 7001, 'listing_number' => 100001]);
        $radar = Radar::factory()->for($user)->create();
        RadarHideRule::factory()->create(['radar_id' => $radar->id]);
        RadarDelivery::factory()->for($user)->create(['chat_id' => self::TELEGRAM_ID, 'message_id' => 77]);
        RadarOutboxItem::factory()->radar($radar)->create();
        ActionLogEntry::factory()->count(2)->create(['user_id' => $user->id]);
        $alone = MediaFile::factory()->create(['uploaded_by' => $user->id]);
        $shared = MediaFile::factory()->create(['uploaded_by' => $user->id]);
        MediaFileReference::factory()->for($alone)->heldBy($user)->create();
        MediaFileReference::factory()->for($shared)->heldBy($user)->create();
        MediaFileReference::factory()->for($shared)->heldBy($other)->create();
        $owned = OwnerListing::factory()->for($user)->active()->create();
        OwnerListingPhoto::factory()->for($owned, 'listing')->create();
        OwnerListingOpen::factory()->for($owned, 'listing')->create();
        OwnerWaitlistEntry::factory()->for($user)->create();
        $theirs = OwnerListing::factory()->for($other)->active()->create();
        ContactRequest::factory()->on($theirs)->create(['seeker_id' => $user->id]);
        ContactRequest::factory()->on($owned)->create(['seeker_id' => $other->id]);
        OwnerSeekerBlock::factory()->create(['owner_id' => $user->id, 'seeker_id' => $other->id]);
        OwnerSeekerBlock::factory()->create(['owner_id' => $other->id, 'seeker_id' => $user->id]);
        RequestBlock::factory()->create(['user_id' => $user->id]);

        return ['user' => $user, 'other' => $other, 'voted' => self::VOTED, 'alone' => $alone, 'shared' => $shared];
    }

    /**
     * What must not be found anywhere after the erasure of the user.
     *
     * @return list<string|int>
     */
    public static function needles(User $user): array
    {
        return [self::USER_ID, self::TELEGRAM_ID, $user->analytics_distinct_id];
    }
}
