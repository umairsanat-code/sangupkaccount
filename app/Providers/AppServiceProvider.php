<?php

namespace App\Providers;

use Laravel\Sanctum\Sanctum;
use App\Models\PersonalAccessToken;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Gate;
use App\Support\Access;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        Schema::defaultStringLength(191);
        Sanctum::ignoreMigrations();
        if ($this->app->environment('local') || $this->app->environment('staging') || $this->app->environment('acceptance') || $this->app->environment('production')) {
            $this->app->register(\Laravel\Telescope\TelescopeServiceProvider::class);
            $this->app->register(TelescopeServiceProvider::class);
        }
    }


    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
        // Role-based access (App\Support\Access): the SuperAdmin may do everything; Admin and Staff get
        // the permissions ticked for their role on the Roles & permissions page (Spatie).
        Gate::before(function ($user, $ability) {
            return method_exists($user, 'hasRole') && $user->hasRole(Access::SUPER_ADMIN) ? true : null;
        });
         if(App::environment('production') || App::environment('staging') || App::environment('acceptance')){
             $this->app['request']->server->set('HTTPS', true);
             URL::forceScheme('https');
         }

         // Explicitly listening for Login/Logout events to bypass EventServiceProvider cache
         \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, [\App\Listeners\LogUserLogin::class, 'handle']);
         \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Logout::class, [\App\Listeners\LogUserLogout::class, 'handle']);

         // PNR Tracker: red badge with the PNRs that need ticketing now (header + sidebar, every page)
         \Illuminate\Support\Facades\View::composer(
             ['partialPages.header.header', 'partialPages.sidebar.sidebar'],
             \App\Http\View\Composers\PnrAttentionComposer::class
         );
    }
}
