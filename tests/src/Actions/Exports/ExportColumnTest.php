<?php

use Filament\Actions\Exports\ExportColumn;
use Filament\Tests\Fixtures\Enums\IntegerBackedEnum;
use Filament\Tests\Fixtures\Enums\NavigationGroupEnum;
use Filament\Tests\TestCase;

uses(TestCase::class);

// Overrides `getState()` so formula injection sanitization can be tested
// without a backing record (`getState()` returns `null` without one).
class FakeStateExportColumn extends ExportColumn
{
    protected mixed $fakeState = null;

    public function fakeState(mixed $state): static
    {
        $this->fakeState = $state;

        return $this;
    }

    public function getState(): mixed
    {
        return $this->fakeState;
    }
}

describe('construction', function (): void {
    it('can be constructed with a name', function (): void {
        $column = ExportColumn::make('title');

        expect($column->getName())->toBe('title');
    });

    it('throws `InvalidArgumentException` when name is blank', function (): void {
        ExportColumn::make('');
    })->throws(InvalidArgumentException::class);
});

describe('`getLabel()` logic', function (): void {
    it('auto-generates label from simple name', function (): void {
        $column = ExportColumn::make('first_name');

        expect($column->getLabel())->toBe('First name');
    });

    it('auto-generates label from dotted name using segment before last dot', function (): void {
        $column = ExportColumn::make('author.name');

        expect($column->getLabel())->toBe('Author');
    });

    it('uses custom label over auto-generated', function (): void {
        $column = ExportColumn::make('title')
            ->label('Post Title');

        expect($column->getLabel())->toBe('Post Title');
    });

    it('can set label with a `Closure`', function (): void {
        $column = ExportColumn::make('title')
            ->label(static fn (): string => 'Dynamic');

        expect($column->getLabel())->toBe('Dynamic');
    });
});

describe('enabled by default', function (): void {
    it('defaults `isEnabledByDefault()` to `true`', function (): void {
        $column = ExportColumn::make('title');

        expect($column->isEnabledByDefault())->toBeTrue();
    });

    it('can set `enabledByDefault()` to `false`', function (): void {
        $column = ExportColumn::make('title')
            ->enabledByDefault(false);

        expect($column->isEnabledByDefault())->toBeFalse();
    });

    it('can set `enabledByDefault()` with a `Closure`', function (): void {
        $column = ExportColumn::make('title')
            ->enabledByDefault(static fn (): bool => false);

        expect($column->isEnabledByDefault())->toBeFalse();
    });
});

it('returns `null` from `getDefaultName()`', function (): void {
    expect(ExportColumn::getDefaultName())->toBeNull();
});

it('returns `null` from `getExporter()` by default', function (): void {
    $column = ExportColumn::make('title');

    expect($column->getExporter())->toBeNull();
});

it('returns `null` from `getRecord()` when no exporter set', function (): void {
    $column = ExportColumn::make('title');

    expect($column->getRecord())->toBeNull();
});

