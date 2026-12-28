<?php

use Filament\Context;
use Filament\Expression;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Schema;
use Illuminate\Http\Request;
use Illuminate\Support\Fluent;
use Illuminate\Support\HtmlString;

/** @param array<string, mixed> $subject */
function renderKeyValueEntry(KeyValueEntry $entry, array $subject = []): object
{
    return Schema::render(Schema::make()->subject($subject)->components([$entry]), new Context(Request::create('/')))[0]['props'];
}

it('reads rows from collections, keeps text plain and passes the rows to presentation callbacks', function (): void {
    $props = renderKeyValueEntry(
        KeyValueEntry::make('meta')
            ->keyLabel(Expression::when(Expression::state('missing')->isFilled(), then: 'Unused', otherwise: ' '))
            ->valueLabel(static fn (array $state): string => $state[1]['value']),
        ['meta' => collect(['<b>Key</b>' => new HtmlString('<i>Value</i>'), 'tags' => ['Ä', 'a/b']])],
    );

    expect($props->rows)->toBe([
        ['key' => '<b>Key</b>', 'value' => '<i>Value</i>'],
        ['key' => 'tags', 'value' => '["Ä","a/b"]'],
    ])
        ->and($props->keyLabel)->toBe('Key')
        ->and($props->valueLabel)->toBe('["Ä","a/b"]')
        ->and($props->state)->toBeNull();
});

it('reads decoded JSON objects and rows of `Arrayable` objects', function (mixed $state, array $rows): void {
    $entry = KeyValueEntry::make('meta')->state($state);

    expect($entry->getState(new Context(Request::create('/'))))->toBe($rows);
})->with([
    'decoded JSON object' => [json_decode('{"a":1}'), [['key' => 'a', 'value' => 1]]],
    'numeric JSON object keys' => [json_decode('{"0":{"nested":"A"}}'), [['key' => '0', 'value' => '{"nested":"A"}']]],
    'JSON object resembling rows' => [json_decode('{"0":{"key":"sku","value":"ABC"}}'), [['key' => '0', 'value' => '{"key":"sku","value":"ABC"}']]],
    'fluent rows' => [[new Fluent(['key' => 'a', 'value' => 1])], [['key' => 'a', 'value' => 1]]],
    'collection rows' => [collect([collect(['key' => 'a', 'value' => 1])]), [['key' => 'a', 'value' => 1]]],
]);

it('returns the rows from `getState()`', function (): void {
    $entry = KeyValueEntry::make('meta')->state([['key' => 7, 'value' => true]]);

    expect($entry->getState(new Context(Request::create('/'))))->toBe([['key' => '7', 'value' => true]]);
});

it('rejects data that is not a map or a list of rows', function (mixed $state, string $message): void {
    expect(static fn (): object => renderKeyValueEntry(KeyValueEntry::make('meta')->state($state)))
        ->toThrow(LogicException::class, $message);
})->with([
    'text' => ['{"a":1}', 'requires a map of keys to values or a list of rows'],
    'row without a key' => [[['value' => 'A']], 'requires a string or integer key'],
    'infinite value' => [['a' => INF], 'finite number'],
]);
