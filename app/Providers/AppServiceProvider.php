<?php

namespace App\Providers;

use Anthropic\Client;
use App\Contracts\CallBridge;
use App\Contracts\DocumentVerifier;
use App\Contracts\KycProvider;
use App\Contracts\PaymentGateway;
use App\Contracts\ReverseGeocoder;
use App\Services\Calls\LogCallBridge;
use App\Services\Calls\TwilioCallBridge;
use App\Services\DocumentCheck\ClaudeDocumentVerifier;
use App\Services\DocumentCheck\FakeDocumentVerifier;
use App\Services\Geocoding\NominatimGeocoder;
use App\Services\Geocoding\TodaBoundaryGeocoder;
use App\Services\Kyc\FakeKycProvider;
use App\Services\Kyc\HttpKycProvider;
use App\Services\Payments\GatewayPaymentService;
use App\Support\ApiTokens;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Reverse geocoding for booking origins: offline TODA boundaries unless Nominatim is configured.
        $this->app->bind(ReverseGeocoder::class, fn ($app) => config('services.geocoder.driver') === 'nominatim'
            ? new NominatimGeocoder((string) config('services.geocoder.url'), $app->make(TodaBoundaryGeocoder::class))
            : $app->make(TodaBoundaryGeocoder::class));

        // Phase 39.5: masked calls between passenger and driver (CALLS_DRIVER: log | twilio; blank = off).
        $this->app->bind(CallBridge::class, fn () => config('services.calls.driver') === 'twilio'
            ? new TwilioCallBridge((string) config('services.calls.twilio_sid'), (string) config('services.calls.twilio_token'), (string) config('services.calls.from'))
            : new LogCallBridge);

        // Phase 33: the online payment gateway new payments go to (PAYMENTS_GATEWAY).
        $this->app->bind(PaymentGateway::class, fn () => GatewayPaymentService::make((string) config('services.payments.gateway', 'paymongo')));

        // eKYC vendor: the always-pass fake locally and in tests, the HTTP adapter elsewhere.
        $this->app->bind(KycProvider::class, function ($app) {
            $driver = config('services.kyc.driver') ?: ($app->environment('local', 'testing') ? 'fake' : 'http');

            if ($driver === 'fake') {
                if (! $app->environment('local', 'testing')) {
                    throw new RuntimeException('The fake eKYC provider is only allowed in local and testing.');
                }

                return new FakeKycProvider;
            }

            return new HttpKycProvider((string) config('services.kyc.url'), (string) config('services.kyc.key'), config('services.kyc.face_match_url'));
        });

        // AI check of TODA application papers: Claude (reads ANTHROPIC_API_KEY), or the fake in tests.
        $this->app->bind(DocumentVerifier::class, function ($app) {
            if (config('services.document_check.driver') === 'fake') {
                if (! $app->environment('testing')) {
                    throw new RuntimeException('The fake document verifier is only allowed in tests.');
                }

                return new FakeDocumentVerifier;
            }

            return new ClaudeDocumentVerifier(new Client, (string) config('services.document_check.model'), (string) config('services.document_check.effort'));
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // API tokens are tied to the role they were issued for; staff tokens are short-lived.
        Sanctum::authenticateAccessTokensUsing(ApiTokens::accepts(...));

        // Values for Alpine expressions as plain JSON (the CSP build cannot run @js()'s JSON.parse).
        Blade::directive('alpine', fn (string $expression) => "<?php echo \App\Support\AlpineData::encode({$expression}); ?>");

        // Production or staging behind HTTPS: every generated link and redirect uses https.
        if ($this->app->environment('production', 'staging') && str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        /*
         | Custom soft-delete columns (see App\Traits\HasCustomSoftDeletes):
         | is_delete TINYINT(1) DEFAULT 0 NOT NULL, deleted_at TIMESTAMP NULL,
         | deleted_by CHAR(36) NULL REFERENCES users(id).
         */
        Blueprint::macro('customSoftDeletes', function () {
            /** @var Blueprint $this */
            $this->boolean('is_delete')->default(false)->index();
            $this->timestamp('deleted_at')->nullable();
            $this->foreignUuid('deleted_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }
}
