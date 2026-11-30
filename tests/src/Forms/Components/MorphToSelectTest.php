<?php

namespace Filament\Tests\Forms\Components;

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\MorphToSelect;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\Enums\IntegerBackedEnum;
use Filament\Tests\Fixtures\Enums\StringBackedEnum;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\Fixtures\Models\Image;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\PostWithStringKey;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Livewire\Component;

use function Filament\Tests\livewire;

uses(TestCase::class);

it('can be instantiated', function (): void {
    $component = MorphToSelect::make('commentable');

    expect($component->getName())->toBe('commentable');
});

it('can set `types()`', function (): void {
    $component = MorphToSelect::make('commentable')
        ->types([
            MorphToSelect\Type::make(Post::class)->titleAttribute('title'),
            MorphToSelect\Type::make(User::class)->titleAttribute('name'),
        ]);
    $types = $component->getTypes();
    expect($types)->toHaveCount(2);
    expect(array_keys($types))->toBe([Post::class, User::class]);
});

it('can set `typeSelectToggleButtons()`', function (): void {
    $component = MorphToSelect::make('commentable');
    expect($component->hasTypeSelectToggleButtons())->toBeFalse();
    $component->typeSelectToggleButtons();
    expect($component->hasTypeSelectToggleButtons())->toBeTrue();
});

it('can set `typeSelectToggleButtons()` with a `Closure`', function (): void {
    $component = MorphToSelect::make('commentable')
        ->typeSelectToggleButtons(static fn (): bool => true);

    expect($component->hasTypeSelectToggleButtons())->toBeTrue();
});

it('has a default `optionsLimit()` of `50`', function (): void {
    $component = MorphToSelect::make('commentable');
    expect($component->getOptionsLimit())->toBe(50);
});

it('can set `optionsLimit()`', function (): void {
    $component = MorphToSelect::make('commentable')->optionsLimit(25);
    expect($component->getOptionsLimit())->toBe(25);
});

it('can set `optionsLimit()` with a `Closure`', function (): void {
    $component = MorphToSelect::make('commentable')
        ->optionsLimit(static fn (): int => 100);

    expect($component->getOptionsLimit())->toBe(100);
});

it('can set `required()`', function (): void {
    $component = MorphToSelect::make('commentable');
    expect($component->isRequired())->toBeFalse();
    $component->required();
    expect($component->isRequired())->toBeTrue();
});

it('can set `required()` with a `Closure`', function (): void {
    $component = MorphToSelect::make('commentable')
        ->required(static fn (): bool => true);

    expect($component->isRequired())->toBeTrue();
});

it('can set `modifyTypeSelectUsing()` callback', function (): void {
    $callback = static fn () => null;
    $component = MorphToSelect::make('commentable')->modifyTypeSelectUsing($callback);
    expect($component->getModifyTypeSelectUsingCallback())->toBe($callback);
});

it('can clear `modifyTypeSelectUsing()` with `null`', function (): void {
    $component = MorphToSelect::make('commentable')
        ->modifyTypeSelectUsing(static fn () => null)
        ->modifyTypeSelectUsing(null);

    expect($component->getModifyTypeSelectUsingCallback())->toBeNull();
});

it('can set `modifyKeySelectUsing()` callback', function (): void {
    $callback = static fn () => null;
    $component = MorphToSelect::make('commentable')->modifyKeySelectUsing($callback);
    expect($component->getModifyKeySelectUsingCallback())->toBe($callback);
});

it('can clear `modifyKeySelectUsing()` with `null`', function (): void {
    $component = MorphToSelect::make('commentable')
        ->modifyKeySelectUsing(static fn () => null)
        ->modifyKeySelectUsing(null);

    expect($component->getModifyKeySelectUsingCallback())->toBeNull();
});

it('throws `InvalidArgumentException` when name is blank', function (): void {
    MorphToSelect::make('');
})->throws(InvalidArgumentException::class);

describe('label auto-generation', function (): void {
    it('auto-generates label from kebab name', function (): void {
        $component = MorphToSelect::make('commentable-type');

        expect($component->getLabel())->toBe('Commentable type');
    });

    it('auto-generates label from underscored name', function (): void {
        $component = MorphToSelect::make('taggable_item');

        expect($component->getLabel())->toBe('Taggable item');
    });

    it('uses custom label over auto-generated', function (): void {
        $component = MorphToSelect::make('commentable')
            ->label('Custom Label');

        expect($component->getLabel())->toBe('Custom Label');
    });

    it('uses `Closure` label', function (): void {
        $component = MorphToSelect::make('commentable')
            ->label(static fn (): string => 'Dynamic Label');

        expect($component->getLabel())->toBe('Dynamic Label');
    });
});

