<?php

namespace Filament\Tests\Forms\Components;

use Filament\Forms\Components\TagsInput;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;

use function Filament\Tests\livewire;

uses(TestCase::class);

beforeEach(function (): void {
    Artisan::call('filament:assets');
});

describe('`separator()`', function (): void {
    it('uses `","` when calling `separator()` without an argument', function (): void {
        $input = TagsInput::make('tags')
            ->separator();

        expect($input->getSeparator())->toBe(',');
    });

    it('can set `separator()`', function (): void {
        $input = TagsInput::make('tags');

        expect($input->getSeparator())->toBeNull();

        $input->separator(',');

        expect($input->getSeparator())->toBe(',');
    });

    it('can set `separator()` with a `Closure`', function (): void {
        $input = TagsInput::make('tags')
            ->separator(static fn (): string => ';');

        expect($input->getSeparator())->toBe(';');
    });

    it('can clear `separator()` with `null`', function (): void {
        $input = TagsInput::make('tags')
            ->separator(',')
            ->separator(null);

        expect($input->getSeparator())->toBeNull();
    });
});

describe('`splitKeys()`', function (): void {
    it('defaults `getSplitKeys()` to empty array', function (): void {
        $input = TagsInput::make('tags');

        expect($input->getSplitKeys())->toBe([]);
    });

    it('can set `splitKeys()`', function (): void {
        $input = TagsInput::make('tags')
            ->splitKeys(['Tab', ',']);

        expect($input->getSplitKeys())->toBe(['Tab', ',']);
    });

    it('can set `splitKeys()` with a `Closure`', function (): void {
        $input = TagsInput::make('tags')
            ->splitKeys(static fn (): array => ['Enter', 'Tab']);

        expect($input->getSplitKeys())->toBe(['Enter', 'Tab']);
    });
});

describe('`suggestions()`', function (): void {
    it('defaults `getSuggestions()` to empty array', function (): void {
        $input = TagsInput::make('tags');

        expect($input->getSuggestions())->toBe([]);
    });

    it('can set `suggestions()`', function (): void {
        $input = TagsInput::make('tags')
            ->suggestions(['PHP', 'Laravel', 'Filament']);

        expect($input->getSuggestions())->toBe(['PHP', 'Laravel', 'Filament']);
    });

    it('can set `suggestions()` with an `Arrayable`', function (): void {
        $input = TagsInput::make('tags')
            ->suggestions(collect(['X', 'Y', 'Z']));

        expect($input->getSuggestions())->toBe(['X', 'Y', 'Z']);
    });

    it('can set `suggestions()` with a `Closure`', function (): void {
        $input = TagsInput::make('tags')
            ->suggestions(static fn (): array => ['A', 'B', 'C']);

        expect($input->getSuggestions())->toBe(['A', 'B', 'C']);
    });
});

describe('`reorderable()`', function (): void {
    it('can set `reorderable()`', function (): void {
        $input = TagsInput::make('tags');

        expect($input->isReorderable())->toBeFalse();

        $input->reorderable();

        expect($input->isReorderable())->toBeTrue();
    });

    it('can set `reorderable()` with a `Closure`', function (): void {
        $input = TagsInput::make('tags')
            ->reorderable(static fn (): bool => true);

        expect($input->isReorderable())->toBeTrue();
    });
});

describe('`tagPrefix()`', function (): void {
    it('can set `tagPrefix()`', function (): void {
        $input = TagsInput::make('tags');

        expect($input->getTagPrefix())->toBeNull();

        $input->tagPrefix('#');

        expect($input->getTagPrefix())->toBe('#');
    });

    it('can set `tagPrefix()` with a `Closure`', function (): void {
        $input = TagsInput::make('tags')
            ->tagPrefix(static fn (): string => '@');

        expect($input->getTagPrefix())->toBe('@');
    });
});

describe('`tagSuffix()`', function (): void {
    it('can set `tagSuffix()`', function (): void {
        $input = TagsInput::make('tags');

        expect($input->getTagSuffix())->toBeNull();

        $input->tagSuffix('!');

        expect($input->getTagSuffix())->toBe('!');
    });

    it('can set `tagSuffix()` with a `Closure`', function (): void {
        $input = TagsInput::make('tags')
            ->tagSuffix(static fn (): string => '…');

        expect($input->getTagSuffix())->toBe('…');
    });
});