describe('formula injection protection', function (): void {
    it('does not sanitize formula triggers by default', function (string $value): void {
        $column = FakeStateExportColumn::make('title')
            ->fakeState($value);

        expect($column->shouldPreventFormulaInjection())->toBeFalse();
        expect($column->getFormattedState())->toBe($value);
    })->with([
        '-5',
        '+44 1234 567890',
        '=1+1',
        '@SUM(A1:A2)',
    ]);

    it('prefixes formula triggers with a single quote when `preventFormulaInjection()` is enabled', function (string $value, string $expected): void {
        $column = FakeStateExportColumn::make('title')
            ->preventFormulaInjection()
            ->fakeState($value);

        expect($column->getFormattedState())->toBe($expected);
    })->with([
        ['=1+1', "'=1+1"],
        ['+44 1234 567890', "'+44 1234 567890"],
        ['-2+3+cmd', "'-2+3+cmd"],
        ['@SUM(A1:A2)', "'@SUM(A1:A2)"],
        ["\tTabbed", "'\tTabbed"],
        ["\rReturn", "'\rReturn"],
        // `is_numeric()` accepts a leading tab or carriage return, but these are
        // formula triggers, so they must still be escaped rather than skipped.
        ["\t5", "'\t5"],
        ["\r5", "'\r5"],
        // League CSV drops a byte order mark from the start of a document, which
        // would leave the character after it at the start of the first cell.
        ["\u{FEFF}=1+1", "'\u{FEFF}=1+1"],
        ["\u{FEFF}\u{FEFF}=1+1", "'\u{FEFF}\u{FEFF}=1+1"],
        'UTF-16LE byte order mark' => ["\xFF\xFE=1+1", "'\xFF\xFE=1+1"],
        'UTF-32BE byte order mark' => ["\x00\x00\xFE\xFF=1+1", "'\x00\x00\xFE\xFF=1+1"],
    ]);

    it('leaves purely numeric strings untouched when enabled, even when they start with a formula trigger', function (string $value): void {
        $column = FakeStateExportColumn::make('title')
            ->preventFormulaInjection()
            ->fakeState($value);

        expect($column->getFormattedState())->toBe($value);
    })->with([
        '-5',
        '+42',
        '-3.14',
        '1.5e3',
    ]);

    it('leaves safe values untouched when enabled', function (): void {
        $column = FakeStateExportColumn::make('title')
            ->preventFormulaInjection()
            ->fakeState('Hello world');

        expect($column->getFormattedState())->toBe('Hello world');
    });

    it('sanitizes the final `Stringable` returned by `formatStateUsing()`', function (): void {
        $column = FakeStateExportColumn::make('title')
            ->preventFormulaInjection()
            ->fakeState('Safe input')
            ->formatStateUsing(static fn (): Stringable => new class implements Stringable
            {
                public function __toString(): string
                {
                    return '=2+3';
                }
            });

        expect($column->getFormattedState())->toBe("'=2+3");
    });

    it('passes through empty and `null` states when enabled', function (mixed $value, ?string $expected): void {
        $column = FakeStateExportColumn::make('title')
            ->preventFormulaInjection()
            ->fakeState($value);

        expect($column->getFormattedState())->toBe($expected);
    })->with([
        ['', ''],
        [null, null],
    ]);

    it('formats array state before sanitizing when enabled', function (bool $isListedAsJson, string $expected): void {
        $column = FakeStateExportColumn::make('title')
            ->preventFormulaInjection()
            ->listAsJson($isListedAsJson)
            ->fakeState(['=danger', 'safe']);

        expect($column->getFormattedState())->toBe($expected);
    })->with([
        'list' => [false, "'=danger, safe"],
        'JSON' => [true, '["=danger","safe"]'],
    ]);

    it('can set `preventFormulaInjection()` with a `Closure`', function (): void {
        $column = FakeStateExportColumn::make('title')
            ->preventFormulaInjection(static fn (): bool => true)
            ->fakeState('=1+1');

        expect($column->shouldPreventFormulaInjection())->toBeTrue();
        expect($column->getFormattedState())->toBe("'=1+1");
    });

    it('can opt back out with `preventFormulaInjection(false)`', function (): void {
        $column = FakeStateExportColumn::make('title')
            ->preventFormulaInjection()
            ->preventFormulaInjection(false)
            ->fakeState('=1+1');

        expect($column->shouldPreventFormulaInjection())->toBeFalse();
        expect($column->getFormattedState())->toBe('=1+1');
    });
});

describe('`prefix()` and `suffix()`', function (): void {
    it('wraps a filled state with the prefix and suffix', function (mixed $state, string $expected): void {
        $column = FakeStateExportColumn::make('domain')
            ->prefix('https://')
            ->suffix('/')
            ->fakeState($state);

        expect($column->getFormattedState())->toBe($expected);
    })->with([
        'string' => ['example.com', 'https://example.com/'],
        'zero integer' => [0, 'https://0/'],
        'zero string' => ['0', 'https://0/'],
        'zero enum' => [IntegerBackedEnum::Zero, 'https://0/'],
        'false' => [false, 'https://0/'],
        'enum with a display label' => [NavigationGroupEnum::Users, 'https://users/'],
    ]);

    it('exports `false` as `0` when only a suffix is added', function (): void {
        $column = FakeStateExportColumn::make('is_active')
            ->suffix('/')
            ->fakeState(false);

        expect($column->getFormattedState())->toBe('0/');
    });

    it('does not add the prefix and suffix to a blank state', function (?string $state): void {
        $column = FakeStateExportColumn::make('domain')
            ->prefix('https://')
            ->suffix('/')
            ->fakeState($state);

        expect($column->getFormattedState())->toBe($state);
    })->with([
        'null' => [null],
        'empty string' => [''],
        'whitespace' => ['   '],
    ]);

    it('injects the original null state into affixes after `formatStateUsing()` supplies a fallback', function (): void {
        $column = FakeStateExportColumn::make('domain')
            ->prefix(static fn (?string $state): string => filled($state) ? 'http://' : 'https://')
            ->suffix(static fn (?string $state): string => $state ?? '/')
            ->formatStateUsing(static fn (?string $state): string => $state ?? 'example.com')
            ->fakeState(null);

        expect($column->getFormattedState())->toBe('https://example.com/');
    });

    it('does not add affixes when `formatStateUsing()` returns a blank state', function (): void {
        $column = FakeStateExportColumn::make('domain')
            ->prefix('https://')
            ->suffix('/')
            ->formatStateUsing(static fn (): ?string => null)
            ->fakeState('example.com');

        expect($column->getFormattedState())->toBeNull();
    });
});

