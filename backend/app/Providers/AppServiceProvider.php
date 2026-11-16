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
use App\Services\Gad\Ai\OpenAiCompatibleScorer;
use App\Support\RecycleBin;
use App\Support\Settings;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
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
        $this->app->scoped(Settings::MEMO, fn () => new \ArrayObject);

        // Resolved only when a scoring job runs, so a missing key never breaks page loads.
        $this->app->bind(CriterionScorer::class, fn () => match (config('wgad.ai.provider')) {
            'claude' => new ClaudeCriterionScorer(new Client(apiKey: config('services.anthropic.key'))),
            'ollama' => new OllamaCriterionScorer,
            'gemini', 'groq', 'openai' => new OpenAiCompatibleScorer,
            default => throw new InvalidArgumentException('WGAD_AI_PROVIDER must be "gemini", "groq", "openai", "claude" or "ollama".'),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Password reset e-mails link to the React app's reset page, not to the API, in the WGAD e-mail design.
        ResetPassword::toMailUsing(function ($user, string $token) {
            $url = config('app.frontend_url')."/reset-password/{$token}?email=".urlencode($user->getEmailForPasswordReset());

            return (new MailMessage)
                ->subject('Reset your '.config('app.name').' password')
                ->action('Choose a new password', $url)
                ->markdown('mail.reset-password', [
                    'name' => $user->name,
                    'url' => $url,
                    'minutes' => config('auth.passwords.'.config('auth.defaults.passwords').'.expire'),
                ]);
        });

        // Every account needs a strong password that has not appeared in a known data breach (haveibeenpwned.com,
        // queried with only the first 5 characters of the SHA-1 hash). Tests skip the breach lookup: it needs the internet.
        Password::defaults(fn () => Password::min(10)
            ->letters()
            ->mixedCase()
            ->numbers()
            ->symbols()
            ->when(! $this->app->runningUnitTests(), fn (Password $rule) => $rule->uncompromised()));

        // Recycle bin: keep a copy of every deleted account, proposal and college/office (whatever deleted it), and
        // close its entry when the record comes back.
        foreach (RecycleBin::TYPES as $model) {
            $model::deleted(fn ($record) => RecycleBin::record($record));
        }
        User::restored(fn (User $user) => RecycleBin::markRestored($user));
        Proposal::restored(fn (Proposal $proposal) => RecycleBin::markRestored($proposal));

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

        // Login: the per-IP limit stops one address from guessing across many accounts; the per-account limit stops a
        // botnet guessing one account from many addresses (LoginRequest also locks each account+address after 5 tries).
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(20)->by('ip:'.$request->ip()),
            Limit::perMinute(10)->by('login-account:'.Str::lower((string) $request->input('email'))),
        ]);

        // Two-factor codes: each sign-in allows 5 wrong codes (TwoFactorChallenge); this stops one address from
        // cycling through many sign-ins to guess more.
        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(10)->by('ip:'.$request->ip()));

        // Changing a password asks for the current one: a stolen session must not be able to guess it.
        RateLimiter::for('password-change', fn (Request $request) => Limit::perMinute(5)->by('user:'.$request->user()?->id));

        // Excel exports and the printable report build a whole workbook or summary on every request.
        RateLimiter::for('exports', fn (Request $request) => Limit::perMinute(10)->by('user:'.$request->user()?->id));

        // Proposal documents and graded workbooks are read from disk; scorers open many, scrapers open thousands.
        RateLimiter::for('downloads', fn (Request $request) => Limit::perMinute(60)->by('user:'.$request->user()?->id));

        // Full page loads of the React app (navigation inside the app does not reach the server).
        RateLimiter::for('pages', fn (Request $request) => Limit::perMinute(300)->by('ip:'.$request->ip()));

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
