<?php

namespace App\Providers;

use Anthropic\Client;
use App\Models\Proposal;
use App\Models\User;
use App\Policies\V1\ProposalPolicy;
use App\Policies\V1\UserPolicy;
use App\Services\Gad\Ai\ClaudeCriterionScorer;
use App\Services\Gad\Ai\CriterionScorer;
use App\Services\Gad\Ai\OllamaCriterionScorer;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Resolved only when a scoring job runs, so a missing key never breaks page loads.
        $this->app->bind(CriterionScorer::class, fn () => match (config('wgad.ai.provider')) {
            'claude' => new ClaudeCriterionScorer(new Client(apiKey: config('services.anthropic.key'))),
            'ollama' => new OllamaCriterionScorer,
            default => throw new InvalidArgumentException('WGAD_AI_PROVIDER must be "claude" or "ollama".'),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Password reset e-mails link to the React app's reset page, not to the API.
        ResetPassword::createUrlUsing(fn ($user, string $token) => config('app.frontend_url')
            ."/reset-password/{$token}?email=".urlencode($user->getEmailForPasswordReset()));

        // Every account needs a strong password that has not appeared in a known data breach (haveibeenpwned.com,
        // queried with only the first 5 characters of the SHA-1 hash). Tests skip the breach lookup: it needs the internet.
        Password::defaults(fn () => Password::min(10)
            ->letters()
            ->mixedCase()
            ->numbers()
            ->symbols()
            ->when(! $this->app->runningUnitTests(), fn (Password $rule) => $rule->uncompromised()));

        // Proposals are protected by the versioned policy (it extends the web app's ProposalPolicy, so both share one rule set).
        Gate::policy(Proposal::class, ProposalPolicy::class);
        // Accounts managed through the API are protected by UserPolicy (administrators' user:* abilities).
        Gate::policy(User::class, UserPolicy::class);

        $this->configureProductionSafety();
        $this->configureRateLimiting();
    }

    /**
     * Fail-safes against security misconfiguration: a production server never shows debug pages (stack traces,
     * environment values) even if APP_DEBUG was left on, and every URL it generates uses HTTPS.
     */
    private function configureProductionSafety(): void
    {
        if (! $this->app->isProduction()) {
            return;
        }

        if (config('app.debug')) {
            config(['app.debug' => false]);
            Log::critical('APP_DEBUG=true in production was ignored. Set APP_DEBUG=false in the .env file.');
        }

        URL::forceHttps();
    }

    /**
     * Limits are generous for normal use: on a campus network many users share one public IP address.
     * Login has its own per-account limit (LoginRequest).
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('api', fn (Request $request) => $request->user()
            ? Limit::perMinute(600)->by('user:'.$request->user()->id)
            : Limit::perMinute(300)->by('ip:'.$request->ip()));

        // Login: stops one address from guessing passwords across many accounts (LoginRequest locks each account after 5 tries).
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(20)->by('ip:'.$request->ip()));

        // Registration and password reset: stop scripted sign-ups and e-mail flooding.
        RateLimiter::for('auth-forms', fn (Request $request) => [
            Limit::perMinute(30)->by('ip:'.$request->ip()),
            Limit::perMinute(5)->by('email:'.Str::lower((string) $request->input('email')).'|'.$request->ip()),
        ]);

        RateLimiter::for('uploads', fn (Request $request) => Limit::perMinute(10)->by('user:'.($request->user()?->id ?? $request->ip())));

        // Every AI run calls the model once per checklist item (paid with Claude, GPU time with a local model).
        RateLimiter::for('ai', fn (Request $request) => Limit::perMinute(10)->by('user:'.($request->user()?->id ?? $request->ip())));
    }
}
