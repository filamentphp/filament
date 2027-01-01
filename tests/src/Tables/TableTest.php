<?php

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Facades\FilamentView;
use Filament\Tables;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Filament\Tables\View\TablesRenderHook;
use Filament\Tests\Fixtures\Livewire\TicketDepartmentsReorderableTable;
use Filament\Tests\Fixtures\Models\Department;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\Team;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Fixtures\Pages\TableRenderHooksBrowserTest;
use Filament\Tests\TestCase;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

use function Filament\Tests\livewire;

uses(TestCase::class);

describe('striping', function (): void {
    it('defaults `isStriped()` to `false`', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect($table->isStriped())->toBeFalse();
    });

    it('can set `striped()`', function (): void {
        $table = livewire(StripedTableTestComponent::class)->instance()->getTable();

        expect($table->isStriped())->toBeTrue();
    });
});

describe('stacked on mobile', function (): void {
    it('defaults `isStackedOnMobile()` to `false`', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect($table->isStackedOnMobile())->toBeFalse();
    });
});

describe('search on blur', function (): void {
    it('applies the global search on blur', function (): void {
        Artisan::call('filament:assets');
        $this->actingAs(User::factory()->create());
        Post::factory()->create(['title' => 'Matching search record']);
        Post::factory()->create(['title' => 'Other table record']);

        $page = visit('/table-render-hooks-browser-test?isSearchOnBlur=1');

        $input = $page->page()->getByRole('searchbox', ['name' => 'Search', 'exact' => true]);

        $input->fill('Matching');
        $page->assertSee('Other table record');
        $input->press('Tab');
        $page->assertDontSee('Other table record')
            ->assertSee('Matching search record');
        $input->fill('');
        $input->press('Tab');
        $page->assertSee('Other table record');

        $page->assertNoSmoke();
    });
});

describe('lazy loading', function (): void {
    it('defaults `isLazyLoaded()` and its deprecated alias to `false`', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect($table->isLoadingDeferred())->toBeFalse()
            ->and($table->isLazyLoaded())->toBeFalse();
    });

    it('shares configuration between `lazyLoaded()` and `deferLoading()`', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable()->lazyLoaded();

        expect($table->isLoadingDeferred())->toBeTrue()
            ->and($table->deferLoading(false)->isLazyLoaded())->toBeFalse()
            ->and($table->deferLoading()->lazyLoaded(static fn (): bool => false)->isLoadingDeferred())->toBeFalse();
    });

    it('forwards `isLoadingDeferred()` to an overridden `isLazyLoaded()`', function (): void {
        $table = new class(livewire(TableTestComponent::class)->instance()) extends Table
        {
            public function isLazyLoaded(): bool
            {
                return true;
            }
        };

        expect($table->isLoadingDeferred())->toBeTrue();
    });

    it('renders custom initial loading content and can reset it', function (string $contentType): void {
        Table::configureUsing(
            static fn (Table $table) => $table->loadingPlaceholder(static fn (Table $table) => $contentType === 'view'
                ? view('loading-placeholder', ['label' => $table->isLazyLoaded() ? 'Table <loading>' : 'Unexpected eager placeholder'])
                : new HtmlString('<div data-testid="custom-loading-placeholder">Table &lt;loading&gt;</div>')),
            function (): void {
                $component = livewire(LazyLoadedTableTestComponent::class)
                    ->assertSeeHtml('data-testid="custom-loading-placeholder"')
                    ->assertSeeHtml('Table &lt;loading&gt;');

                $component->call('loadTable')
                    ->assertDontSeeHtml('data-testid="custom-loading-placeholder"');

                Table::configureUsing(
                    static fn (Table $table): Table => $table->loadingPlaceholder(null),
                    function (): void {
                        livewire(LazyLoadedTableTestComponent::class)
                            ->assertDontSeeHtml('data-testid="custom-loading-placeholder"')
                            ->assertSee(__('filament-tables::table.loading'));
                    },
                );
            },
        );
    })->with(['view', 'html']);

    it('loads table records when the table becomes visible', function (bool $hasCustomLoadingPlaceholder): void {
        Artisan::call('filament:assets');
        $this->actingAs(User::factory()->create());
        Post::factory()->create(['title' => 'Viewport table record']);

        $page = visit('/table-render-hooks-browser-test?isTableLazyLoaded=1&hasCustomLoadingPlaceholder=' . (int) $hasCustomLoadingPlaceholder);
        $page->assertVisible('[data-testid="lazy-table-section"] [aria-expanded="false"]')
            ->assertDontSee('Viewport table record');

        if ($hasCustomLoadingPlaceholder) {
            $page->assertPresent('[data-testid="custom-loading-placeholder"]');
        }

        $page->click('[data-testid="lazy-table-section"] [aria-expanded]')
            ->assertSee('Viewport table record')
            ->assertNotPresent('[data-testid="custom-loading-placeholder"]')
            ->assertNoSmoke()
            ->assertNoAccessibilityIssues();
        $page->click('[data-testid="lazy-table-section"] [aria-expanded]')
            ->click('[data-testid="lazy-table-section"] [aria-expanded]')
            ->assertSee('Viewport table record');

        $page->inDarkMode()
            ->click('[data-testid="lazy-table-section"] [aria-expanded]')
            ->assertSee('Viewport table record')
            ->assertNoAccessibilityIssues();
    })->with([false, true]);
});

describe('loading skeleton', function (): void {
    it('defaults `hasLoadingSkeleton()` to `false`', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect($table->hasLoadingSkeleton())->toBeFalse();
    });

    it('can set and evaluate `loadingSkeleton()`', function (): void {
        $table = livewire(LoadingSkeletonTableTestComponent::class)->instance()->getTable();

        expect($table->hasLoadingSkeleton())
            ->toBeTrue()
            ->and($table->loadingSkeleton(static fn (): bool => false)->hasLoadingSkeleton())
            ->toBeFalse();
    });

    it('can configure `loadingSkeleton()` globally', function (): void {
        Table::configureUsing(
            static fn (Table $table): Table => $table->loadingSkeleton(),
            function (): void {
                $table = livewire(TableTestComponent::class)->instance()->getTable();

                expect($table->hasLoadingSkeleton())->toBeTrue();
            },
        );
    });

    it('targets direct property updates and methods that change the displayed records', function (): void {
        expect(Table::LOADING_TARGETS)
            ->toContain('activeTab')
            ->toContain('resetTableColumnSearch')
            ->toContain('resetTableSearch')
            ->toContain('tableSort')
            ->toContain('setPage');
    });
});

describe('polling', function (): void {
    it('returns `null` for `getPollingInterval()` by default', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect($table->getPollingInterval())->toBeNull();
    });
});

describe('heading and description', function (): void {
    it('returns `null` for `getHeading()` by default', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect($table->getHeading())->toBeNull();
    });

    it('can set `heading()`', function (): void {
        $table = livewire(HeadingTableTestComponent::class)->instance()->getTable();

        expect($table->getHeading())->toBe('Posts');
    });

    it('returns `null` for `getDescription()` by default', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect($table->getDescription())->toBeNull();
    });

    it('can set `description()`', function (): void {
        $table = livewire(HeadingTableTestComponent::class)->instance()->getTable();

        expect($table->getDescription())->toBe('All blog posts');
    });
});

describe('read-only mode', function (): void {
    it('defaults to writable and preserves configuration across `readOnly()` changes', function (bool $configureWhileReadOnly): void {
        $post = Post::factory()->create();
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect($table->isReadOnly())->toBeFalse();

        $columnAction = Action::make('column');
        $headerAction = Action::make('header');
        $recordAction = Action::make('record');
        $bulkAction = BulkAction::make('bulk');
        $emptyAction = Action::make('empty');

        $table->readOnly(condition: $configureWhileReadOnly)
            ->columns([Tables\Columns\TextColumn::make('title')->action($columnAction)])
            ->headerActions([$headerAction])
            ->recordActions([$recordAction])
            ->recordAction('record')
            ->toolbarActions([$bulkAction])
            ->emptyStateActions([ActionGroup::make([ActionGroup::make([$emptyAction])])])
            ->reorderable('sort')
            ->selectable();

        expect($table->readOnly())->toBe($table)
            ->and($table->isReadOnly())->toBeTrue()
            ->and($table->getFlatActions())->toBe([])
            ->and($table->getFlatBulkActions())->toBe([])
            ->and($table->getHeaderActions())->toBe([])
            ->and($table->getRecordActions())->toBe([])
            ->and($table->getToolbarActions())->toBe([])
            ->and($table->getEmptyStateActions())->toBe([])
            ->and($table->getRecordAction($post))->toBeNull()
            ->and($table->isReorderable())->toBeFalse()
            ->and($table->isSelectionEnabled())->toBeTrue()
            ->and($table->getFiltersApplyAction()->isDisabled())->toBeFalse()
            ->and($table->getFiltersResetAction()->isDisabled())->toBeFalse();

        $table->readOnly(false);

        expect($table->isReadOnly())->toBeFalse()
            ->and($table->getAction('column'))->toBe($columnAction)
            ->and($table->getHeaderActions())->toBe([$headerAction])
            ->and($table->getRecordActions())->toBe([$recordAction])
            ->and($table->getToolbarActions())->toBe([$bulkAction])
            ->and($table->getAction('empty'))->toBe($emptyAction)
            ->and($table->getBulkAction('bulk'))->toBe($bulkAction)
            ->and($table->getRecordAction($post))->toBe('record')
            ->and($table->isReorderable())->toBeTrue();
    })->with([false, true]);

    it('blocks already mounted actions when a `readOnly()` closure changes', function (bool $isNested): void {
        $post = Post::factory()->create(['content' => 'Original']);
        $livewire = livewire(TableTestComponent::class)->instance();
        $isReadOnly = false;
        $mutation = static fn () => $post->update(['content' => 'Changed']);

        $livewire->getTable()
            ->readOnly(function () use (&$isReadOnly): bool {
                return $isReadOnly;
            })
            ->headerActions([
                Action::make('mutate')->requiresConfirmation()->action($mutation)
                    ->extraModalFooterActions([Action::make('nested')->requiresConfirmation()->action($mutation)]),
            ]);

        $livewire->mountAction('mutate', context: ['table' => true]);

        if ($isNested) {
            $livewire->mountAction('nested');
        }

        expect($livewire->getMountedAction()->getName())->toBe($isNested ? 'nested' : 'mutate');

        $isReadOnly = true;
        $livewire->callMountedAction();

        expect($post->fresh()->content)->toBe('Original')
            ->and($livewire->getMountedActions())->toBe([])
            ->and($livewire->getMountedAction())->toBeNull();

        $isReadOnly = false;
        $livewire->callMountedAction();

        expect($post->fresh()->content)->toBe('Changed');
    })->with([false, true]);
});

