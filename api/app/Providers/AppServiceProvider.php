<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domains\Identity\Models\GuestSession;
use App\Domains\Notifications\Mail\BrevoTransport;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        /* Shared-host MySQL/MariaDB installations can retain the legacy
           1000-byte index limit. At four bytes per utf8mb4 character, the
           framework's default varchar(255) exceeds it; 191 remains indexable. */
        Schema::defaultStringLength(191);

        Mail::extend('brevo', fn (array $config) => new BrevoTransport((string) ($config['key'] ?? '')));

        /*
         * A JSON column with a default, on both databases.
         *
         * PostgreSQL takes `default '{}'` happily. MySQL refuses it outright —
         * "BLOB, TEXT, GEOMETRY or JSON column can't have a default value" —
         * and that one rule stops the very first migration dead, which is how
         * a deployment ends up with half its tables created and no record of
         * them, because MySQL cannot roll back DDL.
         *
         * MySQL does allow an *expression* default from 8.0.13, written with
         * parentheses. Laravel's grammar will not produce that from a string,
         * but it passes an Expression through untouched, so the parentheses
         * can be supplied here. The schema ends up semantically identical on
         * both, which is the point: the alternative is dropping the default
         * and teaching every model and every raw insert to cope with null.
         */
        Blueprint::macro('jsonbDefault', function (string $column, string $default) {
            /** @var Blueprint $this */
            $definition = $this->jsonb($column);

            return DB::getDriverName() === 'mysql'
                ? $definition->default(DB::raw("('{$default}')"))
                : $definition->default($default);
        });

        /* Guests are rate limited by their session token, not just by IP:
           a hotel or conference wifi puts hundreds of travellers behind one address. */
        RateLimiter::for('api', function (Request $request) {
            $key = $request->user()?->id
                ? 'user:'.$request->user()->id
                : 'guest:'.($request->header('X-Guest-Token') ?: $request->ip());

            return [
                Limit::perMinute(120)->by($key),
                Limit::perMinute((int) config('experience.rate_limits.api_per_ip_per_minute'))->by($request->ip()),
            ];
        });

        /* Preparing a city is expensive, so it stays tight per traveller. It is
           keyed by traveller rather than by IP: a hotel or conference wifi puts
           many travellers behind one address, and they must not share one bucket.

           Throttles run before ResolveActor (Laravel's middleware priority puts
           them first), so the traveller is resolved here. Only a guest token we
           actually issued earns its own bucket: an unknown one would otherwise
           mint a fresh guest, and a client inventing one per request would get
           a fresh bucket every time. Unknown tokens share the address bucket.

           Real guests are cheap to mint too, so one address also has a ceiling,
           set well above what a shared network of real travellers asks for in a
           minute. The IP has a daily ceiling in DestinationActivationGate. */
        RateLimiter::for('destination-activate', function (Request $request) {
            $user = $request->user() ?? Auth::guard('sanctum')->user();
            $token = $request->header('X-Guest-Token');

            $traveller = match (true) {
                $user !== null => 'user:'.$user->getAuthIdentifier(),
                is_string($token) && $token !== '' && GuestSession::query()->where('token', $token)->exists() => 'guest:'.hash('sha256', $token),
                default => 'ip:'.$request->ip(),
            };

            return [
                Limit::perMinute(6)->by('destination-activate:'.$traveller),
                Limit::perMinute((int) config('experience.destination_activation.per_ip_per_minute', 30))
                    ->by('destination-activate-ip:'.$request->ip()),
            ];
        });
    }
}
