<?php

namespace Filament\Tests\Forms\Components;

use DOMDocument;
use DOMXPath;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function Filament\Tests\livewire;

uses(TestCase::class);

beforeEach(function (): void {
    require_once __DIR__ . '/../../../../packages/forms/src/helpers.php';
});

describe('properties', function (): void {
    it('returns a default translation for `getAddActionLabel()` when not customized', function (): void {
        $builder = Builder::make('content');

        $label = $builder->getAddActionLabel();

        expect($label)->toBeString();
        expect($label)->not->toBeEmpty();
    });

    it('preserves leading acronyms when casting an `Htmlable` label for the add action', function (): void {
        $label = new class('<strong>URL blocks</strong>') extends HtmlString
        {
            public function __toString(): string
            {
                return 'URL blocks';
            }
        };

        $builder = Builder::make('blocks')->label($label);

        expect($builder->getAddActionLabel())->toBe('Add to URL blocks');
    });

    it('can set `addActionLabel()` and get with `getAddActionLabel()`', function (): void {
        $builder = Builder::make('content')
            ->addActionLabel('Add content block');

        expect($builder->getAddActionLabel())->toBe('Add content block');
    });

    it('can set `addActionLabel()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->addActionLabel(static fn (): string => 'Add custom block');

        expect($builder->getAddActionLabel())->toBe('Add custom block');
    });

    it('returns a default translation for `getAddBetweenActionLabel()` when not customized', function (): void {
        $builder = Builder::make('content');

        $label = $builder->getAddBetweenActionLabel();

        expect($label)->toBeString();
        expect($label)->not->toBeEmpty();
    });

    it('can set `addBetweenActionLabel()` and get with `getAddBetweenActionLabel()`', function (): void {
        $builder = Builder::make('content')
            ->addBetweenActionLabel('Insert block here');

        expect($builder->getAddBetweenActionLabel())->toBe('Insert block here');
    });

    it('can set `addBetweenActionLabel()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->addBetweenActionLabel(static fn (): string => 'Dynamic Insert');

        expect($builder->getAddBetweenActionLabel())->toBe('Dynamic Insert');
    });

    it('can set `labelBetweenItems()` and get with `getLabelBetweenItems()`', function (): void {
        $builder = Builder::make('content')
            ->labelBetweenItems('or');

        expect($builder->getLabelBetweenItems())->toBe('or');
    });

    it('returns `null` for `getLabelBetweenItems()` by default', function (): void {
        $builder = Builder::make('content');

        expect($builder->getLabelBetweenItems())->toBeNull();
    });

    it('can set `labelBetweenItems()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->labelBetweenItems(static fn (): string => 'then');

        expect($builder->getLabelBetweenItems())->toBe('then');
    });

    it('can set `reorderableWithDragAndDrop()` to false and check `isReorderableWithDragAndDrop()`', function (): void {
        $builder = Builder::make('content')
            ->reorderableWithDragAndDrop(false);

        expect($builder->isReorderableWithDragAndDrop())->toBeFalse();
    });

    it('can set `blockLabels()` and check `hasBlockLabels()`', function (): void {
        $withLabels = Builder::make('content')->blockLabels();
        $withoutLabels = Builder::make('content')->blockLabels(false);

        expect($withLabels->hasBlockLabels())->toBeTrue();
        expect($withoutLabels->hasBlockLabels())->toBeFalse();
    });

    it('has `hasBlockLabels()` returning true by default', function (): void {
        $builder = Builder::make('content');

        expect($builder->hasBlockLabels())->toBeTrue();
    });

    it('can set `blockNumbers()` and check `hasBlockNumbers()`', function (): void {
        $withNumbers = Builder::make('content')->blockNumbers();
        $withoutNumbers = Builder::make('content')->blockNumbers(false);

        expect($withNumbers->hasBlockNumbers())->toBeTrue();
        expect($withoutNumbers->hasBlockNumbers())->toBeFalse();
    });

    it('has `hasBlockNumbers()` returning true by default', function (): void {
        $builder = Builder::make('content');

        expect($builder->hasBlockNumbers())->toBeTrue();
    });

    it('can set `blockIcons()` and check `hasBlockIcons()`', function (): void {
        $withIcons = Builder::make('content')->blockIcons();
        $withoutIcons = Builder::make('content')->blockIcons(false);

        expect($withIcons->hasBlockIcons())->toBeTrue();
        expect($withoutIcons->hasBlockIcons())->toBeFalse();
    });

    it('has `hasBlockIcons()` returning false by default', function (): void {
        $builder = Builder::make('content');

        expect($builder->hasBlockIcons())->toBeFalse();
    });

    it('can set `blockHeaders()` and check `hasBlockHeaders()`', function (): void {
        $withHeaders = Builder::make('content')->blockHeaders();
        $withoutHeaders = Builder::make('content')->blockHeaders(false);

        expect($withHeaders->hasBlockHeaders())->toBeTrue();
        expect($withoutHeaders->hasBlockHeaders())->toBeFalse();
    });

    it('has `hasBlockHeaders()` returning true by default', function (): void {
        $builder = Builder::make('content');

        expect($builder->hasBlockHeaders())->toBeTrue();
    });

    it('can set `blockPreviews()` and check `hasBlockPreviews()`', function (): void {
        $withPreviews = Builder::make('content')->blockPreviews();
        $withoutPreviews = Builder::make('content')->blockPreviews(false);

        expect($withPreviews->hasBlockPreviews())->toBeTrue();
        expect($withoutPreviews->hasBlockPreviews())->toBeFalse();
    });

    it('has `hasBlockPreviews()` returning false by default', function (): void {
        $builder = Builder::make('content');

        expect($builder->hasBlockPreviews())->toBeFalse();
    });

    it('can set `blockPreviews()` with interactive and check `hasInteractiveBlockPreviews()`', function (): void {
        $interactive = Builder::make('content')->blockPreviews(areInteractive: true);
        $nonInteractive = Builder::make('content')->blockPreviews();

        expect($interactive->hasInteractiveBlockPreviews())->toBeTrue();
        expect($nonInteractive->hasInteractiveBlockPreviews())->toBeFalse();
    });

    it('can set `truncateBlockLabel()` and check `isBlockLabelTruncated()`', function (): void {
        $truncated = Builder::make('content')->truncateBlockLabel();
        $notTruncated = Builder::make('content')->truncateBlockLabel(false);

        expect($truncated->isBlockLabelTruncated())->toBeTrue();
        expect($notTruncated->isBlockLabelTruncated())->toBeFalse();
    });

    it('has `isBlockLabelTruncated()` returning true by default', function (): void {
        $builder = Builder::make('content');

        expect($builder->isBlockLabelTruncated())->toBeTrue();
    });

    it('can set `truncateBlockLabel()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->truncateBlockLabel(static fn (): bool => false);

        expect($builder->isBlockLabelTruncated())->toBeFalse();
    });

    it('can set `partiallyRenderAfterActionsCalled()` and check `shouldPartiallyRenderAfterActionsCalled()`', function (): void {
        $enabled = Builder::make('content')->partiallyRenderAfterActionsCalled();
        $disabled = Builder::make('content')->partiallyRenderAfterActionsCalled(false);
        $liveEnabled = Builder::make('content')->live()->partiallyRenderAfterActionsCalled();

        expect($enabled->shouldPartiallyRenderAfterActionsCalled())->toBeTrue();
        expect($disabled->shouldPartiallyRenderAfterActionsCalled())->toBeFalse();
        expect($liveEnabled->shouldPartiallyRenderAfterActionsCalled())->toBeTrue();
    });

    it('can set `addActionAlignment()` and get with `getAddActionAlignment()`', function (): void {
        $builder = Builder::make('content')
            ->addActionAlignment('center');

        expect($builder->getAddActionAlignment())->toBe(Alignment::Center);
    });

    it('returns `null` for `getAddActionAlignment()` by default', function (): void {
        $builder = Builder::make('content');

        expect($builder->getAddActionAlignment())->toBeNull();
    });

    it('can set `blockPickerColumns()` and get with `getBlockPickerColumns()`', function (): void {
        $builder = Builder::make('content')
            ->blockPickerColumns(3);

        expect($builder->getBlockPickerColumns('lg'))->toBe(3);
    });

    it('can set `blockPickerColumns()` with responsive breakpoints', function (): void {
        $builder = Builder::make('content')
            ->blockPickerColumns(['default' => 1, 'sm' => 2, 'lg' => 3]);

        expect($builder->getBlockPickerColumns('default'))->toBe(1);
        expect($builder->getBlockPickerColumns('sm'))->toBe(2);
        expect($builder->getBlockPickerColumns('lg'))->toBe(3);
        expect($builder->getBlockPickerColumns('xl'))->toBeNull();
    });

    it('can set `blockPickerColumns()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->blockPickerColumns(static fn (): int => 2);

        expect($builder->getBlockPickerColumns('lg'))->toBe(2);
    });

    it('can set `blockPickerWidth()` and get with `getBlockPickerWidth()`', function (): void {
        $builder = Builder::make('content')
            ->blockPickerWidth('xl');

        expect($builder->getBlockPickerWidth())->toBe('xl');
    });

    it('can set `blockPickerWidth()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->blockPickerWidth(static fn (): string => 'lg');

        expect($builder->getBlockPickerWidth())->toBe('lg');
    });

    it('can return correct action names', function (): void {
        $builder = Builder::make('content');

        expect($builder->getAddActionName())->toBe('add');
        expect($builder->getAddBetweenActionName())->toBe('addBetween');
        expect($builder->getCloneActionName())->toBe('clone');
        expect($builder->getDeleteActionName())->toBe('delete');
        expect($builder->getMoveDownActionName())->toBe('moveDown');
        expect($builder->getMoveUpActionName())->toBe('moveUp');
        expect($builder->getReorderActionName())->toBe('reorder');
        expect($builder->getCollapseActionName())->toBe('collapse');
        expect($builder->getExpandActionName())->toBe('expand');
        expect($builder->getCollapseAllActionName())->toBe('collapseAll');
        expect($builder->getExpandAllActionName())->toBe('expandAll');
        expect($builder->getEditActionName())->toBe('edit');
    });

    it('returns `1` for `getHeadingsCount()` when block labels are enabled (default)', function (): void {
        $builder = Builder::make('content');

        expect($builder->getHeadingsCount())->toBe(1);
    });

    it('returns `0` for `getHeadingsCount()` when block labels are disabled', function (): void {
        $builder = Builder::make('content')
            ->blockLabels(false);

        expect($builder->getHeadingsCount())->toBe(0);
    });

    it('returns fluent `$this` from `blocks()`', function (): void {
        $builder = Builder::make('content');

        $result = $builder->blocks([]);

        expect($result)->toBe($builder);
    });

    it('returns `false` for `hasBlockPreviews()` by default', function (): void {
        $builder = Builder::make('content');

        expect($builder->hasBlockPreviews())->toBeFalse();
        expect($builder->hasInteractiveBlockPreviews())->toBeFalse();
    });
});