describe('empty state', function (): void {
    it('returns a default `getEmptyStateHeading()`', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect($table->getEmptyStateHeading())->toBeString();
        expect((string) $table->getEmptyStateHeading())->not->toBeEmpty();
    });

    it('can set `emptyStateHeading()`', function (): void {
        $table = livewire(EmptyStateTableTestComponent::class)->instance()->getTable();

        expect($table->getEmptyStateHeading())->toBe('No posts yet');
    });

    it('can set `emptyStateDescription()`', function (): void {
        $table = livewire(EmptyStateTableTestComponent::class)->instance()->getTable();

        expect($table->getEmptyStateDescription())->toBe('Create your first post.');
    });

    it('returns a default `getEmptyStateDescription()` when the `create` action is enabled', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable()
            ->headerActions([Action::make('create')]);

        expect($table->getEmptyStateDescription())->toBe('Create a post to get started.');
    });

    it('returns no default `getEmptyStateDescription()` without a `create` action', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect($table->getEmptyStateDescription())->toBeNull();
    });

    it('returns no default `getEmptyStateDescription()` when the `create` action is hidden or disabled', function (Action $action): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable()
            ->headerActions([$action]);

        expect($table->getEmptyStateDescription())->toBeNull();
    })->with([
        'hidden' => fn (): Action => Action::make('create')->hidden(),
        'not visible' => fn (): Action => Action::make('create')->visible(false),
        'unauthorized' => fn (): Action => Action::make('create')->authorize(false),
        'disabled' => fn (): Action => Action::make('create')->disabled(),
        'unauthorized with tooltip' => fn (): Action => Action::make('create')->authorize(false)->authorizationTooltip()->authorizationMessage('You cannot create posts.'),
    ]);
});

describe('replaced actions', function (): void {
    it('does not mount column and empty state actions that were replaced', function (string $name): void {
        Post::factory()->create();

        livewire(ReplacedActionsTableTestComponent::class)
            ->call('mountAction', $name, [], ['table' => true])
            ->assertNotDispatched('replaced-called')
            ->assertSet('mountedActions', []);
    })->with(['replacedColumn', 'replacedLayoutColumn', 'replacedEmptyState', 'replacedGroupedEmptyState']);

    it('resolves an empty state action that replaced one with the same name', function (): void {
        $table = livewire(ReplacedActionsTableTestComponent::class)->instance()->getTable();

        expect($table->getAction('sharedEmptyState'))->toBe(Arr::first($table->getEmptyStateActions()));

        livewire(ReplacedActionsTableTestComponent::class)
            ->call('mountAction', 'sharedEmptyState', [], ['table' => true])
            ->assertNotDispatched('replaced-called')
            ->assertSet('mountedActions', []);
    });

    it('keeps the actions of the new columns and other action lists', function (): void {
        $table = livewire(ReplacedActionsTableTestComponent::class)->instance()->getTable();

        expect($table->getAction('newColumn'))->toBeInstanceOf(Action::class)
            ->and($table->getAction('header'))->toBeInstanceOf(Action::class)
            ->and($table->getAction('record'))->toBeInstanceOf(Action::class);
    });

    it('keeps column actions when the columns are set again', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();
        $column = Tables\Columns\TextColumn::make('title')->action($action = Action::make('column'));

        $table->columns([$column])->columns([$column]);

        expect($table->getAction('column'))->toBe($action);
    });

    it('keeps an action used in more than one list when one of the lists is replaced', function (string $replacedList): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();
        $action = Action::make('create');

        $table
            ->headerActions([$action])
            ->toolbarActions([ActionGroup::make([$action])])
            ->emptyStateActions([$action])
            ->{$replacedList}([]);

        expect($table->getAction('create'))->toBe($action);
    })->with(['headerActions', 'toolbarActions', 'emptyStateActions']);
});

describe('query string identifier', function (): void {
    it('returns `null` for `getQueryStringIdentifier()` by default', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect($table->getQueryStringIdentifier())->toBeNull();
    });

    it('can set `queryStringIdentifier()`', function (): void {
        $table = livewire(QueryStringTableTestComponent::class)->instance()->getTable();

        expect($table->getQueryStringIdentifier())->toBe('posts');
    });

    it('falls back to `identifier()` for `getQueryStringIdentifier()`', function (): void {
        $table = livewire(PersistedTableTestComponent::class, ['tableIdentifier' => 'posts'])->instance()->getTable();

        expect($table->getIdentifier())->toBe('posts')
            ->and($table->getQueryStringIdentifier())->toBe('posts');
    });

    it('can override `identifier()` with `queryStringIdentifier()`', function (): void {
        $table = livewire(IdentifiedQueryStringTableTestComponent::class)->instance()->getTable();

        expect($table->getIdentifier())->toBe('persisted-posts')
            ->and($table->getQueryStringIdentifier())->toBe('url-posts');
    });

    it('can evaluate and unset `identifier()`', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        $table->identifier(static fn (): string => 'posts');

        expect($table->getIdentifier())->toBe('posts');

        $table->identifier(null);

        expect($table->getIdentifier())->toBeNull();
    });
});

describe('headings', function (): void {
    it('defaults `getRootHeadingLevel()` to `2`', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect($table->getRootHeadingLevel())->toBe(2);
    });

    it('can set `rootHeadingLevel()`', function (): void {
        $table = livewire(HeadingLevelTableTestComponent::class)->instance()->getTable();

        expect($table->getRootHeadingLevel())->toBe(3);
    });

    it('computes `getHeadingTag()` from the heading level', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect($table->getHeadingTag())->toBe('h2');
        expect($table->getHeadingTag(1))->toBe('h3');
    });

    it('clamps `getHeadingLevel()` to a minimum of `1`', function (int $rootHeadingLevel): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable()
            ->rootHeadingLevel($rootHeadingLevel);

        expect($table->getHeadingLevel())->toBe(1)
            ->and($table->getHeadingTag())->toBe('h1');
    })->with([0, -1]);
});

describe('record URL', function (): void {
    it('reports `hasCustomRecordUrl()` as `false` by default', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect($table->hasCustomRecordUrl())->toBeFalse();
    });

    it('reports `hasCustomRecordUrl()` as `true` when set', function (): void {
        $table = livewire(RecordUrlTableTestComponent::class)->instance()->getTable();

        expect($table->hasCustomRecordUrl())->toBeTrue();
    });
});

describe('content grid', function (): void {
    it('returns `null` for `getContentGrid()` by default', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect($table->getContentGrid())->toBeNull();
    });
});

describe('filter layout', function (): void {
    it('accepts string layouts in `filters()`', function (string $layout, FiltersLayout $expectedLayout): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        $table->filters([], layout: $layout);

        expect($table->getFiltersLayout())->toBe($expectedLayout);
    })->with([
        ['above_content', FiltersLayout::AboveContent],
        ['above_content_collapsible', FiltersLayout::AboveContentCollapsible],
        ['below_content', FiltersLayout::BelowContent],
        ['before_content', FiltersLayout::BeforeContent],
        ['after_content', FiltersLayout::AfterContent],
        ['before_content_collapsible', FiltersLayout::BeforeContentCollapsible],
        ['after_content_collapsible', FiltersLayout::AfterContentCollapsible],
        ['dropdown', FiltersLayout::Dropdown],
        ['modal', FiltersLayout::Modal],
        ['hidden', FiltersLayout::Hidden],
    ]);

    it('preserves enum, closure, and omitted layouts in `filters()`', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        $table->filters([], layout: FiltersLayout::Modal);

        expect($table->getFiltersLayout())->toBe(FiltersLayout::Modal);

        foreach ([null, '', '0'] as $layout) {
            $table->filters([], layout: $layout);

            expect($table->getFiltersLayout())->toBe(FiltersLayout::Modal);
        }

        $layout = FiltersLayout::AboveContent;
        $table->filters([], layout: static function (Table $table) use (&$layout): FiltersLayout {
            return $layout;
        });

        expect($table->getFiltersLayout())->toBe(FiltersLayout::AboveContent);

        $layout = FiltersLayout::BelowContent;

        expect($table->getFiltersLayout())->toBe(FiltersLayout::BelowContent)
            ->and($table->filters([], layout: static fn () => null)->getFiltersLayout())->toBe(FiltersLayout::Dropdown);
    });

    it('rejects unknown string layouts in `filters()`', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect(static fn () => $table->filters([], layout: 'not_a_layout'))->toThrow(TypeError::class);
    });
});

describe('record action position', function (): void {
    it('accepts string positions in `recordActions()` and `actions()`', function (string $position, RecordActionsPosition $expectedPosition): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        $table->recordActions([], position: $position);

        expect($table->getRecordActionsPosition())->toBe($expectedPosition);

        $table->recordActionsPosition(($expectedPosition === RecordActionsPosition::AfterContent) ? RecordActionsPosition::BeforeColumns : RecordActionsPosition::AfterContent);
        $table->actions([], position: $position);

        expect($table->getRecordActionsPosition())->toBe($expectedPosition);
    })->with([
        ['after_cells', RecordActionsPosition::AfterCells],
        ['after_columns', RecordActionsPosition::AfterColumns],
        ['after_content', RecordActionsPosition::AfterContent],
        ['before_cells', RecordActionsPosition::BeforeCells],
        ['before_columns', RecordActionsPosition::BeforeColumns],
    ]);

    it('preserves enum, closure, and omitted positions in `recordActions()`', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        $table->recordActions([], position: RecordActionsPosition::BeforeColumns);

        expect($table->getRecordActionsPosition())->toBe(RecordActionsPosition::BeforeColumns);

        foreach ([null, '', '0'] as $position) {
            $table->recordActions([], position: $position);

            expect($table->getRecordActionsPosition())->toBe(RecordActionsPosition::BeforeColumns);
        }

        $position = RecordActionsPosition::BeforeCells;
        $table->recordActions([], position: static function (Table $table) use (&$position): RecordActionsPosition {
            return $position;
        });

        expect($table->getRecordActionsPosition())->toBe(RecordActionsPosition::BeforeCells);

        $position = RecordActionsPosition::AfterCells;

        expect($table->getRecordActionsPosition())->toBe(RecordActionsPosition::AfterCells)
            ->and($table->recordActions([], position: static fn () => null)->getRecordActionsPosition())->toBe(RecordActionsPosition::AfterColumns);
    });

    it('rejects unknown string positions in `recordActions()` and `actions()`', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect(static fn () => $table->recordActions([], position: 'not_a_position'))->toThrow(TypeError::class)
            ->and(static fn () => $table->actions([], position: 'not_a_position'))->toThrow(TypeError::class);
    });
});

