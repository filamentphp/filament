<?php

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\Fixtures\Models\Company;
use Filament\Tests\Fixtures\Models\Department;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\PostMetadata;
use Filament\Tests\Fixtures\Models\Profile;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Component;

use function Filament\Tests\livewire;

uses(TestCase::class);

describe('relationship saving', function (): void {
    test('fields can save relationships', function (): void {
        $numberOfRelationshipsSaved = 0;
        $isFieldVisible = true;

        $saveRelationshipsUsing = function () use (&$numberOfRelationshipsSaved): void {
            $numberOfRelationshipsSaved++;
        };

        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                (new Field(Str::random()))
                    ->saveRelationshipsUsing($saveRelationshipsUsing)
                    ->visible(function () use (&$isFieldVisible): bool {
                        return $isFieldVisible;
                    }),
            ])
            ->model(Post::factory()->create());

        $schema
            ->saveRelationships();

        expect($numberOfRelationshipsSaved)
            ->toBe(1);

        $schema
            ->saveRelationships();

        expect($numberOfRelationshipsSaved)
            ->toBe(2);

        $isFieldVisible = false;

        $schema
            ->saveRelationships();

        expect($numberOfRelationshipsSaved)
            ->toBe(2);
    });

    test('fields with `saved(false)` do not save relationships', function (): void {
        $numberOfRelationshipsSaved = 0;
        $isSaved = true;

        $saveRelationshipsUsing = function () use (&$numberOfRelationshipsSaved): void {
            $numberOfRelationshipsSaved++;
        };

        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                (new Field(Str::random()))
                    ->saveRelationshipsUsing($saveRelationshipsUsing)
                    ->saved(function () use (&$isSaved): bool {
                        return $isSaved;
                    }),
            ])
            ->model(Post::factory()->create());

        $schema
            ->saveRelationships();

        expect($numberOfRelationshipsSaved)
            ->toBe(1);

        $schema
            ->saveRelationships();

        expect($numberOfRelationshipsSaved)
            ->toBe(2);

        $isSaved = false;

        $schema
            ->saveRelationships();

        expect($numberOfRelationshipsSaved)
            ->toBe(2);
    });

    test('`saved(false)` prevents relationship saving regardless of `dehydrated()` setting', function (): void {
        $numberOfRelationshipsSaved = 0;

        $saveRelationshipsUsing = function () use (&$numberOfRelationshipsSaved): void {
            $numberOfRelationshipsSaved++;
        };

        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                (new Field(Str::random()))
                    ->saveRelationshipsUsing($saveRelationshipsUsing)
                    ->dehydrated(true)
                    ->saved(false),
            ])
            ->model(Post::factory()->create());

        $schema
            ->saveRelationships();

        expect($numberOfRelationshipsSaved)
            ->toBe(0);
    });

    test('hidden fields can save relationships when `saveRelationshipsWhenHidden()` is called', function (): void {
        $numberOfRelationshipsSaved = 0;
        $shouldSaveRelationships = true;

        $saveRelationshipsUsing = function () use (&$numberOfRelationshipsSaved): void {
            $numberOfRelationshipsSaved++;
        };

        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                (new Field(Str::random()))
                    ->saveRelationshipsUsing($saveRelationshipsUsing)
                    ->hidden()
                    ->saveRelationshipsWhenHidden(function () use (&$shouldSaveRelationships): bool {
                        return $shouldSaveRelationships;
                    }),
            ])
            ->model(Post::factory()->create());

        $schema
            ->saveRelationships();

        expect($numberOfRelationshipsSaved)
            ->toBe(1);

        $schema
            ->saveRelationships();

        expect($numberOfRelationshipsSaved)
            ->toBe(2);

        $shouldSaveRelationships = false;

        $schema
            ->saveRelationships();

        expect($numberOfRelationshipsSaved)
            ->toBe(2);
    });

    test('hidden fields with `saved(false)` do not save relationships when `saveRelationshipsWhenHidden()` is called', function (): void {
        $numberOfRelationshipsSaved = 0;

        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                (new Field(Str::random()))
                    ->saveRelationshipsUsing(function () use (&$numberOfRelationshipsSaved): void {
                        $numberOfRelationshipsSaved++;
                    })
                    ->saved(false)
                    ->hidden()
                    ->saveRelationshipsWhenHidden(),
            ])
            ->model(Post::factory()->create());

        $schema->saveRelationships();

        expect($numberOfRelationshipsSaved)
            ->toBe(0);
    });

    test('relationships inside a layout component excluded from saving are not saved', function (string $exclusion, bool $isSavedThroughState): void {
        $ticket = Ticket::factory()->create();
        $originalDepartment = Department::factory()->create();
        $submittedDepartment = Department::factory()->create();
        $ticket->departments()->attach($originalDepartment);

        $select = Select::make('departments')
            ->relationship('departments', 'name')
            ->multiple();

        $livewire = Livewire::make();
        $schema = Schema::make($livewire)
            ->statePath('data')
            ->model($ticket)
            ->components([
                match ($exclusion) {
                    'not saved' => Section::make()->saved(false)->schema([$select]),
                    'hidden and not saved' => Section::make()->saved(false)->hidden()->saveRelationshipsWhenHidden()->schema([$select]),
                    'hidden child schema' => Section::make()->schema(Schema::make()->hidden()->components([$select])),
                },
            ])
            ->fill();

        $livewire->data['departments'] = [$submittedDepartment->getKey()];

        $isSavedThroughState ? $schema->getState() : $schema->saveRelationships();

        expect($ticket->departments()->pluck('departments.id')->all())
            ->toBe([$originalDepartment->getKey()]);
    })->with(['not saved', 'hidden and not saved', 'hidden child schema'])->with([true, false]);

    test('relationships inside a disabled layout component that opts in are saved', function (string $saveMethod, bool $isNested, bool $isSavedThroughState): void {
        $ticket = Ticket::factory()->create();
        $originalDepartment = Department::factory()->create();
        $submittedDepartment = Department::factory()->create();
        $ticket->departments()->attach($originalDepartment);

        $select = Select::make('departments')
            ->relationship('departments', 'name')
            ->multiple();

        $livewire = Livewire::make();
        $schema = Schema::make($livewire)
            ->statePath('data')
            ->model($ticket)
            ->components([
                Section::make()
                    ->disabled()
                    ->{$saveMethod}()
                    ->schema([
                        $isNested ? Grid::make()->schema([$select]) : $select,
                    ]),
            ])
            ->fill();

        $livewire->data['departments'] = [$submittedDepartment->getKey()];

        $isSavedThroughState ? $schema->getState() : $schema->saveRelationships();

        expect($ticket->departments()->pluck('departments.id')->all())
            ->toBe([$submittedDepartment->getKey()]);
    })->with(['saved', 'saveRelationshipsWhenDisabled'])->with(['direct child' => false, 'nested in a layout' => true])->with([true, false]);

    test('relationships nested in a layout inside a disabled schema are saved when its component opts in', function (bool $isTopLevelSchemaDisabled, bool $isSavedThroughState): void {
        $ticket = Ticket::factory()->create();
        $originalDepartment = Department::factory()->create();
        $submittedDepartment = Department::factory()->create();
        $ticket->departments()->attach($originalDepartment);

        $livewire = Livewire::make();
        $schema = Schema::make($livewire)
            ->statePath('data')
            ->model($ticket)
            ->disabled($isTopLevelSchemaDisabled)
            ->components([
                Section::make()
                    ->saveRelationshipsWhenDisabled()
                    ->schema(Schema::make()->disabled(! $isTopLevelSchemaDisabled)->components([
                        Group::make()->schema([
                            Select::make('departments')
                                ->relationship('departments', 'name')
                                ->multiple(),
                        ]),
                    ])),
            ])
            ->fill();

        $livewire->data['departments'] = [$submittedDepartment->getKey()];

        // `getState()` on a disabled top-level schema saves no relationships, so only a manual save applies there.
        ($isSavedThroughState && (! $isTopLevelSchemaDisabled)) ? $schema->getState() : $schema->saveRelationships();

        expect($ticket->departments()->pluck('departments.id')->all())
            ->toBe([$submittedDepartment->getKey()]);
    })->with(['disabled child schema' => false, 'disabled top-level schema' => true])->with([true, false]);

    test('a `relationship()` layout component inside a disabled layout component that uses `saved()` saves the submitted state', function (bool $hasExistingRecord, bool $isSavedThroughState): void {
        $user = User::factory()->create();

        if ($hasExistingRecord) {
            Profile::factory()->for($user)->create(['bio' => 'Original biography']);
        }

        $livewire = Livewire::make();
        $schema = Schema::make($livewire)
            ->statePath('data')
            ->model($user)
            ->components([
                Section::make()
                    ->disabled()
                    ->saved()
                    ->schema([
                        Group::make()
                            ->relationship('profile')
                            ->schema([TextInput::make('bio')]),
                    ]),
            ])
            ->fill();

        $livewire->data['profile']['bio'] = 'Submitted biography';

        $isSavedThroughState ? $schema->getState() : $schema->saveRelationships();

        expect(Profile::query()->where('user_id', $user->getKey())->pluck('bio')->all())
            ->toBe(['Submitted biography']);
    })->with(['existing record' => true, 'new record' => false])->with([true, false]);

    test('a `relationship()` layout component only saves a hidden or disabled child schema when opted in', function (string $childSchemaState, bool $hasExistingRecord, bool $isSavedThroughState): void {
        $user = User::factory()->create();

        if ($hasExistingRecord) {
            Profile::factory()->for($user)->create(['bio' => 'Original biography']);
        }

        $childSchema = Schema::make()->components([TextInput::make('bio')]);
        $group = Group::make()->relationship('profile');

        match ($childSchemaState) {
            'hidden' => $childSchema->hidden(),
            'disabled' => $childSchema->disabled(),
            'disabled and opted in' => [$childSchema->disabled(), $group->saveRelationshipsWhenDisabled()],
        };

        $livewire = Livewire::make();
        $schema = Schema::make($livewire)
            ->statePath('data')
            ->model($user)
            ->components([$group->schema($childSchema)])
            ->fill();

        $livewire->data['profile']['bio'] = 'Submitted biography';

        $isSavedThroughState ? $schema->getState() : $schema->saveRelationships();

        $expectedBiographies = match (true) {
            $childSchemaState === 'disabled and opted in' => ['Submitted biography'],
            $hasExistingRecord => ['Original biography'],
            default => [],
        };

        expect(Profile::query()->where('user_id', $user->getKey())->pluck('bio')->all())
            ->toBe($expectedBiographies);
    })->with(['hidden', 'disabled', 'disabled and opted in'])->with(['existing record' => true, 'new record' => false])->with([true, false]);

    it('does not save the related record of another parent record that the layout component was used for', function (): void {
        $post = Post::factory()->create();
        $postMetadata = PostMetadata::factory()->for($post)->create(['seo_title' => 'Original']);
        $otherPost = Post::factory()->create();
        $otherPostMetadata = PostMetadata::factory()->for($otherPost)->create(['seo_title' => 'Other original']);

        $fieldset = Fieldset::make('Metadata')
            ->relationship('metadata')
            ->schema([TextInput::make('seo_title')]);

        Schema::make(Livewire::make())
            ->statePath('data')
            ->model($otherPost)
            ->components([$fieldset])
            ->loadStateFromRelationships();

        $schema = Schema::make(Livewire::make()->data(['metadata' => ['seo_title' => 'Updated']]))
            ->statePath('data')
            ->model($post)
            ->components([$fieldset]);
        $schema->getComponents();

        $schema->saveRelationships();

        expect($postMetadata->fresh()->seo_title)->toBe('Updated')
            ->and($otherPostMetadata->fresh()->seo_title)->toBe('Other original');
    });
});

