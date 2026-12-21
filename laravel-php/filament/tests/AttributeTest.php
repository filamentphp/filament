<?php

use Filament\Attribute;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Forms\Components\TextInput;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

enum OrderAttribute: string implements HasAttribute
{
    case Total = 'total';
    case Status = 'status';
    case Country = 'country';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Total => Attribute::make($this)
                ->label('Order total')
                ->rules(['numeric'])
                ->rules(['min:0'])
                ->sortable()
                ->description('Amount in cents'),
            self::Status => Attribute::make($this)->dependsOn(self::Country)->searchable(),
            self::Country => Attribute::make($this),
        };
    }
}

enum AttributeStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
}

it('describes an order without coupling the record to its attributes', function (): void {
    $record = new class
    {
        public int $total;

        public ?AttributeStatus $status;

        public string $country;
    };
    $context = new Context(Request::create('/'));
    $actual = [];

    foreach (OrderAttribute::cases() as $case) {
        $attribute = $case->getAttribute();
        $options = $attribute->getOptions($record);
        $actual[] = [
            'name' => $attribute->getName(),
            'label' => $attribute->getLabel(),
            'ruleCount' => count(array_merge(...array_column($attribute->getRules(), 0))),
            'sortable' => $attribute->isSortable($context),
            'searchable' => $attribute->isSearchable($context),
            'dependencies' => $attribute->getDependencies(),
            'description' => $attribute->getDescription($context),
            'nullable' => $attribute->isNullable($record),
            'options' => $options === null ? [] : array_column($options::cases(), 'value'),
        ];
    }

    expect($actual)->toBe(json_decode(file_get_contents(__DIR__ . '/../../../conformance/attributes.json'), true, flags: JSON_THROW_ON_ERROR))
        ->and(OrderAttribute::Total->getAttribute()->getType($record::class))->toBe('int');
});

it('infers enum options from casts unless explicitly overridden', function (): void {
    $record = new class extends Model
    {
        protected $casts = ['status' => AttributeStatus::class, 'total' => 'decimal:2'];
    };
    $attribute = OrderAttribute::Status->getAttribute();

    expect($attribute->getOptions($record::class))->toBe(AttributeStatus::class)
        ->and($attribute->isNullable($record))->toBeNull()
        ->and($attribute->options([])->getOptions($record))->toBe([])
        ->and($attribute->options(null)->getOptions($record))->toBe(AttributeStatus::class)
        ->and(OrderAttribute::Total->getAttribute()->getType($record))->toBe('string')
        ->and(OrderAttribute::Country->getAttribute()->getType($record))->toBeNull();
});

it('preserves conditional rules and labels until the field has a context', function (): void {
    $attribute = OrderAttribute::Total->getAttribute()
        ->label(static fn (Request $request): string => $request->path())
        ->rules(static fn (): array => ['max:100'], static fn (Request $request): bool => $request->is('refund'));
    $field = TextInput::make($attribute->getName())->label($attribute->getLabel());

    foreach ($attribute->getRules() as [$rules, $condition]) {
        $field->rules($rules, $condition);
    }

    $refund = new Context(Request::create('/refund'));
    $edit = new Context(Request::create('/edit'));

    expect($field->getLabel($refund))->toBe('refund')
        ->and($field->getRules($refund))->toContain('numeric', 'min:0', 'max:100')
        ->and($field->getLabel($edit))->toBe('edit')
        ->and($field->getRules($edit))->not->toContain('max:100');
});

it('keeps callbacks deferred and view and update decisions independent', function (): void {
    $context = new Context(Request::create('/'));
    $options = static fn (): array => ['paid' => 'Paid'];
    $attribute = OrderAttribute::Status->getAttribute()
        ->options($options)
        ->authorizeView(Response::denyAsNotFound())
        ->authorizeUpdate(static fn (Context $context): Response => Response::deny($context->request->path()))
        ->sortable(static fn (): bool => true)
        ->searchable(false);

    expect($attribute->getOptions())->toBe($options)
        ->and($attribute->isSortable($context))->toBeTrue()
        ->and($attribute->isSearchable($context))->toBeFalse()
        ->and($attribute->getViewAuthorizationResponse($context)->status())->toBe(404)
        ->and($attribute->getUpdateAuthorizationResponse($context)->message())->toBe('/')
        ->and($attribute->authorizeUpdate(null)->getUpdateAuthorizationResponse($context)->allowed())->toBeTrue();
});