describe('sorting', function (): void {
    it('ignores a persisted sort on a toggled-hidden column until it is shown again', function (string $sortColumn): void {
        $firstUser = User::factory()->create(['name' => 'Charlie', 'email' => 'bravo@example.com']);
        $secondUser = User::factory()->create(['name' => 'Alpha', 'email' => 'charlie@example.com']);
        $thirdUser = User::factory()->create(['name' => 'Bravo', 'email' => 'alpha@example.com']);

        Post::factory()->count(2)->for($firstUser, 'author')->create();
        Post::factory()->for($thirdUser, 'author')->create();

        $component = livewire(ToggleableSortableTableTestComponent::class)
            ->sortTable($sortColumn)
            ->assertCanSeeTableRecords([$secondUser, $thirdUser, $firstUser], inOrder: true);

        $tableColumns = array_map(static function (array $column) use ($sortColumn): array {
            if ($column['name'] === $sortColumn) {
                $column['isToggled'] = false;
            }

            return $column;
        }, $component->get('tableColumns'));

        $component
            ->call('applyTableColumnManager', $tableColumns)
            ->assertCanSeeTableRecords([$thirdUser, $firstUser, $secondUser], inOrder: true);

        livewire(ToggleableSortableTableTestComponent::class)
            ->assertSet('tableSort', "{$sortColumn}:asc")
            ->assertCanSeeTableRecords([$thirdUser, $firstUser, $secondUser], inOrder: true)
            ->call('resetTableColumnManager')
            ->assertCanSeeTableRecords([$secondUser, $thirdUser, $firstUser], inOrder: true);
    })->with(['name', 'posts_count']);

    it('ignores a persisted custom-data sort on a toggled-hidden column until it is shown again', function (bool $usesSortTuple): void {
        $component = livewire(ToggleableSortableCustomDataTableTestComponent::class, ['usesSortTuple' => $usesSortTuple])
            ->sortTable('title', 'desc')
            ->assertCanSeeTableRecords([2, 1, 3], inOrder: true);

        $tableColumns = $component->get('tableColumns');
        $tableColumns[0]['isToggled'] = false;

        $component
            ->call('applyTableColumnManager', $tableColumns)
            ->assertCanSeeTableRecords([1, 2, 3], inOrder: true);

        livewire(ToggleableSortableCustomDataTableTestComponent::class, ['usesSortTuple' => $usesSortTuple])
            ->assertSet('tableSort', 'title:desc')
            ->assertCanSeeTableRecords([1, 2, 3], inOrder: true)
            ->call('resetTableColumnManager')
            ->assertCanSeeTableRecords([2, 1, 3], inOrder: true);
    })->with([
        'separate `$sortColumn` and `$sortDirection` injections' => [false],
        'combined `$sort` injection' => [true],
    ]);

    it('preserves selected mapped sorting for a toggled-hidden `defaultSort()` column', function (): void {
        $firstPost = Post::factory()->create(['title' => 'Charlie']);
        $secondPost = Post::factory()->create(['title' => 'Alpha']);

        livewire(MappedDefaultSortTableTestComponent::class)
            ->assertCanSeeTableRecords([$secondPost, $firstPost], inOrder: true)
            ->set('tableSort', 'display_title:desc')
            ->assertCanSeeTableRecords([$firstPost, $secondPost], inOrder: true);
    });

    it('applies `defaultSort()` to a toggled-hidden aggregate column', function (bool $usesDefaultSortClosure, string $direction, bool $isAggregateColumnSortable): void {
        $firstUser = User::factory()->create(['name' => 'Charlie']);
        $secondUser = User::factory()->create(['name' => 'Alpha']);
        $thirdUser = User::factory()->create(['name' => 'Bravo']);

        Post::factory()->count(2)->for($firstUser, 'author')->create();
        Post::factory()->for($thirdUser, 'author')->create();

        $expectedUsers = $direction === 'desc'
            ? [$firstUser, $thirdUser, $secondUser]
            : [$secondUser, $thirdUser, $firstUser];

        $component = livewire(ToggleableSortableTableTestComponent::class, [
            'defaultSortColumn' => 'posts_count',
            'defaultSortDirection' => $direction,
            'isAggregateColumnSortable' => $isAggregateColumnSortable,
            'usesDefaultSortClosure' => $usesDefaultSortClosure,
        ]);

        $tableColumns = $component->get('tableColumns');
        $tableColumns[1]['isToggled'] = false;

        $component
            ->call('applyTableColumnManager', $tableColumns)
            ->assertCanSeeTableRecords($expectedUsers, inOrder: true);
    })->with([
        'string ascending' => [false, 'asc'],
        'string descending' => [false, 'desc'],
        'Closure ascending' => [true, 'asc'],
        'Closure descending' => [true, 'desc'],
    ])->with([false, true]);

    it('preserves the selected direction when a `defaultSort()` aggregate column is toggled off', function (string $direction): void {
        $firstUser = User::factory()->create(['name' => 'Charlie']);
        $secondUser = User::factory()->create(['name' => 'Alpha']);
        $thirdUser = User::factory()->create(['name' => 'Bravo']);

        Post::factory()->count(2)->for($firstUser, 'author')->create();
        Post::factory()->for($thirdUser, 'author')->create();

        $expectedUsers = $direction === 'desc'
            ? [$firstUser, $thirdUser, $secondUser]
            : [$secondUser, $thirdUser, $firstUser];

        $component = livewire(ToggleableSortableTableTestComponent::class, [
            'defaultSortColumn' => 'posts_count',
        ])->sortTable('posts_count', $direction);

        $tableColumns = $component->get('tableColumns');
        $tableColumns[1]['isToggled'] = false;

        $component
            ->call('applyTableColumnManager', $tableColumns)
            ->assertCanSeeTableRecords($expectedUsers, inOrder: true);
    })->with(['asc', 'desc']);

    it('uses `getOrders()` to preserve custom-driver key sorting without changing its native order representation', function (array $orders, string $defaultDirection, array $expectedOrders): void {
        $databaseConnection = new Connection(null, config: ['driver' => 'custom']);
        $baseQuery = new class($databaseConnection) extends QueryBuilder
        {
            public function orderBy($column, $direction = 'asc'): self
            {
                $this->orders[$column] = $direction === 'desc' ? -1 : 1;

                return $this;
            }
        };

        $query = new class($baseQuery) extends Builder
        {
            /**
             * @return array<array{column: string, direction: string}>
             */
            public function getOrders(): array
            {
                $orders = [];

                foreach ($this->getQuery()->orders ?? [] as $column => $direction) {
                    $orders[] = ['column' => $column, 'direction' => $direction === -1 ? 'desc' : 'asc'];
                }

                return $orders;
            }
        };
        $query->setModel(new Post);

        foreach ($orders as $column => $direction) {
            $query->orderBy($column, $direction === -1 ? 'desc' : 'asc');
        }

        $livewire = livewire(TableTestComponent::class)->instance();
        $livewire->getTable()->query($query)->defaultSort(null, $defaultDirection);

        expect($livewire->getFilteredSortedTableQuery()->getQuery()->orders)->toBe($expectedOrders);
    })->with([
        'unqualified descending key' => [['id' => -1], 'asc', ['id' => -1]],
        'qualified descending key' => [['posts.id' => -1], 'asc', ['posts.id' => -1]],
        'secondary descending key' => [['title' => 1, 'posts.id' => -1], 'asc', ['title' => 1, 'posts.id' => -1]],
        'ascending key with descending default' => [['posts.id' => 1], 'desc', ['posts.id' => 1]],
        'missing key' => [['title' => -1], 'asc', ['title' => -1, 'posts.id' => 1]],
        'no orders' => [[], 'desc', ['posts.id' => -1]],
    ]);

    it('does not use `getOrders()` for a supported database driver', function (): void {
        $firstPost = Post::factory()->create();
        $secondPost = Post::factory()->create();

        $query = new class(Post::query()->getQuery()) extends Builder
        {
            public function getOrders(): array
            {
                throw new LogicException('Supported database drivers must use their native order clauses.');
            }
        };
        $query->setModel(new Post)->orderBy('id', 'desc');

        $livewire = livewire(TableTestComponent::class)->instance();
        $livewire->getTable()->query($query);

        expect($livewire->getFilteredSortedTableQuery()->get()->modelKeys())->toBe([$secondPost->getKey(), $firstPost->getKey()]);
    });
});