describe('boolean properties', function (): void {
    it('defaults `isAddable()` to `true`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content'),
            ])
            ->fill();

        expect($builder->isAddable())->toBeTrue();
    });

    it('can set `addable()` to `false`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')->addable(false),
            ])
            ->fill();

        expect($builder->isAddable())->toBeFalse();
    });

    it('can set `addable()` with a `Closure`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')
                    ->addable(static fn (): bool => false),
            ])
            ->fill();

        expect($builder->isAddable())->toBeFalse();
    });

    it('defaults `isDeletable()` to `true`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content'),
            ])
            ->fill();

        expect($builder->isDeletable())->toBeTrue();
    });

    it('can set `deletable()` to `false`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')->deletable(false),
            ])
            ->fill();

        expect($builder->isDeletable())->toBeFalse();
    });

    it('can set `deletable()` with a `Closure`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')
                    ->deletable(static fn (): bool => false),
            ])
            ->fill();

        expect($builder->isDeletable())->toBeFalse();
    });

    it('defaults `isReorderable()` to `true`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content'),
            ])
            ->fill();

        expect($builder->isReorderable())->toBeTrue();
    });

    it('can set `reorderable()` to `false`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')->reorderable(false),
            ])
            ->fill();

        expect($builder->isReorderable())->toBeFalse();
    });

    it('can set `reorderable()` with a `Closure`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')
                    ->reorderable(static fn (): bool => false),
            ])
            ->fill();

        expect($builder->isReorderable())->toBeFalse();
    });

    it('defaults `isReorderableWithButtons()` to `false`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content'),
            ])
            ->fill();

        expect($builder->isReorderableWithButtons())->toBeFalse();
    });

    it('can set `reorderableWithButtons()`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')->reorderableWithButtons(),
            ])
            ->fill();

        expect($builder->isReorderableWithButtons())->toBeTrue();
    });

    it('can set `reorderableWithButtons()` with a `Closure`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')
                    ->reorderableWithButtons(static fn (): bool => true),
            ])
            ->fill();

        expect($builder->isReorderableWithButtons())->toBeTrue();
    });

    it('defaults `isReorderableWithDragAndDrop()` to `true`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content'),
            ])
            ->fill();

        expect($builder->isReorderableWithDragAndDrop())->toBeTrue();
    });

    it('can set `reorderableWithDragAndDrop()` with a `Closure`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')
                    ->reorderableWithDragAndDrop(static fn (): bool => false),
            ])
            ->fill();

        expect($builder->isReorderableWithDragAndDrop())->toBeFalse();
    });

    it('can set `blockLabels()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->blockLabels(static fn (): bool => false);

        expect($builder->hasBlockLabels())->toBeFalse();
    });

    it('can set `blockNumbers()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->blockNumbers(static fn (): bool => false);

        expect($builder->hasBlockNumbers())->toBeFalse();
    });

    it('can set `blockIcons()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->blockIcons(static fn (): bool => true);

        expect($builder->hasBlockIcons())->toBeTrue();
    });

    it('can set `blockHeaders()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->blockHeaders(static fn (): bool => false);

        expect($builder->hasBlockHeaders())->toBeFalse();
    });

    it('can set `blockPreviews()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->blockPreviews(static fn (): bool => true);

        expect($builder->hasBlockPreviews())->toBeTrue();
    });

    it('can set `partiallyRenderAfterActionsCalled()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->partiallyRenderAfterActionsCalled(static fn (): bool => false);

        expect($builder->shouldPartiallyRenderAfterActionsCalled())->toBeFalse();
    });

    it('defaults `shouldPartiallyRenderAfterActionsCalled()` based on `live()`', function (): void {
        [$default, $live, $conditionallyLive, $conditionallyNotLive] = Schema::make(Livewire::make())
            ->components([
                Builder::make('default'),
                Builder::make('live')->live(),
                Builder::make('conditionallyLive')->live(condition: static fn (): bool => true),
                Builder::make('conditionallyNotLive')->live(condition: static fn (): bool => false),
            ])
            ->getComponents();

        expect($default->shouldPartiallyRenderAfterActionsCalled())->toBeTrue();
        expect($live->shouldPartiallyRenderAfterActionsCalled())->toBeFalse();
        expect($conditionallyLive->shouldPartiallyRenderAfterActionsCalled())->toBeFalse();
        expect($conditionallyNotLive->shouldPartiallyRenderAfterActionsCalled())->toBeTrue();
    });

    it('evaluates item restrictions against the cloned builder', function (): void {
        $isLocked = static fn (Builder $component): bool => $component->getStatePath() === 'locked';
        $builder = Builder::make('content')
            ->disableItemCreation($isLocked)
            ->disableItemDeletion($isLocked)
            ->disableItemMovement($isLocked);

        Schema::make(Livewire::make())->components([$builder])->fill();

        $clone = $builder->getClone()->statePath('locked');

        expect($clone->isAddable())->toBeFalse()
            ->and($clone->isDeletable())->toBeFalse()
            ->and($clone->isReorderable())->toBeFalse();
    });
});

describe('disabled interaction logic', function (): void {
    it('returns `false` for `isAddable()` when disabled', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')->disabled(),
            ])
            ->fill();

        expect($builder->isAddable())->toBeFalse();
    });

    it('returns `false` for `isDeletable()` when disabled', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')->disabled(),
            ])
            ->fill();

        expect($builder->isDeletable())->toBeFalse();
    });

    it('returns `false` for `isReorderable()` when disabled', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')->disabled(),
            ])
            ->fill();

        expect($builder->isReorderable())->toBeFalse();
    });

    it('returns `false` for `isReorderableWithDragAndDrop()` when `reorderable()` is `false`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')
                    ->reorderableWithDragAndDrop()
                    ->reorderable(false),
            ])
            ->fill();

        expect($builder->isReorderableWithDragAndDrop())->toBeFalse();
    });

    it('returns `false` for `isReorderableWithButtons()` when `reorderable()` is `false`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')
                    ->reorderableWithButtons()
                    ->reorderable(false),
            ])
            ->fill();

        expect($builder->isReorderableWithButtons())->toBeFalse();
    });
});

describe('item count limits', function (): void {
    it('returns `null` for `getMaxItems()` by default', function (): void {
        $builder = Builder::make('content');

        expect($builder->getMaxItems())->toBeNull();
    });

    it('can set `maxItems()`', function (): void {
        $builder = Builder::make('content')->maxItems(5);

        expect($builder->getMaxItems())->toBe(5);
    });

    it('can set `maxItems()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->maxItems(static fn (): int => 10);

        expect($builder->getMaxItems())->toBe(10);
    });

    it('returns `null` for `getMinItems()` by default', function (): void {
        $builder = Builder::make('content');

        expect($builder->getMinItems())->toBeNull();
    });

    it('can set `minItems()`', function (): void {
        $builder = Builder::make('content')->minItems(2);

        expect($builder->getMinItems())->toBe(2);
    });

    it('can set `minItems()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->minItems(static fn (): int => 3);

        expect($builder->getMinItems())->toBe(3);
    });
});

describe('reorder animation', function (): void {
    it('defaults `getReorderAnimationDuration()` to `300`', function (): void {
        $builder = Builder::make('content');

        expect($builder->getReorderAnimationDuration())->toBe(300);
    });

    it('can set `reorderAnimationDuration()`', function (): void {
        $builder = Builder::make('content')
            ->reorderAnimationDuration(500);

        expect($builder->getReorderAnimationDuration())->toBe(500);
    });

    it('can set `reorderAnimationDuration()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->reorderAnimationDuration(static fn (): int => 0);

        expect($builder->getReorderAnimationDuration())->toBe(0);
    });
});

describe('collapsing', function (): void {
    it('defaults `isCollapsible()` to `false`', function (): void {
        $builder = Builder::make('content');

        expect($builder->isCollapsible())->toBeFalse();
    });

    it('can set `collapsible()`', function (): void {
        $builder = Builder::make('content')->collapsible();

        expect($builder->isCollapsible())->toBeTrue();
    });

    it('can set `collapsible()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->collapsible(static fn (): bool => true);

        expect($builder->isCollapsible())->toBeTrue();
    });

    it('defaults `isCollapsed()` to `false`', function (): void {
        $builder = Builder::make('content');

        expect($builder->isCollapsed())->toBeFalse();
    });

    it('can set `collapsed()` and it makes the component collapsible', function (): void {
        $builder = Builder::make('content')->collapsed();

        expect($builder->isCollapsed())->toBeTrue();
        expect($builder->isCollapsible())->toBeTrue();
    });

    it('can set `collapsed()` without making collapsible using `shouldMakeComponentCollapsible: false`', function (): void {
        $builder = Builder::make('content')
            ->collapsed(true, shouldMakeComponentCollapsible: false);

        expect($builder->isCollapsed())->toBeTrue();
        expect($builder->isCollapsible())->toBeFalse();
    });

    it('defaults `shouldPersistCollapsed()` to `false`', function (): void {
        $builder = Builder::make('content');

        expect($builder->shouldPersistCollapsed())->toBeFalse();
    });

    it('can set `persistCollapsed()`', function (): void {
        $builder = Builder::make('content')->persistCollapsed();

        expect($builder->shouldPersistCollapsed())->toBeTrue();
    });

    it('can set `persistCollapsed()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->persistCollapsed(static fn (): bool => true);

        expect($builder->shouldPersistCollapsed())->toBeTrue();
    });
});

describe('`getBlockPickerWidth()` logic', function (): void {
    it('returns `null` when `blockPickerWidth()` is not set and columns are empty', function (): void {
        $builder = Builder::make('content')
            ->blockPickerColumns([]);

        expect($builder->getBlockPickerWidth())->toBeNull();
    });

    it('returns `md` when max column count is `2`', function (): void {
        $builder = Builder::make('content')
            ->blockPickerColumns(2);

        expect($builder->getBlockPickerWidth())->toBe('md');
    });

    it('returns `2xl` when max column count is `3`', function (): void {
        $builder = Builder::make('content')
            ->blockPickerColumns(3);

        expect($builder->getBlockPickerWidth())->toBe('2xl');
    });

    it('returns `4xl` when max column count is `4`', function (): void {
        $builder = Builder::make('content')
            ->blockPickerColumns(4);

        expect($builder->getBlockPickerWidth())->toBe('4xl');
    });

    it('returns `6xl` when max column count is `5`', function (): void {
        $builder = Builder::make('content')
            ->blockPickerColumns(5);

        expect($builder->getBlockPickerWidth())->toBe('6xl');
    });

    it('returns `7xl` when max column count is `6`', function (): void {
        $builder = Builder::make('content')
            ->blockPickerColumns(6);

        expect($builder->getBlockPickerWidth())->toBe('7xl');
    });

    it('returns `null` for unmapped column counts', function (): void {
        $builder = Builder::make('content')
            ->blockPickerColumns(7);

        expect($builder->getBlockPickerWidth())->toBeNull();
    });

    it('prioritizes explicit `blockPickerWidth()` over computed width', function (): void {
        $builder = Builder::make('content')
            ->blockPickerColumns(6)
            ->blockPickerWidth('sm');

        expect($builder->getBlockPickerWidth())->toBe('sm');
    });
});

describe('`getAddActionAlignment()` logic', function (): void {
    it('converts string to `Alignment` enum', function (): void {
        $builder = Builder::make('content')
            ->addActionAlignment('center');

        expect($builder->getAddActionAlignment())->toBe(Alignment::Center);
    });

    it('passes through non-enum string as-is', function (): void {
        $builder = Builder::make('content')
            ->addActionAlignment('custom-value');

        expect($builder->getAddActionAlignment())->toBe('custom-value');
    });

    it('accepts `Alignment` enum directly', function (): void {
        $builder = Builder::make('content')
            ->addActionAlignment(Alignment::End);

        expect($builder->getAddActionAlignment())->toBe(Alignment::End);
    });

    it('can set `addActionAlignment()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->addActionAlignment(static fn (): string => 'start');

        expect($builder->getAddActionAlignment())->toBe(Alignment::Start);
    });
});

describe('action modifier callbacks', function (): void {
    it('can modify `addAction()` using callback', function (): void {
        $builder = Builder::make('content')
            ->addAction(static fn (Action $action) => $action->label('Custom Add'));

        $action = $builder->getAddAction();

        expect($action->getLabel())->toBe('Custom Add');
    });

    it('can modify `addBetweenAction()` using callback', function (): void {
        $builder = Builder::make('content')
            ->addBetweenAction(static fn (Action $action) => $action->label('Custom Insert'));

        $action = $builder->getAddBetweenAction();

        expect($action->getLabel())->toBe('Custom Insert');
    });

    it('can modify `cloneAction()` using callback', function (): void {
        $builder = Builder::make('content')
            ->cloneAction(static fn (Action $action) => $action->label('Duplicate'));

        $action = $builder->getCloneAction();

        expect($action->getLabel())->toBe('Duplicate');
    });

    it('can modify `deleteAction()` using callback', function (): void {
        $builder = Builder::make('content')
            ->deleteAction(static fn (Action $action) => $action->label('Remove'));

        $action = $builder->getDeleteAction();

        expect($action->getLabel())->toBe('Remove');
    });

    it('can modify `moveDownAction()` using callback', function (): void {
        $builder = Builder::make('content')
            ->moveDownAction(static fn (Action $action) => $action->label('Shift Down'));

        $action = $builder->getMoveDownAction();

        expect($action->getLabel())->toBe('Shift Down');
    });

    it('can modify `moveUpAction()` using callback', function (): void {
        $builder = Builder::make('content')
            ->moveUpAction(static fn (Action $action) => $action->label('Shift Up'));

        $action = $builder->getMoveUpAction();

        expect($action->getLabel())->toBe('Shift Up');
    });

    it('can modify `reorderAction()` using callback', function (): void {
        $builder = Builder::make('content')
            ->reorderAction(static fn (Action $action) => $action->label('Sort'));

        $action = $builder->getReorderAction();

        expect($action->getLabel())->toBe('Sort');
    });

    it('can modify `collapseAction()` using callback', function (): void {
        $builder = Builder::make('content')
            ->collapseAction(static fn (Action $action) => $action->label('Fold'));

        $action = $builder->getCollapseAction();

        expect($action->getLabel())->toBe('Fold');
    });

    it('can modify `expandAction()` using callback', function (): void {
        $builder = Builder::make('content')
            ->expandAction(static fn (Action $action) => $action->label('Unfold'));

        $action = $builder->getExpandAction();

        expect($action->getLabel())->toBe('Unfold');
    });

    it('can modify `collapseAllAction()` using callback', function (): void {
        $builder = Builder::make('content')
            ->collapseAllAction(static fn (Action $action) => $action->label('Fold All'));

        $action = $builder->getCollapseAllAction();

        expect($action->getLabel())->toBe('Fold All');
    });

    it('can modify `expandAllAction()` using callback', function (): void {
        $builder = Builder::make('content')
            ->expandAllAction(static fn (Action $action) => $action->label('Unfold All'));

        $action = $builder->getExpandAllAction();

        expect($action->getLabel())->toBe('Unfold All');
    });

    it('can modify `editAction()` using callback', function (): void {
        $builder = Builder::make('content')
            ->editAction(static fn (Action $action) => $action->label('Modify'));

        $action = $builder->getEditAction();

        expect($action->getLabel())->toBe('Modify');
    });
});