describe('state hydration', function (): void {
    it('splits serialized tags before evaluating `trim()` conditions', function (string $state, string $separator, array $rawTags, array $trimmedTags, string $submitted): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $field = TagsInput::make('tags')
                    ->separator($separator)
                    ->trim(static fn (array $state): bool => count($state) > 0),
            ])
            ->fill(['tags' => $state]);

        expect($schema->getRawState()['tags'])->toBe($rawTags)
            ->and($field->getState())->toBe($trimmedTags)
            ->and($schema->getState()['tags'])->toBe($submitted);
    })->with([
        [' | alpha | ', ' | ', ['alpha'], ['alpha'], 'alpha'],
        [' alpha , beta ', ',', [' alpha ', ' beta '], ['alpha', 'beta'], 'alpha,beta'],
    ]);

    it('keeps array state as-is, including blank values', function (): void {
        $livewire = Livewire::make();
        $state = [1 => '', 3 => ' ', 5 => '0', 7 => 'one'];

        Schema::make($livewire)
            ->statePath('data')
            ->components([
                TagsInput::make('tags')->separator(','),
            ])
            ->fill(['tags' => $state]);

        expect($livewire->data['tags'])->toBe($state);
    });

    it('splits string state by separator and removes blank tags during hydration', function (string $state, string $separator, array $expected): void {
        $livewire = Livewire::make();

        Schema::make($livewire)
            ->statePath('data')
            ->components([
                TagsInput::make('tags')->separator($separator),
            ])
            ->fill(['tags' => $state]);

        expect($livewire->data['tags'])->toBe($expected);
    })->with([
        'repeated, leading, and trailing separators preserve `0`' => [',alpha,,0,beta,', ',', ['alpha', '0', 'beta']],
        'whitespace-only tags are blank without trimming nonblank tags' => [" alpha , ,\t\n, 0 , beta ", ',', [' alpha ', ' 0 ', ' beta ']],
        'custom multi-character separator is treated literally' => ['||alpha||||0||beta||', '||', ['alpha', '0', 'beta']],
        'separator regex characters are treated literally' => ['.*alpha.*.*0.*beta.*', '.*', ['alpha', '0', 'beta']],
    ]);

    it('sets empty array when string state is blank with separator', function (?string $state): void {
        $livewire = Livewire::make();

        Schema::make($livewire)
            ->statePath('data')
            ->components([
                TagsInput::make('tags')->separator(','),
            ])
            ->fill(['tags' => $state]);

        expect($livewire->data['tags'])->toBe([]);
    })->with([
        'null' => [null],
        'empty string' => [''],
        'whitespace-only string' => [" \t\n"],
        'separators only' => [',,,'],
    ]);

    it('sets empty array when no separator and state is string', function (): void {
        $livewire = Livewire::make();

        Schema::make($livewire)
            ->statePath('data')
            ->components([
                TagsInput::make('tags'),
            ])
            ->fill(['tags' => 'some string']);

        expect($livewire->data['tags'])->toBe([]);
    });
});