describe('pagination', function (): void {
    it('can opt in to `enforcePaginationPageOptions()` and evaluate its condition', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect($table->enforcesPaginationPageOptions())->toBeFalse();

        $table->enforcePaginationPageOptions();

        expect($table->enforcesPaginationPageOptions())->toBeTrue();

        $table->enforcePaginationPageOptions(static fn (): bool => false);

        expect($table->enforcesPaginationPageOptions())->toBeFalse();
    });

    it('preserves unrestricted page sizes by default', function (): void {
        $posts = Post::factory()->count(13)->create();

        Table::configureUsing(
            static fn (Table $table): Table => $table->defaultSort('id'),
            during: function () use ($posts): void {
                livewire(TableTestComponent::class)
                    ->set('tableRecordsPerPage', 7)
                    ->assertSet('tableRecordsPerPage', 7)
                    ->assertCanSeeTableRecords($posts->take(7), inOrder: true)
                    ->assertCanNotSeeTableRecords($posts->skip(7));
            },
        );
    });

    it('enforces configured page sizes before rendering and persisting updates', function (PaginationMode $mode, bool $persistsInSession): void {
        $posts = Post::factory()->count(13)->create();

        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->enforcePaginationPageOptions()
                ->paginationPageOptions(static fn (): array => [3, 8])
                ->defaultPaginationPageOption(8)
                ->paginationMode($mode)
                ->persistRecordsPerPageInSession($persistsInSession)
                ->defaultSort('id'),
            during: function () use ($posts, $persistsInSession): void {
                $component = livewire(TableTestComponent::class);
                $sessionKey = $component->instance()->getTablePerPageSessionKey();

                foreach ([7, 'all', 1000000, null, true, []] as $pageSize) {
                    $component
                        ->set('tableRecordsPerPage', $pageSize)
                        ->assertSuccessful()
                        ->assertSet('tableRecordsPerPage', 8)
                        ->assertCanSeeTableRecords($posts->take(8), inOrder: true)
                        ->assertCanNotSeeTableRecords($posts->skip(8));

                    expect(session()->has($sessionKey))->toBe($persistsInSession);

                    if ($persistsInSession) {
                        expect(session()->get($sessionKey))->toBe(8);
                    }
                }

                $component
                    ->set('tableRecordsPerPage', '3')
                    ->assertSet('tableRecordsPerPage', '3')
                    ->assertCanSeeTableRecords($posts->take(3), inOrder: true)
                    ->assertCanNotSeeTableRecords($posts->skip(3));

                livewire(TableTestComponent::class)
                    ->assertSet('tableRecordsPerPage', $persistsInSession ? '3' : 8);
            },
        );
    })->with([PaginationMode::Default, PaginationMode::Simple, PaginationMode::Cursor])->with([true, false]);

    it('allows `all` when it is explicitly listed', function (): void {
        $posts = Post::factory()->count(13)->create();

        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->enforcePaginationPageOptions()
                ->paginated([3, 'all'])
                ->defaultSort('id'),
            during: function () use ($posts): void {
                livewire(TableTestComponent::class)
                    ->set('tableRecordsPerPage', 'all')
                    ->assertSet('tableRecordsPerPage', 'all')
                    ->assertCanSeeTableRecords($posts, inOrder: true);

                livewire(TableTestComponent::class)
                    ->assertSet('tableRecordsPerPage', 'all')
                    ->assertCanSeeTableRecords($posts, inOrder: true);
            },
        );
    });

    it('uses a fixed PHP page size when no pagination options are listed', function (string $componentClass, ?int $defaultPageSize, int $expectedPageSize): void {
        $posts = Post::factory()->count(13)->create();

        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->enforcePaginationPageOptions()
                ->paginationPageOptions([])
                ->defaultPaginationPageOption($defaultPageSize)
                ->defaultSort('id'),
            during: function () use ($posts, $componentClass, $expectedPageSize): void {
                $component = livewire($componentClass)
                    ->assertSet('tableRecordsPerPage', $expectedPageSize);
                $sessionKey = $component->instance()->getTablePerPageSessionKey();

                foreach (['all', 11, null] as $pageSize) {
                    $component
                        ->set('tableRecordsPerPage', $pageSize)
                        ->assertSuccessful()
                        ->assertSet('tableRecordsPerPage', $expectedPageSize)
                        ->assertCanSeeTableRecords($posts->take($expectedPageSize), inOrder: true)
                        ->assertCanNotSeeTableRecords($posts->skip($expectedPageSize));

                    expect(session()->get($sessionKey))->toBe($expectedPageSize);
                }

                session()->put($sessionKey, 1000000);

                livewire($componentClass)
                    ->assertSet('tableRecordsPerPage', $expectedPageSize)
                    ->assertCanSeeTableRecords($posts->take($expectedPageSize), inOrder: true)
                    ->assertCanNotSeeTableRecords($posts->skip($expectedPageSize));
            },
        );
    })->with([
        'configured default' => [TableTestComponent::class, 7, 7],
        'initialized Livewire property' => [FixedPageSizeTableTestComponent::class, null, 7],
        'configured default overrides the initial property' => [FixedPageSizeTableTestComponent::class, 8, 8],
        'no PHP size specified' => [TableTestComponent::class, null, 10],
    ]);

    it('prevents client updates to the initial PHP page size', function (): void {
        $component = livewire(FixedPageSizeTableTestComponent::class);

        expect(fn () => $component->set('initialTableRecordsPerPage', 'all'))
            ->toThrow(CannotUpdateLockedPropertyException::class);
    });

    it('does not reuse an earlier client selection when a table becomes fixed-size', function (bool $startsEnforced): void {
        $posts = Post::factory()->count(13)->create();
        $enforcesOptions = $startsEnforced;
        $hasOptions = $startsEnforced;

        Table::configureUsing(
            static function (Table $table) use (&$enforcesOptions, &$hasOptions, $startsEnforced): Table {
                return $table
                    ->enforcePaginationPageOptions(static function () use (&$enforcesOptions): bool {
                        return $enforcesOptions;
                    })
                    ->paginationPageOptions(static function () use (&$hasOptions): array {
                        return $hasOptions ? [7, 'all'] : [];
                    })
                    ->defaultPaginationPageOption($startsEnforced ? 7 : null)
                    ->defaultSort('id');
            },
            during: function () use ($posts, &$enforcesOptions, &$hasOptions): void {
                $component = livewire(FixedPageSizeTableTestComponent::class)
                    ->set('tableRecordsPerPage', 'all')
                    ->assertCanSeeTableRecords($posts, inOrder: true);

                $enforcesOptions = true;
                $hasOptions = false;

                $component
                    ->set('tableRecordsPerPage', 8)
                    ->assertSet('tableRecordsPerPage', 7)
                    ->assertCanSeeTableRecords($posts->take(7), inOrder: true)
                    ->assertCanNotSeeTableRecords($posts->skip(7));
            },
        );
    })->with([
        'removing the options' => true,
        'enabling enforcement' => false,
    ]);

    it('validates session page sizes against the configured options', function (mixed $pageSize, int | string $expectedPageSize): void {
        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->enforcePaginationPageOptions()
                ->paginated([3, 8])
                ->defaultPaginationPageOption(8),
            during: function () use ($pageSize, $expectedPageSize): void {
                $component = livewire(TableTestComponent::class);
                $sessionKey = $component->instance()->getTablePerPageSessionKey();
                session()->put($sessionKey, $pageSize);

                livewire(TableTestComponent::class)
                    ->assertSet('tableRecordsPerPage', $expectedPageSize);
            },
        );
    })->with([
        'numeric string' => ['3', '3'],
        'off-list value' => [7, 3],
        'boolean' => [true, 3],
    ]);

    it('leaves a page that no longer exists after its records are deleted', function (PaginationMode $mode, int $remainingPostsCount, int $expectedPage): void {
        $posts = Post::factory()->count(7)->create();

        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->paginated([2])
                ->paginationMode($mode)
                ->defaultSort('id'),
            during: function () use ($posts, $mode, $remainingPostsCount, $expectedPage): void {
                $component = livewire(TableTestComponent::class);

                foreach ([2, 3, 4] as $page) {
                    $component->call('setPage', $mode === PaginationMode::Cursor
                        ? $component->instance()->getTableRecords()->nextCursor()->encode()
                        : $page);
                }

                $component->assertCanSeeTableRecords([$posts->last()]);

                $posts->skip($remainingPostsCount)->each->delete();

                $component
                    ->call('$refresh')
                    ->assertSet('paginators.page', $expectedPage);

                expect($component->instance()->getTableRecords()->pluck('id')->all())
                    ->toBe($posts->take($remainingPostsCount)->forPage($expectedPage, 2)->pluck('id')->all());
            },
        );
    })->with([
        'the last page' => [PaginationMode::Default, 6, 3],
        'multiple pages' => [PaginationMode::Default, 1, 1],
        'all pages' => [PaginationMode::Default, 0, 1],
        'the last page with simple pagination' => [PaginationMode::Simple, 6, 3],
        'all pages with simple pagination' => [PaginationMode::Simple, 0, 1],
        'the last page with cursor pagination' => [PaginationMode::Cursor, 6, 1],
    ]);

    it('respects scoped bounds when selecting the current page with `allowDuplicates()`', function (bool $usesOffset): void {
        $ticket = Ticket::factory()->create();
        $department = Department::factory()->create();

        foreach ([3, 5, 7] as $quantity) {
            $ticket->departments()->attach($department, ['quantity' => $quantity]);
        }

        $expectedQuantity = $usesOffset ? 5 : 3;
        $expectedKey = DB::table('department_ticket')->where('quantity', $expectedQuantity)->value('id');

        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->paginationPageOptions([10])
                ->defaultSort('department_ticket.id')
                ->selectCurrentPageOnly()
                ->modifyQueryUsing(static fn (Builder $query): Builder => $query->withGlobalScope(
                    'selectionBounds',
                    static fn (Builder $query): Builder => $query->limit(1)->offset($usesOffset ? 1 : 0),
                )),
            during: function () use ($ticket, $expectedQuantity, $expectedKey): void {
                $component = livewire(TicketDepartmentsReorderableTable::class, [
                    'ticketKey' => $ticket->getKey(),
                    'duplicates' => true,
                    'isPaginated' => true,
                ]);

                expect($component->instance()->getTableRecords()->pluck('quantity')->all())->toBe([$expectedQuantity]);
                expect($component->instance()->getAllSelectableTableRecordKeys())->toBe([(string) $expectedKey]);
            },
        );
    })->with([false, true]);

    it('uses pivot keys when selecting records across cursor pages with `allowDuplicates()`', function (bool $sortsByPivotKey): void {
        $ticket = Ticket::factory()->create();
        $otherTicket = Ticket::factory()->create();
        $department = Department::factory()->create();
        $otherTicket->departments()->attach($department);
        $otherTicket->departments()->attach($department);

        foreach ([3, 5, 7] as $quantity) {
            $ticket->departments()->attach($department, ['quantity' => $quantity]);
        }

        $expectedKey = DB::table('department_ticket')->where('quantity', 5)->value('id');

        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->paginationPageOptions([1])
                ->paginationMode(PaginationMode::Cursor)
                ->selectCurrentPageOnly()
                ->defaultSort($sortsByPivotKey ? 'department_ticket.id' : null),
            during: function () use ($ticket, $expectedKey): void {
                $component = livewire(TicketDepartmentsReorderableTable::class, [
                    'ticketKey' => $ticket->getKey(),
                    'duplicates' => true,
                    'isPaginated' => true,
                ]);
                $records = $component->instance()->getTableRecords();
                expect($records->pluck('quantity')->all())->toBe([3]);

                $component->call('setPage', $records->nextCursor()->encode(), $component->instance()->getTablePaginationPageName());

                expect($component->instance()->getTableRecords()->pluck('quantity')->all())->toBe([5]);
                expect($component->instance()->getAllSelectableTableRecordKeys())->toBe([(string) $expectedKey]);
            },
        );
    })->with([false, true]);

    it('displays every pivot record once across pages with `allowDuplicates()`', function (string | Closure $sortColumn, string $sortDirection): void {
        $ticket = Ticket::factory()->create();
        $department = Department::factory()->create();

        foreach (range(1, 30) as $quantity) {
            $ticket->departments()->attach($department, ['quantity' => $quantity]);
        }

        Table::configureUsing(
            static fn (Table $table): Table => $table
                ->paginationPageOptions([10])
                ->defaultSort($sortColumn, $sortDirection),
            during: function () use ($ticket, $sortDirection): void {
                $component = livewire(TicketDepartmentsReorderableTable::class, [
                    'ticketKey' => $ticket->getKey(),
                    'duplicates' => true,
                    'isPaginated' => true,
                ]);

                $quantities = [];

                foreach ([1, 2, 3] as $page) {
                    $component->call('gotoPage', $page);

                    $quantities = [...$quantities, ...$component->instance()->getTableRecords()->pluck('quantity')->all()];
                }

                expect($quantities)->toBe($sortDirection === 'desc' ? range(30, 1) : range(1, 30));
            },
        );
    })->with([
        'name ascending' => ['name', 'asc'],
        'name descending' => ['name', 'desc'],
        'related key descending' => ['departments.id', 'desc'],
        'subquery descending' => [
            fn (): Closure => fn (Builder $query, string $direction): Builder => $query->orderBy(
                DB::table('departments as sort_departments')->select('sort_departments.name')->whereColumn('sort_departments.id', 'departments.id'),
                $direction,
            ),
            'desc',
        ],
    ]);
});

dataset('malformed persisted table state', [
    'nested column search value' => ['tableColumnSearches', 'getTableColumnSearchesSessionKey', ['author' => ['name' => "bad\xFF"]], []],
    'nested column search key' => ['tableColumnSearches', 'getTableColumnSearchesSessionKey', ['author' => ["bad\xFF" => 'valid']], []],
    'sorting' => ['tableSort', 'getTableSortSessionKey', "bad\xFF:asc", null],
    'grouping' => ['tableGrouping', 'getTableGroupingSessionKey', "bad\xFF:asc", null],
    'nested filter value' => ['tableFilters', 'getTableFiltersSessionKey', ['unknown' => ['nested' => "bad\xFF"]], ['is_published' => ['isActive' => false]]],
    'nested filter key' => ['tableFilters', 'getTableFiltersSessionKey', ['unknown' => ["bad\xFF" => 'valid']], ['is_published' => ['isActive' => false]]],
]);

dataset('valid persisted table state', [
    'nested column searches' => ['tableColumnSearches', 'getTableColumnSearchesSessionKey', ['author' => ['中文' => "  café e\u{0301} 👩🏽‍💻 \u{FFFD} %FF +  "]]],
    'sorting' => ['tableSort', 'getTableSortSessionKey', "中文e\u{0301}👩🏽‍💻:desc"],
    'grouping' => ['tableGrouping', 'getTableGroupingSessionKey', "中文e\u{0301}👩🏽‍💻:asc"],
    'nested filters' => ['tableFilters', 'getTableFiltersSessionKey', ['is_published' => ['isActive' => false], 'nested' => ['中文' => ["  café e\u{0301} 👩🏽‍💻 \u{FFFD} %FF +  ", null, true, false, 42]]]],
]);

