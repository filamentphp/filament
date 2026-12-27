<?php

use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

use function Filament\Tests\livewire;

uses(TestCase::class);

describe('state paths', function (): void {
    test('container has state path', function (): void {
        $schema = Schema::make(Livewire::make())
            ->statePath($schemaStatePath = Str::random());

        expect($schema)
            ->getStatePath()->toBe($schemaStatePath);
    });

    test('container has state path and inherits state path from parent component', function (): void {
        $schema = Schema::make(Livewire::make())
            ->parentComponent(
                (new Component)
                    ->container(Schema::make(Livewire::make()))
                    ->statePath($parentComponentStatePath = Str::random()),
            )
            ->statePath($schemaStatePath = Str::random());

        expect($schema)
            ->getStatePath()->toBe("{$parentComponentStatePath}.{$schemaStatePath}");
    });

    test('component has state path', function (): void {
        $component = (new Component)
            ->container(Schema::make(Livewire::make()))
            ->statePath($componentStatePath = Str::random());

        expect($component)
            ->getStatePath()->toBe($componentStatePath);
    });

    test('component inherits state path from container', function (): void {
        $component = (new Component)
            ->container(
                Schema::make(Livewire::make())
                    ->statePath($schemaStatePath = Str::random()),
            );

        expect($component)
            ->getStatePath()->toBe($schemaStatePath);
    });

    test('component has state path and inherits state path from container', function (): void {
        $component = (new Component)
            ->container(
                Schema::make(Livewire::make())
                    ->statePath($schemaStatePath = Str::random()),
            )
            ->statePath($componentStatePath = Str::random());

        expect($component)
            ->getStatePath()->toBe("{$schemaStatePath}.{$componentStatePath}");
    });
});

describe('hydrating state', function (): void {
    test('state can be hydrated from array', function (): void {
        Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($statePath = Str::random()),
            ])
            ->fill([$statePath => ($state = Str::random())]);

        expect($livewire)
            ->getData()->toBe([$statePath => $state]);
    });

    test('hydrating array state can overwrite existing state', function (): void {
        $statePath = Str::random();

        Schema::make(
            $livewire = Livewire::make()
                ->data([
                    $statePath => Str::random(),
                ]),
        )
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($statePath),
            ])
            ->fill([]);

        expect($livewire)
            ->getData()->toBe([$statePath => null]);
    });

    test('state can be hydrated from defaults', function (): void {
        Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($statePath = Str::random())
                    ->default($state = Str::random()),
            ])
            ->fill();

        expect($livewire)
            ->getData()->toBe([$statePath => $state]);
    });

    test('hydrating default state can overwrite existing state', function (): void {
        $statePath = Str::random();

        Schema::make(
            $livewire = Livewire::make()
                ->data([
                    $statePath => Str::random(),
                ]),
        )
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($statePath),
            ])
            ->fill();

        expect($livewire)
            ->getData()->toBe([$statePath => null]);
    });

    test('child component state is not lost by hydrating parent component', function (): void {
        Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($parentStatePath = Str::random())
                    ->schema([
                        (new Component)
                            ->statePath($statePath = Str::random())
                            ->default($state = Str::random()),
                    ]),
            ])
            ->fill();

        expect($livewire)
            ->getData()->toBe([$parentStatePath => [$statePath => $state]]);
    });

    test('child component state is not lost by hydrating parent component defaults', function (): void {
        Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($parentStatePath = Str::random())
                    ->schema([
                        (new Component)
                            ->statePath($statePath = Str::random())
                            ->default($state = Str::random()),
                    ])
                    ->default([]),
            ])
            ->fill();

        expect($livewire)
            ->getData()->toBe([$parentStatePath => [$statePath => $state]]);
    });

    test('child component state can be hydrated by parent component defaults', function (): void {
        Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($parentStatePath = Str::random())
                    ->schema([
                        (new Component)
                            ->statePath($statePath = Str::random()),
                    ])
                    ->default([$statePath => ($state = Str::random())]),
            ])
            ->fill();

        expect($livewire)
            ->getData()->toBe([$parentStatePath => [$statePath => $state]]);
    });

    test('child component defaults are overwritten by parent component defaults', function (): void {
        Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($parentStatePath = Str::random())
                    ->schema([
                        (new Component)
                            ->statePath($statePath = Str::random())
                            ->default(Str::random()),
                    ])
                    ->default([$statePath => ($state = Str::random())]),
            ])
            ->fill();

        expect($livewire)
            ->getData()->toBe([$parentStatePath => [$statePath => $state]]);
    });

    test('missing child component state can be filled with null', function (): void {
        Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($parentStatePath = Str::random())
                    ->schema([
                        (new Component)->statePath($statePath = Str::random()),
                    ])
                    ->afterStateHydrated(fn (Component $component) => $component->state([])),
            ])
            ->fill();

        expect($livewire)
            ->getData()->toBe([$parentStatePath => [$statePath => null]]);
    });

    test('missing hidden child component state can be filled with null', function (): void {
        Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->hidden()
                    ->schema([
                        (new Component)->statePath($statePath = Str::random()),
                    ]),
            ])
            ->fill();

        expect($livewire)
            ->getData()->toBe([$statePath => null]);
    });

    test('custom logic can be executed after state is hydrated', function (): void {
        Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($statePath = Str::random())
                    ->afterStateHydrated(fn (Component $component, $state) => $component->state(strrev($state))),
            ])
            ->fill([$statePath => ($value = Str::random())]);

        expect($livewire)
            ->getData()->toBe([$statePath => strrev($value)]);
    });

    test('state can be hydrated partially', function (): void {
        Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($statePath = Str::random()),
                (new Component)
                    ->statePath($statePath2 = Str::random()),
            ])
            ->fill([
                $statePath => Str::random(),
                $statePath2 => ($state2 = Str::random()),
            ])
            ->fillPartially([
                $statePath => ($state = Str::random()),
                $statePath2 => Str::random(),
            ], statePaths: [$statePath]);

        expect($livewire)
            ->getData()->toBe([
                $statePath => $state,
                $statePath2 => $state2,
            ]);
    });

    test('child state can be hydrated partially', function (): void {
        Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($parentStatePath = Str::random())
                    ->schema([
                        (new Component)
                            ->statePath($statePath = Str::random()),
                        (new Component)
                            ->statePath($statePath2 = Str::random()),
                    ]),
            ])
            ->fill([
                $parentStatePath => [
                    $statePath => Str::random(),
                    $statePath2 => ($state2 = Str::random()),
                ],
            ])
            ->fillPartially([
                $parentStatePath => [
                    $statePath => ($state = Str::random()),
                    $statePath2 => Str::random(),
                ],
            ], statePaths: ["{$parentStatePath}.{$statePath}"]);

        expect($livewire)
            ->getData()->toBe([
                $parentStatePath => [
                    $statePath => $state,
                    $statePath2 => $state2,
                ],
            ]);
    });

    test('relationship state loading can be skipped when state is hydrated partially', function (): void {
        $schema = Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->model(User::factory()->create())
            ->components([
                (new Component)->schema([
                    (new Component)
                        ->statePath($statePath = Str::random())
                        ->loadStateFromRelationshipsUsing(
                            fn (Component $component) => $component->state('relationship state'),
                        ),
                ]),
            ])
            ->fill([$statePath => 'initial state']);

        $schema->fillPartially([$statePath => 'first explicit state'], statePaths: [$statePath]);

        expect($livewire)
            ->getData()->toBe([$statePath => 'relationship state']);

        $schema->fillPartiallyWithoutLoadingStateFromRelationships(
            [$statePath => 'explicit state'],
            statePaths: [$statePath],
        );

        expect($livewire)
            ->getData()->toBe([$statePath => 'explicit state']);

        $schema->fillPartially([$statePath => 'second explicit state'], statePaths: [$statePath]);

        expect($livewire)
            ->getData()->toBe([$statePath => 'relationship state']);
    });

    test('custom logic can be executed after state hydrated partially, only for components that are hydrated partially', function (): void {
        $schema = Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($statePath = Str::random())
                    ->afterStateHydrated(fn (Component $component, $state) => $component->state(strrev($state))),
                (new Component)
                    ->statePath($statePath2 = Str::random())
                    ->afterStateHydrated(fn (Component $component, $state) => $component->state(strrev($state))),
            ])
            ->fill([
                $statePath => $state = Str::random(),
                $statePath2 => ($state2 = Str::random()),
            ]);

        expect($livewire)
            ->getData()->toBe([
                $statePath => strrev($state),
                $statePath2 => strrev($state2),
            ]);

        $schema->fillPartially([
            $statePath => ($state = Str::random()),
            $statePath2 => Str::random(),
        ], statePaths: [$statePath]);

        expect($livewire)
            ->getData()->toBe([
                $statePath => strrev($state),
                $statePath2 => strrev($state2),
            ]);
    });
});

