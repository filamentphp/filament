<?php

use Filament\Support\Facades\FilamentTimezone;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\Summarizers\Average;
use Filament\Tables\Columns\Summarizers\Count;
use Filament\Tables\Columns\Summarizers\Range;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Columns\Summarizers\Values;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Tests\Fixtures\Livewire\PostsTable;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\SqlServerConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

use function Filament\Tests\livewire;

uses(TestCase::class);

describe('`Summarizer` base class', function (): void {
    it('can be constructed with `make()`', function (): void {
        $summarizer = Summarizer::make();

        expect($summarizer)->toBeInstanceOf(Summarizer::class);
    });

    it('returns `null` for `getId()` by default', function (): void {
        $summarizer = Summarizer::make();

        expect($summarizer->getId())->toBeNull();
    });

    it('can set `id()`', function (): void {
        $summarizer = Summarizer::make('custom-id');

        expect($summarizer->getId())->toBe('custom-id');
    });

    it('can set `id()` after construction', function (): void {
        $summarizer = Summarizer::make();
        $summarizer->id('post-hoc');

        expect($summarizer->getId())->toBe('post-hoc');
    });

    it('can set `using()` callback', function (): void {
        $summarizer = Summarizer::make()
            ->using(static fn (): int => 42);

        expect($summarizer)->toBeInstanceOf(Summarizer::class);
    });

    it('returns `null` from `getSelectedState()` by default', function (): void {
        $summarizer = Summarizer::make();

        expect($summarizer->getSelectedState())->toBeNull();
    });

    it('can set `selectedState()`', function (): void {
        $summarizer = Summarizer::make()
            ->selectedState(['key' => 'value']);

        expect($summarizer)->toBeInstanceOf(Summarizer::class);
    });

    it('returns `null` from base `summarize()`', function (): void {
        $summarizer = Summarizer::make();

        $query = Post::query()->toBase();

        expect($summarizer->summarize($query, 'rating'))->toBeNull();
    });

    it('returns empty array from base `getSelectStatements()`', function (): void {
        $summarizer = Summarizer::make();

        expect($summarizer->getSelectStatements('rating'))->toBe([]);
    });

    it('preserves the selected rows in ordered queries with limits and offsets', function (): void {
        foreach ([2, 7, 19] as $rating) {
            Post::factory()->create(['rating' => $rating]);
        }

        $summarizer = Sum::make();
        TextColumn::make('rating')->summarize($summarizer);

        expect($summarizer->query(Post::query()->orderByDesc('rating'))->getState())->toEqual(28)
            ->and($summarizer->query(Post::query()->orderByDesc('rating')->limit(1))->getState())->toEqual(19)
            ->and($summarizer->query(Post::query()->orderByDesc('rating')->offset(1)->limit(1))->getState())->toEqual(7)
            ->and($summarizer->query(Post::query()->withGlobalScope('top-rating', static fn ($query) => $query->orderByDesc('rating')->limit(1)))->getState())->toEqual(19);
    });

    it('keeps the decimal places of `numeric()` formatted state with custom separators', function (): void {
        expect(Summarizer::make()->numeric(decimalSeparator: ',', thousandsSeparator: '.')->formatState(1234.5))->toBe('1.234,5')
            ->and(Summarizer::make()->numeric(thousandsSeparator: ' ', maxDecimalPlaces: 1)->formatState('1234.56'))->toBe('1 234.6')
            ->and(Summarizer::make()->numeric(decimalPlaces: 2, decimalSeparator: ',', thousandsSeparator: '.')->formatState(1234.5))->toBe('1.234,50');
    });

    it('can format `null` state with `html()` or `markdown()`', function (): void {
        $summarizer = Average::make()->html();
        TextColumn::make('rating')->summarize($summarizer);
        $summarizer->query(Post::query());

        expect($summarizer->getState())->toBeNull()
            ->and($summarizer->formatState($summarizer->getState())->toHtml())->toBeEmpty()
            ->and(Summarizer::make()->markdown()->formatState(null)->toHtml())->toBeEmpty()
            ->and(Summarizer::make()->html()->placeholder('No data')->formatState(null)->toHtml())->toBe('No data');
    });

    it('escapes the `placeholder()` with `html()` or `markdown()`', function (): void {
        expect(Summarizer::make()->html()->placeholder('<b>No data</b>')->formatState(null)->toHtml())->toBe('&lt;b&gt;No data&lt;/b&gt;')
            ->and(Summarizer::make()->markdown()->placeholder('<b>No data</b>')->formatState(null)->toHtml())->toBe('&lt;b&gt;No data&lt;/b&gt;')
            ->and(Summarizer::make()->formatStateUsing(static fn (): HtmlString => new HtmlString(''))->placeholder('<b>No data</b>')->formatState(4)->toHtml())->toBe('&lt;b&gt;No data&lt;/b&gt;');
    });

    it('does not add the `prefix()` and `suffix()` to a blank state', function (): void {
        $summarizer = Summarizer::make()
            ->prefix('Score: ')
            ->suffix(new HtmlString(' <b>/ 5</b>'));

        expect($summarizer->formatState(null))->toBeNull()
            ->and($summarizer->placeholder('No ratings')->formatState(null))->toBe('No ratings')
            ->and($summarizer->formatState(0)->toHtml())->toBe('Score: 0 <b>/ 5</b>');
    });

    it('checks for a blank state after `formatStateUsing()`', function (): void {
        $summarizer = Summarizer::make()
            ->suffix(' / 5')
            ->placeholder('No ratings');

        expect($summarizer->formatStateUsing(static fn (): ?string => null)->formatState(4))->toBe('No ratings')
            ->and($summarizer->formatStateUsing(static fn (?int $state): string => $state ?? '?')->formatState(null))->toBe('? / 5');
    });
});