describe('validation', function (): void {
    it('accepts arrays and optional empty state', function (mixed $state): void {
        $schema = Schema::make(Livewire::make()->data(['tags' => $state]))
            ->statePath('data')
            ->components([
                TagsInput::make('tags')->nestedRecursiveRules(['string', 'in:one,two']),
            ]);

        expect($schema->validate())->toBe(['data' => ['tags' => $state]]);
    })->with([[['one', 'two']], [[]], [null], ['']]);

    it('validates each tag with `nestedRecursiveRules()`', function (array $state, string $invalidStatePath): void {
        $schema = Schema::make(Livewire::make()->data(['tags' => $state]))
            ->statePath('data')
            ->components([
                TagsInput::make('tags')->nestedRecursiveRules(['in:one,two']),
            ]);

        try {
            $schema->validate();
        } catch (ValidationException $exception) {
            expect($exception->validator->failed())->toBe([$invalidStatePath => ['In' => ['one', 'two']]]);

            return;
        }

        $this->fail('Invalid tag passed nested validation.');
    })->with([
        [['invalid', 'two'], 'data.tags.0'],
        [['one', 'invalid'], 'data.tags.1'],
    ]);

    it('rejects non-array state', function (mixed $state, ?string $separator): void {
        $schema = Schema::make(Livewire::make()->data(['tags' => $state]))
            ->statePath('data')
            ->components([
                TagsInput::make('tags')->separator($separator),
            ]);

        try {
            $schema->validate();
        } catch (ValidationException $exception) {
            expect($exception->validator->failed()['data.tags'])->toHaveKey('Array');

            return;
        }

        $this->fail('Non-array tags input state passed validation.');
    })->with(['one', '["one"]', 7, true, false])
        ->with([null, ',']);
});

describe('state dehydration', function (): void {
    it('validates hydrated arrays before dehydrating with `separator()`', function (?string $state, string $separator, array $hydratedState, string $dehydratedState): void {
        $schema = Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                TagsInput::make('tags')
                    ->separator($separator)
                    ->nestedRecursiveRules(['in:one,two']),
            ])
            ->fill(['tags' => $state]);

        expect($livewire->getData())->toBe(['tags' => $hydratedState])
            ->and($schema->validate())->toBe(['data' => ['tags' => $hydratedState]])
            ->and($schema->getState())->toBe(['tags' => $dehydratedState]);
    })->with([
        ['one,two', ',', ['one', 'two'], 'one,two'],
        ['two | one', ' | ', ['two', 'one'], 'two | one'],
        ['', ',', [], ''],
        [null, ',', [], ''],
    ]);

    it('joins array values without trimming the separator or filtering blanks', function (array $state, string $separator, string $expected, bool $shouldTrim = false): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                TagsInput::make('tags')->trim($shouldTrim)->separator($separator),
            ])
            ->fill(['tags' => $state]);

        expect($schema->getState())->toBe(['tags' => $expected]);
    })->with([
        'empty state' => [[], ',', ''],
        'blank and `0` array values' => [['alpha', '', '0', ''], ',', 'alpha,,0,'],
        'custom multi-character separator' => [['alpha', '0', 'beta'], '||', 'alpha||0||beta'],
        'separator regex characters' => [['alpha', '0', 'beta'], '.*', 'alpha.*0.*beta'],
        'untrimmed values' => [[' alpha ', ' beta '], ',', ' alpha , beta '],
        'blank final tag with padded separator' => [[' alpha ', '　'], ' | ', 'alpha | ', true],
        'blank first tag with padded separator' => [[' ', ' beta '], ' | ', ' | beta', true],
    ]);

    it('does not trim tags returned by dehydration callbacks', function (): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                TagsInput::make('tags')
                    ->trim()
                    ->dehydrateStateUsing(static fn (array $state): array => [...$state, ' beta ']),
            ])
            ->fill(['tags' => [' alpha ']]);

        expect($schema->getState())->toBe(['tags' => ['alpha', ' beta ']])
            ->and($schema->getRawState()['tags'])->toBe([' alpha ']);
    });
});