describe('`afterStateUpdated()` hooks', function (): void {
    test('partial rendering excludes descendants of hidden ancestors after state is updated', function (bool $hideSchema): void {
        $livewire = livewire(new class extends Livewire
        {
            public bool $hideSchema = false;

            public function form(Schema $form): Schema
            {
                return $form
                    ->components([
                        TextInput::make('trigger')
                            ->live()
                            ->partiallyRenderComponentsAfterStateUpdated(['visibleTarget', 'hiddenTarget', 'absentTarget']),
                        Html::make('visible-target-marker')->key('visibleTarget'),
                        Html::make('hidden-target-marker')->key('hiddenTarget')->hidden(),
                        Section::make('Ancestor')
                            ->hidden(fn (): bool => ! $this->hideSchema)
                            ->schema(Schema::make()
                                ->hidden(fn (): bool => $this->hideSchema)
                                ->components([
                                    Section::make('Intermediate')
                                        ->schema([
                                            Html::make('absent-target-marker')->key('absentTarget'),
                                        ]),
                                ])),
                    ])
                    ->statePath('data');
            }
        }, ['hideSchema' => $hideSchema]);

        $livewire
            ->assertDontSee('absent-target-marker')
            ->set('data.trigger', 'updated');

        $partials = $livewire->effects['partials'];

        expect($partials)
            ->toHaveKeys(['schema-component::form.visibleTarget', 'schema-component::form.hiddenTarget'])
            ->not->toHaveKey('schema-component::form.absentTarget')
            ->and($partials['schema-component::form.visibleTarget'])->toContain('visible-target-marker')
            ->and($partials['schema-component::form.hiddenTarget'])
            ->toContain('wire:partial="schema-component::form.hiddenTarget"')
            ->not->toContain('hidden-target-marker')
            ->and(implode('', $partials))->not->toContain('absent-target-marker')
            ->and($livewire->effects)->not->toHaveKey('html');
    })->with(['hidden component ancestor' => false, 'hidden schema ancestor' => true]);

    test('schema partial rendering excludes child schemas beneath a hidden root after state is updated', function (bool $hideRoot): void {
        $livewire = livewire(new class extends Livewire
        {
            public bool $hideRoot = false;

            public function form(Schema $form): Schema
            {
                return $form
                    ->hidden(fn (): bool => $this->hideRoot)
                    ->components([
                        Section::make('Details')
                            ->key('details')
                            ->schema(Schema::make()
                                ->statePath('nested')
                                ->partiallyRender()
                                ->components([
                                    TextInput::make('trigger')->live(),
                                    Html::make('child-schema-marker'),
                                ])),
                    ])
                    ->statePath('data');
            }
        }, ['hideRoot' => $hideRoot]);

        $livewire->set('data.nested.trigger', 'updated');

        $partials = $livewire->effects['partials'];

        if ($hideRoot) {
            expect($partials)->toBe([])
                ->and(implode('', $partials))->not->toContain('child-schema-marker');
        } else {
            expect($partials['schema.form.details.nested'])->toContain('child-schema-marker');
        }

        expect($livewire->effects)->not->toHaveKey('html');
    })->with(['visible root' => false, 'hidden root' => true]);

    test('custom logic can be executed after state is updated', function (): void {
        Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($statePath = Str::random())
                    ->afterStateUpdated(fn (Component $component, $state) => $component->state(strrev($state))),
            ])
            ->fill([$statePath => ($state = Str::random())])
            ->tap(fn (Schema $schema) => $schema->callAfterStateUpdated("data.{$statePath}"));

        expect($livewire)
            ->getData()->toBe([$statePath => strrev($state)]);
    });

    test('each stateless hook registration runs once per component state', function (): void {
        $component = TextInput::make('value');

        foreach (range(1, 2) as $registration) {
            $component->afterStateUpdated(static function (Livewire $livewire): void {
                $livewire->data['calls']++;
            });
        }

        $schema = Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([$component])
            ->fill(['value' => 'first', 'calls' => 0]);

        $schema->callAfterStateUpdated('data.value');
        $schema->callAfterStateUpdated('data.value');

        expect($livewire->data['calls'])->toBe(2);

        $component->state('second');
        $schema->callAfterStateUpdated('data.value');

        expect($livewire->data['calls'])->toBe(4);

        $component->state('first');
        $schema->callAfterStateUpdated('data.value');

        expect($livewire->data['calls'])->toBe(4);
    });

    test('registrations of the same callback run independently without cloning its static state', function (): void {
        $hook = static function (Livewire $livewire): void {
            static $calls = 0;

            $livewire->data['calls'][] = ++$calls;
        };
        $component = TextInput::make('value')
            ->afterStateUpdated($hook)
            ->afterStateUpdated($hook);
        $schema = Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([$component])
            ->fill(['value' => 'first', 'calls' => []]);

        $schema->callAfterStateUpdated('data.value');
        $schema->callAfterStateUpdated('data.value');

        expect($livewire->data['calls'])->toBe([1, 2]);

        $component->state('second');
        $schema->callAfterStateUpdated('data.value');

        expect($livewire->data['calls'])->toBe([1, 2, 3, 4]);
    });

    test('replacement hook registrations run even when the component state has not changed', function (bool $clearWithNull): void {
        $component = TextInput::make('value');
        $schema = Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([$component])
            ->fill(['value' => 'unchanged', 'calls' => 0]);
        $hook = static function (Livewire $livewire): void {
            $livewire->data['calls']++;
        };

        $component->afterStateUpdated($hook);
        $schema->callAfterStateUpdated('data.value');

        if ($clearWithNull) {
            $component->afterStateUpdated(null);
        } else {
            $component->clearAfterStateUpdatedHooks();
        }

        $component->afterStateUpdated($hook);
        $schema->callAfterStateUpdated('data.value');
        $schema->callAfterStateUpdated('data.value');

        expect($livewire->data['calls'])->toBe(2);
    })->with(['clearing hooks' => false, 'setting a null hook' => true]);

    test('custom logic can be executed after nested state is updated', function (): void {
        Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($statePath = Str::random())
                    ->afterStateUpdated(fn (Component $component, $state) => $component->state([strrev($state[0])])),
            ])
            ->fill([$statePath => [$state = Str::random()]])
            ->tap(fn (Schema $schema) => $schema->callAfterStateUpdated("data.{$statePath}.0"));

        expect($livewire)
            ->getData()->toBe([$statePath => [strrev($state)]]);
    });

    test('custom logic can be executed after child component state is updated', function (): void {
        Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($statePath = Str::random())
                    ->childComponents([
                        (new Component)
                            ->statePath($childComponentStatePath = Str::random())
                            ->afterStateUpdated(fn (Component $component, $state) => $component->state(strrev($state))),
                    ]),
            ])
            ->fill([$statePath => [$childComponentStatePath => $state = Str::random()]])
            ->tap(fn (Schema $schema) => $schema->callAfterStateUpdated("data.{$statePath}.{$childComponentStatePath}"));

        expect($livewire)
            ->getData()->toBe([$statePath => [$childComponentStatePath => strrev($state)]]);
    });

    test('custom logic can be executed only once after nested state is updated', function (): void {
        $calls = 0;

        Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($statePath = Str::random())
                    ->afterStateUpdated(function () use (&$calls): void {
                        $calls++;
                    }),
            ])
            ->tap(fn (Schema $schema) => $schema->callAfterStateUpdated("data.{$statePath}.0"))
            ->tap(fn (Schema $schema) => $schema->callAfterStateUpdated("data.{$statePath}.1"));

        expect($calls)->toEqual(1);
    });

    test('custom logic can be executed more than once after nested state is updated if the state changes', function (): void {
        Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($statePath = Str::random())
                    ->afterStateUpdated(fn (Component $component, $state) => $component->state([$state[0] + 1])),
            ])
            ->fill([$statePath => [0]])
            ->tap(fn (Schema $schema) => $schema->callAfterStateUpdated("data.{$statePath}.0"))
            ->tap(fn (Schema $schema) => $schema->callAfterStateUpdated("data.{$statePath}.1"));

        expect($livewire)
            ->getData()->toBe([$statePath => [2]]);
    });

    test('custom logic on parent component can be executed after child component state is updated', function (): void {
        Schema::make($livewire = Livewire::make())
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath($statePath = Str::random())
                    ->childComponents([
                        (new Component)
                            ->statePath($childComponentStatePath = Str::random()),
                    ])
                    ->afterStateUpdated(fn (Component $component, $state) => $component->state([
                        $childComponentStatePath => strrev($state[$childComponentStatePath]),
                    ])),
            ])
            ->fill([$statePath => [$childComponentStatePath => $state = Str::random()]])
            ->tap(fn (Schema $schema) => $schema->callAfterStateUpdated("data.{$statePath}.{$childComponentStatePath}"));

        expect($livewire)
            ->getData()->toBe([$statePath => [$childComponentStatePath => strrev($state)]]);
    });
});