describe('validation', function (): void {
    it('rejects an existing value excluded by `modifyOptionsQueryUsing()` on a `MorphTo` type', function (): void {
        $inScopePost = Post::factory()->create(['title' => 'Alpha Article']);
        $outOfScopePost = Post::factory()->create(['title' => 'Beta Article']);

        livewire(TestComponentWithMorphToSelectAndModifyQuery::class)
            ->fillForm([
                'imageable_type' => Post::class,
                'imageable_id' => (string) $inScopePost->id,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        livewire(TestComponentWithMorphToSelectAndModifyQuery::class)
            ->fillForm([
                'imageable_type' => Post::class,
                'imageable_id' => (string) $outOfScopePost->id,
            ])
            ->call('save')
            ->assertHasFormErrors(['imageable_id' => ['in']]);
    });

    it('rejects a relationship record whose canonical key differs from the submitted state', function (string $modifier, bool $usesCustomLabel): void {
        $allowed = Post::factory()->create(['title' => 'Allowed']);
        $excluded = Post::factory()->create(['title' => 'Excluded']);

        $schema = Schema::make(Livewire::make())
            ->model(Image::class)
            ->statePath('data')
            ->components([
                MorphToSelect::make('imageable')
                    ->types([
                        MorphToSelect\Type::make(Post::class)
                            ->titleAttribute('title')
                            ->modifyOptionsQueryUsing(match ($modifier) {
                                'orWhere' => static fn (Builder $query): Builder => $query->where('title', 'Missing')->orWhere('title', 'Allowed'),
                                'replacement' => static fn (): Builder => Post::query()->where('title', 'Allowed'),
                                'coercion' => null,
                            })
                            ->getOptionLabelFromRecordUsing($usesCustomLabel ? static fn (Post $record): string => "Post: {$record->title}" : null),
                    ]),
            ])
            ->fill(['imageable_type' => Post::class, 'imageable_id' => (string) $allowed->getKey()]);

        /** @var Select $select */
        $select = $schema->getComponent('imageable_id');

        expect($select->getOptionLabel(withDefault: false))->toBe($usesCustomLabel ? 'Post: Allowed' : 'Allowed');
        expect(validator(['imageable_id' => $select->getState()], ['imageable_id' => $select->getValidationRules()])->passes())->toBeTrue();

        $select->state($modifier === 'coercion' ? "0{$allowed->getKey()}" : (string) $excluded->getKey());

        $validator = validator(['imageable_id' => $select->getState()], ['imageable_id' => $select->getValidationRules()]);
        expect($validator->fails())->toBeTrue()
            ->and($validator->failed())->toHaveKey('imageable_id.In');
        expect($select->getOptionLabel(withDefault: false))->toBeNull();
    })->with(['orWhere', 'replacement', 'coercion'])->with([false, true]);

    it('can resolve and validate a relationship option with an enum-cast related key', function (bool $usesStringKey): void {
        $key = $usesStringKey ? 'one' : '1';
        Post::factory()->create(['title' => $key, 'json' => ['label' => 'News']]);
        $enumClass = $usesStringKey ? StringBackedEnum::class : IntegerBackedEnum::class;

        $schema = Schema::make(Livewire::make())
            ->model(Image::class)
            ->statePath('data')
            ->components([
                MorphToSelect::make('imageable')->types([
                    MorphToSelect\Type::make(PostWithStringKey::class)
                        ->titleAttribute('json->label')
                        ->modifyOptionsQueryUsing(static fn (Builder $query): Builder => $query
                            ->withCasts(['title' => $enumClass])
                            ->orWhere('title', $key)),
                ]),
            ])
            ->fill(['imageable_type' => PostWithStringKey::class, 'imageable_id' => $key]);

        $select = $schema->getComponent('imageable_id');

        expect($select->getOptionLabel(withDefault: false))->toBe('News');
        expect(validator(['imageable_id' => $select->getState()], ['imageable_id' => $select->getValidationRules()])->passes())->toBeTrue();

        $select->state($usesStringKey ? 'two' : '01');

        $validator = validator(['imageable_id' => $select->getState()], ['imageable_id' => $select->getValidationRules()]);
        expect($validator->fails())->toBeTrue()
            ->and($validator->failed())->toHaveKey('imageable_id.In');
        expect($select->getOptionLabel(withDefault: false))->toBeNull();
    })->with([false, true]);

    it('validates against a `modifyOptionsQueryUsing()` query that adds a join without an ambiguous column error', function (): void {
        $author = User::factory()->create();
        $post = Post::factory()->count(2)
            ->create(['title' => 'Alpha Article', 'author_id' => $author->getKey()])
            ->firstWhere('id', '!=', $author->getKey());

        livewire(TestComponentWithMorphToSelectAndJoinQuery::class)
            ->fillForm([
                'imageable_type' => Post::class,
                'imageable_id' => (string) $post->id,
            ])
            ->call('save')
            ->assertHasNoFormErrors();
    });
});

it('can add an item to a live `Repeater` that contains a `MorphToSelect`', function (): void {
    livewire(TestComponentWithMorphToSelectInLiveRepeater::class)
        ->callAction(TestAction::make('add')->schemaComponent('items'))
        ->assertSchemaStateSet(function (array $state): array {
            expect($state['items'])->toHaveCount(2);

            return [];
        });
});

class TestComponentWithMorphToSelectAndJoinQuery extends Component implements HasActions, HasSchemas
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
                MorphToSelect::make('imageable')
                    ->types([
                        MorphToSelect\Type::make(Post::class)
                            ->titleAttribute('title')
                            ->modifyOptionsQueryUsing(fn ($query) => $query->join('users', 'users.id', '=', 'posts.author_id')->select('posts.*')),
                    ]),
            ])
            ->model(Image::class)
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

class TestComponentWithMorphToSelectAndModifyQuery extends Component implements HasActions, HasSchemas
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
                MorphToSelect::make('imageable')
                    ->types([
                        MorphToSelect\Type::make(Post::class)
                            ->titleAttribute('title')
                            ->modifyOptionsQueryUsing(fn ($query) => $query->where('title', 'like', 'Alpha%')),
                    ])
                    ->preload(),
            ])
            ->model(Image::class)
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

class TestComponentWithMorphToSelectInLiveRepeater extends Component implements HasActions, HasSchemas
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
                Repeater::make('items')
                    ->live()
                    ->schema([
                        MorphToSelect::make('imageable')
                            ->model(Image::class)
                            ->types([
                                MorphToSelect\Type::make(Post::class)->titleAttribute('title'),
                                MorphToSelect\Type::make(User::class)->titleAttribute('name'),
                            ]),
                    ]),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}