describe('item action descriptions', function (): void {
    it('describes shared item actions using the current builder', function (): void {
        $builder = Builder::make('content')->id('content');
        $draft = Builder::make('draft')->id('draft')
            ->registerActions([$builder->getActions(...)]);

        Schema::make(Livewire::make())->components([$builder, $draft])->fill();

        foreach (['delete', 'clone', 'moveDown', 'moveUp', 'edit'] as $name) {
            expect($draft->getAction($name)(['item' => 'first'])->getExtraAttributes()['aria-describedby'])->toStartWith('draft-')
                ->and($builder->getAction($name)(['item' => 'first'])->getExtraAttributes()['aria-describedby'])->toStartWith('content-');
        }
    });

    it('describes each item action with the position of its item', function (bool $isNested): void {
        $builder = Builder::make('content')
            ->blocks([
                Builder\Block::make('paragraph')->schema([TextInput::make('text')]),
            ])
            ->blockPreviews()
            ->cloneable()
            ->extraItemActions([Action::make('flag')->icon('heroicon-m-flag')]);
        $items = [
            'first' => ['type' => 'paragraph', 'data' => ['text' => 'Alpha']],
            'second' => ['type' => 'paragraph', 'data' => ['text' => 'Beta']],
        ];

        $html = Schema::make(Livewire::make())
            ->components([$isNested ? Repeater::make('groups')->schema([$builder])->deletable(false)->reorderable(false) : $builder])
            ->fill($isNested ? ['groups' => ['one' => ['content' => $items], 'two' => ['content' => $items]]] : ['content' => $items])
            ->toHtml();

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<meta charset="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($document);

        foreach (['flag', 'clone', 'delete', 'edit'] as $actionName) {
            $buttons = $xpath->query('//button[@*[name() = "wire:click" and starts-with(., "mountAction(\'' . $actionName . '\'")]]');

            expect($buttons->length)->toBe($isNested ? 4 : 2);
            $descriptionIds = [];

            foreach ($buttons as $index => $button) {
                $descriptionIds[] = $descriptionId = $button->getAttribute('aria-describedby');
                $description = $xpath->query('//*[@id="' . $descriptionId . '"]')->item(0);

                expect($description?->textContent)->toBe('Paragraph, position ' . (($index % 2) + 1) . ' of 2');
            }

            expect(array_unique($descriptionIds))->toHaveCount($buttons->length);
        }
    })->with(['standalone' => false, 'nested' => true]);
});

describe('block labels', function (): void {
    it('injects the `$index` of the item into the `Block::label()` `Closure`', function (): void {
        $block = Builder\Block::make('content')
            ->label(static fn (?int $index, ?array $state): string => "Block {$index}: {$state['title']}");

        expect($block->getLabel(['title' => 'first'], 'item-0', 0))->toBe('Block 0: first');
        expect($block->getLabel(['title' => 'second'], 'item-1', 1))->toBe('Block 1: second');
    });
});

describe('`blockPickerColumns()` default behavior', function (): void {
    it('returns default column values when no breakpoint is requested', function (): void {
        $builder = Builder::make('content');

        $columns = $builder->getBlockPickerColumns();

        expect($columns)->toBeArray();
    });

    it('returns `null` for an unset breakpoint', function (): void {
        $builder = Builder::make('content');

        expect($builder->getBlockPickerColumns('2xl'))->toBeNull();
    });

    it('merges responsive breakpoints when called multiple times', function (): void {
        $builder = Builder::make('content')
            ->blockPickerColumns(2)
            ->blockPickerColumns(['sm' => 3]);

        expect($builder->getBlockPickerColumns('lg'))->toBe(2);
        expect($builder->getBlockPickerColumns('sm'))->toBe(3);
    });
});

describe('block picker search', function (): void {
    it('can configure `searchable()`', function (): void {
        $builder = Builder::make('content');

        expect($builder->isSearchable())->toBeFalse()
            ->and($builder->searchable()->isSearchable())->toBeTrue()
            ->and($builder->searchable(false)->isSearchable())->toBeFalse()
            ->and($builder->searchable(static fn (): bool => true)->isSearchable())->toBeTrue()
            ->and($builder->searchable(null)->isSearchable())->toBeFalse()
            ->and($builder->searchable()->searchable(static fn () => null)->isSearchable())->toBeFalse();
    });

    it('returns default translations for `getSearchPrompt()` and `getNoSearchResultsMessage()`', function (): void {
        $builder = Builder::make('content');

        expect($builder->getSearchPrompt())->toBe(__('filament-forms::components.builder.block_picker.search_prompt'))
            ->and($builder->getNoSearchResultsMessage())->toBe(__('filament-forms::components.builder.block_picker.no_search_results_message'));
    });

    it('can set `searchPrompt()`, `noSearchResultsMessage()`, and `searchDebounce()` with a `Closure`', function (): void {
        $builder = Builder::make('content')
            ->searchPrompt(static fn (): string => 'Find a block')
            ->noSearchResultsMessage(static fn (): string => 'Nothing found.')
            ->searchDebounce(static fn (): int => 500);

        expect($builder->getSearchPrompt())->toBe('Find a block')
            ->and($builder->getNoSearchResultsMessage())->toBe('Nothing found.')
            ->and($builder->getSearchDebounce())->toBe(500);
    });

    it('returns `0` for `getSearchDebounce()` by default', function (): void {
        expect(Builder::make('content')->getSearchDebounce())->toBe(0);
    });

    it('can set and reset the block picker search configuration', function (): void {
        $builder = Builder::make('content')
            ->searchPrompt('Find')
            ->noSearchResultsMessage('Empty')
            ->searchDebounce(300);

        expect($builder->getSearchPrompt())->toBe('Find')
            ->and($builder->getNoSearchResultsMessage())->toBe('Empty')
            ->and($builder->getSearchDebounce())->toBe(300)
            ->and($builder->searchPrompt(null)->getSearchPrompt())->toBe(__('filament-forms::components.builder.block_picker.search_prompt'))
            ->and($builder->noSearchResultsMessage(null)->getNoSearchResultsMessage())->toBe(__('filament-forms::components.builder.block_picker.no_search_results_message'))
            ->and($builder->searchDebounce(0)->getSearchDebounce())->toBe(0);
    });

    it('preserves literal text in `searchPrompt()`', function (): void {
        expect(Builder::make('content')->searchPrompt('<Find> &amp; "R&D"')->getSearchPrompt())
            ->toBe('<Find> &amp; "R&D"');
    });

    it('preserves an `Htmlable` in `getSearchPrompt()` and accepts the `message` named argument', function (): void {
        $message = new HtmlString('<strong>Find &quot;R&amp;D&quot;</strong>');
        $builder = Builder::make('content');

        expect($builder->searchPrompt(message: $message))->toBe($builder)
            ->and($builder->getSearchPrompt())->toBe($message)
            ->and($builder->searchPrompt(message: static fn (): HtmlString => $message)->getSearchPrompt())->toBe($message);
    });
});

describe('cloning', function (): void {
    it('defaults `isCloneable()` to `false`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content'),
            ])
            ->fill();

        expect($builder->isCloneable())->toBeFalse();
    });

    it('can set `cloneable()`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')->cloneable(),
            ])
            ->fill();

        expect($builder->isCloneable())->toBeTrue();
    });

    it('can set `cloneable()` with a `Closure`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')
                    ->cloneable(static fn (): bool => true),
            ])
            ->fill();

        expect($builder->isCloneable())->toBeTrue();
    });

    it('hides the clone action of an item when its block has reached `maxItems()`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')
                    ->cloneable()
                    ->blocks([
                        Builder\Block::make('heading')->schema([TextInput::make('text')])->maxItems(1),
                        Builder\Block::make('image')->schema([TextInput::make('url')])->maxItems(2),
                        Builder\Block::make('paragraph')->schema([TextInput::make('text')]),
                    ]),
            ])
            ->fill(['content' => [
                ['type' => 'heading', 'data' => ['text' => 'Alpha']],
                ['type' => 'image', 'data' => ['url' => 'beta.png']],
                ['type' => 'paragraph', 'data' => ['text' => 'Gamma']],
            ]]);

        [$headingKey, $imageKey, $paragraphKey] = array_keys($builder->getRawState());

        $cloneAction = $builder->getAction('clone');

        expect($cloneAction(['item' => $headingKey])->isVisible())->toBeFalse()
            ->and($cloneAction(['item' => $imageKey])->isVisible())->toBeTrue()
            ->and($cloneAction(['item' => $paragraphKey])->isVisible())->toBeTrue();
    });

    it('returns `false` for `isCloneable()` when disabled', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $builder = Builder::make('content')
                    ->cloneable()
                    ->disabled(),
            ])
            ->fill();

        expect($builder->isCloneable())->toBeFalse();
    });

    it('keeps array-backed `blocks()` independent when cloning a builder', function (bool $hasGroups): void {
        $livewire = livewire(TestComponentWithBuilder::class)->instance();
        $blocks = [Builder\Block::make('paragraph')->label('Paragraph')->schema([TextInput::make('text')])];
        $builder = Builder::make('content')->blocks($hasGroups ? ['Content' => $blocks] : $blocks);
        $clonedBuilder = $builder->getClone();

        Schema::make($livewire)->components([$builder])->getComponents();
        Schema::make($livewire)->components([$clonedBuilder])->getComponents();

        $originalBlock = $builder->getBlock('paragraph');
        $clonedBuilder->getBlock('paragraph')->label('Cloned paragraph');

        expect($originalBlock->getLabel())->toBe('Paragraph')
            ->and($clonedBuilder->getBlock('paragraph')->getLabel())->toBe('Cloned paragraph')
            ->and($originalBlock->getContainer()->getParentComponent())->toBe($builder);
    })->with([false, true]);
});

describe('UUID generation', function (): void {
    it('generates a UUID by default', function (): void {
        $builder = Builder::make('content');

        $uuid = $builder->generateUuid();

        expect($uuid)->toBeString();
        expect($uuid)->not->toBeEmpty();
    });

    it('returns `null` from `generateUuid()` when set to `false`', function (): void {
        $builder = Builder::make('content')
            ->generateUuidUsing(false);

        expect($builder->generateUuid())->toBeNull();
    });

    it('can use custom UUID generator via `generateUuidUsing()`', function (): void {
        $builder = Builder::make('content')
            ->generateUuidUsing(static fn (): string => 'custom-uuid-123');

        expect($builder->generateUuid())->toBe('custom-uuid-123');
    });

    it('generates distinct UUIDs when enabled and preserves disabled and callback generation', function (): void {
        foreach ([true, null] as $configuration) {
            $builder = Builder::make('items')->generateUuidUsing($configuration);
            $first = $builder->generateUuid();
            $second = $builder->generateUuid();

            expect(Str::isUuid($first))->toBeTrue();
            expect(Str::isUuid($second))->toBeTrue();
            expect($first)->not->toBe($second);
        }

        $builder->generateUuidUsing(false);
        expect($builder->generateUuid())->toBeNull();
        $builder->generateUuidUsing(static fn ($component): string => $component->getName() . '-key');
        expect($builder->generateUuid())->toBe('items-key');
        expect($builder->generateUuid())->toBe('items-key');
    });

    it('adds a block when a custom UUID callback returns an unsafe key', function (): void {
        $builder = Builder::make('items')
            ->generateUuidUsing(static fn (): string => 'unsafe.key')
            ->blocks([
                Builder\Block::make('paragraph')->schema([TextInput::make('text')->default('Added block')]),
            ]);

        Schema::make(Livewire::make()->data(['items' => []]))
            ->statePath('data')
            ->components([$builder])
            ->getComponents();

        $builder->getAddAction()->schemaComponent($builder)->call(['arguments' => ['block' => 'paragraph']]);

        expect(array_values($builder->getRawState()))->toBe([
            ['type' => 'paragraph', 'data' => ['text' => 'Added block']],
        ]);
    });
});

