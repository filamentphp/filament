<?php

namespace Filament\Tables;

use Filament\Context;
use Filament\Localization;
use Filament\Resources\ListSelection;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** @internal */
class TableSelection
{
    /**
     * @param  array<string, scalar | array<array-key, mixed>>  $filters
     * @param  array<string, string>  $attributes
     * @param  array<int|string, array{?string, int|string|null}>  $targets
     * @param  array<int|string, true>  $excluded
     */
    private function __construct(
        public array $filters,
        public array $attributes,
        private readonly int | string | null $page,
        private readonly int $perPage,
        public array $targets,
        public bool $all,
        private array $excluded = [],
        private ?string $token = null,
    ) {}

    /**
     * @param  array<string, mixed>  $pagination
     * @param  array<int|string, array{?string, int|string|null}>  $targets
     */
    public static function capture(ListSelection $list, array $pagination, array $targets, bool $all): self
    {
        $page = $pagination['cursor'] ?? $pagination['page'] ?? null;

        return new self($list->values, array_intersect_key($list->filterAttributes(), $list->values), is_int($page) || is_string($page) ? $page : null, $list->perPage, $targets, $all);
    }

    public static function scope(Context $context, Resource $resource, ?string $name, ?string $activeTab, Model $model): string
    {
        $user = Context::currentUser() ?? throw new AuthenticationException;

        return 'filament:table-selection:v2:' . hash('sha256', serialize([
            $user::class, $user->getAuthIdentifier() ?? throw new AuthenticationException,
            $context->request->route('filamentPanel'), $context->getTenantIdentity(), $context->request->path(),
            $activeTab, $context->getComponentDefinitionPath(), $context->getContainer(),
            $resource->getSlug(), $model::class, $model->getConnection()->getName(), $model->getTable(), $name,
        ])) . ':';
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function canonical(array $values): array
    {
        if (! array_is_list($values)) {
            ksort($values, SORT_STRING);
        }

        return array_map(static fn (mixed $value): mixed => is_array($value) ? self::canonical($value) : $value, $values);
    }

    /** @param array<string, mixed> $pagination */
    public static function restore(string $scope, mixed $token, ListSelection $list, array $pagination, bool $pageOnly, bool $clear): ?self
    {
        if (! is_string($token) || strlen($token) !== 40 || ! ctype_alnum($token)) {
            return null;
        }

        /** @var array{filters: array<string, scalar|array<array-key, mixed>>, attributes: array<string, string>, page: int|string|null, perPage: int, targets: array<int|string, array{?string, int|string|null}>, all: bool, excluded: array<int|string, true>, token: string}|null $stored */
        $stored = Cache::get($scope . $token);

        if (! is_array($stored) || array_diff_assoc($stored['attributes'], $list->filterAttributes())) {
            return null;
        }

        $snapshot = new self(...$stored);

        if ($pageOnly && ($snapshot->all || $snapshot->perPage !== $list->perPage || $snapshot->page !== ($pagination['cursor'] ?? $pagination['page'] ?? null))) {
            return null;
        }

        if (self::canonical($snapshot->filters) !== self::canonical($list->values)) {
            if ($clear) {
                return null;
            }

            // The frozen keys are no longer all matches of the displayed filters.
            $snapshot->all = false;
            $snapshot->excluded = [];
            $snapshot->attributes += array_intersect_key($list->filterAttributes(), $list->values);
        }

        return $snapshot;
    }

    /** @param array<int|string, array{?string, int|string|null}> $available */
    public function change(mixed $keys, bool $select, array $available): void
    {
        if (! is_array($keys) || ! array_is_list($keys) || ! $keys) {
            throw ValidationException::withMessages(['arguments.selection' => Localization::get('filament-tables::validation.choose_by_key')]);
        }

        foreach ($keys as $key) {
            if (! is_string($key)) {
                throw ValidationException::withMessages(['arguments.selection' => Localization::get('filament-tables::validation.choose_by_key')]);
            }

            if ($select) {
                if (! array_key_exists($key, $available)) {
                    throw ValidationException::withMessages(['arguments.selection' => Localization::get('filament-tables::validation.choose_selectable')]);
                }

                $this->targets += [$key => $available[$key]];
                unset($this->excluded[$key]);
            } elseif (array_key_exists($key, $this->targets)) {
                unset($this->targets[$key]);

                if ($this->all) {
                    $this->excluded[$key] = true;
                }
            }
        }
    }

    /** @param array<int|string, Record> $records */
    public function restrictToPage(array $records): void
    {
        if (array_diff_key($this->targets, $records)) {
            $this->targets = array_intersect_key($this->targets, $records);
            $this->token = null;
        }
    }

    public function checkLimit(?int $maximum): void
    {
        if ($maximum !== null && count($this->targets) > $maximum) {
            throw ValidationException::withMessages(['arguments.selection' => Localization::get('filament-tables::validation.max_selectable_records', ['max' => $maximum])]);
        }
    }

    /** @return array{token: string, count: int, all: bool, excluded: int} */
    public function store(string $scope, bool $changed): array
    {
        if ($changed || $this->token === null) {
            $this->token = Str::random(40);
            abort_unless(Cache::put($scope . $this->token, get_object_vars($this), now()->addHour()), 503);
        }

        return ['token' => $this->token, 'count' => count($this->targets), 'all' => $this->all, 'excluded' => count($this->excluded)];
    }
}
