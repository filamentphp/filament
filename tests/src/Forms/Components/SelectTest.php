<?php

namespace Filament\Tests\Forms\Components;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\StateCasts\OptionStateCast;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\Enums\IntegerBackedEnum;
use Filament\Tests\Fixtures\Enums\StringBackedEnum;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\Fixtures\Models\Company;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\PostWithStringKey;
use Filament\Tests\Fixtures\Models\Profile;
use Filament\Tests\Fixtures\Models\Team;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Models\TicketMessage;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Fixtures\Models\UserWithEnumTeam;
use Filament\Tests\Fixtures\Models\UserWithNativeQueryBuilder;
use Filament\Tests\Fixtures\Models\UserWithStringKeyPosts;
use Filament\Tests\Fixtures\Pages\SelectBrowserTest;
use Filament\Tests\TestCase;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as DatabaseSchema;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use LogicException;
use RuntimeException;

use function Filament\Tests\livewire;

uses(TestCase::class);

beforeEach(function (): void {
    Artisan::call('filament:assets');
});

describe('configuration', function (): void {
    describe('`boolean()`', function (): void {
        it('can set `boolean()` options', function (): void {
            $select = Select::make('active')
                ->boolean();

            $options = $select->getOptions();

            expect($options)->toHaveCount(2);
            expect($options[1])->toBe('Yes');
            expect($options[0])->toBe('No');
        });

        it('can set custom labels for `boolean()`', function (): void {
            $select = Select::make('active')
                ->boolean(trueLabel: 'Enabled', falseLabel: 'Disabled');

            $options = $select->getOptions();

            expect($options[1])->toBe('Enabled');
            expect($options[0])->toBe('Disabled');
        });

        it('can set `boolean()` with custom `$placeholder`', function (): void {
            $select = Select::make('active')
                ->boolean(placeholder: 'Choose...');

            $options = $select->getOptions();

            expect($options)->toHaveCount(2);
            expect($select->getPlaceholder())->toBe('Choose...');
        });
    });

    describe('dropdown properties', function (): void {
        it('can set `reorderable()`', function (): void {
            $select = Select::make('items');

            expect($select->isReorderable())->toBeFalse();

            $select->reorderable();

            expect($select->isReorderable())->toBeTrue();
        });

        it('can set `position()`', function (): void {
            $select = Select::make('category');

            expect($select->getPosition())->toBeNull();

            $select->position('bottom');

            expect($select->getPosition())->toBe('bottom');
        });

        it('can set `forceSearchCaseInsensitive()`', function (): void {
            $select = Select::make('category');

            expect($select->isSearchForcedCaseInsensitive())->toBeNull();

            $select->forceSearchCaseInsensitive();

            expect($select->isSearchForcedCaseInsensitive())->toBeTrue();
        });

        it('can disable `wrapOptionLabels()`', function (): void {
            $select = Select::make('category');

            expect($select->canOptionLabelsWrap())->toBeTrue();

            $select->wrapOptionLabels(false);

            expect($select->canOptionLabelsWrap())->toBeFalse();
        });

        it('can set `dynamicOptions()`', function (): void {
            $select = Select::make('category');

            expect($select->hasDynamicOptions())->toBeFalse();

            $select->dynamicOptions();

            expect($select->hasDynamicOptions())->toBeTrue();
        });

        it('can set `maxItemsMessage()`', function (): void {
            $select = Select::make('items')
                ->multiple()
                ->maxItemsMessage('Too many items');

            expect($select->getMaxItemsMessage())->toBe('Too many items');
        });

        it('evaluates placeholder selection against the cloned select', function (): void {
            $select = Select::make('category')
                ->disablePlaceholderSelection(static fn (Select $component): bool => $component->isRequired());

            expect($select->getClone()->required()->canSelectPlaceholder())->toBeFalse();
        });
    });

    describe('option actions', function (): void {
        it('returns `createOption` for `getCreateOptionActionName()`', function (): void {
            $select = Select::make('category');

            expect($select->getCreateOptionActionName())->toBe('createOption');
        });

        it('returns `editOption` for `getEditOptionActionName()`', function (): void {
            $select = Select::make('category');

            expect($select->getEditOptionActionName())->toBe('editOption');
        });

        it('returns `false` for `hasCreateOptionActionFormSchema()` by default', function (): void {
            $select = Select::make('category');

            expect($select->hasCreateOptionActionFormSchema())->toBeFalse();
        });

        it('returns `true` for `hasCreateOptionActionFormSchema()` when set', function (): void {
            $select = Select::make('category')
                ->createOptionForm([
                    TextInput::make('name'),
                ]);

            expect($select->hasCreateOptionActionFormSchema())->toBeTrue();
        });

        it('returns `false` for `hasEditOptionActionFormSchema()` by default', function (): void {
            $select = Select::make('category');

            expect($select->hasEditOptionActionFormSchema())->toBeFalse();
        });

        it('returns `true` for `hasEditOptionActionFormSchema()` when set', function (): void {
            $select = Select::make('category')
                ->editOptionForm([
                    TextInput::make('name'),
                ]);

            expect($select->hasEditOptionActionFormSchema())->toBeTrue();
        });

        it('can set `createOptionUsing()` and retrieve with `getCreateOptionUsing()`', function (): void {
            $select = Select::make('category');

            expect($select->getCreateOptionUsing())->toBeNull();

            $callback = static fn (array $data): int => 1;
            $select->createOptionUsing($callback);

            expect($select->getCreateOptionUsing())->toBe($callback);
        });

        it('can set `updateOptionUsing()` and retrieve with `getUpdateOptionUsing()`', function (): void {
            $select = Select::make('category');

            expect($select->getUpdateOptionUsing())->toBeNull();

            $callback = static function (array $data): void {};
            $select->updateOptionUsing($callback);

            expect($select->getUpdateOptionUsing())->toBe($callback);
        });

        it('can set `createOptionModalHeading()`', function (): void {
            $select = Select::make('category');

            expect($select->getCreateOptionModalHeading())->toBeNull();

            $select->createOptionModalHeading('New Category');

            expect($select->getCreateOptionModalHeading())->toBe('New Category');
        });

        it('can set `editOptionModalHeading()`', function (): void {
            $select = Select::make('category');

            expect($select->getEditOptionModalHeading())->toBeNull();

            $select->editOptionModalHeading('Edit Category');

            expect($select->getEditOptionModalHeading())->toBe('Edit Category');
        });

        it('can check visibility while configuring the edit option action', function (): void {
            $select = Select::make('category')
                ->options(['news' => 'News'])
                ->editOptionForm([TextInput::make('name')])
                ->editOptionAction(static fn (Action $action): Action => $action->label($action->isVisible() ? 'Edit category' : 'No category'));

            Schema::make(Livewire::make())->components([$select])->fill(['category' => 'news'])->toHtml();

            expect($select->getAction('editOption')->getLabel())->toBe('Edit category');
        });

        it('reapplies global scopes when resolving the `editOption` action', function (): void {
            $globalScopes = Team::getAllGlobalScopes();

            try {
                Team::addGlobalScope('name', static fn (Builder $query): Builder => $query->where('name', 'like', 'Alpha%'));

                $team = Team::factory()->create(['name' => 'Alpha Team']);
                $user = User::factory()->create(['team_id' => $team->getKey()])->load('team');

                livewire(SelectWithEditableBelongsToRelationship::class, ['record' => $user])
                    ->assertFormComponentExists('team_id', function (Select $component) use ($team): bool {
                        expect($component->getSelectedRecord()?->is($team))->toBeTrue();

                        $editOptionAction = $component->getEditOptionAction()?->schemaComponent($component);

                        $team->update(['name' => 'Beta Team']);
                        $component->getLivewire()->mountedActions = [[
                            'name' => $component->getEditOptionActionName(),
                            'context' => $editOptionAction?->getContext() ?? [],
                        ]];
                        $component->getEditOptionAction();

                        expect($component->getSelectedRecord())->toBeNull();

                        return true;
                    });
            } finally {
                Team::setAllGlobalScopes($globalScopes);
            }
        });

        it('reapplies global scopes when resolving a nested action within the `editOption` action', function (): void {
            $globalScopes = Team::getAllGlobalScopes();

            try {
                Team::addGlobalScope('name', static fn (Builder $query): Builder => $query->where('name', 'like', 'Alpha%'));

                $team = Team::factory()->create(['name' => 'Alpha Team']);
                $user = User::factory()->create(['team_id' => $team->getKey()])->load('team');

                livewire(SelectWithEditableBelongsToRelationship::class, ['record' => $user])
                    ->assertFormComponentExists('team_id', function (Select $component) use ($team): bool {
                        expect($component->getSelectedRecord()?->is($team))->toBeTrue();

                        $editOptionAction = $component->getEditOptionAction()?->schemaComponent($component);

                        $team->update(['name' => 'Beta Team']);
                        $component->getLivewire()->mountedActions = [
                            [
                                'name' => $component->getEditOptionActionName(),
                                'context' => $editOptionAction?->getContext() ?? [],
                            ],
                            [
                                'name' => 'nestedAction',
                                'context' => ['schemaComponent' => 'mountedActionSchema0.nestedAction'],
                            ],
                        ];
                        $component->getEditOptionAction();

                        expect($component->getSelectedRecord())->toBeNull();

                        return true;
                    });
            } finally {
                Team::setAllGlobalScopes($globalScopes);
            }
        });

        it('reapplies global scopes when a custom action resolves the selected record', function (): void {
            $globalScopes = Team::getAllGlobalScopes();

            try {
                Team::addGlobalScope('name', static fn (Builder $query): Builder => $query->where('name', 'like', 'Alpha%'));

                $team = Team::factory()->create(['name' => 'Alpha Team']);
                $user = User::factory()->create(['team_id' => $team->getKey()])->load('team');

                livewire(SelectWithEditableBelongsToRelationship::class, ['record' => $user])
                    ->assertFormComponentExists('team_id', function (Select $component) use ($team): bool {
                        expect($component->getSelectedRecord()?->is($team))->toBeTrue();

                        $customAction = Action::make('inspectOption')->schemaComponent($component);

                        $team->update(['name' => 'Beta Team']);
                        $component->getLivewire()->mountedActions = [[
                            'name' => $customAction->getName(),
                            'context' => $customAction->getContext(),
                        ]];

                        expect($component->getSelectedRecord())->toBeNull();

                        return true;
                    });
            } finally {
                Team::setAllGlobalScopes($globalScopes);
            }
        });

        it('returns fluent `$this` from `manageOptionForm()`', function (): void {
            $select = Select::make('category');

            $result = $select->manageOptionForm([
                TextInput::make('name'),
            ]);

            expect($result)->toBe($select);
            expect($select->hasCreateOptionActionFormSchema())->toBeTrue();
            expect($select->hasEditOptionActionFormSchema())->toBeTrue();
        });

        it('uses `manageOptionForm()` for both option actions with form and schema callback injections', function (): void {
            $select = Select::make('category')->manageOptionForm(schema: static function (Schema $schema, Schema $form): Schema {
                expect($form)->toBe($schema);

                return $schema->components([TextInput::make('name')->default('New option')]);
            });

            Schema::make(Livewire::make())->components([$select])->fill();

            foreach ([$select->getCreateOptionAction(), $select->getEditOptionAction()] as $action) {
                $schema = $action->schemaComponent($select)->getSchema(Schema::make($select->getLivewire())->statePath('optionData'));
                $schema->fill();

                expect($schema->getRawState())->toBe(['name' => 'New option']);
            }

            $select->manageOptionForm(schema: null);

            expect($select->getCreateOptionAction())->toBeNull()
                ->and($select->getEditOptionAction())->toBeNull();
        });
    });

    describe('dropdown `Closure` configuration', function (): void {
        it('can set `reorderable()` with a `Closure`', function (): void {
            $select = Select::make('tags')
                ->multiple()
                ->reorderable(static fn (): bool => true);

            expect($select->isReorderable())->toBeTrue();
        });

        it('can set `optionsLimit()` with a `Closure`', function (): void {
            $select = Select::make('category')
                ->optionsLimit(static fn (): int => 200);

            expect($select->getOptionsLimit())->toBe(200);
        });
    });

    describe('relationship label callbacks', function (): void {
        it('returns `false` for `hasOptionLabelFromRecordUsingCallback()` by default', function (): void {
            $select = Select::make('category');

            expect($select->hasOptionLabelFromRecordUsingCallback())->toBeFalse();
        });

        it('returns `true` for `hasOptionLabelFromRecordUsingCallback()` when set', function (): void {
            $select = Select::make('category')
                ->getOptionLabelFromRecordUsing(static fn ($record): string => $record->name);

            expect($select->hasOptionLabelFromRecordUsingCallback())->toBeTrue();
        });

    });

    describe('`Closure` support', function (): void {
        it('can set `multiple()` with a `Closure`', function (): void {
            $select = Select::make('tags')
                ->multiple(static fn (): bool => true);

            expect($select->isMultiple())->toBeTrue();
        });

        it('can set `position()` with a `Closure`', function (): void {
            $select = Select::make('status')
                ->position(static fn (): string => 'above');

            expect($select->getPosition())->toBe('above');
        });

        it('can set `dynamicOptions()` with a `Closure`', function (): void {
            $select = Select::make('status')
                ->dynamicOptions(static fn (): bool => true);

            expect($select->hasDynamicOptions())->toBeTrue();
        });

        it('can set `maxItemsMessage()` with a `Closure`', function (): void {
            $select = Select::make('tags')
                ->maxItemsMessage(static fn (): string => 'Too many!');

            expect($select->getMaxItemsMessage())->toBe('Too many!');
        });
    });

    describe('relationship metadata', function (): void {
        it('returns `false` for `hasRelationship()` by default', function (): void {
            $select = Select::make('team_id');

            expect($select->hasRelationship())->toBeFalse();
        });

        it('returns `true` for `hasRelationship()` after `relationship()` is called', function (): void {
            $select = Select::make('team_id')
                ->relationship('team', 'name');

            expect($select->hasRelationship())->toBeTrue();
        });

        it('returns `null` for `getRelationshipName()` by default', function (): void {
            $select = Select::make('team_id');

            expect($select->getRelationshipName())->toBeNull();
        });

        it('uses field name when `relationship()` name is `null`', function (): void {
            $select = Select::make('team')
                ->relationship(titleAttribute: 'name');

            expect($select->getRelationshipName())->toBe('team');
        });

        it('returns `null` for `getRelationshipTitleAttribute()` by default', function (): void {
            $select = Select::make('team_id');

            expect($select->getRelationshipTitleAttribute())->toBeNull();
        });
    });

    describe('search columns', function (): void {
        it('returns `null` for `getSearchColumns()` by default', function (): void {
            $select = Select::make('team_id');

            expect($select->getSearchColumns())->toBeNull();
        });

        it('can set search columns via `searchable()` with array', function (): void {
            $select = Select::make('team_id')
                ->searchable(['name', 'email']);

            expect($select->getSearchColumns())->toBe(['name', 'email']);
            expect($select->isSearchable())->toBeTrue();
        });
    });

    describe('`hasDynamicOptions()` logic', function (): void {
        it('returns `false` by default', function (): void {
            $select = Select::make('status');

            expect($select->hasDynamicOptions())->toBeFalse();
        });

        it('can be cleared with `null` to revert to default', function (): void {
            $select = Select::make('status')
                ->dynamicOptions()
                ->dynamicOptions(null);

            expect($select->hasDynamicOptions())->toBeFalse();
        });
    });
});

describe('options', function (): void {
    it('can get `getOptions()` from static array', function (): void {
        $select = Select::make('category')
            ->options([
                'electronics' => 'Electronics',
                'clothing' => 'Clothing',
            ]);

        expect($select->getOptions())->toBe([
            'electronics' => 'Electronics',
            'clothing' => 'Clothing',
        ]);
    });

    it('can get `getOptions()` from closure', function (): void {
        $select = Select::make('category')
            ->options(fn (): array => [
                'electronics' => 'Electronics',
                'clothing' => 'Clothing',
            ]);

        expect($select->getOptions())->toBe([
            'electronics' => 'Electronics',
            'clothing' => 'Clothing',
        ]);
    });

    it('can get `getOptions()` from enum class string', function (): void {
        $select = Select::make('category')
            ->options(StringBackedEnum::class);

        $options = $select->getOptions();

        expect($options)->toBe([
            'one' => 'One',
            'two' => 'Two',
            'three' => 'Three',
        ]);
    });

    it('can check if option is disabled using `isOptionDisabled()`', function (): void {
        $select = Select::make('category')
            ->options([
                'active' => 'Active',
                'inactive' => 'Inactive',
                'archived' => 'Archived',
            ])
            ->disableOptionWhen(fn (string $value): bool => $value === 'archived');

        expect($select->isOptionDisabled('active', 'Active'))->toBeFalse();
        expect($select->isOptionDisabled('archived', 'Archived'))->toBeTrue();
    });

    it('can get enabled options using `getEnabledOptions()`', function (): void {
        $select = Select::make('category')
            ->options([
                'active' => 'Active',
                'inactive' => 'Inactive',
                'archived' => 'Archived',
            ])
            ->disableOptionWhen(fn (string $value): bool => $value === 'archived');

        expect($select->getEnabledOptions())->toBe([
            'active' => 'Active',
            'inactive' => 'Inactive',
        ]);
    });

    it('can get enabled options from grouped options using `getEnabledOptions()`', function (): void {
        $select = Select::make('category')
            ->options([
                'Status' => [
                    'active' => 'Active',
                    'archived' => 'Archived',
                ],
                'Type' => [
                    'normal' => 'Normal',
                    'premium' => 'Premium',
                ],
            ])
            ->disableOptionWhen(fn (string $value): bool => in_array($value, ['archived', 'premium'], true));

        expect($select->getEnabledOptions())->toBe([
            'active' => 'Active',
            'normal' => 'Normal',
        ]);
    });

    it('returns `true` for `hasDisabledOptions()` when closure is set', function (): void {
        $select = Select::make('category')
            ->options(['a' => 'A', 'b' => 'B'])
            ->disableOptionWhen(fn (string $value): bool => $value === 'b');

        expect($select->hasDisabledOptions())->toBeTrue();
    });

    it('returns `false` for `hasDisabledOptions()` when no closure is set', function (): void {
        $select = Select::make('category')
            ->options(['a' => 'A', 'b' => 'B']);

        expect($select->hasDisabledOptions())->toBeFalse();
    });
});

describe('JS transform and properties', function (): void {
    it('can transform options for JS using default transformer', function (): void {
        $select = Select::make('category')
            ->options([
                'electronics' => 'Electronics',
                'clothing' => 'Clothing',
            ]);

        $transformed = $select->getOptionsForJs();

        expect($transformed)->toBe([
            ['label' => 'Electronics', 'value' => 'electronics', 'isDisabled' => false],
            ['label' => 'Clothing', 'value' => 'clothing', 'isDisabled' => false],
        ]);
    });

    it('can transform grouped options for JS', function (): void {
        $select = Select::make('category')
            ->options([
                'Electronics' => [
                    'phone' => 'Phone',
                    'laptop' => 'Laptop',
                ],
            ]);

        $transformed = $select->getOptionsForJs();

        expect($transformed)->toBe([
            [
                'label' => 'Electronics',
                'options' => [
                    ['label' => 'Phone', 'value' => 'phone', 'isDisabled' => false],
                    ['label' => 'Laptop', 'value' => 'laptop', 'isDisabled' => false],
                ],
            ],
        ]);
    });

    it('marks disabled options in JS transform', function (): void {
        $select = Select::make('category')
            ->options([
                'active' => 'Active',
                'archived' => 'Archived',
            ])
            ->disableOptionWhen(fn (string $value): bool => $value === 'archived');

        $transformed = $select->getOptionsForJs();

        expect($transformed)->toBe([
            ['label' => 'Active', 'value' => 'active', 'isDisabled' => false],
            ['label' => 'Archived', 'value' => 'archived', 'isDisabled' => true],
        ]);
    });

    it('can use custom `transformOptionsForJsUsing()` callback', function (): void {
        $select = Select::make('category')
            ->options([
                'electronics' => 'Electronics',
            ])
            ->transformOptionsForJsUsing(fn (Select $component, array $options): array => collect($options)
                ->map(fn ($label, $value): array => ['id' => $value, 'name' => $label])
                ->values()
                ->all());

        $transformed = $select->getOptionsForJs();

        expect($transformed)->toBe([
            ['id' => 'electronics', 'name' => 'Electronics'],
        ]);
    });

    it('returns empty array when transforming empty options', function (): void {
        $select = Select::make('category')
            ->options([]);

        expect($select->getOptionsForJs())->toBe([]);
    });

    it('can check `isMultiple()` returns correct value', function (): void {
        $singleSelect = Select::make('category');
        $multipleSelect = Select::make('categories')->multiple();

        expect($singleSelect->isMultiple())->toBeFalse();
        expect($multipleSelect->isMultiple())->toBeTrue();
    });

    it('can check `isSearchable()` defaults to `true` for multiple select', function (): void {
        $singleSelect = Select::make('category');
        $multipleSelect = Select::make('categories')->multiple();

        expect($singleSelect->isSearchable())->toBeFalse();
        expect($multipleSelect->isSearchable())->toBeTrue();
    });

    it('can get search results using `getSearchResultsUsing()`', function (): void {
        $select = Select::make('category')
            ->getSearchResultsUsing(fn (string $search): array => [
                'result1' => "Found: {$search}",
            ]);

        $results = $select->getSearchResults('test');

        expect($results)->toBe([
            'result1' => 'Found: test',
        ]);
    });

    it('returns empty array for `getSearchResults()` when no callback is set', function (): void {
        $select = Select::make('category');

        expect($select->getSearchResults('test'))->toBe([]);
    });

    it('can get options limit using `getOptionsLimit()`', function (): void {
        $defaultSelect = Select::make('category');
        $limitedSelect = Select::make('category')->optionsLimit(100);

        expect($defaultSelect->getOptionsLimit())->toBe(50);
        expect($limitedSelect->getOptionsLimit())->toBe(100);
    });
});

