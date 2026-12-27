<?php

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\Enums\ActionStatus;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Enums\IconSize;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Facades\FilamentView;
use Filament\Support\Icons\Heroicon;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Tests\Actions\TestCase;
use Filament\Tests\Fixtures\Enums\IntegerBackedEnum;
use Filament\Tests\Fixtures\Enums\StringBackedEnum;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Fixtures\Pages\Actions;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Livewire\Livewire;
use PHPUnit\Framework\ExpectationFailedException;

use function Filament\Tests\livewire;

uses(TestCase::class);

it('can set `alpineClickHandler()`', function (): void {
    $action = Action::make('test')
        ->alpineClickHandler('doSomething()');

    expect($action->getCustomAlpineClickHandler())->toBe('doSomething()');
});

it('can set `livewireTarget()`', function (): void {
    $action = Action::make('test')
        ->livewireTarget('someMethod');

    expect($action->getLivewireTarget())->toBe('someMethod');
});

it('can set `markAsRead()`', function (): void {
    $action = Action::make('test')
        ->markAsRead();

    expect($action->shouldMarkAsRead())->toBeTrue();
});

it('can set `markAsUnread()`', function (): void {
    $action = Action::make('test')
        ->markAsUnread();

    expect($action->shouldMarkAsUnread())->toBeTrue();
});

it('can set `grouped()` display style', function (): void {
    $action = Action::make('test')->grouped();

    expect($action->isButton())->toBeFalse();
    expect($action->isLink())->toBeFalse();
    expect($action->isIconButton())->toBeFalse();
});

it('can set `bulk()`', function (): void {
    $action = Action::make('delete');

    expect($action->isBulk())->toBeFalse();

    $action->bulk();

    expect($action->isBulk())->toBeTrue();

    $action->bulk(false);

    expect($action->isBulk())->toBeFalse();
});

it('can set `nestingIndex()`', function (): void {
    $action = Action::make('test');

    expect($action->getNestingIndex())->toBeNull();

    $action->nestingIndex(2);

    expect($action->getNestingIndex())->toBe(2);
});

it('can set `actionJs()` as alias for `alpineClickHandler()`', function (): void {
    $action = Action::make('test')
        ->actionJs('doSomething()');

    expect($action->getCustomAlpineClickHandler())->toBe('doSomething()');
});

it('tracks `success()` and `failure()` status', function (): void {
    $action = Action::make('test');

    $action->success();

    expect($action->getStatus())->toBe(ActionStatus::Success);

    $action->failure();

    expect($action->getStatus())->toBe(ActionStatus::Failure);
});

it('can serialize to array via `toArray()` and restore via `fromArray()`', function (): void {
    $action = Action::make('save')
        ->label('Save Record')
        ->color('primary')
        ->icon(Heroicon::OutlinedCheck)
        ->size(Size::Large)
        ->tooltip('Click to save')
        ->markAsRead()
        ->disabled();

    $array = $action->toArray();

    expect($array['name'])->toBe('save');
    expect($array['label'])->toBe('Save Record');
    expect($array['color'])->toBe('primary');
    expect($array['size'])->toBe(Size::Large);
    expect($array['tooltip'])->toBe('Click to save');
    expect($array['shouldMarkAsRead'])->toBeTrue();
    expect($array['isDisabled'])->toBeTrue();

    $restored = Action::fromArray($array);

    expect($restored->getName())->toBe('save');
    expect($restored->getLabel())->toBe('Save Record');
    expect($restored->getColor())->toBe('primary');
    expect($restored->getTooltip())->toBe('Click to save');
    expect($restored->shouldMarkAsRead())->toBeTrue();
    expect($restored->isDisabled())->toBeTrue();
});

it('can use `badge()` with a value to set badge content', function (): void {
    $action = Action::make('notifications')
        ->badge(5);

    expect($action->getBadge())->toBe('5');
    expect($action->isBadge())->toBeFalse();
});

it('can use `badge()` without arguments to set badge view', function (): void {
    $action = Action::make('tag')
        ->badge();

    expect($action->isBadge())->toBeTrue();
});

it('returns `close()` from `getAlpineClickHandler()` when `shouldClose()` is `true`', function (): void {
    $action = Action::make('dismiss')
        ->close();

    expect($action->getAlpineClickHandler())->toBe('close()');
});

it('returns `markAsRead()` from `getAlpineClickHandler()` when `shouldMarkAsRead()` is `true`', function (): void {
    $action = Action::make('read')
        ->markAsRead();

    expect($action->getAlpineClickHandler())->toBe('markAsRead()');
});

it('returns `markAsUnread()` from `getAlpineClickHandler()` when `shouldMarkAsUnread()` is `true`', function (): void {
    $action = Action::make('unread')
        ->markAsUnread();

    expect($action->getAlpineClickHandler())->toBe('markAsUnread()');
});

it('can set and get `parentAction()`', function (): void {
    $parent = Action::make('parent');
    $child = Action::make('child')
        ->parentAction($parent);

    expect($child->getParentAction())->toBe($parent);
    expect($child->getParentAction()->getName())->toBe('parent');
});

it('returns `null` for `getAlpineClickHandler()` by default', function (): void {
    $action = Action::make('test');

    expect($action->getAlpineClickHandler())->toBeNull();
});

it('returns `false` for `shouldClearRecordAfter()` by default', function (): void {
    $action = Action::make('test');

    expect($action->shouldClearRecordAfter())->toBeFalse();
});

it('returns `callMountedAction` for `getLivewireCallMountedActionName()`', function (): void {
    $action = Action::make('test');

    expect($action->getLivewireCallMountedActionName())->toBe('callMountedAction');
});

it('can use deprecated `hold()` as alias for `halt()`', function (): void {
    $action = Action::make('test');

    expect(fn () => $action->hold())->toThrow(Halt::class);
});

it('can set `keyBindings()` with a string', function (): void {
    $action = Action::make('save')
        ->keyBindings('mod+s');

    expect($action->getKeyBindings())->toBe(['mod+s']);
});

it('can set `keyBindings()` with an array', function (): void {
    $action = Action::make('save')
        ->keyBindings(['mod+s', 'mod+enter']);

    expect($action->getKeyBindings())->toBe(['mod+s', 'mod+enter']);
});

it('returns `null` from `getKeyBindings()` when not set', function (): void {
    $action = Action::make('test');

    expect($action->getKeyBindings())->toBeNull();
});

it('can set `keyBindings()` with a `Closure`', function (): void {
    $action = Action::make('save')
        ->keyBindings(static fn (): array => ['mod+s']);

    expect($action->getKeyBindings())->toBe(['mod+s']);
});

it('can set `requiresConfirmation()`', function (): void {
    $action = Action::make('delete');

    expect($action->isConfirmationRequired())->toBeFalse();

    $action->requiresConfirmation();

    expect($action->isConfirmationRequired())->toBeTrue();
});

it('can set `requiresConfirmation()` with a `Closure`', function (): void {
    $action = Action::make('delete')
        ->requiresConfirmation(static fn (): bool => true);

    expect($action->isConfirmationRequired())->toBeTrue();
});

it('can set `outlined()`', function (): void {
    $action = Action::make('test');

    expect($action->isOutlined())->toBeFalse();

    $action->outlined();

    expect($action->isOutlined())->toBeTrue();
});

it('can set `disabled()`', function (): void {
    $action = Action::make('test');

    expect($action->isDisabled())->toBeFalse();

    $action->disabled();

    expect($action->isDisabled())->toBeTrue();
});

it('can set `close()` and check `shouldClose()`', function (): void {
    $action = Action::make('dismiss');

    expect($action->shouldClose())->toBeFalse();

    $action->close();

    expect($action->shouldClose())->toBeTrue();
});

it('can set `close()` with a `Closure`', function (): void {
    $action = Action::make('dismiss')
        ->close(static fn (): bool => true);

    expect($action->shouldClose())->toBeTrue();
});

it('can set `sort()` and check `getSort()`', function (): void {
    $action = Action::make('test');

    expect($action->getSort())->toBe(0);

    $action->sort(5);

    expect($action->getSort())->toBe(5);
});

it('can set `sort()` with a `Closure`', function (): void {
    $action = Action::make('test')
        ->sort(static fn (): int => 10);

    expect($action->getSort())->toBe(10);
});

it('can set `deselectRecordsAfterCompletion()`', function (): void {
    $action = Action::make('bulk-delete');

    expect($action->shouldDeselectRecordsAfterCompletion())->toBeFalse();

    $action->deselectRecordsAfterCompletion();

    expect($action->shouldDeselectRecordsAfterCompletion())->toBeTrue();
});

it('can set `deselectRecordsAfterCompletion()` with a `Closure`', function (): void {
    $action = Action::make('bulk-delete')
        ->deselectRecordsAfterCompletion(static fn (): bool => true);

    expect($action->shouldDeselectRecordsAfterCompletion())->toBeTrue();
});

it('can set `groupedIcon()` and get with `getGroupedIcon()`', function (): void {
    $action = Action::make('test');

    expect($action->getGroupedIcon())->toBeNull();

    $action->groupedIcon('heroicon-o-cog');

    expect($action->getGroupedIcon())->toBe('heroicon-o-cog');
});

it('can set `tableIcon()` and get with `getTableIcon()`', function (): void {
    $action = Action::make('test');

    expect($action->getTableIcon())->toBeNull();

    $action->tableIcon('heroicon-o-pencil');

    expect($action->getTableIcon())->toBe('heroicon-o-pencil');
});

it('returns fluent `$this` from `before()`', function (): void {
    $action = Action::make('test');

    $result = $action->before(static fn () => null);

    expect($result)->toBe($action);
});

it('returns fluent `$this` from `after()`', function (): void {
    $action = Action::make('test');

    $result = $action->after(static fn () => null);

    expect($result)->toBe($action);
});

it('returns fluent `$this` from `beforeFormFilled()`', function (): void {
    $action = Action::make('test');

    $result = $action->beforeFormFilled(static fn () => null);

    expect($result)->toBe($action);
});

it('returns fluent `$this` from `afterFormValidated()`', function (): void {
    $action = Action::make('test');

    $result = $action->afterFormValidated(static fn () => null);

    expect($result)->toBe($action);
});