describe('`Average` summarizer', function (): void {
    it('can be constructed with `make()`', function (): void {
        $average = Average::make();

        expect($average)->toBeInstanceOf(Average::class);
        expect($average)->toBeInstanceOf(Summarizer::class);
    });

    it('can set an ID', function (): void {
        $average = Average::make('avg-rating');

        expect($average->getId())->toBe('avg-rating');
    });

    it('renders the `placeholder()` without the `suffix()` when there is nothing to summarize', function (): void {
        Post::factory()->create(['is_published' => false, 'rating' => 4]);

        livewire(TableWithAveragePublishedRating::class)
            ->assertSee('No ratings')
            ->assertDontSee('/ 5');
    });

    it('rejects SQL Server `distinct()` combined with unions or `having()` in a summary query', function (string $method, bool | array $distinct): void {
        $connection = app(SqlServerConnection::class, [
            'pdo' => static fn (): never => throw new RuntimeException('No database connection is needed to reject this query.'),
        ]);
        $query = $connection->query()->from('amounts')
            ->beforeQuery(static fn (Builder $query): Builder => $query->distinct($distinct));

        if ($method === 'having') {
            $query->groupBy('amount')->having('amount', '>', 0);
        } else {
            $query->{$method}($connection->query()->from('other_amounts'));
        }

        expect(fn (): int | float | null => Average::make()->summarize($query, 'amount'))
            ->toThrow(LogicException::class, 'SQL Server average summaries do not support combining distinct()');
    })->with(['union', 'unionAll', 'having'])->with([[true], [['amount']]]);
});