describe('option labels', function (): void {
    it('can get `getOptionLabel()` from flat options', function (): void {
        livewire(TestSelectWithFlatOptions::class)
            ->fillForm(['category' => 'electronics'])
            ->assertFormComponentExists('category', function (Select $select): bool {
                expect($select->getOptionLabel())->toBe('Electronics');

                return true;
            });
    });

    it('can get `getOptionLabel()` from grouped options', function (): void {
        livewire(TestSelectWithGroupedOptions::class)
            ->fillForm(['product' => 'laptop'])
            ->assertFormComponentExists('product', function (Select $select): bool {
                expect($select->getOptionLabel())->toBe('Laptop');

                return true;
            });
    });

    it('returns state as default when option not found in `getOptionLabel()`', function (): void {
        livewire(TestSelectWithFlatOptions::class)
            ->fillForm(['category' => 'unknown'])
            ->assertFormComponentExists('category', function (Select $select): bool {
                expect($select->getOptionLabel())->toBe('unknown');

                return true;
            });
    });

    it('returns `null` when option not found and `withDefault` is `false` in `getOptionLabel()`', function (): void {
        livewire(TestSelectWithFlatOptions::class)
            ->fillForm(['category' => 'unknown'])
            ->assertFormComponentExists('category', function (Select $select): bool {
                expect($select->getOptionLabel(withDefault: false))->toBeNull();

                return true;
            });
    });

    it('can get `getOptionLabel()` using custom `getOptionLabelUsing()` closure', function (): void {
        livewire(TestSelectWithCustomOptionLabel::class)
            ->fillForm(['category' => 'electronics'])
            ->assertFormComponentExists('category', function (Select $select): bool {
                expect($select->getOptionLabel())->toBe('ELECTRONICS');

                return true;
            });
    });

    it('can get `getOptionLabels()` from flat options for multiple select', function (): void {
        livewire(TestMultipleSelectWithFlatOptions::class)
            ->fillForm(['categories' => ['electronics', 'books']])
            ->assertFormComponentExists('categories', function (Select $select): bool {
                expect($select->getOptionLabels())->toBe([
                    'electronics' => 'Electronics',
                    'books' => 'Books',
                ]);

                return true;
            });
    });

    it('can get `getOptionLabels()` from grouped options for multiple select', function (): void {
        livewire(TestMultipleSelectWithGroupedOptions::class)
            ->fillForm(['products' => ['laptop', 'shirt']])
            ->assertFormComponentExists('products', function (Select $select): bool {
                expect($select->getOptionLabels())->toBe([
                    'laptop' => 'Laptop',
                    'shirt' => 'Shirt',
                ]);

                return true;
            });
    });

    it('returns value as default when option not found in `getOptionLabels()`', function (): void {
        livewire(TestMultipleSelectWithFlatOptions::class)
            ->fillForm(['categories' => ['electronics', 'unknown']])
            ->assertFormComponentExists('categories', function (Select $select): bool {
                expect($select->getOptionLabels())->toBe([
                    'electronics' => 'Electronics',
                    'unknown' => 'unknown',
                ]);

                return true;
            });
    });

    it('excludes missing options when `withDefaults` is `false` in `getOptionLabels()`', function (): void {
        livewire(TestMultipleSelectWithFlatOptions::class)
            ->fillForm(['categories' => ['electronics', 'unknown']])
            ->assertFormComponentExists('categories', function (Select $select): bool {
                expect($select->getOptionLabels(withDefaults: false))->toBe([
                    'electronics' => 'Electronics',
                ]);

                return true;
            });
    });

    it('can fetch a single option label without trusting its fallback through the exposed method', function (string $component, string $field): void {
        $fallback = '<em>Unmatched & literal</em>';

        livewire($component)->fillForm([$field => $fallback])
            ->assertFormComponentExists($field, function (Select $select) use ($fallback): bool {
                expect($select->getOptionLabel())->toBe($fallback)
                    ->and($select->getLivewire()->callSchemaComponentMethod(
                        $select->getKey(),
                        'getOptionLabel',
                        ['withDefault' => false],
                    ))->toBeNull();

                return true;
            });
    })->with([
        'static' => [TestSelectWithFlatOptions::class, 'category'],
        'grouped' => [TestSelectWithGroupedOptions::class, 'product'],
        'callback' => [TestComponentWithSelectCustomSearchResults::class, 'number'],
    ]);

    it('excludes fallback labels from multiple select transport without changing `getOptionLabels()`', function (string $source, bool $allowsHtml): void {
        $fallback = '<em>Unmatched & literal</em>';
        $select = Select::make('categories')->multiple()->allowHtml($allowsHtml)
            ->options($source === 'grouped' ? ['Group' => ['known' => '<b>Known</b>']] : ['known' => '<b>Known</b>']);

        if ($source === 'callback') {
            $select->getOptionLabelsUsing(static fn (): array => ['known' => '<b>Known</b>', $fallback => null]);
        }

        Schema::make(Livewire::make())->statePath('data')->components([$select])
            ->fill(['categories' => ['known', $fallback]]);

        expect($select->getOptionLabels())->toBe(['known' => '<b>Known</b>', $fallback => $fallback])
            ->and($select->getOptionLabelsForJs())->toBe([
                ['label' => '<b>Known</b>', 'value' => 'known', 'isDisabled' => false],
            ]);
    })->with(['static', 'grouped', 'callback'])->with([false, true]);
});

