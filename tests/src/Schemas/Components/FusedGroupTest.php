<?php

use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\FusedGroup;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\TestCase;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Livewire\Component;

use function Filament\Tests\livewire;

uses(TestCase::class);

it('can be constructed with empty schema', function (): void {
    $group = FusedGroup::make();

    expect($group)->toBeInstanceOf(FusedGroup::class);
});

describe('label', function (): void {
    it('returns `null` for `getLabel()` by default', function (): void {
        $group = FusedGroup::make();

        expect($group->getLabel())->toBeNull();
    });

    it('can set `label()`', function (): void {
        $group = FusedGroup::make()->label('Contact Info');

        expect($group->getLabel())->toBe('Contact Info');
    });

    it('can set `label()` with a `Closure`', function (): void {
        $group = FusedGroup::make()
            ->label(static fn (): string => 'Dynamic');

        expect($group->getLabel())->toBe('Dynamic');
    });

    it('defaults `isLabelHidden()` to `false`', function (): void {
        $group = FusedGroup::make();

        expect($group->isLabelHidden())->toBeFalse();
    });

    it('can set `hiddenLabel()`', function (): void {
        $group = FusedGroup::make()->hiddenLabel();

        expect($group->isLabelHidden())->toBeTrue();
    });
});

describe('slot methods', function (): void {
    it('returns fluent `$this` from all slot methods', function (): void {
        $group = FusedGroup::make();

        expect($group->aboveLabel([]))->toBe($group);
        expect($group->belowLabel([]))->toBe($group);
        expect($group->beforeLabel([]))->toBe($group);
        expect($group->afterLabel([]))->toBe($group);
        expect($group->aboveContent([]))->toBe($group);
        expect($group->belowContent([]))->toBe($group);
        expect($group->beforeContent([]))->toBe($group);
        expect($group->afterContent([]))->toBe($group);
        expect($group->aboveErrorMessage([]))->toBe($group);
        expect($group->belowErrorMessage([]))->toBe($group);
    });
});

describe('required detection', function (): void {
    it('returns `false` from `isRequired()` when no child fields', function (): void {
        $group = FusedGroup::make();

        expect($group->isRequired())->toBeFalse();
    });
});

it('uses the plain field wrapper for a supplied `Schema`', function (): void {
    $childSchema = Schema::make();

    $group = FusedGroup::make()
        ->schema($childSchema)
        ->container(Schema::make(Livewire::make()));

    expect($group->getChildSchema())
        ->toBe($childSchema)
        ->getCustomFieldWrapperView()->toBe('filament-forms::plain-field-wrapper');
});

describe('rendering', function (): void {
    it('can render', function (): void {
        livewire(RenderFusedGroup::class)->assertSuccessful();
    });

    it('can render with `label()`', function (): void {
        livewire(RenderFusedGroupWithLabel::class)->assertSuccessful()->assertSee('Contact Info');
    });

    it('can render with `label()` set via `Closure`', function (): void {
        livewire(RenderFusedGroupWithClosureLabel::class)->assertSuccessful()->assertSee('Dynamic');
    });

    it('can render with `hiddenLabel()`', function (): void {
        livewire(RenderFusedGroupWithHiddenLabel::class)->assertSuccessful();
    });

    it('preserves the accessible required marker with plain child wrappers', function (bool $customField, bool $bladeWrapper, bool $keyed): void {
        $field = $customField ? TagsInput::make('answer') : TextInput::make('answer');
        $group = FusedGroup::make([$field->required()])->label('Details');

        if ($bladeWrapper) {
            $group->fieldWrapperView('test-plugin-wrapper');
        }

        if ($keyed) {
            $group->key('details');
        }
        $document = new DOMDocument;
        @$document->loadHTML(Schema::make(Livewire::make())->components([$group])->toHtml());
        $query = new DOMXPath($document);

        expect($query->query('//sup')->length)->toBe(1)
            ->and($query->query('//sup')->item(0)->getAttribute('aria-hidden'))->toBe('true')
            ->and($query->query('//*[contains(text(), "(required)")]')->length)->toBe(1)
            ->and($query->query('//input[@aria-describedby]')->length)->toBe(0);

        foreach ($query->query('//*[@aria-labelledby]') as $control) {
            expect($query->query('//*[@id="' . $control->getAttribute('aria-labelledby') . '"]')->length)->toBe(1);
        }
    })->with([false, true])->with([false, true])->with([false, true]);

    it('renders a single error as `<p>` even when child uses `showAllValidationMessages()`', function (): void {
        $errors = new ViewErrorBag;
        $errors->put('default', new MessageBag([
            'data.email' => ['The email field is required.'],
        ]));

        view()->share('errors', $errors);

        try {
            $livewire = Livewire::make();

            Schema::make($livewire)
                ->statePath('data')
                ->components([
                    $group = FusedGroup::make()
                        ->components([
                            TextInput::make('email')->showAllValidationMessages(),
                        ]),
                ])
                ->fill();

            $html = $group->toHtml();

            expect($html)->toContain('fi-fo-field-wrp-error-message');
            expect($html)->not->toContain('fi-fo-field-wrp-error-list');
        } finally {
            view()->share('errors', new ViewErrorBag);
        }
    });

    it('renders every per-element error from a child using `showAllValidationMessages()`', function (Closure $makeField): void {
        $errors = new ViewErrorBag;
        $errors->put('default', new MessageBag([
            'data.choices.0' => ['The first choice is invalid.'],
            'data.choices.1' => ['The second choice is invalid.'],
        ]));

        view()->share('errors', $errors);

        try {
            $livewire = Livewire::make();

            Schema::make($livewire)
                ->statePath('data')
                ->components([
                    $group = FusedGroup::make()
                        ->components([
                            $makeField()
                                ->options(['alpha' => 'Alpha'])
                                ->showAllValidationMessages(),
                        ]),
                ])
                ->fill();

            expect($group->toHtml())
                ->toContain('The first choice is invalid.')
                ->toContain('The second choice is invalid.');
        } finally {
            view()->share('errors', new ViewErrorBag);
        }
    })->with([
        'checkbox list' => [fn (): CheckboxList => CheckboxList::make('choices')],
        'multiple toggle buttons' => [fn (): ToggleButtons => ToggleButtons::make('choices')->multiple()],
    ]);
});

class RenderFusedGroup extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state([])->components([FusedGroup::make()]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderFusedGroupWithLabel extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state([])->components([FusedGroup::make()->label('Contact Info')]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderFusedGroupWithClosureLabel extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state([])->components([FusedGroup::make()->label(static fn (): string => 'Dynamic')]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderFusedGroupWithHiddenLabel extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state([])->components([FusedGroup::make()->label('Hidden')->hiddenLabel()]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}
