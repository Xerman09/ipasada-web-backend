<?php

namespace App\Providers;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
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
