<?php

namespace Filament\Tests\Tables\Columns;

use BackedEnum;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Table;
use Filament\Tests\Fixtures\Enums\IntegerBackedEnum;
use Filament\Tests\Fixtures\Enums\StringBackedEnum;
use Filament\Tests\Fixtures\Livewire\UsersTable;
use Filament\Tests\Fixtures\Models\Company;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\Team;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Fixtures\Models\UserWithEnumTeam;
use Filament\Tests\Fixtures\Models\UserWithNativeQueryBuilder;
use Filament\Tests\Fixtures\Pages\SelectBrowserTest;
use Filament\Tests\Tables\TestCase;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use LogicException;

use function Filament\Tests\livewire;

uses(TestCase::class);

describe('validation and relationship state', function (): void {
    it('isolates validation state from cached relationship state', function (bool $warmCache, string $input, bool $isValid): void {
        $author = User::factory()->create(['json' => ['status' => 'Pending']]);
        $post = Post::factory()->create(['author_id' => $author->getKey()]);
        $column = SelectColumn::make('author.json.status')
            ->table(livewire(TestTableWithSelectColumn::class)->instance()->getTable())
            ->record($post)
            ->options(['Pending' => 'Pending', 'Approved' => 'Approved', 'Blocked' => 'Blocked'])
            ->disableOptionWhen(static fn (string $value): bool => $value === 'Blocked')
            ->tooltip(static fn (string $state, User $relatedRecord): string => "{$state}:{$relatedRecord->getKey()}");

        if ($warmCache) {
            expect($column->getState())->toBe('Pending');
        }

        if ($isValid) {
            $column->validate($input);
        } else {
            expect(fn () => $column->validate($input))->toThrow(ValidationException::class);
        }

        expect($column->getState())->toBe('Pending')
            ->and($column->getRelatedRecords()[0]->is($author))->toBeTrue()
            ->and($column->toEmbeddedHtml())->toContain("Pending:{$author->getKey()}");
    })->with([false, true])->with([
        'valid option' => ['Approved', true],
        'missing option' => ['Missing', false],
        'disabled option' => ['Blocked', false],
    ]);

    it('rejects unsupported inline option types before persistence', function (mixed $input, string $optionsSource, bool $isOptionDisabled): void {
        $post = Post::factory()->create(['rating' => 3]);
        $component = livewire(TestTableWithSelectColumn::class)->instance();
        $column = $component->getTable()->getColumn('rating')
            ->options(match ($optionsSource) {
                'grouped' => ['Ratings' => [0 => 'Zero', 1 => 'One', 3 => 'Three']],
                default => [0 => 'Zero', 1 => 'One', 3 => 'Three'],
            })
            ->validationAttribute('rating selection')
            ->validationMessages(['string' => 'Invalid :attribute.'])
            ->disableOptionWhen(static fn ($value): bool => $isOptionDisabled && in_array($value, [0, '0', 1, '1'], strict: true));

        if ($optionsSource === 'custom label') {
            $column->getOptionLabelUsing(static fn (): string => 'Custom label');
        }

        $response = $component->updateTableColumnState('rating', (string) $post->getKey(), $input);

        expect($post->fresh()->rating)->toBe(3)
            ->and($response)->toBe(['error' => 'Invalid rating selection.']);
    })->with([
        'whole float' => [1.0],
        'fractional float' => [1.5],
        'true' => [true],
        'false' => [false],
        'array' => [[1]],
        'empty array' => [[]],
    ])->with(['static', 'grouped', 'custom label'])->with([false, true]);

    it('preserves supported inline option values and hooks', function (mixed $input, bool $isOptionDisabled): void {
        $post = Post::factory()->create(['rating' => 3]);
        $component = livewire(TestTableWithSelectColumn::class)->instance();

        if ($input instanceof IntegerBackedEnum) {
            $component->getTable()->query(Post::query()->withCasts(['rating' => IntegerBackedEnum::class]));
        }

        $updatedStates = [];
        $component->getTable()->getColumn('rating')
            ->disableOptionWhen(static fn (): bool => $isOptionDisabled)
            ->afterStateUpdated(function ($state) use (&$updatedStates): void {
                $updatedStates[] = $state;
            });

        $response = $component->updateTableColumnState('rating', (string) $post->getKey(), $input);

        expect($post->fresh()->rating)->toBe($isOptionDisabled ? 3 : 1)
            ->and($updatedStates)->toBe($isOptionDisabled ? [] : [$input]);

        if ($isOptionDisabled) {
            expect($response)->toHaveKey('error');
        } else {
            expect($response)->toBe($input);
        }
    })->with([
        'enabled string' => ['1', false],
        'disabled string' => ['1', true],
        'enabled integer' => [1, false],
        'disabled integer' => [1, true],
        'enabled integer-backed enum' => [IntegerBackedEnum::One, false],
    ]);

    it('checks `disableOptionWhen()` with the option key that it is rendered with', function (mixed $input): void {
        $post = Post::factory()->create(['rating' => 3]);
        $component = livewire(TestTableWithSelectColumn::class)->instance();
        $component->getTable()->getColumn('rating')
            ->disableOptionWhen(static fn ($value): bool => $value === 1);

        $response = $component->updateTableColumnState('rating', (string) $post->getKey(), $input);

        expect($post->fresh()->rating)->toBe(3)
            ->and($response)->toHaveKey('error');
    })->with([
        'string' => ['1'],
        'integer' => [1],
    ]);

    it('preserves public validation and label resolution for supported values', function (mixed $input, array $options, string $label, bool $usesCustomLabel): void {
        $post = Post::factory()->create();
        $column = SelectColumn::make('rating')
            ->table(livewire(TestTableWithSelectColumn::class)->instance()->getTable())
            ->record($post)
            ->options(['Options' => $options]);

        if ($usesCustomLabel) {
            $column->getOptionLabelUsing(static fn ($value): ?string => $value === $input ? $label : null);
        }

        $column->validate($input);
        $column->state($input);

        expect($column->getOptionLabel(withDefault: false))->toBe($label);
    })->with([
        'string' => ['one', ['one' => 'One'], 'One'],
        'integer' => [1, [1 => 'One'], 'One'],
        'integer-backed enum' => [IntegerBackedEnum::One, [1 => 'One'], 'One'],
        'string-backed enum' => [StringBackedEnum::One, ['one' => 'One'], 'One'],
        'Stringable' => [str('one'), ['one' => 'One'], 'One'],
        'numeric Stringable' => [str('1'), [1 => 'One'], 'One'],
    ])->with([false, true]);

    it('preserves nullable inline placeholders', function (mixed $input): void {
        $post = Post::factory()->create(['author_id' => User::factory()->create()->getKey()]);
        $component = livewire(TestTableWithRelationshipSelectColumn::class)->instance();

        expect($component->updateTableColumnState('author_id', (string) $post->getKey(), $input))->toBeNull()
            ->and($post->fresh()->author_id)->toBeNull();
    })->with(['empty string' => [''], 'null' => [null]]);
});

