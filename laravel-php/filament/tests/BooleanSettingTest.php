<?php

use Filament\Actions\Action;
use Filament\Actions\ActionTrigger;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Surface;
use Illuminate\Http\Request;

/**
 * Setters that can't be exercised generically, by class (and its subclasses) and method, with the reason.
 *
 * @var array<string, string>
 */
const UNEXERCISED_BOOLEAN_SETTINGS = [
    ActionTrigger::class . '::relationship' => 'Actions and action groups reject relationships before evaluating their conditions.',
    Field::class . '::relationship' => 'A field rejects any relationship condition, so its condition never holds an expression.',
    Form::class . '::relationship' => 'A form rejects any relationship, which goes on a layout inside it.',
];

function isUnexercisedBooleanSetting(string $class, string $method): bool
{
    foreach (array_keys(UNEXERCISED_BOOLEAN_SETTINGS) as $setting) {
        [$owner, $name] = explode('::', $setting);

        if (($name === $method) && is_a($class, $owner, allow_string: true)) {
            return true;
        }
    }

    return false;
}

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

        // Internal classes without `make()`, such as a repeater's items, are never configured by apps.
        if (! $reflection->hasMethod('make') || ! $reflection->getMethod('make')->isPublic()) {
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

/** A placeholder for a required parameter that isn't the one being tested. */
function placeholderArgument(ReflectionParameter $parameter): mixed
{
    if ($parameter->isDefaultValueAvailable()) {
        return $parameter->getDefaultValue();
    }

    if ($parameter->allowsNull()) {
        return null;
    }

    $type = $parameter->getType();
    $names = $type instanceof ReflectionUnionType
        ? array_map(static fn (ReflectionNamedType $type): string => $type->getName(), $type->getTypes())
        : [$type instanceof ReflectionNamedType ? $type->getName() : 'mixed'];

    return match (true) {
        in_array('string', $names, true), in_array('mixed', $names, true) => 'probe',
        in_array('bool', $names, true) => true,
        in_array('int', $names, true) => 1,
        in_array('array', $names, true) => [],
        in_array(Action::class, $names, true) => Action::make('probe'),
        default => throw new LogicException("No placeholder for [{$parameter->getDeclaringClass()?->getName()}::{$parameter->getDeclaringFunction()->getName()}()] parameter [\${$parameter->getName()}]."),
    };
}

function makeBooleanSettingOwner(string $class): Component | Surface
{
    $make = new ReflectionMethod($class, 'make');
    $owner = $class::make(...array_map(placeholderArgument(...), $make->getParameters()));

    // An action reads `requiresConfirmation()` only once it has an operation to confirm.
    if ($owner instanceof Action) {
        $owner->action(static fn () => null);
    }

    return $owner;
}

/** @return list<array{string, string, string}> */
function booleanSettings(): array
{
    $settings = [];

    foreach (booleanSettingOwners() as $class) {
        foreach (new ReflectionClass($class)->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || isUnexercisedBooleanSetting($class, $method->getName())) {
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

/** Runs every public read of `$owner` that a context alone can call, and returns the first boolean setting rejection. */
function booleanSettingRejection(Component | Surface $owner): ?string
{
    $context = new Context(Request::create('/'));
    $reads = [];

    if ($owner instanceof Surface) {
        $reads[] = static fn () => $owner->definition($context, 'probe', Section::make()->key('owner'));
    } else {
        $reads[] = static fn () => Schema::render([$owner instanceof Field ? Form::make('form')->schema([$owner]) : $owner], $context);
    }

    foreach (new ReflectionClass($owner)->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        $parameters = $method->getParameters();

        if ($method->isStatic() || ($parameters === []) || ((string) $parameters[0]->getType() !== Context::class)) {
            continue;
        }

        if (array_filter(array_slice($parameters, 1), static fn (ReflectionParameter $parameter): bool => ! $parameter->isOptional()) !== []) {
            continue;
        }

        $reads[] = static fn () => $method->invoke($owner, $context);
    }

    foreach ($reads as $read) {
        try {
            $read();
        } catch (Throwable $exception) {
            if ($exception->getMessage() === 'A boolean setting expression must return a boolean.') {
                return $exception->getMessage();
            }
        }
    }

    return null;
}

it('rejects an expression that returns a non-boolean in a dormant branch', function (string $class, string $method, string $parameter): void {
    $owner = makeBooleanSettingOwner($class);
    $dormant = Expression::when(Expression::state('probe')->is('never'), then: 'false', otherwise: true);
    $arguments = [];

    foreach (new ReflectionMethod($class, $method)->getParameters() as $candidate) {
        $arguments[$candidate->getName()] = $candidate->getName() === $parameter ? $dormant : placeholderArgument($candidate);
    }

    try {
        $owner->{$method}(...$arguments);
    } catch (LogicException $exception) {
        expect($exception->getMessage())->toBe('A boolean setting expression must return a boolean.');

        return;
    }

    expect(booleanSettingRejection($owner))
        ->toBe('A boolean setting expression must return a boolean.', "{$class}::{$method}() reads \${$parameter} without `evaluateBoolean()`.");
})->with(booleanSettings());

it('finds the boolean settings it guards', function (): void {
    expect(booleanSettings())
        ->toHaveKey('Filament\Schemas\Components\Section::aside($condition)')
        ->toHaveKey('Filament\Schemas\Components\Modal::stickyHeader($condition)')
        ->toHaveKey('Filament\Forms\Components\TextInput::required($condition)')
        ->toHaveKey('Filament\Schemas\Components\Section::collapsible($condition)')
        ->not->toHaveKey('Filament\Forms\Components\TextInput::autocomplete($autocomplete)');
});
