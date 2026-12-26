<?php

namespace Filament\Commands;

use Filament\Inspection;
use Filament\Panel;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'filament:inspect')]
class InspectCommand extends Command
{
    protected $signature = 'filament:inspect
        {panel : The panel ID}
        {--user= : Resolve dynamic settings for the user with this ID}
        {--state= : Form state as JSON, used with --user}
        {--json : Print the inspection as JSON}
        {--compare= : List the changes since a saved JSON inspection}';

    protected $description = 'Show which interfaces expose a panel\'s reads and actions, and their restrictions';

    public function handle(): int
    {
        $id = $this->argument('panel');

        if (! is_string($id) || ! app()->bound("filament.panels.{$id}")) {
            $this->components->error('There is no panel with that ID.');

            return self::FAILURE;
        }

        /** @var Panel $panel */
        $panel = app("filament.panels.{$id}");
        $inspection = $panel->inspect();
        $user = $this->option('user');
        $state = $this->option('state');

        if (is_string($state) && (! is_string($user) || ($user === ''))) {
            $this->components->error('Pass --user with --state.');

            return self::FAILURE;
        }

        $formState = is_string($state) ? json_decode($state, true) : [];

        if (! is_array($formState) || (($formState !== []) && array_is_list($formState))) {
            $this->components->error('The form state must be a JSON object.');

            return self::FAILURE;
        }

        if (is_string($user) && ($user !== '')) {
            $guard = Auth::guard();
            $provider = method_exists($guard, 'getProvider') ? $guard->getProvider() : null;
            $authenticatable = ($provider instanceof UserProvider) ? $provider->retrieveById($user) : null;

            if (! $authenticatable instanceof Authenticatable) {
                $this->components->error("There is no user with the ID [{$user}].");

                return self::FAILURE;
            }

            /** @var array<string, mixed> $formState */
            $inspection = $inspection->as($authenticatable, $formState);
        }

        $json = json_encode($inspection, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $facts = self::decode($json);
        $compare = $this->option('compare');

        if (is_string($compare) && ($compare !== '')) {
            if (! is_file($compare)) {
                $this->components->error("There is no inspection at [{$compare}].");

                return self::FAILURE;
            }

            $changes = Inspection::compare(self::decode((string) file_get_contents($compare)), $facts);

            if ($changes === []) {
                $this->components->info('Nothing changed.');
            }

            foreach ($changes as $change) {
                $this->components->twoColumnDetail($change['path'], self::describe($change['before']) . ' → ' . self::describe($change['after']));
            }

            return self::SUCCESS;
        }

        if ($this->option('json')) {
            $this->line($json);

            return self::SUCCESS;
        }

        $this->list($facts, '');

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $facts */
    private function list(array $facts, string $prefix): void
    {
        foreach ($facts as $key => $value) {
            if (Inspection::isGroup($value)) {
                $this->list($value, "{$prefix}{$key}.");
            } else {
                $this->components->twoColumnDetail($prefix . $key, self::describe($value));
            }
        }
    }

    /** @return array<string, mixed> */
    private static function decode(string $json): array
    {
        $value = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return is_array($value) ? array_combine(array_map(strval(...), array_keys($value)), $value) : [];
    }

    private static function describe(mixed $fact): string
    {
        if (! is_array($fact) || ! isset($fact['state'])) {
            return $fact === null ? 'absent' : self::value($fact);
        }

        return match ($fact['state']) {
            'none' => 'none',
            'fixed' => self::value($fact['value'] ?? null),
            'dynamic' => 'dynamic: ' . self::value($fact['source'] ?? null) . (array_key_exists('resolved', $fact) ? ', resolves to ' . self::value($fact['resolved']) : ''),
            default => 'unknown: ' . self::value($fact['reason'] ?? null),
        };
    }

    private static function value(mixed $value): string
    {
        return is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