describe('session persistence', function (): void {
    it('can toggle all session persistence with `persistInSession()`', function (): void {
        $table = livewire(TableTestComponent::class)->instance()->getTable();

        expect($table->persistsRecordsPerPageInSession())->toBeTrue();

        $table->persistInSession(false);

        expect($table->persistsFiltersInSession())->toBeFalse()
            ->and($table->persistsSearchInSession())->toBeFalse()
            ->and($table->persistsColumnSearchesInSession())->toBeFalse()
            ->and($table->persistsSortInSession())->toBeFalse()
            ->and($table->persistsGroupInSession())->toBeFalse()
            ->and($table->persistsColumnsInSession())->toBeFalse()
            ->and($table->persistsRecordsPerPageInSession())->toBeFalse();

        $table->persistInSession();

        expect($table->persistsFiltersInSession())->toBeTrue()
            ->and($table->persistsSearchInSession())->toBeTrue()
            ->and($table->persistsColumnSearchesInSession())->toBeTrue()
            ->and($table->persistsSortInSession())->toBeTrue()
            ->and($table->persistsGroupInSession())->toBeTrue()
            ->and($table->persistsColumnsInSession())->toBeTrue()
            ->and($table->persistsRecordsPerPageInSession())->toBeTrue();
    });

    it('uses SHA-256 scopes and the identifier for every table session key while preserving tenant scoping', function (): void {
        /** @var PersistedTableTestComponent $defaultTable */
        $defaultTable = livewire(PersistedTableTestComponent::class)->instance();
        $defaultNamespace = $defaultTable::class;

        expect($defaultTable->getTablePerPageSessionKey())->toBe('filament.tables.' . hash('sha256', $defaultNamespace) . '.per_page')
            ->and($defaultTable->getTableSearchSessionKey())->toBe('filament.tables.' . hash('sha256', $defaultNamespace) . '.search')
            ->and($defaultTable->getTableColumnSearchesSessionKey())->toBe('filament.tables.' . hash('sha256', $defaultNamespace) . '.column_search')
            ->and($defaultTable->getTableSortSessionKey())->toBe('filament.tables.' . hash('sha256', $defaultNamespace) . '.sort')
            ->and($defaultTable->getTableGroupingSessionKey())->toBe('filament.tables.' . hash('sha256', $defaultNamespace) . '.grouping')
            ->and($defaultTable->getTableFiltersSessionKey())->toBe('filament.tables.' . hash('sha256', $defaultNamespace) . '.filters')
            ->and($defaultTable->getTableColumnsSessionKey())->toBe('filament.tables.' . hash('sha256', $defaultNamespace) . '.columns')
            ->and($defaultTable->getHasReorderedTableColumnsSessionKey())->toBe('filament.tables.' . hash('sha256', $defaultNamespace) . '.has_reordered_columns');

        /** @var QueryStringTableTestComponent $queryStringTable */
        $queryStringTable = livewire(QueryStringTableTestComponent::class)->instance();

        expect($queryStringTable->getTableSearchSessionKey())->toBe('filament.tables.' . hash('sha256', $queryStringTable::class) . '.search');

        /** @var PersistedTableTestComponent $identifiedTable */
        $identifiedTable = livewire(PersistedTableTestComponent::class, ['tableIdentifier' => 'first'])->instance();
        $identifiedNamespace = hash('sha256', $identifiedTable::class) . '.' . hash('sha256', 'first');

        expect($identifiedTable->getTablePerPageSessionKey())->toBe("filament.tables.{$identifiedNamespace}.per_page")
            ->and($identifiedTable->getTableSearchSessionKey())->toBe("filament.tables.{$identifiedNamespace}.search")
            ->and($identifiedTable->getTableColumnSearchesSessionKey())->toBe("filament.tables.{$identifiedNamespace}.column_search")
            ->and($identifiedTable->getTableSortSessionKey())->toBe("filament.tables.{$identifiedNamespace}.sort")
            ->and($identifiedTable->getTableGroupingSessionKey())->toBe("filament.tables.{$identifiedNamespace}.grouping")
            ->and($identifiedTable->getTableFiltersSessionKey())->toBe("filament.tables.{$identifiedNamespace}.filters")
            ->and($identifiedTable->getTableColumnsSessionKey())->toBe("filament.tables.{$identifiedNamespace}.columns")
            ->and($identifiedTable->getHasReorderedTableColumnsSessionKey())->toBe("filament.tables.{$identifiedNamespace}.has_reordered_columns");

        /** @var PersistedTableTestComponent $secondIdentifiedTable */
        $secondIdentifiedTable = livewire(PersistedTableTestComponent::class, ['tableIdentifier' => 'second'])->instance();

        expect($secondIdentifiedTable->getTableSearchSessionKey())->not->toBe($identifiedTable->getTableSearchSessionKey());

        $firstTenant = Team::factory()->create();
        $secondTenant = Team::factory()->create();

        Filament::setTenant($firstTenant, isQuiet: true);
        /** @var PersistedTableTestComponent $firstTenantTable */
        $firstTenantTable = livewire(PersistedTableTestComponent::class, ['tableIdentifier' => 'first'])->instance();
        $firstTenantFilterSessionKey = $firstTenantTable->getTableFiltersSessionKey();
        $firstTenantSearchSessionKey = $firstTenantTable->getTableSearchSessionKey();
        $firstTenantColumnSearchesSessionKey = $firstTenantTable->getTableColumnSearchesSessionKey();

        Filament::setTenant($secondTenant, isQuiet: true);
        /** @var PersistedTableTestComponent $secondTenantTable */
        $secondTenantTable = livewire(PersistedTableTestComponent::class, ['tableIdentifier' => 'first'])->instance();

        $firstTenantNamespace = strlen($defaultNamespace) . ':' . $defaultNamespace . strlen((string) $firstTenant->getKey()) . ':' . $firstTenant->getKey();
        $secondTenantNamespace = strlen($defaultNamespace) . ':' . $defaultNamespace . strlen((string) $secondTenant->getKey()) . ':' . $secondTenant->getKey();

        expect($firstTenantFilterSessionKey)->toBe('filament.tables.' . hash('sha256', $firstTenantNamespace) . '.' . hash('sha256', 'first') . '.filters')
            ->and($firstTenantSearchSessionKey)->toBe('filament.tables.' . hash('sha256', $firstTenantNamespace) . '.' . hash('sha256', 'first') . '.search')
            ->and($firstTenantColumnSearchesSessionKey)->toBe('filament.tables.' . hash('sha256', $firstTenantNamespace) . '.' . hash('sha256', 'first') . '.column_search')
            ->and($secondTenantTable->getTableFiltersSessionKey())->toBe('filament.tables.' . hash('sha256', $secondTenantNamespace) . '.' . hash('sha256', 'first') . '.filters')
            ->and($secondTenantTable->getTableSearchSessionKey())->toBe('filament.tables.' . hash('sha256', $secondTenantNamespace) . '.' . hash('sha256', 'first') . '.search')
            ->and($secondTenantTable->getTableColumnSearchesSessionKey())->toBe('filament.tables.' . hash('sha256', $secondTenantNamespace) . '.' . hash('sha256', 'first') . '.column_search')
            ->and($secondTenantTable->getTableSortSessionKey())->toBe("filament.tables.{$identifiedNamespace}.sort");

        Filament::setTenant(null);
    });

    it('does not persist malformed UTF-8 table searches from the URL', function (string $search): void {
        $searchSessionKey = livewire(PersistedSearchUrlTableTestComponent::class)->instance()->getTableSearchSessionKey();

        Livewire::withQueryParams(['search' => $search])
            ->test(PersistedSearchUrlTableTestComponent::class)
            ->assertSuccessful()
            ->assertSet('tableSearch', '')
            ->call('$refresh')
            ->assertSuccessful();

        expect(session()->get($searchSessionKey))->toBe('');

        Livewire::withQueryParams([])
            ->test(PersistedSearchUrlTableTestComponent::class)
            ->assertSet('tableSearch', '')
            ->call('$refresh')
            ->assertSuccessful();
    })->with([
        'invalid byte' => [urldecode('%FF')],
        'truncated sequence' => [urldecode('caf%C3')],
        'overlong sequence' => [urldecode('%C0%AF')],
        'encoded surrogate' => [urldecode('%ED%A0%80')],
    ]);

    it('does not persist malformed UTF-8 table searches from Livewire requests', function (): void {
        $component = livewire(PersistedTableTestComponent::class);
        $searchSessionKey = $component->instance()->getTableSearchSessionKey();
        $payload = [
            'components' => [[
                'snapshot' => json_encode($component->snapshot, JSON_THROW_ON_ERROR),
                'updates' => ['tableSearch' => "request\xFFsearch"],
                'calls' => [['method' => 'setPage', 'params' => [1]]],
            ]],
        ];

        $response = $this->postJson(Livewire::getUpdateUri() . '?' . http_build_query($payload), [], ['X-Livewire' => 'true']);

        expect(session()->get($searchSessionKey))->toBe('');

        $response->assertSuccessful();

        $snapshot = json_decode($response->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR);

        expect($snapshot['data']['tableSearch'])->toBe('');

        livewire(PersistedTableTestComponent::class)
            ->assertSet('tableSearch', '')
            ->call('$refresh')
            ->assertSuccessful();
    });

    it('recovers from malformed UTF-8 in a persisted table search', function (): void {
        $searchSessionKey = livewire(PersistedTableTestComponent::class)->instance()->getTableSearchSessionKey();

        session()->put($searchSessionKey, "saved\xFFsearch");
        session()->save();
        session()->flush();
        session()->start();

        expect(session()->get($searchSessionKey))->toBe("saved\xFFsearch");

        livewire(PersistedTableTestComponent::class)
            ->assertSet('tableSearch', '')
            ->call('$refresh')
            ->assertSuccessful();

        expect(session()->get($searchSessionKey))->toBe('');

        livewire(PersistedTableTestComponent::class)
            ->assertSet('tableSearch', '')
            ->set('tableSearch', 'recovered')
            ->assertSuccessful();

        livewire(PersistedTableTestComponent::class)
            ->assertSet('tableSearch', 'recovered')
            ->assertSuccessful();
    });

    it('preserves valid Unicode and URL precedence for persisted table searches', function (): void {
        $searchSessionKey = livewire(PersistedSearchUrlTableTestComponent::class)->instance()->getTableSearchSessionKey();
        session()->put($searchSessionKey, "stale\xFFsearch");

        $search = "  café e\u{0301} Ελληνικά 中文 العربية 👩🏽‍💻 \u{FFFD} %FF +  ";

        Livewire::withQueryParams(['search' => $search])
            ->test(PersistedSearchUrlTableTestComponent::class)
            ->assertSet('tableSearch', $search)
            ->call('$refresh')
            ->assertSuccessful();

        expect(session()->get($searchSessionKey))->toBe($search);

        Livewire::withQueryParams(['search' => ''])
            ->test(PersistedSearchUrlTableTestComponent::class)
            ->assertSet('tableSearch', $search)
            ->set('tableSearch', $search . ' updated')
            ->assertSuccessful();

        expect(session()->get($searchSessionKey))->toBe($search . ' updated');

        Livewire::withQueryParams([])
            ->test(PersistedSearchUrlTableTestComponent::class)
            ->assertSet('tableSearch', $search . ' updated')
            ->call('resetTableSearch')
            ->assertSet('tableSearch', '');

        expect(session()->get($searchSessionKey))->toBe('');

        livewire(PersistedSearchUrlTableTestComponent::class)
            ->set('tableSearch', null)
            ->assertSet('tableSearch', null)
            ->assertSuccessful();

        expect(session()->get($searchSessionKey))->toBeNull();
    });

    it('rejects malformed UTF-8 persisted table state from the URL', function (string $property, string $sessionKeyMethod, string | array $state, mixed $emptyState): void {
        $sessionKey = livewire(PersistedStateUrlTableTestComponent::class)->instance()->{$sessionKeyMethod}();
        $request = Request::create('/?' . http_build_query([$property => $state]));

        Livewire::withQueryParams($request->query())
            ->test(PersistedStateUrlTableTestComponent::class)
            ->assertSet($property, $emptyState)
            ->call('$refresh')
            ->assertSuccessful();

        expect(session()->get($sessionKey))->toBe($emptyState);

        Livewire::withQueryParams([])
            ->test(PersistedStateUrlTableTestComponent::class)
            ->assertSet($property, $emptyState)
            ->call('$refresh')
            ->assertSuccessful();
    })->with('malformed persisted table state');

    it('recovers from malformed UTF-8 persisted table state on a clean URL', function (string $property, string $sessionKeyMethod, string | array $state, mixed $emptyState): void {
        $sessionKey = livewire(PersistedStateUrlTableTestComponent::class)->instance()->{$sessionKeyMethod}();
        session()->put($sessionKey, $state);
        session()->save();
        session()->flush();
        session()->start();

        expect(session()->get($sessionKey))->toBe($state);

        livewire(PersistedStateUrlTableTestComponent::class)
            ->assertSet($property, $emptyState)
            ->call('$refresh')
            ->assertSuccessful();

        expect(session()->get($sessionKey))->toBe($emptyState);

        livewire(PersistedStateUrlTableTestComponent::class)
            ->assertSet($property, $emptyState)
            ->call('$refresh')
            ->assertSuccessful();
    })->with('malformed persisted table state');

    it('rejects malformed UTF-8 persisted table state from Livewire requests', function (string $property, string $sessionKeyMethod, string | array $state, mixed $emptyState): void {
        $component = livewire(PersistedStateUrlTableTestComponent::class);
        $sessionKey = $component->instance()->{$sessionKeyMethod}();
        $payload = [
            'components' => [[
                'snapshot' => json_encode($component->snapshot, JSON_THROW_ON_ERROR),
                'updates' => [$property => $state],
                'calls' => [['method' => 'setPage', 'params' => [1]]],
            ]],
        ];

        $response = $this->postJson(Livewire::getUpdateUri() . '?' . http_build_query($payload), [], ['X-Livewire' => 'true']);

        expect(session()->get($sessionKey))->toBe($property === 'tableFilters' ? null : $emptyState);

        $response->assertSuccessful();

        $snapshot = json_decode($response->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR);

        expect(mb_check_encoding($snapshot, 'UTF-8'))->toBeTrue();

        Livewire::withQueryParams([])
            ->test(PersistedStateUrlTableTestComponent::class)
            ->assertSet($property, $emptyState)
            ->call('$refresh')
            ->assertSuccessful();
    })->with('malformed persisted table state');

    it('clears malformed persisted filters in immediate and deferred forms', function (bool $defersFilters): void {
        $component = livewire(PersistedStateUrlTableTestComponent::class, ['defersFilters' => $defersFilters]);
        $sessionKey = $component->instance()->getTableFiltersSessionKey();
        $payload = [
            'components' => [[
                'snapshot' => json_encode($component->snapshot, JSON_THROW_ON_ERROR),
                'updates' => [($defersFilters ? 'tableDeferredFilters' : 'tableFilters') => ['nested' => ["bad\xFF" => 'valid']]],
                'calls' => [['method' => $defersFilters ? 'removeTableFilter' : 'setPage', 'params' => $defersFilters ? ['is_published'] : [1]]],
            ]],
        ];
        $response = $this->postJson(Livewire::getUpdateUri() . '?' . http_build_query($payload), [], ['X-Livewire' => 'true'])->assertSuccessful();

        expect(session()->get($sessionKey))->toBeNull();
        $snapshot = json_decode($response->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR);
        expect($snapshot['data']['tableFilters'])->toBeNull();
        expect($snapshot['data']['tableDeferredFilters'])->toBeNull();

        livewire(PersistedStateUrlTableTestComponent::class, ['defersFilters' => $defersFilters])
            ->call('$refresh')->assertSuccessful();
    })->with([false, true]);

    it('keeps reserved column search keys available after malformed persisted search recovery', function (): void {
        $component = livewire(PersistedReservedColumnSearchTableTestComponent::class)
            ->set('tableColumnSearches', ['nested' => ["bad\xFF" => 'valid']])
            ->assertSet('tableColumnSearches', ['length' => ''])
            ->call('$refresh')->assertSuccessful();

        expect(session()->get($component->instance()->getTableColumnSearchesSessionKey()))->toBe(['length' => '']);
    });

    it('preserves valid Unicode and nested persisted table state and URL precedence', function (string $property, string $sessionKeyMethod, string | array $state): void {
        $component = livewire(PersistedStateUrlTableTestComponent::class)->set($property, $state)->assertSuccessful();
        $sessionKey = $component->instance()->{$sessionKeyMethod}();

        expect(session()->get($sessionKey))->toBe($state);

        livewire(PersistedStateUrlTableTestComponent::class)
            ->assertSet($property, $state, strict: true)
            ->call('$refresh')
            ->assertSuccessful();

        session()->put($sessionKey, is_array($state) ? ['stale' => "bad\xFF"] : "bad\xFF");

        Livewire::withQueryParams([$property => $state])
            ->test(PersistedStateUrlTableTestComponent::class)
            ->assertSet($property, $state, strict: true)
            ->call('$refresh')
            ->assertSuccessful();

        expect(session()->get($sessionKey))->toBe($state);

        Livewire::withQueryParams([$property => is_array($state) ? [] : ''])
            ->test(PersistedStateUrlTableTestComponent::class)
            ->assertSet($property, $state, strict: true);
    })->with('valid persisted table state');

    it('does not consume or change persisted table state when persistence is disabled', function (string $property, string $sessionKeyMethod, string | array $state): void {
        $sessionKey = livewire(PersistedStateUrlTableTestComponent::class)->instance()->{$sessionKeyMethod}();
        $staleState = is_array($state) ? ['stale' => "bad\xFF"] : "bad\xFF";
        session()->put($sessionKey, $staleState);

        livewire(PersistedStateUrlTableTestComponent::class, ['persistsState' => false])
            ->set($property, $state)
            ->call('$refresh')
            ->assertSuccessful();

        expect(session()->get($sessionKey))->toBe($staleState);

        Livewire::withQueryParams([$property => $state])
            ->test(PersistedStateUrlTableTestComponent::class, ['persistsState' => false])
            ->assertSet($property, $state, strict: true)
            ->call('$refresh')
            ->assertSuccessful();

        expect(session()->get($sessionKey))->toBe($staleState);
    })->with('valid persisted table state');

    it('preserves supported date objects in persisted table filters', function (): void {
        $sessionKey = livewire(PersistedStateUrlTableTestComponent::class)->instance()->getTableFiltersSessionKey();
        $date = new DateTimeImmutable('2026-11-27T12:34:56+00:00');
        session()->put($sessionKey, ['nested' => ['date' => $date]]);

        livewire(PersistedStateUrlTableTestComponent::class)
            ->assertSet('tableFilters.nested.date', $date)
            ->call('$refresh')
            ->assertSuccessful();

        expect(session()->get($sessionKey)['nested']['date'])->toBe($date);
    });

    it('separates and resets every persisted feature for same-class identified tables across reloads', function (): void {
        Post::factory()->count(3)->create();

        $firstTable = livewire(PersistedTableTestComponent::class, ['tableIdentifier' => 'first']);
        $reorderedColumns = array_reverse($firstTable->get('tableColumns'));
        $hasReorderedColumnsSessionKey = $firstTable->instance()->getHasReorderedTableColumnsSessionKey();

        $firstTable
            ->set('tableRecordsPerPage', 5)
            ->set('tableSearch', 'first search')
            ->set('tableColumnSearches.title', 'first column search')
            ->set('tableSort', 'title:desc')
            ->set('tableGrouping', 'title:desc')
            ->filterTable('is_published')
            ->call('applyTableColumnManager', $reorderedColumns, true);

        expect(session()->get($hasReorderedColumnsSessionKey))->toBeTrue();

        livewire(PersistedTableTestComponent::class, ['tableIdentifier' => 'second'])
            ->assertSet('tableRecordsPerPage', 10)
            ->assertSet('tableSearch', '')
            ->assertSet('tableColumnSearches', [])
            ->assertSet('tableSort', null)
            ->assertSet('tableGrouping', null)
            ->assertSet('tableFilters.is_published.isActive', false)
            ->assertSet('tableColumns', fn (array $columns): bool => $columns !== $reorderedColumns);

        livewire(PersistedTableTestComponent::class, ['tableIdentifier' => 'first'])
            ->assertSet('tableRecordsPerPage', 5)
            ->assertSet('tableSearch', 'first search')
            ->assertSet('tableColumnSearches.title', 'first column search')
            ->assertSet('tableSort', 'title:desc')
            ->assertSet('tableGrouping', 'title:desc')
            ->assertSet('tableFilters.is_published.isActive', true)
            ->assertSet('tableColumns', $reorderedColumns)
            ->set('tableRecordsPerPage', 10)
            ->call('resetTableSearch')
            ->call('resetTableColumnSearch', 'title')
            ->set('tableSort', null)
            ->set('tableGrouping', null)
            ->resetTableFilters()
            ->call('resetTableColumnManager');

        expect(session()->get($hasReorderedColumnsSessionKey))->toBeFalse();

        livewire(PersistedTableTestComponent::class, ['tableIdentifier' => 'first'])
            ->assertSet('tableRecordsPerPage', 10)
            ->assertSet('tableSearch', '')
            ->assertSet('tableColumnSearches', [])
            ->assertSet('tableSort', null)
            ->assertSet('tableGrouping', null)
            ->assertSet('tableFilters.is_published.isActive', false)
            ->assertSet('tableColumns', fn (array $columns): bool => $columns !== $reorderedColumns);
    });

    it('restores every persisted feature from the default session keys', function (): void {
        Post::factory()->count(3)->create();

        $defaultTable = livewire(PersistedTableTestComponent::class);
        $reorderedColumns = array_reverse($defaultTable->get('tableColumns'));
        $namespace = PersistedTableTestComponent::class;

        session()->put([
            'filament.tables.' . hash('sha256', $namespace) . '.per_page' => 5,
            'filament.tables.' . hash('sha256', $namespace) . '.search' => 'saved search',
            'filament.tables.' . hash('sha256', $namespace) . '.column_search' => ['title' => 'saved column search'],
            'filament.tables.' . hash('sha256', $namespace) . '.sort' => 'title:desc',
            'filament.tables.' . hash('sha256', $namespace) . '.grouping' => 'title:desc',
            'filament.tables.' . hash('sha256', $namespace) . '.filters' => ['is_published' => ['isActive' => true]],
            'filament.tables.' . hash('sha256', $namespace) . '.columns' => $reorderedColumns,
            'filament.tables.' . hash('sha256', $namespace) . '.has_reordered_columns' => true,
        ]);

        livewire(PersistedTableTestComponent::class)
            ->assertSet('tableRecordsPerPage', 5)
            ->assertSet('tableSearch', 'saved search')
            ->assertSet('tableColumnSearches.title', 'saved column search')
            ->assertSet('tableSort', 'title:desc')
            ->assertSet('tableGrouping', 'title:desc')
            ->assertSet('tableFilters.is_published.isActive', true)
            ->assertSet('tableColumns', $reorderedColumns);
    });

    it('keeps persisted criteria separated and structural preferences shared between tenants', function (?string $tableIdentifier): void {
        $firstTenant = Team::factory()->create();
        $secondTenant = Team::factory()->create();

        Filament::setTenant($firstTenant, isQuiet: true);
        $firstTenantTable = livewire(PersistedTableTestComponent::class, ['tableIdentifier' => $tableIdentifier]);
        $reorderedColumns = array_reverse($firstTenantTable->get('tableColumns'));

        $firstTenantTable
            ->set('tableRecordsPerPage', 5)
            ->set('tableSearch', 'first search')
            ->set('tableColumnSearches.title', 'first column search')
            ->set('tableSort', 'title:desc')
            ->set('tableGrouping', 'title:desc')
            ->call('applyTableColumnManager', $reorderedColumns, true)
            ->filterTable('is_published');

        Filament::setTenant($secondTenant, isQuiet: true);
        livewire(PersistedTableTestComponent::class, ['tableIdentifier' => $tableIdentifier])
            ->assertSet('tableRecordsPerPage', 5)
            ->assertSet('tableSearch', '')
            ->assertSet('tableColumnSearches', [])
            ->assertSet('tableSort', 'title:desc')
            ->assertSet('tableGrouping', 'title:desc')
            ->assertSet('tableFilters.is_published.isActive', false)
            ->assertSet('tableColumns', $reorderedColumns)
            ->set('tableSearch', 'second search')
            ->set('tableColumnSearches.title', 'second column search');

        Filament::setTenant($firstTenant, isQuiet: true);
        livewire(PersistedTableTestComponent::class, ['tableIdentifier' => $tableIdentifier])
            ->assertSet('tableRecordsPerPage', 5)
            ->assertSet('tableSearch', 'first search')
            ->assertSet('tableColumnSearches.title', 'first column search')
            ->assertSet('tableSort', 'title:desc')
            ->assertSet('tableGrouping', 'title:desc')
            ->assertSet('tableFilters.is_published.isActive', true)
            ->assertSet('tableColumns', $reorderedColumns);

        Filament::setTenant($secondTenant, isQuiet: true);
        livewire(PersistedTableTestComponent::class, ['tableIdentifier' => $tableIdentifier])
            ->assertSet('tableSearch', 'second search')
            ->assertSet('tableColumnSearches.title', 'second column search')
            ->assertSet('tableFilters.is_published.isActive', false);

        Filament::setTenant(null);
    })->with([
        'without `identifier()`' => [null],
        'with `identifier()`' => ['posts'],
    ]);

    it('starts persisted searches fresh per tenant without consuming existing unscoped state', function (): void {
        $namespace = PersistedTableTestComponent::class;

        session()->put([
            'filament.tables.' . hash('sha256', $namespace) . '.search' => 'saved search',
            'filament.tables.' . hash('sha256', $namespace) . '.column_search' => ['title' => 'saved column search'],
        ]);

        Filament::setTenant(Team::factory()->create(), isQuiet: true);
        livewire(PersistedTableTestComponent::class)
            ->assertSet('tableSearch', '')
            ->assertSet('tableColumnSearches', []);

        Filament::setTenant(null);
        livewire(PersistedTableTestComponent::class)
            ->assertSet('tableSearch', 'saved search')
            ->assertSet('tableColumnSearches.title', 'saved column search');
    });

    it('keeps tenant and identifier dimensions unambiguous when persisting filters', function (): void {
        $tenant = Team::factory()->create();

        Filament::setTenant($tenant, isQuiet: true);
        livewire(PersistedTableTestComponent::class)
            ->filterTable('is_published');

        Filament::setTenant(null);
        livewire(PersistedTableTestComponent::class, ['tableIdentifier' => (string) $tenant->getKey()])
            ->assertSet('tableFilters.is_published.isActive', false);

        $firstTenant = (new Team(['id' => 'first|second']))->setKeyType('string');
        $secondTenant = (new Team(['id' => 'first']))->setKeyType('string');

        expect($firstTenant->getKey())->toBe('first|second')
            ->and($secondTenant->getKey())->toBe('first');

        Filament::setTenant($firstTenant, isQuiet: true);
        livewire(PersistedTableTestComponent::class, ['tableIdentifier' => 'third'])
            ->filterTable('is_published');

        Filament::setTenant($secondTenant, isQuiet: true);
        livewire(PersistedTableTestComponent::class, ['tableIdentifier' => 'second|third'])
            ->assertSet('tableFilters.is_published.isActive', false);

        Filament::setTenant($firstTenant, isQuiet: true);
        livewire(PersistedTableTestComponent::class, ['tableIdentifier' => 'third'])
            ->assertSet('tableFilters.is_published.isActive', true);

        Filament::setTenant(null);
    });
});

