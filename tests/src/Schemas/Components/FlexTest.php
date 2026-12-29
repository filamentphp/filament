<?php

use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\VerticalAlignment;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Support\Js;
use Livewire\Component;

use function Filament\Tests\livewire;

uses(TestCase::class);

it('can be constructed with a schema array', function (): void {
    $flex = Flex::make([]);

    expect($flex)->toBeInstanceOf(Flex::class);
});

describe('alignment', function (): void {
    it('returns `null` for `getAlignment()` by default', function (): void {
        $flex = Flex::make([]);

        expect($flex->getAlignment())->toBeNull();
    });

    it('can set `alignment()` with enum', function (): void {
        $flex = Flex::make([])->alignment(Alignment::Center);

        expect($flex->getAlignment())->toBe(Alignment::Center);
    });

    it('can set `alignment()` with a `Closure`', function (): void {
        $flex = Flex::make([])
            ->alignment(static fn (): Alignment => Alignment::End);

        expect($flex->getAlignment())->toBe(Alignment::End);
    });

    it('can use `alignStart()` shortcut', function (): void {
        $flex = Flex::make([])->alignStart();

        expect($flex->getAlignment())->toBe(Alignment::Start);
    });

    it('can use `alignCenter()` shortcut', function (): void {
        $flex = Flex::make([])->alignCenter();

        expect($flex->getAlignment())->toBe(Alignment::Center);
    });

    it('can use `alignEnd()` shortcut', function (): void {
        $flex = Flex::make([])->alignEnd();

        expect($flex->getAlignment())->toBe(Alignment::End);
    });

    it('can use `alignBetween()` shortcut', function (): void {
        $flex = Flex::make([])->alignBetween();

        expect($flex->getAlignment())->toBe(Alignment::Between);
    });

    it('evaluates alignment conditions on the cloned `Flex`', function (): void {
        $condition = static fn (Flex $component): bool => $component->getFromBreakpoint() === 'md';
        $flex = Flex::make([])->alignEnd($condition)->verticallyAlignCenter($condition);
        $clone = $flex->getClone()->from('md');

        expect($clone->getAlignment())->toBe(Alignment::End)
            ->and($clone->getVerticalAlignment())->toBe(VerticalAlignment::Center)
            ->and($flex->getAlignment())->toBeNull()
            ->and($flex->getVerticalAlignment())->toBeNull();
    });
});

describe('vertical alignment', function (): void {
    it('returns `null` for `getVerticalAlignment()` by default', function (): void {
        $flex = Flex::make([]);

        expect($flex->getVerticalAlignment())->toBeNull();
    });

    it('can set `verticalAlignment()`', function (): void {
        $flex = Flex::make([])->verticalAlignment(VerticalAlignment::Center);

        expect($flex->getVerticalAlignment())->toBe(VerticalAlignment::Center);
    });

    it('can set `verticalAlignment()` with a `Closure`', function (): void {
        $flex = Flex::make([])
            ->verticalAlignment(static fn (): VerticalAlignment => VerticalAlignment::End);

        expect($flex->getVerticalAlignment())->toBe(VerticalAlignment::End);
    });

    it('can use `verticallyAlignStart()` shortcut', function (): void {
        $flex = Flex::make([])->verticallyAlignStart();

        expect($flex->getVerticalAlignment())->toBe(VerticalAlignment::Start);
    });

    it('can use `verticallyAlignCenter()` shortcut', function (): void {
        $flex = Flex::make([])->verticallyAlignCenter();

        expect($flex->getVerticalAlignment())->toBe(VerticalAlignment::Center);
    });

    it('can use `verticallyAlignEnd()` shortcut', function (): void {
        $flex = Flex::make([])->verticallyAlignEnd();

        expect($flex->getVerticalAlignment())->toBe(VerticalAlignment::End);
    });
});

