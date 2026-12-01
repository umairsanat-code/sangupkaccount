<?php

namespace App\Providers;

use App\Models\User;
use App\Support\Access;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use Laravel\Fortify\Fortify;
use Illuminate\Support\Facades\Hash;
use App\Actions\Fortify\CreateNewUser;
use Illuminate\Support\ServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use Illuminate\Support\Facades\RateLimiter;
use App\Actions\Fortify\UpdateUserProfileInformation;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;


class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        //
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        /* login auth rate limit/attempts */
        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinute(5)->by($request->email.$request->ip());
        });
        /* 2 factor auth rate limit/attempts */
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });
         /* return your custom view for signin */
        Fortify::loginView(function () {
            return view('auth.login');
        });
         /* Login Attemp with email and password and it can be changed for phone number */
        Fortify::authenticateUsing(function (Request $request) {
            $user = User::where('email', $request->email)->first();

            if ($user &&
                Hash::check($request->password, $user->password)) {
                // a banned member can't sign in (Members → Banned)
                if (strcasecmp((string) $user->status, 'Banned') === 0) {
                    throw ValidationException::withMessages([Fortify::username() => 'This account has been banned. Please ask an admin.']);
                }

                return $user;
            }
        });
        $this->app->singleton(LoginResponseContract::class, function () {
            return new class implements LoginResponseContract {
                public function toResponse($request)
                {
                    // each role starts on the first page it can open (Dashboard, else Daily Cash Book, …)
                    return redirect()->intended(Access::homeUrl(auth()->user()) ?? '/');
                }
            };
        });
         /* return your custom view for signup */
        Fortify::registerView(function () {
            return view('auth.register');
        });
       /* custom password reset login */
        Fortify::requestPasswordResetLinkView(function () {
            return view('auth.passwords.email');
        });
        Fortify::resetPasswordView(function($request){
        return view('auth.passwords.reset',['request' => $request]);
        });
       Fortify::verifyEmailView(function () {
            return view('auth.passwords.confirm');
        });
    }
}
