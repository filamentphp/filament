<?php

use Filament\Context;
use Filament\Expression;
use Filament\Expression\Operand;
use Filament\Forms\FormState;
use Illuminate\Http\Request;

it('evaluates state comparisons and membership with JSON types', function (): void {
    $context = new Context(Request::create('/'), new FormState([
        'count' => 1,
        'same' => 1.0,
        'choices' => ['phone', 'email'],
        'object' => ['enabled' => true],
    ]));

    expect(Expression::state('count')->is(1.0)->evaluate($context))->toBeTrue()
        ->and(Expression::state('count')->is('1')->evaluate($context))->toBeFalse()
        ->and(Expression::state('count')->is(true)->evaluate($context))->toBeFalse()
        ->and(Expression::state('count')->is(Expression::state('same'))->evaluate($context))->toBeTrue()
        ->and(Expression::state('missing')->is(null)->evaluate($context))->toBeTrue()
        ->and(Expression::state('count')->isIn(['1', 1.0])->evaluate($context))->toBeTrue()
        ->and(Expression::state('count')->isIn(['1', true])->evaluate($context))->toBeFalse()
        ->and(Expression::state('choices')->isIn(['post', 'phone'])->evaluate($context))->toBeTrue()
        ->and(Expression::state('choices')->isIn([['phone', 'email']])->evaluate($context))->toBeFalse()
        ->and(Expression::state('object')->isIn([(object) ['enabled' => true]])->evaluate($context))->toBeTrue()
        ->and(Expression::state('choices')->isIn([])->evaluate($context))->toBeFalse();
});

it('compares literal and state operands with `is()` and `isNot()`', function (): void {
    $context = new Context(Request::create('/'), new FormState(['count' => 1, 'same' => 1.0, 'text' => '1']));

    expect(Expression::state('count')->is(Expression::value(1.0))->evaluate($context))->toBeTrue()
        ->and(Expression::value(1)->is(Expression::state('same'))->evaluate($context))->toBeTrue()
        ->and(Expression::state('count')->isNot(1.0)->evaluate($context))->toBeFalse()
        ->and(Expression::state('count')->isNot('1')->evaluate($context))->toBeTrue()
        ->and(Expression::state('count')->isNot(Expression::state('same'))->evaluate($context))->toBeFalse()
        ->and(Expression::state('count')->isNot(Expression::state('text'))->evaluate($context))->toBeTrue()
        ->and(Expression::state('count')->isNot(Expression::value(1))->evaluate($context))->toBeFalse()
        ->and(Expression::state('missing')->isNot(null)->evaluate($context))->toBeFalse();
});

it('rejects completed expressions as `is()` and `isNot()` arguments', function (): void {
    $expression = Expression::state('enabled')->isFilled();

    expect(fn (): Expression => Expression::state('other')->is($expression))->toThrow(InvalidArgumentException::class)
        ->and(fn (): Expression => Expression::state('other')->isNot($expression))->toThrow(InvalidArgumentException::class);
});

it('negates JSON membership with `isNotIn()` for scalar and list operands', function (): void {
    $context = new Context(Request::create('/'), new FormState(['choices' => ['phone', 'email']]));

    expect(Expression::value(1)->isNotIn(['1', true])->evaluate($context))->toBeTrue()
        ->and(Expression::value(1)->isNotIn([1.0])->evaluate($context))->toBeFalse()
        ->and(Expression::state('choices')->isNotIn(['post', 'phone'])->evaluate($context))->toBeFalse()
        ->and(Expression::state('choices')->isNotIn(['post'])->evaluate($context))->toBeTrue()
        ->and(Expression::state('choices')->isNotIn([])->evaluate($context))->toBeTrue();
});

it('compares nested objects by own keys and lists positionally in both directions', function (): void {
    $context = new Context(Request::create('/'));
    $pairs = [
        [(object) ['first' => [1, (object) ['a' => null, 'b' => true]], 'second' => []], (object) ['second' => [], 'first' => [1.0, (object) ['b' => true, 'a' => null]]], true],
        [(object) ['a' => null], (object) ['b' => null], false],
        [(object) ['a' => null], (object) ['a' => null, 'b' => null], false],
        [(object) ['nested' => (object) ['a' => 1]], (object) ['nested' => (object) ['a' => '1']], false],
        [(object) ['0' => 'first'], ['first'], false],
        [(object) [], [], false],
        [[1, 2], [2, 1], false],
        [[1], [1, null], false],
        [[null], [false], false],
        [(object) ['__proto__' => null, 'constructor' => 1], (object) ['constructor' => 1.0, '__proto__' => null], true],
    ];

    foreach ($pairs as [$left, $right, $expected]) {
        expect(Expression::value($left)->is($right)->evaluate($context))->toBe($expected)
            ->and(Expression::value($right)->is($left)->evaluate($context))->toBe($expected);
    }
});