it('fills and validates mounted actions using form lifecycle hooks', function (): void {
    livewire(FormLifecycleActions::class)
        ->mountAction('save')
        ->assertSchemaStateSet(['title' => 'Initial title'])
        ->assertSet('observedState', ['beforeFill' => [], 'afterFill' => ['title' => 'Initial title']])
        ->fillForm(['title' => 'Updated title'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertSet('observedState', [
            'beforeFill' => [],
            'afterFill' => ['title' => 'Initial title'],
            'beforeValidate' => ['title' => 'Updated title'],
            'afterValidate' => ['title' => 'Updated title'],
            'saved' => ['title' => 'Updated title'],
        ]);
});

describe('construction and properties', function (): void {
    it('returns `null` from `getDefaultName()`', function (): void {
        expect(Action::getDefaultName())->toBeNull();
    });

    it('defaults `shouldMarkAsRead()` to `false`', function (): void {
        $action = Action::make('test');

        expect($action->shouldMarkAsRead())->toBeFalse();
    });

    it('can set `markAsRead()` with a `Closure`', function (): void {
        $action = Action::make('test')
            ->markAsRead(static fn (): bool => true);

        expect($action->shouldMarkAsRead())->toBeTrue();
    });

    it('defaults `shouldMarkAsUnread()` to `false`', function (): void {
        $action = Action::make('test');

        expect($action->shouldMarkAsUnread())->toBeFalse();
    });

    it('can set `markAsUnread()` with a `Closure`', function (): void {
        $action = Action::make('test')
            ->markAsUnread(static fn (): bool => true);

        expect($action->shouldMarkAsUnread())->toBeTrue();
    });

    it('defaults `isBulk()` to `false`', function (): void {
        $action = Action::make('test');

        expect($action->isBulk())->toBeFalse();
    });

    it('can set `bulk()` with a `Closure`', function (): void {
        $action = Action::make('test')
            ->bulk(static fn (): bool => true);

        expect($action->isBulk())->toBeTrue();
    });

    it('defaults `getNestingIndex()` to `null`', function (): void {
        $action = Action::make('test');

        expect($action->getNestingIndex())->toBeNull();
    });

    it('can set `nestingIndex()`', function (): void {
        $action = Action::make('test')
            ->nestingIndex(3);

        expect($action->getNestingIndex())->toBe(3);
    });

    it('defaults `getParentAction()` to `null`', function (): void {
        $action = Action::make('test');

        expect($action->getParentAction())->toBeNull();
    });

    it('can set `parentAction()`', function (): void {
        $parent = Action::make('parent');
        $child = Action::make('child')
            ->parentAction($parent);

        expect($child->getParentAction())->toBe($parent);
    });

    it('defaults `getCustomAlpineClickHandler()` to `null`', function (): void {
        $action = Action::make('test');

        expect($action->getCustomAlpineClickHandler())->toBeNull();
    });

    it('can set `alpineClickHandler()`', function (): void {
        $action = Action::make('test')
            ->alpineClickHandler('doSomething()');

        expect($action->getCustomAlpineClickHandler())->toBe('doSomething()');
    });

    it('can set `alpineClickHandler()` with a `Closure`', function (): void {
        $action = Action::make('test')
            ->alpineClickHandler(static fn (): string => 'dynamic()');

        expect($action->getCustomAlpineClickHandler())->toBe('dynamic()');
    });

    it('defaults `getLivewireTarget()` to `null`', function (): void {
        $action = Action::make('test');

        expect($action->getLivewireTarget())->toBeNull();
    });

    it('can set `livewireTarget()`', function (): void {
        $action = Action::make('test')
            ->livewireTarget('save');

        expect($action->getLivewireTarget())->toBe('save');
    });

    it('defaults `getStatus()` to `Success` when not accessing selected records', function (): void {
        $action = Action::make('test');

        expect($action->getStatus())->toBe(ActionStatus::Success);
    });

    it('can set `actionJs()`', function (): void {
        $action = Action::make('test')
            ->actionJs('alert("hi")');

        expect($action->getCustomAlpineClickHandler())->toBe('alert("hi")');
    });

    it('can set `actionJs()` with a `Closure`', function (): void {
        $action = Action::make('test')
            ->actionJs(static fn (): string => 'alert("dynamic")');

        expect($action->getCustomAlpineClickHandler())->toBe('alert("dynamic")');
    });

    it('can convert to array with `toArray()`', function (): void {
        $action = Action::make('test')
            ->label('Test Action')
            ->color('primary')
            ->icon(Heroicon::Check);

        $array = $action->toArray();

        expect($array)->toBeArray();
        expect($array['name'])->toBe('test');
        expect($array['label'])->toBe('Test Action');
        expect($array['color'])->toBe('primary');
    });

    it('can create from array with `fromArray()`', function (): void {
        $original = Action::make('test')
            ->label('Test')
            ->color('danger');

        $array = $original->toArray();
        $restored = Action::fromArray($array);

        expect($restored->getName())->toBe('test');
        expect($restored->getLabel())->toBe('Test');
        expect($restored->getColor())->toBe('danger');
    });

    it('returns view constant names', function (): void {
        expect(Action::BUTTON_VIEW)->toBeString()->not->toBeEmpty();
        expect(Action::ICON_BUTTON_VIEW)->toBeString()->not->toBeEmpty();
        expect(Action::LINK_VIEW)->toBeString()->not->toBeEmpty();
        expect(Action::GROUPED_VIEW)->toBeString()->not->toBeEmpty();
        expect(Action::BADGE_VIEW)->toBeString()->not->toBeEmpty();
    });

    it('can set `withAttributes()`', function (): void {
        $action = Action::make('test')
            ->withAttributes(['data-test' => 'value']);

        expect($action->getExtraAttributes())->toBe(['data-test' => 'value']);
    });
});
describe('properties', function (): void {
    it('can have an icon', function (): void {
        livewire(Actions::class)
            ->assertActionHasIcon('hasIcon', Heroicon::PencilSquare)
            ->assertActionDoesNotHaveIcon('hasIcon', Heroicon::Trash);
    });

    it('can have a label', function (): void {
        livewire(Actions::class)
            ->assertActionHasLabel('hasLabel', 'My Action')
            ->assertActionDoesNotHaveLabel('hasLabel', 'My Other Action');
    });

    it('can have a color', function (): void {
        livewire(Actions::class)
            ->assertActionHasColor('hasColor', 'primary')
            ->assertActionDoesNotHaveColor('hasColor', 'gray');
    });

    it('can have a URL', function (): void {
        livewire(Actions::class)
            ->assertActionHasUrl('url', 'https://filamentphp.com')
            ->assertActionDoesNotHaveUrl('url', 'https://google.com');
    });

    it('can open a URL in a new tab', function (): void {
        livewire(Actions::class)
            ->assertActionShouldOpenUrlInNewTab('urlInNewTab')
            ->assertActionShouldNotOpenUrlInNewTab('urlNotInNewTab');
    });

    it('can use `cancelParentActionsOnClose()` to cancel all parent actions when closing a modal', function (): void {
        $action = Action::make('test')
            ->cancelParentActionsOnClose();

        expect($action->shouldCancelParentActionsOnClose())->toBeTrue();
        expect($action->shouldCancelAllParentActionsOnClose())->toBeTrue();
        expect($action->getParentActionToCancelToOnClose())->toBeNull();
    });

    it('can use `cancelParentActionsOnClose()` to cancel parent actions to a named action when closing a modal', function (): void {
        $action = Action::make('test')
            ->cancelParentActionsOnClose('parentAction');

        expect($action->shouldCancelParentActionsOnClose())->toBeTrue();
        expect($action->shouldCancelAllParentActionsOnClose())->toBeFalse();
        expect($action->getParentActionToCancelToOnClose())->toBe('parentAction');
    });

    it('can use `badge()` to set badge display mode', function (): void {
        $action = Action::make('test')->badge();

        expect($action->isBadge())->toBeTrue();
    });

    it('returns `false` for `isBadge()` by default', function (): void {
        $action = Action::make('test');

        expect($action->isBadge())->toBeFalse();
    });

    it('can use `button()` to set button display style', function (): void {
        $action = Action::make('test')->button();

        expect($action->isButton())->toBeTrue();
        expect($action->isIconButton())->toBeFalse();
        expect($action->isLink())->toBeFalse();
    });

    it('can use `iconButton()` to set icon button display style', function (): void {
        $action = Action::make('test')->iconButton();

        expect($action->isIconButton())->toBeTrue();
        expect($action->isButton())->toBeFalse();
        expect($action->isLink())->toBeFalse();
    });

    it('can use `link()` to set link display style', function (): void {
        $action = Action::make('test')->link();

        expect($action->isLink())->toBeTrue();
        expect($action->isButton())->toBeFalse();
        expect($action->isIconButton())->toBeFalse();
    });

    it('can set a tooltip via `tooltip()`', function (): void {
        $action = Action::make('test')
            ->tooltip('Help text');

        expect($action->getTooltip())->toBe('Help text');
    });

    it('returns `null` for `getTooltip()` by default', function (): void {
        $action = Action::make('test');

        expect($action->getTooltip())->toBeNull();
    });

    it('can set a size via `size()`', function (): void {
        $action = Action::make('test')
            ->size(Size::Large);

        expect($action->getSize())->toBe(Size::Large);
    });

    it('returns `null` for `getSize()` by default', function (): void {
        $action = Action::make('test');

        expect($action->getSize())->toBeNull();
    });

    it('can customise modal submit action label via `modalSubmitActionLabel()`', function (): void {
        $action = Action::make('test')
            ->modalSubmitActionLabel('Confirm');

        expect($action->getModalSubmitActionLabel())->toBe('Confirm');
    });

    it('can customise modal cancel action label via `modalCancelActionLabel()`', function (): void {
        $action = Action::make('test')
            ->modalCancelActionLabel('Dismiss');

        expect($action->getModalCancelActionLabel())->toBe('Dismiss');
    });

    it('can disable `closeModalByClickingAway()`', function (): void {
        $action = Action::make('test')
            ->closeModalByClickingAway(false);

        expect($action->isModalClosedByClickingAway())->toBeFalse();
    });

    it('can disable `closeModalByEscaping()`', function (): void {
        $action = Action::make('test')
            ->closeModalByEscaping(false);

        expect($action->isModalClosedByEscaping())->toBeFalse();
    });

    it('can set modal presentation properties via `modalIcon()`, `modalHeading()`, `modalDescription()`, and `modalWidth()`', function (): void {
        $action = Action::make('test')
            ->modalIcon(Heroicon::InformationCircle)
            ->modalHeading('Confirm Action')
            ->modalDescription('Are you sure you want to proceed?')
            ->modalWidth(Width::TwoExtraLarge);

        expect($action->getModalIcon())->toBe(Heroicon::InformationCircle);
        expect($action->getModalHeading())->toBe('Confirm Action');
        expect($action->getModalDescription())->toBe('Are you sure you want to proceed?');
        expect($action->getModalWidth())->toBe(Width::TwoExtraLarge);
    });

    it('can set and clear a modal eyebrow using `modalEyebrow()`', function (): void {
        $action = Action::make('test');

        expect($action->getModalEyebrow())->toBeNull();
        expect($action->hasModalEyebrow())->toBeFalse();

        $action->modalEyebrow(static fn (): string => 'Edit post');

        expect($action->getModalEyebrow())->toBe('Edit post');
        expect($action->hasModalEyebrow())->toBeTrue();

        $action->modalEyebrow(null);

        expect($action->getModalEyebrow())->toBeNull();
        expect($action->hasModalEyebrow())->toBeFalse();
    });

    it('opens a modal for `modalEyebrow()` unless explicitly disabled', function (): void {
        $action = Action::make('test')
            ->modalEyebrow('Edit post');

        expect($action->shouldOpenModal())->toBeTrue();

        $action->modalHidden();

        expect($action->shouldOpenModal())->toBeFalse();

        $action->modalHidden(false)->modal(false);

        expect($action->shouldOpenModal())->toBeFalse();
    });
});
describe('visibility and state', function (): void {
    it('can hide an action', function (): void {
        livewire(Actions::class)
            ->assertActionVisible('visible')
            ->assertActionHidden('hidden')
            ->assertActionExists('visible', fn (Action $action): bool => $action->isVisible())
            ->assertActionExists('hidden', fn (Action $action): bool => $action->isHidden())
            ->assertActionDoesNotExist('visible', fn (Action $action): bool => $action->isHidden())
            ->assertActionDoesNotExist('hidden', fn (Action $action): bool => $action->isVisible());
    });

    it('can disable an action', function (): void {
        livewire(Actions::class)
            ->assertActionEnabled('enabled')
            ->assertActionDisabled('disabled');
    });

    it('can state whether a page action exists', function (): void {
        livewire(Actions::class)
            ->assertActionExists('exists')
            ->assertActionDoesNotExist('doesNotExist');
    });
});

describe('rendering', function (): void {
    it('can render an optimized URL `link()` action with SPA navigation attributes', function (): void {
        FilamentView::spa();

        $html = Action::make('link')
            ->link()
            ->defaultSize(Size::Small)
            ->url('/foo')
            ->toHtml();

        expect($html)
            ->toStartWith('<a ')
            ->toContain('wire:navigate')
            ->toContain('href="/foo"');

        FilamentView::spa(false);
    });

    it('can render a link action with an array `color()` and a URL', function (): void {
        $html = Action::make('test')
            ->link()
            ->defaultSize(Size::Small)
            ->color(Color::Blue)
            ->url('/foo')
            ->toHtml();

        expect($html)
            ->toStartWith('<a ')
            ->toContain('fi-ac-link-action')
            ->toContain('fi-link')
            ->toContain('fi-color')
            ->toContain('style="--color-')
            ->toContain('href="/foo"');
    });

    it('can render a link action with an array `color()` and a click handler', function (): void {
        $html = Action::make('test')
            ->link()
            ->defaultSize(Size::Small)
            ->color(Color::Red)
            ->toHtml();

        expect($html)
            ->toStartWith('<button ')
            ->toContain('fi-ac-link-action')
            ->toContain('fi-color')
            ->toContain('style="--color-')
            ->toContain('wire:click="mountAction(')
            ->toContain('wire:loading.attr="aria-disabled"')
            ->toContain('wire:loading.class="fi-disabled"')
            ->not->toContain('wire:loading.attr="disabled"');
    });

    it('can render a link action with a string `color()` without inline styles', function (): void {
        $html = Action::make('test')
            ->link()
            ->defaultSize(Size::Small)
            ->color('primary')
            ->url('/foo')
            ->toHtml();

        expect($html)
            ->toStartWith('<a ')
            ->toContain('fi-ac-link-action')
            ->not->toContain('style=');
    });

    it('can render a grouped action with an array `color()`', function (): void {
        $html = Action::make('test')
            ->grouped()
            ->color(Color::Blue)
            ->url('/foo')
            ->toHtml();

        expect($html)
            ->toStartWith('<a ')
            ->toContain('fi-ac-grouped-action')
            ->toContain('fi-color')
            ->toContain('style="--color-');
    });

    it('renders a default action as a `<button>` with the click handler', function (): void {
        $html = Action::make('test')->toHtml();

        expect($html)
            ->toContain('<button')
            ->toContain('wire:click="mountAction(');
    });

    it('renders embedded action HTML without `HasEmbeddedView` and respects configured views', function (): void {
        $action = new class('test') extends Action
        {
            public function toEmbeddedHtml(): string
            {
                return 'embedded action';
            }
        };

        expect($action->toHtml())->toBe('embedded action');

        $action->defaultView(Action::BUTTON_VIEW);
        expect($action->getView())->toBe(Action::BUTTON_VIEW)
            ->and($action->toHtml())->not->toBe('embedded action');

        $action->view('simple-component');
        expect($action->toHtml())->toBe(view('simple-component')->render());
    });

    it('falls back to an action custom `render()` without a configured view', function (): void {
        $action = new class('test') extends Action
        {
            public function render(): View
            {
                return view('simple-component');
            }
        };

        expect($action->hasView())->toBeFalse()
            ->and($action->toHtml())->toBe(view('simple-component')->render());
    });

    it('renders a `link()` action as an `<a>` when given a `url()`', function (): void {
        $html = Action::make('test')->link()->url('/foo')->toHtml();

        expect($html)
            ->toContain('<a')
            ->toContain('href="/foo"')
            ->toContain('fi-link');
    });

    it('renders a `link()` action as a `<button>` when no URL is set', function (): void {
        $html = Action::make('test')->link()->toHtml();

        expect($html)
            ->toContain('<button')
            ->toContain('fi-link');
    });

    it('renders an `iconButton()` action with the `fi-icon-btn` class and an inline `<svg>` icon', function (): void {
        $html = Action::make('test')->iconButton()->icon('heroicon-o-pencil')->toHtml();

        expect($html)
            ->toContain('fi-icon-btn')
            ->toContain('<svg')
            ->toContain('fi-icon');
    });

    it('renders a `badge()` action with the `fi-badge` class', function (): void {
        $html = Action::make('test')->badge()->toHtml();

        expect($html)
            ->toContain('fi-badge')
            ->toContain('wire:loading.attr="aria-disabled"')
            ->toContain('wire:loading.class="fi-disabled"')
            ->not->toContain('wire:loading.attr="disabled"');
    });

    it('renders a `grouped()` action with the dropdown list-item class', function (): void {
        $html = Action::make('test')->grouped()->toHtml();

        expect($html)
            ->toContain('fi-ac-grouped-action')
            ->toContain('fi-dropdown-list-item')
            ->toContain('wire:loading.attr="aria-disabled"')
            ->toContain('wire:loading.class="fi-disabled"')
            ->not->toContain('wire:loading.attr="disabled"');
    });

    it('renders a string `color()` on a button as a `fi-color-*` class', function (): void {
        $html = Action::make('test')->color('danger')->toHtml();

        expect($html)->toContain('fi-color-danger');
    });

    it('renders a `size()` as a `fi-size-*` class', function (): void {
        $html = Action::make('test')->size(Size::Large)->toHtml();

        expect($html)->toContain('fi-size-lg');
    });

    it('renders an `icon()` on a button action as an inline `<svg>` with `fi-icon`', function (): void {
        $html = Action::make('test')->icon('heroicon-o-trash')->toHtml();

        expect($html)
            ->toContain('<svg')
            ->toContain('fi-icon');
    });

    it('renders an `outlined()` action with the `fi-outlined` modifier class', function (): void {
        $html = Action::make('test')->outlined()->toHtml();

        expect($html)->toContain('fi-outlined');
    });

    it('renders a `tooltip()` as an `x-tooltip` attribute', function (): void {
        $html = Action::make('test')->tooltip('Helpful tip')->toHtml();

        expect($html)->toContain('x-tooltip');
    });

    it('renders a `disabled()` action with `aria-disabled="true"`', function (): void {
        $html = Action::make('test')->disabled()->toHtml();

        expect($html)->toContain('aria-disabled="true"');
    });

    it('renders an `extraAttributes()` value through to the rendered element', function (): void {
        $html = Action::make('test')
            ->extraAttributes(['data-test-marker' => 'present'])
            ->toHtml();

        expect($html)->toContain('data-test-marker="present"');
    });

    it('renders a `keyBindings()` as an `x-mousetrap` directive', function (): void {
        $html = Action::make('test')->keyBindings('mod+s')->toHtml();

        expect($html)->toContain('x-mousetrap');
    });

    it('renders a `badge()` content on the action', function (): void {
        $html = Action::make('test')->badge('5')->toHtml();

        expect($html)->toContain('5');
    });

    it('renders a `label()` override', function (): void {
        $html = Action::make('test')->label('Custom Label')->toHtml();

        expect($html)->toContain('Custom Label');
    });

    it('renders `hiddenLabel()` by setting `aria-label` instead of visible text', function (): void {
        $html = Action::make('test')->label('Hidden')->hiddenLabel()->toHtml();

        expect($html)->toContain('aria-label="Hidden"');
    });

    it('renders a `url()` with `openUrlInNewTab()` as `target="_blank"`', function (): void {
        $html = Action::make('test')->url('/foo', shouldOpenInNewTab: true)->toHtml();

        expect($html)->toContain('target="_blank"');
    });

    it('renders an `iconPosition(After)` icon after the label', function (): void {
        $html = Action::make('test')
            ->icon('heroicon-o-arrow-right')
            ->iconPosition(IconPosition::After)
            ->label('Next')
            ->toHtml();

        // Heroicons render as inline SVG carrying `data-slot="icon"`.
        $iconAt = strpos($html, 'data-slot="icon"');
        $labelAt = strpos($html, 'Next');

        expect($iconAt)->toBeGreaterThan($labelAt);
    });

    it('renders the default `iconPosition(Before)` icon before the label', function (): void {
        $html = Action::make('test')
            ->icon('heroicon-o-arrow-right')
            ->label('Next')
            ->toHtml();

        $iconAt = strpos($html, 'data-slot="icon"');
        $labelAt = strpos($html, 'Next');

        expect($iconAt)->toBeLessThan($labelAt);
    });

    it('renders an array `color()` on a button action with inline custom-color styles', function (): void {
        $html = Action::make('test')->color(Color::Blue)->toHtml();

        expect($html)
            ->toContain('fi-color')
            ->toContain('--color-');
    });

    it('renders an `iconSize()` as a `fi-size-*` class on the icon', function (): void {
        $html = Action::make('test')
            ->icon('heroicon-o-trash')
            ->iconSize(IconSize::Large)
            ->toHtml();

        expect($html)->toContain('fi-size-lg');
    });

    it('serializes a scalable icon with a string enum `iconSize()`', function (): void {
        $action = Action::make('test')
            ->icon(Heroicon::Trash)
            ->iconSize('lg');

        expect($action->toArray())
            ->icon->toBe('heroicon-s-trash')
            ->iconSize->toBe(IconSize::Large);
    });

    it('renders a `requiresConfirmation()` action with the modal mount handler', function (): void {
        $html = Action::make('test')->requiresConfirmation()->toHtml();

        // Confirmation actions still bind a click handler that mounts the modal.
        expect($html)->toContain('wire:click');
    });

    it('renders an icon-only `iconButton()` with an `aria-label` for accessibility', function (): void {
        $html = Action::make('test')
            ->iconButton()
            ->icon('heroicon-o-x-mark')
            ->label('Close')
            ->toHtml();

        expect($html)->toContain('aria-label="Close"');
    });

    it('escapes HTML in a `label()` to prevent XSS', function (): void {
        $html = Action::make('test')->label('<script>alert(1)</script>')->toHtml();

        expect($html)
            ->not->toContain('<script>alert(1)</script>')
            ->toContain('&lt;script&gt;');
    });

    it('escapes HTML in a `url()` to prevent attribute-injection', function (): void {
        $html = Action::make('test')->url('/foo"><script>')->toHtml();

        expect($html)->not->toContain('"><script>');
    });

    it('renders a `link()` `Action` with an icon and a label', function (): void {
        $html = Action::make('test')
            ->link()
            ->icon('heroicon-o-arrow-right')
            ->label('Go')
            ->toHtml();

        expect($html)
            ->toContain('<svg')
            ->toContain('fi-icon')
            ->toContain('Go');
    });

    it('renders a `formId()` as a `form` attribute', function (): void {
        $html = Action::make('test')->formId('my-form')->toHtml();

        expect($html)->toContain('form="my-form"');
    });
});
describe('calling actions', function (): void {
    it('can call an action', function (): void {
        livewire(Actions::class)
            ->callAction('simple')
            ->assertDispatched('simple-called');
    });

    it('excludes parent schema partials hidden by an action', function (string $hiddenAncestor): void {
        $livewire = livewire(new class extends Filament\Tests\Fixtures\Livewire\Livewire
        {
            public string $hiddenAncestor = '';

            public function form(Schema $form): Schema
            {
                return $form
                    ->hidden(fn (): bool => $this->hiddenAncestor === 'root')
                    ->components([
                        Section::make('Ancestor')
                            ->key('ancestor')
                            ->hidden(fn (): bool => $this->hiddenAncestor === 'component')
                            ->schema(Schema::make()
                                ->hidden(fn (): bool => $this->hiddenAncestor === 'schema')
                                ->components([
                                    Section::make('Target')
                                        ->key('target')
                                        ->schema(Schema::make()->partiallyRender()->components([
                                            Html::make('action-schema-marker'),
                                            Action::make('changeVisibility')
                                                ->action(function (array $arguments): void {
                                                    $this->hiddenAncestor = $arguments['ancestor'];
                                                }),
                                        ])),
                                ])),
                    ])
                    ->statePath('data');
            }
        })
            ->assertSee('action-schema-marker')
            ->callAction(TestAction::make('changeVisibility')->schemaComponent('ancestor.target', 'form'), arguments: ['ancestor' => $hiddenAncestor])
            ->assertSet('hiddenAncestor', $hiddenAncestor);

        $partials = $livewire->effects['partials'];

        if ($hiddenAncestor === '') {
            expect($partials['schema.form.ancestor.target'])->toContain('action-schema-marker');
        } else {
            expect($partials)->not->toHaveKey('schema.form.ancestor.target')
                ->and(implode('', $partials))->not->toContain('action-schema-marker');
        }

        expect($livewire->effects)->not->toHaveKey('html');
    })->with(['visible' => '', 'hidden root' => 'root', 'hidden component' => 'component', 'hidden schema' => 'schema']);

    it('can call an action with data', function (): void {
        livewire(Actions::class)
            ->callAction('data', data: [
                'payload' => $payload = Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->assertDispatched('data-called', data: [
                'payload' => $payload,
            ]);
    });

    it('does not pass state from `disabledSchema()` to an action', function (): void {
        livewire(Actions::class)
            ->callAction('disabledSchema', data: [
                'payload' => Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->assertDispatched('disabled-schema-called', data: []);
    });

    it('can call an action with arguments', function (): void {
        livewire(Actions::class)
            ->callAction('arguments', arguments: [
                'payload' => $payload = Str::random(),
            ])
            ->assertDispatched('arguments-called', arguments: [
                'payload' => $payload,
            ]);
    });

    it('finalizes the database transaction exactly once when a `databaseTransaction()` action is cancelled', function (): void {
        $levelBeforeOuterTransaction = DB::transactionLevel();

        // Simulate the action running inside a surrounding transaction.
        DB::beginTransaction();

        livewire(Actions::class)
            ->callAction('cancelWithDatabaseTransaction');

        // The cancelled inner action must NOT pop the outer transaction. With the
        // double-commit bug, the stray second commit drops the level back to where
        // it was before we opened the outer transaction.
        expect(DB::transactionLevel())->toBe($levelBeforeOuterTransaction + 1);

        DB::rollBack();
    });

    it('can call an action and halt', function (): void {
        livewire(Actions::class)
            ->callAction('halt')
            ->assertDispatched('halt-called')
            ->assertActionHalted('halt');
    });

    it('can call an action that replaces itself with another action', function (): void {
        livewire(Actions::class)
            ->callAction('replaces-action')
            ->assertActionMounted('replaced-action')
            ->callMountedAction()
            ->assertDispatched('replaced-action-called');
    });

    it('can mount an action that replaces itself and then call the replaced action', function (): void {
        livewire(Actions::class)
            ->mountAction('replaces-action')
            ->assertActionMounted('replaced-action')
            ->callMountedAction()
            ->assertDispatched('replaced-action-called');
    });
});
describe('arguments', function (): void {
    it('can mount an action with arguments', function (): void {
        livewire(Actions::class)
            ->mountAction('arguments', arguments: [
                'payload' => $payload = Str::random(),
            ])
            ->callMountedAction()
            ->assertDispatched('arguments-called', arguments: [
                'payload' => $payload,
            ]);
    });

    it('can mount an action record with arguments', function (): void {
        livewire(Actions::class)
            ->mountAction([
                TestAction::make('record-arguments')->arguments(['key' => 123]),
            ])
            ->callMountedAction()
            ->assertDispatched('record-arguments-called', arguments: [
                'key' => 123,
            ]);
    });

    it('preserves predefined arguments after calling an action with a modal', function (): void {
        livewire(Actions::class)
            ->assertActionHasLabel('predefined-arguments', 'Action for bar')
            ->callAction('predefined-arguments')
            ->assertDispatched('predefined-arguments-called', arguments: [
                'foo' => 'bar',
                'baz' => 'qux',
            ])
            ->assertActionHasLabel('predefined-arguments', 'Action for bar')
            ->callAction('predefined-arguments')
            ->assertDispatched('predefined-arguments-called', arguments: [
                'foo' => 'bar',
                'baz' => 'qux',
            ]);
    });

    it('restores original arguments after calling an action with call-time arguments', function (): void {
        livewire(Actions::class)
            ->assertActionHasLabel('predefined-arguments', 'Action for bar')
            ->mountAction('predefined-arguments')
            ->callMountedAction([
                'foo' => 'overridden',
                'extra' => 'call-time-value',
            ])
            ->assertDispatched('predefined-arguments-called', arguments: [
                'foo' => 'overridden',
                'baz' => 'qux',
                'extra' => 'call-time-value',
            ])
            ->assertActionHasLabel('predefined-arguments', 'Action for bar')
            ->callAction('predefined-arguments')
            ->assertDispatched('predefined-arguments-called', arguments: [
                'foo' => 'bar',
                'baz' => 'qux',
            ]);
    });

    it('can assert an action exists with arguments that are used to resolve a record for a schema', function (): void {
        $postId = Post::factory()->create()->getKey();

        livewire(Actions::class)
            ->assertActionExists('arguments-with-record-and-schema', arguments: [
                'post_id' => $postId,
            ])
            ->assertActionVisible('arguments-with-record-and-schema', arguments: [
                'post_id' => $postId,
            ]);
    });
});
describe('authorization', function (): void {
    it('is visible by default when no `authorize()` is configured', function (): void {
        $action = Action::make('test');

        expect($action->isAuthorizedOrNotHiddenWhenUnauthorized())->toBeTrue();
        expect($action->isVisible())->toBeTrue();
    });

    it('is hidden when `authorize()` returns `false` and no auth feedback method is set', function (): void {
        $action = Action::make('test')
            ->authorize(fn (): bool => false);

        expect($action->isAuthorizedOrNotHiddenWhenUnauthorized())->toBeFalse();
        expect($action->isVisible())->toBeFalse();
    });

    it('accepts an `authorize()` closure returning a `Response`', function (): void {
        $action = Action::make('test')
            ->authorize(fn (): Response => Response::deny('Nope.'));

        expect($action->getAuthorizationResponse()->message())->toBe('Nope.');
    });

    it('checks direct enum abilities through Gate in `authorize()`', function (UnitEnum $ability, string $expectedAbility, bool $isAllowed): void {
        $record = new Post;
        $response = $isAllowed ? Response::allow('Allowed by Gate') : Response::denyWithStatus(404, 'Denied by Gate');
        $wasAbilityChecked = false;

        Gate::define($expectedAbility, static function (User $user, Post $argumentRecord, string $context) use ($record, $response, &$wasAbilityChecked): Response {
            $wasAbilityChecked = true;

            expect($argumentRecord)->toBe($record)
                ->and($context)->toBe('context');

            return $response;
        });

        $action = Action::make('test')->record($record);

        expect($action->authorize(abilities: $ability, arguments: ['context']))->toBe($action)
            ->and($action->isAuthorized())->toBe($isAllowed)
            ->and($wasAbilityChecked)->toBeTrue();

        $wasAbilityChecked = false;

        expect($action->getAuthorizationResponse()->allowed())->toBe($isAllowed)
            ->and($wasAbilityChecked)->toBeTrue();

        if (! $isAllowed) {
            expect($action->getAuthorizationResponse())->toBe($response);
        }
    })->with([
        'unit enum' => [fn (): ActionUnitAbility => ActionUnitAbility::publish, 'publish'],
        'string-backed enum' => [StringBackedEnum::One, 'one'],
        'integer-backed enum' => [IntegerBackedEnum::One, '1'],
        'zero-backed enum' => [IntegerBackedEnum::Zero, '0'],
    ])->with([true, false]);

    it('can chain `authorizationMessage()` to set a fallback message', function (): void {
        $action = Action::make('test')
            ->authorizationMessage('Custom fallback.');

        expect($action->getAuthorizationMessage())->toBe('Custom fallback.');
    });

    describe('with `authorizationNotification()`', function (): void {
        it('shows the action when the user is allowed', function (): void {
            $action = Action::make('test')
                ->authorize(fn (): Response => Response::allow())
                ->authorizationNotification();

            expect($action->isAuthorizedOrNotHiddenWhenUnauthorized())->toBeTrue();
            expect($action->isVisible())->toBeTrue();
        });

        it('shows the action when denied with a message', function (): void {
            $action = Action::make('test')
                ->authorize(fn (): Response => Response::deny('You cannot do that.'))
                ->authorizationNotification();

            expect($action->isAuthorizedOrNotHiddenWhenUnauthorized())->toBeTrue();
            expect($action->isVisible())->toBeTrue();
            expect($action->hasAuthorizationNotification())->toBeTrue();
            expect($action->getAuthorizationResponseWithMessage()->message())->toBe('You cannot do that.');
        });

        it('hides the action when denied with `Response::deny()` and no message', function (): void {
            $action = Action::make('test')
                ->authorize(fn (): Response => Response::deny())
                ->authorizationNotification();

            expect($action->isAuthorizedOrNotHiddenWhenUnauthorized())->toBeFalse();
            expect($action->isVisible())->toBeFalse();
        });

        it('hides the action when the policy returns bare `false`', function (): void {
            $action = Action::make('test')
                ->authorize(fn (): bool => false)
                ->authorizationNotification();

            expect($action->isAuthorizedOrNotHiddenWhenUnauthorized())->toBeFalse();
            expect($action->isVisible())->toBeFalse();
        });

        it('shows the action when `authorizationMessage()` is set even if the policy returns bare `false`', function (): void {
            $action = Action::make('test')
                ->authorize(fn (): bool => false)
                ->authorizationMessage('Explicit message.')
                ->authorizationNotification();

            expect($action->isAuthorizedOrNotHiddenWhenUnauthorized())->toBeTrue();
            expect($action->isVisible())->toBeTrue();
            expect($action->getAuthorizationResponseWithMessage()->message())->toBe('Explicit message.');
        });

        it('is a no-op when `condition: false` is passed', function (): void {
            $action = Action::make('test')
                ->authorize(fn (): bool => false)
                ->authorizationNotification(false);

            expect($action->hasAuthorizationNotification())->toBeFalse();
            expect($action->isAuthorizedOrNotHiddenWhenUnauthorized())->toBeFalse();
            expect($action->isVisible())->toBeFalse();
        });

        it('stays hidden when `visible(false)` is also set', function (): void {
            $action = Action::make('test')
                ->authorize(fn (): Response => Response::deny('Has a message.'))
                ->authorizationNotification()
                ->visible(false);

            expect($action->isVisible())->toBeFalse();
        });
    });

    describe('with `authorizationTooltip()`', function (): void {
        it('shows the action when the user is allowed', function (): void {
            $action = Action::make('test')
                ->authorize(fn (): Response => Response::allow())
                ->authorizationTooltip();

            expect($action->isAuthorizedOrNotHiddenWhenUnauthorized())->toBeTrue();
            expect($action->isVisible())->toBeTrue();
        });

        it('shows the action with the deny message as a tooltip when denied with a message', function (): void {
            $action = Action::make('test')
                ->authorize(fn (): Response => Response::deny('You cannot do that.'))
                ->authorizationTooltip();

            expect($action->isAuthorizedOrNotHiddenWhenUnauthorized())->toBeTrue();
            expect($action->isVisible())->toBeTrue();
            expect($action->hasAuthorizationTooltip())->toBeTrue();
            expect($action->getTooltip())->toBe('You cannot do that.');
        });

        it('hides the action when denied with `Response::deny()` and no message', function (): void {
            $action = Action::make('test')
                ->authorize(fn (): Response => Response::deny())
                ->authorizationTooltip();

            expect($action->isAuthorizedOrNotHiddenWhenUnauthorized())->toBeFalse();
            expect($action->isVisible())->toBeFalse();
        });

        it('hides the action when the policy returns bare `false`', function (): void {
            $action = Action::make('test')
                ->authorize(fn (): bool => false)
                ->authorizationTooltip();

            expect($action->isAuthorizedOrNotHiddenWhenUnauthorized())->toBeFalse();
            expect($action->isVisible())->toBeFalse();
        });

        it('shows the action when `authorizationMessage()` is set even if the policy returns bare `false`', function (): void {
            $action = Action::make('test')
                ->authorize(fn (): bool => false)
                ->authorizationMessage('Explicit message.')
                ->authorizationTooltip();

            expect($action->isAuthorizedOrNotHiddenWhenUnauthorized())->toBeTrue();
            expect($action->isVisible())->toBeTrue();
            expect($action->getTooltip())->toBe('Explicit message.');
        });

        it('is a no-op when `condition: false` is passed', function (): void {
            $action = Action::make('test')
                ->authorize(fn (): bool => false)
                ->authorizationTooltip(false);

            expect($action->hasAuthorizationTooltip())->toBeFalse();
            expect($action->isAuthorizedOrNotHiddenWhenUnauthorized())->toBeFalse();
            expect($action->isVisible())->toBeFalse();
        });

        it('stays hidden when `visible(false)` is also set', function (): void {
            $action = Action::make('test')
                ->authorize(fn (): Response => Response::deny('Has a message.'))
                ->authorizationTooltip()
                ->visible(false);

            expect($action->isVisible())->toBeFalse();
        });
    });

    describe('feedback-only URLs', function (): void {
        it('does not evaluate or serialize a denied feedback URL', function (string $feedback): void {
            $wasUrlEvaluated = false;
            $action = Action::make('download')
                ->authorize(static fn (): Response => Response::deny('Private download denied.'))
                ->{$feedback}()
                ->url(static function () use (&$wasUrlEvaluated): string {
                    $wasUrlEvaluated = true;

                    return '/private/download?signature=configured-secret';
                });

            expect($action->getUrl())->toBeNull()
                ->and($action->toArray()['url'])->toBeNull()
                ->and($wasUrlEvaluated)->toBeFalse();
        })->with(['authorizationNotification', 'authorizationTooltip']);

        it('honors authorization feedback when rendering URL actions', function (string $feedback, string $view, bool $shouldPostToUrl, bool $isAllowed): void {
            $url = '/private/download?signature=configured-secret';
            $action = Action::make('download')
                ->{$view}()
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->authorize(static fn (): Response => $isAllowed ? Response::allow() : Response::deny('Private download denied.'))
                ->{$feedback}()
                ->url($url, shouldOpenInNewTab: true)
                ->postToUrl($shouldPostToUrl);

            $html = $action->toHtml();

            if ($isAllowed) {
                expect($html)
                    ->toContain($shouldPostToUrl ? '<form' : '<a')
                    ->toContain(($shouldPostToUrl ? 'action' : 'href') . '="' . $url . '"')
                    ->not->toContain('wire:click=');

                if (! $shouldPostToUrl) {
                    expect($html)->toContain('target="_blank"');
                }

                expect($action->getUrl())->toBe($url)
                    ->and($action->toArray()['url'])->toBe($url);

                return;
            }

            expect($html)
                ->not->toContain($url)
                ->not->toContain('<form')
                ->not->toContain('href=')
                ->toContain('<button');

            expect($action->getUrl())->toBeNull()
                ->and($action->toArray()['url'])->toBeNull()
                ->and($action->isVisible())->toBeTrue();

            if ($feedback === 'authorizationNotification') {
                expect($html)->toContain('wire:click="mountAction(')
                    ->and($action->isDisabled())->toBeFalse();
            } else {
                expect($html)->not->toContain('wire:click=')
                    ->and($action->isDisabled())->toBeTrue()
                    ->and($action->getTooltip())->toBe('Private download denied.');
            }
        })->with(['authorizationNotification', 'authorizationTooltip'])
            ->with(['button', 'link', 'iconButton', 'badge', 'grouped'])
            ->with([false, true])
            ->with([false, true]);

        it('honors default authorization and URLs for feedback actions', function (string $feedback, bool $isAllowed, bool $shouldPostToUrl): void {
            $component = app(AuthorizationFeedbackUrlActions::class);
            $component->isAllowed = $isAllowed;
            $component->shouldPostToUrl = $shouldPostToUrl;

            $action = $component->downloadAction()->livewire($component)
                ->authorizationNotification(false)
                ->{$feedback}();

            expect($action->getUrl())->toBe($isAllowed ? '/private/download?signature=default-secret' : null)
                ->and($action->toArray()['url'])->toBe($isAllowed ? '/private/download?signature=default-secret' : null);

            if ($isAllowed) {
                expect($action->toHtml())->toContain(($shouldPostToUrl ? 'action' : 'href') . '="/private/download?signature=default-secret"');
            } else {
                expect($action->toHtml())->not->toContain('default-secret')->not->toContain('<form');
            }
        })->with(['authorizationNotification', 'authorizationTooltip'])->with([false, true])->with([false, true]);

        it('delivers the denial notification through the URL action mount handler', function (bool $shouldPostToUrl): void {
            livewire(AuthorizationFeedbackUrlActions::class, ['shouldPostToUrl' => $shouldPostToUrl])
                ->mountAction('download')
                ->assertActionNotMounted()
                ->assertNotified('Private download denied.');
        })->with([false, true]);
    });
});
describe('authorization enforcement', function (): void {
    // These tests prove that INVOKING a hidden, disabled, or unauthorized action is a
    // no-op, not merely that it renders as such. `mountAction()` and `callMountedAction()`
    // in `InteractsWithActions` early-return when `$action->isDisabled()`, which is `true`
    // for `hidden()`, `visible(false)`, `disabled()`, and `authorize(false)` actions.

    it('does not invoke a `hidden()` action when it is mounted and called', function (): void {
        livewire(Actions::class)
            ->mountAction('enforcementHidden')
            ->assertActionNotMounted()
            ->callMountedAction()
            ->assertNotDispatched('enforcement-hidden-called');
    });

    it('does not invoke a `visible(false)` action when it is mounted and called', function (): void {
        livewire(Actions::class)
            ->mountAction('enforcementInvisible')
            ->assertActionNotMounted()
            ->callMountedAction()
            ->assertNotDispatched('enforcement-invisible-called');
    });

    it('does not invoke a `disabled()` action when it is called via `callAction()`', function (): void {
        livewire(Actions::class)
            ->callAction('enforcementDisabled')
            ->assertActionNotMounted()
            ->assertNotDispatched('enforcement-disabled-called');
    });

    it('does not invoke a `disabled()` action when it is mounted and called', function (): void {
        livewire(Actions::class)
            ->mountAction('enforcementDisabled')
            ->assertActionNotMounted()
            ->callMountedAction()
            ->assertNotDispatched('enforcement-disabled-called');
    });

    it('does not invoke an `authorize(false)` action when it is mounted and called', function (): void {
        livewire(Actions::class)
            ->mountAction('enforcementUnauthorized')
            ->assertActionNotMounted()
            ->callMountedAction()
            ->assertNotDispatched('enforcement-unauthorized-called');
    });

    it('does invoke an `authorize(true)` action when it is called via `callAction()`', function (): void {
        // Positive control: proves the negative assertions above are not vacuous. An
        // authorized action is not disabled, so invoking it runs its `action()` closure.
        livewire(Actions::class)
            ->callAction('enforcementAuthorized')
            ->assertDispatched('enforcement-authorized-called');
    });
});

describe('actions defined by methods', function (): void {
    it('mounts an action from a method by the name of the action', function (): void {
        $post = Post::factory()->create(['rating' => 1]);

        livewire(MethodNamedActions::class, ['postId' => $post->getKey()])
            ->mountAction('edit')
            ->assertActionMounted('edit')
            ->set('mountedActions.0.data.title', 'Edited')
            ->set('mountedActions.0.data.rating', 5)
            ->callMountedAction()
            ->assertHasNoErrors();

        expect($post->refresh())
            ->title->toBe('Edited')
            ->rating->toBe(1);
    });

    it('does not mount an action by the name of the method that returns it', function (string $name): void {
        $post = Post::factory()->create(['rating' => 1]);

        livewire(MethodNamedActions::class, ['postId' => $post->getKey()])
            ->call('mountAction', $name)
            ->assertSet('mountedActions', [])
            ->set('mountedActions.0', ['name' => $name, 'arguments' => [], 'context' => []])
            ->set('mountedActions.0.data.rating', 5)
            ->call('callMountedAction')
            ->assertNotDispatched('delete-called');

        expect($post->refresh())
            ->trashed()->toBeFalse()
            ->rating->toBe(1);
    })->with(['getDeleteAction', 'getDelete', 'GETDELETEACTION', 'editAction', 'EDIT', 'Edit', 'cacheAction', 'resolveActionFromMethod', 'getMountedAction', 'getMounted']);

    it('does not replace a registered action with the action returned by another method', function (): void {
        $post = Post::factory()->create();

        livewire(MethodNamedActions::class, ['postId' => $post->getKey()])
            ->update(calls: [
                ['method' => 'mountAction', 'params' => ['getDeleteAction'], 'path' => ''],
                ['method' => 'mountAction', 'params' => ['delete'], 'path' => ''],
                ['method' => 'callMountedAction', 'params' => [], 'path' => ''],
            ])
            ->assertNotDispatched('delete-called');

        expect($post->refresh()->trashed())->toBeFalse();
    });

    it('can read an action by the name of its method while another action is mounted', function (): void {
        livewire(MethodNamedActions::class, ['postId' => Post::factory()->create()->getKey()])
            ->mountAction('readsEditAction')
            ->assertActionMounted('readsEditAction')
            ->call('callMountedAction')
            ->assertDispatched('reads-edit-action-called');
    });

    it('can still render an action by the name of its method', function (): void {
        $component = livewire(MethodNamedActions::class, ['postId' => Post::factory()->create()->getKey()])->instance();

        expect($component->editAction)
            ->toBeInstanceOf(Action::class)
            ->getName()->toBe('edit');
    });

    it('can render an action from a method that returns an action with another name, without mounting it', function (): void {
        $livewire = livewire(MethodNamedActions::class, ['postId' => Post::factory()->create()->getKey()]);
        $component = $livewire->instance();

        expect($component->docsLinkAction)
            ->toBeInstanceOf(Action::class)
            ->getName()->toBe('docs')
            ->getUrl()->toBe('https://filamentphp.com/docs');

        expect($component->docsLink)->getName()->toBe('docs');

        expect($component->getAction('docs'))->toBeNull();
        expect($component->getAction('docsLink'))->toBeNull();
        expect($component->getAction('docsLinkAction'))->toBeNull();

        $livewire
            ->call('mountAction', 'docsLinkAction')
            ->assertSet('mountedActions', []);
    });
});

describe('mounted action restoration', function (): void {
    it('rechecks every mounted parent using final Livewire state before running a child', function (string $restriction, bool $isTableAction): void {
        $post = Post::factory()->create();
        $component = livewire($isTableAction ? RestoredParentTableActions::class : RestoredActions::class);
        $parent = TestAction::make('restricted')->arguments(['preserved' => 'mounted']);

        if ($isTableAction) {
            $parent->table($post);
        }

        $component->mountAction($parent)
            ->mountAction('registered')
            ->assertCount('mountedActions', 2)
            ->update(
                updates: ['restriction' => $restriction, 'mountedActions.0.data.value' => 'edited parent value'],
                calls: [['method' => 'callMountedAction', 'params' => [], 'path' => '']],
            )
            ->assertHasNoErrors()
            ->assertSet('mountCount', 1)
            ->assertSet('fillCount', 1);

        foreach (['child-before', 'child-called', 'child-after'] as $event) {
            ($restriction === '') ? $component->assertDispatched($event) : $component->assertNotDispatched($event);
        }

        if ($restriction === '') {
            $component->assertCount('mountedActions', 1)
                ->assertSet('mountedActions.0.arguments', ['preserved' => 'mounted'])
                ->assertSet('mountedActions.0.data.value', 'edited parent value');
        } else {
            $component->assertSet('mountedActions', []);

            expect($component->instance()->getSchema('mountedActionSchema0'))->toBeNull()
                ->and($component->instance()->getSchema('mountedActionSchema1'))->toBeNull();
        }
    })->with(['unauthorized', 'hidden', 'invisible', 'disabled', 'notification', 'tooltip', ''])->with([false, true]);

    it('checks current parent arguments and raw modal state without refilling it', function (string $source, bool $isAllowed): void {
        $component = livewire(RestoredActions::class, ['restriction' => 'injected'])
            ->mountAction(TestAction::make('restricted')->arguments(['preserved' => 'mounted']))
            ->fillForm(['value' => 'initial'])
            ->mountAction('registered')
            ->update(
                updates: ['mountedActions.0.data.value' => (($source === 'data') && (! $isAllowed)) ? 'denied' : 'edited'],
                calls: [
                    ...(($source === 'arguments') ? [['method' => 'updateParentArguments', 'params' => [['deny' => ! $isAllowed]], 'path' => '']] : []),
                    ['method' => 'callMountedAction', 'params' => [], 'path' => ''],
                ],
            )
            ->assertHasNoErrors()
            ->assertSet('mountCount', 1)
            ->assertSet('fillCount', 1);

        $isAllowed ? $component->assertDispatched('child-called') : $component->assertNotDispatched('child-called');
    })->with(['arguments', 'data'])->with([false, true]);

    it('rechecks containing schema components before submitting a mounted action', function (string $restriction, bool $isAllowed): void {
        $component = livewire(RestoredActions::class)
            ->mountAction('restricted')
            ->mountAction(TestAction::make('schemaChild')->schemaComponent('value')->arguments(['preserved' => 'mounted']))
            ->assertCount('mountedActions', 2)
            ->update(
                updates: ['restriction' => $isAllowed ? '' : $restriction],
                calls: [['method' => 'callMountedAction', 'params' => [], 'path' => '']],
            )->assertHasNoErrors();

        foreach (['child-before', 'child-called', 'child-after'] as $event) {
            $isAllowed ? $component->assertDispatched($event) : $component->assertNotDispatched($event);
        }
    })->with(['container', 'ancestorContainer'])->with([false, true]);

    it('rejects unavailable restored actions without rendering modals or retaining schemas', function (string $restriction, bool $isNested): void {
        $stack = [['name' => 'restricted', 'arguments' => [], 'context' => []]];

        if ($isNested) {
            $stack[] = ['name' => 'registered', 'arguments' => [], 'context' => []];
        }

        $component = livewire(RestoredActions::class, ['restriction' => $restriction])
            ->set('mountedActions', $stack)
            ->call('$refresh')
            ->assertDontSee('Restricted modal contents')
            ->call('callMountedAction')
            ->assertNotDispatched('child-called');

        expect($component->instance()->getMountedActions())->toBe([])
            ->and($component->instance()->getSchema('mountedActionSchema0'))->toBeNull()
            ->and($component->instance()->getSchema('mountedActionSchema1'))->toBeNull();
    })->with(['hidden', 'invisible', 'disabled', 'unauthorized', 'notification', 'tooltip'])->with([false, true]);

    it('rejects unavailable restored actions left on the stack by a failed mount', function (string $restriction, string $name): void {
        $livewire = livewire(RestoredActions::class, ['restriction' => $restriction])->instance();

        // Server code can mount an action without going through a Livewire call, which would recheck the stack first.
        $livewire->mountedActions = [['name' => 'restricted', 'arguments' => [], 'context' => []]];
        $livewire->mountAction($name);

        expect($livewire->getMountedActions())->toBe([])
            ->and($livewire->getSchema('mountedActionSchema0'))->toBeNull()
            ->and($livewire->getSchema('mountedActionSchema1'))->toBeNull();
    })->with(['hidden', 'invisible', 'disabled', 'unauthorized', 'notification', 'tooltip'])->with(['missing', 'registered']);

    it("sends the authorization notification before validating the action's `Form` component", function (): void {
        livewire(RestoredFormComponentActions::class)
            ->call('mountAction', 'secret', [], ['schemaComponent' => 'form.details'])
            ->assertNotified('Access revoked')
            ->assertSet('mountedActions', [])
            ->assertHasNoErrors();
    });

    it('rejects restored stacks that are not lists', function (array $keys): void {
        livewire(RestoredActions::class)
            ->set('mountedActions', [
                $keys[0] => ['name' => 'restricted', 'arguments' => [], 'context' => []],
                $keys[1] => ['name' => 'registered', 'arguments' => [], 'context' => []],
            ])
            ->call('callMountedAction')
            ->assertNotDispatched('child-called')
            ->assertSet('mountedActions', []);
    })->with([
        'negative key' => [[-1, 0]],
        'offset keys' => [[1, 2]],
        'reordered keys' => [[1, 0]],
    ]);

    it('unmounts actions that a request makes unavailable before their modals or schemas are used', function (string $restriction, string $request): void {
        $component = livewire(RestoredActions::class)
            ->mountAction('restricted')
            ->mountAction('registered');

        match ($request) {
            'property update' => $component->set('restriction', $restriction),
            'property update with a schema method call' => $component
                ->update(
                    updates: ['restriction' => $restriction],
                    calls: [['method' => 'callSchemaComponentMethod', 'params' => ['mountedActionSchema0.choice', 'getOptionsForJs'], 'path' => '']],
                ),
            'renderless call' => $component->call('restrictWithoutRendering', $restriction),
            'call that forces a full render' => $component->call('restrictAndForceRender', $restriction),
        };

        $component
            ->assertSet('mountedActions', [])
            ->assertDispatched('sync-action-modals', newActionNestingIndex: null);

        expect(json_encode($component->effects))
            ->not->toContain('Restricted modal contents')
            ->not->toContain('Restricted option');
    })->with(['hidden', 'invisible', 'disabled', 'unauthorized', 'notification', 'tooltip'])->with(['property update', 'property update with a schema method call', 'renderless call', 'call that forces a full render']);

    it('unmounts a mounted action when a request hides its containing schema component', function (string $restriction): void {
        livewire(RestoredActions::class)
            ->mountAction('restricted')
            ->mountAction(TestAction::make('schemaChild')->schemaComponent('value'))
            ->assertCount('mountedActions', 2)
            ->set('restriction', $restriction)
            ->assertSet('mountedActions', []);
    })->with(['container', 'ancestorContainer']);

    it('does not run modal field update hooks after a request makes the action unavailable', function (array $updates): void {
        livewire(RestoredActions::class)
            ->mountAction('restricted')
            ->update(updates: $updates)
            ->assertNotDispatched('value-updated')
            ->assertSet('mountedActions', []);
    })->with([
        'restricted before the field update' => [['restriction' => 'unauthorized', 'mountedActions.0.data.value' => 'changed']],
        'restricted after the field update' => [['mountedActions.0.data.value' => 'changed', 'restriction' => 'unauthorized']],
        "restricted by another property's update hook between field updates" => [['mountedActions.0.data.note' => 'changed', 'nextRestriction' => 'unauthorized', 'mountedActions.0.data.value' => 'changed']],
        "restricted by an earlier field's update hook" => [['mountedActions.0.data.choice' => 'unauthorized', 'mountedActions.0.data.value' => 'changed']],
    ]);

    it("does not run modal field update hooks after the component's own update hook makes the action unavailable", function (string $component): void {
        livewire($component)
            ->mountAction('restricted')
            ->update(updates: [
                'mountedActions.0.data.note' => 'unauthorized',
                'mountedActions.0.data.value' => 'changed',
            ])
            ->assertNotDispatched('value-updated')
            ->assertSet('mountedActions', []);
    })->with([
        '`updated()`' => RestoredActionsWithUpdatedHook::class,
        '`updatedMountedActions()`' => RestoredActionsWithUpdatedMountedActionsHook::class,
        '`updatedMountedActions0DataNote()`' => RestoredActionsWithUpdatedModalFieldHook::class,
    ]);

    it("does not run modal field update hooks after the component's `updated()` hook makes the action unavailable between modal field updates", function (): void {
        livewire(RestoredActionsWithUpdatedHook::class)
            ->mountAction('restricted')
            ->update(updates: [
                'mountedActions.0.data.items' => ['first'],
                'mountedActions.0.data.note' => 'unauthorized',
                'mountedActions.0.data.value' => 'changed',
            ])
            ->assertNotDispatched('value-updated')
            ->assertSet('mountedActions', []);
    });

    it("checks the mounted actions once for all of a request's modal field updates", function (): void {
        $component = livewire(RestoredActions::class)->mountAction('restricted');

        $countAuthorizationChecks = fn (array $data): int => $component
            ->update(updates: [
                'authorizationCount' => 0,
                ...collect($data)->mapWithKeys(fn (mixed $value, string $field): array => ["mountedActions.0.data.{$field}" => $value])->all(),
            ])
            ->get('authorizationCount');

        expect($countAuthorizationChecks(['items' => ['one']]))
            ->toBe($countAuthorizationChecks(['items' => ['two'], 'note' => 'changed']));
    });

    it('does not run a parent action when a request makes its mounted child unavailable before calling it', function (): void {
        livewire(RestoredActions::class)
            ->mountAction('restricted')
            ->mountAction('registered')
            ->update(
                updates: ['restriction' => 'injected'],
                calls: [['method' => 'callMountedAction', 'params' => [], 'path' => '']],
            )
            ->assertNotDispatched('restricted-called')
            ->assertNotDispatched('child-called')
            ->assertSet('mountedActions', []);
    });

    it('validates an action written to the stack by the client with its own schema', function (): void {
        livewire(ReplacedMountedActions::class)
            ->mountAction('create')
            ->update(
                updates: [
                    'mountedActions.0' => ['name' => 'edit', 'arguments' => [], 'context' => [], 'data' => ['title' => 'Edited']],
                    'mountedActions.1' => ['name' => 'cancel', 'arguments' => [], 'context' => []],
                ],
                calls: [
                    ['method' => 'unmountAction', 'params' => [false], 'path' => ''],
                    ['method' => 'callMountedAction', 'params' => [], 'path' => ''],
                ],
            )
            ->assertHasErrors(['mountedActions.0.data.code' => 'required'])
            ->assertNotDispatched('edit-called');
    });

    it('rejects partially resolvable stacks and forgets earlier schemas', function (array $stack): void {
        $component = livewire(RestoredActions::class)
            ->set('mountedActions', array_map(static fn (string $name): array => [
                'name' => $name, 'arguments' => [], 'context' => [],
            ], $stack))
            ->call('$refresh')
            ->assertDontSee('Restricted modal contents');

        expect($component->instance()->getMountedActions())->toBe([])
            ->and($component->instance()->getSchema('mountedActionSchema0'))->toBeNull()
            ->and($component->instance()->getSchema('mountedActionSchema1'))->toBeNull();
    })->with([
        'missing child' => [['restricted', 'missing']],
        'missing root' => [['missing', 'restricted']],
    ]);

    it('rechecks parent access before mounting children', function (string $child): void {
        $component = livewire(RestoredActions::class)->mountAction('restricted');

        $component->set('restriction', 'notification')
            ->call('mountAction', $child, [], $child === 'schemaChild' ? ['schemaComponent' => 'mountedActionSchema0.value'] : [])
            ->call('callMountedAction')
            ->assertNotDispatched('child-called');

        expect($component->instance()->getSchema('mountedActionSchema0'))->toBeNull();
    })->with(['footer', 'registered', 'schemaChild']);

    it('revokes an existing stack without exposing its schemas or rerunning fill hooks', function (): void {
        $component = livewire(RestoredActions::class)
            ->mountAction('restricted')
            ->mountAction('registered')
            ->assertSet('fillCount', 1);

        $component->set('restriction', 'notification')
            ->call('callSchemaComponentMethod', 'mountedActionSchema0.items', 'add')
            ->call('callMountedAction')
            ->assertSet('fillCount', 1)
            ->assertSet('mountedActions', [])
            ->assertNotDispatched('child-called');

        expect($component->instance()->getSchema('mountedActionSchema0'))->toBeNull()
            ->and($component->instance()->getSchema('mountedActionSchema1'))->toBeNull();
    });

    it('restores authorized actions with editable data without rerunning mount or fill hooks', function (): void {
        livewire(RestoredActions::class)
            ->mountAction('restricted')
            ->assertSet('fillCount', 1)
            ->fillForm(['value' => 'changed'])
            ->call('$refresh')
            ->assertSet('fillCount', 1)
            ->assertSet('mountCount', 1)
            ->assertSchemaStateSet(['value' => 'changed'])
            ->mountAction('registered')
            ->call('callMountedAction')
            ->assertDispatched('child-called')
            ->assertSet('mountedActions.0.data.value', 'changed');
    });

    it('preserves authorization notifications on a fresh mount', function (): void {
        livewire(RestoredActions::class, ['restriction' => 'notification'])
            ->mountAction('restricted')
            ->assertActionNotMounted()
            ->assertNotified('Access revoked');
    });

    it('supports mounted action utility injection while checking availability', function (bool $isNested): void {
        $component = livewire(RestoredActions::class, ['restriction' => 'injected'])
            ->mountAction('restricted')
            ->fillForm(['value' => 'edited parent value']);

        if ($isNested) {
            $component->mountAction('registered');
        }

        $component->call('$refresh')->assertSet('mountCount', 1);

        expect($component->instance()->getMountedActions())->toHaveCount($isNested ? 2 : 1);
    })->with([false, true]);

    it('does not restore a stack of mounted actions deeper than the limit', function (int $depth, bool $isRestored): void {
        // Every action has a default `submit` modal action, so a stack of any depth can be sent.
        $component = livewire(RestoredActions::class)
            ->set('mountedActions', [
                ['name' => 'restricted', 'arguments' => [], 'context' => []],
                ...array_fill(0, $depth - 1, ['name' => 'submit', 'arguments' => [], 'context' => []]),
            ]);

        if ($isRestored) {
            expect($component->instance()->getMountedActions())->toHaveCount($depth);

            return;
        }

        expect($component->instance()->getMountedActions())->toBe([])
            ->and($component->instance()->getMountedAction())->toBeNull()
            ->and($component->instance()->getSchema('mountedActionSchema0'))->toBeNull();

        $component->call('$refresh')->assertSet('mountedActions', []);
    })->with([
        'at the limit' => [20, true],
        'beyond the limit' => [21, false],
    ]);
});

describe('table action registration context', function (): void {
    it('does not mount non-record table actions with a supplied record', function (string $name): void {
        $post = Post::factory()->create();

        livewire(TableActionTestComponent::class)
            ->mountAction(TestAction::make($name)->table($post))
            ->assertActionNotMounted()
            ->callMountedAction()
            ->assertNotDispatched("{$name}-called");
    })->with(['simple', 'groupedHeader', 'toolbar', 'groupedToolbar']);

    it('can call non-record table actions without a supplied record', function (string $name): void {
        livewire(TableActionTestComponent::class)
            ->callAction(TestAction::make($name)->table())
            ->assertDispatched("{$name}-called");
    })->with(['simple', 'groupedHeader', 'toolbar', 'groupedToolbar']);

    it('can call registered record actions with a supplied record', function (string $name): void {
        $post = Post::factory()->create();

        livewire(TableActionTestComponent::class)
            ->callAction(TestAction::make($name)->table($post))
            ->assertDispatched("{$name}-called", recordKey: $post->getKey());
    })->with(['view', 'groupedRecord']);

    it('can mount and submit a column action with its record', function (): void {
        $post = Post::factory()->create();

        livewire(TableActionTestComponent::class)
            ->mountAction(TestAction::make('column')->table($post))
            ->assertActionMounted(TestAction::make('column')->table($post))
            ->callMountedAction()
            ->assertDispatched('column-called', recordKey: $post->getKey());
    });

    it('can call non-record table actions with their own record from the context they are rendered with', function (string $name): void {
        Post::factory()->create();
        $ownRecord = Post::factory()->create(['title' => 'Own record']);

        $component = livewire(TableActionTestComponent::class);

        $component
            ->call('mountAction', $name, [], $component->instance()->getTable()->getAction($name)->getContext())
            ->assertDispatched("{$name}-called", recordKey: $ownRecord->getKey());
    })->with(['headerOwnRecord', 'toolbarOwnRecord']);

    it('does not resolve a page action as a table record action', function (): void {
        $post = Post::factory()->create();

        livewire(TableActionTestComponent::class)
            ->mountAction(TestAction::make('overview')->table($post))
            ->assertActionNotMounted();
    });
});

describe('schema actions with their own record', function (): void {
    it('mounts a schema action whose own record changed since it was rendered', function (): void {
        [$original, $selected] = Post::factory()->count(2)->create()->all();

        livewire(OwnRecordSchemaActions::class, ['postId' => $original->getKey()])
            ->set('postId', $selected->getKey())
            ->call('mountAction', 'touch', [], ['schemaComponent' => 'infolist.details', 'recordKey' => (string) $original->getKey()])
            ->assertDispatched('touched', key: $selected->getKey());
    });
});

describe('actions mounted from a URL query parameter', function (): void {
    // The `?action=` / `?tableAction=` query string parameters open an action on page
    // load via `mountDefaultActions()` carrying a `mountedFromUrl` context
    // flag. An action mounted this way may only open its modal — it must never run its
    // `action()` closure with no interaction, or a crafted link could trigger it.

    it('opens the modal for an action mounted from the URL when it has a modal', function (): void {
        livewire(Actions::class)
            ->call('mountAction', 'arguments', [], ['mountedFromUrl' => true])
            ->assertSet('mountedActions.0.name', 'arguments') // Still mounted, so the modal opened rather than the action running.
            ->assertNotDispatched('arguments-called');
    });

    it('mounts legacy and explicitly targeted page actions only once, preserving arguments and context', function (?string $target): void {
        Livewire::withQueryParams([
            'action' => 'arguments',
            ...($target === null ? [] : ['actionComponent' => $target]),
            'actionArguments' => ['source' => 'email'],
            'actionContext' => ['source' => 'notification', 'mountedFromUrl' => false],
        ]);

        $component = livewire(Actions::class)
            ->call('mountDefaultActions')
            ->assertSet('mountedActions.0.name', 'arguments')
            ->assertSet('mountedActions.0.arguments.source', 'email')
            ->assertSet('mountedActions.0.context.source', 'notification')
            ->assertSet('mountedActions.0.context.mountedFromUrl', true)
            ->assertNotDispatched('arguments-called');

        $component->call('unmountAction')
            ->call('$refresh')
            ->call('mountDefaultActions')
            ->assertActionNotMounted()
            ->mountAction('arguments')
            ->assertSet('mountedActions.0.name', 'arguments');
    })->with([null, 'page']);

    it('does not consume a URL addressed to another component', function (): void {
        Livewire::withQueryParams(['action' => 'arguments', 'actionComponent' => 'departments']);

        livewire(Actions::class)
            ->call('mountDefaultActions')
            ->assertActionNotMounted();
    });

    it('supports opt-in standalone tables and mounts table parents before ordinary nested URL actions', function (bool $isTableLazyLoaded): void {
        $post = Post::factory()->create();
        Livewire::withQueryParams([
            'actionComponent' => 'posts',
            'tableAction' => 'view',
            'tableActionRecord' => (string) $post->getKey(),
            'action' => 'confirm',
        ]);

        livewire(TableActionTestComponent::class)
            ->call('mountDefaultActions')
            ->assertActionNotMounted();

        $component = livewire(TableActionTestComponent::class, ['actionUrlIdentifier' => 'posts', 'isTableLazyLoaded' => $isTableLazyLoaded]);

        if ($isTableLazyLoaded) {
            $component->call('mountDefaultActions')
                ->assertActionNotMounted()
                ->call('loadTable');
        }

        $component
            ->call('mountDefaultActions')
            ->assertSet('mountedActions.0.name', 'view')
            ->assertSet('mountedActions.1.name', 'confirm')
            ->call('unmountAction', true)
            ->call('mountDefaultActions')
            ->assertActionNotMounted();
    })->with([false, true]);

    it('still mounts an ordinary URL action when its table default cannot mount', function (): void {
        Livewire::withQueryParams([
            'actionComponent' => 'posts',
            'tableAction' => 'missing',
            'action' => 'overview',
            'actionArguments' => ['source' => 'email'],
            'actionContext' => ['source' => 'notification'],
        ]);

        livewire(TableActionTestComponent::class, ['actionUrlIdentifier' => 'posts'])
            ->call('mountDefaultActions')
            ->assertSet('mountedActions.0.name', 'overview')
            ->assertSet('mountedActions.0.arguments.source', 'email')
            ->assertSet('mountedActions.0.context.source', 'notification')
            ->assertSet('mountedActions.0.context.mountedFromUrl', true);
    });

    it('does not run an action mounted from the URL when it has no modal', function (): void {
        livewire(Actions::class)
            ->call('mountAction', 'simple', [], ['mountedFromUrl' => true])
            ->assertNotDispatched('simple-called');
    });

    it('does not automatically run modal-less URL actions through the initializer', function (): void {
        Livewire::withQueryParams([
            'action' => 'simple',
            'actionContext' => ['mountedFromUrl' => false],
        ]);

        livewire(Actions::class)
            ->call('mountDefaultActions')
            ->assertActionNotMounted()
            ->assertNotDispatched('simple-called');
    });

    it('does not run modal-less table URL actions', function (): void {
        Livewire::withQueryParams(['actionComponent' => 'posts', 'tableAction' => 'simple']);

        livewire(TableActionTestComponent::class, ['actionUrlIdentifier' => 'posts'])
            ->call('mountDefaultActions')
            ->assertActionNotMounted()
            ->assertNotDispatched('simple-called');
    });

    it('still runs a modal-less action when it is triggered by a user click', function (): void {
        // A real click carries no `mountedFromUrl` flag, so it must keep running immediately.
        livewire(Actions::class)
            ->mountAction('simple')
            ->assertDispatched('simple-called');
    });

    it('forces `mountedFromUrl` on even when the `actionContext` query string tries to unset it', function (): void {
        // `$defaultActionContext` is populated from the `?actionContext=` query string, so
        // an attacker controls it. The context builder must always win, keeping any other
        // keys but forcing `mountedFromUrl` to `true`.
        Livewire::withQueryParams([
            'actionContext' => ['mountedFromUrl' => false, 'schemaComponent' => 'foo'],
        ]);

        $context = livewire(Actions::class)
            ->instance()
            ->getDefaultActionUrlContext();

        expect($context['mountedFromUrl'])->toBeTrue()
            ->and($context['schemaComponent'])->toBe('foo');
    });

    it('does not run a modal-less action even when the `actionContext` query string tries to unset `mountedFromUrl`', function (): void {
        Livewire::withQueryParams(['actionContext' => ['mountedFromUrl' => false]]);

        $component = livewire(Actions::class);

        $component
            ->call('mountAction', 'simple', [], $component->instance()->getDefaultActionUrlContext())
            ->assertNotDispatched('simple-called');
    });

    it('handles malformed URL action data without mounting an action', function (array $parameters): void {
        Livewire::withQueryParams($parameters);

        livewire(Actions::class)
            ->call('mountDefaultActions')
            ->assertActionNotMounted();
    })->with([
        [['action' => ['arguments']]],
        [['action' => 'arguments', 'actionComponent' => ['page']]],
        [['action' => 'arguments', 'actionContext' => ['schemaComponent' => ['form']]]],
        [['action' => 'arguments', 'actionContext' => ['recordKey' => ['123']]]],
        [['action' => 'unknown']],
        [['action' => 'enforcementUnauthorized']],
    ]);

    it('accepts numeric action names and identifiers decoded by `#[Url]`', function (string $parameter): void {
        Livewire::withQueryParams([
            $parameter => '123',
            ...($parameter === 'action' ? [] : ['actionComponent' => '123']),
        ]);

        livewire($parameter === 'action' ? Actions::class : TableActionTestComponent::class, $parameter === 'action' ? [] : ['actionUrlIdentifier' => '123'])
            ->call('mountDefaultActions')
            ->assertSet('mountedActions.0.name', '123');
    })->with(['action', 'tableAction']);
});

describe('validation', function (): void {
    it("can validate an action's data", function (): void {
        livewire(Actions::class)
            ->callAction('data', data: [
                'payload' => null,
            ])
            ->assertHasFormErrors(['payload' => ['required']])
            ->assertNotDispatched('data-called');
    });

    it('can set default action data when mounted', function (): void {
        livewire(Actions::class)
            ->mountAction('data')
            ->assertSchemaStateSet([
                'foo' => 'bar',
            ]);
    });

    it('can access form data in `before` hook', function (): void {
        livewire(Actions::class)
            ->callAction('before-hook-data', data: [
                'payload' => $payload = Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->assertDispatched('before-hook-called', data: [
                'payload' => $payload,
            ]);
    });
});
describe('notifications', function (): void {
    it('can show a notification', function (): void {
        livewire(Actions::class)
            ->callAction('shows-notification')
            ->assertNotified();

        livewire(Actions::class)
            ->callAction('shows-notification')
            ->assertNotified('A notification');

        livewire(Actions::class)
            ->callAction('shows-notification')
            ->assertNotified(
                Notification::make()
                    ->title('A notification')
                    ->success(),
            );
    });

    it('can assert that a notification without an ID was sent', function (): void {
        livewire(Actions::class)
            ->callAction('shows-notification')
            ->assertNotified();

        livewire(Actions::class)
            ->callAction('shows-notification')
            ->assertNotified('A notification');

        livewire(Actions::class)
            ->callAction('shows-notification')
            ->assertNotified(
                Notification::make()
                    ->title('A notification')
                    ->success(),
            );
    });

    it('can assert that a notification with an ID was sent', function (): void {
        livewire(Actions::class)
            ->callAction('shows-notification-with-id')
            ->assertNotified();

        livewire(Actions::class)
            ->callAction('shows-notification-with-id')
            ->assertNotified('A notification');

        livewire(Actions::class)
            ->callAction('shows-notification-with-id')
            ->assertNotified(
                Notification::make('notification_with_id')
                    ->title('A notification')
                    ->success(),
            );
    });

    it('can assert that notifications are sent in any order', function (): void {
        livewire(Actions::class)
            ->callAction('two-notifications')
            ->assertNotified('Second notification');

        livewire(Actions::class)
            ->callAction('two-notifications')
            ->assertNotified('First notification');

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('A notification was not sent');

        livewire(Actions::class)
            ->callAction('two-notifications')
            ->assertNotified('Third notification');
    });

    it('will assert that a notification was not sent', function (): void {

        livewire(Actions::class)
            ->callAction('does-not-show-notification')
            ->assertNotNotified();

        livewire(Actions::class)
            ->callAction('shows-notification-with-id')
            ->assertNotNotified(
                Notification::make()
                    ->title('An incorrect notification')
                    ->success(),
            );

        livewire(Actions::class)
            ->callAction('shows-notification-with-id')
            ->assertNotNotified('An incorrect notification');
    });

    it('rejects `assertNotNotified()` when a matching notification object was sent', function (): void {
        expect(fn () => livewire(Actions::class)
            ->callAction('shows-notification-with-id')
            ->assertNotNotified(
                Notification::make()
                    ->title('A notification')
                    ->success(),
            ))->toThrow(ExpectationFailedException::class, 'The notification with the given configuration was sent');
    });

    it('rejects `assertNotNotified()` when a matching notification title was sent', function (): void {
        expect(fn () => livewire(Actions::class)
            ->callAction('shows-notification-with-id')
            ->assertNotNotified('A notification'))->toThrow(ExpectationFailedException::class, 'The notification with the given title was sent');
    });

    it('will raise an exception if a notification was not sent checking notification object', function (): void {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('A notification was not sent');

        livewire(Actions::class)
            ->callAction('does-not-show-notification')
            ->assertNotified(
                Notification::make()
                    ->title('A notification')
                    ->success(),
            );
    });

    it('will raise an exception if a notification was not sent checking notification title', function (): void {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('A notification was not sent');

        livewire(Actions::class)
            ->callAction('does-not-show-notification')
            ->assertNotified('A notification');
    });

    it('will raise an exception if a notification was sent checking with a different notification title', function (): void {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('A notification was not sent');

        livewire(Actions::class)
            ->callAction('shows-notification-with-id')
            ->assertNotified(
                Notification::make()
                    ->title('A different title')
                    ->success(),
            );
    });

    it('will raise an exception if a notification is not sent but a previous notification was sent', function (): void {
        livewire(Actions::class)
            ->callAction('shows-notification-with-id')
            ->assertNotified(
                Notification::make()
                    ->title('A notification')
                    ->success(),
            );

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('A notification was not sent');

        livewire(Actions::class)
            ->callAction('does-not-show-notification')
            ->assertNotified(
                Notification::make()
                    ->title('A notification')
                    ->success(),
            );
    });
});
describe('unsaved changes alerts', function (): void {
    it('flags a mounted action with an editable schema for the unsaved changes alert', function (): void {
        livewire(Actions::class)
            ->mountAction('data')
            ->assertSet('mountedActions.0.hasUnsavedChangesAlert', true, strict: true);
    });

    it('does not flag a mounted action with a disabled schema for the unsaved changes alert', function (): void {
        livewire(Actions::class)
            ->mountAction('disabledSchema')
            ->assertSet('mountedActions.0.hasUnsavedChangesAlert', false, strict: true);
    });

    it('does not flag a mounted action that opts out of the unsaved changes alert', function (): void {
        livewire(Actions::class)
            ->mountAction('withoutUnsavedChangesAlert')
            ->assertSet('mountedActions.0.hasUnsavedChangesAlert', false, strict: true);
    });

    it('returns `true` from `hasUnsavedChangesAlert()` by default', function (): void {
        expect(Action::make('test')->hasUnsavedChangesAlert())
            ->toBeTrue();
    });

    it('can use `unsavedChangesAlert()` to opt an action with a disabled schema back in to the unsaved changes alert', function (): void {
        expect(Action::make('test')->disabledSchema()->unsavedChangesAlert()->hasUnsavedChangesAlert())
            ->toBeTrue();
    });

    it('can use `unsavedChangesAlert()` with a `Closure`', function (): void {
        expect(Action::make('test')->unsavedChangesAlert(static fn (): bool => false)->hasUnsavedChangesAlert())
            ->toBeFalse();
    });

    it('preserves each `unsavedChangesAlert()` configuration when an action mounts a child during its mount lifecycle', function (): void {
        livewire(Actions::class)
            ->mountAction('mountsChildDuringMount')
            ->assertCount('mountedActions', 2)
            ->assertSet('mountedActions.0.hasUnsavedChangesAlert', false, strict: true)
            ->assertSet('mountedActions.1.hasUnsavedChangesAlert', true, strict: true);
    });

    it('does not restore an action that unmounts itself during `mountUsing()`', function (): void {
        livewire(Actions::class)
            ->mountAction('unmountsDuringMount')
            ->assertSet('mountedActions', [], strict: true);
    });

    it('does not overwrite the unsaved changes alert configuration of an action replaced during `mountUsing()`', function (): void {
        livewire(Actions::class)
            ->mountAction('replacesDuringMount')
            ->assertSet('mountedActions.0.name', 'replacementMountedDuringMount', strict: true)
            ->assertSet('mountedActions.0.hasUnsavedChangesAlert', true, strict: true);
    });
});
describe('nested actions', function (): void {
    it('can call a nested action registered in the modal footer', function (): void {
        livewire(Actions::class)
            ->callAction([
                'parent',
                TestAction::make('footer'),
            ], [
                'bar' => Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->fillForm([
                'foo' => $foo = Str::random(),
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertDispatched('parent-called', foo: $foo);
    });

    it('can call a manually registered modal nested action', function (): void {
        livewire(Actions::class)
            ->callAction([
                'parent',
                TestAction::make('manuallyRegisteredModal'),
            ], [
                'bar' => Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->fillForm([
                'foo' => $foo = Str::random(),
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertDispatched('parent-called', foo: $foo);
    });

    it('can call a nested action registered on a schema component', function (): void {
        livewire(Actions::class)
            ->callAction([
                'parent',
                TestAction::make('nested')->schemaComponent('foo'),
            ], [
                'bar' => Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->fillForm([
                'foo' => $foo = Str::random(),
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertDispatched('parent-called', foo: $foo);
    });

    it('can cancel a parent action when calling a nested action', function (): void {
        livewire(Actions::class)
            ->callAction([
                'parent',
                TestAction::make('cancelParent')->schemaComponent('foo'),
            ], [
                'bar' => Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->assertActionNotMounted()
            ->assertNotDispatched('parent-called');
    });

    it('keeps parent actions mounted when closing the modal does not cancel them', function (): void {
        $livewire = livewire(Actions::class)
            ->mountAction([
                'grandparentWithModalCloseCancellation',
                TestAction::make('parentWithModalCloseCancellation')->schemaComponent('grandparentValue'),
                TestAction::make('modalClosePreservesParentActions')->schemaComponent('parentValue'),
            ]);

        expect($livewire->instance()->getMountedAction()->shouldCancelParentActionsOnClose())->toBeFalse();

        $livewire
            ->unmountAction(cancelParentActions: false)
            ->assertActionMounted([
                'grandparentWithModalCloseCancellation',
                TestAction::make('parentWithModalCloseCancellation')->schemaComponent('grandparentValue'),
            ]);
    });

    it('can cancel all parent actions when closing a modal', function (): void {
        livewire(Actions::class)
            ->mountAction([
                'grandparentWithModalCloseCancellation',
                TestAction::make('parentWithModalCloseCancellation')->schemaComponent('grandparentValue'),
                TestAction::make('modalCloseCancelsAllParentActions')->schemaComponent('parentValue'),
            ])
            ->unmountAction(cancelParentActions: true)
            ->assertActionNotMounted();
    });

    it('can cancel parent actions to a named action when closing a modal', function (): void {
        livewire(Actions::class)
            ->mountAction([
                'grandparentWithModalCloseCancellation',
                TestAction::make('parentWithModalCloseCancellation')->schemaComponent('grandparentValue'),
                TestAction::make('modalCloseCancelsToNamedParentAction')->schemaComponent('parentValue'),
            ])
            ->unmountAction(cancelParentActions: 'parentWithModalCloseCancellation')
            ->assertActionMounted('grandparentWithModalCloseCancellation');
    });

    it('can mount a nested action with parent arguments', function (): void {
        livewire(Actions::class)
            ->mountAction([
                TestAction::make('arguments')->arguments(['payload' => Str::random()]),
                'nested',
            ])
            ->callMountedAction()
            ->assertDispatched('nested-called', arguments: []);

        livewire(Actions::class)
            ->mountAction('arguments.nested', arguments: [
                'arguments' => ['payload' => Str::random()],
            ])
            ->callMountedAction()
            ->assertDispatched('nested-called', arguments: []);
    });

    it('can mount a nested action with nested arguments', function (): void {
        livewire(Actions::class)
            ->mountAction([
                'arguments',
                TestAction::make('nested')->arguments(['payload' => $payload = Str::random()]),
            ])
            ->callMountedAction()
            ->assertDispatched('nested-called', arguments: [
                'payload' => $payload,
            ]);

        livewire(Actions::class)
            ->mountAction('arguments.nested', arguments: [
                'nested' => ['payload' => $payload = Str::random()],
            ])
            ->callMountedAction()
            ->assertDispatched('nested-called', arguments: [
                'payload' => $payload,
            ]);
    });

    it('can get the raw data from parent actions', function (): void {
        livewire(Actions::class)
            ->mountAction('parent')
            ->fillForm([
                'foo' => $foo = Str::random(),
            ])
            ->mountAction('manuallyRegisteredModal')
            ->fillForm([
                'bar' => $bar = Str::random(),
            ])
            ->callAction('testData', [
                'baz' => $baz = Str::random(),
            ])
            ->assertDispatched('data-test-called', foo: $foo, bar: $bar, baz: $baz);
    });

    it('can get the arguments from parent actions', function (): void {
        livewire(Actions::class)
            ->callAction([
                TestAction::make('parent')->arguments([
                    'foo' => $foo = Str::random(),
                ]),
                TestAction::make('manuallyRegisteredModal')->arguments([
                    'bar' => $bar = Str::random(),
                ]),
                TestAction::make('testArguments')->arguments([
                    'baz' => $baz = Str::random(),
                ]),
            ])
            ->assertDispatched('arguments-test-called', foo: $foo, bar: $bar, baz: $baz);
    });
});
describe('unmounting actions', function (): void {
    it('forgets a nested action schema before another action is mounted at the same index', function (): void {
        $livewire = livewire(Actions::class)
            ->mountAction('staleSchemaParent')
            ->mountAction('first');

        expect(array_keys($livewire->instance()->getSchema('mountedActionSchema1')->getFlatFields()))
            ->toBe(['alpha']);

        $livewire->call('unmountThenMountAction', 'second');

        expect(array_keys($livewire->instance()->getSchema('mountedActionSchema1')->getFlatFields()))
            ->toBe(['beta']);
    });

    it('forgets a root action schema before another action is mounted at the same index', function (): void {
        $livewire = livewire(Actions::class)
            ->mountAction('staleSchemaParent');

        expect(array_keys($livewire->instance()->getSchema('mountedActionSchema0')->getFlatFields()))
            ->toBe(['parentField']);

        $livewire->call('unmountThenMountAction', 'staleSchemaOther');

        expect(array_keys($livewire->instance()->getSchema('mountedActionSchema0')->getFlatFields()))
            ->toBe(['otherField']);
    });

    it('preserves the schema of an action that remains mounted', function (): void {
        $livewire = livewire(Actions::class)
            ->mountAction('staleSchemaParent')
            ->mountAction('first');

        $livewire->call('unmountAction');

        expect(array_keys($livewire->instance()->getSchema('mountedActionSchema0')->getFlatFields()))
            ->toBe(['parentField'])
            ->and($livewire->instance()->getSchema('mountedActionSchema1'))
            ->toBeNull();
    });
});
describe('extra modal footer actions', function (): void {
    it('keeps modal actions on their own parent when cloning after resolution', function (): void {
        $first = Post::factory()->create();
        $second = Post::factory()->create();
        $parent = Action::make('parent')
            ->livewire(new class extends Component {})
            ->record($first)
            ->registerModalActions([Action::make('registered')])
            ->extraModalFooterActions([Action::make('footer'), ActionGroup::make([Action::make('grouped')])]);

        $originals = $parent->getModalActions();
        $clone = $parent->getClone()->record($second);

        foreach (['registered', 'footer', 'grouped'] as $name) {
            $child = $clone->getModalAction($name);

            expect($child->getParentAction())->toBe($clone)
                ->and($child->getRecord())->toBeSameModel($second)
                ->and($originals[$name]->getParentAction())->toBe($parent)
                ->and($originals[$name]->getRecord())->toBeSameModel($first);
        }
    });

    it('can mount an action that has a group in `extraModalFooterActions()`', function (): void {
        livewire(Actions::class)
            ->mountAction('withGroupedExtraActions')
            ->assertActionMounted('withGroupedExtraActions');
    });

    it('can call an action registered alongside a group in `extraModalFooterActions()`', function (): void {
        livewire(Actions::class)
            ->callAction([
                'withGroupedExtraActions',
                TestAction::make('simpleExtra'),
            ])
            ->assertDispatched('simple-extra-called');
    });

    it('can call an action with data registered in a group in `extraModalFooterActions()`', function (): void {
        livewire(Actions::class)
            ->callAction([
                'withGroupedExtraActions',
                TestAction::make('option3'),
            ], [
                'value' => $value = Str::random(),
            ])
            ->assertHasNoFormErrors()
            ->assertDispatched('option3-called', value: $value);
    });

    it('can call multiple actions registered in a group in `extraModalFooterActions()`', function (): void {
        livewire(Actions::class)
            ->callAction([
                'withGroupedExtraActions',
                TestAction::make('option1'),
            ])
            ->assertDispatched('option1-called');

        livewire(Actions::class)
            ->callAction([
                'withGroupedExtraActions',
                TestAction::make('option2'),
            ])
            ->assertDispatched('option2-called');
    });

    it('can submit parent action after calling an action registered in a group in `extraModalFooterActions()`', function (): void {
        livewire(Actions::class)
            ->callAction([
                'withGroupedExtraActions',
                TestAction::make('option1'),
            ])
            ->assertDispatched('option1-called')
            ->fillForm([
                'content' => $content = Str::random(),
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertDispatched('grouped-extra-actions-called', content: $content);
    });
});

describe('record visibility and authorization', function (): void {
    it('reflects changing visibility conditions when not bound to a table', function (): void {
        $isHidden = false;
        $action = Action::make('test')->hidden(function () use (&$isHidden): bool {
            return $isHidden;
        });

        expect($action->isHidden())->toBeFalse();

        $isHidden = true;

        expect($action->isHidden())->toBeTrue();
    });

    it('uses the current model record for visibility and authorization', function (): void {
        $component = livewire(TableActionTestComponent::class);
        $unpublishedPost = Post::factory()->create(['is_published' => false]);
        $publishedPost = Post::factory()->create(['is_published' => true]);

        $action = Action::make('test')
            ->hidden(static fn (Post $record): bool => ! $record->is_published)
            ->authorize(static fn (Post $record): bool => $record->is_published)
            ->table($component->instance()->getTable())
            ->record($unpublishedPost);

        expect($action->isHidden())->toBeTrue()
            ->and($action->isAuthorized())->toBeFalse();

        $action->record($publishedPost);

        expect($action->isHidden())->toBeFalse()
            ->and($action->isAuthorized())->toBeTrue();

        $action->record($unpublishedPost);

        expect($action->isHidden())->toBeTrue()
            ->and($action->isAuthorized())->toBeFalse();
    });

    it('uses temporary model records returned by `record()` for visibility and authorization', function (string $check): void {
        $isPublished = false;
        $action = Action::make('test')
            ->table(Table::make(app(TableActionTestComponent::class)))
            ->record(static function () use (&$isPublished): Post {
                return new Post(['id' => 1, 'is_published' => $isPublished]);
            })
            ->hidden(static fn (Post $record): bool => ! $record->is_published);

        if ($check === 'isAuthorized') {
            $action->authorize(static fn (Post $record): bool => $record->is_published);
        }

        $results = [];

        foreach ([false, true, false, true] as $isPublished) {
            $results[] = $action->{$check}();
        }

        expect($results)->toBe(($check === 'isHidden') ? [true, false, true, false] : [false, true, false, true]);
    })->with(['isHidden', 'isAuthorized']);

    it('uses the current array record for visibility and authorization', function (): void {
        $component = livewire(TableActionTestComponent::class);
        $unpublishedRecord = ['__key' => '1', 'is_published' => false];
        $publishedRecord = ['__key' => '2', 'is_published' => true];

        $action = Action::make('test')
            ->hidden(static fn (array $record): bool => ! $record['is_published'])
            ->authorize(static fn (array $record): bool => $record['is_published'])
            ->table($component->instance()->getTable())
            ->record($unpublishedRecord);

        expect($action->isHidden())->toBeTrue()
            ->and($action->isAuthorized())->toBeFalse();

        $action->record($publishedRecord);

        expect($action->isHidden())->toBeFalse()
            ->and($action->isAuthorized())->toBeTrue();

        $action->record($unpublishedRecord);

        expect($action->isHidden())->toBeTrue()
            ->and($action->isAuthorized())->toBeFalse();
    });
});

class AuthorizationFeedbackUrlActions extends Actions
{
    public bool $isAllowed = false;

    public bool $shouldPostToUrl = false;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [$this->downloadAction()];
    }

    public function downloadAction(): Action
    {
        return Action::make('download')
            ->authorizationNotification()
            ->postToUrl($this->shouldPostToUrl);
    }

    public function getDefaultActionAuthorizationResponse(Action $action): ?Response
    {
        return $this->isAllowed ? Response::allow() : Response::deny('Private download denied.');
    }

    public function getDefaultActionUrl(Action $action): ?string
    {
        return '/private/download?signature=default-secret';
    }
}

class RestoredActions extends Actions
{
    protected string $view = 'pages.actions-with-modals';

    public string $restriction = '';

    public string $nextRestriction = '';

    public function updatedNextRestriction(): void
    {
        $this->restriction = $this->nextRestriction;
    }

    #[Renderless]
    public function restrictWithoutRendering(string $restriction): void
    {
        $this->restriction = $restriction;
    }

    public function restrictAndForceRender(string $restriction): void
    {
        $this->restriction = $restriction;

        $this->forceRender();
    }

    public int $fillCount = 0;

    public int $mountCount = 0;

    public int $authorizationCount = 0;

    public function updateParentArguments(array $arguments): void
    {
        $this->getMountedAction(0)->mergeArguments($arguments);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('restricted')
                ->modalDescription('Restricted modal contents')
                ->hidden(fn (): bool => $this->restriction === 'hidden')
                ->visible(fn (): bool => $this->restriction !== 'invisible')
                ->disabled(fn (array $mountedActions): bool => ($this->restriction === 'disabled') || (
                    ($this->restriction === 'injected') &&
                    ((($mountedActions[0]->getArguments()['deny'] ?? false) === true) || (($mountedActions[0]->getRawData()['value'] ?? null) === 'denied'))
                ))
                ->authorize(function (): Response {
                    $this->authorizationCount++;

                    return in_array($this->restriction, ['unauthorized', 'notification', 'tooltip'], true) ? Response::deny('Access revoked') : Response::allow();
                })
                ->authorizationNotification(fn (): bool => $this->restriction === 'notification')
                ->authorizationTooltip(fn (): bool => $this->restriction === 'tooltip')
                ->afterFormFilled(function (): void {
                    $this->fillCount++;
                })
                ->action(fn () => $this->dispatch('restricted-called'))
                ->mountUsing(function (Schema $schema): void {
                    $this->mountCount++;
                    $schema->fill();
                })
                ->schema([
                    Section::make()
                        ->hidden(fn (): bool => $this->restriction === 'ancestorContainer')
                        ->schema([
                            TextInput::make('value')
                                ->hidden(fn (): bool => $this->restriction === 'container')
                                ->afterStateUpdated(fn () => $this->dispatch('value-updated'))
                                ->registerActions([
                                    Action::make('schemaChild')
                                        ->requiresConfirmation()
                                        ->before(fn () => $this->dispatch('child-before'))
                                        ->action(fn () => $this->dispatch('child-called'))
                                        ->after(fn () => $this->dispatch('child-after')),
                                ]),
                        ]),
                    Repeater::make('items')->simple(TextInput::make('item')),
                    TextInput::make('note'),
                    Select::make('choice')
                        ->options(['restricted' => 'Restricted option'])
                        ->afterStateUpdated(fn (?string $state): ?string => ($state === 'unauthorized') ? $this->restriction = $state : null),
                ])
                ->extraModalFooterActions([
                    Action::make('footer')->action(fn () => $this->dispatch('child-called')),
                ])
                ->registerModalActions([
                    Action::make('registered')
                        ->requiresConfirmation()
                        ->disabled(fn (array $mountedActions): bool => ($this->restriction === 'injected') && blank($mountedActions[0]->getRawData()['value'] ?? null))
                        ->before(fn () => $this->dispatch('child-before'))
                        ->action(fn () => $this->dispatch('child-called'))
                        ->after(fn () => $this->dispatch('child-after')),
                ]),
        ];
    }
}

class RestoredActionsWithUpdatedHook extends RestoredActions
{
    public function updated(string $name, mixed $value): void
    {
        if ($value === 'unauthorized') {
            $this->restriction = $value;
        }
    }
}

class RestoredActionsWithUpdatedMountedActionsHook extends RestoredActions
{
    public function updatedMountedActions(mixed $value): void
    {
        if ($value === 'unauthorized') {
            $this->restriction = $value;
        }
    }
}

class RestoredActionsWithUpdatedModalFieldHook extends RestoredActions
{
    public function updatedMountedActions0DataNote(mixed $value): void
    {
        if ($value === 'unauthorized') {
            $this->restriction = $value;
        }
    }
}

class RestoredFormComponentActions extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                Form::make([
                    TextInput::make('name')->required(),
                ])
                    ->key('details')
                    ->registerActions([
                        Action::make('secret')
                            ->authorize(static fn (): Response => Response::deny('Access revoked'))
                            ->authorizationNotification()
                            ->modalDescription('Secret modal contents'),
                    ]),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class ReplacedMountedActions extends Actions
{
    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->schema([TextInput::make('title')]),
            Action::make('edit')
                ->schema([
                    TextInput::make('title'),
                    TextInput::make('code')->required(),
                ])
                ->action(fn () => $this->dispatch('edit-called')),
        ];
    }
}

class RestoredParentTableActions extends RestoredActions implements Tables\Contracts\HasTable
{
    use Tables\Concerns\InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table->query(Post::query())->recordActions($this->getHeaderActions());
    }
}

class FormLifecycleActions extends Actions
{
    public array $observedState = [];

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->schema([TextInput::make('title')->required()])
                ->fillForm(data: ['title' => 'Initial title'])
                ->beforeFormFilled(callback: function (): void {
                    $this->observedState['beforeFill'] = $this->getMountedActionSchema()->getRawState();
                })
                ->afterFormFilled(callback: function (): void {
                    $this->observedState['afterFill'] = $this->getMountedActionSchema()->getRawState();
                })
                ->beforeFormValidated(callback: function (): void {
                    $this->observedState['beforeValidate'] = $this->getMountedActionSchema()->getRawState();
                })
                ->afterFormValidated(callback: function (): void {
                    $this->observedState['afterValidate'] = $this->getMountedActionSchema()->getRawState();
                })
                ->action(function (array $data): void {
                    $this->observedState['saved'] = $data;
                }),
        ];
    }
}

class OwnRecordSchemaActions extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public int $postId;

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->key('details')
                ->headerActions([
                    Action::make('touch')
                        ->record(fn (): ?Post => Post::find($this->postId))
                        ->action(fn (Post $record) => $this->dispatch('touched', key: $record->getKey())),
                ]),
        ]);
    }

    public function render(): string
    {
        return <<<'BLADE'
        <div>
            {{ $this->infolist }}
        </div>
        BLADE;
    }
}

class TableActionTestComponent extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public ?string $actionUrlIdentifier = null;

    public bool $isTableLazyLoaded = false;

    public function getDefaultActionUrlIdentifier(): ?string
    {
        return $this->actionUrlIdentifier;
    }

    public function overviewAction(): Action
    {
        return Action::make('overview')->requiresConfirmation()->action(static fn () => null);
    }

    public function table(Table $table): Table
    {
        return $table->query(Post::query())->lazyLoaded($this->isTableLazyLoaded)->columns([
            TextColumn::make('title')->action(
                Action::make('column')
                    ->requiresConfirmation()
                    ->action(fn (Post $record) => $this->dispatch('column-called', recordKey: $record->getKey())),
            ),
        ])->recordActions([
            Action::make('view')->requiresConfirmation()->registerModalActions([
                Action::make('confirm')->requiresConfirmation()->action(static fn () => null),
            ])->action(fn (Post $record) => $this->dispatch('view-called', recordKey: $record->getKey())),
            ActionGroup::make([
                Action::make('groupedRecord')->action(fn (Post $record) => $this->dispatch('groupedRecord-called', recordKey: $record->getKey())),
            ]),
        ])->headerActions([
            Action::make('123')->requiresConfirmation()->action(static fn () => null),
            Action::make('simple')->action(fn () => $this->dispatch('simple-called')),
            ActionGroup::make([
                Action::make('groupedHeader')->action(fn () => $this->dispatch('groupedHeader-called')),
            ]),
            Action::make('headerOwnRecord')
                ->record(static fn (): ?Post => Post::query()->where('title', 'Own record')->first())
                ->action(fn (Post $record) => $this->dispatch('headerOwnRecord-called', recordKey: $record->getKey())),
        ])->toolbarActions([
            Action::make('toolbar')->action(fn () => $this->dispatch('toolbar-called')),
            Action::make('toolbarOwnRecord')
                ->record(static fn (): ?Post => Post::query()->where('title', 'Own record')->first())
                ->action(fn (Post $record) => $this->dispatch('toolbarOwnRecord-called', recordKey: $record->getKey())),
            ActionGroup::make([
                Action::make('groupedToolbar')->action(fn () => $this->dispatch('groupedToolbar-called')),
            ]),
        ]);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}

enum ActionUnitAbility
{
    case publish;
}

class MethodNamedActions extends Actions
{
    public int $postId;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->getDeleteAction()->visible(false),
            $this->editAction(),
            Action::make('readsEditAction')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->editAction->isVisible())
                ->action(fn () => $this->dispatch('reads-edit-action-called')),
        ];
    }

    protected function getDeleteAction(): Action
    {
        return Action::make('delete')
            ->requiresConfirmation()
            ->action(function (): void {
                Post::find($this->postId)->delete();

                $this->dispatch('delete-called');
            });
    }

    public function docsLinkAction(): Action
    {
        return Action::make('docs')->url('https://filamentphp.com/docs');
    }

    public function editAction(): Action
    {
        return Action::make('edit')
            ->fillForm(fn (): array => Post::find($this->postId)->only(['title', 'rating']))
            ->schema([
                TextInput::make('title'),
                TextInput::make('rating')->numeric()->disabledOn('edit'),
            ])
            ->action(fn (array $data) => Post::find($this->postId)->update($data));
    }
}
