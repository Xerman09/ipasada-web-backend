<?php

namespace App\Services;

use App\Models\AdCampaign;
use App\Models\Advertiser;
use App\Models\User;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Ad campaigns from draft to live: save, submit for approval, approve or reject (always by a
 * different admin than the one who submitted), pause, resume and end. Every step is in the audit
 * trail.
 */
class AdCampaignService
{
    public const DISK = 'public';

    /** Fields that, when changed on an approved ad, send it back for approval. */
    private const REVIEWED_FIELDS = [
        'advertiser_id', 'title', 'body', 'image_path', 'cta_type', 'cta_value', 'placements', 'toda_ids', 'towns',
        'starts_on', 'ends_on', 'daily_start_time', 'daily_end_time', 'daily_cap', 'priority',
    ];

    public function __construct(private ActivityLoggerService $logger) {}

    public function saveAdvertiser(?Advertiser $advertiser, array $data, User $by): Advertiser
    {
        if (! $advertiser) {
            $advertiser = Advertiser::create($data + ['created_by' => $by->id]);
            $this->logger->log('advertiser_created', $advertiser, null, Arr::only($advertiser->toArray(), ['business_name', 'contact_person']));

            return $advertiser;
        }

        $old = Arr::only($advertiser->getOriginal(), array_keys($data));
        $advertiser->update($data);
        $changed = Arr::only($advertiser->getChanges(), array_keys($data));
        if ($changed) {
            $this->logger->log('advertiser_updated', $advertiser, Arr::only($old, array_keys($changed)), $changed);
        }

        return $advertiser;
    }

