<?php

namespace Filament\Tests\Tables\Columns;

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Table;
use Filament\Tests\Fixtures\Livewire\TicketDepartmentsReorderableTable;
use Filament\Tests\Fixtures\Models\Department;
use Filament\Tests\Fixtures\Models\DepartmentTicket;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Fixtures\Pages\ColumnsBrowserTest;
use Filament\Tests\Tables\TestCase;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

use function Filament\Tests\livewire;

uses(TestCase::class);

it('persists boolean changes through `updateTableColumnState()` and rejects validation and disabled updates', function (string $columnName): void {
    $post = Post::factory()->create(['is_published' => false, 'json' => ['approved' => false]]);
    $component = livewire(ColumnsBrowserTest::class, ['editableColumns' => true]);

    foreach ([true, false] as $state) {
        $component->call('updateTableColumnState', $columnName, (string) $post->getKey(), $state)
            ->assertReturned($state);

        expect(data_get($post->fresh(), $columnName))->toBe($state);
    }

    $component->set('saveScenario', 'validation')
        ->call('updateTableColumnState', $columnName, (string) $post->getKey(), true);

    expect($component->effects['returns'][0])->toHaveKey('error')
        ->and(data_get($post->fresh(), $columnName))->toBeFalse();

    $component->set('saveScenario', 'disabled')
        ->call('updateTableColumnState', $columnName, (string) $post->getKey(), true)
        ->assertReturned(['error' => __('filament-tables::table.columns.editable.unavailable')]);

    expect(data_get($post->fresh(), $columnName))->toBeFalse();
})->with(['is_published', 'json.approved']);

it('preserves leading acronyms in the default validation attribute', function (): void {
    $column = TextInputColumn::make('url')->label('URL');

    expect($column->getValidationAttribute())->toBe('URL');
});

it('rejects inline edits in `readOnly()` mode and restores editing when it becomes false', function (string $columnName, mixed $state): void {
    $post = Post::factory()->create(['is_published' => false, 'json' => ['approved' => false], 'title' => 'Original title', 'rating' => 1]);
    $originalState = data_get($post, $columnName);

    $component = livewire(ColumnsBrowserTest::class, ['editableColumns' => true, 'readOnly' => true])
        ->assertTableColumnDisabled($columnName, $post)
        ->call('updateTableColumnState', $columnName, (string) $post->getKey(), $state)
        ->assertReturned(['error' => __('filament-tables::table.columns.editable.unavailable')]);

    expect(data_get($post->fresh(), $columnName))->toBe($originalState);

    $component->set('readOnly', false)
        ->assertTableColumnEnabled($columnName, $post)
        ->call('updateTableColumnState', $columnName, (string) $post->getKey(), $state);

    expect(data_get($post->fresh(), $columnName))->toBe($state);
})->with([
    'checkbox' => ['is_published', true],
    'toggle' => ['json.approved', true],
    'text input' => ['title', 'Changed title'],
    'select' => ['rating', 2],
]);

it('renders the configured cells instead of the whole table after `updateTableColumnState()`', function (string $saveScenario, array $expectedPartiallyRenderedColumns): void {
    if ($saveScenario === 'partial-row-loop') {
        Post::factory()->count(4)->create();
    }

    $post = Post::factory()->create(['title' => 'Original title', 'rating' => 1]);

    if ($saveScenario === 'partial-row-loop') {
        Post::factory()->count(3)->create();
    }

    $component = livewire(ColumnsBrowserTest::class, ['editableColumns' => true, 'saveScenario' => $saveScenario]);

    if ($saveScenario === 'partial-row-loop') {
        $component->call('setPage', 2);
    }

    $component->call('updateTableColumnState', 'title', (string) $post->getKey(), 'mixedCase');

    $expectedPartialNames = array_map(
        fn (string $columnName): string => "table.record.{$post->getKey()}.column.{$columnName}",
        $expectedPartiallyRenderedColumns,
    );

    expect($post->fresh())->title->toBe('MIXEDCASE')->rating->toBe(2)
        ->and($component->effects)->not->toHaveKey('html')
        ->and(array_keys($component->effects['partials']))->toBe($expectedPartialNames)
        ->and($component->effects['partials']["table.record.{$post->getKey()}.column.title"])->toContain('value="MIXEDCASE"');

    $partials = $component->effects['partials'];

    if ($saveScenario === 'partial-row-loop') {
        expect($partials["table.record.{$post->getKey()}.column.position"])
            ->toContain('data-row-index="1"', 'data-row-remaining="1"');
    }

    // The full table renders the same cell HTML, so the partial can replace the cell in place.
    $component->call('$refresh');

    foreach ($partials as $partialHtml) {
        expect($component->effects['html'])->toContain(trim($partialHtml));
    }
})->with([
    '`partiallyRenderAfterStateUpdated()`' => ['partial', ['title']],
    '`partiallyRenderColumnsAfterStateUpdated()`' => ['partial-columns', ['title', 'rating']],
    '`partiallyRenderColumnsAfterStateUpdated()` with `rowIndex()`' => ['partial-row-loop', ['title', 'position']],
]);