describe('breakpoint', function (): void {
    it('returns `null` for `getFromBreakpoint()` by default', function (): void {
        $flex = Flex::make([]);

        expect($flex->getFromBreakpoint())->toBeNull();
    });

    it('can set `from()` breakpoint', function (): void {
        $flex = Flex::make([])->from('md');

        expect($flex->getFromBreakpoint())->toBe('md');
    });

    it('can set `from()` with a `Closure`', function (): void {
        $flex = Flex::make([])
            ->from(static fn (): string => 'lg');

        expect($flex->getFromBreakpoint())->toBe('lg');
    });
});

describe('rendering', function (): void {
    it('uses the child schema scope for `$get()` and `$set()`', function (bool $isEmbedded): void {
        $flex = Flex::make([])
            ->statePath('layout')
            ->schema(Schema::make()
                ->statePath('details')
                ->embeddedInParentComponent($isEmbedded)
                ->components([Text::make('Example')->statePath('title')]));

        Schema::make(livewire(RenderFlex::class)->instance())
            ->statePath('data')
            ->components([$flex])
            ->getComponents();

        $configuration = (string) Js::from([
            'key' => 'data.layout.details.title',
            'exposedMethods' => [],
            'path' => $isEmbedded ? 'data.layout' : 'data.layout.details.title',
            'containerPath' => $isEmbedded ? 'data' : 'data.layout.details',
        ]);

        expect($flex->toEmbeddedHtml())->toContain("filamentSchemaComponent({$configuration})");
    })->with([false, true]);

    it('wraps a child with a client-side visibility condition in a disabled `<fieldset>`', function (): void {
        $flex = Flex::make([
            TextInput::make('hidden')->required()->hiddenJs('isHidden'),
            TextInput::make('visible')->required()->visibleJs('isVisible')->grow(false),
        ]);

        Schema::make(livewire(RenderFlex::class)->instance())
            ->components([$flex])
            ->getComponents();

        expect($flex->toEmbeddedHtml())
            ->toMatch('/<fieldset\s+disabled\s+role="none"\s+[^>]*x-bind:disabled="! \(! \(isHidden\)\)"\s+x-cloak\s+[^>]*class="fi-growable fi-sc-visibility-fieldset"/')
            ->toMatch('/<fieldset\s+disabled\s+role="none"\s+[^>]*x-bind:disabled="! \(isVisible\)"\s+x-cloak\s+[^>]*class="fi-sc-visibility-fieldset"/');
    });

    it('does not wrap a child without a client-side visibility condition in a `<fieldset>`', function (): void {
        $flex = Flex::make([TextInput::make('name')->required()]);

        Schema::make(livewire(RenderFlex::class)->instance())
            ->components([$flex])
            ->getComponents();

        expect($flex->toEmbeddedHtml())
            ->toContain('class="fi-growable"')
            ->not->toContain('<fieldset');
    });

    it('renders an empty container for a hidden child without evaluating `grow()`', function (): void {
        $flex = Flex::make([
            TextInput::make('name')->hidden()->grow(static fn (): never => throw new Exception('Evaluated `grow()` on a hidden child.')),
        ]);

        Schema::make(livewire(RenderFlex::class)->instance())
            ->components([$flex])
            ->getComponents();

        expect($flex->toEmbeddedHtml())
            ->toMatch('/<div\s+wire:partial="schema-component::[^"]+"\s+[^>]*class="fi-hidden"\s*>\s*<\/div>/')
            ->not->toContain('<input');
    });

    it('does not apply grid layout to its children', function (): void {
        $flex = Flex::make([
            TextInput::make('name')->columnOrder(2)->gridContainer()->grow(false),
        ]);

        Schema::make(livewire(RenderFlex::class)->instance())
            ->components([$flex])
            ->getComponents();

        expect($flex->toEmbeddedHtml())
            ->not->toContain('fi-grid-col')
            ->not->toContain('fi-grid-ctn');
    });

    it('can render', function (): void {
        livewire(RenderFlex::class)->assertSuccessful();
    });

    it('can render with `alignment()`', function (): void {
        livewire(RenderFlexWithAlignment::class)->assertSuccessful();
    });

    it('can render with `alignment()` set via `Closure`', function (): void {
        livewire(RenderFlexWithClosureAlignment::class)->assertSuccessful();
    });

    it('can render with `verticalAlignment()`', function (): void {
        livewire(RenderFlexWithVerticalAlignment::class)->assertSuccessful();
    });

    it('can render with `verticalAlignment()` set via `Closure`', function (): void {
        livewire(RenderFlexWithClosureVerticalAlignment::class)->assertSuccessful();
    });

    it('can render with `from()` breakpoint', function (): void {
        livewire(RenderFlexWithFrom::class)->assertSuccessful();
    });

    it('can render with `from()` set via `Closure`', function (): void {
        livewire(RenderFlexWithClosureFrom::class)->assertSuccessful();
    });
});