describe('native select', function (): void {
    it('can set `native()` to `false` and get with `isNative()`', function (): void {
        expect(SelectColumn::make('status')->native(false)->isNative())->toBeFalse();
    });

    it('defaults `isNative()` to `true`', function (): void {
        expect(SelectColumn::make('status')->isNative())->toBeTrue();
    });

    it('can set `native()` with a `Closure`', function (): void {
        expect(SelectColumn::make('status')->native(static fn (): bool => false)->isNative())->toBeFalse();
    });
});

describe('option search and limits', function (): void {
    it('can set `searchableOptions()` and get with `areOptionsSearchable()`', function (): void {
        expect(SelectColumn::make('status')->searchableOptions()->areOptionsSearchable())->toBeTrue();
    });

    it('defaults `areOptionsSearchable()` to `false`', function (): void {
        expect(SelectColumn::make('status')->areOptionsSearchable())->toBeFalse();
    });

    it('can set `optionsLimit()` and get with `getOptionsLimit()`', function (): void {
        expect(SelectColumn::make('status')->optionsLimit(100)->getOptionsLimit())->toBe(100);
    });

    it('defaults `getOptionsLimit()` to `50`', function (): void {
        expect(SelectColumn::make('status')->getOptionsLimit())->toBe(50);
    });

    it('can set `optionsLimit()` with a `Closure`', function (): void {
        expect(SelectColumn::make('status')->optionsLimit(static fn (): int => 100)->getOptionsLimit())->toBe(100);
    });
});

describe('option presentation', function (): void {
    it('can set `position()` and get with `getPosition()`', function (): void {
        expect(SelectColumn::make('status')->position('bottom')->getPosition())->toBe('bottom');
    });

    it('defaults `getPosition()` to `null`', function (): void {
        expect(SelectColumn::make('status')->getPosition())->toBeNull();
    });

    it('can set `position()` with a `Closure`', function (): void {
        expect(SelectColumn::make('status')->position(static fn (): string => 'bottom')->getPosition())->toBe('bottom');
    });

    it('can set `wrapOptionLabels()` to `false` and get with `canOptionLabelsWrap()`', function (): void {
        expect(SelectColumn::make('status')->wrapOptionLabels(false)->canOptionLabelsWrap())->toBeFalse();
    });

    it('defaults `canOptionLabelsWrap()` to `true`', function (): void {
        expect(SelectColumn::make('status')->canOptionLabelsWrap())->toBeTrue();
    });

    it('can set `wrapOptionLabels()` with a `Closure`', function (): void {
        expect(SelectColumn::make('status')->wrapOptionLabels(static fn (): bool => false)->canOptionLabelsWrap())->toBeFalse();
    });

    it('can set `allowOptionsHtml()` and get with `isOptionsHtmlAllowed()`', function (): void {
        expect(SelectColumn::make('status')->allowOptionsHtml()->isOptionsHtmlAllowed())->toBeTrue();
    });

    it('defaults `isOptionsHtmlAllowed()` to `false`', function (): void {
        expect(SelectColumn::make('status')->isOptionsHtmlAllowed())->toBeFalse();
    });
});

describe('option loading', function (): void {
    it('can set `preloadOptions()` and get with `areOptionsPreloaded()`', function (): void {
        expect(SelectColumn::make('status')->preloadOptions()->areOptionsPreloaded())->toBeTrue();
    });

    it('defaults `areOptionsPreloaded()` to `false`', function (): void {
        expect(SelectColumn::make('status')->areOptionsPreloaded())->toBeFalse();
    });

    it('can set `rememberOptions()` and get with `areOptionsRemembered()`', function (): void {
        expect(SelectColumn::make('status')->rememberOptions()->areOptionsRemembered())->toBeTrue();
    });

    it('evaluates record-specific options once for each rendered cell', function (bool $isNative): void {
        $posts = Post::factory()->count(2)->sequence(['rating' => 1], ['rating' => 2])->create();
        $calls = 0;
        $column = SelectColumn::make('rating')
            ->table(livewire(TestTableWithSelectColumn::class)->instance()->getTable())
            ->native($isNative)
            ->options(static function (Post $record) use (&$calls): array {
                $calls++;

                return [$record->rating => "Rating {$record->rating} of post {$record->getKey()}"];
            });

        foreach ($posts as $post) {
            expect($column->record($post)->toEmbeddedHtml())->toContain("Rating {$post->rating} of post {$post->getKey()}");
        }

        expect($calls)->toBe(2);
    })->with([
        'native' => true,
        'not native' => false,
    ]);
});

describe('option search fields and messages', function (): void {
    it('can set `searchOptionLabels()` to `false` and get with `shouldSearchOptionLabels()`', function (): void {
        expect(SelectColumn::make('status')->searchOptionLabels(false)->shouldSearchOptionLabels())->toBeFalse();
    });

    it('defaults `shouldSearchOptionLabels()` to `true`', function (): void {
        expect(SelectColumn::make('status')->shouldSearchOptionLabels())->toBeTrue();
    });

    it('can set `searchOptionValues()` and get with `shouldSearchOptionValues()`', function (): void {
        expect(SelectColumn::make('status')->searchOptionValues()->shouldSearchOptionValues())->toBeTrue();
    });

    it('defaults `shouldSearchOptionValues()` to `false`', function (): void {
        expect(SelectColumn::make('status')->shouldSearchOptionValues())->toBeFalse();
    });

    it('can set `forceOptionsSearchCaseInsensitive()` and get with `isOptionsSearchForcedCaseInsensitive()`', function (): void {
        $column = SelectColumn::make('status');

        expect($column->isOptionsSearchForcedCaseInsensitive())->toBeNull();

        $column->forceOptionsSearchCaseInsensitive();

        expect($column->isOptionsSearchForcedCaseInsensitive())->toBeTrue();

        $column->forceOptionsSearchCaseInsensitive(false);

        expect($column->isOptionsSearchForcedCaseInsensitive())->toBeFalse();
    });

    it('can set `optionsLoadingMessage()` and get with `getOptionsLoadingMessage()`', function (): void {
        $column = SelectColumn::make('status');

        expect($column->getOptionsLoadingMessage())->toBeString();
        expect($column->getOptionsLoadingMessage())->not->toBeEmpty();

        $column->optionsLoadingMessage('Please wait...');

        expect($column->getOptionsLoadingMessage())->toBe('Please wait...');
    });

    it('can set `optionsSearchDebounce()` and get with `getOptionsSearchDebounce()`', function (): void {
        $column = SelectColumn::make('status')
            ->optionsSearchDebounce(500);

        expect($column->getOptionsSearchDebounce())->toBe(500);
    });

    it('can set `noOptionsMessage()` and get with `getNoOptionsMessage()`', function (): void {
        $column = SelectColumn::make('status')
            ->noOptionsMessage('Nothing here');

        expect($column->getNoOptionsMessage())->toBe('Nothing here');
    });

    it('returns `false` for `hasOptionsRelationship()` by default', function (): void {
        expect(SelectColumn::make('status')->hasOptionsRelationship())->toBeFalse();
    });

    it('returns `null` for `getOptionsRelationshipName()` by default', function (): void {
        expect(SelectColumn::make('status')->getOptionsRelationshipName())->toBeNull();
    });
});