it('compares numbers using browser float precision', function (): void {
    $context = new Context(Request::create('/'), new FormState(['large' => 9007199254740993]));

    expect(Expression::value(9007199254740993)->is(9007199254740992)->evaluate($context))->toBeTrue()
        ->and(Expression::state('large')->is(9007199254740992)->evaluate($context))->toBeTrue()
        ->and(Expression::value(9007199254740994)->is(9007199254740992)->evaluate($context))->toBeFalse()
        ->and(Expression::value(-9007199254740993)->is(-9007199254740992)->evaluate($context))->toBeTrue()
        ->and(Expression::value(PHP_INT_MAX)->is((float) PHP_INT_MAX)->evaluate($context))->toBeTrue()
        ->and(Expression::value(-0.0)->is(0)->evaluate($context))->toBeTrue();
});

it('compares decimal text without accepting other numeric text formats', function (): void {
    $context = new Context(Request::create('/'));

    foreach ([12, 12.5, '12', '012', '12.50', str_repeat('9', 400)] as $value) {
        expect(Expression::value($value)->isGreaterThan(10)->evaluate($context))->toBeTrue()
            ->and(Expression::value($value)->isLessThan(10)->evaluate($context))->toBeFalse();
    }

    foreach ([-12, '-12.5', '-' . str_repeat('9', 400)] as $value) {
        expect(Expression::value($value)->isLessThan(-10)->evaluate($context))->toBeTrue()
            ->and(Expression::value($value)->isGreaterThan(-10)->evaluate($context))->toBeFalse();
    }

    foreach (['1e2', '1E2', '+12', '.5', '12.', ' 12', "12\n", '0x10', '', 'Infinity', 'NaN', true, false, null, [], (object) []] as $value) {
        expect(Expression::value($value)->isGreaterThan(-100)->evaluate($context))->toBeFalse()
            ->and(Expression::value($value)->isLessThan(100)->evaluate($context))->toBeFalse();
    }

    expect(Expression::value('10.0')->isGreaterThan(10)->evaluate($context))->toBeFalse()
        ->and(Expression::value('10.0')->isLessThan(10)->evaluate($context))->toBeFalse();
});

it('treats exactly Unicode White_Space and empty JSON containers as blank', function (): void {
    $context = new Context(Request::create('/'));
    $whitespace = "\t\n\v\f\r \u{0085}\u{00A0}\u{1680}\u{2000}\u{2001}\u{2002}\u{2003}\u{2004}\u{2005}\u{2006}\u{2007}\u{2008}\u{2009}\u{200A}\u{2028}\u{2029}\u{202F}\u{205F}\u{3000}";

    foreach ([null, '', $whitespace, "\u{0085}", [], (object) []] as $value) {
        expect(Expression::value($value)->isBlank()->evaluate($context))->toBeTrue()
            ->and(Expression::value($value)->isFilled()->evaluate($context))->toBeFalse();
    }

    foreach (["\u{FEFF}", "\u{200B}", "\0", $whitespace . 'a', false, true, 0, [null], (object) ['a' => null]] as $value) {
        expect(Expression::value($value)->isFilled()->evaluate($context))->toBeTrue()
            ->and(Expression::value($value)->isBlank()->evaluate($context))->toBeFalse();
    }
});