it('renders the whole table after `updateTableColumnState()` by default', function (): void {
    $post = Post::factory()->create(['title' => 'Original title']);
    $component = livewire(ColumnsBrowserTest::class, ['editableColumns' => true])
        ->call('updateTableColumnState', 'title', (string) $post->getKey(), 'Updated title');

    expect($component->effects['html'])->toContain('value="Updated title"')->not->toContain('wire:partial="table.record.')
        ->and($component->effects['partials'] ?? [])->toBe([]);
});

it('refreshes query-dependent summaries after a partially rendered edit changes their values', function (): void {
    $post = Post::factory()->create(['title' => 'Original title', 'rating' => 1]);

    Sum::configureUsing(
        fn (Sum $summarizer) => $summarizer->visible(fn (Builder $query): bool => $query->exists()),
        during: function () use ($post): void {
            $component = livewire(ColumnsBrowserTest::class, ['editableColumns' => true, 'saveScenario' => 'partial-summary'])
                ->call('updateTableColumnState', 'title', (string) $post->getKey(), 'Updated title');

            expect($post->fresh()->rating)->toBe(2)
                ->and($component->effects)->toHaveKey('html')
                ->and($component->effects['html'])->toContain('rating-total')
                ->and($component->effects['partials'] ?? [])->toBe([]);
        },
    );
});

it('encodes the record key and column name in `getTableCellPartialName()` without collisions', function (): void {
    $getPartialName = fn (string $recordKey, string $columnName): string => TextInputColumn::make($columnName)
        ->recordKey($recordKey)
        ->getTableCellPartialName();

    expect($getPartialName('1', 'title'))->toBe('table.record.1.column.title')
        ->and($getPartialName("a'b", 'title'))->not->toBe($getPartialName('ab', 'title'))
        ->and($getPartialName('1.column.a', 'b'))->not->toBe($getPartialName('1', 'a.column.b'))
        ->and($getPartialName('"<a\\b>`', 'author.name'))->toMatch('/^[\w.%~-]+$/');
});

