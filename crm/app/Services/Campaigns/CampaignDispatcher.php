<?php

namespace App\Services\Campaigns;

use App\Jobs\SendCampaignEmail;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\MailSetting;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sends campaigns little by little so the mailbox never goes over its provider's limits.
 * Runs every minute from the scheduler (campaigns:send).
 */
class CampaignDispatcher
{
    /** How often an open campaign looks for people who entered its audience. */
    private const AUDIENCE_CHECK_MINUTES = 15;

    public function __construct(private ScheduleAnchor $anchors) {}

    /**
     * Freezes the recipient list: later sign-ups don't get it (unless the campaign stays open), and unsubscribes are
     * rechecked at send time. Running it again only adds the people who were not in the list.
     */
    public function snapshot(Campaign $campaign): int
    {
        $now = now();

        Segment::query($campaign->segment)
            ->whereDoesntHave('campaignRecipients', fn ($r) => $r->where('campaign_id', $campaign->id))
            ->select(['id', 'email'])
            ->chunkById(500, function ($contacts) use ($campaign, $now) {
                CampaignRecipient::insertOrIgnore($contacts->map(fn ($c) => [
                    'campaign_id' => $campaign->id,
                    'contact_id' => $c->id,
                    'email' => $c->email,
                    'token' => CampaignRecipient::newToken(),
                    'status' => CampaignRecipient::PENDING,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            });

        $campaign->update(['audience_checked_at' => $now]);

        return $campaign->recipients()->count();
    }

    /**
     * Starts the campaign now, or leaves it waiting for its date.
     */
    public function launch(Campaign $campaign): void
    {
        if ($campaign->scheduled_at && $campaign->scheduled_at->isFuture()) {
            $campaign->update(['status' => Campaign::SCHEDULED]);

            return;
        }

        DB::transaction(function () use ($campaign) {
            $this->snapshot($campaign);
            $campaign->update(['status' => Campaign::SENDING, 'started_at' => $campaign->started_at ?? now()]);
        });
    }

    /**
     * @return int emails handed to the queue in this run
     */
    public function tick(): int
    {
        $this->followTheEvent();

        Campaign::where('status', Campaign::SCHEDULED)
            ->where('scheduled_at', '<=', now())
            ->get()
            ->each(fn (Campaign $c) => $this->launch($c));

        // A worker that died leaves rows queued forever; after an hour they go back in line.
        CampaignRecipient::where('status', CampaignRecipient::QUEUED)
            ->where('attempted_at', '<', now()->subHour())
            ->update(['status' => CampaignRecipient::PENDING]);

        $this->addNewPeople();

        $budget = $this->budget();
        $queued = 0;
        $windowOpen = SendWindow::isOpen();

        foreach (Campaign::where('status', Campaign::SENDING)->orderBy('started_at')->orderBy('id')->get() as $campaign) {
            if ($queued < $budget && ($windowOpen || ! $campaign->business_hours)) {
                $ids = $campaign->recipients()->where('status', CampaignRecipient::PENDING)->orderBy('id')->limit($budget - $queued)->pluck('id');

                foreach ($ids as $id) {
                    $claimed = CampaignRecipient::whereKey($id)->where('status', CampaignRecipient::PENDING)
                        ->update(['status' => CampaignRecipient::QUEUED, 'attempted_at' => now()]);
                    if ($claimed) {
                        SendCampaignEmail::dispatch($id);
                        $queued++;
                    }
                }
            }

            $this->finishIfDone($campaign);
        }

        return $queued;
    }

    /**
     * Moves the campaigns dated from the event ("30 días antes de la feria") when the fair or the activity moves. One
     * whose new date already went by goes back to draft: sending it at once is not what anyone chose.
     *
     * @return array{moved: int, returned: int}
     */
    public function followTheEvent(): array
    {
        $result = ['moved' => 0, 'returned' => 0];

        foreach (Campaign::where('status', Campaign::SCHEDULED)->whereNotNull('schedule_anchor')->get() as $campaign) {
            // Without a date any more (the activity was deleted) it keeps the last one known.
            $date = $this->anchors->resolve($campaign->schedule_anchor);
            if (! $date || $date->equalTo($campaign->scheduled_at)) {
                continue;
            }
            if ($date->isPast()) {
                $campaign->update(['status' => Campaign::DRAFT, 'scheduled_at' => null, 'schedule_anchor' => null]);
                AuditLog::record('campaign.unscheduled', $campaign, ['motivo' => 'El evento cambió de fecha y el día del envío ya pasó']);
                $result['returned']++;
            } else {
                $campaign->update(['scheduled_at' => $date]);
                $result['moved']++;
            }
        }

        return $result;
    }

    /**
     * Open campaigns: adds whoever entered the audience since the last look. Nobody gets the same campaign twice.
     */
    private function addNewPeople(): void
    {
        Campaign::where('status', Campaign::SENDING)
            ->whereNotNull('continuous_until')
            ->where(fn ($q) => $q->whereNull('audience_checked_at')->orWhere('audience_checked_at', '<=', now()->subMinutes(self::AUDIENCE_CHECK_MINUTES)))
            ->get()
            ->filter(fn (Campaign $c) => $c->isOpen())
            ->each(fn (Campaign $c) => $this->snapshot($c));
    }

    /**
     * When a campaign for this many people would be done, starting at $from (UTC): only an estimate, because other
     * campaigns share the same hourly and daily limits.
     */
    public function estimateFinish(int $people, CarbonInterface $from, bool $businessHours): Carbon
    {
        [$hourly, $daily] = $this->limits();
        $minutes = (int) ceil($people / max(1, (int) ceil($hourly / 60)));
        $minutes = max($minutes, (int) ceil($people / $hourly * 60));

        if ($daily && $people > $daily) {
            $days = (int) ceil($people / $daily) - 1;
            $start = $from->copy();
            for ($i = 0; $i < $days; $i++) {
                $start = $businessHours ? SendWindow::nextOpen($start->copy()->addDay()) : $start->copy()->addDay();
            }

            return $this->estimateFinish($people - $days * $daily, $start, $businessHours);
        }

        return $businessHours ? SendWindow::finish($from, $minutes) : Carbon::instance($from)->copy()->addMinutes($minutes);
    }

    public function finishIfDone(Campaign $campaign): void
    {
        $open = $campaign->recipients()->whereIn('status', [CampaignRecipient::PENDING, CampaignRecipient::QUEUED])->exists();

        if (! $open && $campaign->status === Campaign::SENDING && ! $campaign->isOpen()) {
            $campaign->update(['status' => Campaign::SENT, 'finished_at' => now()]);
        }
    }

    /**
     * How many emails may go out this minute: an even share of the hourly limit, never above
     * what is left of the hourly and daily limits counted over the last hour and day.
     */
    public function budget(): int
    {
        [$hourly, $daily] = $this->limits();

        $perMinute = (int) ceil($hourly / 60);
        $lastHour = CampaignRecipient::where('attempted_at', '>=', now()->subHour())->count();
        $left = min($perMinute, $hourly - $lastHour);

        if ($daily) {
            $left = min($left, $daily - CampaignRecipient::where('attempted_at', '>=', now()->subDay())->count());
        }

        return max(0, $left);
    }

    /**
     * @return array{0: int, 1: int|null} emails per hour and per day (null = no daily limit)
     */
    public function limits(): array
    {
        $setting = MailSetting::where('profile', MailSetting::PROFILE_BROADCAST)->first();

        return [
            max(1, (int) ($setting?->hourly_limit ?: config('crm.campaign_emails_per_hour'))),
            $setting?->daily_limit ?: null,
        ];
    }
}