describe('state hydration', function (): void {
    it('rekeys items with UUIDs when hydrating from numeric-keyed `rawState`', function (): void {
        livewire(TestComponentWithBuilderFilledFromMount::class, [
            'initialData' => [
                ['type' => 'one', 'data' => ['foo' => 'a']],
                ['type' => 'one', 'data' => ['foo' => 'b']],
            ],
        ])->tap(function ($livewire): void {
            $items = $livewire->get('data.builder');

            expect($items)->toHaveCount(2);

            foreach (array_keys($items) as $key) {
                expect(is_numeric($key))->toBeFalse();
                expect($key)->toBeString();
            }
        });
    });

    it('rekeys items with numeric keys when `generateUuidUsing(false)` is set', function (): void {
        $undoBuilderFake = Builder::fake();

        livewire(TestComponentWithBuilderFilledFromMount::class, [
            'initialData' => [
                'existing-uuid-a' => ['type' => 'one', 'data' => ['foo' => 'a']],
                'existing-uuid-b' => ['type' => 'one', 'data' => ['foo' => 'b']],
            ],
        ])->tap(function ($livewire): void {
            $items = $livewire->get('data.builder');

            expect($items)->toHaveCount(2);
            expect(array_keys($items))->toBe([0, 1]);
        });

        $undoBuilderFake();
    });

    it('produces an empty array when `hydrateItems()` runs against empty `rawState`', function (): void {
        livewire(TestComponentWithBuilderFilledFromMount::class, ['initialData' => []])
            ->tap(function ($livewire): void {
                expect($livewire->get('data.builder'))->toBe([]);
            });
    });

    it('produces an empty array when `hydrateItems()` runs against `null` `rawState`', function (): void {
        livewire(TestComponentWithBuilderFilledFromMount::class, ['initialData' => null])
            ->tap(function ($livewire): void {
                expect($livewire->get('data.builder'))->toBe([]);
            });
    });
});

describe('item schemas', function (): void {
    it('builds one schema per block of differing types', function (): void {
        $builder = Builder::make('content')
            ->blocks([
                Builder\Block::make('one')
                    ->schema([
                        TextInput::make('foo'),
                    ]),
                Builder\Block::make('two')
                    ->schema([
                        TextInput::make('bar'),
                    ]),
            ])
            ->default([
                ['type' => 'one', 'data' => ['foo' => 'A']],
                ['type' => 'two', 'data' => ['bar' => 'B']],
                ['type' => 'one', 'data' => ['foo' => 'C']],
            ]);

        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([$builder])
            ->fill();

        $items = $builder->getItems();

        expect($items)->toHaveCount(3)
            ->and(array_keys($items))->toBe(array_keys($builder->getRawState()))
            ->and(array_values($items)[0])->toBeInstanceOf(Schema::class);
    });

    it('validates and dehydrates blocks whose keys would otherwise resolve to the wrong state path', function (string $unsafeItemKey): void {
        $builder = Builder::make('content')
            ->blocks([
                Builder\Block::make('one')
                    ->schema([
                        TextInput::make('url')
                            ->url()
                            ->required(),
                        Toggle::make('is_verified')
                            ->disabled(),
                    ]),
            ]);

        $schema = Schema::make(Livewire::make()->data([
            'content' => [
                'a' => [
                    'type' => 'one',
                    'data' => [
                        'url' => 'https://filamentphp.com',
                        'is_verified' => false,
                    ],
                ],
                $unsafeItemKey => [
                    'type' => 'one',
                    'data' => [
                        'url' => 'javascript:alert(1)',
                        'is_verified' => true,
                    ],
                ],
            ],
        ]))
            ->statePath('data')
            ->components([$builder]);

        $schema->getComponents();

        $builder->getItems();

        $itemKeys = array_keys($builder->getRawState());
        $unsafeItemKeyReplacement = $itemKeys[1];

        expect($itemKeys[0])->toBe('a')
            ->and(Str::isUuid($unsafeItemKeyReplacement))->toBeTrue();

        try {
            $schema->getState();
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey("data.content.{$unsafeItemKeyReplacement}.data.url");
        }

        expect(isset($exception))->toBeTrue();

        $items = $builder->getRawState();
        $items[$unsafeItemKeyReplacement]['data']['url'] = 'https://example.com';
        $builder->rawState($items);

        expect($schema->getState())->toBe([
            'content' => [
                [
                    'type' => 'one',
                    'data' => ['url' => 'https://filamentphp.com'],
                ],
                [
                    'type' => 'one',
                    'data' => ['url' => 'https://example.com'],
                ],
            ],
        ]);
    })->with([
        'state-path sanitization collision' => ['a"'],
        'blank state path' => [' '],
        'character reference' => ['key&#39;value'],
        'embedded backslash' => ['key\\value'],
        'template expression' => ['key${globalThis[99]=true}'],
        'comma' => ['key,value'],
    ]);

    it('updates item schemas after the state changes', function (): void {
        $items = [
            'first' => ['type' => 'one', 'data' => ['foo' => 'First stored block']],
            'second' => ['type' => 'one', 'data' => ['foo' => 'Second stored block']],
        ];

        livewire(BuilderWithItemActions::class)
            ->set('data.group.items', $items)
            ->tap(function ($livewire): void {
                expect($livewire->instance()->form->getComponentByStatePath('group.items')->getItems())->toHaveCount(2);
            })
            ->set('data.group.items', $items = [
                ...$items,
                'third' => ['type' => 'one', 'data' => ['foo' => 'Third stored block']],
            ])
            ->assertSet('data.group.items', $items)
            ->tap(function ($livewire) use ($items): void {
                $schemas = $livewire->instance()->form->getComponentByStatePath('group.items')->getItems();

                expect($schemas)->toHaveCount(3)
                    ->and(array_keys($schemas))->toBe(array_keys($items));

                foreach ($schemas as $key => $schema) {
                    expect($schema->getRawState())->toBe($items[$key]['data']);
                }
            });
    });

    it('rebuilds blocks after an `afterStateUpdated()` hook uses `$set()` on an ancestor\'s state path', function (): void {
        livewire(BuilderInStatePathAncestorSetByHook::class)
            ->assertSeeText('First block type')
            ->assertDontSeeText('Second block type')
            ->set('data.trigger', 'anything')
            ->assertSeeText('Second block type');
    });

    it('displays blocks in builder', function (): void {
        $data = [
            'builder' => [
                [
                    'type' => 'one',
                    'data' => [
                        'foo' => 'test',
                    ],
                ],
            ],
        ];

        livewire(TestComponentWithBuilder::class)
            ->assertSuccessful()
            ->fillForm($data)
            ->assertSchemaStateSet($data);
    });
});

describe('processing item limits', function (): void {
    it('allows overriding a global `maxItemsForProcessing()` independently of `maxItems()`', function (): void {
        expect(Builder::make('items')->getMaxItemsForProcessing())->toBeNull();

        Builder::configureUsing(
            static fn (Builder $component) => $component->maxItemsForProcessing(10),
            during: function (): void {
                expect(Builder::make('items')->getMaxItemsForProcessing())->toBe(10);

                foreach ([5, 20, null] as $limit) {
                    $component = Builder::make('items')->maxItems(2)->maxItemsForProcessing($limit);

                    expect($component->getMaxItemsForProcessing())->toBe($limit)
                        ->and($component->getMaxItems())->toBe(2);
                }
            },
        );
    });

    it('rejects oversized state before evaluating item schemas without truncating it', function (): void {
        $items = array_fill(0, 3, ['type' => 'one', 'data' => ['foo' => 'Keep me']]);
        $fields = static fn (): never => throw new RuntimeException('Item schemas must not be evaluated.');
        $component = Builder::make('items')
            ->maxItemsForProcessing(2)
            ->blocks([Builder\Block::make('one')->schema($fields)]);

        Schema::make(Livewire::make()->data(['items' => $items]))
            ->statePath('data')
            ->components([$component])
            ->getComponents();

        expect(fn () => $component->getDefaultChildSchemas())->toThrow(function (HttpException $exception): void {
            expect($exception->getStatusCode())->toBe(413);
        });

        expect($component->getRawState())->toBe($items);
    });

    it('accepts the exact processing limit, rejects item growth after caching, and allows disabling the limit', function (): void {
        $items = array_fill(0, 2, ['type' => 'one', 'data' => ['foo' => 'Keep me']]);
        $component = Builder::make('items')
            ->maxItems(1)
            ->maxItemsForProcessing(2)
            ->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])]);

        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([$component])
            ->fill(['items' => $items]);

        expect($component->getItems())->toHaveCount(2);

        expect(fn () => $schema->getState())->toThrow(ValidationException::class);

        $component->rawState([...$items, $items[0]]);

        expect(fn () => $component->getItems())->toThrow(function (HttpException $exception): void {
            expect($exception->getStatusCode())->toBe(413);
        });

        $component->maxItemsForProcessing(null);

        expect($component->getItems())->toHaveCount(3);

        $component->rawState([])->maxItemsForProcessing(0);

        expect($component->getItems())->toBe([]);
    });

    it('rejects Livewire item and ancestor replacements above `maxItemsForProcessing()`', function (string $statePath): void {
        $item = ['type' => 'one', 'data' => ['foo' => 'Keep me']];

        Builder::configureUsing(
            static fn (Builder $component) => $component->maxItemsForProcessing(2),
            during: function () use ($statePath, $item): void {
                $livewire = livewire(BuilderWithItemActions::class)
                    ->set('data.group.items', array_fill(0, 2, $item))
                    ->assertSuccessful();

                $state = [];
                data_set($state, 'data.group.items', array_fill(0, 3, $item));

                $livewire->set($statePath, data_get($state, $statePath))->assertStatus(413);
            },
        );
    })->with(['data.group.items', 'data.group', 'data']);
});

describe('`distinct()` validation', function (): void {
    it('can validate `distinct()` fields in blocks in a builder with errors', function (): void {
        $data = [
            'builder' => [
                [
                    'type' => 'one',
                    'data' => [
                        'foo' => 'test 1',
                    ],
                ],
                [
                    'type' => 'one',
                    'data' => [
                        'foo' => 'test 1',
                    ],
                ],
            ],
        ];

        livewire(TestComponentWithBuilder::class)
            ->assertSuccessful()
            ->fillForm($data)
            ->assertSchemaStateSet($data)
            ->call('save')
            ->assertHasFormErrors(['builder.0.data.foo' => ['The foo field has a duplicate value.'], 'builder.1.data.foo' => ['The foo field has a duplicate value.']]);
    });

    it('can validate `distinct()` fields in blocks in a builder with no errors', function (): void {
        $data = [
            'builder' => [
                [
                    'type' => 'one',
                    'data' => [
                        'foo' => 'test 1',
                    ],
                ],
                [
                    'type' => 'one',
                    'data' => [
                        'foo' => 'test 2',
                    ],
                ],
            ],
        ];

        livewire(TestComponentWithBuilder::class)
            ->assertSuccessful()
            ->fillForm($data)
            ->assertSchemaStateSet($data)
            ->call('save')
            ->assertHasNoFormErrors();
    });
});

