<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Settings the administrator edits in the app (Admin → Settings), stored in the settings table.
 * A key that was never saved falls back to its default, so the .env value keeps applying until an admin changes it.
 */
class Settings
{
    private const CACHE_KEY = 'wgad:settings';

    public const MEMO = 'wgad.settings.memo';

    /**
     * @return array<string, array{default: string|int|bool, rules: list<string>}>
     */
    public static function definitions(): array
    {
        return [
            'institution_name' => ['default' => 'Mindoro State University', 'rules' => ['required', 'string', 'max:150']],
            'campus_name' => ['default' => 'Bongabong Campus', 'rules' => ['required', 'string', 'max:150']],
            'office_name' => ['default' => 'Gender and Development (GAD) Office', 'rules' => ['required', 'string', 'max:150']],
            // New and revised proposals go straight to a scorer's "To score" list instead of waiting for the admin.
            'auto_assign_scorer' => ['default' => true, 'rules' => ['required', 'boolean']],
            // The main scorer (user id, 0 = none): every new proposal goes to them, and only they pass proposals to
            // other scorers for help and return proposals a helper scored.
            'main_scorer_id' => ['default' => 0, 'rules' => ['required', 'integer', 'min:0']],
            'max_active_scorers' => ['default' => (int) config('wgad.max_active_scorers'), 'rules' => ['required', 'integer', 'min:1', 'max:100']],
            // The administrator's switch; AI scoring also needs WGAD_AI_ENABLED and ANTHROPIC_API_KEY on the server.
            'ai_enabled' => ['default' => true, 'rules' => ['required', 'boolean']],
            // Account lockout after wrong passwords (LoginRequest). The bounds keep it from being set uselessly
            // loose or so strict that one typo locks people out; the route-level login limits stay on regardless.
            'login_lockout_enabled' => ['default' => true, 'rules' => ['required', 'boolean']],
            'login_max_attempts' => ['default' => 3, 'rules' => ['required', 'integer', 'min:2', 'max:10']],
            'login_lockout_minutes' => ['default' => 2, 'rules' => ['required', 'integer', 'min:1', 'max:60']],
            // Two-factor sign-in: after the password, a one-time code sent by e-mail (TwoFactorChallenge). Off until
            // an administrator turns it on, because it needs working e-mail (MAIL_* in the .env file).
            'two_factor_enabled' => ['default' => false, 'rules' => ['required', 'boolean']],
            // Guided tours start by themselves the first time a user signs in (and opens the scoring page). Users can
            // always start them again from Settings → Walkthrough.
            'walkthrough_enabled' => ['default' => true, 'rules' => ['required', 'boolean']],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return array_map(fn (array $definition) => $definition['rules'], self::definitions());
    }

    public static function get(string $key): string|int|bool
    {
        $values = self::all();

        if (! array_key_exists($key, $values)) {
            throw new InvalidArgumentException("Unknown setting [{$key}].");
        }

        return $values[$key];
    }

    /**
     * @return array<string, string|int|bool>
     */
    public static function all(): array
    {
        // Read once per request (or queued job): settings are asked for many times while answering one.
        $memo = self::memo();
        if (isset($memo['values'])) {
            return $memo['values'];
        }

        $stored = Cache::rememberForever(self::CACHE_KEY, fn () => Setting::query()->get()
            ->mapWithKeys(fn (Setting $setting) => [$setting->key => $setting->value])
            ->all());

        $values = [];
        foreach (self::definitions() as $key => $definition) {
            $values[$key] = array_key_exists($key, $stored) ? self::cast($stored[$key], $definition['default']) : $definition['default'];
        }

        return $memo['values'] = $values;
    }

    /**
     * Per-request memo for values derived from the settings (cleared by put()). Registered as a scoped binding,
     * so a queue worker starts every job with a fresh one.
     *
     * @return \ArrayObject<string, mixed>
     */
    public static function memo(): \ArrayObject
    {
        return app(self::MEMO);
    }

    /**
     * Save validated values. Unknown keys are ignored.
     *
     * @param  array<string, mixed>  $values
     * @return list<string> the keys whose value changed
     */
    public static function put(array $values, ?int $userId = null): array
    {
        $definitions = self::definitions();
        $current = self::all();
        $changed = [];

        foreach (array_intersect_key($values, $definitions) as $key => $value) {
            $value = self::cast($value, $definitions[$key]['default']);
            if ($current[$key] === $value) {
                continue;
            }

            Setting::updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $userId]);
            $changed[] = $key;
        }

        Cache::forget(self::CACHE_KEY);
        self::memo()->exchangeArray([]);

        return $changed;
    }

    /**
     * Give a stored or submitted value the type of the setting's default.
     */
    private static function cast(mixed $value, string|int|bool $default): string|int|bool
    {
        return match (true) {
            is_bool($default) => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            is_int($default) => (int) $value,
            default => trim((string) $value),
        };
    }
}
