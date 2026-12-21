<?php

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\StateCasts\OptionsArrayStateCast;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Enums\GridDirection;
use Filament\Tests\Fixtures\Enums\IntegerBackedEnum;
use Filament\Tests\Fixtures\Enums\StringBackedEnum;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\Fixtures\Models\Company;
use Filament\Tests\Fixtures\Models\Team;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Fixtures\Models\UserWithNativeQueryBuilder;
use Filament\Tests\TestCase;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Livewire\Component;

use function Filament\Tests\livewire;

uses(TestCase::class);

beforeEach(function (): void {
    Artisan::call('filament:assets');
});

describe('options', function (): void {
    it('can get `getOptions()` from static array', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options([
                'option1' => 'Option 1',
                'option2' => 'Option 2',
            ]);

        expect($checkboxList->getOptions())->toBe([
            'option1' => 'Option 1',
            'option2' => 'Option 2',
        ]);
    });

    it('can get `getOptions()` from enum class string', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(StringBackedEnum::class);

        $options = $checkboxList->getOptions();

        expect($options)->toBe([
            'one' => 'One',
            'two' => 'Two',
            'three' => 'Three',
        ]);
    });

    it('can get `getOptions()` from a `Closure`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(fn (): array => [
                'option1' => 'Option 1',
                'option2' => 'Option 2',
            ]);

        expect($checkboxList->getOptions())->toBe([
            'option1' => 'Option 1',
            'option2' => 'Option 2',
        ]);
    });
});

describe('`bulkToggleable()`', function (): void {
    it('can check `isBulkToggleable()` returns correct value', function (): void {
        $nonBulkToggleable = CheckboxList::make('options')
            ->options(['a' => 'A']);

        $bulkToggleable = CheckboxList::make('options')
            ->options(['a' => 'A'])
            ->bulkToggleable();

        expect($nonBulkToggleable->isBulkToggleable())->toBeFalse();
        expect($bulkToggleable->isBulkToggleable())->toBeTrue();
    });

    it('can set `bulkToggleable()` with a `Closure`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A'])
            ->bulkToggleable(static fn (): bool => true);

        expect($checkboxList->isBulkToggleable())->toBeTrue();
    });
});

describe('relationship name', function (): void {
    it('can get `getRelationshipName()` when relationship is set', function (): void {
        $withoutRelationship = CheckboxList::make('teams')
            ->options(['a' => 'A']);

        $withRelationship = CheckboxList::make('teams')
            ->relationship('teams', 'name');

        expect($withoutRelationship->getRelationshipName())->toBeNull();
        expect($withRelationship->getRelationshipName())->toBe('teams');
    });
});

describe('relationship title attribute', function (): void {
    it('can get `getRelationshipTitleAttribute()`', function (): void {
        $checkboxList = CheckboxList::make('teams')
            ->relationship('teams', 'name');

        expect($checkboxList->getRelationshipTitleAttribute())->toBe('name');
    });
});

describe('`hasOptionLabelFromRecordUsingCallback()`', function (): void {
    it('can check `hasOptionLabelFromRecordUsingCallback()` returns correct value', function (): void {
        $withoutCallback = CheckboxList::make('teams')
            ->relationship('teams', 'name');

        $withCallback = CheckboxList::make('teams')
            ->relationship('teams', 'name')
            ->getOptionLabelFromRecordUsing(fn ($record): string => $record->name);

        expect($withoutCallback->hasOptionLabelFromRecordUsingCallback())->toBeFalse();
        expect($withCallback->hasOptionLabelFromRecordUsingCallback())->toBeTrue();
    });
});

describe('`hasOptionDescriptionFromRecordUsingCallback()`', function (): void {
    it('can check `hasOptionDescriptionFromRecordUsingCallback()` returns correct value', function (): void {
        $withoutCallback = CheckboxList::make('teams')
            ->relationship('teams', 'name');

        $withCallback = CheckboxList::make('teams')
            ->relationship('teams', 'name')
            ->getOptionDescriptionFromRecordUsing(fn ($record): string => $record->description ?? '');

        expect($withoutCallback->hasOptionDescriptionFromRecordUsingCallback())->toBeFalse();
        expect($withCallback->hasOptionDescriptionFromRecordUsingCallback())->toBeTrue();
    });
});

describe('`searchable()`', function (): void {
    it('can check `isSearchable()` returns correct value', function (): void {
        $nonSearchable = CheckboxList::make('options')
            ->options(['a' => 'A']);

        $searchable = CheckboxList::make('options')
            ->options(['a' => 'A'])
            ->searchable();

        expect($nonSearchable->isSearchable())->toBeFalse();
        expect($searchable->isSearchable())->toBeTrue();
    });

    it('can set `searchable()` with a `Closure`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A'])
            ->searchable(static fn (): bool => true);

        expect($checkboxList->isSearchable())->toBeTrue();
    });
});

describe('enabled options', function (): void {
    it('can get enabled options using `getEnabledOptions()`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options([
                'active' => 'Active',
                'inactive' => 'Inactive',
                'archived' => 'Archived',
            ])
            ->disableOptionWhen(fn (string $value): bool => $value === 'archived');

        expect($checkboxList->getEnabledOptions())->toBe([
            'active' => 'Active',
            'inactive' => 'Inactive',
        ]);
    });
});

describe('action names', function (): void {
    it('can return correct action names', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A']);

        expect($checkboxList->getSelectAllActionName())->toBe('selectAll');
        expect($checkboxList->getDeselectAllActionName())->toBe('deselectAll');
    });
});