describe('item actions', function (): void {
    it('inserts two items with distinct enabled UUIDs', function (): void {
        $livewire = livewire(BuilderWithItemActions::class);

        foreach (range(1, 2) as $index) {
            $livewire->call('mountAction', 'add', ['block' => 'one'], ['schemaComponent' => 'form.group.items']);
            expect($livewire->get('data.group.items'))->toHaveCount($index);
        }

        foreach (array_keys($livewire->get('data.group.items')) as $key) {
            expect(Str::isUuid($key))->toBeTrue();
        }
    });

    it('clones an existing item without changing its source or sibling state', function (bool $generateUuids): void {
        $items = [
            'source' => ['type' => 'one', 'data' => ['foo' => 'Alpha', 'nested' => ['left' => 13, 'right' => [7, 29]]]],
            'other' => ['type' => 'one', 'data' => ['foo' => 'Beta', 'nested' => ['left' => 31, 'right' => []]]],
        ];

        $livewire = livewire(BuilderWithItemActions::class, ['generateUuids' => $generateUuids])
            ->set('data.group.items', $items)
            ->call('mountAction', 'clone', ['item' => 'source'], ['schemaComponent' => 'form.group.items'])
            ->assertDispatched('items-updated');

        $state = $livewire->get('data.group.items');
        expect($state)->toHaveCount(3);
        $newKey = array_key_last($state);

        if ($generateUuids) {
            expect(Str::isUuid($newKey))->toBeTrue();
        } else {
            expect($newKey)->toBe(0);
        }

        expect($livewire->get('data'))->toBe([
            'group' => ['items' => [...$items, $newKey => $items['source']]],
            'sibling' => 'Untouched',
        ]);
    })->with([false, true]);

    it('ignores stale item actions after a concurrent deletion without changing nested or sibling state', function (string $action, bool $deleteAll): void {
        $items = [
            'record-17' => ['type' => 'one', 'data' => ['foo' => 'Alpha', 'nested' => ['left' => 13, 'right' => [7, 29]]]],
            'record-42' => ['type' => 'one', 'data' => ['foo' => 'Beta', 'nested' => ['left' => 31, 'right' => []]]],
            'record-93' => ['type' => 'one', 'data' => ['foo' => 'Gamma', 'nested' => ['left' => 2, 'right' => [11]]]],
        ];

        $livewire = livewire(BuilderWithItemActions::class)
            ->set('data.group.items', $items);

        foreach ($deleteAll ? array_keys($items) : ['record-42'] as $key) {
            $livewire->call('mountAction', 'delete', ['item' => $key], ['schemaComponent' => 'form.group.items']);
            unset($items[$key]);
        }

        $expected = ['group' => ['items' => $items], 'sibling' => 'Untouched'];
        expect($livewire->get('data'))->toBe($expected);

        $livewire->call('mountAction', $action, [
            'item' => 'record-42',
            'afterItem' => 'record-42',
            'items' => ['record-93', 'record-42', 'record-17'],
            'block' => 'one',
        ], ['schemaComponent' => 'form.group.items'])->assertNotDispatched('items-updated');

        expect($livewire->get('data'))->toBe($expected);
    })->with(['clone', 'moveUp', 'moveDown', 'delete', 'addBetween', 'reorder', 'collapse', 'expand'])
        ->with([false, true]);

    it('preserves item keys and values for valid moves and partial reorders', function (array $keys): void {
        $items = array_combine($keys, [
            ['type' => 'one', 'data' => ['foo' => 'Alpha', 'nested' => [13, 7]]],
            ['type' => 'one', 'data' => ['foo' => 'Beta', 'nested' => [29]]],
            ['type' => 'one', 'data' => ['foo' => 'Gamma', 'nested' => []]],
        ]);

        $livewire = livewire(BuilderWithItemActions::class)->set('data.group.items', $items);
        $livewire->call('mountAction', 'moveDown', ['item' => (string) $keys[0]], ['schemaComponent' => 'form.group.items']);
        expect($livewire->get('data.group.items'))->toBe([$keys[1] => $items[$keys[1]], $keys[0] => $items[$keys[0]], $keys[2] => $items[$keys[2]]]);
        $livewire->call('mountAction', 'moveUp', ['item' => (string) $keys[0]], ['schemaComponent' => 'form.group.items']);
        expect($livewire->get('data.group.items'))->toBe($items);
        $livewire->call('mountAction', 'moveUp', ['item' => $keys[0]], ['schemaComponent' => 'form.group.items']);
        $livewire->call('mountAction', 'moveDown', ['item' => $keys[2]], ['schemaComponent' => 'form.group.items']);
        expect($livewire->get('data.group.items'))->toBe($items);
        $livewire->call('mountAction', 'reorder', ['items' => [(string) $keys[2], (string) $keys[0]]], ['schemaComponent' => 'form.group.items']);
        expect($livewire->get('data'))->toBe([
            'group' => ['items' => [$keys[2] => $items[$keys[2]], $keys[0] => $items[$keys[0]], $keys[1] => $items[$keys[1]]]],
            'sibling' => 'Untouched',
        ]);
    })->with([
        'relationship keys' => [['record-17', 'record-42', 'record-93']],
        'numeric keys' => [[0, 1, 2]],
    ]);

    it('adds between numeric items without overwriting the following item when UUIDs are disabled', function (): void {
        $items = [['type' => 'one', 'data' => ['foo' => 'Alpha']], ['type' => 'one', 'data' => ['foo' => 'Beta']]];

        $livewire = livewire(BuilderWithItemActions::class, ['generateUuids' => false])
            ->set('data.group.items', $items)
            ->call('mountAction', 'addBetween', ['block' => 'one', 'afterItem' => '0'], ['schemaComponent' => 'form.group.items']);

        $newItem = ['type' => 'one', 'data' => ['foo' => 'Draft 3']];

        expect($livewire->get('data.group.items'))->toBe([0 => $items[0], 2 => $newItem, 1 => $items[1]]);
    });

    it('does not resurrect a block deleted before mounting or submitting its preview edit action', function (bool $deleteBeforeMount): void {
        $items = [
            'first' => ['type' => 'one', 'data' => ['foo' => 'Keep me']],
            'deleted' => ['type' => 'one', 'data' => ['foo' => 'Remove me']],
        ];
        $livewire = livewire(BuilderWithItemActions::class, ['hasBlockPreviews' => true])->set('data.group.items', $items);

        if ($deleteBeforeMount) {
            $livewire->call('mountAction', 'delete', ['item' => 'deleted'], ['schemaComponent' => 'form.group.items']);
        }

        $livewire->mountAction(TestAction::make('edit')->schemaComponent('group.items')->arguments(['item' => 'deleted']));

        if (! $deleteBeforeMount) {
            $livewire->fillForm(['foo' => 'Late edit'])
                ->set('data.group.items', ['first' => $items['first']]);
        }

        $livewire->callMountedAction()->assertNotDispatched('items-updated');
        expect($livewire->get('data'))->toBe(['group' => ['items' => ['first' => $items['first']]], 'sibling' => 'Untouched']);
    })->with([false, true]);

    it('updates only the targeted block when submitting a valid preview edit', function (): void {
        $items = [
            'first' => ['type' => 'one', 'data' => ['foo' => 'Keep me', 'nested' => [13, 29]]],
            'edited' => ['type' => 'one', 'data' => ['foo' => 'Original']],
        ];
        $livewire = livewire(BuilderWithItemActions::class, ['hasBlockPreviews' => true])
            ->set('data.group.items', $items)
            ->mountAction(TestAction::make('edit')->schemaComponent('group.items')->arguments(['item' => 'edited']))
            ->assertSchemaStateSet(['foo' => 'Original'])
            ->fillForm(['foo' => 'Updated'])
            ->callMountedAction()
            ->assertDispatched('items-updated');

        expect($livewire->get('data'))->toBe([
            'group' => ['items' => ['first' => $items['first'], 'edited' => ['type' => 'one', 'data' => ['foo' => 'Updated']]]],
            'sibling' => 'Untouched',
        ]);
    });

    it('preserves unrendered block data when moving between rendered blocks', function (): void {
        $items = [
            'first' => ['type' => 'one', 'data' => ['foo' => 'Alpha']],
            'hidden' => ['type' => 'unregistered', 'data' => ['foo' => 'Archived', 'nested' => [13, 29]]],
            'second' => ['type' => 'one', 'data' => ['foo' => 'Beta']],
            'third' => ['type' => 'one', 'data' => ['foo' => 'Gamma']],
        ];
        $livewire = livewire(BuilderWithItemActions::class)->set('data.group.items', $items);

        $livewire->callAction(TestAction::make('moveDown')->schemaComponent('group.items')->arguments(['item' => 'first']));
        expect($livewire->get('data.group.items'))->toBe([
            'second' => $items['second'],
            'first' => $items['first'],
            'third' => $items['third'],
            'hidden' => $items['hidden'],
        ]);

        $livewire->callAction(TestAction::make('moveUp')->schemaComponent('group.items')->arguments(['item' => 'first']));
        expect($livewire->get('data.group.items'))->toBe([
            'first' => $items['first'],
            'second' => $items['second'],
            'third' => $items['third'],
            'hidden' => $items['hidden'],
        ]);
    });

    it('does not clone an item when its block has reached `maxItems()`', function (): void {
        $items = [
            'limited' => ['type' => 'limited', 'data' => ['foo' => 'Alpha']],
            'unlimited' => ['type' => 'one', 'data' => ['foo' => 'Beta']],
        ];
        $livewire = livewire(BuilderWithItemActions::class)->set('data.group.items', $items);

        $livewire
            ->assertActionHidden(TestAction::make('clone')->schemaComponent('group.items')->arguments(['item' => 'limited']))
            ->call('mountAction', 'clone', ['item' => 'limited'], ['schemaComponent' => 'form.group.items']);
        expect($livewire->get('data.group.items'))->toBe($items);

        $livewire->callAction(TestAction::make('clone')->schemaComponent('group.items')->arguments(['item' => 'unlimited']));
        expect($livewire->get('data.group.items'))->toHaveCount(3);
    });

    it('can access correct block schema state from action directly in builder schema', function (): void {
        $undoBuilderFake = Builder::fake();

        livewire(TestComponentWithActionInBuilder::class)
            ->callAction(
                TestAction::make('captureSchemaState')
                    ->schemaComponent('blocks.0.data'),
            )
            ->assertDispatched('state-captured', state: [
                'content' => 'Block 1 content',
            ])
            ->callAction(
                TestAction::make('captureSchemaState')
                    ->schemaComponent('blocks.1.data'),
            )
            ->assertDispatched('state-captured', state: [
                'content' => 'Block 2 content',
            ]);

        $undoBuilderFake();
    });

    it('can access correct block state from `extraItemActions()`', function (): void {
        $undoBuilderFake = Builder::fake();

        livewire(TestComponentWithExtraItemActionInBuilder::class)
            ->callAction(
                TestAction::make('captureBlockState')
                    ->schemaComponent('blocks')
                    ->arguments(['item' => 0]),
            )
            ->assertDispatched('state-captured', state: [
                'content' => 'First Block',
            ])
            ->callAction(
                TestAction::make('captureBlockState')
                    ->schemaComponent('blocks')
                    ->arguments(['item' => 1]),
            )
            ->assertDispatched('state-captured', state: [
                'content' => 'Second Block',
            ]);

        $undoBuilderFake();
    });
});