describe('dehydrating state', function (): void {
    test('`getState()` returns dehydrated defaults', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make($statePath = Str::random())
                    ->default($state = Str::random()),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([
                $statePath => $state,
            ]);
    });

    test('`dehydrateStateUsing()` transforms dehydrated state', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make($statePath = Str::random())
                    ->default($state = Str::random())
                    ->dehydrateStateUsing(fn ($state): string => strrev($state)),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([
                $statePath => strrev($state),
            ]);
    });

    test('`beforeStateDehydrated()` can update validated state before dehydration', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make($statePath = Str::random())
                    ->default($state = Str::random())
                    ->beforeStateDehydrated(fn (Component $component, $state) => $component->state(strrev($state)), shouldUpdateValidatedStateAfter: true),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([
                $statePath => strrev($state),
            ]);
    });

    test('components can be excluded from state dehydration', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make(Str::random())
                    ->default(Str::random())
                    ->dehydrated(false),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([]);
    });

    test('components can be excluded from state dehydration if their parent component is', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                (new Component)
                    ->dehydrated(false)
                    ->schema([
                        Field::make(Str::random())
                            ->default(Str::random()),
                    ]),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([]);
    });

    test('hidden components are excluded from state dehydration', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make(Str::random())
                    ->default(Str::random())
                    ->hidden(),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([]);
    });

    test('hidden components are excluded from state dehydration if their parent component is', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                (new Component)
                    ->hidden()
                    ->schema([
                        Field::make(Str::random())
                            ->default(Str::random()),
                    ]),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([]);
    });

    test('`getItemState()` does not evaluate child schemas of hidden components', function (): void {
        $helperTextEvaluationCount = 0;

        $repeater = Repeater::make('members')
            ->schema([
                Field::make('hidden')
                    ->hidden()
                    ->helperText(function () use (&$helperTextEvaluationCount): string {
                        $helperTextEvaluationCount++;

                        return Str::random();
                    }),
                Field::make('visible'),
            ]);

        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([$repeater])
            ->fill(['members' => [
                ['hidden' => Str::random(), 'visible' => $state = Str::random()],
            ]]);

        $itemKeys = array_keys($repeater->getItems());
        $helperTextEvaluationCount = 0;

        expect($repeater->getItemState($itemKeys[0]))
            ->toBe(['visible' => $state])
            ->and($helperTextEvaluationCount)->toBe(0);
    });

    test('`dehydratedWhenHidden()` includes hidden fields and children of hidden components', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make(Str::random())
                    ->default(Str::random())
                    ->hidden()
                    ->dehydratedWhenHidden(),
            ])
            ->fill();

        expect($schema)
            ->getState()->not()->toBe([]);

        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                (new Component)
                    ->hidden()
                    ->dehydratedWhenHidden()
                    ->childComponents([
                        Field::make(Str::random())
                            ->default(Str::random()),
                    ]),
            ])
            ->fill();

        expect($schema)
            ->getState()->not()->toBe([]);
    });

    test('hidden components are excluded from state dehydration even if their parent component has a state path', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath('nested')
                    ->schema([
                        Field::make(Str::random())
                            ->default(Str::random())
                            ->hidden(),
                    ]),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([]);
    });

    test('components are not excluded from state dehydration if there is another dehydrated field with the same name', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make($statePath = Str::random())
                    ->default(Str::random())
                    ->dehydrated(false),
                Field::make($statePath)
                    ->default(Str::random()),
            ])
            ->fill();

        expect($schema)
            ->getState()->not()->toBe([]);

        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make($statePath = Str::random())
                    ->default($state = Str::random()),
                Field::make($statePath)
                    ->default(Str::random())
                    ->dehydrated(false),
            ])
            ->fill();

        expect($schema->getState())
            ->toBe([$statePath => $state]);

        $rootSchema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                Section::make('Details')
                    ->statePath('details')
                    ->schema($schema),
            ])
            ->fill(['details' => ['data' => [$statePath => $updatedState = Str::random()]]]);

        expect($rootSchema->getState())
            ->toBe(['details' => ['data' => [$statePath => $updatedState]]]);
    });

    test('hidden components are not excluded from state dehydration if there is another visible field with the same name', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make($statePath = Str::random())
                    ->default(Str::random())
                    ->hidden(),
                Field::make($statePath)
                    ->default(Str::random()),
            ])
            ->fill();

        expect($schema)
            ->getState()->not()->toBe([]);

        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make($statePath = Str::random())
                    ->default(Str::random()),
                Field::make($statePath)
                    ->default(Str::random())
                    ->hidden(),
            ])
            ->fill();

        expect($schema)
            ->getState()->not()->toBe([]);
    });

    test('`getState()` preserves shared state only while a component using the state path is included', function (string $exclusion): void {
        $exclude = static fn (Field $field): Field => match ($exclusion) {
            'not dehydrated' => $field->dehydrated(false),
            'hidden' => $field->hidden(),
        };
        $shouldIncludeShared = false;

        $schema = StateTestLivewire::make()
            ->data([
                'group' => [
                    'shared' => $sharedState = Str::random(),
                    'other' => $state = Str::random(),
                ],
            ])
            ->getSchema('form')
            ->statePath('data')
            ->components([
                Section::make('Details')
                    ->statePath('group')
                    ->schema([
                        $exclude(Field::make('shared')),
                        $exclude(Field::make('shared')),
                        Field::make('other'),
                    ])
                    ->footer(function () use (&$shouldIncludeShared): array {
                        return $shouldIncludeShared ? [Field::make('shared')] : [];
                    }),
            ]);

        expect($schema->getState())
            ->toBe(['group' => ['other' => $state]]);

        $shouldIncludeShared = true;

        expect($schema->getState())
            ->toEqual(['group' => ['shared' => $sharedState, 'other' => $state]]);

        $shouldIncludeShared = false;

        expect($schema->getState())
            ->toBe(['group' => ['other' => $state]]);
    })->with([
        'not dehydrated',
        'hidden',
    ]);

    test('excluded layouts remove only ineligible descendants when an included layout shares their state path', function (string $exclusion, bool $reverseOrder): void {
        $excluded = Section::make('Excluded')
            ->statePath('group')
            ->schema([
                Field::make('excluded')->key('first-excluded'),
                Field::make('excluded')->key('second-excluded'),
                Field::make('shared')->dehydrated(),
            ]);

        match ($exclusion) {
            'disabled' => $excluded->disabled(),
            'not dehydrated' => $excluded->dehydrated(false),
        };

        $components = [
            $excluded,
            Section::make('Included')
                ->statePath('group')
                ->schema([
                    Field::make('included'),
                    Field::make('shared'),
                ]),
        ];

        $schema = StateTestLivewire::make()
            ->data(['scope' => [
                'group' => ['excluded' => 'client excluded', 'included' => 'client included', 'shared' => 'client shared'],
                'group_other' => 'boundary value',
            ]])
            ->getSchema('form')
            ->statePath('data')
            ->components([
                Section::make('Scope')
                    ->statePath('scope')
                    ->schema([
                        ...($reverseOrder ? array_reverse($components) : $components),
                        Field::make('group_other'),
                    ]),
            ]);

        expect($schema->getState())->toEqual(['scope' => [
            'group' => ['included' => 'client included', 'shared' => 'client shared'],
            'group_other' => 'boundary value',
        ]]);
    })->with(['disabled', 'not dehydrated'])->with([false, true]);

    test('hidden layouts in repeater items remove their fields when an included layout shares their state path', function (bool $reverseOrder): void {
        $components = [
            Section::make('Options')
                ->statePath('options')
                ->schema([Field::make('color')]),
            Section::make('Pricing')
                ->statePath('options')
                ->hidden()
                ->schema([Field::make('discount')]),
        ];

        $schema = StateTestLivewire::make()
            ->data([
                'lines' => ['item' => ['product' => 'client product', 'options' => ['color' => 'client color', 'discount' => 'client discount']]],
                'terms' => ['payment_days' => 'client payment days', 'note' => 'client note'],
            ])
            ->getSchema('form')
            ->statePath('data')
            ->components([
                Repeater::make('lines')
                    ->schema([
                        Field::make('product'),
                        ...($reverseOrder ? array_reverse($components) : $components),
                    ]),
                Field::make('terms.payment_days')->disabled(),
                Section::make('Finance')
                    ->statePath('terms')
                    ->hidden()
                    ->schema([Field::make('payment_days')]),
                Section::make('Delivery')
                    ->statePath('terms')
                    ->schema([Field::make('note')]),
            ]);

        expect($schema->getState())->toBe([
            'lines' => [['product' => 'client product', 'options' => ['color' => 'client color']]],
            'terms' => ['note' => 'client note'],
        ]);
    })->with([false, true]);

    test('differently keyed fields preserve shared client state only for an eligible owner', function (string $exclusion, bool $reverseOrder): void {
        $first = Field::make('shared')->key('first');
        $second = Field::make('shared')->key('second');

        foreach ([$first, $second] as $field) {
            match ($exclusion) {
                'disabled' => $field->disabled(),
                'hidden' => $field->hidden(),
                'not dehydrated' => $field->dehydrated(false),
            };
        }

        $components = [$first, $second, Field::make('other')];
        $schema = StateTestLivewire::make()
            ->data(['group' => ['shared' => 'client shared', 'other' => 'client other']])
            ->getSchema('form')
            ->statePath('data')
            ->components([
                Section::make('Details')
                    ->statePath('group')
                    ->schema($reverseOrder ? array_reverse($components) : $components),
            ]);

        $state = ['data' => $schema->getLivewire()->data];
        $schema->dehydrateState($state);

        expect($state)->toBe(['data' => ['group' => ['other' => 'client other']]]);
        expect($schema->getState())->toBe(['group' => ['other' => 'client other']]);

        match ($exclusion) {
            'disabled' => $first->disabled(false),
            'hidden' => $first->dehydratedWhenHidden(),
            'not dehydrated' => $first->dehydrated(),
        };

        expect($schema->getState())->toEqual(['group' => ['shared' => 'client shared', 'other' => 'client other']]);
    })->with(['disabled', 'hidden', 'not dehydrated'])->with([false, true]);

    test('components in a hidden parent component with a grandparent component with a state path are excluded from state dehydration', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath('data')
                    ->schema([
                        (new Component)
                            ->schema([
                                (new Component)
                                    ->statePath(Str::random())
                                    ->default(Str::random()),
                            ])
                            ->hidden(),
                    ]),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([]);
    });

    test('disabled components are excluded from state dehydration', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make(Str::random())
                    ->default(Str::random())
                    ->disabled(),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([]);
    });

    test('disabled dot-notation fields do not replace their parent array with empty or submitted state', function (mixed $submittedConfig): void {
        $schema = StateTestLivewire::make()
            ->data(['title' => 'Title', 'config' => $submittedConfig])
            ->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make('title'),
                Field::make('config.max_comments')->disabled(),
                Field::make('config.is_moderated')->saved(false),
            ]);

        expect($schema->getState())->toBe(['title' => 'Title']);
    })->with([
        'stored values' => [['max_comments' => 50, 'is_moderated' => true]],
        'nested array' => [['max_comments' => ['nested' => 50]]],
        'scalar' => ['submitted'],
        'null' => [null],
    ]);

    test('a disabled dot-notation field keeps its parent array when another field saves it', function (): void {
        $schema = StateTestLivewire::make()
            ->data(['config' => ['max_comments' => 50, 'is_moderated' => true]])
            ->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make('config.max_comments')->disabled(),
                Field::make('config.is_moderated'),
            ]);

        expect($schema->getState())->toBe(['config' => ['is_moderated' => true]]);

        $schema = StateTestLivewire::make()
            ->data(['settings' => ['config' => ['max_comments' => 50]]])
            ->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make('settings'),
                Field::make('settings.config.max_comments')->disabled(),
            ]);

        expect($schema->getState())->toBe(['settings' => ['config' => []]]);
    });

    test('layouts and child schemas with their own state path do not save it when none of their fields are saved', function (string $structure, mixed $submittedConfig): void {
        $fields = static fn (): array => [
            Field::make('max_comments')->disabled(),
            Field::make('is_moderated')->hidden(),
        ];

        $schema = StateTestLivewire::make()
            ->data(['title' => 'Title', 'config' => $submittedConfig])
            ->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make('title'),
                match ($structure) {
                    'layout' => Section::make()->statePath('config')->schema($fields()),
                    'nested layouts' => Section::make()->statePath('config')->schema([Group::make()->statePath('limits')->schema($fields())]),
                    'child schema' => Section::make()->schema(Schema::make()->statePath('config')->components($fields())),
                    'disabled child schema' => Section::make()->schema(Schema::make()->statePath('config')->disabled()->components([Field::make('max_comments')])),
                    'child schema in a disabled layout' => Section::make()->disabled()->schema(Schema::make()->statePath('config')->components([Field::make('max_comments')])),
                },
            ]);

        expect($schema->getState())->toBe(['title' => 'Title']);
    })->with([
        'layout',
        'nested layouts',
        'child schema',
        'disabled child schema',
        'child schema in a disabled layout',
    ])->with([
        'stored values' => [['max_comments' => 50, 'is_moderated' => true, 'limits' => ['max_comments' => 50]]],
        'scalar' => ['submitted'],
        'null' => [null],
    ]);

    test('layouts with their own state path keep it when a field or another component saves it', function (): void {
        $schema = StateTestLivewire::make()
            ->data(['config' => ['max_comments' => 50, 'is_moderated' => true], 'tags' => [], 'items' => []])
            ->getSchema('form')
            ->statePath('data')
            ->components([
                Section::make()->statePath('config')->schema([
                    Field::make('max_comments')->disabled(),
                    Field::make('is_moderated'),
                ]),
                Field::make('tags'),
                Group::make()->statePath('tags')->schema([Field::make('name')->disabled()]),
                Repeater::make('items')->schema([Field::make('name')]),
            ]);

        expect($schema->getState())->toBe([
            'config' => ['is_moderated' => true],
            'tags' => [],
            'items' => [],
        ]);
    });

    test('fields in a hidden child schema are excluded from state dehydration', function (bool $isDehydratedWhenHidden): void {
        $schema = StateTestLivewire::make()
            ->data([
                'visible' => 'client visible',
                'hidden' => 'client hidden',
                'plan' => 'client plan',
                'lines' => ['item' => ['visible' => 'client item visible', 'hidden' => 'client item hidden']],
            ])
            ->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make('visible'),
                Field::make('plan')->disabled(),
                Section::make()
                    ->dehydratedWhenHidden($isDehydratedWhenHidden)
                    ->schema(Schema::make()->hidden()->components([
                        Field::make('hidden'),
                        Field::make('plan'),
                    ])),
                Repeater::make('lines')
                    ->schema([
                        Field::make('visible'),
                        Section::make()->schema(Schema::make()->hidden()->components([
                            Field::make('hidden')->rules(['email']),
                        ])),
                    ]),
            ]);

        expect($schema->getState())->toBe([
            'visible' => 'client visible',
            'lines' => [['visible' => 'client item visible']],
        ]);
    })->with([false, true]);

    test('disabled components are excluded from state dehydration if their parent component is', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                (new Component)
                    ->disabled()
                    ->schema([
                        Field::make(Str::random())
                            ->default(Str::random()),
                    ]),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([]);
    });

    test('disabling a schema prevents fields from being dehydrated even when they opt into saving', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make('direct')
                    ->default('direct value'),
                Field::make('excluded')
                    ->default('excluded value')
                    ->saved(false),
                Field::make('disabled')
                    ->default('disabled value')
                    ->disabled(),
                Field::make('saved')
                    ->default('saved value')
                    ->disabled()
                    ->saved(),
                Field::make('dehydrated')
                    ->default('dehydrated value')
                    ->dehydrated(),
                (new Component)
                    ->schema([
                        Field::make('nested')
                            ->default('nested value'),
                    ]),
            ])
            ->fill();

        $expected = ['direct' => 'direct value', 'saved' => 'saved value', 'dehydrated' => 'dehydrated value', 'nested' => 'nested value'];

        expect($schema->getState())->toBe($expected)
            ->and($schema->disabled()->getState())->toBe([]);
    });

    test('fields in a disabled child schema are excluded from state dehydration but still validated', function (): void {
        $livewire = StateTestLivewire::make()
            ->data([
                'enabled' => 'client enabled',
                'plain' => 'client plain',
                'opted_in' => 'client opted in',
                'shared' => 'client shared',
                'lines' => ['item' => ['enabled' => 'client item enabled', 'disabled' => 'client item disabled']],
            ]);

        $schema = $livewire
            ->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make('enabled'),
                Field::make('shared'),
                (new Component)->schema(Schema::make()->disabled()->components([
                    Field::make('plain'),
                    Field::make('opted_in')->saved()->dehydrated(),
                    Field::make('shared'),
                ])),
                Repeater::make('lines')
                    ->schema([
                        Field::make('enabled'),
                        Section::make()->schema(Schema::make()->disabled()->components([
                            Field::make('disabled')->rules(['email']),
                        ])),
                    ]),
            ]);

        expect(fn () => $schema->getState())->toThrow(ValidationException::class);

        $livewire->data['lines']['item']['disabled'] = 'disabled@example.com';

        expect($schema->getState())->toBe([
            'enabled' => 'client enabled',
            'shared' => 'client shared',
            'lines' => [['enabled' => 'client item enabled']],
        ]);
    });

    test('a disabled child schema with its own state path does not leave its key behind', function (bool $isInRepeater): void {
        $childSchemaComponent = Section::make()->schema(Schema::make()->statePath('child')->disabled()->components([
            Field::make('a'),
        ]));

        $schema = StateTestLivewire::make()
            ->data($isInRepeater
                ? ['lines' => ['item' => ['name' => 'client name', 'child' => ['a' => 'client a']]]]
                : ['name' => 'client name', 'child' => ['a' => 'client a']])
            ->getSchema('form')
            ->statePath('data')
            ->components($isInRepeater
                ? [Repeater::make('lines')->schema([Field::make('name'), $childSchemaComponent])]
                : [Field::make('name'), $childSchemaComponent]);

        expect($schema->getState())->toBe($isInRepeater
            ? ['lines' => [['name' => 'client name']]]
            : ['name' => 'client name']);
    })->with(['top level' => false, 'in a repeater item' => true]);

    test('a disabled schema validates before returning empty state and calling `afterValidate`', function (): void {
        $validatedState = null;
        $afterValidate = function (array $state) use (&$validatedState): void {
            $validatedState = $state;
        };
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->disabled()
            ->components([
                TextInput::make('name')->required(),
            ])
            ->fill(['name' => null]);

        expect(fn (): array => $schema->getState(afterValidate: $afterValidate))->toThrow(ValidationException::class)
            ->and($validatedState)->toBeNull();

        $schema->fill(['name' => 'Valid name']);

        expect($schema->getState(afterValidate: $afterValidate))->toBe([])
            ->and($validatedState)->toBe([]);
    });

    test('disabled components are excluded from state dehydration except if they are marked as dehydrated', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make(Str::random())
                    ->default(Str::random())
                    ->disabled()
                    ->dehydrated(),
            ])
            ->fill();

        expect($schema)
            ->getState()->not()->toBe([]);
    });

    test('disabled components are excluded from state dehydration if their parent component is disabled and not marked as dehydrated', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                (new Component)
                    ->disabled()
                    ->schema([
                        Field::make(Str::random())
                            ->default(Str::random())
                            ->dehydrated(),
                    ]),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([]);
    });

    test('dehydrated state can be mutated', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make($statePath = Str::random())
                    ->default($state = Str::random())
                    ->mutateDehydratedStateUsing(fn ($state): string => strrev($state)),
            ])
            ->fill();

        expect($schema->getState())
            ->toBe([
                $statePath => strrev($state),
            ]);
    });

    test('dehydrated state can be mutated when component is hidden and dehydrated when hidden', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make($statePath = Str::random())
                    ->default($state = Str::random())
                    ->hidden()
                    ->dehydratedWhenHidden()
                    ->mutateDehydratedStateUsing(fn ($state): string => strrev($state)),
            ])
            ->fill();

        expect($schema->getState())
            ->toBe([
                $statePath => strrev($state),
            ]);
    });

    test('dehydrated state can be mutated when parent schema is hidden and dehydrated when hidden', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                (new Component)
                    ->hidden()
                    ->dehydratedWhenHidden()
                    ->childComponents([
                        Field::make($statePath = Str::random())
                            ->default($state = Str::random())
                            ->mutateDehydratedStateUsing(fn ($state): string => strrev($state)),
                    ]),
            ])
            ->fill();

        expect($schema->getState())
            ->toBe([
                $statePath => strrev($state),
            ]);
    });

    test('`mutateStateForValidationUsing()` does not affect the dehydrated state', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make($statePath = Str::random())
                    ->default($state = Str::random())
                    ->mutateStateForValidationUsing(fn ($state): string => $state . '_MUTATED_FOR_VALIDATION'),
            ])
            ->fill();

        expect($schema->getState())
            ->toBe([
                $statePath => $state,
            ]);
    });

    test('`mutateStateForValidationUsing()` does not affect the dehydrated state when using `dehydrateStateUsing()`', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make($statePath = Str::random())
                    ->default($state = Str::random())
                    ->mutateStateForValidationUsing(fn ($state): string => $state . '_MUTATED_FOR_VALIDATION')
                    ->dehydrateStateUsing(fn ($state): string => $state . '_DEHYDRATED'),
            ])
            ->fill();

        expect($schema->getState())
            ->toBe([
                $statePath => $state . '_DEHYDRATED',
            ]);
    });

    test('`getState()` and `getItemState()` do not evaluate components on unrelated state paths', function (): void {
        $otherStatePathEvaluationCount = 0;

        $countEvaluation = function () use (&$otherStatePathEvaluationCount): bool {
            $otherStatePathEvaluationCount++;

            return false;
        };

        $schema = StateTestLivewire::make()
            ->data([
                'first' => [
                    'excluded' => Str::random(),
                    'included' => $state = Str::random(),
                ],
            ])
            ->getSchema('form')
            ->statePath('data')
            ->components([
                (new Component)
                    ->statePath('first')
                    ->schema([
                        Field::make('excluded')
                            ->dehydrated(false),
                        Field::make('included'),
                    ]),
                (new Component)
                    ->statePath('second')
                    ->hidden($countEvaluation)
                    ->schema([
                        Field::make('field')
                            ->hidden($countEvaluation),
                    ]),
            ]);

        $component = $schema->getComponentByStatePath('first', withHidden: true);

        expect($component->getChildSchema()->getState())
            ->toBe(['included' => $state])
            ->and($otherStatePathEvaluationCount)->toBe(0);

        $repeater = Repeater::make('members')
            ->schema([
                Section::make('Details')
                    ->schema([
                        TextInput::make('excluded')
                            ->saved(false),
                        TextInput::make('included'),
                    ])
                    ->footer(function (Get $get) use (&$otherStatePathEvaluationCount): array {
                        if ($get('included') === 'Second') {
                            $otherStatePathEvaluationCount++;
                        }

                        return [];
                    }),
            ]);

        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([$repeater])
            ->fill(['members' => [
                ['excluded' => 'Not saved', 'included' => 'First'],
                ['excluded' => 'Not saved', 'included' => 'Second'],
            ]]);

        $itemKeys = array_keys($repeater->getItems());
        $otherStatePathEvaluationCount = 0;

        expect($repeater->getItemState($itemKeys[0]))
            ->toBe(['included' => 'First'])
            ->and($otherStatePathEvaluationCount)->toBe(0);
    });

    test('`getState()` does not repeat ancestor dehydration checks or child schema evaluations for additional excluded fields', function (): void {
        $dehydrationEvaluationCounts = [];
        $footerEvaluationCounts = [];

        foreach ([1, 3] as $excludedFieldCount) {
            $dehydrationEvaluationCount = 0;
            $footerEvaluationCount = 0;
            $excludedFields = [];
            $state = ['included' => Str::random()];

            foreach (range(1, $excludedFieldCount) as $position) {
                $fieldName = "excluded_{$position}";
                $state[$fieldName] = Str::random();
                $excludedFields[] = Field::make($fieldName)
                    ->dehydrated(false);
            }

            $schema = StateTestLivewire::make()
                ->data(['group' => $state])
                ->getSchema('form')
                ->statePath('data')
                ->components([
                    Section::make('Details')
                        ->statePath('group')
                        ->dehydrated(function () use (&$dehydrationEvaluationCount): bool {
                            $dehydrationEvaluationCount++;

                            return true;
                        })
                        ->schema([
                            ...$excludedFields,
                            Field::make('included'),
                        ])
                        ->footer(function () use (&$footerEvaluationCount): array {
                            $footerEvaluationCount++;

                            return [];
                        }),
                ]);

            expect($schema->getState())
                ->toBe(['group' => ['included' => $state['included']]]);

            $dehydrationEvaluationCounts[] = $dehydrationEvaluationCount;
            $footerEvaluationCounts[] = $footerEvaluationCount;
        }

        expect($dehydrationEvaluationCounts[1])
            ->toBe($dehydrationEvaluationCounts[0])
            ->and($footerEvaluationCounts[1])->toBe($footerEvaluationCounts[0]);
    });
});