describe('`selectAllAction()`', function (): void {
    it('can modify select all action via `selectAllAction()` callback', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A'])
            ->bulkToggleable()
            ->selectAllAction(static fn ($action) => $action->label('Check All'));

        $action = $checkboxList->getSelectAllAction();

        expect($action->getLabel())->toBe('Check All');
    });

    it('returns fluent `$this` from `selectAllAction()`', function (): void {
        $checkboxList = CheckboxList::make('options');

        $result = $checkboxList->selectAllAction(static fn ($action) => $action);

        expect($result)->toBe($checkboxList);
    });
});

describe('`deselectAllAction()`', function (): void {
    it('can modify deselect all action via `deselectAllAction()` callback', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A'])
            ->bulkToggleable()
            ->deselectAllAction(static fn ($action) => $action->label('Uncheck All'));

        $action = $checkboxList->getDeselectAllAction();

        expect($action->getLabel())->toBe('Uncheck All');
    });
});

describe('option validation', function (): void {
    it('returns `true` for `hasInValidationOnMultipleValues()`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A']);

        expect($checkboxList->hasInValidationOnMultipleValues())->toBeTrue();
    });
});

describe('HTML allowing', function (): void {
    it('defaults `isHtmlAllowed()` to `false`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A']);

        expect($checkboxList->isHtmlAllowed())->toBeFalse();
    });

    it('can set `allowHtml()`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => '<b>Bold</b>'])
            ->allowHtml();

        expect($checkboxList->isHtmlAllowed())->toBeTrue();
    });

    it('can set `allowHtml()` with a `Closure`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A'])
            ->allowHtml(static fn (): bool => true);

        expect($checkboxList->isHtmlAllowed())->toBeTrue();
    });
});

describe('descriptions', function (): void {
    it('can set `descriptions()` and retrieve with `getDescription()`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options([
                'a' => 'Option A',
                'b' => 'Option B',
            ])
            ->descriptions([
                'a' => 'Description for A',
                'b' => 'Description for B',
            ]);

        expect($checkboxList->getDescription('a'))->toBe('Description for A');
        expect($checkboxList->getDescription('b'))->toBe('Description for B');
    });

    it('returns `null` from `getDescription()` for missing key', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A'])
            ->descriptions(['a' => 'Desc']);

        expect($checkboxList->getDescription('missing'))->toBeNull();
    });

    it('returns correct value from `hasDescription()`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A', 'b' => 'B'])
            ->descriptions(['a' => 'Has desc']);

        expect($checkboxList->hasDescription('a'))->toBeTrue();
        expect($checkboxList->hasDescription('b'))->toBeFalse();
    });

    it('can set `descriptions()` with a `Closure`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A'])
            ->descriptions(static fn (): array => ['a' => 'Dynamic desc']);

        expect($checkboxList->getDescription('a'))->toBe('Dynamic desc');
    });
});

describe('grid direction', function (): void {
    it('returns `null` for `getGridDirection()` by default', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A']);

        expect($checkboxList->getGridDirection())->toBeNull();
    });

    it('can set `gridDirection()` with a `GridDirection` enum', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A'])
            ->gridDirection(GridDirection::Column);

        expect($checkboxList->getGridDirection())->toBe(GridDirection::Column);
    });

    it('converts string to `GridDirection` enum in `getGridDirection()`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A'])
            ->gridDirection('column');

        expect($checkboxList->getGridDirection())->toBe(GridDirection::Column);
    });

    it('can set `gridDirection()` with a `Closure`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A'])
            ->gridDirection(static fn (): string => 'column');

        expect($checkboxList->getGridDirection())->toBe(GridDirection::Column);
    });
});

describe('pivot data', function (): void {
    it('returns empty array for `getPivotData()` by default', function (): void {
        $checkboxList = CheckboxList::make('teams')
            ->relationship('teams', 'name');

        expect($checkboxList->getPivotData())->toBe([]);
    });

    it('can set `pivotData()`', function (): void {
        $checkboxList = CheckboxList::make('teams')
            ->relationship('teams', 'name')
            ->pivotData(['is_active' => true]);

        expect($checkboxList->getPivotData())->toBe(['is_active' => true]);
    });

    it('can set `pivotData()` with a `Closure`', function (): void {
        $checkboxList = CheckboxList::make('teams')
            ->relationship('teams', 'name')
            ->pivotData(static fn (): array => ['role' => 'member']);

        expect($checkboxList->getPivotData())->toBe(['role' => 'member']);
    });
});

describe('search configuration', function (): void {
    it('returns `0` from `getSearchDebounce()` by default', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A']);

        expect($checkboxList->getSearchDebounce())->toBe(0);
    });

    it('can set `searchDebounce()`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A'])
            ->searchDebounce(500);

        expect($checkboxList->getSearchDebounce())->toBe(500);
    });

    it('returns default translation for `getNoSearchResultsMessage()`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A']);

        expect($checkboxList->getNoSearchResultsMessage())->toBeString();
        expect($checkboxList->getNoSearchResultsMessage())->not->toBeEmpty();
    });

    it('can set `noSearchResultsMessage()`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A'])
            ->noSearchResultsMessage('Nothing found');

        expect($checkboxList->getNoSearchResultsMessage())->toBe('Nothing found');
    });

    it('returns default translation for `getSearchPrompt()`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A']);

        expect($checkboxList->getSearchPrompt())->toBeString();
        expect($checkboxList->getSearchPrompt())->not->toBeEmpty();
    });

    it('can set `searchPrompt()`', function (): void {
        $checkboxList = CheckboxList::make('options')
            ->options(['a' => 'A'])
            ->searchPrompt('Type to search...');

        expect($checkboxList->getSearchPrompt())->toBe('Type to search...');
    });
});