describe('pivot attributes', function (): void {
    beforeEach(function (): void {
        $this->ticket = Ticket::factory()->create();
        $this->department = Department::factory()->create(['created_at' => '2026-01-01 00:00:00']);
        $this->ticket->departments()->attach($this->department, ['quantity' => 3, 'created_at' => '2026-02-02 00:00:00']);
        $this->otherDepartment = Department::factory()->create();
        $this->ticket->departments()->attach($this->otherDepartment, ['quantity' => 5]);
    });

    it('displays the pivot attribute that it saves when the related table has a column with the same name', function (string $columnName, bool $hasPivotModel, bool $hasDuplicates): void {
        $recordKey = $hasDuplicates
            ? DB::table('department_ticket')->where('department_id', $this->department->getKey())->value('id')
            : $this->department->getKey();

        $component = livewire(TestTableWithEditablePivotColumn::class, [
            'ticketKey' => $this->ticket->getKey(),
            'columnName' => $columnName,
            'hasPivotModel' => $hasPivotModel,
            'duplicates' => $hasDuplicates,
        ])
            ->assertTableColumnStateSet($columnName, Carbon::parse('2026-02-02'), $recordKey)
            ->call('updateTableColumnState', $columnName, (string) $recordKey, '2026-03-03 00:00:00')
            ->assertReturned('2026-03-03 00:00:00')
            ->assertTableColumnStateSet($columnName, Carbon::parse('2026-03-03'), $recordKey);

        expect($component->effects['html'])->toContain('2026-03-03 00:00:00')
            ->and((string) $this->department->fresh()->created_at)->toBe('2026-01-01 00:00:00')
            ->and((string) $this->ticket->departments()->find($this->department)->pivot->created_at)->toBe('2026-03-03 00:00:00');
    })->with([
        'column name' => 'created_at',
        'column name with the pivot accessor' => 'attachment.created_at',
    ])->with([
        'default pivot' => false,
        'pivot model' => true,
    ])->with([
        'unique records' => false,
        'duplicate records' => true,
    ]);

    it('saves a pivot attribute when the column name contains the pivot accessor', function (bool $hasPivotModel): void {
        livewire(TestTableWithEditablePivotColumn::class, [
            'ticketKey' => $this->ticket->getKey(),
            'columnName' => 'attachment.quantity',
            'hasPivotModel' => $hasPivotModel,
        ])
            ->assertTableColumnStateSet('attachment.quantity', 3, $this->department)
            ->call('updateTableColumnState', 'attachment.quantity', (string) $this->department->getKey(), 9)
            ->assertReturned(9)
            ->assertTableColumnStateSet('attachment.quantity', 9, $this->department);

        expect(DB::table('department_ticket')->orderBy('id')->pluck('quantity')->map(static fn ($quantity): int => (int) $quantity)->all())->toBe([9, 5]);
    })->with([
        'default pivot' => false,
        'pivot model' => true,
    ]);

    it('displays the attribute of the related record when `updateStateUsing()` saves it instead of the pivot attribute', function (): void {
        livewire(TestTableWithEditablePivotColumn::class, [
            'ticketKey' => $this->ticket->getKey(),
            'columnName' => 'created_at',
            'savesRelatedRecord' => true,
        ])
            ->assertTableColumnStateSet('created_at', Carbon::parse('2026-01-01'), $this->department)
            ->call('updateTableColumnState', 'created_at', (string) $this->department->getKey(), '2026-03-03 00:00:00')
            ->assertTableColumnStateSet('created_at', Carbon::parse('2026-03-03'), $this->department);
    });

    it('uses the casts of the record when only the pivot table has the column', function (): void {
        livewire(TestTableWithEditablePivotColumn::class, [
            'ticketKey' => $this->ticket->getKey(),
            'columnName' => 'quantity',
            'recordCasts' => ['quantity' => 'decimal:2'],
        ])->assertSeeHtml('3.00');
    });

    it('displays the attribute of the record when the query does not select it for the pivot', function (): void {
        livewire(TestTableWithEditablePivotColumn::class, [
            'ticketKey' => $this->ticket->getKey(),
            'columnName' => 'quantity',
            'selectedColumns' => ['departments.*', 'department_ticket.quantity'],
        ])->assertTableColumnStateSet('quantity', 3, $this->department);
    });

    it('displays and saves an attribute of the related record that is not a pivot attribute', function (): void {
        livewire(TestTableWithEditablePivotColumn::class, ['ticketKey' => $this->ticket->getKey(), 'columnName' => 'name'])
            ->assertTableColumnStateSet('name', $this->department->name, $this->department)
            ->call('updateTableColumnState', 'name', (string) $this->department->getKey(), 'Renamed')
            ->assertTableColumnStateSet('name', 'Renamed', $this->department);

        expect($this->department->fresh()->name)->toBe('Renamed');
    });
});