describe('action visibility caching', function (): void {
    it('evaluates record action visibility once per row while rendering, and again outside of rendering', function (): void {
        Post::factory()->count(3)->create();

        $component = livewire(CountedVisibilityTableTestComponent::class);

        CountedVisibilityTableTestComponent::$evaluations = 0;

        $component->call('$refresh');

        expect(CountedVisibilityTableTestComponent::$evaluations)->toBe(3);

        $action = $component->instance()->getTable()->getAction('counted');
        $action->record(Post::query()->first());

        CountedVisibilityTableTestComponent::$evaluations = 0;

        $action->isVisible();

        $evaluationsPerCheck = CountedVisibilityTableTestComponent::$evaluations;

        $action->isVisible();

        expect($evaluationsPerCheck)->toBeGreaterThan(0)
            ->and(CountedVisibilityTableTestComponent::$evaluations)->toBe($evaluationsPerCheck * 2);
    });
});

describe('rendering', function (): void {
    it('can render the table', function (): void {
        Post::factory()->count(3)->create();

        livewire(TableTestComponent::class)
            ->assertSuccessful();
    });

    it('can render an empty table', function (): void {
        livewire(TableTestComponent::class)
            ->assertSuccessful();
    });

    it('can render a striped table', function (): void {
        Post::factory()->count(3)->create();

        livewire(StripedTableTestComponent::class)
            ->assertSuccessful();
    });

    it('can render a table with heading and description', function (): void {
        Post::factory()->count(3)->create();

        livewire(HeadingTableTestComponent::class)
            ->assertSuccessful();
    });

    it('can render a table with custom empty state', function (): void {
        livewire(EmptyStateTableTestComponent::class)
            ->assertSuccessful();
    });

    it('renders a delayed loading state for updates that change the displayed records', function (): void {
        Post::factory()->create();

        $html = livewire(TableTestComponent::class)
            ->assertSuccessful()
            ->html();

        expect($html)
            ->toContain('data-testid="table-loading-state"')
            ->toContain('wire:loading.delay.' . config('filament.livewire_loading_delay', 'default') . '.block')
            ->not->toContain('wire:loading.class.delay.' . config('filament.livewire_loading_delay', 'default') . '="fi-ta-content-loading"')
            ->not->toContain('wire:loading.attr.delay.' . config('filament.livewire_loading_delay', 'default') . '="inert"')
            ->toContain('wire:target="' . implode(',', Table::LOADING_TARGETS) . '"')
            ->and(strpos($html, 'data-testid="table-loading-state"'))
            ->toBeLessThan(strpos($html, 'class="fi-ta-table"'));
    });

    it('renders a delayed loading skeleton when enabled', function (): void {
        Post::factory()->create();

        $html = livewire(LoadingSkeletonTableTestComponent::class)
            ->assertSuccessful()
            ->html();

        expect($html)
            ->toContain('wire:loading.class.delay.' . config('filament.livewire_loading_delay', 'default') . '="fi-ta-content-loading"');
        expect($html)
            ->toContain('wire:loading.attr.delay.' . config('filament.livewire_loading_delay', 'default') . '="inert"');
    });

    it('preserves the header sort loading indicator when the loading skeleton is disabled', function (): void {
        Post::factory()->create();

        $html = livewire(SortableTableTestComponent::class)
            ->assertSuccessful()
            ->html();

        expect($html)->toContain('wire:target="sortTable(\'title\')"');
    });

    it('preserves the header sort loading indicator when the loading skeleton is enabled', function (): void {
        Post::factory()->create();

        $html = livewire(LoadingSkeletonSortableTableTestComponent::class)
            ->assertSuccessful()
            ->html();

        expect($html)->toContain('wire:target="sortTable(\'title\')"');
    });

    it('replaces the empty state icon with a loading indicator during updates that change the displayed records', function (): void {
        $html = livewire(EmptyStateTableTestComponent::class)
            ->assertSuccessful()
            ->html();

        expect($html)
            ->toContain('wire:loading.remove.delay.' . config('filament.livewire_loading_delay', 'default'))
            ->toContain('wire:loading.delay.' . config('filament.livewire_loading_delay', 'default'))
            ->toContain('wire:target="' . implode(',', Table::LOADING_TARGETS) . '"')
            ->toContain('fi-loading-indicator')
            ->not->toContain('wire:loading.class.delay.' . config('filament.livewire_loading_delay', 'default') . '="fi-ta-content-loading"');
    });

    it('can render `CONTENT_BEFORE` and `CONTENT_AFTER` hooks around the table content', function (): void {
        $contentBeforeData = null;
        $contentAfterData = null;

        registerTableContentRenderHooks(TableTestComponent::class, $contentBeforeData, $contentAfterData);

        Post::factory()->count(3)->create();

        $component = livewire(TableTestComponent::class)
            ->assertSuccessful();

        $html = $component->html();

        $contentBeforePosition = strpos($html, 'data-testid="table-content-before-hook"');
        $tableContentPosition = strpos($html, 'class="fi-ta-content-ctn fi-fixed-positioning-context"');
        $contentAfterPosition = strpos($html, 'data-testid="table-content-after-hook"');
        $paginationPosition = strpos($html, '<nav');

        expect($contentBeforePosition)->not->toBeFalse()
            ->and($tableContentPosition)->not->toBeFalse()
            ->and($contentAfterPosition)->not->toBeFalse()
            ->and($paginationPosition)->not->toBeFalse()
            ->and($contentBeforePosition)->toBeLessThan($tableContentPosition)
            ->and($tableContentPosition)->toBeLessThan($contentAfterPosition)
            ->and($contentAfterPosition)->toBeLessThan($paginationPosition)
            ->and($contentBeforeData)->toHaveKeys(['hasPagination', 'records', 'table'])
            ->and($contentBeforeData['hasPagination'])->toBeTrue()
            ->and($contentBeforeData['records'])->toBeInstanceOf(LengthAwarePaginator::class)
            ->and($contentBeforeData['table'])->toBeInstanceOf(Table::class)
            ->and($contentAfterData['hasPagination'])->toBeTrue()
            ->and($contentAfterData['records'])->toBe($contentBeforeData['records'])
            ->and($contentAfterData['table'])->toBe($contentBeforeData['table']);
    });

    it('can render `CONTENT_BEFORE` and `CONTENT_AFTER` hooks around the empty state', function (): void {
        $contentBeforeData = null;
        $contentAfterData = null;

        registerTableContentRenderHooks(EmptyStateTableTestComponent::class, $contentBeforeData, $contentAfterData);

        $html = livewire(EmptyStateTableTestComponent::class)
            ->assertSuccessful()
            ->html();

        $contentBeforePosition = strpos($html, 'data-testid="table-content-before-hook"');
        $emptyStatePosition = strpos($html, 'No posts yet');
        $contentAfterPosition = strpos($html, 'data-testid="table-content-after-hook"');

        expect($contentBeforePosition)->not->toBeFalse()
            ->and($emptyStatePosition)->not->toBeFalse()
            ->and($contentAfterPosition)->not->toBeFalse()
            ->and($contentBeforePosition)->toBeLessThan($emptyStatePosition)
            ->and($emptyStatePosition)->toBeLessThan($contentAfterPosition)
            ->and($contentBeforeData['hasPagination'])->toBeFalse()
            ->and($contentBeforeData['records'])->toBeInstanceOf(LengthAwarePaginator::class)
            ->and($contentBeforeData['records'])->toBeEmpty()
            ->and($contentAfterData['records'])->toBe($contentBeforeData['records']);
    });

    it('provides unloaded and loaded records to content render hooks with lazy loading', function (string $loadingMethod): void {
        $contentBeforeData = null;
        $contentAfterData = null;

        registerTableContentRenderHooks(LazyLoadedTableTestComponent::class, $contentBeforeData, $contentAfterData);

        Post::factory()->create();

        $component = livewire(LazyLoadedTableTestComponent::class, ['loadingMethod' => $loadingMethod])
            ->assertSuccessful();

        expect($contentBeforeData['hasPagination'])->toBeFalse()
            ->and($contentBeforeData['records'])->toBeNull()
            ->and($contentAfterData['records'])->toBeNull();

        $component->call('loadTable');

        expect($contentBeforeData['hasPagination'])->toBeTrue()
            ->and($contentBeforeData['records'])->toBeInstanceOf(LengthAwarePaginator::class)
            ->and($contentBeforeData['records'])->toHaveCount(1)
            ->and($contentAfterData['records'])->toBe($contentBeforeData['records']);
    })->with(['lazyLoaded', 'deferLoading']);

    it('provides a collection and no pagination to content render hooks when pagination is disabled', function (): void {
        $contentBeforeData = null;
        $contentAfterData = null;

        registerTableContentRenderHooks(UnpaginatedTableTestComponent::class, $contentBeforeData, $contentAfterData);

        Post::factory()->count(3)->create();

        livewire(UnpaginatedTableTestComponent::class)
            ->assertSuccessful();

        expect($contentBeforeData['hasPagination'])->toBeFalse()
            ->and($contentBeforeData['records'])->toBeInstanceOf(Collection::class)
            ->and($contentBeforeData['records'])->toHaveCount(3)
            ->and($contentAfterData['records'])->toBe($contentBeforeData['records']);
    });

    it('keeps `CONTENT_BEFORE` and `CONTENT_AFTER` around the table content after an update', function (): void {
        Artisan::call('filament:assets');

        $this->actingAs(User::factory()->create());

        Post::query()->delete();

        Post::factory()->count(2)->create();

        $hookOrder = '[data-testid="table-content-before-hook"] + .fi-ta-content-ctn + [data-testid="table-content-after-hook"] + nav.fi-pagination';

        visit(TableRenderHooksBrowserTest::getUrl(isAbsolute: false))
            ->assertDontSee('Created by render hook test')
            ->assertPresent($hookOrder)
            ->click('[data-testid="create-post"]')
            ->assertSee('Created by render hook test')
            ->assertPresent($hookOrder)
            ->assertNoAccessibilityIssues();

        visit(TableRenderHooksBrowserTest::getUrl(isAbsolute: false))
            ->inDarkMode()
            ->assertPresent($hookOrder)
            ->assertNoAccessibilityIssues();
    });

    it('renders accessible table loading states in light and dark modes', function (): void {
        Artisan::call('filament:assets');

        $this->actingAs(User::factory()->create());

        Post::query()->delete();

        Post::factory()->create(['title' => 'Short']);
        Post::factory()->create(['title' => 'A much longer title']);

        visit(TableRenderHooksBrowserTest::getUrl(isAbsolute: false))
            ->assertAttribute('[data-testid="table-loading-state"]', 'role', 'status')
            ->assertAttribute('[data-testid="table-loading-state"]', 'aria-live', 'polite')
            ->assertNoAccessibilityIssues();

        visit(TableRenderHooksBrowserTest::getUrl(isAbsolute: false))
            ->inDarkMode()
            ->assertPresent('[data-testid="table-loading-state"]')
            ->assertNoAccessibilityIssues();

        Post::query()->delete();

        visit(TableRenderHooksBrowserTest::getUrl(isAbsolute: false))
            ->assertPresent('.fi-ta-empty-state-icon-bg .fi-loading-indicator')
            ->assertNoAccessibilityIssues();

        visit(TableRenderHooksBrowserTest::getUrl(isAbsolute: false))
            ->inDarkMode()
            ->assertPresent('.fi-ta-empty-state-icon-bg .fi-loading-indicator')
            ->assertNoAccessibilityIssues();
    });

});