it('renders an `Htmlable` `searchPrompt()` as text in attributes', function (): void {
    Schema::make(new class extends Livewire {})
        ->statePath('data')
        ->components([
            $checkboxList = CheckboxList::make('options')
                ->options(['a' => 'A'])
                ->searchable()
                ->searchPrompt(new HtmlString('<a href="https://example.com/?tab=" title="x x-init=window.labelScript=1 ">Q3 &amp; plan</a>')),
        ])
        ->fill();

    expect($checkboxList->toHtml())
        ->toContain('aria-label="Q3 &amp; plan"')
        ->toContain('placeholder="Q3 &amp; plan"')
        ->not->toContain('aria-label="<a')
        ->not->toContain('placeholder="<a');
});

describe('relationship name inference', function (): void {
    it('uses field name when `relationship()` name is `null`', function (): void {
        $checkboxList = CheckboxList::make('teams')
            ->relationship(titleAttribute: 'name');

        expect($checkboxList->getRelationshipName())->toBe('teams');
    });

    it('uses explicit name when provided to `relationship()`', function (): void {
        $checkboxList = CheckboxList::make('team_ids')
            ->relationship('teams', 'name');

        expect($checkboxList->getRelationshipName())->toBe('teams');
    });
});

describe('validation', function (): void {
    it('can automatically validate valid options', function (): void {
        livewire(CheckboxListWithStaticOptionsValidation::class)
            ->fillForm(['options' => ['one', 'two']])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(CheckboxListWithStaticOptionsValidation::class)
            ->fillForm(['options' => ['one', 'four']])
            ->call('save')
            ->assertHasFormErrors(['options.1' => ['in']]);
    });

    it('can automatically validate valid options with `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();

        livewire(CheckboxListWithBelongsToManyRelationshipValidation::class, ['record' => $user])
            ->fillForm(['teams' => $teams->take(2)->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(CheckboxListWithBelongsToManyRelationshipValidation::class, ['record' => $user])
            ->fillForm(['teams' => [(string) $teams->first()->id, '99999']])
            ->call('save')
            ->assertHasFormErrors(['teams.1' => ['in']]);
    });

    it('refreshes cached relationship options before validation', function (): void {
        $globalScopes = Team::getAllGlobalScopes();

        try {
            Team::addGlobalScope('name', static fn (Builder $query): Builder => $query->where('name', 'like', 'Alpha%'));

            $user = User::factory()->create();
            $team = Team::factory()->create(['name' => 'Alpha Team']);

            livewire(CheckboxListWithBelongsToManyRelationshipValidation::class, ['record' => $user])
                ->assertFormComponentExists('teams', function (CheckboxList $component) use ($team): bool {
                    expect($component->getInValidationRuleValues())->toContain($team->getKey());

                    $team->update(['name' => 'Beta Team']);

                    expect($component->getInValidationRuleValues())->not->toContain($team->getKey());

                    return true;
                });
        } finally {
            Team::setAllGlobalScopes($globalScopes);
        }
    });

    it('rejects disabled static options during validation', function (): void {
        livewire(CheckboxListWithDisabledOptions::class)
            ->fillForm(['statuses' => ['active', 'pending']])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(CheckboxListWithDisabledOptions::class)
            ->fillForm(['statuses' => ['active', 'archived']])
            ->call('save')
            ->assertHasFormErrors(['statuses.1' => ['in']]);
    });

    it('passes validation when state is blank', function (): void {
        livewire(CheckboxListWithStaticOptionsValidation::class)
            ->fillForm(['options' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(CheckboxListWithStaticOptionsValidation::class)
            ->fillForm(['options' => []])
            ->call('save')
            ->assertHasNoFormErrors();
    });

    it('rejects blank-only client state before clearing a required relationship', function (array $state): void {
        $team = Team::factory()->create();
        $user = User::factory()->create();
        $user->teams()->attach($team);

        CheckboxList::configureUsing(
            static fn (CheckboxList $component) => $component->required(),
            during: fn () => livewire(CheckboxListWithBelongsToManyRelationshipValidation::class, ['record' => $user])
                ->set('data.teams', $state)
                ->call('save')
                ->assertHasFormErrors(['teams' => ['prohibited']]),
        );

        expect($user->fresh()->teams->modelKeys())->toBe([$team->id]);
    })->with([
        'empty string' => [['']],
        'whitespace' => [[' ']],
    ]);

    it('preserves valid selections and optional blanks through validation and dehydration', function (mixed $state, array $expected, ?string $cast = null): void {
        $component = CheckboxList::make('options')
            ->options(['one' => 'One', 0 => 'Zero'])
            ->required(filled($state));

        if ($cast === 'enum') {
            $component->options(IntegerBackedEnum::class);
        } elseif ($cast === 'custom') {
            $component->stateCast(app(OptionsArrayStateCast::class, ['shouldCastToInteger' => false]));
        }

        $form = Schema::make(Livewire::make()->data(['options' => $state]))
            ->statePath('data')
            ->components([$component]);

        expect($form->getState())->toBe(['options' => $expected]);
    })->with([
        'valid option' => [['one'], ['one']],
        'integer zero' => [[0], [0]],
        'string zero' => [['0'], [0]],
        'null' => [null, []],
        'empty array' => [[], []],
        'enum zero' => [['0'], [IntegerBackedEnum::Zero], 'enum'],
        'custom cast zero' => [['0'], ['0'], 'custom'],
    ]);

    it('rejects nested client state with option membership validation', function (): void {
        livewire(CheckboxListWithStaticOptionsValidation::class)
            ->set('data.options', [['one']])
            ->call('save')
            ->assertHasFormErrors(['options.0' => ['in']]);
    });

    it('rejects existing values excluded by `modifyQueryUsing()` on a `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $inScope = Team::factory()->create(['name' => 'Alpha Team']);
        $outOfScope = Team::factory()->create(['name' => 'Beta Team']);

        livewire(CheckboxListWithBelongsToManyRelationshipAndModifyQueryValidation::class, ['record' => $user])
            ->fillForm(['teams' => [(string) $inScope->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(CheckboxListWithBelongsToManyRelationshipAndModifyQueryValidation::class, ['record' => $user])
            ->fillForm(['teams' => [(string) $inScope->id, (string) $outOfScope->id]])
            ->call('save')
            ->assertHasFormErrors(['teams.1' => ['in']]);
    });

    it('keeps the constraints of other relationships used by the relationship when validating options', function (): void {
        $company = Company::factory()->create();
        $otherCompany = Company::factory()->create();
        $user = User::factory()->create([
            'team_id' => Team::factory()->create(['company_id' => $company->id])->id,
        ]);
        $companyTeam = Team::factory()->create(['company_id' => $company->id]);
        $otherCompanyTeam = Team::factory()->create(['company_id' => $otherCompany->id]);

        livewire(CheckboxListWithRelationshipScopedByOtherRelationship::class, ['record' => $user])
            ->fillForm(['companyTeams' => [(string) $companyTeam->id, (string) $otherCompanyTeam->id]])
            ->call('save')
            ->assertHasFormErrors(['companyTeams.1' => ['in']]);

        expect($user->teams()->pluck('teams.id')->all())->toBeEmpty();

        livewire(CheckboxListWithRelationshipScopedByOtherRelationship::class, ['record' => $user])
            ->fillForm(['companyTeams' => [(string) $companyTeam->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($user->teams()->pluck('teams.id')->all())->toBe([$companyTeam->id]);
    });

    it('rejects non-array state before saving a `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $outOfScope = Team::factory()->create(['name' => 'Beta Team']);

        foreach ([(string) $outOfScope->id, json_encode([(string) $outOfScope->id]), false, 0] as $state) {
            livewire(CheckboxListWithBelongsToManyRelationshipAndModifyQueryValidation::class, ['record' => $user])
                ->set('data.teams', $state)
                ->call('save')
                ->assertHasFormErrors(['teams' => ['array']]);

            expect($user->fresh()->teams)->toBeEmpty();
        }
    });
});

describe('eager loading', function (): void {
    it('can load state from a `BelongsToMany` relationship using eager loaded data without additional queries', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();
        $user->teams()->attach($teams);

        $freshUser = $user->fresh();
        expect($freshUser->relationLoaded('teams'))->toBeFalse();

        DB::enableQueryLog();
        DB::flushQueryLog();

        livewire(CheckboxListWithBelongsToManyRelationship::class, ['record' => $freshUser])
            ->assertSchemaStateSet(function (array $state) use ($teams): array {
                expect(collect($state['teams'])->sort()->values()->all())
                    ->toBe($teams->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });

        $queriesWithoutEagerLoading = count(DB::getQueryLog());

        $eagerUser = $user->fresh();
        $eagerUser->load('teams');
        expect($eagerUser->relationLoaded('teams'))->toBeTrue();

        DB::flushQueryLog();

        livewire(CheckboxListWithBelongsToManyRelationship::class, ['record' => $eagerUser])
            ->assertSchemaStateSet(function (array $state) use ($teams): array {
                expect(collect($state['teams'])->sort()->values()->all())
                    ->toBe($teams->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });

        $queriesWithEagerLoading = count(DB::getQueryLog());
        DB::disableQueryLog();

        $queriesSaved = $queriesWithoutEagerLoading - $queriesWithEagerLoading;
        expect($queriesSaved)->toBe(1, "Expected to save 1 query with eager loading, but saved {$queriesSaved}");
    });

    it('does not use eager loaded data when `modifyQueryUsing()` is set', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();
        $user->teams()->attach($teams);

        $freshUser = $user->fresh();
        expect($freshUser->relationLoaded('teams'))->toBeFalse();

        DB::enableQueryLog();
        DB::flushQueryLog();

        livewire(CheckboxListWithBelongsToManyRelationshipAndModifyQuery::class, ['record' => $freshUser])
            ->assertSchemaStateSet(function (array $state) use ($teams): array {
                expect(collect($state['teams'])->sort()->values()->all())
                    ->toBe($teams->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });

        $queriesWithoutEagerLoading = count(DB::getQueryLog());

        $eagerUser = $user->fresh();
        $eagerUser->load('teams');
        expect($eagerUser->relationLoaded('teams'))->toBeTrue();

        DB::flushQueryLog();

        livewire(CheckboxListWithBelongsToManyRelationshipAndModifyQuery::class, ['record' => $eagerUser])
            ->assertSchemaStateSet(function (array $state) use ($teams): array {
                expect(collect($state['teams'])->sort()->values()->all())
                    ->toBe($teams->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });

        $queriesWithEagerLoading = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($queriesWithEagerLoading)->toBe($queriesWithoutEagerLoading);
    });

    it('loads relationship options without SQL inspection for custom drivers', function (bool $usesCustomLabels): void {
        $user = User::factory()->create(['name' => 'Native User']);
        Team::resolveRelationUsing('nativeUsers', static fn (Team $team): BelongsToMany => $team->belongsToMany(UserWithNativeQueryBuilder::class, 'team_user', 'team_id', 'user_id'));

        $checkboxList = CheckboxList::make('users')->relationship('nativeUsers', 'name');

        if ($usesCustomLabels) {
            $checkboxList->getOptionLabelFromRecordUsing(static fn (User $record): string => "User: {$record->name}");
        }

        Schema::make(Livewire::make())->model(Team::class)->components([$checkboxList])->getComponents();

        expect($checkboxList->getOptions())->toBe([$user->getKey() => $usesCustomLabels ? 'User: Native User' : 'Native User']);
    })->with([false, true]);

    it('caches relationship options separately for `Repeater` items whose relationship query is scoped by the item', function (): void {
        $relationship = RepeaterWithCheckboxListBelongsToManyRelationship::$relationship;

        try {
            Team::resolveRelationUsing('usersNamedAfterTeam', static fn (Team $team): BelongsToMany => $team->belongsToMany(User::class)
                ->where('users.name', 'like', "{$team->name}%"));
            RepeaterWithCheckboxListBelongsToManyRelationship::$relationship = 'usersNamedAfterTeam';

            $company = Company::factory()->create();
            Team::factory()->count(2)->create(['company_id' => $company->id, 'name' => 'Alpha']);
            Team::factory()->create(['company_id' => $company->id, 'name' => 'Beta']);
            $alphaUser = User::factory()->create(['name' => 'Alpha User']);
            $betaUser = User::factory()->create(['name' => 'Beta User']);

            DB::enableQueryLog();

            $repeater = livewire(RepeaterWithCheckboxListBelongsToManyRelationship::class, ['record' => $company->fresh()])
                ->instance()
                ->getSchema('form')
                ->getComponent('teams');

            $options = collect($repeater->getItems())
                ->map(static fn (Schema $item): array => [$item->getRecord()->name, array_keys(collect($item->getFlatComponents())->first(static fn ($component): bool => $component instanceof CheckboxList)->getOptions())])
                ->values()
                ->all();

            expect($options)->toEqualCanonicalizing([['Alpha', [$alphaUser->id]], ['Alpha', [$alphaUser->id]], ['Beta', [$betaUser->id]]]);

            // Items with the same relationship query share their options, so both "Alpha" teams only query them once.
            expect(collect(DB::getQueryLog())->pluck('query')->filter(static fn (string $query): bool => str_contains($query, 'like') && str_contains($query, 'order by')))->toHaveCount(2);
        } finally {
            RepeaterWithCheckboxListBelongsToManyRelationship::$relationship = $relationship;
        }
    });

    it('can load state from a `BelongsToMany` relationship inside a `Repeater` using eager loaded data without additional queries', function (): void {
        $undoRepeaterFake = Repeater::fake();

        $company = Company::factory()->create();
        $teams = Team::factory()->count(2)->create(['company_id' => $company->id]);
        $users = User::factory()->count(3)->create();

        foreach ($teams as $team) {
            $team->users()->attach($users);
        }

        DB::enableQueryLog();
        DB::flushQueryLog();

        livewire(RepeaterWithCheckboxListBelongsToManyRelationship::class, ['record' => $company->fresh()])
            ->assertSchemaStateSet(function (array $state) use ($users): array {
                expect($state['teams'])->toHaveCount(2);

                foreach ($state['teams'] as $teamState) {
                    expect(collect($teamState['users'])->sort()->values()->all())
                        ->toBe($users->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());
                }

                return [];
            });

        $queriesWithoutEagerLoading = count(DB::getQueryLog());

        DB::flushQueryLog();

        livewire(RepeaterWithCheckboxListBelongsToManyRelationshipEagerLoaded::class, ['record' => $company->fresh()])
            ->assertSchemaStateSet(function (array $state) use ($users): array {
                expect($state['teams'])->toHaveCount(2);

                foreach ($state['teams'] as $teamState) {
                    expect(collect($teamState['users'])->sort()->values()->all())
                        ->toBe($users->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());
                }

                return [];
            });

        $queriesWithEagerLoading = count(DB::getQueryLog());
        DB::disableQueryLog();

        $queriesSaved = $queriesWithoutEagerLoading - $queriesWithEagerLoading;
        expect($queriesSaved)->toBe(1, "Expected to save 1 query with eager loading, but saved {$queriesSaved}");

        $undoRepeaterFake();
    });
});

describe('relationship options', function (): void {
    it('uses backing values for automatic enum-cast relationship labels', function (): void {
        $team = Team::factory()->create(['name' => 'two']);
        $checkboxList = CheckboxList::make('teams')
            ->relationship('teams', 'name', modifyQueryUsing: static fn (Builder $query): Builder => $query->withCasts(['name' => StringBackedEnum::class]));
        $form = Schema::make(Livewire::make())->model(User::class)->statePath('data')->components([$checkboxList]);
        $form->fill();

        expect($checkboxList->getOptions())->toBe([$team->getKey() => 'two'])
            ->and($checkboxList->getOptions())->toBe([$team->getKey() => 'two'])
            ->and($form->toHtml())->toContain('two');
    });

    it('can get `getOptions()` from `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();

        livewire(CheckboxListWithBelongsToManyRelationship::class, ['record' => $user])
            ->assertFormComponentExists('teams', function (CheckboxList $component) use ($teams): bool {
                $options = $component->getOptions();

                expect($options)->toHaveCount(3);
                expect(array_values($options))->toContain($teams[0]->name);
                expect(array_values($options))->toContain($teams[1]->name);
                expect(array_values($options))->toContain($teams[2]->name);

                return true;
            });
    });

    it('can filter relationship options with `modifyQueryUsing()`', function (): void {
        $user = User::factory()->create();
        Team::factory()->create(['name' => 'Alpha Team']);
        Team::factory()->create(['name' => 'Beta Team']);
        Team::factory()->create(['name' => 'Gamma Team']);

        livewire(CheckboxListWithBelongsToManyRelationshipAndModifyQuery::class, ['record' => $user])
            ->assertFormComponentExists('teams', function (CheckboxList $component): bool {
                $options = $component->getOptions();

                expect($options)->toHaveCount(3);
                $optionValues = array_values($options);
                expect($optionValues[0])->toBe('Alpha Team');
                expect($optionValues[1])->toBe('Beta Team');
                expect($optionValues[2])->toBe('Gamma Team');

                return true;
            });
    });

    it('can use custom option labels from relationship via `getOptionLabelFromRecordUsing()`', function (): void {
        $user = User::factory()->create();
        Team::factory()->create(['name' => 'Alpha', 'description' => 'First team']);
        Team::factory()->create(['name' => 'Beta', 'description' => 'Second team']);

        livewire(CheckboxListWithCustomRelationshipLabel::class, ['record' => $user])
            ->assertFormComponentExists('teams', function (CheckboxList $component): bool {
                $options = $component->getOptions();

                expect($options)->toHaveCount(2);
                expect(array_values($options))->toContain('Alpha - First team');
                expect(array_values($options))->toContain('Beta - Second team');

                return true;
            });
    });
});

describe('saving relationships', function (): void {
    it('can save selected options to a `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();

        livewire(CheckboxListWithBelongsToManyRelationship::class, ['record' => $user])
            ->fillForm(['teams' => $teams->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save');

        expect($user->fresh()->teams)->toHaveCount(3);
    });

    it('can detach removed options from a `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();
        $user->teams()->attach($teams);

        livewire(CheckboxListWithBelongsToManyRelationship::class, ['record' => $user])
            ->fillForm(['teams' => $teams->take(2)->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save');

        expect($user->fresh()->teams)->toHaveCount(2);
    });

    it('can save with `pivotData()` using `syncWithPivotValues()`', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(2)->create();

        livewire(CheckboxListWithPivotData::class, ['record' => $user])
            ->fillForm(['teams' => $teams->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save');

        // The relationship does not expose `role` through `withPivot()`.
        $pivotRows = DB::table('team_user')
            ->where('user_id', $user->id)
            ->get();

        expect($pivotRows)->toHaveCount(2);
        expect($pivotRows->first()->role)->toBe('member');
        expect($pivotRows->last()->role)->toBe('member');
    });

    it('keeps records excluded by a query returned from `modifyQueryUsing()` attached when saving', function (): void {
        $user = User::factory()->create();
        $includedTeam = Team::factory()->create(['name' => 'Alpha Team']);
        $excludedTeam = Team::factory()->create(['name' => 'Beta Team']);
        $user->teams()->attach([$includedTeam->id, $excludedTeam->id]);

        livewire(CheckboxListWithBelongsToManyRelationshipAndReturnedModifiedQuery::class, ['record' => $user])
            ->assertSchemaStateSet(['teams' => [(string) $includedTeam->id]])
            ->fillForm(['teams' => []])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($user->teams()->pluck('teams.id')->all())->toBe([$excludedTeam->id]);
    });

    it('can save empty state to detach all from a `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(2)->create();
        $user->teams()->attach($teams);

        livewire(CheckboxListWithBelongsToManyRelationship::class, ['record' => $user])
            ->fillForm(['teams' => []])
            ->call('save');

        expect($user->fresh()->teams)->toHaveCount(0);
    });

    it('applies `modifyQueryUsing()` callback when saving a `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();

        $modifyCallCount = 0;
        CheckboxListWithBelongsToManyRelationshipAndModifyQueryThatCounts::$onModify = static function () use (&$modifyCallCount): void {
            $modifyCallCount++;
        };

        livewire(CheckboxListWithBelongsToManyRelationshipAndModifyQueryThatCounts::class, ['record' => $user])
            ->fillForm(['teams' => $teams->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save');

        expect($user->fresh()->teams)->toHaveCount(3);
        expect($modifyCallCount)->toBeGreaterThan(0);
    });

    it('invalidates the cached `BelongsToMany` relationship after save so a subsequent reload does not re-attach detached rows', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(2)->create();
        $user->teams()->attach($teams);

        $component = livewire(CheckboxListWithEagerLoadedBelongsToManyRelationship::class, ['record' => $user])
            ->fillForm(['teams' => []])
            ->call('save');

        expect($user->fresh()->teams)->toHaveCount(0)
            ->and($component->instance()->data['teams'])->toBe([]);

        $component->call('save');

        expect($user->fresh()->teams)->toHaveCount(0);
    });
});

describe('loading relationships', function (): void {
    it('loads attached `BelongsToMany` records when the relation is not eager-loaded', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();
        $user->teams()->attach($teams);

        $freshUser = $user->fresh();
        expect($freshUser->relationLoaded('teams'))->toBeFalse();

        livewire(CheckboxListWithBelongsToManyRelationship::class, ['record' => $freshUser])
            ->assertSchemaStateSet(function (array $state) use ($teams): array {
                expect(collect($state['teams'])->sort()->values()->all())
                    ->toBe($teams->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });
    });
});

describe('relationship options closure branches', function (): void {
    it('uses `getOptionDescriptionFromRecordUsing()` to set descriptions from relationship', function (): void {
        $user = User::factory()->create();
        Team::factory()->create(['name' => 'Alpha', 'description' => 'First team']);
        Team::factory()->create(['name' => 'Beta', 'description' => 'Second team']);

        livewire(CheckboxListWithRelationshipDescriptions::class, ['record' => $user])
            ->assertFormComponentExists('teams', function (CheckboxList $component): bool {
                $options = $component->getOptions();

                expect($options)->toHaveCount(2);

                expect($component->hasDescription(array_key_first($options)))->toBeTrue();

                return true;
            });
    });
});

describe('rendering', function (): void {
    it('can render with static `options()`', function (): void {
        livewire(RenderCheckboxListWithStaticOptions::class)
            ->assertSuccessful()
            ->assertSeeHtml('Option A')
            ->assertSeeHtml('Option B');
    });

    it('can render with `options()` from `Closure`', function (): void {
        livewire(RenderCheckboxListWithClosureOptions::class)
            ->assertSuccessful()
            ->assertSeeHtml('Dynamic A')
            ->assertSeeHtml('Dynamic B');
    });

    it('can render with `options()` from enum class string', function (): void {
        livewire(RenderCheckboxListWithEnumOptions::class)
            ->assertSuccessful()
            ->assertSeeHtml('One')
            ->assertSeeHtml('Two')
            ->assertSeeHtml('Three');
    });

    it('can render with `bulkToggleable()`', function (): void {
        livewire(RenderCheckboxListWithBulkToggleable::class)
            ->assertSuccessful();
    });

    it('can render with `bulkToggleable()` set via `Closure`', function (): void {
        livewire(RenderCheckboxListWithBulkToggleableClosure::class)
            ->assertSuccessful();
    });

    it('can render with `searchable()`', function (): void {
        livewire(RenderCheckboxListWithSearchable::class)
            ->assertSuccessful();
    });

    it('can render with `searchable()` set via `Closure`', function (): void {
        livewire(RenderCheckboxListWithSearchableClosure::class)
            ->assertSuccessful();
    });

    it('can render with `allowHtml()`', function (): void {
        livewire(RenderCheckboxListWithAllowHtml::class)
            ->assertSuccessful();
    });

    it('can render with `allowHtml()` set via `Closure`', function (): void {
        livewire(RenderCheckboxListWithAllowHtmlClosure::class)
            ->assertSuccessful();
    });

    it('can render with `descriptions()`', function (): void {
        livewire(RenderCheckboxListWithDescriptions::class)
            ->assertSuccessful()
            ->assertSeeHtml('Description for A')
            ->assertSeeHtml('Description for B');
    });

    it('can render with `descriptions()` set via `Closure`', function (): void {
        livewire(RenderCheckboxListWithDescriptionsClosure::class)
            ->assertSuccessful()
            ->assertSeeHtml('Dynamic desc');
    });

    it('can render with `gridDirection()` enum', function (): void {
        livewire(RenderCheckboxListWithGridDirectionEnum::class)
            ->assertSuccessful();
    });

    it('can render with `gridDirection()` string', function (): void {
        livewire(RenderCheckboxListWithGridDirectionString::class)
            ->assertSuccessful();
    });

    it('can render with `gridDirection()` set via `Closure`', function (): void {
        livewire(RenderCheckboxListWithGridDirectionClosure::class)
            ->assertSuccessful();
    });

    it('can render with `searchPrompt()`', function (): void {
        livewire(RenderCheckboxListWithSearchPrompt::class)
            ->assertSuccessful()
            ->assertSeeHtml('Type to search...');
    });

    it('can render with `noSearchResultsMessage()`', function (): void {
        livewire(RenderCheckboxListWithNoSearchResultsMessage::class)
            ->assertSuccessful()
            ->assertSeeHtml('Nothing found');
    });

    it('can render with `searchDebounce()`', function (): void {
        livewire(RenderCheckboxListWithSearchDebounce::class)
            ->assertSuccessful();
    });

    it('can render with `disableOptionWhen()`', function (): void {
        livewire(RenderCheckboxListWithDisabledOptionWhen::class)
            ->assertSuccessful()
            ->assertSeeHtml('Active')
            ->assertSeeHtml('Archived');
    });

    it('can render option values containing double quotes', function (): void {
        livewire(RenderCheckboxListWithQuotedOptionValues::class)
            ->assertSuccessful()
            ->assertSeeHtml('value="1/2&quot; wrench"');
    });
});

describe('browser interactions', function (): void {
    it('can search a `CheckboxList` after disabling it without changing checked values', function (): void {
        $this->actingAs(User::factory()->create());

        $page = visit('/checkbox-list-browser-test');

        $page
            ->assertVisible('[data-testid="checkbox-list-select-all"]')
            ->assertNoAccessibilityIssues()
            ->assertNoSmoke()
            ->fill('[data-testid="checkbox-list"] input[type="search"]', 'Óption B')
            ->assertMissing('[data-testid="checkbox-list"] input[value="a"]:visible')
            ->assertVisible('[data-testid="checkbox-list"] input[value="b"]')
            ->click('[data-testid="checkbox-list-select-all"]')
            ->assertChecked('[data-testid="checkbox-list"] input[value="b"]')
            ->click('[data-testid="checkbox-list-deselect-all"]')
            ->assertNotChecked('[data-testid="checkbox-list"] input[value="b"]')
            ->assertChecked('[data-testid="checkbox-list"] input[value="a"]')
            ->assertChecked('[data-testid="checkbox-list"] input[value="c"]')
            ->click('[data-testid="checkbox-list-disabled"]')
            ->assertDisabled('[data-testid="checkbox-list"] input[value="b"]')
            ->clear('[data-testid="checkbox-list"] input[type="search"]')
            ->assertVisible('[data-testid="checkbox-list"] input[value="a"]')
            ->assertVisible('[data-testid="checkbox-list"] input[value="c"]')
            ->assertChecked('[data-testid="checkbox-list"] input[value="a"]')
            ->assertNotChecked('[data-testid="checkbox-list"] input[value="b"]')
            ->assertChecked('[data-testid="checkbox-list"] input[value="c"]')
            ->assertNoAccessibilityIssues();

        $page->inDarkMode()
            ->assertVisible('[data-testid="checkbox-list-select-all"]')
            ->assertNoAccessibilityIssues()
            ->click('[data-testid="checkbox-list-disabled"]')
            ->assertDisabled('[data-testid="checkbox-list"] input[value="b"]')
            ->assertNoAccessibilityIssues();
    });
});

class CheckboxListWithBelongsToManyRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('teams')
                    ->relationship('teams', 'name'),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class CheckboxListWithEagerLoadedBelongsToManyRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->record->load('teams');
        $this->form->fill([]);
    }

    public function hydrate(): void
    {
        $this->record->load('teams');
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('teams')
                    ->relationship('teams', 'name'),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class CheckboxListWithBelongsToManyRelationshipAndModifyQuery extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('teams')
                    ->relationship(
                        'teams',
                        'name',
                        modifyQueryUsing: fn ($query) => $query->orderBy('name'),
                    ),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class CheckboxListWithBelongsToManyRelationshipAndModifyQueryThatCounts extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public static ?Closure $onModify = null;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('teams')
                    ->relationship(
                        'teams',
                        'name',
                        modifyQueryUsing: function ($query) {
                            (static::$onModify)?->__invoke();

                            return $query;
                        },
                    ),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RepeaterWithCheckboxListBelongsToManyRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public static string $relationship = 'users';

    public $data = [];

    public Company $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Repeater::make('teams')
                    ->relationship('teams')
                    ->schema([
                        TextInput::make('name'),
                        CheckboxList::make('users')
                            ->relationship(static::$relationship, 'name'),
                    ]),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RepeaterWithCheckboxListBelongsToManyRelationshipEagerLoaded extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public Company $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Repeater::make('teams')
                    ->relationship(
                        'teams',
                        modifyQueryUsing: fn ($query) => $query->with('users'),
                    )
                    ->schema([
                        TextInput::make('name'),
                        CheckboxList::make('users')
                            ->relationship('users', 'name'),
                    ]),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class CheckboxListWithCustomRelationshipLabel extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('teams')
                    ->relationship('teams', 'name')
                    ->getOptionLabelFromRecordUsing(fn (Team $record): string => "{$record->name} - {$record->description}"),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class CheckboxListWithStaticOptionsValidation extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('options')
                    ->options([
                        'one' => 'One',
                        'two' => 'Two',
                        'three' => 'Three',
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class CheckboxListWithBelongsToManyRelationshipValidation extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('teams')
                    ->relationship('teams', 'name'),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class CheckboxListWithBelongsToManyRelationshipAndModifyQueryValidation extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('teams')
                    ->relationship('teams', 'name', modifyQueryUsing: fn ($query) => $query->where('name', 'like', 'Alpha%')),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class CheckboxListWithRelationshipScopedByOtherRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('companyTeams')
                    ->relationship(titleAttribute: 'name'),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class CheckboxListWithBelongsToManyRelationshipAndReturnedModifiedQuery extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('teams')
                    ->relationship('teams', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->clone()->where('name', 'like', 'Alpha%')),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class CheckboxListWithDisabledOptions extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('statuses')
                    ->options([
                        'active' => 'Active',
                        'pending' => 'Pending',
                        'archived' => 'Archived',
                    ])
                    ->disableOptionWhen(fn (string $value): bool => $value === 'archived'),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class CheckboxListWithPivotData extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('teams')
                    ->relationship('teams', 'name')
                    ->pivotData(['role' => 'member']),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class CheckboxListWithRelationshipDescriptions extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('teams')
                    ->relationship('teams', 'name')
                    ->getOptionDescriptionFromRecordUsing(fn (Team $record): string => $record->description ?? ''),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithStaticOptions extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options([
                        'a' => 'Option A',
                        'b' => 'Option B',
                    ]),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithClosureOptions extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options(static fn (): array => [
                        'a' => 'Dynamic A',
                        'b' => 'Dynamic B',
                    ]),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithEnumOptions extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options(StringBackedEnum::class),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithBulkToggleable extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options(['a' => 'A', 'b' => 'B'])
                    ->bulkToggleable(),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithBulkToggleableClosure extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options(['a' => 'A', 'b' => 'B'])
                    ->bulkToggleable(static fn (): bool => true),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithSearchable extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options(['a' => 'A', 'b' => 'B'])
                    ->searchable(),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithSearchableClosure extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options(['a' => 'A', 'b' => 'B'])
                    ->searchable(static fn (): bool => true),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithAllowHtml extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options(['a' => '<b>Bold</b>', 'b' => 'Plain'])
                    ->allowHtml(),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithAllowHtmlClosure extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options(['a' => '<em>Italic</em>'])
                    ->allowHtml(static fn (): bool => true),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithDescriptions extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options([
                        'a' => 'Option A',
                        'b' => 'Option B',
                    ])
                    ->descriptions([
                        'a' => 'Description for A',
                        'b' => 'Description for B',
                    ]),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithDescriptionsClosure extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options(['a' => 'A'])
                    ->descriptions(static fn (): array => ['a' => 'Dynamic desc']),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithGridDirectionEnum extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options(['a' => 'A', 'b' => 'B'])
                    ->gridDirection(GridDirection::Column),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithGridDirectionString extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options(['a' => 'A', 'b' => 'B'])
                    ->gridDirection('column'),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithGridDirectionClosure extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options(['a' => 'A', 'b' => 'B'])
                    ->gridDirection(static fn (): string => 'column'),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithSearchPrompt extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options(['a' => 'A', 'b' => 'B'])
                    ->searchable()
                    ->searchPrompt('Type to search...'),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithNoSearchResultsMessage extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options(['a' => 'A'])
                    ->searchable()
                    ->noSearchResultsMessage('Nothing found'),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithSearchDebounce extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options(['a' => 'A', 'b' => 'B'])
                    ->searchable()
                    ->searchDebounce(500),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithDisabledOptionWhen extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options([
                        'active' => 'Active',
                        'archived' => 'Archived',
                    ])
                    ->disableOptionWhen(static fn (string $value): bool => $value === 'archived'),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RenderCheckboxListWithQuotedOptionValues extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CheckboxList::make('items')
                    ->options([
                        '1/2" wrench' => '1/2" wrench',
                        '3/8" wrench' => '3/8" wrench',
                    ]),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}