describe('`getSearchableOptionFields()` logic', function (): void {
    it('returns `[label]` by default', function (): void {
        $column = SelectColumn::make('status');

        expect($column->getSearchableOptionFields())->toBe(['label']);
    });

    it('returns `[value]` when only values searchable', function (): void {
        $column = SelectColumn::make('status')
            ->searchOptionLabels(false)
            ->searchOptionValues();

        expect($column->getSearchableOptionFields())->toBe(['value']);
    });

    it('returns `[label, value]` when both searchable', function (): void {
        $column = SelectColumn::make('status')
            ->searchOptionValues();

        expect($column->getSearchableOptionFields())->toBe(['label', 'value']);
    });
});

describe('`searchableOptions()` with array', function (): void {
    it('sets search columns from array and enables searchable', function (): void {
        $column = SelectColumn::make('status')
            ->searchableOptions(['name', 'email']);

        expect($column->areOptionsSearchable())->toBeTrue();
        expect($column->getOptionsSearchColumns())->toBe(['name', 'email']);
    });

    it('clears search columns when set with boolean', function (): void {
        $column = SelectColumn::make('status')
            ->searchableOptions(['name', 'email'])
            ->searchableOptions(true);

        expect($column->areOptionsSearchable())->toBeTrue();
        expect($column->getOptionsSearchColumns())->toBeNull();
    });
});

describe('`getOptionsSearchResults()` logic', function (): void {
    it('returns empty array when no callback is set', function (): void {
        $column = SelectColumn::make('status');

        expect($column->getOptionsSearchResults('test'))->toBe([]);
    });

    it('returns results from custom callback', function (): void {
        $column = SelectColumn::make('status')
            ->getOptionsSearchResultsUsing(static fn (string $search): array => ['found' => "Result: {$search}"]);

        expect($column->getOptionsSearchResults('hello'))->toBe(['found' => 'Result: hello']);
    });
});

describe('`hasDynamicOptions()` logic', function (): void {
    it('returns `false` when options is a static array', function (): void {
        $column = SelectColumn::make('status')
            ->options(['a' => 'A']);

        expect($column->hasDynamicOptions())->toBeFalse();
    });

    it('returns `true` when options is a `Closure`', function (): void {
        $column = SelectColumn::make('status')
            ->options(static fn (): array => ['a' => 'A']);

        expect($column->hasDynamicOptions())->toBeTrue();
    });
});

describe('`hasDynamicOptionsSearchResults()` logic', function (): void {
    it('returns `false` by default', function (): void {
        $column = SelectColumn::make('status');

        expect($column->hasDynamicOptionsSearchResults())->toBeFalse();
    });

    it('returns `true` when callback is set', function (): void {
        $column = SelectColumn::make('status')
            ->getOptionsSearchResultsUsing(static fn (): array => []);

        expect($column->hasDynamicOptionsSearchResults())->toBeTrue();
    });
});

describe('`hasOptionLabelFromRecordUsingCallback()` logic', function (): void {
    it('returns `false` by default', function (): void {
        $column = SelectColumn::make('status');

        expect($column->hasOptionLabelFromRecordUsingCallback())->toBeFalse();
    });

    it('returns `true` when callback is set', function (): void {
        $column = SelectColumn::make('status')
            ->getOptionLabelFromRecordUsing(static fn ($record): string => $record->name);

        expect($column->hasOptionLabelFromRecordUsingCallback())->toBeTrue();
    });
});

describe('`optionsRelationship()` closure: options', function (): void {
    it('loads options from `BelongsTo` relationship', function (): void {
        $users = User::factory()->count(3)->create();
        Post::factory()->create(['author_id' => $users[0]->id]);

        livewire(TestTableWithRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column) use ($users): bool {
                $options = $column->getOptions();

                expect($options)->toHaveCount(3);
                expect($options[$users[0]->id])->toBe($users[0]->name);
                expect($options[$users[1]->id])->toBe($users[1]->name);

                return true;
            });
    });

    it('loads relationship options without SQL inspection for custom drivers', function (): void {
        $author = User::factory()->create(['name' => 'Native Author']);
        $post = Post::factory()->create(['author_id' => $author->getKey()]);
        Post::resolveRelationUsing('nativeAuthor', static fn (Post $post): BelongsTo => $post->belongsTo(UserWithNativeQueryBuilder::class, 'author_id'));

        $column = SelectColumn::make('author_id')
            ->table(livewire(TestTableWithSelectColumn::class)->instance()->getTable())
            ->record($post)
            ->optionsRelationship('nativeAuthor', 'name')
            ->rememberOptions();

        expect($column->getOptions())->toBe([$author->getKey() => 'Native Author']);
    });

    it('remembers options separately for each row when the relationship is scoped by the row', function (): void {
        $company = Company::factory()->create();
        $otherCompany = Company::factory()->create();
        $companyTeams = Team::factory()->count(2)->create(['company_id' => $company->id]);
        $otherCompanyTeams = Team::factory()->count(2)->create(['company_id' => $otherCompany->id]);
        $user = User::factory()->create(['team_id' => $companyTeams[0]->id]);
        $sameTeamUser = User::factory()->create(['team_id' => $companyTeams[0]->id]);
        $otherCompanyUser = User::factory()->create(['team_id' => $otherCompanyTeams[0]->id]);

        DB::enableQueryLog();

        // Rendering the table gets the options of every row.
        $column = livewire(TestTableWithRelationshipScopedByRecordSelectColumn::class)
            ->instance()
            ->getTable()
            ->getColumn('team_id');

        expect(array_keys($column->record($user)->getOptions()))->toEqualCanonicalizing($companyTeams->modelKeys())
            ->and(array_keys($column->record($otherCompanyUser)->getOptions()))->toEqualCanonicalizing($otherCompanyTeams->modelKeys())
            ->and(array_keys($column->record($sameTeamUser)->getOptions()))->toEqualCanonicalizing($companyTeams->modelKeys());

        // Rows with the same relationship query share their options, so they are only queried once for both users in the same team.
        expect(collect(DB::getQueryLog())->pluck('query')->filter(static fn (string $query): bool => str_contains($query, 'company_id') && str_contains($query, 'order by')))->toHaveCount(2);
    });

    it('remembers options separately for each row when the relationship removes a global scope for some rows', function (): void {
        $globalScopes = Team::getAllGlobalScopes();
        $relationship = TestTableWithRelationshipScopedByRecordSelectColumn::$relationship;

        try {
            Team::addGlobalScope('visible', static fn (Builder $query): Builder => $query->where('teams.name', '!=', 'Hidden Team'));
            User::resolveRelationUsing('teamIncludingHiddenForAdmins', static function (User $user): BelongsTo {
                $relationship = $user->belongsTo(Team::class, 'team_id');

                return ($user->name === 'Admin') ? $relationship->withoutGlobalScope('visible') : $relationship;
            });
            TestTableWithRelationshipScopedByRecordSelectColumn::$relationship = 'teamIncludingHiddenForAdmins';

            $visibleTeam = Team::factory()->create(['name' => 'Visible Team']);
            $hiddenTeam = Team::factory()->create(['name' => 'Hidden Team']);
            $user = User::factory()->create(['name' => 'User', 'team_id' => $visibleTeam->id]);
            $admin = User::factory()->create(['name' => 'Admin', 'team_id' => $visibleTeam->id]);

            $column = livewire(TestTableWithRelationshipScopedByRecordSelectColumn::class)
                ->instance()
                ->getTable()
                ->getColumn('team_id');

            expect(array_keys($column->record($user)->getOptions()))->toBe([$visibleTeam->id])
                ->and(array_keys($column->record($admin)->getOptions()))->toEqualCanonicalizing([$visibleTeam->id, $hiddenTeam->id]);
        } finally {
            Team::setAllGlobalScopes($globalScopes);
            TestTableWithRelationshipScopedByRecordSelectColumn::$relationship = $relationship;
        }
    });

    it('returns empty options when searchable and not preloaded', function (): void {
        User::factory()->create();
        Post::factory()->create(['author_id' => User::first()->id]);

        livewire(TestTableWithSearchableRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column): bool {
                $options = $column->getOptions();

                // When searchable + not preloaded, options closure returns null which becomes []
                expect($options)->toBe([]);

                return true;
            });
    });

    it('loads options with `getOptionLabelFromRecordUsing()` callback', function (): void {
        $user = User::factory()->create(['name' => 'John Doe']);
        Post::factory()->create(['author_id' => $user->id]);

        livewire(TestTableWithCustomLabelRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column) use ($user): bool {
                $options = $column->getOptions();

                expect($options[$user->id])->toBe("Author: {$user->name}");

                return true;
            });
    });
});