it('requires literal `true` for logic and selects the first matching branch', function (): void {
    $context = new Context(Request::create('/'));

    foreach ([1, 'true', '1', [], (object) [], false, null] as $value) {
        $expression = Expression::value($value)->isTrue();

        expect($expression->evaluate($context))->toBeFalse()
            ->and($expression->not()->evaluate($context))->toBeTrue()
            ->and(Expression::all(Expression::value(true)->isTrue(), $expression)->evaluate($context))->toBeFalse()
            ->and(Expression::any(Expression::value(false)->isTrue(), $expression)->evaluate($context))->toBeFalse()
            ->and(Expression::when($expression, then: 'then', otherwise: 'otherwise')->evaluate($context))->toBe('otherwise');
    }

    expect(Expression::all()->evaluate($context))->toBeTrue()
        ->and(Expression::any()->evaluate($context))->toBeFalse()
        ->and(Expression::value(true)->isTrue()->evaluate($context))->toBeTrue()
        ->and(Expression::value(true)->isTrue()->not()->evaluate($context))->toBeFalse()
        ->and(Expression::all(Expression::value(true)->isTrue(), Expression::value(true)->isTrue())->evaluate($context))->toBeTrue()
        ->and(Expression::any(Expression::value(false)->isTrue(), Expression::value(true)->isTrue())->evaluate($context))->toBeTrue()
        ->and(Expression::when(Expression::value(true)->isTrue(), then: 'then', otherwise: 'otherwise')->evaluate($context))->toBe('then')
        ->and(Expression::switch(Expression::value(1), cases: [['1', 'text'], [1.0, 'first'], [1, 'second']], otherwise: 'fallback')->evaluate($context))->toBe('first')
        ->and(Expression::switch(Expression::value('missing'), cases: [], otherwise: null)->evaluate($context))->toBeNull();
});

it('groups immutable mixed `and()` and `or()` chains from left to right', function (): void {
    $context = new Context(Request::create('/'));
    $first = Expression::value(true)->isTrue();
    $second = Expression::value(false)->isTrue();
    $third = Expression::value(false)->isTrue();
    $either = $first->or($second);
    $mixed = $either->and($third);
    $grouped = $first->or($second->and($third));

    expect($mixed)->not->toBe($either)
        ->and($either)->not->toBe($first)
        ->and($first->evaluate($context))->toBeTrue()
        ->and($second->evaluate($context))->toBeFalse()
        ->and($either->evaluate($context))->toBeTrue()
        ->and($mixed->evaluate($context))->toBeFalse()
        ->and($grouped->evaluate($context))->toBeTrue()
        ->and(Expression::all(Expression::any($first, $second), $third)->evaluate($context))->toBeFalse()
        ->and(Expression::any($first, Expression::all($second, $third))->evaluate($context))->toBeTrue()
        ->and($second->and($third)->or($first)->evaluate($context))->toBeTrue()
        ->and($second->and($third->or($first))->evaluate($context))->toBeFalse();

    foreach ([1, 'true', '1', [], (object) [], false, null] as $value) {
        $expression = Expression::when(Expression::all(), then: $value, otherwise: true);

        expect($first->and($expression)->evaluate($context))->toBeFalse()
            ->and($second->or($expression)->evaluate($context))->toBeFalse()
            ->and($expression->and($first)->evaluate($context))->toBeFalse()
            ->and($expression->or($second)->evaluate($context))->toBeFalse();
    }
});

it('rejects bare operands as `Expression` logic conditions', function (): void {
    foreach ([Expression::state('flag'), Expression::value(true)] as $operand) {
        expect(fn (): Expression => Expression::all($operand))->toThrow(TypeError::class)
            ->and(fn (): Expression => Expression::any($operand))->toThrow(TypeError::class)
            ->and(fn (): Expression => Expression::all()->and($operand))->toThrow(TypeError::class)
            ->and(fn (): Expression => Expression::any()->or($operand))->toThrow(TypeError::class)
            ->and(fn (): Expression => Expression::when($operand, then: 'then', otherwise: 'otherwise'))->toThrow(TypeError::class);
    }
});

it('rejects operands and expressions as literal `when()` and `switch()` branch results', function (): void {
    foreach ([Expression::state('flag'), Expression::value(true), Expression::when(Expression::all(), then: 'yes', otherwise: 'no')] as $result) {
        expect(fn (): Expression => Expression::when(Expression::all(), then: $result, otherwise: false))->toThrow(InvalidArgumentException::class)
            ->and(fn (): Expression => Expression::when(Expression::all(), then: false, otherwise: $result))->toThrow(InvalidArgumentException::class)
            ->and(fn (): Expression => Expression::switch(Expression::state('mode'), cases: [], otherwise: $result))->toThrow(InvalidArgumentException::class)
            ->and(fn (): Expression => Expression::switch(Expression::state('mode'), cases: [['on', $result]], otherwise: 0))->toThrow(InvalidArgumentException::class);
    }
});