describe('`Count` summarizer', function (): void {
    it('can be constructed with `make()`', function (): void {
        $count = Count::make();

        expect($count)->toBeInstanceOf(Count::class);
    });

    it('can set an ID', function (): void {
        $count = Count::make('row-count');

        expect($count->getId())->toBe('row-count');
    });

    it('omits iconless entries from `icons()` without changing valid counts and colors', function (string $iconType): void {
        Post::factory()->count(2)->create(['rating' => 1]);
        Post::factory()->count(3)->create(['rating' => 2]);
        Post::factory()->count(4)->create(['rating' => 3]);

        $icon = match ($iconType) {
            'string' => 'heroicon-o-check-circle',
            'enum' => Heroicon::OutlinedCheckCircle,
            'svg' => svg('heroicon-o-check-circle'),
        };
        $column = IconColumn::make('rating')
            ->table(livewire(PostsTable::class)->instance()->getTable())
            ->icon(static fn (int $state) => ($state === 1) ? null : $icon)
            ->color(static fn (int $state): string => ($state === 3) ? 'warning' : 'success');
        $count = Count::make()
            ->icons()
            ->column($column)
            ->query(Post::query()->orderBy('rating'));

        expect($count->getState())->toBe([
            '"success"' => [serialize(null) => 2, serialize($icon) => 3],
            '"warning"' => [serialize($icon) => 4],
        ]);

        $document = new DOMDocument;
        $document->loadHTML($count->toEmbeddedHtml(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $items = $xpath->query('//li');

        expect($items)->toHaveCount(2)
            ->and(trim($items->item(0)->textContent))->toBe('3')
            ->and(trim($items->item(1)->textContent))->toBe('4')
            ->and($xpath->query('.//svg', $items->item(0)))->toHaveCount(1)
            ->and($xpath->query('.//svg', $items->item(1)))->toHaveCount(1)
            ->and($xpath->query('.//*[contains(@class, "fi-color-success")]', $items->item(0)))->toHaveCount(1)
            ->and($xpath->query('.//*[contains(@class, "fi-color-warning")]', $items->item(1)))->toHaveCount(1);
    })->with(['string', 'enum', 'svg']);

    it('can render `icons()` when all entries are iconless', function (string | bool | null $icon): void {
        Post::factory()->count(2)->create(['rating' => 1]);
        Post::factory()->count(3)->create(['rating' => 2]);

        $column = IconColumn::make('rating')
            ->table(livewire(PostsTable::class)->instance()->getTable())
            ->icon(static fn (): string | bool | null => $icon);
        $count = Count::make()
            ->icons()
            ->column($column)
            ->query(Post::query());

        expect($count->getState())->toBe(['null' => [serialize(null) => 5]]);

        $document = new DOMDocument;
        $document->loadHTML($count->toEmbeddedHtml());

        expect($document->getElementsByTagName('li'))->toHaveCount(0)
            ->and($document->getElementsByTagName('svg'))->toHaveCount(0)
            ->and(trim($document->textContent))->toBe('');
    })->with([null, false, '', ' ']);

    it('keeps later relationship summaries in the same row within the table query after `icons()`', function (): void {
        $listedPost = Post::factory()
            ->for(User::factory()->state(['email' => 'listed@example.com']), 'author')
            ->create(['is_published' => true]);
        Post::factory()
            ->for(User::factory()->state(['email' => 'excluded@example.com']), 'author')
            ->create(['is_published' => true]);

        $table = livewire(PostsTable::class)->instance()->getTable();
        $query = Post::query()->whereKey($listedPost);

        $iconCount = Count::make()->icons();
        IconColumn::make('is_published')->boolean()->table($table)->summarize($iconCount);
        $values = Values::make();
        TextColumn::make('author.email')->table($table)->summarize($values);

        expect($iconCount->query($query)->getState())->toHaveCount(1)
            ->and($values->query($query)->getState())->toBe(['listed@example.com']);
    });
});

describe('`Range` summarizer', function (): void {
    it('can be constructed with `make()`', function (): void {
        $range = Range::make();

        expect($range)->toBeInstanceOf(Range::class);
    });

    it('defaults `shouldExcludeNull()` to `true`', function (): void {
        $range = Range::make();

        expect($range->shouldExcludeNull())->toBeTrue();
    });

    it('can set `excludeNull()` to `false`', function (): void {
        $range = Range::make()
            ->excludeNull(false);

        expect($range->shouldExcludeNull())->toBeFalse();
    });

    it('can set `excludeNull()` with a `Closure`', function (): void {
        $range = Range::make()
            ->excludeNull(static fn (): bool => false);

        expect($range->shouldExcludeNull())->toBeFalse();
    });

    it('can use `minimalTextualDifference()` to shorten the range', function (): void {
        $range = Range::make()
            ->minimalTextualDifference();

        expect($range->formatState(['apple', 'apricot']))->toBe(['app', 'apr'])
            ->and($range->formatState(['app', 'apple']))->toBe(['app', 'appl']);
    });

    it('can use `minimalTextualDifference()` with multibyte characters', function (): void {
        $range = Range::make()
            ->minimalTextualDifference();

        expect($range->formatState(['Jose', 'José']))->toBe(['Jose', 'José'])
            ->and($range->formatState(['ab', 'abé']))->toBe(['ab', 'abé'])
            ->and($range->formatState(['Аня', 'Ася']))->toBe(['Ан', 'Ас']);
    });

    it('formats the minimal textual difference between values', function (array $state, ?array $expected): void {
        expect(Range::make()->minimalTextualDifference()->formatState($state))->toBe($expected);
    })->with([
        'different initials' => [['apple', 'banana'], ['a', 'b']],
        'common prefix' => [['abcd', 'abef'], ['abc', 'abe']],
        'shorter first' => [['abc', 'abcdef'], ['abc', 'abcd']],
        'longer first' => [['abcdef', 'abc'], ['abcd', 'abc']],
        'case only' => [['AbC', 'aBc'], ['AbC', 'aBc']],
        'case before difference' => [['ABcx', 'abcy'], ['ABcx', 'abcy']],
        'trimmed comparison' => [[" abc \n", 'abd '], ['abc', 'abd']],
        'identical values' => [['abc', 'abc'], ['abc']],
        'identical trimmed values' => [[' abc ', 'abc'], [' abc ']],
        'empty first' => [['', 'value'], [1 => 'value']],
        'empty second' => [['value', ''], ['value']],
        'both blank' => [[' ', null], null],
        'multibyte difference' => [['éx', 'êy'], ['é', 'ê']],
        'multibyte case' => [['Éx', 'éy'], ['Éx', 'éy']],
        'emoji difference' => [['😀x', '😁y'], ['😀', '😁']],
        'multibyte extension' => [['a', 'aé'], ['a', 'aé']],
        'multibyte extension of first value' => [['aé', 'a'], ['aé', 'a']],
    ]);

    it('formats long common prefixes with `minimalTextualDifference()`', function (string $character): void {
        $prefix = str_repeat($character, 4096);

        expect(Range::make()->minimalTextualDifference()->formatState([$prefix . 'x', $prefix . 'y']))
            ->toBe([$prefix . 'x', $prefix . 'y']);
    })->with([
        'ASCII' => 'a',
        'Unicode' => 'é',
    ]);

    it('keeps `limit()` and `minimalTextualDifference()` as replacement formatters', function (): void {
        expect(Range::make()->minimalTextualDifference()->limit(3)->formatState(['abcdef', 'abcxyz']))
            ->toBe(['abc...', 'abc...'])
            ->and(Range::make()->limit(3)->minimalTextualDifference()->formatState(['abcdef', 'abcxyz']))
            ->toBe(['abcd', 'abcx'])
            ->and(Range::make()->limit(2, null)->formatState(['ééé', '界界']))
            ->toBe(['éé', '界']);
    });

    it('formats each endpoint using `money()`', function (array $state, ?array $expected): void {
        expect(Range::make()->money('EUR', divideBy: 100, locale: 'en')->formatState($state))->toBe($expected);
    })->with([
        'integers' => [[1050, 9900], ['€10.50', '€99.00']],
        'numeric strings' => [['-1050', '0'], ['-€10.50', '€0.00']],
        'no values' => [[null, null], null],
    ]);

    it('formats each endpoint using `numeric()`', function (array $state, ?array $expected): void {
        expect(Range::make()->numeric(decimalPlaces: 1, locale: 'en')->formatState($state))->toBe($expected);
    })->with([
        'integers' => [[5, 1234], ['5.0', '1,234.0']],
        'numeric strings' => [['-1234.56', '0'], ['-1,234.6', '0.0']],
        'no values' => [[null, null], null],
    ]);

    it('renders ranges formatted using `money()` and `numeric()`', function (): void {
        Post::factory()->create(['rating' => 99]);
        Post::factory()->create(['rating' => 5]);

        livewire(TableWithFormattedRanges::class)
            ->assertSeeInOrder(['€5.00', '-', '€99.00', '5.0', '-', '99.0']);
    });

    it('adds the `prefix()` and `suffix()` to each filled endpoint', function (): void {
        $range = Range::make()
            ->prefix('Score ')
            ->suffix(new HtmlString(' <b>/ 5</b>'));

        expect(array_map(static fn (HtmlString $endpoint): string => $endpoint->toHtml(), $range->formatState([0, 4])))
            ->toBe(['Score 0 <b>/ 5</b>', 'Score 4 <b>/ 5</b>'])
            ->and($range->suffix(' / 5')->formatState([null, 4]))->toBe([null, 'Score 4 / 5']);
    });

    it('formats each endpoint using `html()`', function (): void {
        expect(array_map(static fn (HtmlString $endpoint): string => $endpoint->toHtml(), Range::make()->html()->formatState(['<b>A</b><script>x</script>', '<i>B</i>'])))
            ->toBe(['<b>A</b>', '<i>B</i>']);
    });

    it('returns the `placeholder()` without the `prefix()` when no endpoint is filled', function (Range $range, mixed $state): void {
        expect($range->prefix('Score ')->placeholder('No ratings')->formatState($state))->toBe('No ratings');
    })->with([
        'no values' => [fn (): Range => Range::make(), [null, null]],
        'blank values' => [fn (): Range => Range::make(), ['', ' ']],
        '`minimalTextualDifference()`' => [fn (): Range => Range::make()->minimalTextualDifference(), [' ', null]],
        '`money()`' => [fn (): Range => Range::make()->money('EUR'), [null, null]],
        'blank `formatStateUsing()`' => [fn (): Range => Range::make()->formatStateUsing(static fn (): ?string => null), [1, 2]],
    ]);

    it('renders the `prefix()`, `suffix()` and `placeholder()`', function (): void {
        Post::factory()->create(['is_published' => false, 'rating' => 2]);
        Post::factory()->create(['is_published' => false, 'rating' => 4]);

        livewire(TableWithDecoratedRanges::class)
            ->assertSeeInOrder(['Score 2 / 5', '-', 'Score 4 / 5', 'No ratings'])
            ->assertDontSee('Score No ratings');
    });

    it('can override the timezone of `minimalDateTimeDifference()`', function (string $method, bool $usesClosure): void {
        FilamentTimezone::set('America/New_York');

        $range = Range::make()->minimalDateTimeDifference(
            timezone: $usesClosure ? static fn (): string => 'Pacific/Auckland' : 'Pacific/Auckland',
        );

        $column = TextColumn::make('published_at')
            ->table(livewire(PostsTable::class)->instance()->getTable())
            ->summarize($range);

        if ($method === 'timezone') {
            $column->dateTime()->timezone('Pacific/Auckland');
        } else {
            $column->dateTime(timezone: 'Pacific/Auckland');
        }

        expect($column->formatState('2024-01-01 23:30:00'))->toBe('Jan 2, 2024 12:30:00')
            ->and($range->formatState(['2024-01-01 23:30:00', '2024-01-01 23:45:00']))
            ->toBe(['Jan 2, 2024 12:30:00', 'Jan 2, 2024 12:45:00']);
    })->with(['timezone', 'dateTime'])->with([false, true]);

    it('formats `minimalDateTimeDifference()` in the Filament timezone', function (string $method, bool $usesClosure): void {
        FilamentTimezone::set('Pacific/Auckland');

        $range = Range::make()->minimalDateTimeDifference(timezone: $usesClosure ? static fn (): ?string => null : null);

        TextColumn::make('published_at')
            ->{$method}()
            ->table(livewire(PostsTable::class)->instance()->getTable())
            ->summarize($range);

        expect($range->formatState(['2024-01-01 10:00:00', '2024-01-01 12:00:00']))
            ->toBe(['Jan 1, 2024', 'Jan 2, 2024']);
    })->with([
        '`dateTime()`' => ['dateTime'],
        '`time()`' => ['time'],
    ])->with([false, true]);

    it('does not apply the Filament timezone to date-only ranges', function (): void {
        FilamentTimezone::set('America/New_York');

        $range = Range::make()->minimalDateTimeDifference();

        TextColumn::make('published_at')
            ->date()
            ->table(livewire(PostsTable::class)->instance()->getTable())
            ->summarize($range);

        expect($range->formatState(['2024-01-01', '2024-01-02']))
            ->toBe(['Jan 1, 2024', 'Jan 2, 2024']);
    });

    it('renders date ranges independently of row-dependent column timezones', function (bool $groupsOnly): void {
        FilamentTimezone::set('Pacific/Auckland');

        Post::factory()->create(['title' => 'Pacific/Auckland', 'is_published' => true, 'published_at' => '2024-01-01 23:30:00']);
        Post::factory()->create(['title' => 'America/New_York', 'is_published' => true, 'published_at' => '2024-01-01 23:45:00']);

        livewire(TableWithRowDependentRangeTimezones::class, ['groupsOnly' => $groupsOnly])
            ->assertSee('Jan 2, 2024 12:30:00')
            ->assertSee('Jan 2, 2024 12:45:00');
    })->with([false, true]);
});

describe('`Sum` summarizer', function (): void {
    it('can be constructed with `make()`', function (): void {
        $sum = Sum::make();

        expect($sum)->toBeInstanceOf(Sum::class);
    });

    it('can set an ID', function (): void {
        $sum = Sum::make('total');

        expect($sum->getId())->toBe('total');
    });
});

describe('`Values` summarizer', function (): void {
    it('can be constructed with `make()`', function (): void {
        $values = Values::make();

        expect($values)->toBeInstanceOf(Values::class);
    });

    it('defaults `isBulleted()` to `true`', function (): void {
        $values = Values::make();

        expect($values->isBulleted())->toBeTrue();
    });

    it('can set `bulleted()` to `false`', function (): void {
        $values = Values::make()
            ->bulleted(false);

        expect($values->isBulleted())->toBeFalse();
    });

    it('can set `bulleted()` with a `Closure`', function (): void {
        $values = Values::make()
            ->bulleted(static fn (): bool => false);

        expect($values->isBulleted())->toBeFalse();
    });

    it('preserves existing ordered `Values` on SQLite', function (): void {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('This preserves existing SQLite ordering, not a portable derived-table ordering guarantee.');
        }

        foreach ([2, 7, 19] as $rating) {
            Post::factory()->create(['rating' => $rating]);
        }

        $summarizer = Values::make();
        TextColumn::make('rating')->summarize($summarizer);

        expect($summarizer->query(Post::query()->orderByDesc('rating'))->getState())->toBe([19, 7, 2]);
    });
});

class TableWithAveragePublishedRating extends PostsTable
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->columns([
                TextColumn::make('title'),
                TextColumn::make('rating')
                    ->summarize(
                        Average::make()
                            ->query(static fn (Builder $query): Builder => $query->where('is_published', true))
                            ->suffix(' / 5')
                            ->placeholder('No ratings'),
                    ),
            ]);
    }
}