describe('state formatting', function (): void {
    it('exports `false` as `0`, except in a JSON list', function (): void {
        $column = FakeStateExportColumn::make('is_active')
            ->fakeState(false);

        expect($column->getFormattedState())->toBe('0');

        $column->fakeState([true, false, null]);

        expect($column->getFormattedState())->toBe('1, 0, ');
        expect($column->listAsJson()->getFormattedState())->toBe('[true,false,null]');

        // A list that cannot be encoded as JSON is still an empty cell, not `0`.
        $column->fakeState(["\xB1"])->listAsJson();

        expect($column->getFormattedState())->toBe('');
    });

    it('injects the original item state into limits and affixes in formatting order', function (): void {
        $column = FakeStateExportColumn::make('title')
            ->fakeState(['first', 'second'])
            ->formatStateUsing(static fn (): string => 'alpha beta gamma')
            ->limit(
                static fn (string $state): int => $state === 'first' ? 3 : 8,
                end: static fn (string $state): string => "<cut:{$state}>",
            )
            ->words(
                static fn (string $state): int => $state === 'first' ? 2 : 1,
                end: static fn (string $state): string => "<word:{$state}>",
            )
            ->prefix(static fn (string $state): string => "[{$state}:")
            ->suffix(static fn (string $state): string => ":{$state}]");

        expect($column->getFormattedState())->toBe('[first:alp<cut:first>:first], [second:alpha<word:second>:second]');
    });

    it('preserves structured items with `listAsJson()`', function (bool $hasFormatter): void {
        $column = FakeStateExportColumn::make('title')
            ->listAsJson()
            ->fakeState($hasFormatter ? ['first', 'second'] : [['code' => 'first'], ['code' => 'second']]);

        if ($hasFormatter) {
            $column->formatStateUsing(static fn (string $state): array => ['code' => $state]);
        }

        expect(json_decode($column->getFormattedState(), associative: true, flags: JSON_THROW_ON_ERROR))
            ->toBe([['code' => 'first'], ['code' => 'second']]);
    })->with(['raw arrays' => false, 'formatted arrays' => true]);
});

describe('visibility', function (): void {
    it('is visible by default', function (): void {
        $column = ExportColumn::make('title');

        expect($column->isVisible())->toBeTrue();
        expect($column->isHidden())->toBeFalse();
    });

    it('can be hidden with `hidden()`', function (): void {
        $column = ExportColumn::make('title')
            ->hidden();

        expect($column->isHidden())->toBeTrue();
        expect($column->isVisible())->toBeFalse();
    });

    it('can undo `hidden()` by passing `false`', function (): void {
        $column = ExportColumn::make('title')
            ->hidden()
            ->hidden(false);

        expect($column->isHidden())->toBeFalse();
        expect($column->isVisible())->toBeTrue();
    });

    it('can set `hidden()` with a `Closure`', function (): void {
        $column = ExportColumn::make('title')
            ->hidden(static fn (): bool => true);

        expect($column->isHidden())->toBeTrue();
        expect($column->isVisible())->toBeFalse();
    });

    it('can be made not visible with `visible(false)`', function (): void {
        $column = ExportColumn::make('title')
            ->visible(false);

        expect($column->isVisible())->toBeFalse();
        expect($column->isHidden())->toBeTrue();
    });

    it('can undo `visible(false)` by passing `true`', function (): void {
        $column = ExportColumn::make('title')
            ->visible(false)
            ->visible();

        expect($column->isVisible())->toBeTrue();
        expect($column->isHidden())->toBeFalse();
    });

    it('can set `visible()` with a `Closure`', function (): void {
        $column = ExportColumn::make('title')
            ->visible(static fn (): bool => false);

        expect($column->isVisible())->toBeFalse();
        expect($column->isHidden())->toBeTrue();
    });

    it('gives `hidden()` priority over `visible()`', function (): void {
        $column = ExportColumn::make('title')
            ->hidden()
            ->visible();

        expect($column->isHidden())->toBeTrue();
        expect($column->isVisible())->toBeFalse();
    });
});