describe('`optionsRelationship()` closure: search results', function (): void {
    it('returns search results from relationship', function (): void {
        User::factory()->create(['name' => 'Alice Smith']);
        User::factory()->create(['name' => 'Bob Jones']);
        User::factory()->create(['name' => 'Alice Johnson']);
        Post::factory()->create(['author_id' => User::first()->id]);

        livewire(TestTableWithRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column): bool {
                $results = $column->getOptionsSearchResults('Alice');

                expect($results)->toHaveCount(2);
                expect(array_values($results))->each->toContain('Alice');

                return true;
            });
    });
});

describe('`optionsRelationship()` closure: option label', function (): void {
    it('resolves label from title attribute for selected record', function (): void {
        $user = User::factory()->create(['name' => 'Jane Doe']);
        $post = Post::factory()->create(['author_id' => $user->id]);

        livewire(TestTableWithRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column) use ($post): bool {
                $column->record($post);

                $label = $column->getOptionLabel();

                expect($label)->toBe('Jane Doe');

                return true;
            });
    });

    it('resolves label using `getOptionLabelFromRecordUsing()` callback', function (): void {
        $user = User::factory()->create(['name' => 'Custom User']);
        $post = Post::factory()->create(['author_id' => $user->id]);

        livewire(TestTableWithCustomLabelRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column) use ($post, $user): bool {
                $column->record($post);

                $label = $column->getOptionLabel();

                expect($label)->toBe("Author: {$user->name}");

                return true;
            });
    });
});

describe('rendering', function (): void {
    it('can render', function (): void {
        Post::factory()->count(5)->create();

        livewire(TestTableWithSelectColumn::class)
            ->assertSuccessful()
            ->assertCanRenderTableColumn('rating');
    });

    it('can display different option values', function (): void {
        Post::factory()->create(['rating' => 1]);
        Post::factory()->create(['rating' => 3]);
        Post::factory()->create(['rating' => 5]);

        livewire(TestTableWithSelectColumn::class)
            ->assertSuccessful();
    });

    it('can render with `native(false)`', function (): void {
        Post::factory()->create();
        livewire(RenderSelectColumnWithNonNative::class)->assertSuccessful();
    });

    it('can render with `native()` set via `Closure`', function (): void {
        Post::factory()->create();
        livewire(RenderSelectColumnWithClosureNative::class)->assertSuccessful();
    });

    it('can render with `searchableOptions()`', function (): void {
        Post::factory()->create();
        livewire(RenderSelectColumnWithSearchable::class)->assertSuccessful();
    });

    it('can render with `optionsLimit()`', function (): void {
        Post::factory()->create();
        livewire(RenderSelectColumnWithOptionsLimit::class)->assertSuccessful();
    });

    it('can render with `optionsLimit()` set via `Closure`', function (): void {
        Post::factory()->create();
        livewire(RenderSelectColumnWithClosureOptionsLimit::class)->assertSuccessful();
    });

    it('can render with `position()`', function (): void {
        Post::factory()->create();
        livewire(RenderSelectColumnWithPosition::class)->assertSuccessful();
    });

    it('can render with `position()` set via `Closure`', function (): void {
        Post::factory()->create();
        livewire(RenderSelectColumnWithClosurePosition::class)->assertSuccessful();
    });

    it('can render with `wrapOptionLabels(false)`', function (): void {
        Post::factory()->create();
        livewire(RenderSelectColumnWithNoWrapLabels::class)->assertSuccessful();
    });

    it('can render with `wrapOptionLabels()` set via `Closure`', function (): void {
        Post::factory()->create();
        livewire(RenderSelectColumnWithClosureWrapLabels::class)->assertSuccessful();
    });

    it('can render with `allowOptionsHtml()`', function (): void {
        Post::factory()->create();
        livewire(RenderSelectColumnWithAllowHtml::class)->assertSuccessful();
    });

    it('can render with `preloadOptions()`', function (): void {
        Post::factory()->create();
        livewire(RenderSelectColumnWithPreload::class)->assertSuccessful();
    });

    it('can render with `noOptionsMessage()`', function (): void {
        Post::factory()->create();
        livewire(RenderSelectColumnWithNoOptionsMessage::class)->assertSuccessful();
    });

    it('can render with `optionsSearchDebounce()`', function (): void {
        Post::factory()->create();
        livewire(RenderSelectColumnWithSearchDebounce::class)->assertSuccessful();
    });

    it('can render with `optionsLoadingMessage()`', function (): void {
        Post::factory()->create();
        livewire(RenderSelectColumnWithLoadingMessage::class)->assertSuccessful();
    });

    it('omits fallback labels from initial and server select column data without changing `getOptionLabel()`', function (string $source, bool $allowsHtml): void {
        $fallback = '<em>Unmatched & literal</em>';
        $column = SelectColumn::make('title')->native(false)->allowOptionsHtml($allowsHtml)
            ->table(livewire(TestTableWithSelectColumn::class)->instance()->getTable())
            ->record(Post::factory()->create(['title' => $fallback]))
            ->options($source === 'grouped' ? ['Group' => ['known' => 'Known']] : ['known' => 'Known']);

        if ($source === 'callback') {
            $column->getOptionLabelUsing(static fn (): ?string => null);
        }

        expect($column->getOptionLabel())->toBe($fallback);

        expect($column->toEmbeddedHtml())
            ->toContain('initialOptionLabel: null,')
            ->toContain('data-option-label=""');
    })->with(['static', 'grouped', 'callback'])->with([false, true]);

    it('does not transform a missing select column label into a configured label', function (): void {
        $column = SelectColumn::make('title')->native(false)->allowOptionsHtml()
            ->table(livewire(TestTableWithSelectColumn::class)->instance()->getTable())
            ->record(Post::factory()->create(['title' => 'missing']))
            ->getOptionLabelUsing(static fn (): ?string => null)
            ->transformOptionsForJsUsing(static fn (array $options): array => array_map(
                static fn ($label, $value): array => ['label' => $label ?? '<b>Configured replacement</b>', 'value' => $value],
                $options,
                array_keys($options),
            ));

        expect($column->toEmbeddedHtml())
            ->toContain('initialOptionLabel: null,')
            ->toContain('data-option-label=""');
    });

    it('preserves configured HTML labels in initial and server select column data', function (bool $usesHtmlString, bool $allowsHtml): void {
        $label = $usesHtmlString ? new HtmlString('<b>Configured</b>') : '<b>Configured</b>';
        $column = SelectColumn::make('title')->native(false)->allowOptionsHtml($allowsHtml)
            ->table(livewire(TestTableWithSelectColumn::class)->instance()->getTable())
            ->record(Post::factory()->create(['title' => 'known']))
            ->options(['known' => $label]);

        expect($column->getOptionLabel())->toBe((string) $label);

        expect($column->toEmbeddedHtml())
            ->toContain('initialOptionLabel: ' . Js::from((string) $label))
            ->toContain('data-option-label="' . e((string) $label) . '"');
    })->with([false, true])->with([false, true]);

    it('renders non-finite numbers as text', function (): void {
        $column = SelectColumn::make('rating')
            ->table(livewire(TestTableWithSelectColumn::class)->instance()->getTable())
            ->record(Post::factory()->create())
            ->options([0 => 'Zero', 1 => 'One'])
            ->state(INF)
            ->tooltip(static fn (float $state): string => "Tooltip {$state}");

        expect($column->toEmbeddedHtml())
            ->toContain("state: 'INF'")
            ->toContain('data-option-label="INF"');
    });
});