it('does not read short-circuited logic and selects literal results', function (): void {
    $context = new class(Request::create('/')) extends Context
    {
        public array $reads = [];

        public function getExpressionValue(string $path): mixed
        {
            $this->reads[] = $path;

            if ($path === 'unselected') {
                throw new RuntimeException('Read an unselected branch.');
            }

            return match ($path) {
                'condition' => true,
                'subject' => 'chosen',
            };
        }
    };
    $unselected = Expression::state('unselected');

    expect(Expression::when(Expression::state('condition')->isTrue(), then: 'selected', otherwise: 'unused')->evaluate($context))->toBe('selected')
        ->and(Expression::when(Expression::value(false)->isTrue(), then: 'unused', otherwise: 'fallback')->evaluate($context))->toBe('fallback')
        ->and(Expression::all(Expression::value(false)->isTrue(), $unselected->isTrue())->evaluate($context))->toBeFalse()
        ->and(Expression::any(Expression::value(true)->isTrue(), $unselected->isTrue())->evaluate($context))->toBeTrue()
        ->and(Expression::value(false)->isTrue()->and($unselected->isTrue())->evaluate($context))->toBeFalse()
        ->and(Expression::value(true)->isTrue()->or($unselected->isTrue())->evaluate($context))->toBeTrue()
        ->and(Expression::switch(Expression::state('subject'), cases: [
            ['other', 'unused'],
            ['chosen', 'selected'],
            ['chosen', 'unused'],
        ], otherwise: 'fallback')->evaluate($context))->toBe('selected')
        ->and($context->reads)->toBe(['condition', 'subject']);
});

it('serializes every operation to the shared expression tree', function (): void {
    $expression = Expression::when(
        Expression::all(
            Expression::state('enabled')->isTrue(),
            Expression::any(Expression::state('name')->isFilled(), Expression::state('name')->isBlank()),
            Expression::state('count')->isGreaterThan(0),
            Expression::state('count')->isLessThan(10),
            Expression::state('name')->is(Expression::state('other')),
            Expression::state('method')->isIn(['phone', 'email']),
        ),
        then: 'Contact details',
        otherwise: null,
    );

    expect($expression->toArray('contact'))->toBe([
        'if' => [
            ['all' => [
                ['eq' => [['state' => 'contact.enabled'], ['value' => true]]],
                ['any' => [
                    ['filled' => ['state' => 'contact.name']],
                    ['not' => ['filled' => ['state' => 'contact.name']]],
                ]],
                ['gt' => [['state' => 'contact.count'], ['value' => 0]]],
                ['lt' => [['state' => 'contact.count'], ['value' => 10]]],
                ['eq' => [['state' => 'contact.name'], ['state' => 'contact.other']]],
                ['in' => [['state' => 'contact.method'], ['value' => ['phone', 'email']]]],
            ]],
            ['value' => 'Contact details'],
            ['value' => null],
        ],
    ])->and(Expression::switch(Expression::state('method'), cases: [['phone', 'Phone'], ['email', 'Email']], otherwise: 'Fallback')->toArray('contact'))->toBe([
        'switch' => ['state' => 'contact.method'],
        'cases' => [['phone', ['value' => 'Phone']], ['email', ['value' => 'Email']]],
        'otherwise' => ['value' => 'Fallback'],
    ])->and(Expression::all()->toArray())->toBe(['all' => []])
        ->and(Expression::any()->toArray())->toBe(['any' => []]);
});

it('resolves relative paths without mutating expressions reused in other containers', function (): void {
    $expression = Expression::state('../name')->is(Expression::state('/name'));
    $state = new FormState(['name' => 'Root', 'contact' => ['name' => 'Contact', 'address' => []]]);
    $context = new Context(Request::create('/'), $state, 'contact.address');

    expect($expression->toArray('contact.address'))->toBe(['eq' => [['state' => 'contact.name'], ['state' => 'name']]])
        ->and($expression->toArray('other'))->toBe(['eq' => [['state' => 'name'], ['state' => 'name']]])
        ->and($expression->evaluate($context))->toBeFalse()
        ->and($expression->evaluate($context->at($state, 'contact')))->toBeTrue()
        ->and(Expression::state('../../../../name')->toArray('contact.address'))->toBe(['state' => 'name'])
        ->and(Expression::state('../../../../name')->evaluate($context))->toBe('Root')
        ->and(Expression::state('/name')->evaluate($context))->toBe('Root')
        ->and(Expression::state('')->toArray('contact.address'))->toBe(['state' => 'contact.address']);

    $operand = Expression::state('name');
    $equal = $operand->is('Root');
    $filled = $operand->isFilled();

    expect($operand->toArray())->toBe(['state' => 'name'])
        ->and($equal->evaluate($context->at($state)))->toBeTrue()
        ->and($filled->evaluate($context->at($state)))->toBeTrue();
});

