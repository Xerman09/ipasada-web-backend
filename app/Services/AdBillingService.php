<?php

namespace App\Services;

use App\Models\AdInvoice;
use App\Models\Advertiser;
use App\Models\GatewayPayment;
use App\Models\SystemConfiguration;
use App\Models\User;
use App\Services\Payments\GatewayPaymentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 33.8: advertisers pay per 1,000 views plus per tap (taps the fraud guard blocked are not
 * charged), from the daily ad counts, invoiced once a month. Paid by GCash / Maya through the
 * gateway, or marked paid by hand for a bank transfer or cash.
 */
class AdBillingService
{
    public const DUE_DAYS = 15;

    public const PAID_VIA = ['GCASH' => 'GCash', 'MAYA' => 'Maya', 'BANK' => 'Bank transfer', 'CASH' => 'Cash'];

    public function __construct(private readonly ActivityLoggerService $logger) {}

    /** @return array{0: float, 1: float} per 1,000 views, per tap */
    public static function rates(?Advertiser $advertiser = null): array
    {
        return [
            (float) ($advertiser?->rate_per_1000_views ?? SystemConfiguration::where('key', 'ADS_RATE_PER_1000_VIEWS')->value('value') ?? 50),
            (float) ($advertiser?->rate_per_tap ?? SystemConfiguration::where('key', 'ADS_RATE_PER_TAP')->value('value') ?? 2),
        ];
    }

    public static function amount(int $views, int $taps, float $perThousand, float $perTap): float
    {
        return round($views / 1000 * $perThousand + $taps * $perTap, 2);
    }

    /**
     * Makes the invoices for a month (YYYY-MM): one per advertiser with views or taps, skipping
     * advertisers already invoiced for it. Returns the new invoices.
     *
     * @return list<AdInvoice>
     */
    public function generate(string $period, ?User $by = null): array
    {
        $month = Carbon::createFromFormat('Y-m-d', $period.'-01')->startOfDay();
        if ($month->copy()->endOfMonth()->isFuture()) {
            throw new \DomainException('A month can be invoiced once it has ended.');
        }
        $rows = DB::table('ad_daily_stats')->join('ad_campaigns', 'ad_campaigns.id', '=', 'ad_daily_stats.ad_campaign_id')
            ->whereBetween('ad_daily_stats.day', [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()])
            ->groupBy('ad_campaigns.advertiser_id', 'ad_daily_stats.ad_campaign_id')
            ->selectRaw('ad_campaigns.advertiser_id, ad_daily_stats.ad_campaign_id, SUM(ad_daily_stats.views) AS views, SUM(ad_daily_stats.taps) AS taps')
            ->get()->groupBy('advertiser_id');

        $made = [];
        foreach ($rows as $advertiserId => $campaigns) {
            if (AdInvoice::where('advertiser_id', $advertiserId)->where('period', $period)->exists()) {
                continue;
            }
            $advertiser = Advertiser::withTrashedRecords()->find($advertiserId);
            [$perK, $perTap] = self::rates($advertiser);
            $views = (int) $campaigns->sum('views');
            $taps = (int) $campaigns->sum('taps');
            $total = self::amount($views, $taps, $perK, $perTap);
            if ($total <= 0) {
                continue;
            }
            $made[] = DB::transaction(function () use ($advertiserId, $period, $views, $taps, $perK, $perTap, $total, $campaigns, $by) {
                $invoice = AdInvoice::create([
                    'number' => $this->nextNumber($period), 'advertiser_id' => $advertiserId, 'period' => $period,
                    'views' => $views, 'taps' => $taps, 'rate_per_1000_views' => $perK, 'rate_per_tap' => $perTap, 'total' => $total,
                    'status' => 'ISSUED', 'due_on' => today()->addDays(self::DUE_DAYS), 'created_by' => $by?->id,
                ]);
                foreach ($campaigns as $c) {
                    $invoice->lines()->create(['ad_campaign_id' => $c->ad_campaign_id, 'views' => (int) $c->views, 'taps' => (int) $c->taps,
                        'amount' => self::amount((int) $c->views, (int) $c->taps, $perK, $perTap)]);
                }
                $this->logger->log('ad_invoice_issued', $invoice, null, ['period' => $period, 'total' => $total]);

                return $invoice;
            });
        }

        return $made;
    }

    /** A GCash / Maya pay link to send the advertiser (reused while it is open). */
    public function payLink(AdInvoice $invoice, string $method): string
    {
        if ($invoice->status !== 'ISSUED') {
            throw new \DomainException('Only an unpaid invoice can be paid.');
        }
        $open = GatewayPayment::where('payable_type', $invoice->getMorphClass())->where('payable_id', $invoice->id)
            ->where('method', $method)->where('status', 'PENDING')->whereNotNull('checkout_url')
            ->where('created_at', '>=', now()->subHours(20))->latest()->first();

        return ($open ?? app(GatewayPaymentService::class)->start($invoice, GatewayPayment::AD_INVOICE, $method, (float) $invoice->total,
            'iPasada ads '.$invoice->number))->checkout_url;
    }

    public function recordPayment(AdInvoice $invoice, string $via, ?string $reference, ?User $by): void
    {
        DB::transaction(function () use ($invoice, $via, $reference) {
            $row = AdInvoice::whereKey($invoice->id)->lockForUpdate()->first();
            if ($row->status !== 'ISSUED') {
                throw new \DomainException('This invoice is '.strtolower($row->status).' already.');
            }
            $row->update(['status' => 'PAID', 'paid_at' => now(), 'paid_via' => $via, 'payment_reference' => $reference]);
        });
        $this->logger->log('ad_invoice_paid', $invoice, null, ['via' => $via, 'reference' => $reference]);
    }

    public function void(AdInvoice $invoice, string $reason, User $by): void
    {
        if ($invoice->status !== 'ISSUED') {
            throw new \DomainException('Only an unpaid invoice can be voided.');
        }
        $invoice->update(['status' => 'VOID', 'void_reason' => $reason]);
        $this->logger->log('ad_invoice_voided', $invoice, null, ['reason' => $reason]);
    }

    private function nextNumber(string $period): string
    {
        $n = AdInvoice::where('period', $period)->lockForUpdate()->count() + 1;

        return sprintf('INV-%s-%04d', $period, $n);
    }
}