describe('relationship options, labels, and updates', function (): void {
    it('uses backing values for automatic enum-cast relationship labels', function (string $enum, string | int $label, bool $isNative): void {
        $author = User::factory()->create(['name' => $label]);
        $post = Post::factory()->create(['author_id' => $author->getKey()]);
        $column = SelectColumn::make('author_id')
            ->table(livewire(TestTableWithSelectColumn::class)->instance()->getTable())
            ->record($post)
            ->optionsRelationship('author', 'name', modifyQueryUsing: static fn (Builder $query): Builder => $query->withCasts(['name' => $enum]))
            ->native($isNative)
            ->searchableOptions()
            ->preloadOptions();

        expect($column->getOptionLabel())->toBe((string) $label)
            ->and($column->getOptions())->toBe([$author->getKey() => $label])
            ->and($column->getOptionsSearchResults((string) $label))->toBe([$author->getKey() => $label])
            ->and($column->getOptionsForJs()[0]['label'])->toBe($label)
            ->and($column->toHtml())->toContain((string) $label);
    })->with([
        'string' => [StringBackedEnum::class, 'two'],
        'integer zero' => [IntegerBackedEnum::class, 0],
    ])->with([false, true]);

    it('uses the backing value for an eager-loaded enum-cast relationship label without querying', function (): void {
        $author = User::factory()->create(['name' => 'two']);
        $author->mergeCasts(['name' => StringBackedEnum::class]);
        $post = Post::factory()->create(['author_id' => $author->getKey()])->setRelation('author', $author);
        $column = SelectColumn::make('author_id')
            ->table(livewire(TestTableWithSelectColumn::class)->instance()->getTable())
            ->record($post)
            ->optionsRelationship('author', 'name');

        DB::enableQueryLog();
        DB::flushQueryLog();

        try {
            expect($column->getOptionLabel())->toBe('two')
                ->and(DB::getQueryLog())->toBe([]);
        } finally {
            DB::disableQueryLog();
        }
    });

    it('uses the backing value only for an enum default after a null label callback', function (BackedEnum $state, string $value, bool $injectsValue, ?string $label): void {
        $column = SelectColumn::make('title')
            ->table(livewire(TestTableWithSelectColumn::class)->instance()->getTable())
            ->record(new Post)
            ->state($state)
            ->getOptionLabelUsing($injectsValue ? static function ($value) use ($state, $label): ?string {
                expect($value)->toBe($state);

                return $label;
            } : static fn (): ?string => $label);

        expect($column->getOptionLabel())->toBe($label ?? $value)
            ->and($column->getOptionLabel(withDefault: false))->toBe($label);
    })->with([
        [StringBackedEnum::Two, 'two'],
        [IntegerBackedEnum::Zero, '0'],
    ])->with([false, true])->with([null, '']);

    it('applies `modifyQueryUsing` inside `getOptionsFromRelationship()`', function (): void {
        User::factory()->create(['name' => 'Alpha']);
        User::factory()->create(['name' => 'Hidden']);
        Post::factory()->create();

        livewire(TestTableWithFilteredRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column): bool {
                $options = $column->getOptions();

                expect(array_values($options))->toBe(['Alpha']);

                return true;
            });
    });

    it('respects a custom limit set inside `modifyQueryUsing()` for `getOptionsFromRelationship()`', function (): void {
        User::factory()->count(20)->create();
        Post::factory()->create();

        livewire(TestTableWithLimitedRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column): bool {
                expect($column->getOptions())->toHaveCount(3);
                expect($column->getOptionsLimit())->toBe(3);

                return true;
            });
    });

    it('preserves an existing `orderBy` from `modifyQueryUsing()` in `getOptionsFromRelationship()`', function (): void {
        $beta = User::factory()->create(['name' => 'Beta']);
        User::factory()->create(['name' => 'Alpha']);
        User::factory()->create(['name' => 'Gamma']);
        Post::factory()->create(['author_id' => $beta->id]);

        livewire(TestTableWithOrderedRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column): bool {
                $options = $column->getOptions();

                expect(array_values($options))->toBe(['Gamma', 'Beta', 'Alpha']);

                return true;
            });
    });

    it('handles JSON path `titleAttribute` in `getOptionsFromRelationship()`', function (): void {
        $alpha = User::factory()->create(['name' => 'Alpha', 'json' => ['nickname' => 'Ace']]);
        User::factory()->create(['name' => 'Beta', 'json' => ['nickname' => 'Bee']]);
        Post::factory()->create(['author_id' => $alpha->id]);

        livewire(TestTableWithJsonPathRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column): bool {
                $options = $column->getOptions();

                expect(array_values($options))->toEqualCanonicalizing(['Ace', 'Bee']);

                return true;
            });
    });

    it('applies `modifyQueryUsing` inside `getOptionsSearchResultsFromRelationship()`', function (): void {
        User::factory()->create(['name' => 'Alpha Match']);
        User::factory()->create(['name' => 'Hidden Match']);
        Post::factory()->create();

        livewire(TestTableWithFilteredRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column): bool {
                $results = $column->getOptionsSearchResults('Match');

                expect(array_values($results))->toBe(['Alpha Match']);

                return true;
            });
    });

    it('uses `getOptionLabelFromRecordUsing()` callback inside `getOptionsSearchResultsFromRelationship()`', function (): void {
        $user = User::factory()->create(['name' => 'Custom User']);
        Post::factory()->create();

        livewire(TestTableWithCustomLabelRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column) use ($user): bool {
                $results = $column->getOptionsSearchResults('Custom');

                expect($results[$user->id])->toBe("Author: {$user->name}");

                return true;
            });
    });

    it('handles JSON path `titleAttribute` in `getOptionsSearchResultsFromRelationship()`', function (): void {
        $alpha = User::factory()->create(['name' => 'Alpha', 'json' => ['nickname' => 'Ace']]);
        User::factory()->create(['name' => 'Beta', 'json' => ['nickname' => 'Bee']]);
        Post::factory()->create(['author_id' => $alpha->id]);

        livewire(TestTableWithJsonPathRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column): bool {
                $results = $column->getOptionsSearchResults('Ace');

                expect(array_values($results))->toEqualCanonicalizing(['Ace']);

                return true;
            });
    });

    it('respects a custom limit inside `modifyQueryUsing()` for `getOptionsSearchResultsFromRelationship()`', function (): void {
        User::factory()->count(10)->create(['name' => 'Match Me']);
        Post::factory()->create();

        livewire(TestTableWithLimitedSearchableRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column): bool {
                $results = $column->getOptionsSearchResults('Match');

                expect($results)->toHaveCount(2);
                expect($column->getOptionsLimit())->toBe(2);

                return true;
            });
    });

    it('preserves an existing `orderBy` from `modifyQueryUsing()` in `getOptionsSearchResultsFromRelationship()`', function (): void {
        User::factory()->create(['name' => 'Match Beta']);
        User::factory()->create(['name' => 'Match Alpha']);
        User::factory()->create(['name' => 'Match Gamma']);
        Post::factory()->create();

        livewire(TestTableWithOrderedRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column): bool {
                $results = $column->getOptionsSearchResults('Match');

                expect(array_values($results))->toBe(['Match Gamma', 'Match Beta', 'Match Alpha']);

                return true;
            });
    });

    it('resolves the eager-loaded relationship label with `getOptionLabel()`', function (): void {
        $user = User::factory()->create(['name' => 'Eager Loaded']);
        $post = Post::factory()->create(['author_id' => $user->id]);

        livewire(TestTableWithRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column) use ($post, $user): bool {
                $post->setRelation('author', $user);
                $column->record($post);

                expect($column->getOptionLabel())->toBe('Eager Loaded');

                return true;
            });
    });

    it('falls back to a query when the eager-loaded relation key does not match the state inside `getOptionLabelFromRelationship()`', function (): void {
        $databaseAuthor = User::factory()->create(['name' => 'From Database']);
        $unrelated = User::factory()->create(['name' => 'Wrongly Loaded']);
        $post = Post::factory()->create(['author_id' => $databaseAuthor->id]);

        livewire(TestTableWithRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column) use ($post, $unrelated): bool {
                $post->setRelation('author', $unrelated);
                $column->record($post);

                expect($column->getOptionLabel())->toBe('From Database');

                return true;
            });
    });

    it('returns `null` from `getOptionLabelFromRelationship()` when no record matches the state', function (): void {
        $user = User::factory()->create();
        Post::factory()->create(['author_id' => $user->id]);

        livewire(TestTableWithRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column): bool {
                $missingPost = new Post(['author_id' => 999999]);
                $missingPost->id = 999999;
                $column->record($missingPost);

                expect($column->getOptionLabel(withDefault: false))->toBeNull();

                return true;
            });
    });

    it('handles JSON path `titleAttribute` in `getOptionLabelFromRelationship()`', function (): void {
        $user = User::factory()->create(['name' => 'Alpha', 'json' => ['nickname' => 'Ace']]);
        $post = Post::factory()->create(['author_id' => $user->id]);

        livewire(TestTableWithJsonPathRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column) use ($post, $user): bool {
                $post->setRelation('author', $user);
                $column->record($post);

                expect($column->getOptionLabel())->toBe('Ace');

                return true;
            });
    });

    it('applies `modifyQueryUsing()` inside `getOptionLabelFromRelationship()` fallback query', function (): void {
        $hiddenUser = User::factory()->create(['name' => 'Hidden']);
        $post = Post::factory()->create(['author_id' => $hiddenUser->id]);

        livewire(TestTableWithFilteredRelationshipSelectColumn::class)
            ->assertTableColumnExists('author_id', function (SelectColumn $column) use ($post): bool {
                $post->setRelation('author', null);
                $column->record($post);

                expect($column->getOptionLabel(withDefault: false))->toBeNull();

                return true;
            });
    });

    it('rejects an `updateTableColumnState` call with a value excluded by `modifyQueryUsing`', function (): void {
        $inScopeUser = User::factory()->create(['name' => 'Alpha User']);
        $outOfScopeUser = User::factory()->create(['name' => 'Beta User']);
        $post = Post::factory()->create(['author_id' => $inScopeUser->id]);

        livewire(TestTableWithFilteredRelationshipSelectColumn::class)
            ->call('updateTableColumnState', 'author_id', (string) $post->getKey(), $outOfScopeUser->getKey());

        // The validation error in `updateTableColumnState` is caught and returned as ['error' => …]
        // (rather than thrown), so we assert the persisted state was not mutated.
        expect($post->fresh()->author_id)->toBe($inScopeUser->id);
    });

    it('rejects a relationship record whose canonical key differs from the submitted state', function (string $modifier, bool $usesCustomLabel): void {
        $allowed = User::factory()->create(['name' => 'Allowed']);
        $excluded = User::factory()->create(['name' => 'Excluded']);
        $post = Post::factory()->create(['author_id' => $excluded->getKey()])->load('author');

        $column = SelectColumn::make('author_id')
            ->table(livewire(TestTableWithRelationshipSelectColumn::class)->instance()->getTable())
            ->record($post)
            ->optionsRelationship('author', 'name', modifyQueryUsing: match ($modifier) {
                'orWhere' => static fn (Builder $query, ?string $search): Builder => $query->where('name', 'Missing')->orWhere('name', 'Allowed'),
                'replacement' => static fn (): Builder => User::query()->where('name', 'Allowed'),
                'coercion' => null,
            })
            ->getOptionLabelFromRecordUsing($usesCustomLabel ? static fn (User $record): string => "User: {$record->name}" : null);

        expect($column->getOptionLabelFromRelationship($post, (string) $allowed->getKey()))->toBe($usesCustomLabel ? 'User: Allowed' : 'Allowed');
        $column->validate((string) $allowed->getKey());

        $invalidState = $modifier === 'coercion' ? "0{$allowed->getKey()}" : (string) $excluded->getKey();

        expect(fn () => $column->validate($invalidState))->toThrow(ValidationException::class);
        expect($column->getOptionLabelFromRelationship($post, $invalidState))->toBeNull();
    })->with(['orWhere', 'replacement', 'coercion'])->with([false, true]);

    it('can resolve and validate a relationship option with an enum-cast related key', function (bool $usesModifier): void {
        Team::factory()->create(['company_id' => 1, 'name' => 'News']);
        $record = UserWithEnumTeam::findOrFail(User::factory()->create()->getKey())->fill(['team_id' => 1])->load('team');
        $column = SelectColumn::make('team_id')
            ->table(livewire(UsersTable::class)->instance()->getTable())
            ->record($record)
            ->optionsRelationship('team', 'name', modifyQueryUsing: $usesModifier ? static fn (Builder $query): Builder => $query : null);

        expect($column->getOptionLabel(withDefault: false))->toBe('News');
        $column->validate('1');

        expect(fn () => $column->validate('01'))->toThrow(ValidationException::class);
        expect($column->getOptionLabelFromRelationship($record, '01'))->toBeNull();
    })->with([false, true]);

    it('rejects a matching eager-loaded relationship excluded by `modifyQueryUsing()`', function (): void {
        $outOfScopeUser = User::factory()->create(['name' => 'Beta User']);
        $post = Post::factory()->create(['author_id' => $outOfScopeUser->getKey()]);

        livewire(TestTableWithEagerLoadedFilteredRelationshipSelectColumn::class)
            ->call('updateTableColumnState', 'author_id', (string) $post->getKey(), $outOfScopeUser->getKey())
            ->assertSet('updateCount', 0);

        expect($post->fresh()->author_id)->toBe($outOfScopeUser->getKey());
    });

    it('allows an `updateTableColumnState` call with a value matched by `modifyQueryUsing`', function (): void {
        $inScopeUser = User::factory()->create(['name' => 'Alpha User']);
        $anotherInScopeUser = User::factory()->create(['name' => 'Alpha Author']);
        $post = Post::factory()->create(['author_id' => $inScopeUser->id]);

        livewire(TestTableWithFilteredRelationshipSelectColumn::class)
            ->call('updateTableColumnState', 'author_id', (string) $post->getKey(), $anotherInScopeUser->getKey());

        expect($post->fresh()->author_id)->toBe($anotherInScopeUser->id);
    });

    it('throws `LogicException` from `getOptionsRelationship()` when the relationship does not exist', function (): void {
        $post = Post::factory()->create();

        $column = SelectColumn::make('missing')
            ->optionsRelationship('nonExistentRelationship', 'name')
            ->record($post);

        expect(fn () => $column->getOptionsRelationship())->toThrow(LogicException::class);
    });

    it('returns `null` from `getOptionsRelationship()` when no relationship name is set', function (): void {
        expect(SelectColumn::make('status')->getOptionsRelationship())->toBeNull();
    });

    it('returns options from a `BelongsToThrough` relationship', function (): void {
        $team = Team::factory()->create(['name' => 'My Team']);
        $author = User::factory()->create(['team_id' => $team->getKey()]);
        $post = Post::factory()->create(['author_id' => $author->getKey()]);

        livewire(TestTableWithBelongsToThroughRelationshipSelectColumn::class)
            ->assertTableColumnExists('team_id', function (SelectColumn $column) use ($post, $team): bool {
                $column->record($post->fresh());

                $options = $column->getOptions();
                expect($options[$team->getKey()])->toBe('My Team');

                return true;
            });
    });
});