class TableWithFormattedRanges extends PostsTable
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->columns([
                TextColumn::make('title'),
                TextColumn::make('rating')
                    ->summarize([
                        Range::make()->money('EUR'),
                        Range::make()->numeric(decimalPlaces: 1),
                    ]),
            ]);
    }
}

class TableWithDecoratedRanges extends PostsTable
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->columns([
                TextColumn::make('title'),
                TextColumn::make('rating')
                    ->summarize([
                        Range::make()
                            ->prefix('Score ')
                            ->suffix(' / 5'),
                        Range::make()
                            ->query(static fn (Builder $query): Builder => $query->where('is_published', true))
                            ->minimalTextualDifference()
                            ->prefix('Score ')
                            ->placeholder('No ratings'),
                    ]),
            ]);
    }
}

class TableWithRowDependentRangeTimezones extends PostsTable
{
    public bool $groupsOnly = false;

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->columns([
                TextColumn::make('title'),
                TextColumn::make('published_at')
                    ->dateTime()
                    ->timezone(static fn (Post $record, string $state): string => $record->title)
                    ->summarize(Range::make()->minimalDateTimeDifference()),
            ])
            ->groups(['is_published'])
            ->defaultGroup('is_published')
            ->groupsOnly($this->groupsOnly);
    }
}
