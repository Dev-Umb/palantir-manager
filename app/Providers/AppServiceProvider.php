<?php

namespace App\Providers;

use App\Ai\Gateways\ArkOpenAiGateway;
use App\Support\ObjectRelations;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Ai\Ai;
use Laravel\Ai\Providers\OpenAiProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(ObjectRelations::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach (['website-start' => 8, 'website-write' => 30, 'website-read' => 180] as $name => $limit) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute($limit)->by($name.':'.$request->ip()));
        }
        $this->loadRoutesFrom(base_path('routes/website_inquiries.php'));

        Ai::extend(
            'ark-openai',
            static fn (Application $app, array $config): OpenAiProvider => new OpenAiProvider(
                new ArkOpenAiGateway($app->make(Dispatcher::class)),
                $config,
                $app->make(Dispatcher::class),
            ),
        );

        RateLimiter::for('login', function (Request $request): array {
            $credential = Str::lower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(5)->by('login:credential:'.sha1("{$credential}|{$request->ip()}")),
                Limit::perMinute(20)->by('login:ip:'.$request->ip()),
            ];
        });
        RateLimiter::for('registration', fn (Request $request): array => [
            Limit::perMinute(3)->by('registration:ip:'.$request->ip()),
        ]);
        RateLimiter::for('ai-post', fn (Request $request): array => [
            Limit::perMinute(10)->by('ai:user:'.($request->user()?->id ?? 'guest')),
            Limit::perMinute(30)->by('ai:ip:'.$request->ip()),
        ]);
        RateLimiter::for('feishu-webhook', fn (Request $request): array => [
            Limit::perMinute(120)->by('feishu-webhook:'.$request->ip()),
        ]);
    }
}