describe('authorization', function (): void {
    beforeEach(function (): void {
        $this->actingAs(User::factory()->create());

        Gate::define('updatePublishedPost', fn (User $user, Post $post): bool => (bool) $post->is_published);
        Gate::define('denyPost', fn (User $user, Post $post): Response => Response::deny('Nope.'));
    });

    it('allows updating editable columns without `authorize()`', function (string $columnName): void {
        $post = Post::factory()->create(['is_published' => false]);

        livewire(TestTableWithAuthorizedEditableColumns::class, ['authorizationMode' => 'none'])
            ->assertTableColumnEnabled($columnName, $post);
    })->with(['is_published_toggle', 'is_published_checkbox', 'title', 'rating']);

    it('does not apply a default policy check outside of resources', function (): void {
        $post = Post::factory()->create();

        livewire(TestTableWithAuthorizedEditableColumns::class, ['authorizationMode' => 'none'])
            ->assertTableColumnEnabled('is_published_toggle', $post)
            ->call('updateTableColumnState', 'is_published_toggle', (string) $post->getKey(), false);

        expect($post->fresh()->is_published)->toBeFalse();
    });

    it('denies the default `update` ability when no policy or gate is defined', function (string $columnName): void {
        $post = Post::factory()->create();

        livewire(TestTableWithAuthorizedEditableColumns::class, ['authorizationMode' => 'default'])
            ->assertTableColumnDisabled($columnName, $post);
    })->with(['is_published_toggle', 'is_published_checkbox', 'title', 'rating']);

    it('can opt each editable column type into authorization globally using `configureUsing()`', function (string $columnClass): void {
        Gate::define('update', fn (User $user, Post $post): bool => (bool) $post->is_published);

        $published = Post::factory()->create(['is_published' => true]);
        $draft = Post::factory()->create(['is_published' => false]);

        $columnClass::configureUsing(
            fn (Column $column) => $column->authorize(),
            during: function () use ($columnClass, $published, $draft): void {
                expect($columnClass::make('title')->record($published)->isDisabled())->toBeFalse()
                    ->and($columnClass::make('title')->record($draft)->isDisabled())->toBeTrue()
                    ->and($columnClass::make('title')->authorize(true)->record($draft)->isDisabled())->toBeFalse()
                    ->and($columnClass::make('title')->authorize(null)->record($draft)->isDisabled())->toBeFalse()
                    ->and($columnClass::make('title')->authorize('denyPost')->record($published)->isDisabled())->toBeTrue()
                    ->and($columnClass::make('title')->authorize(true)->disabled()->record($published)->isDisabled())->toBeTrue();
            },
        );

        expect($columnClass::make('title')->record($draft)->isDisabled())->toBeFalse();
    })->with([
        Tables\Columns\ToggleColumn::class,
        Tables\Columns\CheckboxColumn::class,
        TextInputColumn::class,
        Tables\Columns\SelectColumn::class,
    ]);

    it('checks a custom gate ability against the record', function (string $columnName): void {
        $published = Post::factory()->create(['is_published' => true]);
        $draft = Post::factory()->create(['is_published' => false]);

        livewire(TestTableWithAuthorizedEditableColumns::class, ['authorizationMode' => 'ability'])
            ->assertTableColumnEnabled($columnName, $published)
            ->assertTableColumnDisabled($columnName, $draft);
    })->with(['is_published_toggle', 'is_published_checkbox', 'title', 'rating']);

    it('checks a custom gate ability against an array record', function (string $columnClass): void {
        Gate::define('updateArrayRecord', fn (User $user, array $record): bool => $record['is_published']);

        $column = $columnClass::make('title')->authorize('updateArrayRecord');

        $column->record(['title' => 'Published', 'is_published' => true]);

        expect($column->isDisabled())->toBeFalse();

        $column->record(['title' => 'Draft', 'is_published' => false]);

        expect($column->isDisabled())->toBeTrue();
    })->with([
        Tables\Columns\ToggleColumn::class,
        Tables\Columns\CheckboxColumn::class,
        TextInputColumn::class,
        Tables\Columns\SelectColumn::class,
    ]);

    it('accepts a backed enum as the ability', function (): void {
        $published = Post::factory()->create(['is_published' => true]);
        $draft = Post::factory()->create(['is_published' => false]);

        livewire(TestTableWithAuthorizedEditableColumns::class, ['authorizationMode' => 'enum'])
            ->assertTableColumnEnabled('title', $published)
            ->assertTableColumnDisabled('title', $draft);
    });

    it('accepts a static boolean', function (string $authorizationMode, bool $isEnabled): void {
        $post = Post::factory()->create();

        livewire(TestTableWithAuthorizedEditableColumns::class, ['authorizationMode' => $authorizationMode])
            ->{$isEnabled ? 'assertTableColumnEnabled' : 'assertTableColumnDisabled'}('title', $post);
    })->with([
        'true' => ['true', true],
        'false' => ['false', false],
    ]);

    it('accepts a closure returning a boolean with the record injected', function (): void {
        $published = Post::factory()->create(['is_published' => true]);
        $draft = Post::factory()->create(['is_published' => false]);

        livewire(TestTableWithAuthorizedEditableColumns::class, ['authorizationMode' => 'closure-bool'])
            ->assertTableColumnEnabled('title', $published)
            ->assertTableColumnDisabled('title', $draft);
    });

    it('accepts a closure returning a response', function (string $authorizationMode, bool $isEnabled): void {
        $post = Post::factory()->create();

        livewire(TestTableWithAuthorizedEditableColumns::class, ['authorizationMode' => $authorizationMode])
            ->{$isEnabled ? 'assertTableColumnEnabled' : 'assertTableColumnDisabled'}('title', $post);
    })->with([
        'allowed' => ['closure-allow', true],
        'denied' => ['closure-deny', false],
    ]);

    it('exposes the authorization response from the column', function (): void {
        $post = Post::factory()->create();

        $column = livewire(TestTableWithAuthorizedEditableColumns::class, ['authorizationMode' => 'gate-deny'])
            ->instance()
            ->getTable()
            ->getColumn('title')
            ->record($post);

        $response = $column->getAuthorizationResponse();

        expect($response->denied())->toBeTrue()
            ->and($response->message())->toBe('Nope.')
            ->and($column->isAuthorized())->toBeFalse()
            ->and($column->isDisabled())->toBeTrue();
    });

    it('is not disabled by authorization when there is no record', function (): void {
        $column = livewire(TestTableWithAuthorizedEditableColumns::class, ['authorizationMode' => 'false'])
            ->instance()
            ->getTable()
            ->getColumn('title');

        expect($column->isDisabled())->toBeFalse();
    });

    it('is still disabled by `disabled()` when authorized', function (): void {
        $post = Post::factory()->create();

        livewire(TestTableWithAuthorizedEditableColumns::class, ['authorizationMode' => 'true', 'shouldDisableColumns' => true])
            ->assertTableColumnDisabled('title', $post);
    });

    it('rejects state updates on the server when unauthorized', function (string $columnName, mixed $state, string $attributeName): void {
        $draft = Post::factory()->create(['is_published' => false, 'title' => 'Original', 'rating' => 1]);
        $originalState = $draft->getAttribute($attributeName);

        livewire(TestTableWithAuthorizedEditableColumns::class, ['authorizationMode' => 'ability'])
            ->call('updateTableColumnState', $columnName, (string) $draft->getKey(), $state)
            ->assertReturned(['error' => __('filament-tables::table.columns.editable.unavailable')]);

        expect($draft->fresh()->getAttribute($attributeName))->toBe($originalState);
    })->with([
        'toggle' => ['is_published_toggle', true, 'is_published'],
        'checkbox' => ['is_published_checkbox', true, 'is_published'],
        'text input' => ['title', 'Changed', 'title'],
        'select' => ['rating', '2', 'rating'],
    ]);

    it('denies the default `update` ability when the gate denies it', function (): void {
        Gate::define('update', fn (User $user, Post $post): bool => (bool) $post->is_published);

        $published = Post::factory()->create(['is_published' => true]);
        $draft = Post::factory()->create(['is_published' => false]);

        livewire(TestTableWithAuthorizedEditableColumns::class, ['authorizationMode' => 'default'])
            ->assertTableColumnEnabled('title', $published)
            ->assertTableColumnDisabled('title', $draft);
    });

    it('keeps the denial message from a closure response', function (): void {
        $post = Post::factory()->create();

        $column = livewire(TestTableWithAuthorizedEditableColumns::class, ['authorizationMode' => 'closure-deny-message'])
            ->instance()
            ->getTable()
            ->getColumn('title')
            ->record($post);

        expect($column->getAuthorizationResponse()->message())->toBe('Not allowed.')
            ->and($column->isDisabled())->toBeTrue();
    });

    it('saves state updates on the server for each editable column type when authorized', function (string $columnName, mixed $state, string $attributeName, mixed $expectedState): void {
        $published = Post::factory()->create(['is_published' => true, 'title' => 'Original', 'rating' => 1]);

        livewire(TestTableWithAuthorizedEditableColumns::class, ['authorizationMode' => 'ability'])
            ->call('updateTableColumnState', $columnName, (string) $published->getKey(), $state);

        expect($published->fresh()->getAttribute($attributeName))->toEqual($expectedState);
    })->with([
        'toggle' => ['is_published_toggle', false, 'is_published', false],
        'checkbox' => ['is_published_checkbox', false, 'is_published', false],
        'text input' => ['title', 'Changed', 'title', 'Changed'],
        'select' => ['rating', '2', 'rating', 2],
    ]);

    it('removes authorization when `authorize(null)` is used', function (string $columnName): void {
        $post = Post::factory()->create();

        livewire(TestTableWithAuthorizedEditableColumns::class, ['authorizationMode' => 'reset'])
            ->assertTableColumnEnabled($columnName, $post);
    })->with(['is_published_toggle', 'is_published_checkbox', 'title', 'rating']);

    it('casts non-boolean closure results', function (string $authorizationMode, bool $isEnabled): void {
        $post = Post::factory()->create();

        livewire(TestTableWithAuthorizedEditableColumns::class, ['authorizationMode' => $authorizationMode])
            ->{$isEnabled ? 'assertTableColumnEnabled' : 'assertTableColumnDisabled'}('title', $post);
    })->with([
        'null' => ['closure-null', false],
        'truthy' => ['closure-truthy', true],
    ]);
});