describe('validation', function (): void {
    it('can automatically validate valid options', function (): void {
        livewire(TestComponentWithSelect::class)
            ->fillForm(['number' => 'one'])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(TestComponentWithSelect::class)
            ->fillForm(['number' => 'four'])
            ->call('save')
            ->assertHasFormErrors(['number' => ['in']]);
    });

    it('can automatically validate valid multiple options', function (): void {
        livewire(TestComponentWithMultipleSelect::class)
            ->fillForm(['number' => ['one', 'two']])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(TestComponentWithMultipleSelect::class)
            ->fillForm(['number' => ['one', 'four']])
            ->call('save')
            ->assertHasFormErrors(['number.1' => ['in']]);
    });

    it('can automatically validate valid options with custom search results', function (): void {
        livewire(TestComponentWithSelectCustomSearchResults::class)
            ->fillForm(['number' => 'one'])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(TestComponentWithSelectCustomSearchResults::class)
            ->fillForm(['number' => 'four'])
            ->call('save')
            ->assertHasFormErrors(['number' => ['in']]);
    });

    it('can automatically validate valid multiple options with custom search results', function (): void {
        livewire(TestComponentWithMultipleSelectCustomSearchResults::class)
            ->fillForm(['number' => ['one', 'two']])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(TestComponentWithMultipleSelectCustomSearchResults::class)
            ->fillForm(['number' => ['one', 'four']])
            ->call('save')
            ->assertHasFormErrors(['number.1' => ['in']]);
    });

    it('can automatically validate valid options with `BelongsTo` relationship', function (): void {
        $users = User::factory()->count(3)->create();

        livewire(TestComponentWithBelongsToRelationshipValidation::class)
            ->fillForm(['author_id' => (string) $users->first()->id])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(TestComponentWithBelongsToRelationshipValidation::class)
            ->fillForm(['author_id' => '99999'])
            ->call('save')
            ->assertHasFormErrors(['author_id' => ['in']]);
    });

    it('can automatically validate valid options with searchable `BelongsTo` relationship', function (): void {
        $users = User::factory()->count(3)->create();

        livewire(TestComponentWithSearchableBelongsToRelationshipValidation::class)
            ->fillForm(['author_id' => (string) $users->first()->id])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(TestComponentWithSearchableBelongsToRelationshipValidation::class)
            ->fillForm(['author_id' => '99999'])
            ->call('save')
            ->assertHasFormErrors(['author_id' => ['in']]);
    });

    it('can automatically validate valid multiple options with `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();

        livewire(TestComponentWithBelongsToManyRelationshipValidation::class, ['record' => $user])
            ->fillForm(['teams' => $teams->take(2)->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(TestComponentWithBelongsToManyRelationshipValidation::class, ['record' => $user])
            ->fillForm(['teams' => [(string) $teams->first()->id, '99999']])
            ->call('save')
            ->assertHasFormErrors(['teams.1' => ['in']]);
    });

    it('can automatically validate valid multiple options with searchable `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();

        livewire(TestComponentWithSearchableBelongsToManyRelationshipValidation::class, ['record' => $user])
            ->fillForm(['teams' => $teams->take(2)->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(TestComponentWithSearchableBelongsToManyRelationshipValidation::class, ['record' => $user])
            ->fillForm(['teams' => [(string) $teams->first()->id, '99999']])
            ->call('save')
            ->assertHasFormErrors(['teams.1' => ['in']]);
    });

    it('rejects disabled static options during validation', function (): void {
        livewire(TestComponentWithDisabledOptions::class)
            ->fillForm(['status' => 'active'])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(TestComponentWithDisabledOptions::class)
            ->fillForm(['status' => 'archived'])
            ->call('save')
            ->assertHasFormErrors(['status' => ['in']]);
    });

    it('rejects disabled static options during validation for multiple select', function (): void {
        livewire(TestComponentWithMultipleDisabledOptions::class)
            ->fillForm(['statuses' => ['active', 'pending']])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(TestComponentWithMultipleDisabledOptions::class)
            ->fillForm(['statuses' => ['active', 'archived']])
            ->call('save')
            ->assertHasFormErrors(['statuses.1' => ['in']]);
    });

    it('checks `disableOptionWhen()` with the option key that it is rendered with', function (string $field, mixed $state): void {
        livewire(TestComponentWithStrictlyComparedDisabledOptions::class)
            ->set("data.{$field}", $state)
            ->call('save')
            ->assertHasFormErrors([$field => ['in']]);
    })->with([
        'boolean' => ['isActive', '0'],
    ]);

    it('passes validation when state is blank for single select', function (): void {
        livewire(TestComponentWithSelect::class)
            ->fillForm(['number' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(TestComponentWithSelect::class)
            ->fillForm(['number' => ''])
            ->call('save')
            ->assertHasNoFormErrors();
    });

    it('passes validation when state is blank for multiple select', function (): void {
        livewire(TestComponentWithMultipleSelect::class)
            ->fillForm(['number' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(TestComponentWithMultipleSelect::class)
            ->fillForm(['number' => []])
            ->call('save')
            ->assertHasNoFormErrors();
    });

    it('passes validation when state is blank for relationship select', function (): void {
        User::factory()->count(3)->create();

        livewire(TestComponentWithBelongsToRelationshipValidation::class)
            ->fillForm(['author_id' => null])
            ->call('save')
            ->assertHasNoFormErrors();
    });

    it('rejects nonempty client state discarded by the selection cast', function (mixed $state, bool $isMultiple): void {
        $form = Schema::make(Livewire::make()->data(['selection' => $state]))
            ->statePath('data')
            ->components([
                $select = Select::make('selection')
                    ->options(['one' => 'One', 0 => 'Zero'])
                    ->multiple($isMultiple)
                    ->required(),
            ]);

        $form->getComponents();

        expect(blank($select->getState()))->toBeTrue();

        expect(fn () => $form->getState())->toThrow(ValidationException::class);
    })->with([
        'single array' => [['one'], false],
        'single false' => [false, false],
        'nested multiple array' => [[['one']], true],
        'blank multiple array' => [[''], true],
        'whitespace multiple array' => [['   '], true],
    ]);

    it('preserves zero selections and optional blank state through validation and dehydration', function (mixed $state, mixed $expected, bool $isMultiple): void {
        $form = Schema::make(Livewire::make()->data(['selection' => $state]))
            ->statePath('data')
            ->components([
                Select::make('selection')
                    ->options([0 => 'Zero'])
                    ->multiple($isMultiple)
                    ->required(filled($state)),
            ]);

        expect($form->getState())->toBe(['selection' => $expected]);
    })->with([
        'integer zero' => [0, 0, false],
        'string zero' => ['0', 0, false],
        'multiple zero' => [['0'], [0], true],
        'null' => [null, null, false],
        'placeholder' => ['', null, false],
        'empty multiple array' => [[], [], true],
        'null multiple' => [null, [], true],
    ]);

    it('preserves enum selections through request validation and server-side `state()`', function (bool $isMultiple, bool $isServerState): void {
        $state = $isMultiple ? [StringBackedEnum::One] : StringBackedEnum::One;
        $form = Schema::make(Livewire::make()->data(['selection' => $isMultiple ? ['one'] : 'one']))
            ->statePath('data')
            ->components([
                $select = Select::make('selection')
                    ->options(['one' => 'One'])
                    ->enum(StringBackedEnum::class)
                    ->multiple($isMultiple)
                    ->required(),
            ]);

        $form->getComponents();

        if ($isServerState) {
            $select->state($state);
        }

        expect($form->getState())->toBe(['selection' => $state]);
    })->with([false, true])->with([false, true]);

    it('can validate a `Select` configured with `enum()` without `options()`', function (bool $isMultiple): void {
        $form = Schema::make(Livewire::make()->data([
            'selection' => $isMultiple ? ['one'] : 'one',
        ]))
            ->statePath('data')
            ->components([
                Select::make('selection')
                    ->enum(StringBackedEnum::class)
                    ->multiple($isMultiple)
                    ->required(),
            ]);

        expect($form->getState())->toBe([
            'selection' => $isMultiple ? [StringBackedEnum::One] : StringBackedEnum::One,
        ]);
    })->with([false, true]);

    it('can validate a `Select` configured with an integer `enum()` without `options()`', function (bool $isMultiple): void {
        $form = Schema::make(Livewire::make()->data([
            'selection' => $isMultiple ? ['0'] : '0',
        ]))
            ->statePath('data')
            ->components([
                Select::make('selection')
                    ->enum(IntegerBackedEnum::class)
                    ->multiple($isMultiple)
                    ->required(),
            ]);

        expect($form->getState())->toBe([
            'selection' => $isMultiple ? [IntegerBackedEnum::Zero] : IntegerBackedEnum::Zero,
        ]);
    })->with([false, true]);

    it('can validate a `Select` configured with `enum()` as a `Closure` without `options()`', function (bool $isMultiple): void {
        $form = Schema::make(Livewire::make()->data([
            'selection' => $isMultiple ? ['two'] : 'two',
        ]))
            ->statePath('data')
            ->components([
                Select::make('selection')
                    ->enum(static fn (): string => StringBackedEnum::class)
                    ->multiple($isMultiple)
                    ->required(),
            ]);

        expect($form->getState())->toBe([
            'selection' => $isMultiple ? [StringBackedEnum::Two] : StringBackedEnum::Two,
        ]);
    })->with([false, true]);

    it('rejects invalid and disabled values for a `Select` configured with `enum()` without `options()`', function (bool $isMultiple, mixed $value): void {
        $form = Schema::make(Livewire::make()->data([
            'selection' => $value,
        ]))
            ->statePath('data')
            ->components([
                Select::make('selection')
                    ->enum(StringBackedEnum::class)
                    ->disableOptionWhen(static fn (string $value): bool => $value === StringBackedEnum::Two->value)
                    ->multiple($isMultiple)
                    ->required(),
            ]);

        expect(fn (): array => $form->getState())->toThrow(ValidationException::class);
    })->with([
        'single invalid' => [false, 'invalid'],
        'single disabled' => [false, 'two'],
        'multiple invalid' => [true, ['invalid']],
        'multiple disabled' => [true, ['one', 'two']],
    ]);

    it('throws a `LogicException` when `enum()` evaluates to `null` without `options()`', function (bool $isMultiple): void {
        $form = Schema::make(Livewire::make()->data([
            'selection' => $isMultiple ? ['one'] : 'one',
        ]))
            ->statePath('data')
            ->components([
                Select::make('selection')
                    ->enum(static fn (): ?string => null)
                    ->multiple($isMultiple),
            ]);

        expect(fn (): array => $form->getState())->toThrow(LogicException::class);
    })->with([false, true]);

    it('preserves custom state casts through request validation and server-side `state()`', function (bool $isServerState): void {
        $form = Schema::make(Livewire::make()->data(['selection' => '0']))
            ->statePath('data')
            ->components([
                $select = Select::make('selection')
                    ->options([0 => 'Zero'])
                    ->stateCast(app(OptionStateCast::class, ['shouldCastToInteger' => false]))
                    ->required(),
            ]);

        $form->getComponents();

        if ($isServerState) {
            $select->state(0);
        }

        expect($form->getState())->toBe(['selection' => '0']);
    })->with([false, true]);

    it('preserves `false` as a selected boolean option', function (): void {
        $form = Schema::make(Livewire::make()->data(['selection' => false]))
            ->statePath('data')
            ->components([Select::make('selection')->boolean()->required()]);

        expect($form->getState())->toBe(['selection' => false]);
    });

    it('rejects an in-scope value but excluded by `modifyQueryUsing` on a `BelongsTo` relationship', function (): void {
        $inScope = User::factory()->create(['name' => 'Alpha User']);
        $outOfScope = User::factory()->create(['name' => 'Beta User']);

        livewire(TestComponentWithBelongsToRelationshipAndModifyQueryValidation::class)
            ->fillForm(['author_id' => (string) $inScope->id])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(TestComponentWithBelongsToRelationshipAndModifyQueryValidation::class)
            ->fillForm(['author_id' => (string) $outOfScope->id])
            ->call('save')
            ->assertHasFormErrors(['author_id' => ['in']]);
    });

    it('rejects a relationship record whose canonical key differs from the submitted state', function (string $modifier, bool $usesCustomLabel): void {
        $allowed = Team::factory()->create(['name' => 'Allowed']);
        $excluded = Team::factory()->create(['name' => 'Excluded']);

        Schema::make(Livewire::make())
            ->model(User::class)
            ->statePath('data')
            ->components([
                $select = Select::make('team_id')
                    ->relationship('team', 'name', modifyQueryUsing: match ($modifier) {
                        'orWhere' => static fn (Builder $query, ?string $search): Builder => $query->where('name', 'Missing')->orWhere('name', 'Allowed'),
                        'replacement' => static fn (): Builder => Team::query()->where('name', 'Allowed'),
                        'coercion' => null,
                    })
                    ->getOptionLabelFromRecordUsing($usesCustomLabel ? static fn (Team $record): string => "Team: {$record->name}" : null),
            ])
            ->fill(['team_id' => (string) $allowed->getKey()]);

        expect($select->getOptionLabel(withDefault: false))->toBe($usesCustomLabel ? 'Team: Allowed' : 'Allowed');
        expect(validator(['team_id' => $select->getState()], ['team_id' => $select->getValidationRules()])->passes())->toBeTrue();

        $select->state($modifier === 'coercion' ? "0{$allowed->getKey()}" : (string) $excluded->getKey());

        $validator = validator(['team_id' => $select->getState()], ['team_id' => $select->getValidationRules()]);
        expect($validator->fails())->toBeTrue()
            ->and($validator->failed())->toHaveKey('team_id.In');
        expect($select->getSelectedRecord())->toBeNull()
            ->and($select->getOptionLabel(withDefault: false))->toBeNull();
    })->with(['orWhere', 'replacement', 'coercion'])->with([false, true]);

    it('can resolve and validate a relationship option with an enum-cast related key', function (bool $isRelationshipLoaded): void {
        Team::factory()->create(['company_id' => 1, 'name' => 'News']);
        $model = $isRelationshipLoaded
            ? UserWithEnumTeam::findOrFail(User::factory()->create()->getKey())->fill(['team_id' => 1])->load('team')
            : UserWithEnumTeam::class;

        Schema::make(Livewire::make())
            ->model($model)
            ->statePath('data')
            ->components([
                $select = Select::make('team_id')->relationship('team', 'name'),
            ])
            ->fill(['team_id' => '1']);

        expect($select->getOptionLabel(withDefault: false))->toBe('News');
        expect(validator(['team_id' => $select->getState()], ['team_id' => $select->getValidationRules()])->passes())->toBeTrue();

        $select->state('01');

        $validator = validator(['team_id' => $select->getState()], ['team_id' => $select->getValidationRules()]);
        expect($validator->fails())->toBeTrue()
            ->and($validator->failed())->toHaveKey('team_id.In');
        expect($select->getOptionLabel(withDefault: false))->toBeNull();
    })->with([false, true]);

    it('revalidates a cached relationship record after its query scope changes', function (): void {
        $user = User::factory()->create(['name' => 'Alpha User']);

        livewire(TestComponentWithBelongsToRelationshipAndModifyQueryValidation::class)
            ->assertFormComponentExists('author_id', function (Select $component) use ($user): bool {
                $component->state((string) $user->id);

                expect($component->getSelectedRecord()?->is($user))->toBeTrue();

                $user->update(['name' => 'Beta User']);

                expect($component->getInValidationRuleValues())->toBe([]);

                return true;
            });
    });

    it('reapplies global scopes to an eager-loaded `BelongsTo` relationship during validation', function (): void {
        $globalScopes = Team::getAllGlobalScopes();

        try {
            Team::addGlobalScope('name', static fn (Builder $query): Builder => $query->where('name', 'like', 'Alpha%'));

            $team = Team::factory()->create(['name' => 'Alpha Team']);
            $user = User::factory()->create(['team_id' => $team->getKey()])->load('team');

            livewire(SelectWithBelongsToRelationship::class, ['record' => $user])
                ->assertFormComponentExists('team_id', function (Select $component) use ($team): bool {
                    expect($component->getSelectedRecord()?->is($team))->toBeTrue();

                    $team->update(['name' => 'Beta Team']);

                    expect($component->getInValidationRuleValues())->toBe([]);

                    return true;
                });
        } finally {
            Team::setAllGlobalScopes($globalScopes);
        }
    });

    it('reapplies global scopes to an eager-loaded `BelongsToMany` relationship during validation', function (): void {
        $globalScopes = Team::getAllGlobalScopes();

        try {
            Team::addGlobalScope('name', static fn (Builder $query): Builder => $query->where('name', 'like', 'Alpha%'));

            $team = Team::factory()->create(['name' => 'Alpha Team']);
            $user = User::factory()->create();
            $user->teams()->attach($team);
            $user->load('teams');

            livewire(SelectWithBelongsToManyRelationship::class, ['record' => $user])
                ->assertFormComponentExists('teams', function (Select $component) use ($team): bool {
                    expect($component->getOptionLabels(withDefaults: false))->toHaveKey($team->getKey());

                    $team->update(['name' => 'Beta Team']);

                    expect($component->getInValidationRuleValues())->toBe([]);

                    return true;
                });
        } finally {
            Team::setAllGlobalScopes($globalScopes);
        }
    });

    it('rejects an existing value excluded by `modifyQueryUsing` on a searchable `BelongsTo` relationship', function (): void {
        $inScope = User::factory()->create(['name' => 'Alpha User']);
        $outOfScope = User::factory()->create(['name' => 'Beta User']);

        livewire(TestComponentWithSearchableBelongsToRelationshipAndModifyQueryValidation::class)
            ->fillForm(['author_id' => (string) $inScope->id])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(TestComponentWithSearchableBelongsToRelationshipAndModifyQueryValidation::class)
            ->fillForm(['author_id' => (string) $outOfScope->id])
            ->call('save')
            ->assertHasFormErrors(['author_id' => ['in']]);
    });

    it('rejects existing values excluded by `modifyQueryUsing` on a multiple `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $inScope = Team::factory()->create(['name' => 'Alpha Team']);
        $outOfScope = Team::factory()->create(['name' => 'Beta Team']);

        livewire(TestComponentWithBelongsToManyRelationshipAndModifyQueryValidation::class, ['record' => $user])
            ->fillForm(['teams' => [(string) $inScope->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(TestComponentWithBelongsToManyRelationshipAndModifyQueryValidation::class, ['record' => $user])
            ->fillForm(['teams' => [(string) $inScope->id, (string) $outOfScope->id]])
            ->call('save')
            ->assertHasFormErrors(['teams.1' => ['in']]);
    });

    it('rejects non-array state before saving a multiple `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $outOfScope = Team::factory()->create(['name' => 'Beta Team']);

        foreach ([(string) $outOfScope->id, json_encode([(string) $outOfScope->id]), false, 0] as $state) {
            livewire(TestComponentWithBelongsToManyRelationshipAndModifyQueryValidation::class, ['record' => $user])
                ->set('data.teams', $state)
                ->call('save')
                ->assertHasFormErrors(['teams' => ['array']]);

            expect($user->fresh()->teams)->toBeEmpty();
        }
    });

    it('rejects existing values excluded by `modifyQueryUsing` on a searchable multiple `BelongsToMany` relationship', function (): void {
        $user = User::factory()->create();
        $inScope = Team::factory()->create(['name' => 'Alpha Team']);
        $outOfScope = Team::factory()->create(['name' => 'Beta Team']);

        livewire(TestComponentWithSearchableBelongsToManyRelationshipAndModifyQueryValidation::class, ['record' => $user])
            ->fillForm(['teams' => [(string) $inScope->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(TestComponentWithSearchableBelongsToManyRelationshipAndModifyQueryValidation::class, ['record' => $user])
            ->fillForm(['teams' => [(string) $inScope->id, (string) $outOfScope->id]])
            ->call('save')
            ->assertHasFormErrors(['teams.1' => ['in']]);
    });
});

describe('`optionsQuery()` options and search', function (): void {
    it('searches and resolves selected labels within the query, including its `orWhere()` constraints', function (): void {
        $product = Team::factory()->create(['name' => 'Product', 'slug' => 'design']);
        $support = Team::factory()->create(['name' => 'Support']);
        $excluded = Team::factory()->create(['name' => 'Product Design']);

        $select = Select::make('team_id')
            ->optionsQuery(
                Team::query()->whereKey($product->getKey())->orWhere('name', 'Support'),
                titleAttribute: 'name',
            )
            ->searchable(['name', 'slug'])
            ->container(Schema::make(Livewire::make())->statePath('data'));

        expect($select->getOptions())->toBe([])
            ->and($select->hasDynamicOptions())->toBeFalse()
            ->and($select->getSearchResults('DESIGN'))->toBe([$product->getKey() => 'Product'])
            ->and($select->getSearchResults('Support'))->toBe([$support->getKey() => 'Support']);

        $select->state($support->getKey());
        expect($select->getOptionLabel(withDefault: false))->toBe('Support')
            ->and(validator(['team_id' => $select->getState()], ['team_id' => $select->getValidationRules()])->passes())->toBeTrue();

        foreach ([$excluded->getKey(), "0{$support->getKey()}"] as $invalidState) {
            $select->state($invalidState);

            expect($select->getOptionLabel(withDefault: false))->toBeNull()
                ->and(validator(['team_id' => $select->getState()], ['team_id' => $select->getValidationRules()])->fails())->toBeTrue();
        }

        $select->multiple()->state([$product->getKey(), $excluded->getKey()]);
        expect($select->getOptionLabels(withDefaults: false))->toBe([$product->getKey() => 'Product'])
            ->and(validator(['team_id' => $select->getState()], ['team_id.*' => [$select->getInValidationRule()]])->fails())->toBeTrue();
    });

    it('loads every option unless `searchable()`, and limits preloaded and searched options with `optionsLimit()`', function (): void {
        $bravo = Team::factory()->create(['name' => 'Bravo']);
        $alpha = Team::factory()->create(['name' => 'Alpha']);

        $select = Select::make('team_id')
            ->optionsQuery(Team::query(), titleAttribute: static fn (): string => 'name')
            ->optionsLimit(1)
            ->container(Schema::make(Livewire::make())->statePath('data'));

        expect($select->getOptions())->toBe([$alpha->getKey() => 'Alpha', $bravo->getKey() => 'Bravo']);

        $select->searchable()->preload();

        expect($select->getOptions())->toBe([$alpha->getKey() => 'Alpha'])
            ->and($select->getSearchResults('a'))->toBe([$alpha->getKey() => 'Alpha']);
    });

    it('can use `getOptionLabelFromRecordUsing()` for every label', function (): void {
        $design = Team::factory()->create(['name' => 'Design', 'slug' => 'product']);
        $support = Team::factory()->create(['name' => 'Support', 'slug' => 'help']);

        $select = Select::make('team_ids')
            ->multiple()
            ->preload()
            ->optionsQuery(static fn (): Builder => Team::query(), titleAttribute: 'name')
            ->getOptionLabelFromRecordUsing(static fn (Team $record): string => "{$record->name} ({$record->slug})")
            ->container(Schema::make(Livewire::make())->statePath('data'));

        expect($select->getOptions())->toBe([$design->getKey() => 'Design (product)', $support->getKey() => 'Support (help)'])
            ->and($select->getSearchResults('Sup'))->toBe([$support->getKey() => 'Support (help)']);

        $select->state([$support->getKey()]);
        expect($select->getOptionLabels(withDefaults: false))->toBe([$support->getKey() => 'Support (help)']);
    });

    it('can use a JSON path as the `titleAttribute`', function (): void {
        $post = Post::factory()->create(['json' => ['title' => 'Launch notes']]);
        Post::factory()->create(['json' => ['title' => 'Roadmap']]);

        $select = Select::make('post_id')
            ->optionsQuery(Post::query(), titleAttribute: 'json->title')
            ->searchable()
            ->container(Schema::make(Livewire::make())->statePath('data'));

        expect($select->getSearchResults('Launch'))->toBe([$post->getKey() => 'Launch notes']);

        $select->state($post->getKey());
        expect($select->getOptionLabel(withDefault: false))->toBe('Launch notes');
    });

    it('evaluates the `optionsQuery()` function for each `Repeater` item', function (): void {
        $alpha = Team::factory()->create(['name' => 'Alpha', 'description' => 'Shared']);
        $bravo = Team::factory()->create(['name' => 'Bravo', 'description' => 'Shared']);

        $repeater = Repeater::make('items')->schema([
            TextInput::make('name'),
            Select::make('team_id')
                ->optionsQuery(static fn (Get $get): Builder => Team::query()->where('name', $get('name')), titleAttribute: 'name')
                ->searchable(['description']),
        ]);

        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([$repeater])
            ->fill(['items' => [['name' => 'Alpha'], ['name' => 'Bravo']]]);

        $selects = array_map(
            static fn (Schema $item): Select => $item->getComponents()[1],
            array_values($repeater->getItems()),
        );

        expect($selects[0]->getSearchResults('Shared'))->toBe([$alpha->getKey() => 'Alpha'])
            ->and($selects[1]->getSearchResults('Shared'))->toBe([$bravo->getKey() => 'Bravo']);
    });
});

describe('relationship options and search', function (): void {
    it('caches relationship options on the component to avoid duplicate queries for repeated `getOptions()` calls', function (): void {
        Team::factory()->count(3)->create();

        $select = Select::make('teams')
            ->relationship('teams', 'name')
            ->multiple()
            ->preload()
            ->container(
                Schema::make(Livewire::make())
                    ->model(User::class)
                    ->statePath('data'),
            );

        DB::enableQueryLog();
        DB::flushQueryLog();

        $first = $select->getOptions();
        $queriesAfterFirstCall = count(DB::getQueryLog());

        DB::flushQueryLog();

        $second = $select->getOptions();
        $queriesAfterSecondCall = count(DB::getQueryLog());

        DB::disableQueryLog();

        expect($queriesAfterFirstCall)->toBeGreaterThan(0);
        expect($queriesAfterSecondCall)->toBe(0);
        expect($second)->toBe($first);
    });

    it('does not cache `getOptions()` when `modifyQueryUsing()` is set, since the closure can vary per repeater item', function (): void {
        Team::factory()->count(3)->create();

        $select = Select::make('teams')
            ->relationship('teams', 'name', modifyQueryUsing: fn ($query) => $query)
            ->multiple()
            ->preload()
            ->container(
                Schema::make(Livewire::make())
                    ->model(User::class)
                    ->statePath('data'),
            );

        DB::enableQueryLog();
        DB::flushQueryLog();

        $select->getOptions();
        $select->getOptions();

        $totalQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($totalQueries)->toBeGreaterThan(1);
    });

    it('respects an explicit `limit` set on the relationship query inside `getSearchResults()`', function (): void {
        Team::factory()->count(5)->create();

        livewire(SelectWithBelongsToManyRelationshipAndExplicitLimit::class)
            ->assertFormComponentExists('teams', function (Select $component): bool {
                $results = $component->getSearchResults('');

                expect($results)->toHaveCount(2);

                return true;
            });
    });

    it('skips re-applying `orderBy` when relationship query already has orders', function (): void {
        Team::factory()->create(['name' => 'Bravo']);
        Team::factory()->create(['name' => 'Alpha']);

        livewire(SelectWithBelongsToManyRelationshipAndExistingOrder::class)
            ->assertFormComponentExists('teams', function (Select $component): bool {
                $results = $component->getSearchResults('');

                $names = array_values($results);
                expect($names)->toBe(['Bravo', 'Alpha']);

                return true;
            });
    });

    it('uses `getOptionLabelFromRecord()` callback inside `getSearchResults()` when configured', function (): void {
        Team::factory()->create(['name' => 'Alpha']);
        Team::factory()->create(['name' => 'Beta']);

        livewire(SelectWithBelongsToManyRelationshipAndOptionLabelFromRecord::class)
            ->assertFormComponentExists('teams', function (Select $component): bool {
                $results = $component->getSearchResults('');

                expect(array_values($results))->toContain('Custom: Alpha');
                expect(array_values($results))->toContain('Custom: Beta');

                return true;
            });
    });

    it('handles JSON-path `titleAttribute` (`->`) inside `getSearchResults()`', function (): void {
        $author = User::factory()->create(['name' => 'Author']);
        Post::factory()->create(['author_id' => $author->id, 'title' => 'Post A', 'json' => ['title' => 'JSON Title A']]);
        Post::factory()->create(['author_id' => $author->id, 'title' => 'Post B', 'json' => ['title' => 'JSON Title B']]);

        livewire(SelectWithJsonPathTitleAttribute::class, ['record' => $author])
            ->assertFormComponentExists('posts', function (Select $component): bool {
                $results = $component->getSearchResults('');

                expect(array_values($results))->toContain('JSON Title A');
                expect(array_values($results))->toContain('JSON Title B');

                return true;
            });
    });

    it('uses the related records of through relationships as options', function (string $relationship, bool $hasOptionLabelFromRecord): void {
        Company::factory()->count(2)->create();
        Team::factory()->count(3)->create();
        User::factory()->count(5)->create();

        $company = Company::factory()->create(['name' => 'Related company']);
        $team = Team::factory()->create(['name' => 'Related team', 'company_id' => $company->id]);
        $author = User::factory()->create(['name' => 'Author', 'team_id' => $team->id]);
        $posts = Post::factory()->count(2)->sequence(['title' => 'First post'], ['title' => 'Second post'])->create(['author_id' => $author->id]);

        [$record, $titleAttribute, $options] = match ($relationship) {
            'company' => [$author, 'name', [$company->id => 'Related company']],
            'posts' => [$team, 'title', $posts->pluck('title', 'id')->all()],
            'teamThroughAuthor' => [$posts->first(), 'name', [$team->id => 'Related team']],
        };
        $isMultiple = $relationship === 'posts';

        Schema::make(Livewire::make())
            ->model($record)
            ->statePath('data')
            ->components([
                $select = Select::make($relationship)
                    ->relationship($relationship, $titleAttribute)
                    ->getOptionLabelFromRecordUsing($hasOptionLabelFromRecord ? static fn (Model $record): string => $record->getAttribute($titleAttribute) : null)
                    ->multiple($isMultiple)
                    ->preload(),
            ])
            ->fill([]);

        // The relationship queries do not guarantee an order when resolving state, custom labels, or selected labels.
        expect($isMultiple ? collect($select->getState())->sort()->values()->all() : $select->getState())->toBe($isMultiple ? array_keys($options) : array_key_first($options))
            ->and(collect($select->getOptions())->sortKeys()->all())->toBe($options)
            ->and(collect($select->getSearchResults(''))->sortKeys()->all())->toBe($options)
            ->and($isMultiple ? collect($select->getOptionLabels())->sortKeys()->all() : $select->getOptionLabel())->toBe($isMultiple ? $options : reset($options));
    })->with([
        '`BelongsToThrough`' => 'company',
        '`HasManyThrough`' => 'posts',
        '`HasOneThrough`' => 'teamThroughAuthor',
    ])->with(['title attribute' => false, '`getOptionLabelFromRecordUsing()`' => true]);

    it('uses a JSON-path title attribute of a relationship that joins another table', function (string $relationship): void {
        $team = Team::factory()->create();
        $author = User::factory()->create(['team_id' => $team->id, 'json' => ['title' => 'Author']]);
        $alphaPost = Post::factory()->create(['author_id' => $author->id, 'json' => ['title' => 'Alpha']]);
        $alphaUser = User::factory()->create(['json' => ['title' => 'Alpha']]);
        $betaPost = Post::factory()->create(['author_id' => $author->id, 'json' => ['title' => 'Beta']]);
        $betaUser = User::factory()->create(['json' => ['title' => 'Beta']]);
        $team->users()->attach([$alphaUser->id, $betaUser->id]);

        [$alphaRecord, $betaRecord] = ($relationship === 'posts') ? [$alphaPost, $betaPost] : [$alphaUser, $betaUser];

        Schema::make(Livewire::make())
            ->model($team)
            ->statePath('data')
            ->components([
                $select = Select::make($relationship)
                    ->relationship($relationship, 'json->title')
                    ->multiple()
                    ->preload(),
            ])
            ->fill([]);

        // MySQL and MariaDB compare JSON values case-sensitively, so the search term matches the case of the value.
        expect($select->getSearchResults('Alp'))->toBe([$alphaRecord->id => 'Alpha'])
            // The labels query has no order, so PostgreSQL can return the records in any order.
            ->and(collect($select->getOptionLabels())->sortKeys()->all())->toBe([$alphaRecord->id => 'Alpha', $betaRecord->id => 'Beta']);
    })->with(['`HasManyThrough`' => 'posts', '`BelongsToMany`' => 'users']);

    it('can search a `BelongsToMany` relationship when the pivot table has a column with the same name', function (): void {
        User::resolveRelationUsing('companiesByTeam', static fn (User $user): BelongsToMany => $user->belongsToMany(Company::class, 'teams', 'id', 'company_id', 'team_id'));

        $company = Company::factory()->create(['name' => 'Alpha company']);
        $otherCompany = Company::factory()->create(['name' => 'Beta company']);
        Team::factory()->create(['name' => 'Alpha team', 'company_id' => $otherCompany->id]);

        Schema::make(Livewire::make())
            ->model(User::factory()->create())
            ->statePath('data')
            ->components([
                $select = Select::make('companiesByTeam')
                    ->relationship('companiesByTeam', 'name')
                    ->multiple(),
            ])
            ->fill([]);

        expect($select->getSearchResults('alpha'))->toBe([$company->id => 'Alpha company']);
    });

    it('can get `getOptions()` from `BelongsTo` relationship', function (): void {
        $users = User::factory()->count(3)->create();

        livewire(TestSelectWithBelongsToRelationship::class)
            ->assertFormComponentExists('author_id', function (Select $select) use ($users): bool {
                $options = $select->getOptions();

                expect($options)->toHaveCount(3);
                expect(array_values($options))->toContain($users[0]->name);
                expect(array_values($options))->toContain($users[1]->name);
                expect(array_values($options))->toContain($users[2]->name);

                return true;
            });
    });

    it('loads relationship options without SQL inspection for custom drivers', function (bool $usesCustomLabels): void {
        $author = User::factory()->create(['name' => 'Native Author']);
        Post::resolveRelationUsing('nativeAuthor', static fn (Post $post): BelongsTo => $post->belongsTo(UserWithNativeQueryBuilder::class, 'author_id'));

        $select = Select::make('author_id')->relationship('nativeAuthor', 'name');

        if ($usesCustomLabels) {
            $select->getOptionLabelFromRecordUsing(static fn (User $record): string => "Author: {$record->name}");
        }

        Schema::make(Livewire::make())->model(Post::class)->components([$select])->getComponents();

        expect($select->getOptions())->toBe([$author->getKey() => $usesCustomLabels ? 'Author: Native Author' : 'Native Author']);
    })->with([false, true]);

    it('respects custom-driver `getOrders()` for relationship options and search', function (string $orderType, bool $isSearch): void {
        foreach (['Alpha', 'Charlie', 'Bravo'] as $name) {
            User::factory()->create(['name' => $name]);
        }

        $select = Select::make('author_id')->relationship('author', 'name', modifyQueryUsing: static function (Builder $query) use ($orderType): Builder {
            $customQuery = new class($query->getQuery()) extends Builder
            {
                /** @var list<array<string, mixed>> */
                public array $nativeOrders = [];

                public function getConnection(): Connection
                {
                    return new Connection(null, config: ['driver' => 'custom']);
                }

                public function getOrders(): array
                {
                    return [...($this->getQuery()->orders ?? []), ...$this->nativeOrders];
                }

                public function toBase()
                {
                    $query = clone parent::toBase();
                    $query->orders = $this->getOrders();

                    return $query;
                }
            };
            $customQuery->setModel($query->getModel());
            $customQuery->nativeOrders = match ($orderType) {
                'column' => [['column' => 'users.id', 'direction' => 'desc']],
                'expression' => [['column' => new Expression('users.id'), 'direction' => 'desc']],
                'raw' => [['type' => 'Raw', 'sql' => 'users.id desc']],
                default => [],
            };

            return $customQuery;
        });
        Schema::make(Livewire::make())->model(Post::class)->components([$select])->getComponents();

        $options = $isSearch ? $select->getSearchResults('') : $select->getOptions();

        expect(array_values($options))->toBe($orderType === 'none'
            ? ['Alpha', 'Bravo', 'Charlie']
            : ['Bravo', 'Charlie', 'Alpha']);
    })->with(['column', 'expression', 'raw', 'none'])->with([false, true]);

    it('can get `getSearchResults()` from `BelongsTo` relationship', function (): void {
        User::factory()->create(['name' => 'John Doe']);
        User::factory()->create(['name' => 'Jane Smith']);
        User::factory()->create(['name' => 'Bob Johnson']);

        livewire(TestSelectWithSearchableBelongsToRelationship::class)
            ->assertFormComponentExists('author_id', function (Select $select): bool {
                $results = $select->getSearchResults('John');

                expect($results)->toHaveCount(2);
                expect(array_values($results))->toContain('John Doe');
                expect(array_values($results))->toContain('Bob Johnson');

                return true;
            });
    });

    it('can get `getOptionLabel()` from `BelongsTo` relationship with preload', function (): void {
        $author = User::factory()->create(['name' => 'Test Author']);
        $otherAuthor = User::factory()->create(['name' => 'Other Author']);
        $post = Post::factory()->create(['author_id' => $author->id]);

        livewire(TestSelectWithPreloadedBelongsToRelationship::class, ['record' => $post])
            ->assertFormComponentExists('author_id', function (Select $select) use ($author, $otherAuthor): bool {
                expect($select->getOptionLabel())->toBe($author->name);

                $select->state($otherAuthor->getKey());

                expect($select->getOptionLabel())->toBe($otherAuthor->name);

                $select->state(null);

                expect($select->getOptionLabel())->toBeNull();

                $select->state($author->getKey());

                expect($select->getOptionLabel())->toBe($author->name);

                return true;
            });
    });

    it('can get `getOptions()` from `BelongsToMany` relationship with preload', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();

        livewire(TestSelectWithPreloadedBelongsToManyRelationship::class, ['record' => $user])
            ->assertFormComponentExists('teams', function (Select $select) use ($teams): bool {
                $options = $select->getOptions();

                expect($options)->toHaveCount(3);
                expect(array_values($options))->toContain($teams[0]->name);
                expect(array_values($options))->toContain($teams[1]->name);
                expect(array_values($options))->toContain($teams[2]->name);

                return true;
            });
    });

    it('can get `getSearchResults()` from `BelongsToMany` relationship', function (): void {
        Team::factory()->create(['name' => 'Alpha Team']);
        Team::factory()->create(['name' => 'Beta Team']);
        Team::factory()->create(['name' => 'Gamma Group']);

        livewire(TestSelectWithSearchableBelongsToManyRelationship::class)
            ->assertFormComponentExists('teams', function (Select $select): bool {
                $results = $select->getSearchResults('Team');

                expect($results)->toHaveCount(2);
                expect(array_values($results))->toContain('Alpha Team');
                expect(array_values($results))->toContain('Beta Team');

                return true;
            });
    });

    it('can get `getOptionLabels()` from `BelongsToMany` relationship with preload', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(2)->create();
        $user->teams()->attach($teams);

        livewire(TestSelectWithPreloadedBelongsToManyRelationship::class, ['record' => $user])
            ->assertFormComponentExists('teams', function (Select $select) use ($teams): bool {
                $labels = $select->getOptionLabels();

                expect($labels)->toHaveCount(2);
                expect(array_values($labels))->toContain($teams[0]->name);
                expect(array_values($labels))->toContain($teams[1]->name);

                return true;
            });
    });

    it('can read its state in a relationship name callback', function (bool $usesGet): void {
        $team = Team::factory()->create();

        Schema::make(Livewire::make())
            ->model(User::class)
            ->statePath('data')
            ->components([
                $select = Select::make('team_id')
                    ->relationship($usesGet
                        ? static fn (Get $get): string => $get('team_id') ? 'team' : 'posts'
                        : static fn ($state): string => $state ? 'team' : 'posts', 'name'),
            ])
            ->fill(['team_id' => (string) $team->getKey()]);

        expect($select->getState())->toBe($team->getKey())
            ->and($select->getOptionLabel())->toBe($team->name);
    })->with(['`$state`' => false, '`Get`' => true]);

    it('preserves numeric-looking string primary keys when resolving relationship labels', function (bool $isMultiple): void {
        DatabaseSchema::create('select_categories', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('parent_id')->nullable();
        });

        try {
            DB::table('select_categories')->insert([
                ['id' => '123', 'name' => 'Numeric category'],
                ['id' => 'ABC', 'name' => 'Alphabetic category'],
            ]);

            $fieldName = $isMultiple ? 'children' : 'parent_id';

            Schema::make(Livewire::make())
                ->model(SelectCategoryWithStringKey::class)
                ->statePath('data')
                ->components([
                    $select = Select::make($fieldName)
                        ->relationship($isMultiple ? 'children' : 'parent', 'name')
                        ->multiple($isMultiple),
                ])
                ->fill([$fieldName => $isMultiple ? ['123'] : '123']);

            expect($isMultiple ? $select->getOptionLabels() : $select->getOptionLabel())
                ->toBe($isMultiple ? [123 => 'Numeric category'] : 'Numeric category');
            expect($select->getState())->toBe($isMultiple ? ['123'] : '123');
        } finally {
            DatabaseSchema::dropIfExists('select_categories');
        }
    })->with(['single' => false, 'multiple' => true]);

    it('returns empty array for `getOptions()` when relationship is searchable without preload', function (): void {
        User::factory()->count(3)->create();

        livewire(TestSelectWithSearchableBelongsToRelationship::class)
            ->assertFormComponentExists('author_id', function (Select $select): bool {
                expect($select->getOptions())->toBe([]);

                return true;
            });
    });

    it('returns options when relationship is searchable with preload', function (): void {
        $users = User::factory()->count(3)->create();
        $post = Post::factory()->create(['author_id' => $users[0]->id]);

        livewire(TestSelectWithPreloadedBelongsToRelationship::class, ['record' => $post])
            ->assertFormComponentExists('author_id', function (Select $select): bool {
                $options = $select->getOptions();

                expect($options)->toHaveCount(3);

                return true;
            });
    });

    it('can use `modifyQueryUsing` to filter relationship options', function (): void {
        User::factory()->create(['name' => 'Admin User']);
        User::factory()->create(['name' => 'Normal User']);
        User::factory()->create(['name' => 'Admin Manager']);

        livewire(TestSelectWithModifiedRelationshipQuery::class)
            ->assertFormComponentExists('author_id', function (Select $select): bool {
                $options = $select->getOptions();

                expect($options)->toHaveCount(2);
                expect(array_values($options))->toContain('Admin User');
                expect(array_values($options))->toContain('Admin Manager');
                expect(array_values($options))->not->toContain('Normal User');

                return true;
            });
    });

    it('can use `getOptionLabelFromRecordUsing()` for custom relationship labels', function (): void {
        User::factory()->create(['name' => 'John', 'email' => 'john@example.com']);
        User::factory()->create(['name' => 'Jane', 'email' => 'jane@example.com']);

        livewire(TestSelectWithCustomRelationshipLabel::class)
            ->assertFormComponentExists('author_id', function (Select $select): bool {
                $options = $select->getOptions();

                expect(array_values($options))->toContain('John (john@example.com)');
                expect(array_values($options))->toContain('Jane (jane@example.com)');

                return true;
            });
    });
});

describe('relationship state', function (): void {
    it('can resolve a `key()` that reads `getSelectedRecord()`', function (bool $hasMountedAction): void {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->getKey()]);
        $livewire = Livewire::make()->data(['team_id' => (string) $team->getKey()]);

        if ($hasMountedAction) {
            $livewire->mountedActions = [['name' => 'inspect', 'context' => [], 'arguments' => []]];
        }

        $keyEvaluations = 0;
        $select = Select::make('team_id')
            ->relationship('team', 'name')
            ->key(function (Select $component) use (&$keyEvaluations): string {
                if (++$keyEvaluations > 10) {
                    throw new RuntimeException('The component key depends recursively on itself.');
                }

                return 'team-' . $component->getSelectedRecord()?->getKey();
            });

        Schema::make($livewire)
            ->model($user)
            ->statePath('data')
            ->components([$select])
            ->getComponents();

        expect($select->getKey())->toBe('data.team-' . $team->getKey());
    })->with([false, true]);

    it('returns early from `fillStateFromRelationship()` when state is already filled', function (): void {
        $teams = Team::factory()->count(2)->create();
        $user = User::factory()->create(['team_id' => $teams->first()->id]);

        livewire(SelectWithBelongsToRelationship::class, ['record' => $user])
            ->assertFormComponentExists('team_id', function (Select $component) use ($teams): bool {
                $component->state((string) $teams->last()->id);
                $component->fillStateFromRelationship();

                expect((string) $component->getState())->toBe((string) $teams->last()->id);

                return true;
            });
    });

    it('nulls and re-associates foreign keys when saving a `HasMany` relationship', function (): void {
        $user = User::factory()->create();
        $existingPost = Post::factory()->create(['author_id' => $user->id]);
        $orphanPosts = Post::factory()->count(2)->create(['author_id' => null]);

        livewire(SelectWithHasManyRelationship::class, ['record' => $user])
            ->assertFormComponentExists('posts', function (Select $component) use ($orphanPosts): bool {
                $component->state($orphanPosts->pluck('id')->map(fn ($id): string => (string) $id)->all());
                $component->saveStateToRelationship();

                return true;
            });

        expect($existingPost->fresh()->author_id)->toBeNull();

        foreach ($orphanPosts as $post) {
            expect($post->fresh()->author_id)->toBe($user->id);
        }
    });

    it('nulls and re-associates a foreign key when saving a `HasOne` relationship', function (): void {
        $user = User::factory()->create();
        $existingPost = Post::factory()->create(['author_id' => $user->id, 'is_published' => true]);
        $orphanPost = Post::factory()->create(['author_id' => null, 'is_published' => true]);

        livewire(SelectWithHasOneRelationship::class, ['record' => $user])
            ->assertFormComponentExists('publishedPost', function (Select $component) use ($orphanPost): bool {
                $component->state((string) $orphanPost->id);
                $component->saveStateToRelationship();

                return true;
            });

        expect($existingPost->fresh()->author_id)->toBeNull();
        expect($orphanPost->fresh()->author_id)->toBe($user->id);
    });

    it('only updates the selected and deselected records when saving a `HasMany` relationship', function (): void {
        $user = User::factory()->create();
        [$keptPost, $deselectedPost] = Post::factory()->count(2)->create(['author_id' => $user->id, 'updated_at' => '2025-01-01 00:00:00']);
        $otherAuthorPost = Post::factory()->create(['updated_at' => '2025-01-01 00:00:00']);

        Schema::make(Livewire::make())
            ->model($user)
            ->statePath('data')
            ->components([
                $select = Select::make('posts')
                    ->relationship('posts', 'title')
                    ->multiple(),
            ])
            ->fill([]);

        $select->state([(string) $keptPost->id, (string) $otherAuthorPost->id]);
        $select->saveStateToRelationship();

        expect($keptPost->fresh())
            ->author_id->toBe($user->id)
            ->updated_at->toDateString()->toBe('2025-01-01')
            ->and($deselectedPost->fresh()->author_id)->toBeNull()
            ->and($otherAuthorPost->fresh())
            ->author_id->toBe($user->id)
            ->updated_at->toDateString()->not->toBe('2025-01-01');
    });

    it('can save a `HasMany` relationship without deselecting records when its foreign key is required', function (): void {
        Ticket::resolveRelationUsing('messages', static fn (Ticket $ticket): HasMany => $ticket->hasMany(TicketMessage::class));

        $ticket = Ticket::factory()->create();
        $messages = TicketMessage::factory()->count(2)->for($ticket)->create();
        $otherTicketMessage = TicketMessage::factory()->create();

        Schema::make(Livewire::make())
            ->model($ticket)
            ->statePath('data')
            ->components([
                $select = Select::make('messages')
                    ->relationship('messages', 'id')
                    ->multiple(),
            ])
            ->fill([]);

        $select->saveStateToRelationship();

        expect($messages->map->fresh()->pluck('ticket.id')->all())->toBe([$ticket->id, $ticket->id]);

        $select->state([...$select->getState(), (string) $otherTicketMessage->id]);
        $select->saveStateToRelationship();

        expect($messages->push($otherTicketMessage)->map->fresh()->pluck('ticket.id')->all())->toBe([$ticket->id, $ticket->id, $ticket->id]);
    });

    it('can save an unchanged `HasOne` relationship when its foreign key is required', function (): void {
        $profile = Profile::factory()->create();

        Schema::make(Livewire::make())
            ->model($profile->user)
            ->statePath('data')
            ->components([
                $select = Select::make('profile')
                    ->relationship('profile', 'bio'),
            ])
            ->fill([]);

        $select->saveStateToRelationship();

        expect($profile->fresh()->user)->toBeSameModel($profile->user);
    });

    it('loads and saves a `HasMany` relationship by the key of the related model', function (bool $isEagerLoaded): void {
        $user = UserWithStringKeyPosts::findOrFail(User::factory()->create()->getKey());
        $existingPost = Post::factory()->create(['author_id' => $user->id, 'title' => 'Existing post']);
        $orphanPost = Post::factory()->create(['author_id' => null, 'title' => 'Orphan post']);

        if ($isEagerLoaded) {
            $user->load('posts');
        }

        Schema::make(Livewire::make())
            ->model($user)
            ->statePath('data')
            ->components([
                $select = Select::make('posts')
                    ->relationship('posts', 'title')
                    ->multiple(),
            ])
            ->fill([]);

        expect($select->getState())->toBe(['Existing post']);

        $select->state(['Orphan post']);
        $select->saveStateToRelationship();

        expect($existingPost->fresh()->author_id)->toBeNull()
            ->and($orphanPost->fresh()->author_id)->toBe($user->id);
    })->with(['lazy loaded' => false, 'eager loaded' => true]);

    it('loads and saves a `HasOne` relationship by the key of the related model', function (bool $isEagerLoaded): void {
        User::resolveRelationUsing('postWithStringKey', static fn (User $user): HasOne => $user->hasOne(PostWithStringKey::class, 'author_id'));

        $user = User::factory()->create();
        $existingPost = Post::factory()->create(['author_id' => $user->id, 'title' => 'Existing post']);
        $orphanPost = Post::factory()->create(['author_id' => null, 'title' => 'Orphan post']);

        if ($isEagerLoaded) {
            $user->load('postWithStringKey');
        }

        Schema::make(Livewire::make())
            ->model($user)
            ->statePath('data')
            ->components([
                $select = Select::make('postWithStringKey')
                    ->relationship('postWithStringKey', 'title'),
            ])
            ->fill([]);

        expect($select->getState())->toBe('Existing post');

        $select->state('Orphan post');
        $select->saveStateToRelationship();

        expect($existingPost->fresh()->author_id)->toBeNull()
            ->and($orphanPost->fresh()->author_id)->toBe($user->id);
    })->with(['lazy loaded' => false, 'eager loaded' => true]);

    it('applies `modifyQueryUsing` when saving a `HasMany` relationship', function (): void {
        $user = User::factory()->create();
        $modifyCallCount = 0;
        SelectWithHasManyRelationshipAndModifyQuery::$onModify = static function () use (&$modifyCallCount): void {
            $modifyCallCount++;
        };

        livewire(SelectWithHasManyRelationshipAndModifyQuery::class, ['record' => $user])
            ->assertFormComponentExists('posts', function (Select $component): bool {
                $component->state([]);
                $component->saveStateToRelationship();

                return true;
            });

        expect($modifyCallCount)->toBeGreaterThan(0);
    });

    it('does not overwrite a `BelongsTo` foreign key on a recently created record', function (): void {
        $teamA = Team::factory()->create();
        $teamB = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $teamA->id]);

        $schema = Schema::make(Livewire::make())
            ->model($user)
            ->statePath('data')
            ->components([
                $select = Select::make('team_id')->relationship('team', 'name'),
            ])
            ->fill();

        $select->state((string) $teamB->id);
        $schema->getState();

        expect($user->team_id)->toBe($teamA->id)
            ->and($user->fresh()->team_id)->toBe($teamA->id);
    });

    it('selects a created option by the owner key of a `BelongsTo` relationship', function (): void {
        $post = Post::factory()->create(['rating' => 0]);

        livewire(SelectWithCreateOptionFormAndCustomOwnerKey::class, ['record' => $post])
            ->callAction(TestAction::make('createOption')->schemaComponent('rating'), data: [
                'name' => 'Created author',
                'email' => 'created@example.com',
                'password' => 'password',
                'status' => 'active',
                'score' => 200,
            ])
            ->assertHasNoFormErrors()
            ->assertSchemaStateSet(['rating' => '200'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($post->fresh())
            ->rating->toBe(200)
            ->activeAuthorByScore->email->toBe('created@example.com');
    });

    it('selects a created option by the related key of a `BelongsToMany` relationship', function (): void {
        $ticket = Ticket::factory()->create();

        livewire(SelectWithCreateOptionFormAndCustomRelatedKey::class, ['record' => $ticket])
            ->callAction(TestAction::make('createOption')->schemaComponent('usersByScore'), data: [
                'name' => 'Created user',
                'email' => 'created@example.com',
                'password' => 'password',
                'score' => 200,
            ])
            ->assertHasNoFormErrors()
            ->assertSchemaStateSet(['usersByScore' => ['200']])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($ticket->fresh()->usersByScore->pluck('email')->all())
            ->toBe(['created@example.com']);
    });

    it('keeps records excluded by a query returned from `modifyQueryUsing` related when saving', function (): void {
        $user = User::factory()->create();
        $publishedPost = Post::factory()->create(['author_id' => $user->id, 'is_published' => true]);
        $draftPost = Post::factory()->create(['author_id' => $user->id, 'is_published' => false]);
        $includedTeam = Team::factory()->create(['name' => 'Alpha Team']);
        $excludedTeam = Team::factory()->create(['name' => 'Beta Team']);
        $user->teams()->attach([$includedTeam->id, $excludedTeam->id]);

        Schema::make(Livewire::make())
            ->model($user)
            ->statePath('data')
            ->components([
                $postsSelect = Select::make('posts')
                    ->multiple()
                    ->relationship('posts', 'title', modifyQueryUsing: fn (Builder $query): Builder => $query->clone()->where('is_published', true)),
                $teamsSelect = Select::make('teams')
                    ->multiple()
                    ->relationship('teams', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->clone()->where('teams.name', 'like', 'Alpha%')),
            ])
            ->fill([]);

        expect($teamsSelect->getState())->toBe([$includedTeam->id]);

        $postsSelect->state([]);
        $postsSelect->saveStateToRelationship();

        $teamsSelect->state([]);
        $teamsSelect->saveStateToRelationship();

        expect($publishedPost->fresh()->author_id)->toBeNull()
            ->and($draftPost->fresh()->author_id)->toBe($user->id)
            ->and($user->teams()->pluck('teams.id')->all())->toBe([$excludedTeam->id]);

        $postsSelect->state([(string) $publishedPost->id]);
        $postsSelect->saveStateToRelationship();

        expect($publishedPost->fresh()->author_id)->toBe($user->id);
    });

    it('only loads records included by `modifyQueryUsing` into the state of a `HasMany` relationship', function (Closure $modifyQueryUsing): void {
        $user = User::factory()->create();
        $publishedPost = Post::factory()->create(['author_id' => $user->id, 'is_published' => true]);
        $draftPost = Post::factory()->create(['author_id' => $user->id, 'is_published' => false]);

        Schema::make(Livewire::make())
            ->model($user)
            ->statePath('data')
            ->components([
                $postsSelect = Select::make('posts')
                    ->multiple()
                    ->relationship('posts', 'title', modifyQueryUsing: $modifyQueryUsing),
            ])
            ->fill([]);

        expect($postsSelect->getState())->toBe([$publishedPost->id]);

        $postsSelect->saveStateToRelationship();

        expect($publishedPost->fresh()->author_id)->toBe($user->id)
            ->and($draftPost->fresh()->author_id)->toBe($user->id);
    })->with([
        'modified query' => [fn (Builder $query): Builder => $query->where('is_published', true)],
        'returned query' => [fn (Builder $query): Builder => $query->clone()->where('is_published', true)],
    ]);

    it('does not load a record excluded by `modifyQueryUsing` into the state of a `HasOne` relationship', function (): void {
        $user = User::factory()->create();
        Post::factory()->create(['author_id' => $user->id, 'is_published' => true, 'rating' => 2]);

        Schema::make(Livewire::make())
            ->model($user)
            ->statePath('data')
            ->components([
                $publishedPostSelect = Select::make('publishedPost')
                    ->relationship('publishedPost', 'title', modifyQueryUsing: fn (Builder $query): Builder => $query->where('rating', '>=', 5)),
            ])
            ->fill([]);

        expect($publishedPostSelect->getState())->toBeNull();
    });

    it('loads the related keys into the state of a `HasMany` relationship when `modifyQueryUsing` joins another table', function (): void {
        User::factory()->count(5)->create();
        $user = User::factory()->create();
        $posts = Post::factory()->count(2)->create(['author_id' => $user->id]);

        Schema::make(Livewire::make())
            ->model($user)
            ->statePath('data')
            ->components([
                $postsSelect = Select::make('posts')
                    ->multiple()
                    ->relationship('posts', 'title', modifyQueryUsing: fn (Builder $query): Builder => $query->join('users as owners', 'owners.id', '=', 'posts.author_id')),
            ])
            ->fill([]);

        expect($postsSelect->getState())->toEqualCanonicalizing($posts->modelKeys());
    });

    it('treats saving a `HasManyThrough` relationship as a no-op', function (): void {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $posts = Post::factory()->count(2)->create(['author_id' => $user->id]);

        livewire(SelectWithHasManyThroughRelationship::class, ['record' => $team])
            ->assertFormComponentExists('posts', function (Select $component) use ($posts): bool {
                $component->state([(string) $posts->first()->id]);
                $component->saveStateToRelationship();

                return true;
            });

        foreach ($posts as $post) {
            expect($post->fresh()->author_id)->toBe($user->id);
        }
    });

    it('treats saving a `BelongsToThrough` relationship as a no-op', function (): void {
        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();
        $team = Team::factory()->create(['company_id' => $companyA->id]);
        $user = User::factory()->create(['team_id' => $team->id]);

        livewire(SelectWithBelongsToThroughRelationship::class, ['record' => $user])
            ->assertFormComponentExists('company', function (Select $component) use ($companyB): bool {
                $component->state((string) $companyB->id);
                $component->saveStateToRelationship();

                return true;
            });

        expect($user->fresh()->company?->id)->toBe($companyA->id);
    });

    it('loads state from a `HasOne` relationship', function (): void {
        $user = User::factory()->create();
        $publishedPost = Post::factory()->create(['author_id' => $user->id, 'is_published' => true]);

        livewire(SelectWithHasOneRelationship::class, ['record' => $user])
            ->assertSchemaStateSet([
                'publishedPost' => (string) $publishedPost->id,
            ]);
    });

    it('loads state from a `BelongsToThrough` relationship', function (): void {
        $company = Company::factory()->create();
        $team = Team::factory()->create(['company_id' => $company->id]);
        $user = User::factory()->create(['team_id' => $team->id]);

        livewire(SelectWithBelongsToThroughRelationship::class, ['record' => $user])
            ->assertSchemaStateSet([
                'company' => (string) $company->id,
            ]);
    });

    it('loads state from a `HasManyThrough` relationship via `HasOneOrManyThrough` branch', function (): void {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $posts = Post::factory()->count(2)->create(['author_id' => $user->id]);

        livewire(SelectWithHasManyThroughRelationship::class, ['record' => $team])
            ->assertSchemaStateSet(function (array $state) use ($posts): array {
                expect(collect($state['posts'])->sort()->values()->all())
                    ->toBe($posts->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });
    });
});

describe('`BelongsToMany` relationship', function (): void {
    it('can use `BelongsToMany` relationship as multiple select', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();
        $user->teams()->attach($teams);

        expect($user->teams)->toHaveCount(3);

        livewire(TestComponentWithBelongsToManyMultipleSelect::class, ['record' => $user])
            ->assertSchemaStateSet(function (array $state) use ($teams): void {
                expect($state['teams'])->toEqualCanonicalizing($teams->pluck('id')->map(strval(...))->all());
            });
    });

    it('can save `BelongsToMany` relationship as multiple select', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();
        $user->teams()->attach($teams->first());

        expect($user->teams)->toHaveCount(1);

        $newTeamIds = $teams->take(2)->pluck('id')->map(fn ($id): string => (string) $id)->all();

        livewire(TestComponentWithBelongsToManyMultipleSelect::class, ['record' => $user])
            ->fillForm(['teams' => $newTeamIds])
            ->call('save');

        $user->refresh();
        expect($user->teams)->toHaveCount(2);
        expect($user->teams->pluck('id')->sort()->values()->all())->toBe($teams->take(2)->pluck('id')->sort()->values()->all());
    });

    it('invalidates the cached `BelongsToMany` relationship after save so a subsequent reload does not re-attach detached rows', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(2)->create();
        $user->teams()->attach($teams);

        $component = livewire(TestComponentWithEagerLoadedBelongsToManyMultipleSelect::class, ['record' => $user])
            ->fillForm(['teams' => []])
            ->call('save');

        expect($user->fresh()->teams)->toHaveCount(0);

        $component->assertSchemaStateSet(['teams' => []]);

        $component->call('save');

        expect($user->fresh()->teams)->toHaveCount(0);
    });

    it('can use `BelongsToMany` relationship as single select', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();
        $user->teams()->attach($teams);

        expect($user->teams)->toHaveCount(3);

        livewire(TestComponentWithBelongsToManySelect::class, ['record' => $user])
            ->assertSchemaStateSet([
                'teams' => (string) $user->teams->first()->getKey(),
            ]);
    });

    it('can save `BelongsToMany` relationship as single select', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();
        $user->teams()->attach($teams->take(2));

        expect($user->teams)->toHaveCount(2);

        $newTeamId = (string) $teams->last()->id;

        livewire(TestComponentWithBelongsToManySelect::class, ['record' => $user])
            ->fillForm(['teams' => $newTeamId])
            ->call('save');

        $user->refresh();
        expect($user->teams)->toHaveCount(1);
        expect($user->teams->first()->id)->toBe($teams->last()->id);
    });

    it('can save `BelongsToMany` with `pivotData()` via `syncWithPivotValues()`', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(2)->create();

        livewire(TestSelectWithBelongsToManyAndPivotData::class, ['record' => $user])
            ->fillForm(['teams' => $teams->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save');

        $pivotRows = DB::table('team_user')
            ->where('user_id', $user->id)
            ->get();

        expect($pivotRows)->toHaveCount(2);
        expect($pivotRows->first()->role)->toBe('editor');
        expect($pivotRows->last()->role)->toBe('editor');
    });

    it('can detach and re-sync `BelongsToMany` with `pivotData()`', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();
        $user->teams()->attach($teams);

        livewire(TestSelectWithBelongsToManyAndPivotData::class, ['record' => $user])
            ->fillForm(['teams' => $teams->take(1)->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->call('save');

        $pivotRows = DB::table('team_user')
            ->where('user_id', $user->id)
            ->get();

        expect($pivotRows)->toHaveCount(1);
        expect($pivotRows->first()->role)->toBe('editor');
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

        livewire(SelectWithBelongsToManyRelationship::class, ['record' => $freshUser])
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

        livewire(SelectWithBelongsToManyRelationship::class, ['record' => $eagerUser])
            ->assertSchemaStateSet(function (array $state) use ($teams): array {
                expect(collect($state['teams'])->sort()->values()->all())
                    ->toBe($teams->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });

        $queriesWithEagerLoading = count(DB::getQueryLog());
        DB::disableQueryLog();

        $queriesSaved = $queriesWithoutEagerLoading - $queriesWithEagerLoading;
        expect($queriesSaved)->toBe(2, "Expected to save 2 queries with eager loading, but saved {$queriesSaved}");
    });

    it('does not use eager loaded data when `modifyQueryUsing()` is set', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();
        $user->teams()->attach($teams);

        $freshUser = $user->fresh();
        expect($freshUser->relationLoaded('teams'))->toBeFalse();

        DB::enableQueryLog();
        DB::flushQueryLog();

        livewire(SelectWithBelongsToManyRelationshipAndModifyQuery::class, ['record' => $freshUser])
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

        livewire(SelectWithBelongsToManyRelationshipAndModifyQuery::class, ['record' => $eagerUser])
            ->assertSchemaStateSet(function (array $state) use ($teams): array {
                expect(collect($state['teams'])->sort()->values()->all())
                    ->toBe($teams->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });

        $queriesWithEagerLoading = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($queriesWithEagerLoading)->toBe($queriesWithoutEagerLoading);
    });

    it('can load state from a `BelongsTo` relationship using eager loaded data without additional queries', function (): void {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);

        $freshUser = $user->fresh();
        expect($freshUser->relationLoaded('team'))->toBeFalse();

        DB::enableQueryLog();
        DB::flushQueryLog();

        livewire(SelectWithBelongsToRelationship::class, ['record' => $freshUser])
            ->assertSchemaStateSet([
                'team_id' => (string) $team->id,
            ]);

        $queriesWithoutEagerLoading = count(DB::getQueryLog());

        $eagerUser = $user->fresh();
        $eagerUser->load('team');
        expect($eagerUser->relationLoaded('team'))->toBeTrue();

        DB::flushQueryLog();

        livewire(SelectWithBelongsToRelationship::class, ['record' => $eagerUser])
            ->assertSchemaStateSet([
                'team_id' => (string) $team->id,
            ]);

        $queriesWithEagerLoading = count(DB::getQueryLog());
        DB::disableQueryLog();

        $queriesSaved = $queriesWithoutEagerLoading - $queriesWithEagerLoading;
        expect($queriesSaved)->toBe(1, "Expected to save 1 query with eager loading, but saved {$queriesSaved}");
    });

    it('can load state from a `HasMany` relationship using eager loaded data without additional queries', function (): void {
        $user = User::factory()->create();
        $posts = Post::factory()->count(3)->create(['author_id' => $user->id]);

        $freshUser = $user->fresh();
        expect($freshUser->relationLoaded('posts'))->toBeFalse();

        DB::enableQueryLog();
        DB::flushQueryLog();

        livewire(SelectWithHasManyRelationship::class, ['record' => $freshUser])
            ->assertSchemaStateSet(function (array $state) use ($posts): array {
                expect(collect($state['posts'])->sort()->values()->all())
                    ->toBe($posts->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });

        $queriesWithoutEagerLoading = count(DB::getQueryLog());

        $eagerUser = $user->fresh();
        $eagerUser->load('posts');
        expect($eagerUser->relationLoaded('posts'))->toBeTrue();

        DB::flushQueryLog();

        livewire(SelectWithHasManyRelationship::class, ['record' => $eagerUser])
            ->assertSchemaStateSet(function (array $state) use ($posts): array {
                expect(collect($state['posts'])->sort()->values()->all())
                    ->toBe($posts->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all());

                return [];
            });

        $queriesWithEagerLoading = count(DB::getQueryLog());
        DB::disableQueryLog();

        $queriesSaved = $queriesWithoutEagerLoading - $queriesWithEagerLoading;
        expect($queriesSaved)->toBe(2, "Expected to save 2 queries with eager loading, but saved {$queriesSaved}");
    });

    it('remembers relationship options for `Repeater` items separately for each relationship query', function (): void {
        Team::resolveRelationUsing('usersNamedAfterTeam', static fn (Team $team): BelongsToMany => $team->belongsToMany(User::class)
            ->where('users.name', 'like', "{$team->name}%"));

        $company = Company::factory()->create();
        Team::factory()->count(2)->create(['company_id' => $company->id, 'name' => 'Alpha']);
        Team::factory()->create(['company_id' => $company->id, 'name' => 'Beta']);
        $alphaUser = User::factory()->create(['name' => 'Alpha User']);
        $betaUser = User::factory()->create(['name' => 'Beta User']);

        DB::enableQueryLog();

        $repeater = livewire(RepeaterWithPreloadedSelectScopedByItem::class, ['record' => $company->fresh()])
            ->instance()
            ->getSchema('form')
            ->getComponent('teams');

        $options = collect($repeater->getItems())
            ->map(static fn (Schema $item): array => [$item->getRecord()->name, array_keys(collect($item->getFlatComponents())->first(static fn ($component): bool => $component instanceof Select)->getOptions())])
            ->values()
            ->all();

        expect($options)->toEqualCanonicalizing([['Alpha', [$alphaUser->id]], ['Alpha', [$alphaUser->id]], ['Beta', [$betaUser->id]]]);

        // Items with the same relationship query share their options, so both "Alpha" teams only query them once.
        expect(collect(DB::getQueryLog())->pluck('query')->filter(static fn (string $query): bool => str_contains($query, 'like') && str_contains($query, 'order by')))->toHaveCount(2);
    });

    it('can load state from a `BelongsToMany` relationship inside a Repeater using eager loaded data without additional queries', function (): void {
        $undoRepeaterFake = Repeater::fake();

        $company = Company::factory()->create();
        $teams = Team::factory()->count(2)->create(['company_id' => $company->id]);
        $users = User::factory()->count(3)->create();

        foreach ($teams as $team) {
            $team->users()->attach($users);
        }

        DB::enableQueryLog();
        DB::flushQueryLog();

        livewire(RepeaterWithSelectBelongsToManyRelationship::class, ['record' => $company->fresh()])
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

        livewire(RepeaterWithSelectBelongsToManyRelationshipEagerLoaded::class, ['record' => $company->fresh()])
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
        expect($queriesSaved)->toBe(3, "Expected to save 3 queries with eager loading, but saved {$queriesSaved}");

        $undoRepeaterFake();
    });

    it('can get option labels from a `BelongsToMany` relationship using eager loaded data without additional queries', function (): void {
        $user = User::factory()->create();
        $teams = Team::factory()->count(3)->create();
        $user->teams()->attach($teams);
        $teamIds = $teams->pluck('id')->sort()->values()->all();

        $freshUser = $user->fresh();
        expect($freshUser->relationLoaded('teams'))->toBeFalse();

        DB::enableQueryLog();
        DB::flushQueryLog();

        livewire(SelectWithBelongsToManyRelationship::class, ['record' => $freshUser])
            ->assertFormComponentExists('teams', function (Select $select) use ($teamIds): bool {
                $labels = $select->getOptionLabels();

                expect($labels)->toHaveCount(3);
                expect(collect(array_keys($labels))->sort()->values()->all())->toBe($teamIds);

                return true;
            });

        $queriesWithoutEagerLoading = count(DB::getQueryLog());

        $eagerUser = $user->fresh();
        $eagerUser->load('teams');
        expect($eagerUser->relationLoaded('teams'))->toBeTrue();

        DB::flushQueryLog();

        livewire(SelectWithBelongsToManyRelationship::class, ['record' => $eagerUser])
            ->assertFormComponentExists('teams', function (Select $select) use ($teamIds): bool {
                $labels = $select->getOptionLabels();

                expect($labels)->toHaveCount(3);
                expect(collect(array_keys($labels))->sort()->values()->all())->toBe($teamIds);

                return true;
            });

        $queriesWithEagerLoading = count(DB::getQueryLog());
        DB::disableQueryLog();

        $queriesSaved = $queriesWithoutEagerLoading - $queriesWithEagerLoading;
        expect($queriesSaved)->toBe(3, "Expected to save 3 queries with eager loading, but saved {$queriesSaved}");
    });

    it('can get option label from a `BelongsTo` relationship using eager loaded data without additional queries', function (): void {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);

        $freshUser = $user->fresh();
        expect($freshUser->relationLoaded('team'))->toBeFalse();

        DB::enableQueryLog();
        DB::flushQueryLog();

        livewire(SelectWithBelongsToRelationship::class, ['record' => $freshUser])
            ->assertFormComponentExists('team_id', function (Select $select) use ($team): bool {
                $label = $select->getOptionLabel();

                expect($label)->toBe($team->name);

                return true;
            });

        $queriesWithoutEagerLoading = count(DB::getQueryLog());

        $eagerUser = $user->fresh();
        $eagerUser->load('team');
        expect($eagerUser->relationLoaded('team'))->toBeTrue();

        DB::flushQueryLog();

        livewire(SelectWithBelongsToRelationship::class, ['record' => $eagerUser])
            ->assertFormComponentExists('team_id', function (Select $select) use ($team): bool {
                $label = $select->getOptionLabel();

                expect($label)->toBe($team->name);

                return true;
            });

        $queriesWithEagerLoading = count(DB::getQueryLog());
        DB::disableQueryLog();

        $queriesSaved = $queriesWithoutEagerLoading - $queriesWithEagerLoading;
        expect($queriesSaved)->toBe(2, "Expected to save 2 queries with eager loading, but saved {$queriesSaved}");
    });
});

describe('rendering', function (): void {
    it('can render with static `options()`', function (): void {
        livewire(RenderSelectWithStaticOptions::class)
            ->assertSuccessful()
            ->assertSeeHtml('Electronics')
            ->assertSeeHtml('Clothing');
    });

    it('can render with `options()` from `Closure`', function (): void {
        livewire(RenderSelectWithClosureOptions::class)
            ->assertSuccessful()
            ->assertSeeHtml('Electronics');
    });

    it('can render with `options()` from enum', function (): void {
        livewire(RenderSelectWithEnumOptions::class)
            ->assertSuccessful()
            ->assertSeeHtml('One')
            ->assertSeeHtml('Two');
    });

    it('can render with `multiple()`', function (): void {
        livewire(RenderSelectWithMultiple::class)
            ->assertSuccessful();
    });

    it('can render with `multiple()` set via `Closure`', function (): void {
        livewire(RenderSelectWithClosureMultiple::class)
            ->assertSuccessful();
    });

    it('can render with `searchable()`', function (): void {
        livewire(RenderSelectWithSearchable::class)
            ->assertSuccessful();
    });

    it('can render with `boolean()`', function (): void {
        livewire(RenderSelectWithBoolean::class)
            ->assertSuccessful()
            ->assertSeeHtml('Yes')
            ->assertSeeHtml('No');
    });

    it('can render with `boolean()` custom labels', function (): void {
        livewire(RenderSelectWithBooleanCustomLabels::class)
            ->assertSuccessful()
            ->assertSeeHtml('Enabled')
            ->assertSeeHtml('Disabled');
    });

    it('can render with `boolean()` custom placeholder', function (): void {
        livewire(RenderSelectWithBooleanCustomPlaceholder::class)
            ->assertSuccessful()
            ->assertSeeHtml('Choose...');
    });

    it('can render with `reorderable()`', function (): void {
        livewire(RenderSelectWithReorderable::class)
            ->assertSuccessful();
    });

    it('can render with `reorderable()` set via `Closure`', function (): void {
        livewire(RenderSelectWithClosureReorderable::class)
            ->assertSuccessful();
    });

    it('can render with `position()`', function (): void {
        livewire(RenderSelectWithPosition::class)
            ->assertSuccessful();
    });

    it('can render with `position()` set via `Closure`', function (): void {
        livewire(RenderSelectWithClosurePosition::class)
            ->assertSuccessful();
    });

    it('can render with `wrapOptionLabels(false)`', function (): void {
        livewire(RenderSelectWithNoWrapOptionLabels::class)
            ->assertSuccessful();
    });

    it('can render with `dynamicOptions()`', function (): void {
        livewire(RenderSelectWithDynamicOptions::class)
            ->assertSuccessful();
    });

    it('can render with `dynamicOptions()` set via `Closure`', function (): void {
        livewire(RenderSelectWithClosureDynamicOptions::class)
            ->assertSuccessful();
    });

    it('can render with `maxItemsMessage()`', function (): void {
        livewire(RenderSelectWithMaxItemsMessage::class)
            ->assertSuccessful();
    });

    it('can render with `maxItemsMessage()` set via `Closure`', function (): void {
        livewire(RenderSelectWithClosureMaxItemsMessage::class)
            ->assertSuccessful();
    });

    it('can render with `optionsLimit()` set via `Closure`', function (): void {
        livewire(RenderSelectWithClosureOptionsLimit::class)
            ->assertSuccessful();
    });

    it('can render with `disableOptionWhen()`', function (): void {
        livewire(RenderSelectWithDisabledOption::class)
            ->assertSuccessful()
            ->assertSeeHtml('Active')
            ->assertSeeHtml('Archived');
    });

    it('can render with `allowHtml()`', function (): void {
        livewire(RenderSelectWithAllowHtml::class)
            ->assertSuccessful();
    });

    it('can render with `native(false)`', function (): void {
        livewire(RenderSelectWithNonNative::class)
            ->assertSuccessful();
    });

    it('can render with `createOptionForm()`', function (): void {
        livewire(RenderSelectWithCreateOptionForm::class)
            ->assertSuccessful();
    });

    it('can render with `editOptionForm()`', function (): void {
        livewire(RenderSelectWithEditOptionForm::class)
            ->assertSuccessful();
    });

    it('can render with grouped options', function (): void {
        livewire(RenderSelectWithGroupedOptions::class)
            ->assertSuccessful()
            ->assertSeeHtml('Phone')
            ->assertSeeHtml('Laptop');
    });

    it('can render with `placeholder()`', function (): void {
        livewire(RenderSelectWithPlaceholder::class)
            ->assertSuccessful()
            ->assertSeeHtml('Select an option...');
    });

    it('renders static options inline in a `native(false)` select', function (): void {
        livewire(RenderSelectWithStaticNonNativeOptions::class)
            ->assertSuccessful()
            ->assertSeeHtml('Electronics')
            ->assertSeeHtml('Clothing');
    });

    it('does not evaluate or render dynamic options in a `native(false)` select with blank state', function (): void {
        RenderSearchableSelectWithClosureOptions::$optionsEvaluations = 0;

        livewire(RenderSearchableSelectWithClosureOptions::class)
            ->assertSuccessful()
            ->set('data.note', 'Updated')
            ->assertDontSeeHtml('Electronics')
            ->assertDontSeeHtml('Clothing');

        expect(RenderSearchableSelectWithClosureOptions::$optionsEvaluations)->toBe(0);
    });

    it('still returns dynamic options from `getOptionsForJs()` when they are not rendered inline', function (): void {
        livewire(RenderSearchableSelectWithClosureOptions::class)
            ->assertFormComponentExists('category', function (Select $select): bool {
                return $select->getOptionsForJs() === [
                    ['label' => 'Electronics', 'value' => 'electronics', 'isDisabled' => false],
                    ['label' => 'Clothing', 'value' => 'clothing', 'isDisabled' => false],
                ];
            });
    });

    it('renders the label of the selected dynamic option without rendering the other options', function (): void {
        livewire(RenderSearchableSelectWithClosureOptionsAndState::class)
            ->assertSuccessful()
            ->assertSeeHtml('Clothing')
            ->assertDontSeeHtml('Electronics');
    });

    it('renders the labels of the selected dynamic options in a `multiple()` select without rendering the other options', function (): void {
        livewire(RenderMultipleSelectWithClosureOptionsAndState::class)
            ->assertSuccessful()
            ->assertSeeHtml('Clothing')
            ->assertSeeHtml('Books')
            ->assertDontSeeHtml('Electronics');
    });

    it('omits fallback labels from initial select configuration without changing public getters', function (string $source, bool $isMultiple, bool $allowsHtml): void {
        $fallback = '<em>Unmatched & literal</em>';
        $select = Select::make('category')->native(false)->multiple($isMultiple)->allowHtml($allowsHtml)
            ->options($source === 'grouped' ? ['Group' => ['known' => 'Known']] : ['known' => 'Known']);

        if ($source === 'callback') {
            $select->getOptionLabelUsing(static fn (): ?string => null)
                ->getOptionLabelsUsing(static fn (): array => [$fallback => null]);
        }

        Schema::make(livewire(RenderSelectWithNonNative::class)->instance())
            ->statePath('data')->components([$select])
            ->fill(['category' => $isMultiple ? [$fallback] : $fallback]);

        expect($isMultiple ? $select->getOptionLabels() : $select->getOptionLabel())
            ->toBe($isMultiple ? [$fallback => $fallback] : $fallback);

        expect($select->toEmbeddedHtml())
            ->toContain('initialOptionLabel: null,')
            ->toContain('initialOptionLabels: [],');
    })->with(['static', 'grouped', 'callback'])->with([false, true])->with([false, true]);

    it('preserves configured HTML labels in initial select configuration', function (bool $usesHtmlString, bool $isMultiple, bool $allowsHtml): void {
        $label = $usesHtmlString ? new HtmlString('<b>Configured</b>') : '<b>Configured</b>';
        $select = Select::make('category')->native(false)->multiple($isMultiple)->allowHtml($allowsHtml)
            ->options(['known' => $label]);

        Schema::make(livewire(RenderSelectWithNonNative::class)->instance())
            ->statePath('data')->components([$select])
            ->fill(['category' => $isMultiple ? ['known'] : 'known']);

        expect($isMultiple ? $select->getOptionLabels() : $select->getOptionLabel())
            ->toBe($isMultiple ? ['known' => $label] : (string) $label);

        $configuration = $isMultiple
            ? 'initialOptionLabels: ' . Js::from([['label' => $label, 'value' => 'known', 'isDisabled' => false]])
            : 'initialOptionLabel: ' . Js::from((string) $label);

        expect($select->toEmbeddedHtml())->toContain($configuration);
    })->with([false, true])->with([false, true])->with([false, true]);
});

describe('browser interactions', function (): void {
    it('renders unmatched HTML-like select state as text while preserving configured HTML labels in the browser', function (): void {
        $this->actingAs(User::factory()->create());
        $fallback = SelectBrowserTest::FALLBACK_VALUE;
        $single = '[data-testid="fallback-single"] [role="combobox"]';
        $refreshed = '[data-testid="fallback-refreshed"] button[aria-haspopup="listbox"]';
        $page = visit('/select-browser-test?fallbackLabels=1');

        $page->assertSeeIn($single, $fallback)
            ->assertScript("document.querySelector('" . $single . "').textContent", $fallback)
            ->assertScript('Array.from(document.querySelectorAll(\'[data-testid="fallback-multiple"] [data-value]\')).some(badge => badge.textContent === ' . Js::from($fallback) . ')', true)
            ->assertScript('Array.from(document.querySelectorAll(\'[data-testid="fallback-multiple"] button[aria-label]\')).some(button => button.getAttribute("aria-label").endsWith(' . Js::from($fallback) . '))', true)
            ->assertSeeIn('[data-testid="fallback-multiple"] b', 'Known & trusted')
            ->assertSeeIn('[data-testid="fallback-multiple"] [data-value="42"]', '42')
            ->assertPresent('[data-testid="fallback-multiple"] [data-value="42"] button[aria-label$="42"]')
            ->assertSeeIn('[data-testid="fallback-text"] [data-value="known"]', '<b>Known &amp; trusted</b>')
            ->assertPresent('[data-testid="fallback-text"] [data-value="known"] button[aria-label$="<b>Known &amp; trusted</b>"]')
            ->assertMissing('[data-testid="fallback-text"] b')
            ->click('[data-testid="fallback-multiple"] button[aria-label="Load values"]')
            ->assertSeeIn('[data-testid="fallback-multiple"] b', 'Fetched & trusted')
            ->assertPresent('[data-testid="fallback-multiple"] [data-value="fetched"] button[aria-label$="Fetched & trusted"]')
            ->assertScript('Array.from(document.querySelectorAll(\'[data-testid="fallback-multiple"] [data-value]\')).some(badge => badge.textContent === ' . Js::from($fallback) . ')', true)
            ->assertSeeIn('[data-testid="fallback-multiple"] [data-value="42"]', '42')
            ->assertSeeIn($refreshed . ' b', 'Callback & trusted')
            ->click('[data-testid="fallback-refreshed"] button[aria-label="Refresh label"]')
            ->assertSeeIn($refreshed, $fallback)
            ->assertScript("document.querySelector('" . $refreshed . "').textContent", $fallback)
            ->assertScript('window.fallbackMarker ?? null', null)
            ->assertMissing('[data-testid^="fallback-"] svg[onload]')
            ->assertNoAccessibilityIssues();

        $page->inDarkMode()->assertNoAccessibilityIssues();
    });

    it('can search static options after selected labels are removed and restored', function (bool $isGrouped): void {
        $this->actingAs(User::factory()->create());
        $field = '[data-testid="fallback-stale"]';
        $launcher = $field . ' button[aria-haspopup="listbox"]';
        $search = $field . ' input[role="combobox"]';
        $option = $field . ' [role="option"][data-value="stale"]';
        $toggle = $field . ' button[aria-label="Toggle label"]';
        $page = visit('/select-browser-test?fallbackLabels=1&hasGroupedStaleOptions=' . (int) $isGrouped);

        $page->assertSeeIn($launcher . ' b', 'Stale & trusted')
            ->click($toggle)
            ->assertMissing($launcher . ' b')
            ->assertScript("document.querySelector('" . $launcher . "').textContent", 'stale')
            ->click($launcher)
            ->type($search, 'trusted')
            ->assertSeeIn($field . ' [role="option"][data-value="other"]', 'Other & trusted')
            ->assertMissing($option)
            ->assertMissing($field . ' [role="group"][aria-label="Stale group"]')
            ->keys($search, 'Escape')
            ->click($toggle)
            ->assertSeeIn($launcher . ' b', 'Stale & trusted')
            ->click($launcher)
            ->type($search, 'Stale')
            ->assertSeeIn($option, 'Stale & trusted')
            ->clear($search)
            ->assertScript("Array.from(document.querySelectorAll('" . $field . ' [role="option"]\')).map(option => option.dataset.value)', ['stale', 'other']);

        if ($isGrouped) {
            $page->assertSeeIn($field . ' [role="group"][aria-label="Stale group"] [role="option"]', 'Stale & trusted')
                ->assertAttribute($option, 'aria-disabled', 'true');
        } else {
            $page->click($field . ' button[aria-label="Clear selection"]')
                ->click($launcher)
                ->type($search, 'Stale')
                ->click($option)
                ->assertSeeIn($launcher . ' b', 'Stale & trusted');
        }

        $page->assertNoJavaScriptErrors();

        if ($isGrouped) {
            $page->assertNoAccessibilityIssues();
            $page->inDarkMode()->assertNoAccessibilityIssues();
        }
    })->with([
        'flat options' => false,
        'grouped options' => true,
    ]);

    it('can search and select options configured with `optionsQuery()` in the browser', function (): void {
        $this->actingAs(User::factory()->create());
        Team::factory()->create(['name' => 'Cedar Team', 'slug' => 'public-cedar']);
        Team::factory()->create(['name' => 'Private Team', 'slug' => 'private-cedar']);

        $page = visit('/select-browser-test?hasOptionsQuerySelect=1');

        $page
            ->click('[data-testid="query-select"] .fi-select-input-btn')
            ->assertDontSee('Cedar Team')
            ->type('[data-testid="query-select"] .fi-select-input-search-ctn input', 'cedar')
            ->assertSee('Cedar Team')
            ->assertDontSee('Private Team')
            ->click('Cedar Team')
            ->assertSee('Cedar Team')
            ->assertNoSmoke()
            ->assertNoAccessibilityIssues();

        $page->inDarkMode()->assertNoAccessibilityIssues();
    });

    it('can select, search, and clear options in select dropdowns in the browser', function (): void {
        $this->actingAs(User::factory()->create());

        $browser = visit('/select-browser-test');

        $browser
            ->assertDontSee('One')
            ->assertDontSee('Two')
            ->click('[data-testid="single-select"] .fi-select-input-btn')
            ->assertSee('One')
            ->assertSee('Two')
            ->click('Two')
            ->assertDontSee('One')
            ->assertSee('Two')
            ->assertNoSmoke()
            ->assertNoAccessibilityIssues();

        $browser
            ->assertDontSee('Apple')
            ->assertDontSee('Cherry')
            ->click('[data-testid="multiple-select"] .fi-select-input-btn')
            ->assertSee('Apple')
            ->click('Apple')
            ->click('Cherry')
            ->keys('[data-testid="multiple-select"] .fi-select-input-btn', 'Escape')
            ->assertSee('Apple')
            ->assertSee('Cherry')
            ->assertNoSmoke();

        $browser
            ->assertDontSee('Purple')
            ->click('[data-testid="searchable-select"] .fi-select-input-btn')
            ->assertSee('Red')
            ->assertSee('Purple')
            ->type('[data-testid="searchable-select"] .fi-select-input-search-ctn input', 'púr')
            ->assertSee('Purple')
            ->assertDontSee('Red')
            ->click('Purple')
            ->assertSee('Purple')
            ->assertNoSmoke();

        $browser
            ->assertDontSee('Active')
            ->click('[data-testid="clearable-select"] .fi-select-input-btn')
            ->assertSee('Active')
            ->click('Active')
            ->assertSee('Active')
            ->click('[data-testid="clearable-select"] .fi-select-input-value-remove-btn')
            ->assertDontSee('Active')
            ->assertNoSmoke();

        visit('/select-browser-test')
            ->inDarkMode()
            ->assertNoAccessibilityIssues();
    });

    it('can navigate options using keyboard in a `native(false)` select dropdown in the browser', function (): void {
        $this->actingAs(User::factory()->create());

        visit('/select-browser-test')
            ->assertDontSee('Two')
            ->click('[data-testid="single-select"] .fi-select-input-btn')
            ->assertSee('One')
            ->assertPresent('[data-testid="single-select"] [role="combobox"]:focus')
            ->assertNotPresent('[data-testid="single-select"] [role="option"][tabindex="0"]')
            ->keys('[data-testid="single-select"] [role="combobox"]', ['ArrowDown', 'Enter'])
            ->assertDontSee('One')
            ->assertSee('Two')
            ->assertNoSmoke()
            ->assertNoAccessibilityIssues();

        visit('/select-browser-test')
            ->inDarkMode()
            ->keys('[data-testid="single-select"] [role="combobox"]', 'Enter')
            ->assertNoAccessibilityIssues();
    });

    it('can create an option using `createOptionForm()` in the browser', function (): void {
        $this->actingAs(User::factory()->create());

        visit('/select-browser-test')
            ->assertDontSee('New status')
            ->click('[data-testid="create-option-action-trigger"]')
            ->assertVisible('[data-testid="create-option-action-modal"]')
            ->assertPresent('[data-testid="create-option-name-input"]:focus')
            ->click('Cancel')
            ->assertPresent('[data-testid="create-option-action-trigger"]:focus')
            ->click('[data-testid="create-option-action-trigger"]')
            ->assertVisible('[data-testid="create-option-action-modal"]')
            ->assertPresent('[data-testid="create-option-name-input"]:focus')
            ->type('[data-testid="create-option-name-input"]', 'New status')
            ->click('[data-testid="create-option-action-modal"] button[type="submit"]')
            ->assertMissing('[data-testid="create-option-action-modal"]')
            ->assertSee('New status')
            ->assertPresent('[data-testid="create-option-action-trigger"]:focus')
            ->assertNoSmoke();
    });

    it('can remove individual items from a `multiple()` select dropdown in the browser', function (): void {
        $this->actingAs(User::factory()->create());

        $page = visit('/select-browser-test');

        $page
            ->assertDontSee('Apple')
            ->assertDontSee('Banana')
            ->click('[data-testid="multiple-select"] .fi-select-input-btn')
            ->assertNoAccessibilityIssues()
            ->assertSee('Apple')
            ->click('Apple')
            ->click('Banana')
            ->assertNoAccessibilityIssues()
            ->keys('[data-testid="multiple-select"] input[role="combobox"]', 'Shift+Tab')
            ->assertPresent('[data-testid="multiple-select"] [aria-label="Remove Banana"]:focus')
            ->assertAttribute('[data-testid="multiple-select"] button[aria-haspopup="listbox"]', 'aria-expanded', 'false')
            ->assertSee('Apple')
            ->assertSee('Banana')
            ->keys('[data-testid="multiple-select"] [aria-label="Remove Apple"]', 'Enter')
            ->assertPresent('[data-testid="multiple-select"] [aria-label="Remove Banana"]:focus')
            ->assertDontSee('Apple')
            ->assertSee('Banana')
            ->keys('[data-testid="multiple-select"] [aria-label="Remove Banana"]', 'Enter')
            ->assertPresent('[data-testid="multiple-select"] button[aria-haspopup="listbox"]:focus')
            ->assertDontSee('Banana')
            ->assertNoSmoke();

        $page->inDarkMode()
            ->click('[data-testid="multiple-select"] button[aria-haspopup="listbox"]')
            ->assertNoAccessibilityIssues()
            ->click('[data-testid="multiple-select"] [role="option"][data-value="apple"]')
            ->click('[data-testid="multiple-select"] [role="option"][data-value="banana"]')
            ->assertPresent('[data-testid="multiple-select"] [aria-label="Remove Banana"]')
            ->assertNoAccessibilityIssues();
    });

    it('shows "no options" message when dynamic options returns empty array', function (): void {
        $this->actingAs(User::factory()->create());

        visit('/select-browser-test')
            ->click('[data-testid="dynamic-empty-options-select"] .fi-select-input-btn')
            ->assertSeeIn('[data-testid="dynamic-empty-options-select"] [role="status"]', 'No options available')
            ->assertNoSmoke();
    });

    it('shows options when dynamic options returns options', function (): void {
        $this->actingAs(User::factory()->create());

        visit('/select-browser-test')
            ->click('[data-testid="dynamic-with-options-select"] .fi-select-input-btn')
            ->assertSee('Option 1')
            ->assertSee('Option 2')
            ->assertMissing('[data-testid="dynamic-with-options-select"] .fi-select-input-message')
            ->assertNoSmoke();
    });

    it('shows "no options" message when dynamic options and search returns empty array', function (): void {
        $this->actingAs(User::factory()->create());

        visit('/select-browser-test')
            ->click('[data-testid="dynamic-options-and-search-empty-select"] .fi-select-input-btn')
            ->assertSeeIn('[data-testid="dynamic-options-and-search-empty-select"] [role="status"]', 'No options available')
            ->assertNoSmoke();
    });

    it('shows "no options" message when static options is empty array', function (): void {
        $this->actingAs(User::factory()->create());

        visit('/select-browser-test')
            ->click('[data-testid="static-empty-options-select"] .fi-select-input-btn')
            ->assertSeeIn('[data-testid="static-empty-options-select"] [role="status"]', 'No options available')
            ->assertNoSmoke();
    });

    it('shows options when dynamic options returns non-empty array', function (): void {
        $this->actingAs(User::factory()->create());

        visit('/select-browser-test')
            ->click('[data-testid="dynamic-options-with-results-select"] .fi-select-input-btn')
            ->assertSee('Dynamic Option 1')
            ->assertSee('Dynamic Option 2')
            ->assertMissing('[data-testid="dynamic-options-with-results-select"] .fi-select-input-message')
            ->assertNoSmoke();
    });

    it('shows the selected label of a dynamic options select and loads its options when opened', function (): void {
        $this->actingAs(User::factory()->create());

        visit('/select-browser-test')
            ->assertSeeIn('[data-testid="dynamic-options-with-default-select"] .fi-select-input-btn', 'Preset Option 2')
            ->assertDontSee('Preset Option 1')
            ->click('[data-testid="dynamic-options-with-default-select"] .fi-select-input-btn')
            ->assertSee('Preset Option 1')
            ->click('Preset Option 1')
            ->assertSeeIn('[data-testid="dynamic-options-with-default-select"] .fi-select-input-btn', 'Preset Option 1')
            ->assertNoSmoke();
    });

    it('shows the selected labels of a dynamic options `multiple()` select and loads its options when opened', function (): void {
        $this->actingAs(User::factory()->create());

        visit('/select-browser-test')
            ->assertPresent('[data-testid="multiple-dynamic-options-with-default-select"] [aria-label="Remove Shelf Option 1"]')
            ->assertPresent('[data-testid="multiple-dynamic-options-with-default-select"] [aria-label="Remove Shelf Option 3"]')
            ->assertDontSee('Shelf Option 2')
            ->click('[data-testid="multiple-dynamic-options-with-default-select"] .fi-select-input-btn')
            ->assertSee('Shelf Option 2')
            ->click('Shelf Option 2')
            ->keys('[data-testid="multiple-dynamic-options-with-default-select"] .fi-select-input-btn', 'Escape')
            ->assertPresent('[data-testid="multiple-dynamic-options-with-default-select"] [aria-label="Remove Shelf Option 2"]')
            ->assertNoSmoke();
    });

    it('restores initial options when clearing a search', function (): void {
        $this->actingAs(User::factory()->create());

        $page = visit('/select-browser-test');

        $page
            ->click('#dynamic-select')
            ->assertCount('[role="listbox"]:visible [role="option"]', 2)
            ->type('[data-testid="dynamic-options-with-results-select"] input[role="combobox"]', 'result')
            ->assertSeeIn('[data-testid="dynamic-options-with-results-select"] [role="option"]', 'Search Result 1')
            ->clear('[data-testid="dynamic-options-with-results-select"] input[role="combobox"]')
            ->assertCount('[role="listbox"]:visible [role="option"]', 2)
            ->keys('[data-testid="dynamic-options-with-results-select"] input[role="combobox"]', 'Enter')
            ->assertSeeIn('#dynamic-select', 'Dynamic Option 1')
            ->assertNoSmoke();
    });

    it('keeps option navigation and keyboard removal on stable owners in a non-searchable `multiple()` select', function (): void {
        $this->actingAs(User::factory()->create());

        $page = visit('/select-browser-test');
        $owner = '[data-testid="nonsearchable-multiple-select"] [role="combobox"]';
        $activeValue = 'document.getElementById(document.activeElement.getAttribute("aria-activedescendant"))?.dataset.value ?? null';

        $page
            ->keys($owner, 'Enter')
            ->assertPresent($owner . ':focus')
            ->assertScript($activeValue, 'website')
            ->assertMissing('[data-testid="nonsearchable-multiple-select"] [role="option"][data-value="mobile"]')
            ->keys($owner, 'ArrowDown')
            ->assertScript($activeValue, 'newsletter')
            ->assertMissing('[data-testid="nonsearchable-multiple-select"] [aria-label="Remove Newsletter"]')
            ->keys($owner, 'End')
            ->assertScript($activeValue, 'print')
            ->keys($owner, 'Home')
            ->assertScript($activeValue, 'website')
            ->assertNoAccessibilityIssues()
            ->keys($owner, ['ArrowDown', 'Enter'])
            ->assertPresent('[data-testid="nonsearchable-multiple-select"] [aria-label="Remove Newsletter"]')
            ->assertPresent($owner . ':focus')
            ->assertScript($activeValue, 'website')
            ->keys($owner, 'Escape')
            ->keys('[data-testid="nonsearchable-multiple-select"] [aria-label="Remove Newsletter"]', 'Enter')
            ->assertMissing('[data-testid="nonsearchable-multiple-select"] [aria-label="Remove Newsletter"]')
            ->assertPresent($owner . ':focus')
            ->click('[data-testid="toggle-select-disabled"]')
            ->assertDisabled($owner)
            ->assertPresent('[data-testid="toggle-select-disabled"]:focus')
            ->click('[data-testid="toggle-select-disabled"]')
            ->assertEnabled($owner)
            ->keys($owner, 'Enter')
            ->assertPresent($owner . ':focus')
            ->assertScript($activeValue, 'website')
            ->keys($owner, 'p')
            ->assertScript($activeValue, 'print')
            ->assertMissing('[data-testid="nonsearchable-multiple-select"] [aria-label="Remove Print"]')
            ->assertNoSmoke();

        $page->inDarkMode()->keys($owner, 'Enter')
            ->assertVisible('[data-testid="nonsearchable-multiple-select"] [role="listbox"]')
            ->assertNoAccessibilityIssues();
    });

    it('keeps search editing, descriptions, and sequential focus on the searchable select owners', function (): void {
        $this->actingAs(User::factory()->create());

        $page = visit('/select-browser-test');
        $launcher = '[data-testid="searchable-select"] button[aria-haspopup="listbox"]';
        $search = '[data-testid="searchable-select"] input[role="combobox"]';
        $activeValue = 'document.getElementById(document.activeElement.getAttribute("aria-activedescendant"))?.dataset.value ?? null';

        $page
            ->click('label[for="searchable-status"]')
            ->assertPresent($search . ':focus')
            ->assertAttribute($search, 'aria-required', 'true')
            ->assertScript('document.activeElement.getAttribute("aria-describedby").split(/\\s+/).every(id => !!document.getElementById(id))', true)
            ->keys($search, ['ArrowDown', 'ArrowDown', 'Home'])
            ->assertScript($activeValue, 'green')
            ->assertPresent($search . ':focus')
            ->assertNoAccessibilityIssues()
            ->keys($search, 'Shift+Tab')
            ->assertPresent($launcher . ':focus')
            ->assertAttribute($launcher, 'aria-expanded', 'false')
            ->keys($launcher, 'Enter')
            ->keys($search, 'Tab')
            ->assertPresent('[data-testid="nonsearchable-multiple-select"] [role="combobox"]:focus')
            ->click('Save')
            ->assertAttribute($launcher, 'aria-invalid', 'true')
            ->click($launcher)
            ->assertAttribute($search, 'aria-invalid', 'true')
            ->assertScript('document.activeElement.getAttribute("aria-describedby").split(/\\s+/).some(id => id.endsWith("-error") && !!document.getElementById(id))', true)
            ->assertNoAccessibilityIssues()
            ->type($search, 'pur')
            ->keys($search, ['ArrowDown', 'Enter'])
            ->assertPresent($launcher . ':focus')
            ->keys('[data-testid="single-select"] [role="combobox"]', ['Enter', 'Enter'])
            ->click('Save')
            ->assertAttributeMissing($launcher, 'aria-invalid')
            ->assertNoSmoke();

        $darkPage = $page->inDarkMode();
        $darkPage->click($launcher)
            ->assertPresent($search . ':focus')
            ->assertNoAccessibilityIssues()
            ->keys($search, 'Escape')
            ->click('Save')
            ->assertAttribute($launcher, 'aria-invalid', 'true')
            ->click($launcher)
            ->assertAttribute($search, 'aria-invalid', 'true')
            ->assertNoAccessibilityIssues();
    });

    it('consumes select `Escape` before the containing action modal closes', function (): void {
        $this->actingAs(User::factory()->create());

        $page = visit('/select-browser-test');
        $launcher = '[data-testid="modal-select"] button[aria-haspopup="listbox"]';
        $search = '[data-testid="modal-select"] input[role="combobox"]';

        $page
            ->click('[data-testid="create-option-action-trigger"]')
            ->assertVisible('[data-testid="create-option-action-modal"]')
            ->assertPresent('[data-testid="create-option-name-input"]:focus')
            ->click($launcher)
            ->keys($search, 'ArrowDown')
            ->assertPresent($search . ':focus')
            ->assertNoAccessibilityIssues()
            ->keys($search, 'Escape')
            ->assertVisible('[data-testid="create-option-action-modal"]')
            ->assertPresent($launcher . ':focus')
            ->keys($launcher, 'Enter')
            ->assertPresent($search . ':focus')
            ->keys($search, 'Escape')
            ->keys($launcher, 'Escape')
            ->assertMissing('[data-testid="create-option-action-modal"]')
            ->assertPresent('[data-testid="create-option-action-trigger"]:focus')
            ->assertNoSmoke();

        $page->inDarkMode()
            ->click('[data-testid="create-option-action-trigger"]')
            ->assertVisible('[data-testid="create-option-action-modal"]')
            ->assertPresent('[data-testid="create-option-name-input"]:focus')
            ->click($launcher)
            ->assertPresent($search . ':focus')
            ->assertNoAccessibilityIssues();
    });

    it('shows the full dropdown in a modal that uses `stickyModalHeader()` and `stickyModalFooter()`', function (string $modal, array $triggers): void {
        $this->actingAs(User::factory()->create());

        $window = "[data-testid=\"{$modal}\"]";
        $launcher = "[data-testid=\"{$modal}-select\"] button[aria-haspopup=\"listbox\"]";
        $search = "[data-testid=\"{$modal}-select\"] input[role=\"combobox\"]";
        $listbox = "[data-testid=\"{$modal}-select\"] [role=\"listbox\"]";

        $page = visit('/select-browser-test');

        foreach ($triggers as $trigger) {
            $page->click("[data-testid=\"{$trigger}-trigger\"]");
        }

        $page
            ->assertVisible($window)
            ->click($launcher)
            ->assertPresent($search . ':focus')
            ->assertScript(<<<JS
                (() => {
                    const dropdown = document.querySelector('{$listbox}').parentElement
                    const bounds = dropdown.getBoundingClientRect()

                    return [bounds.top + 5, bounds.bottom - 5].every((y) =>
                        dropdown.contains(document.elementFromPoint(bounds.x + bounds.width / 2, y)),
                    )
                })()
                JS, true)
            ->keys($search, 'Escape')
            ->assertMissing($listbox)
            ->assertVisible($window)
            ->assertPresent($launcher . ':focus')
            ->click($launcher)
            ->assertVisible($listbox)
            ->click("{$window} h2")
            ->assertMissing($listbox)
            ->assertVisible($window)
            ->click($launcher)
            ->type($search, 'Country 30')
            ->keys($search, ['ArrowDown', 'Enter'])
            ->assertMissing($listbox)
            ->assertPresent($launcher . ':focus')
            ->assertSeeIn($launcher, 'Country 30')
            ->click($launcher)
            ->click("{$listbox} [role=\"option\"][data-value=\"2\"]")
            ->assertMissing($listbox)
            ->assertSeeIn($launcher, 'Country 2')
            ->assertNoSmoke();
    })->with([
        'short modal' => ['short-sticky-modal', ['short-sticky-modal']],
        'long modal' => ['long-sticky-modal', ['long-sticky-modal']],
        'nested modal' => ['nested-sticky-modal', ['short-sticky-modal', 'nested-sticky-modal']],
    ]);

    it('shows the dropdown of a `Select` inside a scrolling container in a modal that uses `stickyModalHeader()` and `stickyModalFooter()`', function (): void {
        $this->actingAs(User::factory()->create());

        $launcher = '[data-testid="short-sticky-modal-scrolling-container-select"] button[aria-haspopup="listbox"]';
        $listbox = '[data-testid="short-sticky-modal-scrolling-container-select"] [role="listbox"]';

        visit('/select-browser-test')
            ->click('[data-testid="short-sticky-modal-trigger"]')
            ->assertVisible('[data-testid="short-sticky-modal"]')
            ->click($launcher)
            ->assertVisible($listbox)
            ->assertScript(<<<JS
                (() => {
                    const dropdown = document.querySelector('{$listbox}').parentElement
                    const bounds = dropdown.getBoundingClientRect()

                    return dropdown.contains(document.elementFromPoint(bounds.x + bounds.width / 2, bounds.y + bounds.height / 2))
                })()
                JS, true)
            ->click("{$listbox} [role=\"option\"][data-value=\"3\"]")
            ->assertSeeIn($launcher, 'Region 3')
            ->assertNoSmoke();
    });

    it('has no accessibility issues when the dropdown is open in a modal that uses `stickyModalHeader()` and `stickyModalFooter()`', function (): void {
        $this->actingAs(User::factory()->create());

        $launcher = '[data-testid="short-sticky-modal-select"] button[aria-haspopup="listbox"]';
        $search = '[data-testid="short-sticky-modal-select"] input[role="combobox"]';

        $page = visit('/select-browser-test');

        foreach ([$page, $page->inDarkMode()] as $themedPage) {
            $themedPage
                ->click('[data-testid="short-sticky-modal-trigger"]')
                ->click($launcher)
                ->assertPresent($search . ':focus')
                ->assertNoAccessibilityIssues();
        }
    });

    it('keeps the dropdown open below its button when a Livewire update changes the layout of a modal that uses `stickyModalHeader()`', function (): void {
        $this->actingAs(User::factory()->create());

        $launcher = '[data-testid="short-sticky-modal-select"] button[aria-haspopup="listbox"]';
        $search = '[data-testid="short-sticky-modal-select"] input[role="combobox"]';
        $listbox = '[data-testid="short-sticky-modal-select"] [role="listbox"]';

        $page = visit('/select-browser-test')
            ->click('[data-testid="short-sticky-modal-trigger"]')
            ->click($launcher)
            ->assertPresent($search . ':focus');

        $page->script("window.Livewire.dispatch('show-sticky-modal-reference')");

        $page
            ->assertVisible('[data-testid="short-sticky-modal-reference"]')
            ->assertVisible($listbox)
            ->assertPresent($search . ':focus')
            ->assertScript("(() => { const gap = document.querySelector('{$listbox}').parentElement.getBoundingClientRect().top - document.querySelector('{$launcher}').getBoundingClientRect().bottom; return gap >= 0 && gap <= 10 })()", true)
            ->assertNoSmoke();
    });

    it('hides the dropdown while its button is scrolled behind a sticky modal header or footer', function (string $scrollDistanceScript): void {
        $this->actingAs(User::factory()->create());

        $window = '[data-testid="long-sticky-modal"]';
        $launcher = '[data-testid="long-sticky-modal-select"] button[aria-haspopup="listbox"]';
        $search = '[data-testid="long-sticky-modal-select"] input[role="combobox"]';

        // The dropdown follows its button, and can be seen and clicked only while the button can be seen
        $dropdownStateScript = <<<JS
            (() => {
                const button = document.querySelector('{$launcher}')
                const dropdown = document.getElementById(button.getAttribute('aria-controls')).parentElement
                const buttonBounds = button.getBoundingClientRect()
                const bounds = dropdown.getBoundingClientRect()
                const followsButton = ((bounds.top >= buttonBounds.bottom) && ((bounds.top - buttonBounds.bottom) < 20))
                    || ((bounds.bottom <= buttonBounds.top) && ((buttonBounds.top - bounds.bottom) < 20))

                if (! followsButton) {
                    return 'detached'
                }

                return dropdown.contains(document.elementFromPoint(bounds.x + bounds.width / 2, bounds.y + bounds.height / 2)) ? 'visible' : 'hidden'
            })()
            JS;

        $page = visit('/select-browser-test')
            ->click('[data-testid="long-sticky-modal-trigger"]')
            ->assertVisible($window);

        $page->script("document.querySelector('{$launcher}').scrollIntoView({ block: 'center' })");

        $page
            ->click($launcher)
            ->assertPresent($search . ':focus')
            ->assertScript($dropdownStateScript, 'visible');

        $page->script(<<<JS
            (() => {
                const modalWindow = document.querySelector('{$window}')
                const button = document.querySelector('{$launcher}').getBoundingClientRect()
                const header = modalWindow.querySelector('.fi-modal-header').getBoundingClientRect()
                const footer = modalWindow.querySelector('.fi-modal-footer').getBoundingClientRect()

                modalWindow.scrollTop += {$scrollDistanceScript}
            })()
            JS);

        $page->assertScript($dropdownStateScript, 'hidden');

        $page->script("document.querySelector('{$launcher}').scrollIntoView({ block: 'center' })");

        $page
            ->assertScript($dropdownStateScript, 'visible')
            ->assertPresent($search . ':focus')
            ->assertNoSmoke();
    })->with([
        'header' => ['Math.ceil(button.bottom - header.bottom) + 2'],
        'footer' => ['Math.floor(button.top - footer.top) - 2'],
    ]);

    it('only adds one remove button when selecting multiple options in sequence', function (): void {
        $this->actingAs(User::factory()->create());

        visit('/select-browser-test')
            ->assertMissing('[data-testid="clearable-with-placeholder-select"] .fi-select-input-value-remove-btn')
            ->click('[data-testid="clearable-with-placeholder-select"] .fi-select-input-btn')
            ->assertSee('First')
            ->click('First')
            ->assertVisible('[data-testid="clearable-with-placeholder-select"] .fi-select-input-value-remove-btn')
            ->assertCount('[data-testid="clearable-with-placeholder-select"] .fi-select-input-value-remove-btn', 1)
            ->click('[data-testid="clearable-with-placeholder-select"] .fi-select-input-btn')
            ->assertSee('Second')
            ->click('Second')
            ->assertVisible('[data-testid="clearable-with-placeholder-select"] .fi-select-input-value-remove-btn')
            ->assertCount('[data-testid="clearable-with-placeholder-select"] .fi-select-input-value-remove-btn', 1)
            ->click('[data-testid="clearable-with-placeholder-select"] .fi-select-input-btn')
            ->assertSee('Third')
            ->click('Third')
            ->assertCount('[data-testid="clearable-with-placeholder-select"] .fi-select-input-value-remove-btn', 1)
            ->assertNoSmoke();
    });

    it('removes the clear button when selection is cleared', function (): void {
        $this->actingAs(User::factory()->create());

        visit('/select-browser-test')
            ->assertMissing('[data-testid="clearable-with-placeholder-select"] .fi-select-input-value-remove-btn')
            ->click('[data-testid="clearable-with-placeholder-select"] .fi-select-input-btn')
            ->assertSee('First')
            ->click('First')
            ->assertVisible('[data-testid="clearable-with-placeholder-select"] .fi-select-input-value-remove-btn')
            ->click('[data-testid="clearable-with-placeholder-select"] .fi-select-input-value-remove-btn')
            ->assertMissing('[data-testid="clearable-with-placeholder-select"] .fi-select-input-value-remove-btn')
            ->assertNoSmoke();
    });

    it('does not show another native `Select` option for a missing value in the browser', function (): void {
        $this->actingAs(User::factory()->create());

        visit('/select-browser-test')
            ->select('[data-testid="native-dynamic-options-context-select"]', 'first')
            ->assertPresent('[data-testid="native-dynamic-options-value-select"] option[value="first_only"]')
            ->select('[data-testid="native-dynamic-options-value-select"]', 'first_only')
            ->assertValue('[data-testid="native-dynamic-options-value-select"]', 'first_only')
            ->select('[data-testid="native-dynamic-options-context-select"]', 'second')
            ->assertMissing('[data-testid="native-dynamic-options-value-select"] option[value="first_only"]')
            ->assertValue('[data-testid="native-dynamic-options-value-select"]', '')
            ->assertNoSmoke();
    });
});

class TestComponentWithSelect extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('number')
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
}

class TestComponentWithMultipleSelect extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('number')
                    ->options([
                        'one' => 'One',
                        'two' => 'Two',
                        'three' => 'Three',
                    ])
                    ->multiple(),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}

class TestComponentWithSelectCustomSearchResults extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('number')
                    ->getSearchResultsUsing(fn (string $search) => collect([
                        'one' => 'One',
                        'two' => 'Two',
                        'three' => 'Three',
                    ])->filter(fn (string $label, string $value): bool => str_contains($label, $search) || str_contains($value, $search)))
                    ->getOptionLabelUsing(fn (string $value): ?string => match ($value) {
                        'one' => 'One',
                        'two' => 'Two',
                        'three' => 'Three',
                        default => null,
                    }),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}