it('renders unmatched HTML-like select column state as text initially and after refresh in the browser', function (): void {
    Artisan::call('filament:assets');
    $fallback = SelectBrowserTest::FALLBACK_VALUE;
    Post::factory()->create(['title' => $fallback, 'content' => $fallback, 'json' => ['status' => 'known']]);
    $this->actingAs(User::factory()->create());

    $page = visit('/columns-browser-test?selectFallbackLabels=1');
    $single = '[data-testid="fallback-column"] [role="combobox"]';
    $searchable = '[data-testid="fallback-searchable-column"] button[aria-haspopup="listbox"]';
    $refreshed = '[data-testid="trusted-column"] [role="combobox"]';

    $page->assertSeeIn($single, $fallback)
        ->assertSeeIn($searchable, $fallback)
        ->assertScript("document.querySelector('" . $single . "').textContent", $fallback)
        ->assertScript("document.querySelector('" . $searchable . "').textContent", $fallback)
        ->assertSeeIn($refreshed . ' b', 'Known & trusted')
        ->click('Refresh selection')
        ->assertSeeIn($refreshed, $fallback)
        ->assertScript("document.querySelector('" . $refreshed . "').textContent", $fallback)
        ->assertScript('window.fallbackMarker ?? null', null)
        ->click($searchable)
        ->assertSeeIn('[data-testid="fallback-searchable-column"] [role="option"] b', 'Known & trusted')
        ->assertNoAccessibilityIssues();

    $page->inDarkMode()->click($searchable)->assertNoAccessibilityIssues();
});