describe('component self-state access', function (): void {
    test('components can set their own state after they are hydrated', function (): void {
        livewire(new class extends Livewire
        {
            public function form(Schema $form): Schema
            {
                return $form
                    ->components([
                        TextInput::make('foo')
                            ->afterStateHydrated(fn (TextInput $component) => $component->state('bar')),
                    ])
                    ->statePath('data');
            }
        })
            ->assertSchemaStateSet([
                'foo' => 'bar',
            ]);
    });

    test('components can set their own state after they are updated', function (): void {
        livewire(new class extends Livewire
        {
            public function form(Schema $form): Schema
            {
                return $form
                    ->components([
                        TextInput::make('foo')
                            ->afterStateUpdated(fn (TextInput $component) => $component->state('bar')),
                    ])
                    ->statePath('data');
            }
        })
            ->fillForm([
                'foo' => 'baz',
            ])
            ->assertSchemaStateSet([
                'foo' => 'bar',
            ]);
    });

    test('components can inject their own state after they are updated', function (): void {
        livewire(new class extends Livewire
        {
            public function form(Schema $form): Schema
            {
                return $form
                    ->components([
                        TextInput::make('foo')
                            ->afterStateUpdated(fn (TextInput $component, $state) => $component->state(strrev($state))),
                    ])
                    ->statePath('data');
            }
        })
            ->fillForm([
                'foo' => $state = Str::random(),
            ])
            ->assertSchemaStateSet([
                'foo' => strrev($state),
            ]);
    });

    test('components can get their own state from the component object', function (): void {
        livewire(new class extends Livewire
        {
            public function form(Schema $form): Schema
            {
                return $form
                    ->components([
                        TextInput::make('foo')
                            ->afterStateUpdated(fn (TextInput $component) => $component->state(strrev($component->getState()))),
                    ])
                    ->statePath('data');
            }
        })
            ->fillForm([
                'foo' => $state = Str::random(),
            ])
            ->assertSchemaStateSet([
                'foo' => strrev($state),
            ]);
    });

    test('layout components can get their state from the component object', function (): void {
        livewire(new class extends Livewire
        {
            public function form(Schema $form): Schema
            {
                return $form
                    ->components([
                        Section::make(fn (Section $component): string => 'Heading ' . ($component->getState()['foo'] ?? null))
                            ->schema([
                                TextInput::make('foo'),
                            ]),
                    ])
                    ->statePath('data');
            }
        })
            ->fillForm([
                'foo' => $state = Str::random(),
            ])
            ->assertSeeText('Heading ' . $state);
    });

    test('components can inject their old state after it is updated', function (): void {
        livewire(new class extends Livewire
        {
            public $storedOldState;

            public function form(Schema $form): Schema
            {
                return $form
                    ->components([
                        TextInput::make('foo')
                            ->afterStateUpdated(fn ($old) => $this->storedOldState = $old),
                    ])
                    ->statePath('data');
            }
        })
            ->fillForm([
                'foo' => $oldState = Str::random(),
            ])
            ->assertSet('storedOldState', null)
            ->fillForm([
                'foo' => $state = Str::random(),
            ])
            ->assertSet('storedOldState', $oldState)
            ->assertSchemaStateSet([
                'foo' => $state,
            ]);
    });
});