class TestComponentWithMultipleSelectCustomSearchResults extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('number')
                    ->getSearchResultsUsing(fn (string $search) => collect([
                        'one' => 'One',
                        'two' => 'Two',
                        'three' => 'Three',
                    ])->filter(fn (string $label, string $value): bool => str_contains($label, $search) || str_contains($value, $search)))
                    ->getOptionLabelsUsing(function (array $values): array {
                        $labels = [];

                        foreach ($values as $value) {
                            $labels[$value] = match ($value) {
                                'one' => 'One',
                                'two' => 'Two',
                                'three' => 'Three',
                                default => null,
                            };
                        }

                        return $labels;
                    })
                    ->multiple(),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}

class TestComponentWithBelongsToManySelect extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill($this->record->attributesToArray());
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('teams')
                    ->relationship('teams', 'name')
                    ->preload(),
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

class TestComponentWithBelongsToManyMultipleSelect extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->form->fill($this->record->attributesToArray());
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('teams')
                    ->relationship('teams', 'name')
                    ->multiple()
                    ->preload(),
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

class TestComponentWithEagerLoadedBelongsToManyMultipleSelect extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public User $record;

    public function mount(): void
    {
        $this->record->load('teams');
        $this->form->fill($this->record->attributesToArray());
    }

    public function hydrate(): void
    {
        $this->record->load('teams');
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('teams')
                    ->relationship('teams', 'name')
                    ->multiple()
                    ->preload(),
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

class SelectWithBelongsToManyRelationship extends Component implements HasActions, HasSchemas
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
                Select::make('teams')
                    ->relationship('teams', 'name')
                    ->multiple()
                    ->preload(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class SelectWithBelongsToManyRelationshipAndModifyQuery extends Component implements HasActions, HasSchemas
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
                Select::make('teams')
                    ->relationship(
                        'teams',
                        'name',
                        modifyQueryUsing: fn ($query) => $query->orderBy('name'),
                    )
                    ->multiple()
                    ->preload(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class SelectWithBelongsToRelationship extends Component implements HasActions, HasSchemas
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
                Select::make('team_id')
                    ->relationship('team', 'name')
                    ->preload(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class SelectWithEditableBelongsToRelationship extends Component implements HasActions, HasSchemas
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
                Select::make('team_id')
                    ->relationship('team', 'name')
                    ->editOptionForm([
                        TextInput::make('name'),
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

class SelectWithHasManyRelationship extends Component implements HasActions, HasSchemas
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
                Select::make('posts')
                    ->relationship('posts', 'title')
                    ->multiple()
                    ->preload(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class RepeaterWithSelectBelongsToRelationship extends Component implements HasActions, HasSchemas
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
                Repeater::make('posts')
                    ->relationship('posts')
                    ->schema([
                        TextInput::make('title'),
                        Select::make('author_id')
                            ->relationship('author', 'name')
                            ->preload(),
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

class RepeaterWithSelectBelongsToRelationshipEagerLoaded extends Component implements HasActions, HasSchemas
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
                Repeater::make('posts')
                    ->relationship(
                        'posts',
                        modifyQueryUsing: fn ($query) => $query->with('author'),
                    )
                    ->schema([
                        TextInput::make('title'),
                        Select::make('author_id')
                            ->relationship('author', 'name')
                            ->preload(),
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

class RepeaterWithSelectBelongsToManyRelationship extends Component implements HasActions, HasSchemas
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
                    ->relationship('teams')
                    ->schema([
                        TextInput::make('name'),
                        Select::make('users')
                            ->relationship('users', 'name')
                            ->multiple(),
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

class RepeaterWithPreloadedSelectScopedByItem extends Component implements HasActions, HasSchemas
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
                    ->relationship('teams')
                    ->schema([
                        Select::make('users')
                            ->relationship('usersNamedAfterTeam', 'name')
                            ->multiple()
                            ->preload(),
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

class RepeaterWithSelectBelongsToManyRelationshipEagerLoaded extends Component implements HasActions, HasSchemas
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
                        Select::make('users')
                            ->relationship('users', 'name')
                            ->multiple(),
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

class TestSelectWithFlatOptions extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('category')
                    ->options([
                        'electronics' => 'Electronics',
                        'clothing' => 'Clothing',
                    ]),
            ])
            ->statePath('data');
    }
}

class TestSelectWithGroupedOptions extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('product')
                    ->options([
                        'Electronics' => [
                            'phone' => 'Phone',
                            'laptop' => 'Laptop',
                        ],
                        'Clothing' => [
                            'shirt' => 'Shirt',
                        ],
                    ]),
            ])
            ->statePath('data');
    }
}

class TestSelectWithCustomOptionLabel extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('category')
                    ->getOptionLabelUsing(static fn (string $value): string => strtoupper($value)),
            ])
            ->statePath('data');
    }
}

class TestMultipleSelectWithFlatOptions extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('categories')
                    ->multiple()
                    ->options([
                        'electronics' => 'Electronics',
                        'clothing' => 'Clothing',
                        'books' => 'Books',
                    ]),
            ])
            ->statePath('data');
    }
}