it('keeps Blade exposed methods bound to their fields when `Flex` children are reordered', function (): void {
    $this->actingAs(User::factory()->create());

    $page = visit('/schema-component-scope-browser-test?scenario=flex');
    $state = "JSON.parse(document.querySelector('[data-testid=server-state]').textContent)";

    $page->click('[data-blade-method=first] [data-testid=named-call]')
        ->assertSeeIn('[data-blade-method=first] output', 'data.first: Named café')
        ->assertScript("{$state}.first", 'Named café')
        ->click('[data-blade-method=second] [data-testid=general-call]')
        ->assertSeeIn('[data-blade-method=second] output', 'data.second: General café')
        ->assertScript("{$state}.second", 'General café')
        ->click('[data-testid=reverse-fields]')
        ->assertScript("Array.from(document.querySelectorAll('[data-blade-method]'), element => element.dataset.bladeMethod)", ['second', 'first'])
        ->click('[data-blade-method=second] [data-testid=named-call]')
        ->assertSeeIn('[data-blade-method=second] output', 'data.second: Named café')
        ->assertScript("{$state}.second", 'Named café')
        ->click('[data-blade-method=first] [data-testid=general-call]')
        ->assertSeeIn('[data-blade-method=first] output', 'data.first: General café')
        ->assertScript("{$state}.first", 'General café')
        ->assertScript("{$state}.second", 'Named café')
        ->assertNoSmoke()
        ->assertNoAccessibilityIssues();

    $page->inDarkMode()->assertNoAccessibilityIssues();
});

it('only validates a required child natively while it is visible', function (): void {
    $this->actingAs(User::factory()->create());

    $page = visit('/flex-browser-test');

    $page->assertMissing('[data-testid=vat-number]')
        ->click('[data-testid=save]')
        ->assertSee('Submissions: 1')
        ->click('[data-testid=is-company]')
        ->assertVisible('[data-testid=vat-number]')
        ->click('[data-testid=save]')
        ->assertPresent('[data-testid=vat-number]:focus')
        ->fill('[data-testid=vat-number]', 'FR123')
        ->click('[data-testid=save]')
        ->assertSee('Submissions: 2')
        ->assertEnabled('[data-testid=vat-number]')
        ->assertNoSmoke()
        ->assertNoAccessibilityIssues();

    $page->inDarkMode()->assertNoAccessibilityIssues();
});

class RenderFlex extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state([])->components([Flex::make([])]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderFlexWithAlignment extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state([])->components([Flex::make([])->alignment(Alignment::Center)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderFlexWithClosureAlignment extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state([])->components([Flex::make([])->alignment(static fn (): Alignment => Alignment::End)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderFlexWithVerticalAlignment extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state([])->components([Flex::make([])->verticalAlignment(VerticalAlignment::Center)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderFlexWithClosureVerticalAlignment extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state([])->components([Flex::make([])->verticalAlignment(static fn (): VerticalAlignment => VerticalAlignment::End)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderFlexWithFrom extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state([])->components([Flex::make([])->from('md')]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderFlexWithClosureFrom extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state([])->components([Flex::make([])->from(static fn (): string => 'lg')]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}