it('navigates and saves JavaScript select columns with stable focus', function (): void {
    Artisan::call('filament:assets');
    $post = Post::factory()->create(['rating' => 1, 'title' => 'draft']);
    $this->actingAs(User::factory()->create());

    $page = visit('/columns-browser-test?selectColumns=1');

    $owner = '[data-testid="rating-select"] [role="combobox"]';
    $launcher = '[data-testid="publication-select"] button[aria-haspopup="listbox"]';
    $search = '[data-testid="publication-select"] input[role="combobox"]';

    $page
        ->keys($owner, 'Enter')
        ->assertVisible('[data-testid="rating-select"] [role="option"][data-value="3"]')
        ->keys($owner, 'ArrowDown')
        ->assertPresent($owner . ':focus')
        ->assertScript('document.getElementById(document.activeElement.getAttribute("aria-activedescendant")).dataset.value', '3')
        ->assertNoAccessibilityIssues()
        ->keys($owner, 'Enter')
        ->assertPresent($owner . ':focus')
        ->assertAttribute($owner, 'aria-expanded', 'false')
        ->assertSeeIn($owner, 'High')
        ->assertSeeIn('[data-testid="rating-select"] [role="status"]', __('filament-tables::table.columns.editable.saved'))
        ->keys($owner, ['Enter', 'z'])
        ->assertScript('document.getElementById(document.activeElement.getAttribute("aria-activedescendant")).dataset.value', '3')
        ->keys($owner, 'Enter')
        ->assertSeeIn($owner, 'High')
        ->click($launcher)
        ->assertPresent($search . ':focus')
        ->type($search, 'pub')
        ->assertVisible('[data-testid="publication-select"] [role="option"][data-value="published"]')
        ->keys($search, 'ArrowDown')
        ->assertScript('document.getElementById(document.activeElement.getAttribute("aria-activedescendant")).dataset.value', 'published')
        ->assertNoAccessibilityIssues()
        ->keys($search, 'Enter')
        ->assertPresent($launcher . ':focus')
        ->assertSeeIn($launcher, 'Published')
        ->assertSeeIn('[data-testid="publication-select"] [role="status"]', __('filament-tables::table.columns.editable.saved'))
        ->assertNoSmoke();

    expect($post->fresh())->rating->toBe(3)->title->toBe('published');

    $page->inDarkMode()
        ->keys($owner, 'Enter')
        ->assertVisible('[data-testid="rating-select"] [role="option"][data-value="3"]')
        ->assertNoAccessibilityIssues()
        ->keys($owner, 'Escape')
        ->click($launcher)
        ->assertPresent($search . ':focus')
        ->assertNoAccessibilityIssues();
});