class TestMultipleSelectWithGroupedOptions extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('products')
                    ->multiple()
                    ->options([
                        'Electronics' => [
                            'phone' => 'Phone',
                            'laptop' => 'Laptop',
                        ],
                        'Clothing' => [
                            'shirt' => 'Shirt',
                        ],
                    ]),
            ])
            ->statePath('data');
    }
}

class TestSelectWithBelongsToRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public ?Post $record = null;

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('author_id')
                    ->relationship('author', 'name'),
            ])
            ->model($this->record ?? Post::class)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class TestSelectWithSearchableBelongsToRelationship extends Component implements HasActions, HasSchemas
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
                Select::make('author_id')
                    ->relationship('author', 'name')
                    ->searchable(),
            ])
            ->model(Post::class)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class TestSelectWithPreloadedBelongsToRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public Post $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('author_id')
                    ->relationship('author', 'name')
                    ->preload(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class TestSelectWithBelongsToManyRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public ?User $record = null;

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('teams')
                    ->relationship('teams', 'name')
                    ->multiple(),
            ])
            ->model($this->record ?? User::class)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class TestSelectWithSearchableBelongsToManyRelationship extends Component implements HasActions, HasSchemas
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
                Select::make('teams')
                    ->relationship('teams', 'name')
                    ->multiple()
                    ->searchable(),
            ])
            ->model(User::class)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class TestSelectWithPreloadedBelongsToManyRelationship extends Component implements HasActions, HasSchemas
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
                Select::make('teams')
                    ->relationship('teams', 'name')
                    ->multiple()
                    ->preload(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class TestSelectWithModifiedRelationshipQuery extends Component implements HasActions, HasSchemas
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
                Select::make('author_id')
                    ->relationship(
                        'author',
                        'name',
                        modifyQueryUsing: fn ($query) => $query->where('name', 'like', 'Admin%'),
                    ),
            ])
            ->model(Post::class)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class TestSelectWithCustomRelationshipLabel extends Component implements HasActions, HasSchemas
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
                Select::make('author_id')
                    ->relationship('author', 'name')
                    ->getOptionLabelFromRecordUsing(fn (User $record): string => "{$record->name} ({$record->email})"),
            ])
            ->model(Post::class)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class TestComponentWithBelongsToRelationshipValidation extends Component implements HasActions, HasSchemas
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
                Select::make('author_id')
                    ->relationship('author', 'name')
                    ->preload(),
            ])
            ->model(Post::class)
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

