<?php

use Filament\Actions\Action;
use Filament\Actions\ActionTrigger;
use Filament\Actions\BulkAction;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ImportAction;
use Filament\Actions\RecordAction;
use Filament\Actions\ViewAction;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\ModalTableSelect;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\RichEditor\RichContentCustomBlock;
use Filament\Schema;
use Filament\Schemas\Components\Chart;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Surface;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Upload;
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
    if ($class === Chart::class) {
        return Chart::make('line');
    }

    // A block needs a name, even though typed blocks can supply a default one.
    if ($class === Block::class) {
        return Block::make('probe');
    }

    $owner = $class::make(...array_fill(0, new ReflectionMethod($class, 'make')->getNumberOfRequiredParameters(), 'probe'));

    // A builder reads its item settings for each item, so it needs an item, as a repeater has by default.
    if ($owner instanceof Builder) {
        $owner->blocks([Block::make('probe')])->default([['type' => 'probe', 'data' => []]]);
    }

    if ($owner instanceof Section) {
        $owner->key('section');
    }

    if ($owner instanceof Tab) {
        $owner->label('Profile');
    }

    if ($owner instanceof Table) {
        $owner->columns([TextColumn::make('name')])->records(static fn (): array => []);
    }

    // An editor reads its block and panel settings only once it has blocks or merge tags, and its image settings with attachments.
    if ($owner instanceof RichEditor) {
        $owner->richContent(RichContent::make()->customBlocks([BooleanSettingBlock::class])->upload(Upload::make('images')))
            ->customBlocks([BooleanSettingBlock::class])->mergeTags(['name']);
    }

    if ($owner instanceof ModalTableSelect) {
        $owner->tableConfiguration(Table::make()->columns([TextColumn::make('name')]));
    }

    if ($owner instanceof CreateAction) {
        $owner->label('Create');
    }

    // Only a direct operation without a form reads `requiresConfirmation()`.
    if ($owner instanceof ExportAction) {
        $owner->schema(null);
    } elseif ($class === Action::class) {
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

            // These actions always open their own form, so they reject or ignore confirmation.
            if ($method->getName() === 'requiresConfirmation' && in_array($class, [CreateAction::class, EditAction::class, ImportAction::class, ViewAction::class], true)) {
                continue;
            }

            // A modal table select replaces the select input, so it inherits but never reads its affixes or option list settings.
            if ($class === ModalTableSelect::class && in_array($method->getName(), [
                'inlinePrefix', 'inlineSuffix', 'native', 'prefix', 'prefixAction', 'prefixActions', 'prefixIcon', 'searchLabels', 'searchValues',
                'selectablePlaceholder', 'suffix', 'suffixAction', 'suffixActions', 'suffixIcon', 'wrapOptionLabels',
            ], true)) {
                continue;
            }

            // `url()` would replace the bulk operation, which `BulkAction` rejects.
            if ($method->getName() === 'url' && is_a($class, BulkAction::class, true)) {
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

        // Read the trigger settings without mounting a resource record or a table selection.
        if ($owner instanceof RecordAction || $owner instanceof BulkAction) {
            match ($method) {
                'hidden', 'visible' => $owner->getHiddenExpression(),
                'grow' => $owner->getGrowthProps($context),
                'createAnother' => $owner->getCreateAnotherAction(),
                default => $owner->getProps($context),
            };

            return;
        }

        Schema::render([$owner instanceof Field ? Form::make('form')->schema([$owner]) : $owner], $context);

        // A builder reads some block settings, such as `hiddenLabel()`, only for its items.
        if ($owner instanceof Block) {
            Schema::render([Form::make('form')->schema([Builder::make('probe')->blocks([$owner])->default([['type' => 'probe', 'data' => []]])])], $context);
        }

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
                'nestedRecursiveRule', 'nestedRecursiveRules' => $owner->getNestedRecursiveValidationRules($context),
                default => $owner->getRules($context),
            };
        }
    })->toThrow(LogicException::class, 'A boolean setting expression must return a boolean.');
})->with(booleanSettings());

it('rejects unsupported action settings before evaluating their conditions', function (): void {
    $condition = Expression::state('probe')->is('yes');

    expect(static fn (): EditAction => EditAction::make()->requiresConfirmation($condition))
        ->toThrow(LogicException::class, 'Edit actions always open their form')
        ->and(static fn (): array => ViewAction::make()->requiresConfirmation($condition)->getSurfaces())
        ->toThrow(LogicException::class, 'A view action only displays a record')
        ->and(static fn (): BulkAction => BulkAction::make('archive')->url('/', $condition))
        ->toThrow(LogicException::class, 'instead of replacing the bulk action');
});

it('finds the boolean settings it guards', function (): void {
    expect(booleanSettings())
        ->toHaveKey('Filament\Schemas\Components\Section::aside($condition)')
        ->toHaveKey('Filament\Schemas\Components\Modal::stickyHeader($condition)')
        ->toHaveKey('Filament\Forms\Components\TextInput::required($condition)')
        ->toHaveKey('Filament\Schemas\Components\Section::collapsible($condition)')
        ->not->toHaveKey('Filament\Forms\Components\TextInput::autocomplete($autocomplete)');
});

class BooleanSettingBlock extends RichContentCustomBlock
{
    public static function getId(): string
    {
        return 'probe';
    }

    public static function toHtml(array $config, array $data): string
    {
        return '';
    }
}