describe('disabled fields', function (): void {
    test('disabled fields do not save relationships', function (): void {
        $numberOfRelationshipsSaved = 0;

        $saveRelationshipsUsing = function () use (&$numberOfRelationshipsSaved): void {
            $numberOfRelationshipsSaved++;
        };

        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                (new Field(Str::random()))
                    ->saveRelationshipsUsing($saveRelationshipsUsing)
                    ->disabled(),
            ])
            ->model(Post::factory()->create());

        $schema
            ->saveRelationships();

        expect($numberOfRelationshipsSaved)
            ->toBe(0);
    });

    test('`getState()` only saves relationships for enabled schemas, regardless of component opt-ins', function (?string $saveMethod, bool $isSchemaDisabled, bool $isDisabledInherited, bool $hasAfterValidate): void {
        $ticket = Ticket::factory()->create();
        $originalDepartment = Department::factory()->create();
        $submittedDepartment = Department::factory()->create();
        $ticket->departments()->attach($originalDepartment);

        $select = Select::make('departments')
            ->relationship('departments', 'name')
            ->multiple();

        if ($saveMethod !== null) {
            $select->{$saveMethod}();
        }

        $components = [TextInput::make('name'), $select];

        $livewire = Livewire::make();
        $schema = Schema::make($livewire)
            ->statePath('data')
            ->model($ticket);

        if ($isDisabledInherited) {
            $schema->components([
                $parentComponent = Group::make($components)->disabled($isSchemaDisabled),
            ])->fill();

            $schema = $parentComponent->getChildSchema();
        } else {
            $schema->disabled($isSchemaDisabled)->components($components)->fill();
        }

        $livewire->data['name'] = 'Submitted name';
        $livewire->data['departments'] = [$submittedDepartment->getKey()];
        $hasCalledAfterValidate = false;

        $state = $schema->getState(afterValidate: $hasAfterValidate ? static function () use (&$hasCalledAfterValidate): void {
            $hasCalledAfterValidate = true;
        } : null);

        $isSchemaDirectlyDisabled = $isSchemaDisabled && (! $isDisabledInherited);

        expect($ticket->departments()->pluck('departments.id')->all())
            ->toBe([($isSchemaDisabled ? $originalDepartment : $submittedDepartment)->getKey()])
            ->and($hasCalledAfterValidate)->toBe($hasAfterValidate)
            ->and($state)->toBe($isSchemaDirectlyDisabled ? [] : ['name' => 'Submitted name']);

        if ($isSchemaDisabled) {
            $schema->saveRelationships();

            expect($ticket->departments()->pluck('departments.id')->all())
                ->toBe([$submittedDepartment->getKey()]);
        }
    })->with([null, 'saved', 'saveRelationshipsWhenDisabled'])->with([true, false])->with([false, true])->with([false, true]);

    test('disabled sections sharing a `relationship()` only save when opted in', function (string $saveMethod, bool $isSavedSectionFirst, bool $isProtectedSectionNested): void {
        $user = User::factory()->create();
        $profile = Profile::factory()->for($user)->create([
            'bio' => 'Original biography',
            'created_at' => '2026-01-01 12:00:00',
        ]);

        $protectedSection = Section::make('Protected')
            ->relationship('profile')
            ->disabled()
            ->schema([TextInput::make('bio')]);
        $savedSection = Section::make('Saved')
            ->relationship('profile')
            ->disabled()
            ->{$saveMethod}()
            ->schema([TextInput::make('created_at')]);

        if ($isProtectedSectionNested) {
            $protectedSection = Group::make([$protectedSection]);
        }

        $livewire = Livewire::make();
        $schema = Schema::make($livewire)
            ->statePath('data')
            ->model($user)
            ->components($isSavedSectionFirst ? [$savedSection, $protectedSection] : [$protectedSection, $savedSection])
            ->fill();

        $livewire->data['profile']['bio'] = 'Forged biography';
        $livewire->data['profile']['created_at'] = '2026-02-03 14:00:00';

        $schema->saveRelationships();

        expect($profile->fresh())
            ->bio->toBe('Original biography')
            ->created_at->format('Y-m-d H:i:s')->toBe('2026-02-03 14:00:00');
    })->with(['saved', 'saveRelationshipsWhenDisabled'])->with([true, false])->with([false, true]);

    test('disabled fields can save relationships when `saveRelationshipsWhenDisabled()` is called', function (): void {
        $numberOfRelationshipsSaved = 0;

        $saveRelationshipsUsing = function () use (&$numberOfRelationshipsSaved): void {
            $numberOfRelationshipsSaved++;
        };

        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                (new Field(Str::random()))
                    ->saveRelationshipsUsing($saveRelationshipsUsing)
                    ->disabled()
                    ->saveRelationshipsWhenDisabled(),
            ])
            ->model(Post::factory()->create());

        $schema
            ->saveRelationships();

        expect($numberOfRelationshipsSaved)
            ->toBe(1);
    });

    test('disabled fields can save relationships when `saved()` is called', function (): void {
        $numberOfRelationshipsSaved = 0;

        $saveRelationshipsUsing = function () use (&$numberOfRelationshipsSaved): void {
            $numberOfRelationshipsSaved++;
        };

        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                (new Field(Str::random()))
                    ->saveRelationshipsUsing($saveRelationshipsUsing)
                    ->disabled()
                    ->saved(),
            ])
            ->model(Post::factory()->create());

        $schema
            ->saveRelationships();

        expect($numberOfRelationshipsSaved)
            ->toBe(1);
    });
});