describe('browser interactions', function (): void {
    beforeEach(function (): void {
        Artisan::call('filament:assets');

        $this->actingAs(User::factory()->create());
    });

    it('disables every inline editing control in `readOnly()` mode', function (): void {
        Post::factory()->create(['is_published' => false, 'title' => 'Read-only post', 'rating' => 1, 'content' => 'draft', 'json' => ['approved' => false, 'status' => 'draft']]);

        $page = visit('/columns-browser-test?editableColumns=1&readOnly=1');

        foreach ([
            'is_published' => 'input[type="checkbox"]',
            'json-approved' => '[role="switch"]',
            'title' => 'input:not([type="hidden"])',
            'rating' => 'select',
            'content' => '[role="combobox"]',
            'json-status' => 'button[aria-haspopup="listbox"]',
        ] as $name => $controlSelector) {
            $page->assertDisabled('[data-testid="editable-' . $name . '"] ' . $controlSelector);
        }

        $page->assertNoAccessibilityIssues()
            ->assertNoSmoke();

        $page->inDarkMode()->assertNoAccessibilityIssues();
    });

    it('describes validation errors at the focus owner and clears them on correction', function (): void {
        $post = Post::factory()->create();

        foreach ([false, true] as $isDarkMode) {
            $post->refresh()->update(['is_published' => false, 'title' => 'Draft title', 'rating' => 1, 'content' => 'draft', 'json' => ['approved' => false, 'status' => 'draft']]);
            $page = visit('/columns-browser-test?editableColumns=1&saveScenario=validation');

            if ($isDarkMode) {
                $page = $page->inDarkMode();
            }

            foreach ([
                'is_published' => 'input[type="checkbox"]',
                'json-approved' => '[role="switch"]',
                'title' => 'input:not([type="hidden"])',
                'rating' => 'select',
                'content' => '[role="combobox"]',
                'json-status' => 'button[aria-haspopup="listbox"]',
            ] as $name => $controlSelector) {
                $column = '[data-testid="editable-' . $name . '"]';
                $control = $column . ' ' . $controlSelector;

                if ($name === 'title') {
                    $page->assertValue($control, 'Draft title')
                        ->fill($control, 'Updated title')->keys($control, 'Tab');
                } elseif ($name === 'rating') {
                    $page->select($control, '2');
                } elseif ($name === 'content') {
                    $page->keys($control, ['Enter', 'ArrowDown', 'Enter']);
                } elseif ($name === 'json-status') {
                    $page->click($control)->fill($column . ' input[role="combobox"]', 'pub')
                        ->keys($column . ' input[role="combobox"]', ['ArrowDown', 'Enter']);
                } else {
                    $page->click($control);
                }

                $page->assertAttribute($control, 'aria-invalid', 'true');

                if ($isDarkMode) {
                    continue;
                }

                $encodedControl = json_encode($control);
                $page->assertScript(<<<JS
                        (() => {
                            const control = document.querySelector({$encodedControl})
                            return control.getAttribute('aria-describedby').split(' ').some(id => {
                                const description = document.getElementById(id)
                                return description?.checkVisibility() && description.textContent.trim() !== '' && id !== 'editable-column-help'
                            })
                        })()
                        JS, true);

                if ($name !== 'json-approved') {
                    $page->assertAttributeContains($control, 'aria-describedby', 'editable-column-help');
                }
            }

            if ($isDarkMode) {
                $page->assertNoAccessibilityIssues();

                continue;
            }

            expect($post->fresh())->is_published->toBeFalse()->title->toBe('Draft title')->rating->toBe(1)->content->toBe('draft');
            expect($post->fresh()->json)->approved->toBeFalse()->status->toBe('draft');

            $page->assertNoAccessibilityIssues()
                ->fill('[data-testid="editable-title"] input:not([type="hidden"])', 'Corrected title')
                ->keys('[data-testid="editable-title"] input:not([type="hidden"])', 'Tab')
                ->assertValue('[data-testid="editable-title"] input:not([type="hidden"])', 'CORRECTED TITLE')
                ->assertAttributeMissing('[data-testid="editable-title"] input:not([type="hidden"])', 'aria-invalid')
                ->assertAttributeMissing('[data-testid="editable-title"] input:not([type="hidden"])', 'aria-busy')
                ->assertAttributeContains('[data-testid="editable-title"] input:not([type="hidden"])', 'aria-describedby', 'editable-column-help')
                ->assertNoSmoke();

            expect($post->fresh()->title)->toBe('CORRECTED TITLE');
        }
    });

    it('displays persisted state after save hooks and `void` callbacks', function (string $scenario, string $expectedState): void {
        $post = Post::factory()->create(['title' => 'Original title']);

        $page = visit('/columns-browser-test?editableColumns=1&saveScenario=' . $scenario);

        $control = '[data-testid="editable-title"] input:not([type="hidden"])';
        $page->assertValue($control, 'Original title')
            ->fill($control, 'mixedCase')
            ->keys($control, 'Tab')
            ->assertValue($control, $expectedState)
            ->assertAttributeMissing($control, 'aria-busy')
            ->assertNoSmoke();

        expect($post->fresh()->title)->toBe($expectedState);

        if ($scenario === 'partial-summary') {
            $page->assertSeeIn('[data-testid="rating-total"]', '2');
        }
    })->with([
        'normalization' => ['normalize', 'MIXEDCASE'],
        'custom records' => ['custom-records', 'MIXEDCASE'],
        'summary fallback' => ['partial-summary', 'MIXEDCASE'],
    ]);

    it('updates partially rendered cells without rendering the rest of the table', function (string $scenario): void {
        $post = Post::factory()->create(['title' => 'Original title', 'rating' => 1]);

        $page = visit('/columns-browser-test?editableColumns=1&saveScenario=' . $scenario);

        // Rendering the whole table would morph this cell and remove the attribute added in the browser.
        $page->script(<<<'JS'
            document.querySelector('[data-testid="editable-is_published"]').closest('td').setAttribute('data-testid', 'unrendered-cell')
            JS);

        $control = '[data-testid="editable-title"] input:not([type="hidden"])';
        $page->assertValue($control, 'Original title')
            ->fill($control, 'mixedCase')
            ->keys($control, 'Tab')
            ->assertValue($control, 'MIXEDCASE')
            ->assertAttributeMissing($control, 'aria-busy')
            ->assertPresent('[data-testid="unrendered-cell"]')
            ->assertNoSmoke();

        expect($post->fresh())->title->toBe('MIXEDCASE')->rating->toBe(2);

        if ($scenario === 'partial-row-loop') {
            $page->assertSeeIn('[data-testid="editable-position"]', '1');
        } else {
            $page->assertValue('[data-testid="editable-rating"] select', '2');
        }
    })->with(['partial-columns', 'partial-row-loop']);
});