function registerTableContentRenderHooks(string $scope, ?array &$contentBeforeData, ?array &$contentAfterData): void
{
    FilamentView::registerRenderHook(
        TablesRenderHook::CONTENT_BEFORE,
        static function (array $data) use (&$contentBeforeData): string {
            $contentBeforeData = $data;

            return '<div data-testid="table-content-before-hook"></div>';
        },
        scopes: $scope,
    );

    FilamentView::registerRenderHook(
        TablesRenderHook::CONTENT_AFTER,
        static function (array $data) use (&$contentAfterData): string {
            $contentAfterData = $data;

            return '<div data-testid="table-content-after-hook"></div>';
        },
        scopes: $scope,
    );
}

class TableTestComponent extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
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
            ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

class ReplacedActionsTableTestComponent extends TableTestComponent
{
    public function table(Table $table): Table
    {
        $replaced = fn () => $this->dispatch('replaced-called');

        return parent::table($table)
            ->columns([
                Tables\Columns\TextColumn::make('title')->action(Action::make('replacedColumn')->action($replaced)),
                Tables\Columns\Layout\Stack::make([
                    Tables\Columns\TextColumn::make('content')->action(Action::make('replacedLayoutColumn')->action($replaced)),
                ]),
            ])
            ->headerActions([Action::make('header')->action(static fn () => null)])
            ->recordActions([Action::make('record')->action(static fn () => null)])
            ->emptyStateActions([
                Action::make('replacedEmptyState')->action($replaced),
                ActionGroup::make([Action::make('replacedGroupedEmptyState')->action($replaced)]),
                Action::make('sharedEmptyState')->action($replaced),
            ])
            ->columns([
                Tables\Columns\TextColumn::make('title')->action(Action::make('newColumn')->action(static fn () => null)),
            ])
            ->emptyStateActions([
                Action::make('sharedEmptyState')->visible(false)->action($replaced),
            ]);
    }
}

