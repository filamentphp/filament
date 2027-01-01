<?php

use Filament\Actions\Exports\ExportColumn;
use Filament\Attribute;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Contracts\HasLabel;
use Filament\Forms\SelectOption;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

enum ExportColumnStatus: string implements HasLabel
{
    case Sent = 'sent';

    public function getLabel(): string
    {
        return 'Shipped';
    }
}

enum ExportColumnAttribute: string implements HasAttribute
{
    case Status = 'status';
    case Priority = 'priority';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Status => Attribute::make($this)->label('Order status')->options(ExportColumnStatus::class)->sortable(),
            self::Priority => Attribute::make($this)->options([
                'low' => 'Low',
                SelectOption::group('Urgent', ['high' => 'High']),
                SelectOption::make(false, 'None'),
            ]),
        };
    }
}

it('resolves export labels, visibility and selection without a record', function (): void {
    $context = new Context(Request::create('/'));
    $column = ExportColumn::make('customer.billingAddress.city');

    expect(static fn (): ExportColumn => ExportColumn::make(' '))->toThrow(InvalidArgumentException::class)
        ->and($column->getLabel($context))->toBe('Billing address')
        ->and($column->isVisible($context))->toBeTrue()
        ->and($column->isEnabledByDefault($context))->toBeTrue();

    $column->label(static fn (ExportColumn $column): string => $column->getName())
        ->enabledByDefault(static fn (?Model $record): bool => $record !== null)
        ->hidden()
        ->visible(static fn (): never => throw new LogicException('Hidden takes precedence.'));

    expect($column->getLabel($context))->toBe('customer.billingAddress.city')
        ->and($column->isEnabledByDefault($context))->toBeFalse()
        ->and($column->isHidden($context))->toBeTrue()
        ->and($column->hidden(false)->visible(false)->isHidden($context))->toBeTrue()
        ->and($column->visible()->isHidden($context))->toBeFalse()
        ->and($column->label(null)->getLabel($context))->toBe('Billing address');
});

it('only applies attribute labels and option display values to columns built with `fromAttribute()`', function (): void {
    $context = new Context(Request::create('/'));
    $record = new class extends Model {};
    $status = ExportColumn::fromAttribute(ExportColumnAttribute::Status);
    $plain = ExportColumn::make('status');

    expect($status->getAttributeCase())->toBe(ExportColumnAttribute::Status)
        ->and($status->getLabel($context))->toBe('Order status')
        ->and($status->getFormattedState($context, $record, ['sent', ExportColumnStatus::Sent, 'unknown']))->toBe('Shipped, Shipped, unknown')
        ->and($plain->getAttributeCase())->toBeNull()
        ->and($plain->getLabel($context))->toBe('Status')
        ->and($plain->getFormattedState($context, $record, ['sent', ExportColumnStatus::Sent]))->toBe('sent, sent')
        ->and(ExportColumn::fromAttribute(ExportColumnAttribute::Priority)->getFormattedState($context, $record, ['low', 'high', false]))->toBe('Low, High, None');

    $status->label('Current')->formatStateUsing(static fn (string $state): string => strtoupper($state));

    expect($status->getLabel($context))->toBe('Current')
        ->and($status->getFormattedState($context, $record, 'sent'))->toBe('SENT')
        ->and($status->formatStateUsing(null)->getFormattedState($context, $record, 'sent'))->toBe('Shipped');
});

it('passes the model and options to calculated state and the original item through formatting in order', function (): void {
    $context = new Context(Request::create('/'));
    $record = (new class extends Model {})->forceFill(['tags' => 'first|second|first']);
    $column = ExportColumn::make('tags')
        ->state(static fn (Model $record): string => $record->tags)
        ->separator(static fn (array $options): string => $options['delimiter'])
        ->distinctList()
        ->formatStateUsing(static fn (Model $order): string => $order === $record ? 'alpha beta gamma' : 'wrong record')
        ->limit(static fn (string $state): int => $state === 'first' ? 3 : 8, end: static fn (string $state): string => "<{$state}>")
        ->words(static fn (string $state): int => $state === 'first' ? 2 : 1, end: '!')
        ->prefix(static fn (string $state): string => "[{$state}:")
        ->suffix(']');

    expect($column->hasState())->toBeTrue()
        ->and($column->getFormattedState($context, $record, 'ignored', ['delimiter' => '|']))->toBe('[first:alp<first>], [second:alpha!]')
        ->and($context->getSubject())->toBeNull();

    $column->state(null)->separator(null)->distinctList(false)->formatStateUsing(null)->limit(null)->words(null)->prefix(null)->suffix(null)->listAsJson();

    expect($column->hasState())->toBeFalse()
        ->and($column->getFormattedState($context, $record, [0, 0, ['name' => 'North']]))->toBe('[0,0,{"name":"North"}]')
        ->and($column->listAsJson(false)->getFormattedState($context, $record, collect(['One', 'Two'])))->toBe('One, Two');
});

it('formats blank values and zero without adding affixes to blank results', function (): void {
    $context = new Context(Request::create('/'));
    $record = new class extends Model {};
    $column = ExportColumn::make('total')->default(static fn (): int => 0)->prefix('$')->suffix(' USD');

    expect($column->getFormattedState($context, $record, null))->toBe('$0 USD')
        ->and($column->default(null)->getFormattedState($context, $record, null))->toBeNull()
        ->and($column->getFormattedState($context, $record, 0))->toBe('$0 USD');

    $column->formatStateUsing(static fn (?string $state): string => $state === null ? 'none' : '');

    expect($column->getFormattedState($context, $record, null))->toBe('$none USD')
        ->and($column->getFormattedState($context, $record, 'ignored'))->toBe('');
});

it('exports `false` as `0`, except in a JSON list', function (): void {
    $context = new Context(Request::create('/'));
    $record = new class extends Model {};
    $format = static fn (ExportColumn $column, mixed $state): ?string => $column->getFormattedState($context, $record, $state);

    expect($format(ExportColumn::make('is_active'), false))->toBe('0')
        ->and($format(ExportColumn::make('is_active')->prefix('is:'), false))->toBe('is:0')
        ->and($format(ExportColumn::make('is_active')->suffix('/1'), false))->toBe('0/1')
        ->and($format(ExportColumn::make('is_active')->limit(5)->words(1), false))->toBe('0')
        ->and($format(ExportColumn::make('status')->formatStateUsing(static fn (): bool => false), 'draft'))->toBe('0')
        ->and($format(ExportColumn::make('is_active'), [true, false, null]))->toBe('1, 0, ')
        ->and($format(ExportColumn::make('is_active')->listAsJson(), [true, false, null]))->toBe('[true,false,null]');
});

it('describes the same relationship reads as table columns and replaces a calculated state in either order', function (): void {
    $context = new Context(Request::create('/'));
    $column = ExportColumn::make('items_total')->state(1);
    $tableColumn = TextColumn::make('items_total');

    foreach (['counts', 'exists', 'avg', 'max', 'min', 'sum'] as $method) {
        $arguments = [static fn (): string => 'items'];

        if (! in_array($method, ['counts', 'exists'], true)) {
            $arguments[] = static fn (): string => 'amount';
        }

        expect($column->{$method}(...$arguments)->getAggregate($context))->toBe($tableColumn->{$method}(...$arguments)->getAggregate($context))
            ->and($column->hasState())->toBeFalse();
    }

    expect($column->state(0)->getAggregate($context))->toBeNull()
        ->and($column->hasState())->toBeTrue()
        ->and($column->counts('items')->counts(null)->hasAggregate())->toBeFalse();
});
