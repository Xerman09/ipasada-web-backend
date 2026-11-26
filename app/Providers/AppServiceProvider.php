<?php

namespace App\Providers;

use App\Contracts\KycProvider;
use App\Contracts\ReverseGeocoder;
use App\Services\Geocoding\NominatimGeocoder;
use App\Services\Geocoding\TodaBoundaryGeocoder;
use App\Services\Kyc\FakeKycProvider;
use App\Services\Kyc\HttpKycProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\ServiceProvider;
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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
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