describe('relationship filling', function (): void {
    test('a non-cast field is filled from the related record', function (): void {
        $user = User::factory()->create();
        Profile::factory()->create([
            'user_id' => $user->id,
            'bio' => 'Hello from triage',
        ]);

        livewire(SchemaWithSingleSectionRelationship::class, ['record' => $user->fresh()])
            ->assertSchemaStateSet(function (array $state): array {
                expect($state['profile']['bio'])->toBe('Hello from triage');

                return [];
            });
    });

    test('a `default()` value on a non-cast field is applied when no related record exists', function (): void {
        $user = User::factory()->create();

        livewire(SchemaWithSingleSectionRelationshipAndDefault::class, ['record' => $user->fresh()])
            ->assertSchemaStateSet(function (array $state): array {
                expect($state['profile']['bio'])->toBe('default bio from form');

                return [];
            });
    });

    test('a `timezone()` cast on a field nested in a relationship section is applied exactly once', function (): void {
        config(['app.timezone' => 'UTC']);

        $user = User::factory()->create();
        Profile::factory()->create([
            'user_id' => $user->id,
            'created_at' => '2026-04-08 21:00:00',
            'updated_at' => '2026-04-08 21:00:00',
        ]);

        livewire(SchemaWithSingleSectionRelationshipAndTimezone::class, ['record' => $user->fresh()])
            ->assertSchemaStateSet(function (array $state): array {
                // 21:00 UTC == 17:00 EDT (`America/New_York` is UTC-4 in April).
                expect($state['profile']['created_at'])->toBe('2026-04-08 17:00:00');

                return [];
            });
    });

    test('a `default()` value on a cast field nested in a relationship section is cast exactly once when no related record exists', function (): void {
        config(['app.timezone' => 'UTC']);

        $user = User::factory()->create();

        livewire(SchemaWithSingleSectionRelationshipAndTimezoneAndDefault::class, ['record' => $user->fresh()])
            ->assertSchemaStateSet(function (array $state): array {
                expect($state['profile']['created_at'])->toBe('2026-04-08 17:00:00');

                return [];
            });
    });

    test('the related record value wins over a `default()` value and is cast exactly once', function (): void {
        config(['app.timezone' => 'UTC']);

        $user = User::factory()->create();
        Profile::factory()->create([
            'user_id' => $user->id,
            'created_at' => '2026-04-09 14:00:00',
            'updated_at' => '2026-04-09 14:00:00',
        ]);

        livewire(SchemaWithSingleSectionRelationshipAndTimezoneAndDefault::class, ['record' => $user->fresh()])
            ->assertSchemaStateSet(function (array $state): array {
                expect($state['profile']['created_at'])->toBe('2026-04-09 10:00:00');

                return [];
            });
    });

    test('multiple sections sharing the same `relationship()` each cast a shared cast field exactly once', function (): void {
        config(['app.timezone' => 'UTC']);

        $user = User::factory()->create();
        Profile::factory()->create([
            'user_id' => $user->id,
            'created_at' => '2026-04-08 21:00:00',
            'updated_at' => '2026-04-08 21:00:00',
        ]);

        livewire(SchemaWithTwoSectionsSharingRelationship::class, ['record' => $user->fresh()])
            ->assertSchemaStateSet(function (array $state): array {
                expect($state['profile']['created_at'])->toBe('2026-04-08 17:00:00');

                return [];
            });
    });

    test('multiple sections sharing a `relationship()` cast their distinct cast fields exactly once each', function (): void {
        config(['app.timezone' => 'UTC']);

        $user = User::factory()->create();
        Profile::factory()->create([
            'user_id' => $user->id,
            'created_at' => '2026-04-08 21:00:00',
            'updated_at' => '2026-04-08 22:00:00',
        ]);

        livewire(SchemaWithTwoSectionsSharingRelationshipDistinctFields::class, ['record' => $user->fresh()])
            ->assertSchemaStateSet(function (array $state): array {
                // 21:00 UTC → 17:00 EDT; 22:00 UTC → 18:00 EDT.
                expect($state['profile']['created_at'])->toBe('2026-04-08 17:00:00');
                expect($state['profile']['updated_at'])->toBe('2026-04-08 18:00:00');

                return [];
            });
    });

    test('a `Grid` with `relationship()` fills a cast field correctly', function (): void {
        config(['app.timezone' => 'UTC']);

        $user = User::factory()->create();
        Profile::factory()->create([
            'user_id' => $user->id,
            'created_at' => '2026-04-08 21:00:00',
            'updated_at' => '2026-04-08 21:00:00',
        ]);

        livewire(SchemaWithGridRelationshipAndTimezone::class, ['record' => $user->fresh()])
            ->assertSchemaStateSet(function (array $state): array {
                expect($state['profile']['created_at'])->toBe('2026-04-08 17:00:00');

                return [];
            });
    });

    test('a `Fieldset` with `relationship()` fills a cast field correctly', function (): void {
        config(['app.timezone' => 'UTC']);

        $user = User::factory()->create();
        Profile::factory()->create([
            'user_id' => $user->id,
            'created_at' => '2026-04-08 21:00:00',
            'updated_at' => '2026-04-08 21:00:00',
        ]);

        livewire(SchemaWithFieldsetRelationshipAndTimezone::class, ['record' => $user->fresh()])
            ->assertSchemaStateSet(function (array $state): array {
                expect($state['profile']['created_at'])->toBe('2026-04-08 17:00:00');

                return [];
            });
    });

    test('a `BelongsTo` relationship fills its child schema from the related record', function (): void {
        $author = User::factory()->create(['name' => 'Author McAuthorface']);
        $post = Post::factory()->create(['author_id' => $author->id]);

        livewire(SchemaWithBelongsToRelationship::class, ['record' => $post->fresh()])
            ->assertSchemaStateSet(function (array $state): array {
                expect($state['author']['name'])->toBe('Author McAuthorface');

                return [];
            });
    });

    test('multiple `Group` components with `relationship()` do not overwrite cast state set by an earlier group', function (): void {
        config(['app.timezone' => 'UTC']);

        $user = User::factory()->create();
        Profile::factory()->create([
            'user_id' => $user->id,
            'created_at' => '2026-04-08 21:00:00',
            'updated_at' => '2026-04-08 21:00:00',
        ]);

        livewire(SchemaWithTwoGroupsSharingRelationship::class, ['record' => $user->fresh()])
            ->assertSchemaStateSet(function (array $state): array {
                expect($state['profile']['created_at'])->toBe('2026-04-08 17:00:00');

                return [];
            });
    });

    test('nested `relationship()` sections each fill correctly', function (): void {
        $user = User::factory()->create();
        $company = Company::factory()->create(['name' => 'Acme, Inc.']);
        Profile::factory()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'bio' => 'Engineer at Acme',
        ]);

        livewire(SchemaWithNestedRelationships::class, ['record' => $user->fresh()])
            ->assertSchemaStateSet(function (array $state): array {
                expect($state['profile']['bio'])->toBe('Engineer at Acme');
                expect($state['profile']['company']['name'])->toBe('Acme, Inc.');

                return [];
            });
    });
});