describe('rendering', function (): void {
    it('can render with `addable(false)`', function (): void {
        livewire(RenderBuilderWithNotAddable::class)->assertSuccessful();
    });

    it('can render with `addable()` set via `Closure`', function (): void {
        livewire(RenderBuilderWithClosureAddable::class)->assertSuccessful();
    });

    it('can render with `deletable(false)`', function (): void {
        livewire(RenderBuilderWithNotDeletable::class)->assertSuccessful();
    });

    it('can render with `deletable()` set via `Closure`', function (): void {
        livewire(RenderBuilderWithClosureDeletable::class)->assertSuccessful();
    });

    it('can render with `collapsible()`', function (): void {
        livewire(RenderBuilderWithCollapsible::class)->assertSuccessful();
    });

    it('can render with `blockLabels(false)`', function (): void {
        livewire(RenderBuilderWithNoBlockLabels::class)->assertSuccessful();
    });

    it('can render with `blockNumbers(false)`', function (): void {
        livewire(RenderBuilderWithNoBlockNumbers::class)->assertSuccessful();
    });

    it('can render with `blockHeaders(false)`', function (): void {
        livewire(RenderBuilderWithNoBlockHeaders::class)->assertSuccessful();
    });

    it('can render with `truncateBlockLabel(false)`', function (): void {
        livewire(RenderBuilderWithNoTruncateLabel::class)->assertSuccessful();
    });

    it('can render with `truncateBlockLabel()` set via `Closure`', function (): void {
        livewire(RenderBuilderWithClosureTruncateLabel::class)->assertSuccessful();
    });

    it('can render with `reorderableWithDragAndDrop(false)`', function (): void {
        livewire(RenderBuilderWithNoDragAndDrop::class)->assertSuccessful();
    });

    it('can render with `reorderableWithButtons()`', function (): void {
        livewire(RenderBuilderWithReorderButtons::class)->assertSuccessful();
    });

    it('can render with `blockPickerColumns()` responsive breakpoints', function (): void {
        livewire(RenderBuilderWithBlockPickerColumns::class)->assertSuccessful();
    });

    it('can render with `blockPickerWidth()` set via `Closure`', function (): void {
        livewire(RenderBuilderWithClosureBlockPickerWidth::class)->assertSuccessful();
    });

    it('can render with `labelBetweenItems()`', function (): void {
        livewire(RenderBuilderWithLabelBetweenItems::class)->assertSuccessful();
    });

    it('can render with `addActionLabel()` set via `Closure`', function (): void {
        livewire(RenderBuilderWithClosureAddActionLabel::class)->assertSuccessful();
    });

    it('can render with `cloneable()`', function (): void {
        livewire(RenderBuilderWithCloneable::class)->assertSuccessful();
    });

    it('can render with `addActionAlignment()`', function (): void {
        livewire(RenderBuilderWithAddActionAlignment::class)->assertSuccessful();
    });

    it('can render with `reorderable(false)`', function (): void {
        livewire(RenderBuilderWithNotReorderable::class)->assertSuccessful();
    });

    it('can render with `reorderable()` set via `Closure`', function (): void {
        livewire(RenderBuilderWithClosureReorderable::class)->assertSuccessful();
    });

    it('returns inserted blocks in the Livewire partial response', function (string $action, bool $hasBlockPreviews): void {
        $livewire = livewire(BuilderWithItemActions::class, ['hasBlockPreviews' => $hasBlockPreviews]);
        $items = [
            'first' => ['type' => 'one', 'data' => ['foo' => 'Stored first text']],
            'last' => ['type' => 'one', 'data' => ['foo' => 'Stored last text']],
        ];

        $livewire->set('data.group.items', $items)
            ->callAction(TestAction::make($action)->schemaComponent('group.items')->arguments(['block' => 'one', 'afterItem' => 'first']), data: $hasBlockPreviews ? ['foo' => 'Submitted text'] : []);

        $state = $livewire->get('data.group.items');
        expect($state)->toHaveCount(3);
        $newKey = array_key_first(array_diff_key($state, $items));
        $newItem = ['type' => 'one', 'data' => ['foo' => $hasBlockPreviews ? 'Submitted text' : 'Draft 3']];
        expect($state)->toBe($action === 'add'
            ? [...$items, $newKey => $newItem]
            : ['first' => $items['first'], $newKey => $newItem, 'last' => $items['last']]);
        expect($livewire->effects['partials']['schema-component::form.group.items'] ?? null)
            ->toBeString()->toContain('data.group.items.first.data.foo', "data.group.items.{$newKey}.data.foo", 'data.group.items.last.data.foo');
        expect($livewire->effects)->not->toHaveKey('html');
    })->with(['add', 'addBetween'])->with([false, true]);

    it('keeps full rendering for live or explicitly non-partial Builder actions', function (bool $isLive, ?bool $partialRender): void {
        $livewire = livewire(BuilderWithItemActions::class, ['isLive' => $isLive, 'partialRender' => $partialRender])
            ->call('mountAction', 'add', ['block' => 'one'], ['schemaComponent' => 'form.group.items']);

        expect($livewire->effects['html'] ?? null)->toBeString()->toContain('data.group.items.');
        expect($livewire->effects['partials'])->not->toHaveKey('schema-component::form.group.items');
    })->with([[true, null], [false, false]]);

    it('renders grouped `blocks()` from a `Closure` and hides groups at their item limit', function (): void {
        expect(Builder::make('content')->blocks(static fn (): ?array => null)->getDefaultChildComponents())->toBe([]);

        $blockSchema = Schema::make()->components([Builder\Block::make('paragraph')->label('Paragraph')]);
        $builder = Builder::make('content')->blocks(static fn (): Schema => $blockSchema);
        Schema::make(livewire(TestComponentWithBuilder::class)->instance())->components([$builder])->getComponents();

        expect($builder->getDefaultChildComponents())->toBe($blockSchema)
            ->and($builder->getBlock('paragraph')->getLabel())->toBe('Paragraph');

        $livewire = livewire(RenderBuilderWithSearchableBlocks::class, ['hasGroups' => true])
            ->assertSuccessful()
            ->assertSeeHtml('aria-label="Content &amp; layout"')
            ->assertSeeHtml('aria-label="Media"')
            ->assertDontSeeHtml('aria-label="Empty"');

        $livewire->callAction(TestAction::make('add')->schemaComponent('content')->arguments(['block' => 'video']))
            ->call('$refresh')
            ->assertDontSeeHtml('aria-label="Media"')
            ->assertSeeHtml('aria-label="Content &amp; layout"');

        expect(array_values($livewire->get('data.content')))->toBe([
            ['type' => 'video', 'data' => ['url' => null]],
        ]);
    });

    it('preserves literal labels and decodes `Htmlable` text in reorder descriptions', function (string | HtmlString $label, ?string $expectedLabel): void {
        $builder = Builder::make('items')
            ->generateUuidUsing(false)
            ->blocks([Builder\Block::make('one')->label($label)->schema([TextInput::make('foo')])])
            ->default([['type' => 'one', 'data' => ['foo' => 'Value']]]);

        Schema::make(Livewire::make())->statePath('data')->components([$builder])->fill();
        $expectedLabel ??= is_string($label)
            ? 'One'
            : __('filament-forms::components.builder.reordering.item');

        expect($builder->toHtml())
            ->toContain('data-reorder-label="' . e($expectedLabel) . '"')
            ->toContain(e(__('filament-forms::components.builder.reordering.position', ['label' => $expectedLabel, 'position' => 1, 'count' => 1])));
    })->with([
        'literal' => ['Customer <West> &amp;', 'Customer <West> &amp;'],
        'HTML' => [new HtmlString('<strong>Research &amp; Development &lt;West&gt;</strong>'), 'Research & Development <West>'],
        'literal zero' => ['0', '0'],
        'HTML zero' => [new HtmlString('<strong>0</strong>'), '0'],
        'empty' => ['', null],
        'whitespace' => ['  ', null],
        'textless HTML' => [new HtmlString('<i></i>'), null],
    ]);

    it('renders search labels and safely escapes an `Htmlable` search prompt', function (): void {
        livewire(RenderBuilderWithSearchableBlocks::class)
            ->assertSuccessful()
            ->assertSeeHtml('placeholder="Find &quot;R&amp;D&quot;"')
            ->assertSeeHtml('aria-label="Find &quot;R&amp;D&quot;"')
            ->assertSeeHtml('<strong>No matching blocks</strong>')
            ->assertDontSeeHtml('<span title="Search">');
    });

    it('does not render search markup when not `searchable()`', function (): void {
        livewire(TestComponentWithBuilder::class)
            ->assertSuccessful()
            ->assertDontSeeHtml('placeholder=')
            ->assertDontSeeHtml('data-block-label');
    });
});

