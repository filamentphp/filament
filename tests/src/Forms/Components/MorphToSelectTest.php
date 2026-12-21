<?php

namespace Filament\Tests\Forms\Components;

use Closure;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\MorphToSelect;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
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
use Illuminate\Database\Eloquent\Relations\Relation;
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

it('uses backing values for automatic enum-cast morph labels', function (): void {
    $post = Post::factory()->create(['title' => 'two']);
    $type = MorphToSelect\Type::make(Post::class)
        ->titleAttribute('title')
        ->modifyOptionsQueryUsing(static fn (Builder $query): Builder => $query->withCasts(['title' => StringBackedEnum::class]));
    $select = Select::make('imageable_id')->preload()->searchable()
        ->options($type->getOptionsUsing)
        ->getSearchResultsUsing($type->getSearchResultsUsing)
        ->getOptionLabelUsing($type->getOptionLabelUsing);
    Schema::make(Livewire::make())->model(Image::class)->statePath('data')->components([$select])
        ->fill(['imageable_id' => $post->getKey()]);

    expect($select->getOptionLabel())->toBe('two')
        ->and($select->getOptions())->toBe([$post->getKey() => 'two'])
        ->and($select->getSearchResults('two'))->toBe([$post->getKey() => 'two']);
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

    it('validates the key against the stored type when the type select is not saved', function (string $modifier): void {
        $allowedPost = Post::factory()->create(['title' => 'Allowed']);
        $otherAllowedPost = Post::factory()->create(['title' => 'Allowed']);
        $excludedPost = Post::factory()->create(['title' => 'Excluded']);
        // Each post has an author, so every post ID is also a user ID.
        $image = Image::factory()->create(['imageable_type' => Post::class, 'imageable_id' => $allowedPost->getKey()]);

        TestComponentWithMorphToSelectForRecord::$configureMorphToSelectUsing = static fn (MorphToSelect $morphToSelect): MorphToSelect => $morphToSelect
            ->types([
                MorphToSelect\Type::make(Post::class)
                    ->titleAttribute('title')
                    ->modifyOptionsQueryUsing(static fn (Builder $query): Builder => $query->where('title', 'Allowed')),
                MorphToSelect\Type::make(User::class)->titleAttribute('name'),
            ])
            ->modifyTypeSelectUsing(static fn (Select $select): Select => match ($modifier) {
                'disabled' => $select->disabled(),
                'hidden' => $select->hidden(),
                'not saved' => $select->saved(false),
            });

        livewire(TestComponentWithMorphToSelectForRecord::class, ['image' => $image])
            ->set('data', ['imageable_type' => User::class, 'imageable_id' => (string) $excludedPost->getKey()])
            ->call('save')
            ->assertHasFormErrors(['imageable_id' => ['in']]);

        livewire(TestComponentWithMorphToSelectForRecord::class, ['image' => $image])
            ->set('data.imageable_id', (string) $otherAllowedPost->getKey())
            ->call('save')
            ->assertHasNoFormErrors();

        expect($image->refresh())
            ->imageable_type->toBe(Post::class)
            ->and((string) $image->imageable_id)->toBe((string) $otherAllowedPost->getKey());
    })->with(['disabled', 'hidden', 'not saved']);

    it("applies the stored type's `modifyKeySelectUsing()` when the type select is not saved", function (bool $isBuiltBeforeUpdate): void {
        $post = Post::factory()->create(['is_published' => true]);
        $unpublishedPost = Post::factory()->create(['is_published' => false]);
        // Each post has an author, so every post ID is also a user ID.
        $image = Image::factory()->create(['imageable_type' => Post::class, 'imageable_id' => $post->getKey()]);

        TestComponentWithMorphToSelectForRecord::$configureMorphToSelectUsing = static fn (MorphToSelect $morphToSelect): MorphToSelect => $morphToSelect
            ->types([
                MorphToSelect\Type::make(Post::class)
                    ->titleAttribute('title')
                    ->modifyKeySelectUsing(static fn (Select $select): Select => $select
                        ->disableOptionWhen(static fn (mixed $value): bool => ! Post::query()->whereKey($value)->where('is_published', true)->exists())),
                MorphToSelect\Type::make(User::class)->titleAttribute('name'),
            ])
            // When built before the update, the type select stays saved until the update sets
            // `data.locked`, after the child schema was built.
            ->modifyTypeSelectUsing(static fn (Select $select): Select => $select->disabled(static fn (Get $get): bool => (! $isBuiltBeforeUpdate) || $get('locked')));

        $livewire = livewire(TestComponentWithMorphToSelectForRecord::class, ['image' => $image]);

        if ($isBuiltBeforeUpdate) {
            $livewire
                ->set('data.imageable_type', User::class)
                ->set('mountedActions', [['name' => 'missing', 'arguments' => [], 'context' => ['schemaComponent' => 'form.missing']]]);
        }

        $livewire
            ->update(
                calls: [['method' => 'save', 'params' => [], 'path' => '']],
                updates: ['data' => ['locked' => true, 'imageable_type' => User::class, 'imageable_id' => (string) $unpublishedPost->getKey()]],
            )
            ->assertHasFormErrors(['imageable_id' => ['in']]);

        expect($image->refresh())
            ->imageable_type->toBe(Post::class)
            ->and((string) $image->imageable_id)->toBe((string) $post->getKey());
    })->with(['built after the update' => false, 'built before the update' => true]);

    it('resolves the key for the default of a type select that is not saved when no type is stored', function (): void {
        $allowedPost = Post::factory()->create(['title' => 'Allowed']);
        $excludedPost = Post::factory()->create(['title' => 'Excluded']);
        // Each post has an author, so every post ID is also a user ID.

        TestComponentWithMorphToSelectForRecord::$configureMorphToSelectUsing = static fn (MorphToSelect $morphToSelect): MorphToSelect => $morphToSelect
            ->types([
                MorphToSelect\Type::make(Post::class)
                    ->titleAttribute('title')
                    ->modifyOptionsQueryUsing(static fn (Builder $query): Builder => $query->where('title', 'Allowed')),
                MorphToSelect\Type::make(User::class)->titleAttribute('name'),
            ])
            ->modifyTypeSelectUsing(static fn (Select $select): Select => $select->default(Post::class)->disabled());

        // Without a record, the type select's default is used.
        livewire(TestComponentWithMorphToSelectForRecord::class)
            ->set('data', ['imageable_type' => User::class, 'imageable_id' => (string) $excludedPost->getKey()])
            ->call('save')
            ->assertHasFormErrors(['imageable_id' => ['in']]);

        livewire(TestComponentWithMorphToSelectForRecord::class)
            ->set('data.imageable_id', (string) $allowedPost->getKey())
            ->call('save')
            ->assertHasNoFormErrors();

        // The type select is not saved, so the type is left for the page to fill in.
        $image = Image::query()->sole();

        expect($image)
            ->imageable_type->toBeNull()
            ->and((string) $image->imageable_id)->toBe((string) $allowedPost->getKey());

        // With a record that has no type, the key is not saved.
        $image = Image::factory()->create();

        livewire(TestComponentWithMorphToSelectForRecord::class, ['image' => $image])
            ->set('data', ['imageable_type' => Post::class, 'imageable_id' => (string) $allowedPost->getKey()])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($image->refresh())
            ->imageable_type->toBeNull()
            ->imageable_id->toBeNull();
    });

    it('can change the key when the types use numeric morph aliases', function (): void {
        $morphMap = Relation::morphMap();
        Relation::morphMap(['1' => Post::class, '2' => User::class]);

        try {
            $post = Post::factory()->create();
            $otherPost = Post::factory()->create();
            $image = Image::factory()->create(['imageable_type' => '1', 'imageable_id' => $post->getKey()]);

            TestComponentWithMorphToSelectForRecord::$configureMorphToSelectUsing = static fn (MorphToSelect $morphToSelect): MorphToSelect => $morphToSelect
                ->types([
                    MorphToSelect\Type::make(Post::class)->titleAttribute('title'),
                    MorphToSelect\Type::make(User::class)->titleAttribute('name'),
                ]);

            livewire(TestComponentWithMorphToSelectForRecord::class, ['image' => $image])
                ->set('data.imageable_id', (string) $otherPost->getKey())
                ->call('save')
                ->assertHasNoFormErrors();

            expect($image->refresh())
                ->imageable_type->toBe('1')
                ->and((string) $image->imageable_id)->toBe((string) $otherPost->getKey());
        } finally {
            Relation::$morphMap = $morphMap;
        }
    });

    it('keeps the stored type when the key select is not saved', function (?string $type, string $rule): void {
        $post = Post::factory()->create();
        $image = Image::factory()->create(['imageable_type' => Post::class, 'imageable_id' => $post->getKey()]);

        TestComponentWithMorphToSelectForRecord::$configureMorphToSelectUsing = static fn (MorphToSelect $morphToSelect): MorphToSelect => $morphToSelect
            ->types([
                MorphToSelect\Type::make(Post::class)->titleAttribute('title'),
                MorphToSelect\Type::make(User::class)->titleAttribute('name'),
            ])
            ->modifyKeySelectUsing(static fn (Select $select): Select => $select->disabled());

        livewire(TestComponentWithMorphToSelectForRecord::class, ['image' => $image])
            ->set('data', ['imageable_type' => $type, 'imageable_id' => (string) $post->getKey()])
            ->call('save')
            ->assertHasFormErrors(['imageable_type' => [$rule]]);

        expect($image->refresh())
            ->imageable_type->toBe(Post::class)
            ->and((string) $image->imageable_id)->toBe((string) $post->getKey());
    })->with(['changed' => [User::class, 'in'], 'cleared' => [null, 'required']]);

    it('does not save a key select hidden with `modifyKeySelectUsing()`', function (bool $isPerType): void {
        $post = Post::factory()->create();
        $otherPost = Post::factory()->create();
        $image = Image::factory()->create(['imageable_type' => Post::class, 'imageable_id' => $post->getKey()]);

        $hideKeySelect = static fn (Select $select): Select => $select->visible(false);

        TestComponentWithMorphToSelectForRecord::$configureMorphToSelectUsing = static fn (MorphToSelect $morphToSelect): MorphToSelect => $morphToSelect
            ->types([
                MorphToSelect\Type::make(Post::class)
                    ->titleAttribute('title')
                    ->modifyKeySelectUsing($isPerType ? $hideKeySelect : null),
            ])
            ->modifyKeySelectUsing($isPerType ? null : $hideKeySelect);

        livewire(TestComponentWithMorphToSelectForRecord::class, ['image' => $image])
            ->set('data.imageable_id', (string) $otherPost->getKey())
            ->call('save')
            ->assertHasNoFormErrors();

        expect($image->refresh())
            ->imageable_type->toBe(Post::class)
            ->and((string) $image->imageable_id)->toBe((string) $post->getKey());
    })->with(['component' => false, 'type' => true]);

    it('saves a cleared key when the type is cleared', function (): void {
        $post = Post::factory()->create();
        $image = Image::factory()->create(['imageable_type' => Post::class, 'imageable_id' => $post->getKey()]);

        TestComponentWithMorphToSelectForRecord::$configureMorphToSelectUsing = static fn (MorphToSelect $morphToSelect): MorphToSelect => $morphToSelect
            ->types([
                MorphToSelect\Type::make(Post::class)->titleAttribute('title'),
            ]);

        livewire(TestComponentWithMorphToSelectForRecord::class, ['image' => $image])
            ->set('data.imageable_type', null)
            ->call('save')
            ->assertHasNoFormErrors();

        expect($image->refresh())
            ->imageable_type->toBeNull()
            ->imageable_id->toBeNull();
    });

    it("applies the selected type's `modifyKeySelectUsing()`", function (bool $hasStatePath): void {
        $user = User::factory()->create();
        $publishedPost = Post::factory()->create(['is_published' => true]);
        $unpublishedPost = Post::factory()->create(['is_published' => false]);

        if ($hasStatePath) {
            // The child schema is built for the stored `User` type before the update.
            $image = Image::factory()->create(['imageable_type' => User::class, 'imageable_id' => $user->getKey()]);
            $storedImage = $image->refresh()->only(['imageable_type', 'imageable_id']);

            TestComponentWithMorphToSelectForRecord::$configureMorphToSelectUsing = static fn (MorphToSelect $morphToSelect): MorphToSelect => $morphToSelect
                ->types([
                    MorphToSelect\Type::make(User::class)->titleAttribute('name'),
                    MorphToSelect\Type::make(Post::class)
                        ->titleAttribute('title')
                        ->modifyKeySelectUsing(static fn (Select $select): Select => $select
                            ->disableOptionWhen(static fn (mixed $value): bool => ! Post::query()->whereKey($value)->where('is_published', true)->exists())),
                ]);

            livewire(TestComponentWithMorphToSelectForRecord::class, ['image' => $image])
                ->set('mountedActions', [['name' => 'missing', 'arguments' => [], 'context' => ['schemaComponent' => 'form.missing']]])
                ->update(
                    calls: [['method' => 'save', 'params' => [], 'path' => '']],
                    updates: ['data' => ['imageable_type' => Post::class, 'imageable_id' => (string) $unpublishedPost->getKey()]],
                )
                ->assertHasFormErrors(['imageable_id' => ['in']]);
        } else {
            $image = Image::factory()->create(['imageable_type' => Post::class, 'imageable_id' => $publishedPost->getKey()]);
            $storedImage = $image->refresh()->only(['imageable_type', 'imageable_id']);

            livewire(TestComponentWithMorphToSelectWithoutStatePath::class, ['image' => $image])
                ->set('imageable_id', (string) $unpublishedPost->getKey())
                ->call('save')
                ->assertHasFormErrors(['imageable_id' => ['in']]);
        }

        expect($image->refresh()->only(['imageable_type', 'imageable_id']))->toBe($storedImage);
    })->with(['with a state path' => true, 'without a state path' => false]);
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

class TestComponentWithMorphToSelectForRecord extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public static ?Closure $configureMorphToSelectUsing = null;

    public ?Image $image = null;

    public $data = [];

    public function mount(): void
    {
        $this->form->fill($this->image?->attributesToArray());
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                (static::$configureMorphToSelectUsing)(MorphToSelect::make('imageable')),
            ])
            ->model($this->image ?? Image::class)
            ->statePath('data');
    }

    public function save(): void
    {
        if ($this->image instanceof Image) {
            $this->image->update($this->form->getState());

            return;
        }

        Image::factory()->create($this->form->getState());
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class TestComponentWithMorphToSelectWithoutStatePath extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public Image $image;

    public ?string $imageable_type = null;

    public $imageable_id;

    public function mount(): void
    {
        $this->form->fill($this->image->only(['imageable_type', 'imageable_id']));
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                MorphToSelect::make('imageable')
                    ->types([
                        MorphToSelect\Type::make(Post::class)
                            ->titleAttribute('title')
                            ->modifyKeySelectUsing(static fn (Select $select): Select => $select
                                ->disableOptionWhen(static fn (mixed $value): bool => ! Post::query()->whereKey($value)->where('is_published', true)->exists())),
                    ]),
            ])
            ->model($this->image);
    }

    public function save(): void
    {
        $this->image->update($this->form->getState());
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}