enum EditableColumnAbility: string
{
    case UpdatePublishedPost = 'updatePublishedPost';
}

class TestTableWithAuthorizedEditableColumns extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public string $authorizationMode = 'none';

    public bool $shouldDisableColumns = false;

    public function table(Table $table): Table
    {
        return $table
            ->query(Post::query())
            ->columns([
                $this->configureColumn(Tables\Columns\ToggleColumn::make('is_published_toggle')
                    ->getStateUsing(fn (Post $record): bool => (bool) $record->is_published)
                    ->updateStateUsing(fn (Post $record, mixed $state) => $record->update(['is_published' => (bool) $state]))),
                $this->configureColumn(Tables\Columns\CheckboxColumn::make('is_published_checkbox')
                    ->getStateUsing(fn (Post $record): bool => (bool) $record->is_published)
                    ->updateStateUsing(fn (Post $record, mixed $state) => $record->update(['is_published' => (bool) $state]))),
                $this->configureColumn(TextInputColumn::make('title')),
                $this->configureColumn(Tables\Columns\SelectColumn::make('rating')->options([1 => 'Low', 2 => 'High'])),
            ]);
    }

    protected function configureColumn(Column $column): Column
    {
        $column->disabled($this->shouldDisableColumns);

        return match ($this->authorizationMode) {
            'none' => $column,
            'default' => $column->authorize(),
            'ability' => $column->authorize('updatePublishedPost'),
            'enum' => $column->authorize(EditableColumnAbility::UpdatePublishedPost),
            'gate-deny' => $column->authorize('denyPost'),
            'true' => $column->authorize(true),
            'false' => $column->authorize(false),
            'closure-bool' => $column->authorize(fn (Post $record): bool => (bool) $record->is_published),
            'closure-allow' => $column->authorize(fn (): Response => Response::allow()),
            'closure-deny' => $column->authorize(fn (): Response => Response::deny()),
            'closure-deny-message' => $column->authorize(fn (): Response => Response::deny('Not allowed.')),
            'closure-null' => $column->authorize(fn () => null),
            'closure-truthy' => $column->authorize(fn (): int => 1),
            'reset' => $column->authorize(false)->authorize(null),
        };
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class TestTableWithEditablePivotColumn extends TicketDepartmentsReorderableTable
{
    public string $columnName;

    public bool $hasPivotModel = false;

    public bool $savesRelatedRecord = false;

    /**
     * @var array<string, string>
     */
    public array $recordCasts = [];

    /**
     * @var array<string>
     */
    public array $selectedColumns = [];

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->relationship(function (): BelongsToMany {
                $relationship = Ticket::findOrFail($this->ticketKey)
                    ->belongsToMany(Department::class)
                    ->withPivot(['id', 'quantity'])
                    ->withTimestamps()
                    ->as('attachment');

                return $this->hasPivotModel ? $relationship->using(DepartmentTicket::class) : $relationship;
            })
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->withCasts($this->recordCasts)
                ->when($this->selectedColumns, fn (Builder $query): Builder => $query->select($this->selectedColumns)))
            ->columns([
                TextInputColumn::make($this->columnName)
                    ->updateStateUsing($this->savesRelatedRecord ? static fn (Department $record, mixed $state) => $record->forceFill(['created_at' => $state])->save() : null),
            ]);
    }
}
