<?php

namespace App\Providers;

use App\Learning\TreeModel;
use App\Matching\MatchingEngine;
use App\Matching\Weights;
use App\Models\User;
use App\Support\Role;
use Illuminate\Support\Facades\Gate;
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
        Gate::define('manage-team', fn (User $user) => $user->role === Role::Admin);
    }
}