    /**
     * Create or change a campaign. Returns [campaign, sentBack]: sentBack is true when an approved
     * (or waiting) ad went back to draft because its content, targeting or schedule changed.
     */
    public function save(?AdCampaign $campaign, array $data, ?UploadedFile $image, User $by): array
    {
        if ($campaign && ! $campaign->isEditable()) {
            throw new DomainException('An ended campaign cannot be changed. Make a new one instead.');
        }

        $data = $this->normalise($data);
        $oldImage = $campaign?->image_path;
        if ($image) {
            $data['image_path'] = $image->store('ads', self::DISK);
        }

        if (! $campaign) {
            $campaign = AdCampaign::create($data + ['status' => 'DRAFT', 'created_by' => $by->id]);
            $this->logger->log('ad_campaign_created', $campaign, null, $this->summary($campaign));

            return [$campaign, false];
        }

        $before = $this->summary($campaign);
        $campaign->fill($data);
        $reviewedChange = $campaign->isDirty(self::REVIEWED_FIELDS);
        $sentBack = $reviewedChange && $campaign->needsReapprovalOnEdit();
        if ($sentBack) {
            $campaign->fill(['status' => 'DRAFT', 'submitted_by' => null, 'submitted_at' => null, 'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null]);
        }
        if (! $campaign->isDirty()) {
            return [$campaign, false];
        }
        $campaign->save();
        if ($image && $oldImage && $oldImage !== $campaign->image_path) {
            Storage::disk(self::DISK)->delete($oldImage);
        }

        $after = $this->summary($campaign);
        $changedKeys = array_keys(array_filter($after, fn ($v, $k) => ($before[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
        $this->logger->log('ad_campaign_updated', $campaign, Arr::only($before, $changedKeys), Arr::only($after, $changedKeys) + ($sentBack ? ['sent_back_for_approval' => true] : []));

        return [$campaign, $sentBack];
    }

    public function submit(AdCampaign $campaign, User $by): void
    {
        $this->assertStatus($campaign, ['DRAFT', 'REJECTED'], 'Only a draft or a rejected ad can be sent for approval.');
        $this->assertCanRun($campaign);
        if (! $campaign->image_path) {
            throw new DomainException('Add an image before sending it for approval.');
        }

        $campaign->update(['status' => 'PENDING', 'submitted_by' => $by->id, 'submitted_at' => now(), 'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null]);
        $this->logger->log('ad_campaign_submitted', $campaign, null, ['status' => 'PENDING']);
    }

    /** Back to draft before anyone reviewed it. */
    public function withdraw(AdCampaign $campaign, User $by): void
    {
        $this->assertStatus($campaign, ['PENDING'], 'Only an ad waiting for approval can be taken back.');
        $campaign->update(['status' => 'DRAFT', 'submitted_by' => null, 'submitted_at' => null]);
        $this->logger->log('ad_campaign_withdrawn', $campaign, ['status' => 'PENDING'], ['status' => 'DRAFT']);
    }

    public function approve(AdCampaign $campaign, User $by, ?string $note = null): void
    {
        DB::transaction(function () use ($campaign, $by, $note) {
            $campaign = AdCampaign::lockForUpdate()->findOrFail($campaign->id);
            $this->assertStatus($campaign, ['PENDING'], 'This ad is no longer waiting for approval.');
            $this->assertSecondAdmin($campaign, $by);
            $this->assertCanRun($campaign);

            $campaign->update(['status' => 'APPROVED', 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'review_note' => $note ?: null,
                'first_approved_at' => $campaign->first_approved_at ?? now()]);
            $this->logger->log('ad_campaign_approved', $campaign, ['status' => 'PENDING'], ['status' => 'APPROVED', 'note' => $note]);
        });
    }

    public function reject(AdCampaign $campaign, User $by, string $reason): void
    {
        DB::transaction(function () use ($campaign, $by, $reason) {
            $campaign = AdCampaign::lockForUpdate()->findOrFail($campaign->id);
            $this->assertStatus($campaign, ['PENDING'], 'This ad is no longer waiting for approval.');
            $this->assertSecondAdmin($campaign, $by);

            $campaign->update(['status' => 'REJECTED', 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'review_note' => $reason]);
            $this->logger->log('ad_campaign_rejected', $campaign, ['status' => 'PENDING'], ['status' => 'REJECTED', 'reason' => $reason]);
        });
    }

    public function pause(AdCampaign $campaign, User $by): void
    {
        $this->assertStatus($campaign, ['APPROVED'], 'Only an approved ad can be paused.');
        $campaign->update(['status' => 'PAUSED']);
        $this->logger->log('ad_campaign_paused', $campaign, ['status' => 'APPROVED'], ['status' => 'PAUSED']);
    }

    public function resume(AdCampaign $campaign, User $by): void
    {
        $this->assertStatus($campaign, ['PAUSED'], 'Only a paused ad can be resumed.');
        if ($campaign->ends_on->lt(today())) {
            throw new DomainException('Its end date has passed. Change the dates first (it then needs approval again).');
        }
        $campaign->update(['status' => 'APPROVED']);
        $this->logger->log('ad_campaign_resumed', $campaign, ['status' => 'PAUSED'], ['status' => 'APPROVED']);
    }

    public function end(AdCampaign $campaign, User $by): void
    {
        $this->assertStatus($campaign, ['APPROVED', 'PAUSED'], 'Only an approved or paused ad can be ended.');
        $old = $campaign->status;
        $campaign->update(['status' => 'ENDED', 'ended_at' => now()]);
        $this->logger->log('ad_campaign_ended', $campaign, ['status' => $old], ['status' => 'ENDED']);
    }

    /** Only an ad that never went live can be deleted; others are ended and kept for reports. */
    public function delete(AdCampaign $campaign, User $by): void
    {
        $this->assertStatus($campaign, ['DRAFT', 'REJECTED'], 'Only a draft or a rejected ad can be deleted. End a live one instead.');
        if ($campaign->first_approved_at) {
            throw new DomainException('This ad was approved before. End it instead, so its history is kept.');
        }
        $this->logger->log('ad_campaign_deleted', $campaign, $this->summary($campaign));
        $campaign->delete();
    }

    private function normalise(array $data): array
    {
        $data['placements'] = array_values(array_intersect(array_keys(AdCampaign::PLACEMENTS), $data['placements'] ?? []));
        $data['toda_ids'] = array_values(array_unique($data['toda_ids'] ?? [])) ?: null;
        $data['towns'] = array_values(array_unique($data['towns'] ?? [])) ?: null;
        if (($data['cta_type'] ?? 'NONE') === 'NONE') {
            $data['cta_value'] = null;
        }
        foreach (['daily_start_time', 'daily_end_time'] as $k) {
            $data[$k] = filled($data[$k] ?? null) ? substr($data[$k], 0, 5).':00' : null;
        }
        if (! $data['daily_start_time'] || ! $data['daily_end_time']) {
            $data['daily_start_time'] = $data['daily_end_time'] = null;
        }
        foreach (['title', 'body', 'name', 'cta_value'] as $k) {
            if (isset($data[$k])) {
                $data[$k] = trim($data[$k]) ?: null;
            }
        }

        return Arr::except($data, ['image', 'policy_confirmed']);
    }

    private function summary(AdCampaign $c): array
    {
        return [
            'name' => $c->name, 'title' => $c->title, 'body' => $c->body, 'image' => $c->image_path,
            'button' => $c->cta_type === 'NONE' ? null : $c->cta_type.': '.$c->cta_value,
            'placements' => $c->placements, 'todas' => $c->toda_ids, 'towns' => $c->towns,
            'dates' => $c->starts_on?->toDateString().' to '.$c->ends_on?->toDateString(),
            'hours' => $c->daily_start_time ? $c->daily_start_time.'-'.$c->daily_end_time : null,
            'daily_cap' => $c->daily_cap, 'priority' => $c->priority, 'status' => $c->status,
        ];
    }

    private function assertStatus(AdCampaign $c, array $allowed, string $message): void
    {
        if (! in_array($c->status, $allowed, true)) {
            throw new DomainException($message);
        }
    }

    private function assertSecondAdmin(AdCampaign $c, User $by): void
    {
        if ($c->submitted_by === $by->id) {
            throw new DomainException('Another admin has to review an ad you sent. You can take it back instead.');
        }
    }

    private function assertCanRun(AdCampaign $c): void
    {
        if (! $c->advertiser?->is_active) {
            throw new DomainException('The advertiser is turned off. Turn it on first.');
        }
        if ($c->ends_on->lt(today())) {
            throw new DomainException('The end date has passed. Change the dates first.');
        }
    }
}