describe('state', function (): void {
    it('rejects nested array tags', function (): void {
        $schema = Schema::make(Livewire::make()->data(['tags' => ['alpha', ['beta']]]))
            ->statePath('data')
            ->components([
                TagsInput::make('tags'),
            ]);

        expect(fn () => $schema->getState())->toThrow(ValidationException::class);
    });

    it('exposes trimmed tags without changing raw array values', function (): void {
        $rawTags = ['first' => '　alpha　', 'second' => ' beta ', 'number' => 123, 'null' => null, 'boolean' => true];
        $expectedTags = ['first' => 'alpha', 'second' => 'beta', 'number' => 123, 'null' => null, 'boolean' => true];
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([$tags = TagsInput::make('tags')->trim()])
            ->fill(['tags' => $rawTags]);

        expect($tags->getState())->toBe($expectedTags)
            ->and($tags->makeGetUtility()('tags'))->toBe($expectedTags)
            ->and($schema->getRawState()['tags'])->toBe($rawTags)
            ->and($schema->getState()['tags'])->toBe($expectedTags);
    });

    it('can trim whitespace from `TagsInput` array values', function (mixed $input, mixed $expected): void {
        livewire(TestComponentWithTagsInputTrim::class)
            ->fillForm(['tags' => $input])
            ->call('save')
            ->assertSet('data.tags', $expected);
    })->with([
        [['  tag1  ', '  tag2  ', 'tag3'], ['tag1', 'tag2', 'tag3']],
        [['tag1', 'tag2', 'tag3'], ['tag1', 'tag2', 'tag3']],
        [null, null],
        [[], []],
        [['  tag1  ', 123, '  tag2  '], ['tag1', 123, 'tag2']],
        [["\t tag1 \n", "\n tag2 \t"], ['tag1', 'tag2']],
        [['　tag1　', '　tag2　'], ['tag1', 'tag2']],
        [[" \t　tag1　\n ", "　 tag2\t "], ['tag1', 'tag2']],
        [['   ', "\t\n　"], ['', '']],
        [['  tag1  ', null, true, '　tag2　'], ['tag1', null, true, 'tag2']],
    ]);

    it('can strip characters from `TagsInput` array values', function (mixed $input, mixed $expected): void {
        livewire(TestComponentWithTagsInputStripCharacters::class)
            ->fillForm(['tags' => $input])
            ->call('save')
            ->assertSet('data.tags', $expected);
    })->with([
        [['tag,1', 'tag.2', 'tag3'], ['tag1', 'tag2', 'tag3']],
        [['tag1', 'tag2', 'tag3'], ['tag1', 'tag2', 'tag3']],
        [null, null],
        [[], []],
    ]);
});

describe('rendering', function (): void {
    it('can render with `splitKeys()`', function (): void {
        livewire(RenderTagsInputWithSplitKeys::class)->assertSuccessful();
    });

    it('can render with `splitKeys()` set via `Closure`', function (): void {
        livewire(RenderTagsInputWithClosureSplitKeys::class)->assertSuccessful();
    });

    it('can render with `suggestions()`', function (): void {
        livewire(RenderTagsInputWithSuggestions::class)->assertSuccessful();
    });

    it('can render with `suggestions()` set via `Closure`', function (): void {
        livewire(RenderTagsInputWithClosureSuggestions::class)->assertSuccessful();
    });

    it('can render with `suggestions()` from `Arrayable`', function (): void {
        livewire(RenderTagsInputWithArrayableSuggestions::class)->assertSuccessful();
    });

    it('can render with `reorderable()`', function (): void {
        livewire(RenderTagsInputWithReorderable::class)->assertSuccessful();
    });

    it('can render with `reorderable()` set via `Closure`', function (): void {
        livewire(RenderTagsInputWithClosureReorderable::class)->assertSuccessful();
    });

    it('can render with `tagPrefix()`', function (): void {
        livewire(RenderTagsInputWithTagPrefix::class)->assertSuccessful();
    });

    it('can render with `tagPrefix()` set via `Closure`', function (): void {
        livewire(RenderTagsInputWithClosureTagPrefix::class)->assertSuccessful();
    });

    it('can render with `tagSuffix()`', function (): void {
        livewire(RenderTagsInputWithTagSuffix::class)->assertSuccessful();
    });

    it('can render with `tagSuffix()` set via `Closure`', function (): void {
        livewire(RenderTagsInputWithClosureTagSuffix::class)->assertSuccessful();
    });

    it('can render with `placeholder()`', function (): void {
        livewire(RenderTagsInputWithPlaceholder::class)->assertSuccessful();
    });
});