class TestComponentWithSearchableBelongsToRelationshipValidation extends Component implements HasActions, HasSchemas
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
                Select::make('author_id')
                    ->relationship('author', 'name')
                    ->searchable(),
            ])
            ->model(Post::class)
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

class TestComponentWithBelongsToManyRelationshipValidation extends Component implements HasActions, HasSchemas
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
                Select::make('teams')
                    ->relationship('teams', 'name')
                    ->multiple()
                    ->preload(),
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

class TestComponentWithSearchableBelongsToManyRelationshipValidation extends Component implements HasActions, HasSchemas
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
                Select::make('teams')
                    ->relationship('teams', 'name')
                    ->multiple()
                    ->searchable(),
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

class TestComponentWithBelongsToRelationshipAndModifyQueryValidation extends Component implements HasActions, HasSchemas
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
                Select::make('author_id')
                    ->relationship('author', 'name', modifyQueryUsing: fn ($query) => $query->where('name', 'like', 'Alpha%'))
                    ->preload(),
            ])
            ->model(Post::class)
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

class TestComponentWithSearchableBelongsToRelationshipAndModifyQueryValidation extends Component implements HasActions, HasSchemas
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
                Select::make('author_id')
                    ->relationship('author', 'name', modifyQueryUsing: fn ($query) => $query->where('name', 'like', 'Alpha%'))
                    ->searchable(),
            ])
            ->model(Post::class)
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

