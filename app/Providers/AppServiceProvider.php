<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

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
        Gate::define('admin', fn (User $user): bool => $user->isAdmin());

        $this->configureRateLimiting();
    }

    /**
     * Limit login attempts per e-mail+IP pair, with a looser per-IP ceiling
     * so one address cannot spray many accounts.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', function (Request $request): array {
            $tooManyAttempts = fn (Request $request, array $headers) => response()->json(
                ['message' => 'Too many login attempts. Please try again later.'],
                429,
                $headers,
            );

            $email = Str::transliterate(Str::lower(trim($request->string('email')->toString())));

            return [
                Limit::perMinute(5)->by('login:'.$email.'|'.$request->ip())->response($tooManyAttempts),
                Limit::perMinute(20)->by('login-ip:'.$request->ip())->response($tooManyAttempts),
            ];
        });

        RateLimiter::for('location-uploads', function (Request $request): Limit {
            $key = $request->user() !== null
                ? 'location-uploads:user:'.$request->user()->getAuthIdentifier()
                : 'location-uploads:ip:'.$request->ip();

            return Limit::perMinute(120)->by($key);
        });
    }
}