describe('browser interactions', function (): void {
    it('can add and remove tags in the browser', function (): void {
        $this->actingAs(User::factory()->create());

        visit('/tags-input-browser-test')
            ->assertCount('[data-testid="separator-tags"] button[aria-label]', 2)
            ->assertPresent(':nth-match([data-testid="separator-tags"] button[aria-label], 1)[aria-label$=": alpha"]')
            ->assertPresent(':nth-match([data-testid="separator-tags"] button[aria-label], 2)[aria-label$=": 0"]')
            ->assertDontSee('MyNewTag')
            ->type('[data-testid="basic-tags"] input', 'MyNewTag')
            ->keys('[data-testid="basic-tags"] input', 'Enter')
            ->assertSee('MyNewTag')
            ->click('[data-testid="basic-tags"] button[aria-label]')
            ->assertNotPresent('[data-testid="basic-tags"] button[aria-label]') // The live region briefly announces the removal, so assert on the removal button instead of the page text.
            ->type('[data-testid="basic-tags"] input', 'alpha')
            ->keys('[data-testid="basic-tags"] input', ',', ',')
            ->type('[data-testid="basic-tags"] input', '0')
            ->keys('[data-testid="basic-tags"] input', ',')
            ->assertCount('[data-testid="basic-tags"] button[aria-label]', 2)
            ->assertPresent(':nth-match([data-testid="basic-tags"] button[aria-label], 1)[aria-label$=": alpha"]')
            ->assertPresent(':nth-match([data-testid="basic-tags"] button[aria-label], 2)[aria-label$=": 0"]')
            ->type('[data-testid="basic-tags"] input', '50% off $&')
            ->keys('[data-testid="basic-tags"] input', 'Enter')
            ->assertSee('50% off $&')
            // `$` sequences in a tag must not be treated as `String.replace()` substitution patterns in the live region announcement.
            ->assertSeeIn('[data-testid="basic-tags"] [aria-live="polite"]', '50% off $&')
            ->assertNoSmoke()
            ->assertNoAccessibilityIssues();

        visit('/tags-input-browser-test')
            ->inDarkMode()
            ->assertNoAccessibilityIssues();
    });
});

class TestComponentWithTagsInputTrim extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TagsInput::make('tags')
                    ->trim(),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->data = $this->form->getState();
    }
}

class TestComponentWithTagsInputStripCharacters extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TagsInput::make('tags')
                    ->stripCharacters([',', '.']),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->data = $this->form->getState();
    }
}

class TagsInputWithSeparator extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TagsInput::make('tags')->separator(','),
            ])
            ->statePath('data');
    }
}

class RenderTagsInputWithSplitKeys extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TagsInput::make('tags')->splitKeys(['Tab', ','])])->statePath('data');
    }
}

class RenderTagsInputWithClosureSplitKeys extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TagsInput::make('tags')->splitKeys(static fn (): array => ['Enter', 'Tab'])])->statePath('data');
    }
}

class RenderTagsInputWithSuggestions extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TagsInput::make('tags')->suggestions(['PHP', 'Laravel', 'Filament'])])->statePath('data');
    }
}

class RenderTagsInputWithClosureSuggestions extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TagsInput::make('tags')->suggestions(static fn (): array => ['A', 'B', 'C'])])->statePath('data');
    }
}

class RenderTagsInputWithArrayableSuggestions extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TagsInput::make('tags')->suggestions(collect(['X', 'Y', 'Z']))])->statePath('data');
    }
}

class RenderTagsInputWithReorderable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TagsInput::make('tags')->reorderable()])->statePath('data');
    }
}

class RenderTagsInputWithClosureReorderable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TagsInput::make('tags')->reorderable(static fn (): bool => true)])->statePath('data');
    }
}

class RenderTagsInputWithTagPrefix extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TagsInput::make('tags')->tagPrefix('#')])->statePath('data');
    }
}

class RenderTagsInputWithClosureTagPrefix extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TagsInput::make('tags')->tagPrefix(static fn (): string => '@')])->statePath('data');
    }
}

class RenderTagsInputWithTagSuffix extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TagsInput::make('tags')->tagSuffix('!')])->statePath('data');
    }
}

class RenderTagsInputWithClosureTagSuffix extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TagsInput::make('tags')->tagSuffix(static fn (): string => '…')])->statePath('data');
    }
}

class RenderTagsInputWithPlaceholder extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TagsInput::make('tags')->placeholder('Add a tag...')])->statePath('data');
    }
}