describe('`saved()` and dehydration', function (): void {
    test('components can be excluded from state dehydration using `saved(false)`', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make(Str::random())
                    ->default(Str::random())
                    ->saved(false),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([]);
    });

    test('components can be excluded from state dehydration if their parent component uses `saved(false)`', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                (new Component)
                    ->saved(false)
                    ->schema([
                        Field::make(Str::random())
                            ->default(Str::random()),
                    ]),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([]);
    });

    test('explicit `dehydrated(true)` takes precedence over `saved(false)` for dehydration', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make($statePath = Str::random())
                    ->default($state = Str::random())
                    ->dehydrated(true)
                    ->saved(false),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([$statePath => $state]);
    });

    test('`saved(false)` prevents dehydration when `dehydrated()` is not explicitly set', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make(Str::random())
                    ->default(Str::random())
                    ->saved(false),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([]);
    });

    test('`saved()` evaluates `Closure` values for both saved and unsaved fields', function (): void {
        $savedSchema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make($savedStatePath = Str::random())
                    ->default($savedState = Str::random())
                    ->saved(fn (): bool => true),
            ])
            ->fill();

        expect($savedSchema)
            ->getState()->toBe([$savedStatePath => $savedState]);

        $notSavedSchema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make(Str::random())
                    ->default(Str::random())
                    ->saved(fn (): bool => false),
            ])
            ->fill();

        expect($notSavedSchema)
            ->getState()->toBe([]);
    });

    test('disabled components can be dehydrated when `dehydrated()` is called after `disabled()`', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make($statePath = Str::random())
                    ->default($state = Str::random())
                    ->disabled()
                    ->dehydrated(),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([$statePath => $state]);
    });

    test('disabled components can be saved when `saved()` is called after `disabled()`', function (): void {
        $schema = StateTestLivewire::make()->getSchema('form')
            ->statePath('data')
            ->components([
                Field::make($statePath = Str::random())
                    ->default($state = Str::random())
                    ->disabled()
                    ->saved(),
            ])
            ->fill();

        expect($schema)
            ->getState()->toBe([$statePath => $state]);
    });
});

class StateTestLivewire extends Livewire
{
    public function form(Schema $schema): Schema
    {
        return $schema;
    }
}