describe('browser interactions', function (): void {
    it('can search and insert grouped blocks', function (): void {
        Artisan::call('filament:assets');
        $this->actingAs(User::factory()->create());

        $contentGroup = '[data-testid="builder"] [role="group"][aria-label="Content"]';
        $mediaGroup = '[data-testid="builder"] [role="group"][aria-label="Media"]';
        $searchInput = '[data-testid="builder"] input[type="text"][aria-label][placeholder]';

        $page = visit('/builder-searchable-browser-test?grouped=1')
            ->assertPresent('[data-testid="builder"]');

        $page->page()->locator('[data-testid="add-block"][aria-expanded="false"]')->click();

        $page
            ->assertVisible($contentGroup)
            ->assertVisible($mediaGroup)
            ->assertNoAccessibilityIssues();

        visit('/builder-searchable-browser-test?grouped=1')->inDarkMode()
            ->click('[data-testid="add-block"][aria-expanded="false"]')
            ->assertVisible($contentGroup)
            ->assertNoAccessibilityIssues();

        $page->type($searchInput, 'resume')
            ->assertVisible($contentGroup)
            ->assertMissing($mediaGroup)
            ->type($searchInput, 'video')
            ->assertMissing($contentGroup)
            ->assertVisible($mediaGroup)
            ->type($searchInput, 'zzz')
            ->assertMissing($mediaGroup)
            ->assertVisible('[data-testid="builder"] [role="status"]:not([aria-atomic="true"])')
            ->keys($searchInput, 'Escape')
            ->assertVisible($contentGroup)
            ->assertVisible($mediaGroup)
            ->click($mediaGroup . ' button')
            ->assertVisible('[data-testid="video-url"]');

        $page->page()->locator('[data-testid="add-block"][aria-expanded="false"]')->click();

        $page
            ->assertNotPresent($mediaGroup)
            ->assertVisible($contentGroup)
            ->assertNoSmoke();
    });

    it('keeps blocks collapsed and preserves keyboard focus when reordering', function (string $renderMode): void {
        Artisan::call('filament:assets');
        $this->actingAs(User::factory()->create());
        $url = '/builder-browser-test?reordering=1&full=' . (int) ($renderMode === 'full') . '&ancestor=' . (int) ($renderMode === 'ancestor');
        $page = visit($url);
        $firstParagraph = ':nth-match([data-testid="paragraph-text"], 1)';
        $secondParagraph = ':nth-match([data-testid="paragraph-text"], 2)';
        $thirdParagraph = ':nth-match([data-testid="paragraph-text"], 3)';
        $firstDown = ':nth-match([data-testid="builder"] [data-reorder-direction="down"], 1)';
        $secondDown = ':nth-match([data-testid="builder"] [data-reorder-direction="down"], 2)';
        $secondUp = ':nth-match([data-testid="builder"] [data-reorder-direction="up"], 2)';
        $thirdUp = ':nth-match([data-testid="builder"] [data-reorder-direction="up"], 3)';

        $page->assertPresent('[data-testid="builder"]')
            ->assertMissing($firstParagraph)
            ->assertMissing($secondParagraph)
            ->assertMissing($thirdParagraph)
            ->keys($firstDown, 'Enter')
            ->assertValue($firstParagraph, 'Beta')
            ->assertValue($secondParagraph, 'Alpha')
            ->assertValue($thirdParagraph, 'Gamma')
            ->assertMissing($secondParagraph)
            ->assertPresent($secondDown . ':focus')
            ->keys($secondDown, 'Enter')
            ->assertValue($firstParagraph, 'Beta')
            ->assertValue($secondParagraph, 'Gamma')
            ->assertValue($thirdParagraph, 'Alpha')
            ->assertMissing($thirdParagraph)
            ->assertPresent($thirdUp . ':focus')
            ->assertDisabled(':nth-match([data-testid="builder"] [data-reorder-direction="down"], 3)')
            ->keys($thirdUp, 'Enter')
            ->assertValue($firstParagraph, 'Beta')
            ->assertValue($secondParagraph, 'Alpha')
            ->assertValue($thirdParagraph, 'Gamma')
            ->assertPresent($secondUp . ':focus')
            ->keys($secondUp, 'Enter')
            ->assertValue($firstParagraph, 'Alpha')
            ->assertValue($secondParagraph, 'Beta')
            ->assertValue($thirdParagraph, 'Gamma')
            ->assertPresent($firstDown . ':focus')
            ->assertDisabled(':nth-match([data-testid="builder"] [data-reorder-direction="up"], 1)')
            ->assertMissing($firstParagraph)
            ->assertMissing($secondParagraph)
            ->assertMissing($thirdParagraph)
            ->assertSeeIn('[data-testid="builder"] > [role="status"]', __('filament-forms::components.builder.reordering.moved', ['label' => 'Alpha', 'position' => 1, 'count' => 3]))
            ->assertNoSmoke();
    })->with(['partial', 'full', 'ancestor']);

    it('provides accessible non-tabbable move actions for collapsed blocks', function (string $renderMode): void {
        Artisan::call('filament:assets');
        $this->actingAs(User::factory()->create());
        $url = '/builder-browser-test?reordering=1&screenReader=1&full=' . (int) ($renderMode === 'full') . '&ancestor=' . (int) ($renderMode === 'ancestor');
        $page = visit($url);
        $controls = '[data-testid="builder"] [data-reorder-direction]';
        $page->assertPresent('[data-testid="builder"]')
            ->assertCount($controls, 6)
            ->assertNotPresent('[data-testid="builder"] [aria-hidden="true"] [data-reorder-direction]');

        foreach (range(1, 6) as $position) {
            $page->assertAttribute(':nth-match(' . $controls . ', ' . $position . ')', 'tabindex', '-1');
        }

        $page->assertNoSmoke();

        if ($renderMode === 'partial') {
            $page->assertNoAccessibilityIssues();
            $page->inDarkMode()->assertNoAccessibilityIssues();
        }
    })->with(['partial', 'full', 'ancestor']);

    it('renders appended and between blocks with current defaults while preserving edited data in the browser', function (): void {
        Artisan::call('filament:assets');

        $this->actingAs(User::factory()->create());

        $paragraph = '[data-testid="paragraph-text"]';
        $firstParagraph = ':nth-match([data-testid="paragraph-text"], 1)';
        $secondParagraph = ':nth-match([data-testid="paragraph-text"], 2)';
        $heading = '[data-testid="heading-title"]';
        $page = visit('/builder-browser-test')
            ->assertPresent('[data-testid="builder"]')
            ->assertNotPresent($paragraph);

        $page->page()->locator('[data-testid="add-block"][aria-expanded="false"]')->click();

        $page
            ->click('button:has-text("Paragraph"):visible')
            ->assertValue($paragraph, 'Paragraph 1')
            ->type($paragraph, 'Welcome to the autumn edition');

        $page->page()->locator('[data-testid="add-block"][aria-expanded="false"]')->click();

        $page
            ->click('button:has-text("Heading"):visible')
            ->type($heading, 'What is new');

        $page->page()->locator(':nth-match([data-testid="add-between"][aria-expanded="false"], 1)')->click();

        $page
            ->click('button:has-text("Paragraph"):visible')
            ->assertCount($paragraph, 2)
            ->assertValue($firstParagraph, 'Welcome to the autumn edition')
            ->assertValue($secondParagraph, 'Paragraph 3')
            ->assertValue($heading, 'What is new')
            ->assertScript('Array.from(document.querySelectorAll(\'[data-testid="builder"] input\')).map(input => input.value)', ['Welcome to the autumn edition', 'Paragraph 3', 'What is new'])
            ->assertNoSmoke();

        $page->assertCount('[data-testid="add-between"]', 2);

        foreach (range(1, 2) as $position) {
            $pickerId = $page->attribute(':nth-match([data-testid="add-between"], ' . $position . ')', 'aria-controls');

            $page->assertMissing('[id="' . $pickerId . '"]');
        }

        $page->click(':nth-match([data-testid="delete-block"], 2)')
            ->assertCount($paragraph, 1)
            ->assertValue($paragraph, 'Welcome to the autumn edition')
            ->assertValue($heading, 'What is new')
            ->assertNoSmoke();
    });

    it('can search blocks in the picker in the browser', function (): void {
        Artisan::call('filament:assets');

        $this->actingAs(User::factory()->create());

        $addBlockAction = '[data-testid="add-block"]';
        $noSearchResultsMessage = '[data-testid="builder"] [role="status"]:not([aria-atomic="true"])';
        $searchInput = '[data-testid="builder"] input[type="text"][aria-label][placeholder]';
        $page = visit('/builder-searchable-browser-test');

        $page
            ->assertPresent('[data-testid="builder"]')
            ->assertAttribute($addBlockAction, 'aria-expanded', 'false');

        // Use the native locator timeout so a slow click is not repeated, toggling the picker closed again.
        $page->page()->locator($addBlockAction . '[aria-expanded="false"]')->click();

        $page
            ->assertVisible($searchInput)
            ->assertAttribute($searchInput, 'type', 'text')
            ->assertPresent($searchInput . ':focus')
            ->type($searchInput, 'ReSeArCh & DEVELOPMENT')
            ->assertVisible('[data-testid="builder"] [data-block-label="research & development"]')
            ->assertMissing('[data-testid="builder"] [data-block-label="paragraph"]')
            ->type($searchInput, 'zzz')
            ->assertVisible($noSearchResultsMessage)
            ->keys($searchInput, 'Escape')
            ->assertValue($searchInput, '')
            ->assertVisible($searchInput)
            ->assertVisible('[data-testid="builder"] [data-block-label="paragraph"]')
            ->keys($searchInput, 'Escape')
            ->assertMissing($searchInput)
            ->assertPresent($addBlockAction . ':focus');

        $page->page()->locator($addBlockAction . '[aria-expanded="false"]')->click();

        $page
            ->type($searchInput, 'video')
            ->click('[data-testid="builder"] [data-block-label="video"]')
            ->assertCount('[data-testid="builder"] .fi-fo-builder-item', 1);

        $page->page()->locator($addBlockAction . '[aria-expanded="false"]')->click();

        $page
            ->type($searchInput, 'video')
            ->assertVisible($noSearchResultsMessage)
            ->assertNoSmoke()
            ->assertNoAccessibilityIssues();

        $page->inDarkMode()
            ->click($addBlockAction . '[aria-expanded="false"]')
            ->fill($searchInput, 'zzz')
            ->assertVisible($noSearchResultsMessage)
            ->assertNoAccessibilityIssues();
    });

    it('clears a debounced block picker search with `Escape` before the debounce elapses', function (): void {
        Artisan::call('filament:assets');

        $this->actingAs(User::factory()->create());

        $searchInput = '[data-testid="debounced-builder"] input[type="text"][aria-label][placeholder]';

        $page = visit('/builder-searchable-browser-test')
            ->assertPresent('[data-testid="debounced-builder"]');

        $page->page()->locator('[data-testid="add-debounced-block"][aria-expanded="false"]')->click();

        $page
            ->assertVisible($searchInput)
            ->type($searchInput, 'zzz')
            ->keys($searchInput, 'Escape')
            ->assertVisible($searchInput)
            ->assertValue($searchInput, '')
            ->assertVisible('[data-testid="debounced-builder"] [data-block-label="paragraph"]')
            ->assertMissing('[data-testid="debounced-builder"] [role="status"]:not([aria-atomic="true"])')
            ->assertNoSmoke();
    });

    it('closes only the block picker with `Escape` when it is inside a modal', function (): void {
        Artisan::call('filament:assets');

        $this->actingAs(User::factory()->create());

        $modal = '[data-testid="builder-modal"]';
        $addBlockAction = '[data-testid="add-modal-block"]';
        $searchInput = '[data-testid="modal-builder"] .fi-fo-builder-block-picker-search-ctn input';
        $page = visit('/builder-searchable-browser-test');

        $page
            ->click('[data-testid="modal-builder-trigger"]')
            ->assertVisible($modal)
            ->assertPresent('[data-testid="modal-builder"]');

        $page->page()->locator($addBlockAction . '[aria-expanded="false"]')->click();

        $page
            ->assertVisible($searchInput)
            ->assertNoAccessibilityIssues()
            ->type($searchInput, 'zzz')
            ->keys($searchInput, 'Escape')
            ->assertValue($searchInput, '')
            ->assertVisible($searchInput)
            ->assertVisible($modal)
            ->keys($searchInput, 'Escape')
            ->assertMissing($searchInput)
            ->assertVisible($modal)
            ->assertPresent($addBlockAction . ':focus')
            ->keys($addBlockAction, 'Escape')
            ->assertMissing($modal)
            ->assertNoSmoke();

        $page->inDarkMode()
            ->click('[data-testid="modal-builder-trigger"]')
            ->assertVisible($modal)
            ->click($addBlockAction . '[aria-expanded="false"]')
            ->assertVisible($searchInput)
            ->assertNoAccessibilityIssues();
    });

    it('clears and focuses the block picker search after clicking away and reopening', function (): void {
        Artisan::call('filament:assets');

        $this->actingAs(User::factory()->create());

        $searchInput = '[data-testid="builder"] .fi-fo-builder-block-picker-search-ctn input';
        $page = visit('/builder-searchable-browser-test');

        $page->assertPresent('[data-testid="builder"]');

        $page->page()->locator('[data-testid="add-block"][aria-expanded="false"]')->click();

        $page
            ->assertPresent($searchInput . ':focus')
            ->type($searchInput, 'video')
            ->assertVisible('[data-testid="builder"] [data-block-label="video"]')
            ->assertMissing('[data-testid="builder"] [data-block-label="paragraph"]')
            ->click('[data-testid="outside-picker"]')
            ->assertMissing($searchInput);

        $page->page()->locator('[data-testid="add-block"][aria-expanded="false"]')->click();

        $page
            ->assertVisible($searchInput)
            ->assertValue($searchInput, '')
            ->assertPresent($searchInput . ':focus')
            ->assertVisible('[data-testid="builder"] [data-block-label="paragraph"]')
            ->assertVisible('[data-testid="builder"] [data-block-label="research & development"]')
            ->assertVisible('[data-testid="builder"] [data-block-label="video"]')
            ->assertMissing('[data-testid="builder"] [role="status"]:not([aria-atomic="true"])')
            ->assertNoSmoke();
    });

    it('searches independently in the add-between picker and inserts the selected block in order', function (): void {
        Artisan::call('filament:assets');

        $this->actingAs(User::factory()->create());

        $endPicker = '[data-testid="builder"] > .fi-fo-builder-block-picker';
        $betweenPicker = '[data-testid="builder"] .fi-fo-builder-add-between-items-ctn';

        $page = visit('/builder-searchable-browser-test')
            ->assertPresent('[data-testid="builder"]');

        $page->page()->locator('[data-testid="add-block"][aria-expanded="false"]')->click();

        $page
            ->click($endPicker . ' [data-block-label="paragraph"]')
            ->assertCount('[data-testid="builder"] .fi-fo-builder-item', 1);

        $page->page()->locator('[data-testid="add-block"][aria-expanded="false"]')->click();

        $page
            ->click($endPicker . ' [data-block-label="research & development"]')
            ->assertCount('[data-testid="builder"] .fi-fo-builder-item', 2);

        $page->page()->locator('[data-testid="add-block"][aria-expanded="false"]')->click();

        $page
            ->type($endPicker . ' .fi-fo-builder-block-picker-search-ctn input', 'paragraph')
            ->click('[data-testid="outside-picker"]')
            ->hover('[data-testid="builder"] .fi-fo-builder-item:first-child');

        $page->page()->locator($betweenPicker . ' button[aria-expanded="false"]')->click();

        $page
            ->assertValue($betweenPicker . ' .fi-fo-builder-block-picker-search-ctn input', '')
            ->type($betweenPicker . ' .fi-fo-builder-block-picker-search-ctn input', 'vídeo')
            ->assertMissing($betweenPicker . ' [data-block-label="paragraph"]')
            ->assertValue($endPicker . ' .fi-fo-builder-block-picker-search-ctn input', 'paragraph')
            ->click($betweenPicker . ' [data-block-label="video"]')
            ->assertCount('[data-testid="builder"] .fi-fo-builder-item', 3)
            ->assertScript('Array.from(document.querySelectorAll(\'[data-testid="builder"] .fi-fo-builder-item input\'), input => input.id.split(\'.\').pop())', ['text', 'url', 'title'])
            ->assertNoSmoke();
    });

    it('can search and insert blocks after changing the block catalog', function (): void {
        Artisan::call('filament:assets');

        $this->actingAs(User::factory()->create());

        $searchInput = '[data-testid="builder"] .fi-fo-builder-block-picker-search-ctn input';
        $page = visit('/builder-searchable-browser-test')
            ->click('[data-testid="update-blocks"]');

        $page->page()->locator('[data-testid="add-block"][aria-expanded="false"]')->click();

        $page
            ->type($searchInput, 'video')
            ->assertVisible('[data-testid="builder"] [data-block-label="video heading"]')
            ->assertVisible('[data-testid="builder"] [data-block-label="video quote"]')
            ->assertNotPresent('[data-testid="builder"] [data-block-label="video"]')
            ->assertMissing('[data-testid="builder"] [data-block-label="introduction"]')
            ->fill($searchInput, 'quote')
            ->assertMissing('[data-testid="builder"] [data-block-label="video heading"]')
            ->assertVisible('[data-testid="builder"] [data-block-label="video quote"]')
            ->assertMissing('[data-testid="builder"] [role="status"]:not([aria-atomic="true"])')
            ->click('[data-testid="builder"] [data-block-label="video quote"]')
            ->assertVisible('[data-testid="builder"] input[id$=".quotation"]')
            ->assertCount('[data-testid="builder"] .fi-fo-builder-item', 1)
            ->assertNoSmoke();
    });

    it('focuses the search when blocks become available and after deleting the last allowed block', function (): void {
        Artisan::call('filament:assets');

        $this->actingAs(User::factory()->create());

        $searchInput = '[data-testid="builder"] .fi-fo-builder-block-picker-search-ctn input';
        $page = visit('/builder-searchable-browser-test?empty=1&limited=1')
            ->assertPresent('[data-testid="builder"]')
            ->assertNotPresent($searchInput);

        $page->click('[data-testid="enable-blocks"]');

        $page->assertAttribute('[data-testid="add-block"]', 'aria-expanded', 'false');

        $page->page()->locator('[data-testid="add-block"][aria-expanded="false"]')->click();

        $page
            ->assertVisible($searchInput)
            ->assertAttribute('[data-testid="add-block"]', 'aria-expanded', 'true')
            ->assertPresent($searchInput . ':focus')
            ->click('[data-testid="builder"] [data-block-label="video"]')
            ->assertCount('[data-testid="builder"] .fi-fo-builder-item', 1)
            ->assertNotPresent($searchInput)
            ->click('[data-testid="builder"] .fi-fo-builder-item-header-end-actions button')
            ->assertNotPresent('[data-testid="builder"] .fi-fo-builder-item')
            ->assertAttribute('[data-testid="add-block"]', 'aria-expanded', 'false');

        $page->page()->locator('[data-testid="add-block"][aria-expanded="false"]')->click();

        $page
            ->assertVisible($searchInput)
            ->assertAttribute('[data-testid="add-block"]', 'aria-expanded', 'true')
            ->assertPresent($searchInput . ':focus')
            ->assertNoSmoke();
    });

    it('can add a searched block using `Tab` and `Enter`', function (): void {
        Artisan::call('filament:assets');

        $this->actingAs(User::factory()->create());

        $searchInput = '[data-testid="builder"] .fi-fo-builder-block-picker-search-ctn input';
        $option = '[data-testid="builder"] [data-block-label="video"]';
        $page = visit('/builder-searchable-browser-test');

        $page->assertPresent('[data-testid="builder"]');

        $page->page()->locator('[data-testid="add-block"][aria-expanded="false"]')->click();

        $page
            ->assertVisible($searchInput)
            ->assertPresent($searchInput . ':focus')
            ->type($searchInput, 'video')
            ->assertMissing('[data-testid="builder"] [data-block-label="paragraph"]')
            ->assertVisible($option)
            ->assertPresent('[data-testid="builder"] button[data-block-label="video"]')
            ->keys($searchInput, 'Tab')
            ->assertPresent($option . ':focus')
            ->keys($option, 'Enter')
            ->assertVisible('[data-testid="builder"] input[id$=".url"]')
            ->assertCount('[data-testid="builder"] .fi-fo-builder-item', 1)
            ->assertMissing($searchInput)
            ->assertNoSmoke();
    });

    it('can reopen the picker and add a block after `blockPickerWidth()` changes', function (bool $isSearchable): void {
        Artisan::call('filament:assets');

        $this->actingAs(User::factory()->create());

        $page = visit('/builder-searchable-browser-test?notSearchable=' . (int) (! $isSearchable))
            ->assertPresent('[data-testid="builder"]');

        $page->page()->locator('[data-testid="add-block"][aria-expanded="false"]')->click();

        $page
            ->assertAttribute('[data-testid="add-block"]', 'aria-expanded', 'true');

        $page->click('[data-testid="widen-picker"]');

        $page->assertAttribute('[data-testid="add-block"]', 'aria-expanded', 'false');

        $page->page()->locator('[data-testid="add-block"][aria-expanded="false"]')->click();

        $page
            ->assertAttribute('[data-testid="add-block"]', 'aria-expanded', 'true')
            ->click('[data-testid="builder"] .fi-dropdown-list-item:first-child')
            ->assertCount('[data-testid="builder"] .fi-fo-builder-item', 1)
            ->assertNoSmoke();
    })->with(['searchable' => true, 'not searchable' => false]);
});

