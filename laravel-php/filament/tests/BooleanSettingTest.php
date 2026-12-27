<?php

use Filament\Actions\Action;
use Filament\Actions\ActionTrigger;
use Filament\Actions\CreateAction;
use Filament\Actions\ResourceAction;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Surface;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;

/** @return list<class-string<Component | Surface>> */
function booleanSettingOwners(): array
{
    $source = realpath(__DIR__ . '/../src');
    $classes = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $class = 'Filament\\' . str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), strlen($source) + 1));

        if (! class_exists($class)) {
            continue;
        }

        $reflection = new ReflectionClass($class);

        if ($reflection->isAbstract() || ! ($reflection->isSubclassOf(Component::class) || $reflection->isSubclassOf(Surface::class))) {
            continue;
        }

        // Internal classes, such as a repeater's items or a query builder's rules, are never configured by apps.
        if (! $reflection->hasMethod('make') || ! $reflection->getMethod('make')->isPublic() || str_contains((string) $reflection->getDocComment(), '@internal')) {
            continue;
        }

        $classes[] = $class;
    }

    sort($classes);

    return $classes;
}

function acceptsBooleanExpression(ReflectionParameter $parameter): bool
{
    $type = $parameter->getType();
    $names = $type instanceof ReflectionUnionType
        ? array_map(static fn (ReflectionNamedType $type): string => $type->getName(), $type->getTypes())
        : [];

    // Only boolean settings: `bool | string` ones, such as `autocomplete()`, take expressions that work out text.
    sort($names);

    return array_values(array_diff($names, ['null'])) === [Closure::class, Expression::class, 'bool'];
}

function makeBooleanSettingOwner(string $class): Component | Surface
{
    $owner = $class::make(...array_fill(0, new ReflectionMethod($class, 'make')->getNumberOfRequiredParameters(), 'probe'));

    if ($owner instanceof Section) {
        $owner->key('section');
    }

    if ($owner instanceof Tab) {
        $owner->label('Profile');
    }

    if ($owner instanceof Table) {
        $owner->columns([TextColumn::make('name')])->records(static fn (): array => []);
    }

    if ($owner instanceof ResourceAction) {
        test()->actingAs(new GenericUser(['id' => 1]));
        $record = (new User)->newFromBuilder(['id' => 1]);

        return Resource::make(User::class)->actions([$owner])->getAction($owner->getKey())->subject($record);
    }

    // An action reads `requiresConfirmation()` only once it has an operation to confirm.
    if ($owner instanceof Action) {
        $owner->action(static fn () => null);
    }

    return $owner;
}

/** @return array<string, array{string, string, string}> */
function booleanSettings(): array
{
    $settings = [];

    foreach (booleanSettingOwners() as $class) {
        foreach (new ReflectionClass($class)->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic()) {
                continue;
            }

            // A create action always opens its form, so it rejects `requiresConfirmation()`.
            if ($method->getName() === 'requiresConfirmation' && is_a($class, CreateAction::class, true)) {
                continue;
            }

            // Actions, fields and forms reject relationship conditions before evaluating them.
            if (($method->getName() === 'relationship') && (
                is_a($class, ActionTrigger::class, true) ||
                is_a($class, Field::class, true) ||
                is_a($class, Form::class, true)
            )) {
                continue;
            }

            foreach ($method->getParameters() as $parameter) {
                if (acceptsBooleanExpression($parameter)) {
                    $settings["{$class}::{$method->getName()}(\${$parameter->getName()})"] = [$class, $method->getName(), $parameter->getName()];
                }
            }
        }
    }

    ksort($settings);

    return $settings;
}

it('rejects an expression that returns a non-boolean in a dormant branch', function (string $class, string $method, string $parameter): void {
    $owner = makeBooleanSettingOwner($class);
    $dormant = Expression::when(Expression::state('probe')->is('never'), then: 'false', otherwise: true);
    $arguments = [$parameter => $dormant];

    foreach (new ReflectionMethod($class, $method)->getParameters() as $candidate) {
        if (! $candidate->isOptional() && ($candidate->getName() !== $parameter)) {
            $arguments[$candidate->getName()] = match ($candidate->getName()) {
                'action' => Action::make('probe')->button(),
                'actions' => [Action::make('probe')->button()],
                default => 'probe',
            };
        }
    }

    expect(static function () use ($owner, $method, $arguments): void {
        $owner->{$method}(...$arguments);
        $context = new Context(Request::create('/'));

        if ($owner instanceof Surface) {
            $owner->definition($context, 'probe', Section::make()->key('owner'));

            return;
        }

        if ($method === 'relationship') {
            $owner->getRelationshipCondition($context);

            return;
        }

        Schema::render([$owner instanceof Field ? Form::make('form')->schema([$owner]) : $owner], $context);

        // Display components don't render their disabled state, and some field settings only apply after rendering.
        if ($method === 'disabled') {
            $owner->isDisabled($context);
        }

        if ($owner instanceof Field) {
            match ($method) {
                'submitted' => $owner->isSubmitted($context),
                'submittedWhenHidden' => $owner->isSubmittedWhenHidden($context),
                'submittedWhenDisabled' => $owner->isSubmittedWhenDisabled($context),
                'validated' => $owner->isValidated($context),
                'showAllValidationMessages' => $owner->shouldShowAllValidationMessages($context),
                'partiallyRenderAfterStateUpdated' => $owner->getComponentsToPartiallyRenderAfterStateUpdated($context),
                default => $owner->getRules($context),
            };
        }
    })->toThrow(LogicException::class, 'A boolean setting expression must return a boolean.');
})->with(booleanSettings());

it('finds the boolean settings it guards', function (): void {
    expect(booleanSettings())
        ->toHaveKey('Filament\Schemas\Components\Section::aside($condition)')
        ->toHaveKey('Filament\Schemas\Components\Modal::stickyHeader($condition)')
        ->toHaveKey('Filament\Forms\Components\TextInput::required($condition)')
        ->toHaveKey('Filament\Schemas\Components\Section::collapsible($condition)')
        ->not->toHaveKey('Filament\Forms\Components\TextInput::autocomplete($autocomplete)');
});
