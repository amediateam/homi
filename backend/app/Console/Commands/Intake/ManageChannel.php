<?php

namespace App\Console\Commands\Intake;

use App\Models\ReferenceCity;
use App\Models\SourceChannel;
use App\Services\Intake\ChannelListingWriter;
use App\Services\Owner\PersonalWrites;
use App\Services\Parsing\PiiMasker;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('intake:channel {channel : @username or Telegram id} {--city=} {--opt-out} {--opt-in}')]
#[Description('Show a channel, set its default city or change its participation in the feed')]
final class ManageChannel extends Command
{
    public function handle(ChannelListingWriter $writer): int
    {
        $name = (string) $this->argument('channel');
        $city = $this->option('city');
        if ($this->option('opt-out') && $this->option('opt-in')) {
            $this->error('Choose only one of --opt-out and --opt-in.');

            return self::FAILURE;
        }
        if ($city !== null && ! ReferenceCity::query()->where('code', $city)->exists()) {
            $this->error('Unknown city code.');

            return self::FAILURE;
        }

        return PersonalWrites::run(fn (): int => DB::transaction(function () use ($writer, $name, $city): int {
            $query = SourceChannel::query()->lockForUpdate();
            $matches = preg_match('/^-?\d+$/D', $name)
                ? $query->where('tg_id', $name)->get()
                : $query->where('username', strtolower(ltrim($name, '@')))->limit(2)->get();
            if ($matches->count() !== 1) {
                $this->error('Channel missing or ambiguous. Check its Telegram id.');

                return self::FAILURE;
            }
            $channel = $matches->sole();
            if ($city !== null) {
                $channel->city = $city;
            }
            if ($this->option('opt-out')) {
                $channel->opted_out_at ??= now();
                $writer->withdrawChannel($channel);
            } elseif ($this->option('opt-in')) {
                $channel->opted_out_at = null;
            }
            if ($channel->isDirty()) {
                $channel->save();
            }
            $this->table(['Telegram id', 'Username', 'Title', 'City', 'Opted out at'], [
                [$channel->tg_id, PiiMasker::forReader($channel->username ?? ''), PiiMasker::forReader($channel->title ?? ''),
                    $channel->city, $channel->opted_out_at?->toIso8601String()],
            ]);

            return self::SUCCESS;
        }, 3));
    }
}
