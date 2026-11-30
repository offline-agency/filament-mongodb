<?php

namespace App\Providers;

use App\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeApplicationServiceProvider;

/**
 * Telescope for the blog (dev dependency): native watchers, filter, hidden parameters and gate.
 *
 * Livewire sends form fields inside components.*.updates (keys such as "data.password") and inside the JSON
 * snapshot, where Telescope's dot-notation hideRequestParameters() cannot reach. The filter below redacts the
 * same sensitive keys there before an entry is stored.
 */
class TelescopeServiceProvider extends TelescopeApplicationServiceProvider
{
    /** Form fields that never reach Telescope, wherever they appear in a request or response. */
    public const SENSITIVE = ['password', 'password_confirmation', 'current_password', 'remember_token', 'api_token', '_token'];

    public function register(): void
    {
        config(['database.connections.telescope' => [
            'driver' => 'sqlite',
            'database' => env('TELESCOPE_DB_DATABASE', database_path('telescope.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);

        $this->hideSensitiveRequestDetails();

        $recordEverything = $this->app->environment(['local', 'testing']);

        Telescope::filter(function (IncomingEntry $entry) use ($recordEverything) {
            if ($entry->type === 'request') {
                foreach (['payload', 'response'] as $part) {
                    if (is_array($entry->content[$part] ?? null)) {
                        $entry->content[$part] = self::redact($entry->content[$part]);
                    }
                }
            }

            return $recordEverything
                || $entry->isReportableException()
                || $entry->isFailedRequest()
                || $entry->isFailedJob()
                || $entry->isScheduledTask()
                || $entry->hasMonitoredTag();
        });
    }

    protected function hideSensitiveRequestDetails(): void
    {
        Telescope::hideRequestParameters(self::SENSITIVE);
        Telescope::hideResponseParameters(self::SENSITIVE);
        Telescope::hideRequestHeaders(['cookie', 'set-cookie', 'x-csrf-token', 'x-xsrf-token', 'authorization']);
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public static function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            $field = is_string($key) ? last(explode('.', $key)) : null; // Livewire update keys: "data.password"

            if ($field !== null && in_array($field, self::SENSITIVE, true) && $value !== null && $value !== '') {
                $data[$key] = '********';
            } elseif (is_array($value)) {
                $data[$key] = self::redact($value);
            } elseif ($key === 'snapshot' && is_string($value) && is_array($snapshot = json_decode($value, true))) {
                $data[$key] = json_encode(self::redact($snapshot));
            }
        }

        return $data;
    }

    /** Who may open /telescope outside the local environment: the e-mail addresses in TELESCOPE_VIEWERS. */
    protected function gate(): void
    {
        Gate::define('viewTelescope', fn (User $user) => in_array($user->email, array_filter(explode(',', (string) env('TELESCOPE_VIEWERS', ''))), true));
    }
}