it('eagerly snapshots JSON literals and preserves objects versus lists on every public output', function (): void {
    $object = (object) ['nested' => (object) ['enabled' => true], 'list' => []];
    $literal = Expression::value($object);
    $context = new Context(Request::create('/'));
    $object->nested->enabled = false;

    $wire = $literal->toArray();
    $result = $literal->evaluate($context);
    $wire['value']->nested->enabled = false;
    $result->nested->enabled = false;

    expect($literal->is((object) ['list' => [], 'nested' => (object) ['enabled' => true]])->evaluate($context))->toBeTrue()
        ->and(json_encode(Expression::value((object) [])->toArray(), JSON_THROW_ON_ERROR))->toBe('{"value":{}}')
        ->and(json_encode(Expression::value([])->toArray(), JSON_THROW_ON_ERROR))->toBe('{"value":[]}')
        ->and(Expression::value(ExpressionTestBackedValue::Email)->evaluate($context))->toBe('email')
        ->and(Expression::value(new class implements JsonSerializable
        {
            public function jsonSerialize(): mixed
            {
                return ['name' => 'Normalized'];
            }
        })->is((object) ['name' => 'Normalized'])->evaluate($context))->toBeTrue();
});

it('normalizes state as browser JSON without mutating the state owner', function (): void {
    $object = (object) ['nested' => (object) ['enabled' => true]];
    $state = new FormState(['object' => $object, 'method' => ExpressionTestBackedValue::Email]);
    $context = new Context(Request::create('/'), $state);
    $result = Expression::state('object')->evaluate($context);
    $result->nested->enabled = false;

    expect($object->nested->enabled)->toBeTrue()
        ->and($state->get('object'))->toBe($object)
        ->and(Expression::state('method')->evaluate($context))->toBe('email')
        ->and(Expression::state('object')->is(['nested' => ['enabled' => true]])->evaluate($context))->toBeTrue();
});

it('rejects invalid JSON eagerly in literals and when read from state', function (): void {
    $recursive = new stdClass;
    $recursive->self = $recursive;
    $context = new Context(Request::create('/'));

    foreach ([INF, -INF, NAN, "\xB1", $recursive, ExpressionTestUnitValue::Email] as $invalid) {
        expect(fn (): Operand => Expression::value($invalid))->toThrow(JsonException::class)
            ->and(fn (): Expression => Expression::value(value: null)->is($invalid))->toThrow(JsonException::class)
            ->and(fn (): Expression => Expression::value(value: null)->isNot($invalid))->toThrow(JsonException::class)
            ->and(fn (): Expression => Expression::value(value: null)->isIn([$invalid]))->toThrow(JsonException::class)
            ->and(fn (): Expression => Expression::value(value: null)->isNotIn([$invalid]))->toThrow(JsonException::class)
            ->and(fn (): Expression => Expression::when(Expression::value(false)->isTrue(), then: $invalid, otherwise: null))->toThrow(JsonException::class)
            ->and(fn (): Expression => Expression::switch(Expression::value(value: null), cases: [[$invalid, null]], otherwise: null))->toThrow(JsonException::class)
            ->and(fn (): Expression => Expression::switch(Expression::value(value: null), cases: [[null, $invalid]], otherwise: null))->toThrow(JsonException::class)
            ->and(fn () => Expression::state('invalid')->evaluate($context->at(new FormState(['invalid' => $invalid]))))->toThrow(JsonException::class);
    }

    expect(fn (): Expression => Expression::value(1)->isGreaterThan(INF))->toThrow(JsonException::class)
        ->and(fn (): Expression => Expression::value(1)->isLessThan(NAN))->toThrow(JsonException::class);
});

enum ExpressionTestBackedValue: string
{
    case Email = 'email';
}

enum ExpressionTestUnitValue
{
    case Email;
}