class SchemaWithSingleSectionRelationship extends Component implements HasActions, HasSchemas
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
                Section::make('Profile')
                    ->relationship('profile')
                    ->schema([
                        TextInput::make('bio'),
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

class SchemaWithSingleSectionRelationshipAndDefault extends Component implements HasActions, HasSchemas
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
                Section::make('Profile')
                    ->relationship('profile')
                    ->schema([
                        TextInput::make('bio')
                            ->default('default bio from form'),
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

class SchemaWithSingleSectionRelationshipAndTimezone extends Component implements HasActions, HasSchemas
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
                Section::make('Profile')
                    ->relationship('profile')
                    ->schema([
                        DateTimePicker::make('created_at')
                            ->timezone('America/New_York'),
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

class SchemaWithSingleSectionRelationshipAndTimezoneAndDefault extends Component implements HasActions, HasSchemas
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
                Section::make('Profile')
                    ->relationship('profile')
                    ->schema([
                        DateTimePicker::make('created_at')
                            ->timezone('America/New_York')
                            ->default('2026-04-08 21:00:00'),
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

class SchemaWithTwoSectionsSharingRelationship extends Component implements HasActions, HasSchemas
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
                Section::make('Profile (left)')
                    ->relationship('profile')
                    ->schema([
                        DateTimePicker::make('created_at')
                            ->timezone('America/New_York'),
                    ]),
                Section::make('Profile (right)')
                    ->relationship('profile')
                    ->schema([
                        DateTimePicker::make('created_at')
                            ->timezone('America/New_York'),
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

class SchemaWithTwoSectionsSharingRelationshipDistinctFields extends Component implements HasActions, HasSchemas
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
                Section::make('Profile (created)')
                    ->relationship('profile')
                    ->schema([
                        DateTimePicker::make('created_at')
                            ->timezone('America/New_York'),
                    ]),
                Section::make('Profile (updated)')
                    ->relationship('profile')
                    ->schema([
                        DateTimePicker::make('updated_at')
                            ->timezone('America/New_York'),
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

class SchemaWithGridRelationshipAndTimezone extends Component implements HasActions, HasSchemas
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
                Grid::make()
                    ->relationship('profile')
                    ->schema([
                        DateTimePicker::make('created_at')
                            ->timezone('America/New_York'),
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

class SchemaWithFieldsetRelationshipAndTimezone extends Component implements HasActions, HasSchemas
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
                Fieldset::make('Profile')
                    ->relationship('profile')
                    ->schema([
                        DateTimePicker::make('created_at')
                            ->timezone('America/New_York'),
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

class SchemaWithBelongsToRelationship extends Component implements HasActions, HasSchemas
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
                Section::make('Author')
                    ->relationship('author')
                    ->schema([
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

class SchemaWithNestedRelationships extends Component implements HasActions, HasSchemas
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
                Section::make('Profile')
                    ->relationship('profile')
                    ->schema([
                        TextInput::make('bio'),
                        Section::make('Company')
                            ->relationship('company')
                            ->schema([
                                TextInput::make('name'),
                            ]),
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

class SchemaWithTwoGroupsSharingRelationship extends Component implements HasActions, HasSchemas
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
                Group::make()
                    ->relationship('profile')
                    ->schema([
                        DateTimePicker::make('created_at')
                            ->timezone('America/New_York'),
                    ]),
                Group::make()
                    ->relationship('profile')
                    ->schema([
                        DateTimePicker::make('created_at')
                            ->timezone('America/New_York'),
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