class TestTableWithRelationshipSelectColumn extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->query(Post::query())
            ->columns([
                SelectColumn::make('author_id')
                    ->optionsRelationship('author', 'name'),
            ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class TestTableWithRelationshipScopedByRecordSelectColumn extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public static string $relationship = 'companyTeam';

    public function table(Table $table): Table
    {
        return $table
            ->query(User::query())
            ->columns([
                SelectColumn::make('team_id')
                    ->optionsRelationship(static::$relationship, 'name'),
            ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class TestTableWithSearchableRelationshipSelectColumn extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->query(Post::query())
            ->columns([
                SelectColumn::make('author_id')
                    ->optionsRelationship('author', 'name')
                    ->searchableOptions(),
            ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class TestTableWithCustomLabelRelationshipSelectColumn extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->query(Post::query())
            ->columns([
                SelectColumn::make('author_id')
                    ->optionsRelationship('author', 'name')
                    ->getOptionLabelFromRecordUsing(static fn (User $record): string => "Author: {$record->name}"),
            ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class TestTableWithSelectColumn extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->query(Post::query())
            ->columns([
                Tables\Columns\TextColumn::make('title'),
                SelectColumn::make('rating')
                    ->options([
                        1 => '1 Star',
                        2 => '2 Stars',
                        3 => '3 Stars',
                        4 => '4 Stars',
                        5 => '5 Stars',
                    ]),
            ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class RenderSelectColumnWithNonNative extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table->query(Post::query())->columns([
            SelectColumn::make('rating')->options([1 => '1', 2 => '2', 3 => '3'])->native(false),
        ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class RenderSelectColumnWithClosureNative extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table->query(Post::query())->columns([
            SelectColumn::make('rating')->options([1 => '1', 2 => '2'])->native(static fn (): bool => false),
        ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class RenderSelectColumnWithSearchable extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table->query(Post::query())->columns([
            SelectColumn::make('rating')->options([1 => '1', 2 => '2', 3 => '3'])->searchableOptions(),
        ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class RenderSelectColumnWithOptionsLimit extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table->query(Post::query())->columns([
            SelectColumn::make('rating')->options([1 => '1', 2 => '2'])->optionsLimit(100),
        ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class RenderSelectColumnWithClosureOptionsLimit extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table->query(Post::query())->columns([
            SelectColumn::make('rating')->options([1 => '1'])->optionsLimit(static fn (): int => 100),
        ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class RenderSelectColumnWithPosition extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table->query(Post::query())->columns([
            SelectColumn::make('rating')->options([1 => '1'])->native(false)->position('bottom'),
        ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class RenderSelectColumnWithClosurePosition extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table->query(Post::query())->columns([
            SelectColumn::make('rating')->options([1 => '1'])->native(false)->position(static fn (): string => 'bottom'),
        ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class RenderSelectColumnWithNoWrapLabels extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table->query(Post::query())->columns([
            SelectColumn::make('rating')->options([1 => '1'])->native(false)->wrapOptionLabels(false),
        ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class RenderSelectColumnWithClosureWrapLabels extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table->query(Post::query())->columns([
            SelectColumn::make('rating')->options([1 => '1'])->native(false)->wrapOptionLabels(static fn (): bool => false),
        ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class RenderSelectColumnWithAllowHtml extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table->query(Post::query())->columns([
            SelectColumn::make('rating')->options([1 => '<b>1</b>'])->allowOptionsHtml(),
        ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class RenderSelectColumnWithPreload extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table->query(Post::query())->columns([
            SelectColumn::make('rating')->options([1 => '1', 2 => '2'])->native(false)->preloadOptions(),
        ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class RenderSelectColumnWithNoOptionsMessage extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table->query(Post::query())->columns([
            SelectColumn::make('rating')->options([1 => '1'])->native(false)->noOptionsMessage('Nothing here'),
        ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class RenderSelectColumnWithSearchDebounce extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table->query(Post::query())->columns([
            SelectColumn::make('rating')->options([1 => '1'])->searchableOptions()->optionsSearchDebounce(500),
        ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class RenderSelectColumnWithLoadingMessage extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table->query(Post::query())->columns([
            SelectColumn::make('rating')->options([1 => '1'])->native(false)->optionsLoadingMessage('Please wait...'),
        ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class TestTableWithFilteredRelationshipSelectColumn extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->query(Post::query())
            ->columns([
                SelectColumn::make('author_id')
                    ->optionsRelationship('author', 'name', modifyQueryUsing: fn ($query) => $query->where('name', 'like', 'Alpha%')),
            ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class TestTableWithEagerLoadedFilteredRelationshipSelectColumn extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public int $updateCount = 0;

    public function table(Table $table): Table
    {
        return $table
            ->query(Post::query()->with('author'))
            ->columns([
                SelectColumn::make('author_id')
                    ->optionsRelationship('author', 'name', modifyQueryUsing: fn ($query) => $query->where('name', 'like', 'Alpha%'))
                    ->afterStateUpdated(function (): void {
                        $this->updateCount++;
                    }),
            ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class TestTableWithLimitedRelationshipSelectColumn extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->query(Post::query())
            ->columns([
                SelectColumn::make('author_id')
                    ->optionsRelationship('author', 'name', modifyQueryUsing: fn ($query) => $query->limit(3)),
            ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class TestTableWithOrderedRelationshipSelectColumn extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->query(Post::query())
            ->columns([
                SelectColumn::make('author_id')
                    ->optionsRelationship('author', 'name', modifyQueryUsing: fn ($query) => $query->orderBy('name', 'desc')),
            ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class TestTableWithJsonPathRelationshipSelectColumn extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->query(Post::query())
            ->columns([
                SelectColumn::make('author_id')
                    ->optionsRelationship('author', 'json->nickname'),
            ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class TestTableWithLimitedSearchableRelationshipSelectColumn extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->query(Post::query())
            ->columns([
                SelectColumn::make('author_id')
                    ->optionsRelationship('author', 'name', modifyQueryUsing: fn ($query) => $query->limit(2)),
            ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class TestTableWithBelongsToThroughRelationshipSelectColumn extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->query(Post::query())
            ->columns([
                SelectColumn::make('team_id')
                    ->optionsRelationship('team', 'name'),
            ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}