class TestComponentWithBelongsToManyRelationshipAndModifyQueryValidation extends Component implements HasActions, HasSchemas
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
                Select::make('teams')
                    ->relationship('teams', 'name', modifyQueryUsing: fn ($query) => $query->where('name', 'like', 'Alpha%'))
                    ->multiple()
                    ->preload(),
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

class TestComponentWithSearchableBelongsToManyRelationshipAndModifyQueryValidation extends Component implements HasActions, HasSchemas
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
                Select::make('teams')
                    ->relationship('teams', 'name', modifyQueryUsing: fn ($query) => $query->where('name', 'like', 'Alpha%'))
                    ->multiple()
                    ->searchable(),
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

class TestComponentWithDisabledOptions extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('status')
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
}

class TestComponentWithStrictlyComparedDisabledOptions extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('rating')
                    ->options([
                        1 => 'One',
                        3 => 'Three',
                    ])
                    ->disableOptionWhen(fn ($value): bool => $value === 3),
                Select::make('isActive')
                    ->boolean()
                    ->disableOptionWhen(fn (string $value): bool => $value === '0'),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}

class TestComponentWithMultipleDisabledOptions extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('statuses')
                    ->options([
                        'active' => 'Active',
                        'pending' => 'Pending',
                        'archived' => 'Archived',
                    ])
                    ->multiple()
                    ->disableOptionWhen(fn (string $value): bool => $value === 'archived'),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}