class BuilderWithItemActions extends Livewire
{
    public bool $isLive = false;

    public ?bool $partialRender = null;

    public bool $generateUuids = true;

    public bool $hasBlockPreviews = false;

    public function form(Schema $form): Schema
    {
        $builder = Builder::make('items')
            ->generateUuidUsing($this->generateUuids)
            ->cloneable()
            ->reorderableWithButtons()
            ->partiallyRenderAfterActionsCalled($this->partialRender)
            ->afterStateUpdated(fn () => $this->dispatch('items-updated'))
            ->blocks([
                Builder\Block::make('one')->schema([
                    TextInput::make('foo')->default(fn (): string => 'Draft ' . count($this->data['group']['items'] ?? [])),
                ]),
                Builder\Block::make('limited')->schema([
                    TextInput::make('foo'),
                ])->maxItems(1),
            ])
            ->blockPreviews($this->hasBlockPreviews);

        if ($this->isLive) {
            $builder->live();
        }

        return $form->components([
            Section::make('Items')->statePath('group')->schema([$builder]),
            TextInput::make('sibling')->default('Untouched'),
        ])->statePath('data');
    }
}

class TestComponentWithBuilder extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                Builder::make('builder')
                    ->blocks([
                        Builder\Block::make('one')
                            ->schema([
                                TextInput::make('foo')
                                    ->distinct(),
                            ]),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}

class TestComponentWithActionInBuilder extends Livewire
{
    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                Builder::make('blocks')
                    ->blocks([
                        Builder\Block::make('text')
                            ->schema([
                                TextInput::make('content'),
                                Action::make('captureSchemaState')
                                    ->action(function (array $schemaState): void {
                                        $this->dispatch('state-captured', state: $schemaState);
                                    }),
                            ]),
                    ])
                    ->default([
                        ['type' => 'text', 'data' => ['content' => 'Block 1 content']],
                        ['type' => 'text', 'data' => ['content' => 'Block 2 content']],
                    ]),
            ])
            ->statePath('data');
    }
}

class TestComponentWithExtraItemActionInBuilder extends Livewire
{
    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                Builder::make('blocks')
                    ->blocks([
                        Builder\Block::make('paragraph')
                            ->schema([
                                TextInput::make('content'),
                            ]),
                    ])
                    ->extraItemActions([
                        Action::make('captureBlockState')
                            ->action(function (array $schemaState): void {
                                $this->dispatch('state-captured', state: $schemaState);
                            }),
                    ])
                    ->default([
                        ['type' => 'paragraph', 'data' => ['content' => 'First Block']],
                        ['type' => 'paragraph', 'data' => ['content' => 'Second Block']],
                    ]),
            ])
            ->statePath('data');
    }
}

class RenderBuilderWithNotAddable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->addable(false),
        ])->statePath('data');
    }
}

class RenderBuilderWithClosureAddable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->addable(static fn (): bool => false),
        ])->statePath('data');
    }
}

class RenderBuilderWithNotDeletable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->deletable(false),
        ])->statePath('data');
    }
}

class RenderBuilderWithClosureDeletable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->deletable(static fn (): bool => false),
        ])->statePath('data');
    }
}

class RenderBuilderWithCollapsible extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->collapsible(),
        ])->statePath('data');
    }
}

class RenderBuilderWithNoBlockLabels extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->blockLabels(false),
        ])->statePath('data');
    }
}

class RenderBuilderWithNoBlockNumbers extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->blockNumbers(false),
        ])->statePath('data');
    }
}

class RenderBuilderWithNoBlockHeaders extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->blockHeaders(false),
        ])->statePath('data');
    }
}

class RenderBuilderWithNoTruncateLabel extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->truncateBlockLabel(false),
        ])->statePath('data');
    }
}

class RenderBuilderWithClosureTruncateLabel extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->truncateBlockLabel(static fn (): bool => false),
        ])->statePath('data');
    }
}

class RenderBuilderWithNoDragAndDrop extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->reorderableWithDragAndDrop(false),
        ])->statePath('data');
    }
}

class RenderBuilderWithReorderButtons extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->reorderableWithButtons(),
        ])->statePath('data');
    }
}

class RenderBuilderWithBlockPickerColumns extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->blockPickerColumns(['default' => 1, 'sm' => 2, 'lg' => 3]),
        ])->statePath('data');
    }
}

class RenderBuilderWithClosureBlockPickerWidth extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->blockPickerWidth(static fn (): string => 'lg'),
        ])->statePath('data');
    }
}

class RenderBuilderWithLabelBetweenItems extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->labelBetweenItems('or'),
        ])->statePath('data');
    }
}

class RenderBuilderWithClosureAddActionLabel extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->addActionLabel(static fn (): string => 'Add custom block'),
        ])->statePath('data');
    }
}

class RenderBuilderWithCloneable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->cloneable(),
        ])->statePath('data');
    }
}

class RenderBuilderWithAddActionAlignment extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->addActionAlignment('center'),
        ])->statePath('data');
    }
}

class RenderBuilderWithNotReorderable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->reorderable(false),
        ])->statePath('data');
    }
}

class RenderBuilderWithClosureReorderable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')->blocks([Builder\Block::make('one')->schema([TextInput::make('foo')])])->reorderable(static fn (): bool => false),
        ])->statePath('data');
    }
}

class TestComponentWithBuilderFilledFromMount extends Livewire
{
    public mixed $initialData = null;

    public function mount(): void
    {
        $this->form->fill(['builder' => $this->initialData]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                Builder::make('builder')
                    ->blocks([
                        Builder\Block::make('one')
                            ->schema([
                                TextInput::make('foo'),
                            ]),
                    ]),
            ])
            ->statePath('data');
    }
}

class BuilderInStatePathAncestorSetByHook extends Livewire
{
    public function mount(): void
    {
        $this->form->fill([
            'trigger' => null,
            'group' => [
                'blocks' => [
                    ['type' => 'one', 'data' => ['foo' => 'A']],
                ],
            ],
        ]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                // The `Section` is deliberately registered before the `trigger` field, so that
                // the `afterStateUpdated` walk traverses it, and the `Builder` caches its
                // items, before the `trigger` field's hook runs `$set()`.
                Section::make('Blocks')
                    ->statePath('group')
                    ->schema([
                        Builder::make('blocks')
                            ->addable(false) // Without the add action, its block picker does not render every block type's label, so the assertions below can rely on the rendered block headers alone.
                            ->blocks([
                                Builder\Block::make('one')
                                    ->label('First block type')
                                    ->schema([
                                        TextInput::make('foo'),
                                    ]),
                                Builder\Block::make('two')
                                    ->label('Second block type')
                                    ->schema([
                                        TextInput::make('bar'),
                                    ]),
                            ]),
                    ]),
                TextInput::make('trigger')
                    ->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('group', [
                            'blocks' => [
                                ['type' => 'one', 'data' => ['foo' => 'A']],
                                ['type' => 'two', 'data' => ['bar' => 'B']],
                            ],
                        ]);
                    }),
            ])
            ->statePath('data');
    }
}

class RenderBuilderWithSearchableBlocks extends Livewire
{
    public bool $hasGroups = false;

    public function form(Schema $form): Schema
    {
        return $form->schema([
            Builder::make('content')
                ->searchable()
                ->searchPrompt(new HtmlString('<span title="Search">Find &quot;R&amp;D&quot;</span>'))
                ->noSearchResultsMessage(new HtmlString('<strong>No matching blocks</strong>'))
                ->blocks(fn (): array => $this->hasGroups ? [
                    'Content & layout' => [
                        Builder\Block::make('paragraph')->schema([TextInput::make('text')]),
                        Builder\Block::make('heading')->schema([TextInput::make('title')]),
                    ],
                    'Media' => [Builder\Block::make('video')->maxItems(1)->schema([TextInput::make('url')])],
                    'Empty' => [],
                    Builder\Block::make('divider'),
                ] : [
                    Builder\Block::make('paragraph')
                        ->label('Paragraph')
                        ->schema([TextInput::make('text')]),
                    Builder\Block::make('heading')
                        ->label(new HtmlString('Editor&apos;s picks'))
                        ->schema([TextInput::make('title')]),
                    Builder\Block::make('video')
                        ->label('Video')
                        ->maxItems(1)
                        ->schema([TextInput::make('url')]),
                ]),
        ])->statePath('data');
    }
}
