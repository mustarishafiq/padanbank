<?php

namespace App\Providers;

use App\Learning\TreeModel;
use App\Matching\MatchingEngine;
use App\Matching\Weights;
use App\Models\User;
use App\Support\Role;
use App\Support\Tenant;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(MatchingEngine::class, function () {
            ['trees' => $trees, 'bias' => $bias, 'floor' => $floor] = json_decode(file_get_contents(resource_path('model/model.json')), true, flags: JSON_THROW_ON_ERROR);

            return new MatchingEngine(new Weights(modelFloor: $floor), new TreeModel($trees, $bias));
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('api-key', fn (Request $request) => Limit::perMinute(120)->by($request->attributes->get('token')->id));

        // Setiap kerja membawa syarikat yang menghantarnya, dan worker menetapkannya sebelum kerja itu dibuka.
        Queue::createPayloadUsing(fn () => ['company_id' => Tenant::current()]);
        Queue::before(fn (JobProcessing $event) => Tenant::use($event->job->payload()['company_id'] ?? null));

        Gate::define('manage-team', fn (User $user) => $user->role === Role::Admin);
    }
}