class RenderSelectWithStaticOptions extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('category')->options(['electronics' => 'Electronics', 'clothing' => 'Clothing']),
        ])->statePath('data');
    }
}

class RenderSelectWithClosureOptions extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('category')->options(static fn (): array => ['electronics' => 'Electronics']),
        ])->statePath('data');
    }
}

class RenderSelectWithEnumOptions extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('category')->options(StringBackedEnum::class),
        ])->statePath('data');
    }
}

class RenderSelectWithMultiple extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('categories')->options(['a' => 'A', 'b' => 'B'])->multiple(),
        ])->statePath('data');
    }
}

class RenderSelectWithClosureMultiple extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('categories')->options(['a' => 'A', 'b' => 'B'])->multiple(static fn (): bool => true),
        ])->statePath('data');
    }
}

class RenderSelectWithSearchable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('category')->options(['a' => 'A', 'b' => 'B'])->searchable(),
        ])->statePath('data');
    }
}

class RenderSelectWithBoolean extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Select::make('active')->boolean()])->statePath('data');
    }
}

class RenderSelectWithBooleanCustomLabels extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('active')->boolean(trueLabel: 'Enabled', falseLabel: 'Disabled'),
        ])->statePath('data');
    }
}

class RenderSelectWithBooleanCustomPlaceholder extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('active')->boolean(placeholder: 'Choose...'),
        ])->statePath('data');
    }
}

class RenderSelectWithReorderable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('tags')->options(['a' => 'A', 'b' => 'B'])->multiple()->reorderable(),
        ])->statePath('data');
    }
}

class RenderSelectWithClosureReorderable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('tags')->options(['a' => 'A', 'b' => 'B'])->multiple()->reorderable(static fn (): bool => true),
        ])->statePath('data');
    }
}

class RenderSelectWithPosition extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('category')->options(['a' => 'A'])->searchable()->position('bottom'),
        ])->statePath('data');
    }
}

class RenderSelectWithClosurePosition extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('category')->options(['a' => 'A'])->searchable()->position(static fn (): string => 'above'),
        ])->statePath('data');
    }
}

class RenderSelectWithNoWrapOptionLabels extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('category')->options(['a' => 'A'])->searchable()->wrapOptionLabels(false),
        ])->statePath('data');
    }
}

class RenderSelectWithDynamicOptions extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('category')->options(['a' => 'A'])->searchable()->dynamicOptions(),
        ])->statePath('data');
    }
}

class RenderSelectWithClosureDynamicOptions extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('category')->options(['a' => 'A'])->searchable()->dynamicOptions(static fn (): bool => true),
        ])->statePath('data');
    }
}

class RenderSelectWithMaxItemsMessage extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('tags')->options(['a' => 'A', 'b' => 'B'])->multiple()->maxItemsMessage('Too many items'),
        ])->statePath('data');
    }
}

class RenderSelectWithClosureMaxItemsMessage extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('tags')->options(['a' => 'A'])->multiple()->maxItemsMessage(static fn (): string => 'Too many!'),
        ])->statePath('data');
    }
}

class RenderSelectWithClosureOptionsLimit extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('category')->options(['a' => 'A'])->searchable()->optionsLimit(static fn (): int => 200),
        ])->statePath('data');
    }
}

class RenderSelectWithDisabledOption extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('status')->options(['active' => 'Active', 'archived' => 'Archived'])
                ->disableOptionWhen(static fn (string $value): bool => $value === 'archived'),
        ])->statePath('data');
    }
}

class RenderSelectWithAllowHtml extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('category')->options(['a' => '<b>Bold</b>'])->allowHtml(),
        ])->statePath('data');
    }
}

class RenderSelectWithNonNative extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('category')->options(['a' => 'A', 'b' => 'B'])->native(false),
        ])->statePath('data');
    }
}

class RenderSelectWithStaticNonNativeOptions extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('category')
                ->options(['electronics' => 'Electronics', 'clothing' => 'Clothing'])
                ->native(false),
        ])->statePath('data');
    }
}

class RenderSearchableSelectWithClosureOptions extends Livewire
{
    public static int $optionsEvaluations = 0;

    public function form(Schema $form): Schema
    {
        return $form->schema([
            TextInput::make('note'),
            Select::make('category')
                ->options(static function (): array {
                    self::$optionsEvaluations++;

                    return ['electronics' => 'Electronics', 'clothing' => 'Clothing'];
                })
                ->getSearchResultsUsing(static fn (string $search): array => [])
                ->disableOptionWhen(static fn (string $value): bool => false)
                ->searchable(),
        ])->statePath('data');
    }
}

class RenderSearchableSelectWithClosureOptionsAndState extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('category')
                ->options(static fn (): array => ['electronics' => 'Electronics', 'clothing' => 'Clothing'])
                ->default('clothing')
                ->searchable(),
        ])->statePath('data');
    }
}

class RenderMultipleSelectWithClosureOptionsAndState extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('categories')
                ->options(static fn (): array => ['electronics' => 'Electronics', 'clothing' => 'Clothing', 'books' => 'Books'])
                ->default(['clothing', 'books'])
                ->multiple(),
        ])->statePath('data');
    }
}

class RenderSelectWithCreateOptionForm extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('category')
                ->options(['a' => 'A'])
                ->searchable()
                ->createOptionForm([TextInput::make('name')]),
        ])->statePath('data');
    }
}

class RenderSelectWithEditOptionForm extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('category')
                ->options(['a' => 'A'])
                ->searchable()
                ->editOptionForm([TextInput::make('name')]),
        ])->statePath('data');
    }
}

class RenderSelectWithGroupedOptions extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('product')->options([
                'Electronics' => ['phone' => 'Phone', 'laptop' => 'Laptop'],
                'Clothing' => ['shirt' => 'Shirt'],
            ]),
        ])->statePath('data');
    }
}

class RenderSelectWithPlaceholder extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Select::make('category')
                ->options(['a' => 'A', 'b' => 'B'])
                ->placeholder('Select an option...'),
        ])->statePath('data');
    }
}

class TestSelectWithBelongsToManyAndPivotData extends Component implements HasActions, HasSchemas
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
                Select::make('teams')
                    ->relationship('teams', 'name')
                    ->multiple()
                    ->preload()
                    ->pivotData(['role' => 'editor']),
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

class SelectWithHasOneRelationship extends Component implements HasActions, HasSchemas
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
                Select::make('publishedPost')
                    ->relationship('publishedPost', 'title')
                    ->preload(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class SelectWithHasManyRelationshipAndModifyQuery extends Component implements HasActions, HasSchemas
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
                Select::make('posts')
                    ->relationship(
                        'posts',
                        'title',
                        modifyQueryUsing: function ($query) {
                            (static::$onModify)?->__invoke();

                            return $query;
                        },
                    )
                    ->multiple()
                    ->preload(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class SelectWithCreateOptionFormAndCustomOwnerKey extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public Post $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('rating')
                    ->relationship('activeAuthorByScore', 'name')
                    ->createOptionForm([
                        TextInput::make('name'),
                        TextInput::make('email'),
                        TextInput::make('password'),
                        TextInput::make('status'),
                        TextInput::make('score'),
                    ]),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->record->update($this->form->getState());
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class SelectWithCreateOptionFormAndCustomRelatedKey extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public Ticket $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('usersByScore')
                    ->relationship('usersByScore', 'name')
                    ->multiple()
                    ->createOptionForm([
                        TextInput::make('name'),
                        TextInput::make('email'),
                        TextInput::make('password'),
                        TextInput::make('score'),
                    ]),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
        $this->form->saveRelationships();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class SelectWithHasManyThroughRelationship extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public $data = [];

    public Team $record;

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('posts')
                    ->relationship('posts', 'title')
                    ->multiple()
                    ->preload(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class SelectWithBelongsToThroughRelationship extends Component implements HasActions, HasSchemas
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
                Select::make('company')
                    ->relationship('company', 'name')
                    ->preload(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class SelectWithBelongsToManyRelationshipAndExplicitLimit extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('teams')
                    ->relationship(
                        'teams',
                        'name',
                        modifyQueryUsing: fn ($query) => $query->limit(2),
                    )
                    ->searchable()
                    ->multiple(),
            ])
            ->model(User::class)
            ->statePath('data');
    }
}

class SelectWithBelongsToManyRelationshipAndExistingOrder extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('teams')
                    ->relationship(
                        'teams',
                        'name',
                        modifyQueryUsing: fn ($query) => $query->orderBy('name', 'desc'),
                    )
                    ->searchable()
                    ->multiple(),
            ])
            ->model(User::class)
            ->statePath('data');
    }
}

class SelectWithBelongsToManyRelationshipAndOptionLabelFromRecord extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Select::make('teams')
                    ->relationship('teams', 'name')
                    ->getOptionLabelFromRecordUsing(fn (Team $record): string => "Custom: {$record->name}")
                    ->searchable()
                    ->multiple(),
            ])
            ->model(User::class)
            ->statePath('data');
    }
}

class SelectWithJsonPathTitleAttribute extends Component implements HasActions, HasSchemas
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
                Select::make('posts')
                    ->relationship('posts', 'json->title')
                    ->searchable()
                    ->multiple(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class SelectCategoryWithStringKey extends Model
{
    public $incrementing = false;

    protected $table = 'select_categories';

    protected $keyType = 'string';

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}