class StripedTableTestComponent extends TableTestComponent
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->striped();
    }
}

class FixedPageSizeTableTestComponent extends TableTestComponent
{
    public function mount(): void
    {
        $this->tableRecordsPerPage = 7;
    }
}

class LoadingSkeletonTableTestComponent extends TableTestComponent
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->loadingSkeleton();
    }
}

class SortableTableTestComponent extends TableTestComponent
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->columns([
                Tables\Columns\TextColumn::make('title')
                    ->sortable(),
            ]);
    }
}

class LoadingSkeletonSortableTableTestComponent extends SortableTableTestComponent
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->loadingSkeleton();
    }
}

class ToggleableSortableTableTestComponent extends TableTestComponent
{
    public string $defaultSortColumn = 'email';

    public string $defaultSortDirection = 'asc';

    public bool $isAggregateColumnSortable = true;

    public bool $usesDefaultSortClosure = false;

    public function table(Table $table): Table
    {
        return $table
            ->query(User::query())
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->sortable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('posts_count')
                    ->counts('posts')
                    ->when($this->isAggregateColumnSortable, static fn (Tables\Columns\TextColumn $column) => $column->sortable())
                    ->toggleable(),
            ])
            ->defaultSort(
                $this->usesDefaultSortClosure ? fn (): string => $this->defaultSortColumn : $this->defaultSortColumn,
                $this->defaultSortDirection,
            )
            ->persistSortInSession();
    }
}

class ToggleableSortableCustomDataTableTestComponent extends TableTestComponent
{
    public bool $usesSortTuple = false;

    public function table(Table $table): Table
    {
        $records = collect([
            1 => ['id' => 1, 'title' => 'Bravo'],
            2 => ['id' => 2, 'title' => 'Charlie'],
            3 => ['id' => 3, 'title' => 'Alpha'],
        ]);

        return $table
            ->records($this->usesSortTuple
                ? static fn (array $sort): Collection => $records->sortBy($sort[0] ?? 'id', descending: $sort[1] === 'desc')
                : static fn (?string $sortColumn, ?string $sortDirection): Collection => $records->sortBy($sortColumn ?? 'id', descending: $sortDirection === 'desc'))
            ->columns([
                Tables\Columns\TextColumn::make('title')
                    ->sortable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('id'),
            ])
            ->persistSortInSession();
    }
}

class MappedDefaultSortTableTestComponent extends TableTestComponent
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->columns([
                Tables\Columns\TextColumn::make('title'),
                Tables\Columns\TextColumn::make('display_title')
                    ->state(static fn (Post $record): string => $record->title)
                    ->sortable(['title'])
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('display_title');
    }
}

class HeadingTableTestComponent extends TableTestComponent
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->heading('Posts')
            ->description('All blog posts');
    }
}

class EmptyStateTableTestComponent extends TableTestComponent
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->emptyStateHeading('No posts yet')
            ->emptyStateDescription('Create your first post.');
    }
}

class LazyLoadedTableTestComponent extends TableTestComponent
{
    public string $loadingMethod = 'lazyLoaded';

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->{$this->loadingMethod}();
    }
}

class UnpaginatedTableTestComponent extends TableTestComponent
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->paginated(false);
    }
}

class QueryStringTableTestComponent extends TableTestComponent
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->queryStringIdentifier('posts');
    }
}

class IdentifiedQueryStringTableTestComponent extends TableTestComponent
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->identifier('persisted-posts')
            ->queryStringIdentifier('url-posts');
    }
}

class PersistedTableTestComponent extends TableTestComponent
{
    public ?string $tableIdentifier = null;

    public function table(Table $table): Table
    {
        return $table
            ->query(Post::query())
            ->identifier($this->tableIdentifier)
            ->columns([
                Tables\Columns\TextColumn::make('title')
                    ->searchable(isIndividual: true)
                    ->sortable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('content')
                    ->toggleable(),
            ])
            ->filters([
                Filter::make('is_published'),
            ])
            ->groups([
                Group::make('title'),
            ])
            ->paginationPageOptions([5, 10])
            ->defaultPaginationPageOption(10)
            ->reorderableColumns()
            ->persistInSession();
    }
}

class PersistedSearchUrlTableTestComponent extends PersistedTableTestComponent
{
    #[Url(as: 'search')]
    public $tableSearch = '';
}

class PersistedStateUrlTableTestComponent extends PersistedTableTestComponent
{
    public bool $persistsState = true;

    public bool $defersFilters = true;

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->persistInSession($this->persistsState)
            ->deferFilters($this->defersFilters);
    }

    /**
     * @return array<int, string>
     */
    protected function queryString(): array
    {
        return ['tableColumnSearches', 'tableSort', 'tableGrouping', 'tableFilters'];
    }
}

class PersistedReservedColumnSearchTableTestComponent extends PersistedStateUrlTableTestComponent
{
    public function table(Table $table): Table
    {
        return parent::table($table)->columns([
            Tables\Columns\TextColumn::make('length')->searchable(isIndividual: true, isGlobal: false),
        ]);
    }
}

class HeadingLevelTableTestComponent extends TableTestComponent
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->rootHeadingLevel(3);
    }
}

class RecordUrlTableTestComponent extends TableTestComponent
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->recordUrl(static fn (Post $record): string => "/posts/{$record->getKey()}");
    }
}

class CountedVisibilityTableTestComponent extends TableTestComponent
{
    public static int $evaluations = 0;

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->recordActions([
                ActionGroup::make([
                    Action::make('counted')
                        ->visible(static function (): bool {
                            CountedVisibilityTableTestComponent::$evaluations++;

                            return true;
                        })
                        ->action(static fn () => null),
                ]),
            ]);
    }
}
