<section class="card p-6">
    <h2 class="heading-6 text-ink">Ad policy</h2>
    <p class="caption-5 mb-3 text-muted">Not allowed in iPasada:</p>
    <ul class="body-6 list-disc space-y-1 pl-5 text-ink-2">
        @foreach (\App\Models\AdCampaign::POLICY as $rule)<li>{{ $rule }}</li>@endforeach
    </ul>
    <p class="caption-5 mt-3 text-muted">Ads must be true, in good taste, and allowed under Philippine law (including the Consumer Act and DTI rules on promos).</p>
</section>
