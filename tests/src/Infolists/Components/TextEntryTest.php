<?php

namespace Filament\Tests\Infolists\Components;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\RichEditor\RichContentAttribute;
use Filament\Infolists\Components\ColorEntry;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Enums\TextSize;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Support\Icons\Heroicon;
use Filament\Tests\Fixtures\Enums\IntegerBackedEnum;
use Filament\Tests\Fixtures\Enums\NavigationGroupEnum;
use Filament\Tests\Fixtures\Enums\StringBackedEnum;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\Fixtures\Models\Company;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\Team;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\HtmlString;
use Livewire\Component;
use Mockery;

use function Filament\Tests\livewire;

uses(TestCase::class);

it('can render', function (): void {
    livewire(TestComponentWithTextEntry::class)
        ->assertSuccessful()
        ->assertSeeText('Test Name');
});

it('can format state using `formatStateUsing()`', function (): void {
    livewire(TestComponentWithFormattedTextEntry::class)
        ->assertSuccessful()
        ->assertSeeText('HELLO WORLD');
});

it('keeps wrapper `url()` links exclusive', function (string $urlType, string $rendering): void {
    $post = Post::factory()->create(['title' => 'Quarterly report']);
    $url = ($urlType === 'record') ? "https://example.test/posts/{$post->getKey()}" : 'https://example.test/foo';

    $entry = TextEntry::make('title')
        ->url(match ($urlType) {
            'constant' => 'https://example.test/foo',
            'closure' => static fn (): string => 'https://example.test/foo',
            'record' => static fn (Post $record): string => "https://example.test/posts/{$record->getKey()}",
        })
        ->container(Schema::make(Livewire::make())->record($post));

    match ($rendering) {
        'list' => $entry->state(['Alpha', 'Beta'])->listWithLineBreaks(),
        'collapsed' => $entry->state(['Alpha', 'Beta']),
        default => null,
    };

    expect(preg_match_all('/<a\b/', $entry->toHtml()))->toBe(1)
        ->and(substr_count($entry->toHtml(), 'href="' . $url . '"'))->toBe(1)
        ->and($entry->getUrl())->toBe($url)
        ->and($entry->getUrl(null))->toBeNull()
        ->and($entry->getUrl('Alpha', new User))->toBeNull();
})->with(['constant', 'closure', 'record'])->with(['scalar', 'list', 'collapsed']);

it('resolves item `url()` closures only for explicit item arguments', function (string $urlType): void {
    $entry = TextEntry::make('title')
        ->container(Schema::make(Livewire::make())->record(new Post(['title' => 'Parent'])))
        ->url(match ($urlType) {
            'state' => static fn (?string $state): string => '/items/' . ($state ?? 'empty'),
            'related' => static fn (?User $relatedRecord): string => '/items/' . ($relatedRecord?->name ?? 'empty'),
            'combined' => static fn (?string $state, Post $record, ?User $relatedRecord): string => "/items/{$record->title}/" . ($state ?? 'empty') . '/' . ($relatedRecord?->name ?? 'empty'),
        });

    expect($entry->getUrl())->toBeNull()
        ->and($entry->getUrl(null))->toBe(($urlType === 'combined') ? '/items/Parent/empty/empty' : '/items/empty')
        ->and($entry->getUrl('Alpha', new User(['name' => 'Beta'])))->toBe(match ($urlType) {
            'state' => '/items/Alpha',
            'related' => '/items/Beta',
            'combined' => '/items/Parent/Alpha/Beta',
        });
})->with(['state', 'related', 'combined']);

it('injects the related model for a relationship JSON attribute', function (): void {
    $author = User::factory()->create(['json' => ['color' => 'red']]);
    $post = Post::factory()->create(['author_id' => $author->getKey()]);

    $entry = TextEntry::make('author.json.color')
        ->formatStateUsing(static fn (string $state, Post $record, User $relatedRecord): string => "{$record->getKey()}:{$relatedRecord->email}:{$state}")
        ->container(Schema::make(Livewire::make())->record($post));

    expect($entry->toHtml())->toContain("{$post->getKey()}:{$author->email}:red");
});

it('injects the terminal `$relatedRecord` for each nested relationship state item', function (): void {
    $company = Company::factory()->create(['name' => 'Acme']);
    $firstTeam = Team::factory()->create(['company_id' => $company->getKey()]);
    $secondTeam = Team::factory()->create(['company_id' => $company->getKey()]);
    $firstUser = User::factory()->create(['name' => 'First user', 'email' => 'first@example.com']);
    $secondUser = User::factory()->create(['name' => 'Second user', 'email' => 'second@example.com']);

    $firstTeam->users()->attach($firstUser);
    $secondTeam->users()->attach($secondUser);

    $entry = TextEntry::make('teams.users.name')
        ->badge()
        ->formatStateUsing(static fn (Company $record, User $relatedRecord, string $state): string => "{$record->name}:{$relatedRecord->email}:{$state}")
        ->container(Schema::make(Livewire::make())->record($company));

    expect($entry->toHtml())
        ->toContain("{$company->name}:{$firstUser->email}:{$firstUser->name}")
        ->toContain("{$company->name}:{$secondUser->email}:{$secondUser->name}");
});

it('does not cache nested relationship cardinality from a record with a missing intermediate relationship', function (): void {
    $postWithoutAuthor = Post::factory()->create(['author_id' => null]);
    $author = User::factory()->create();
    $team = Team::factory()->create(['name' => 'Framework team']);
    $author->teams()->attach($team);
    $postWithAuthor = Post::factory()->create(['author_id' => $author->getKey()]);

    $entry = TextEntry::make('author.teams.name');

    expect($entry->getConstantStateFromRecord($postWithoutAuthor))->toBeNull()
        ->and($entry->getConstantStateFromRecord($postWithAuthor))->toBe(['Framework team']);
});

it('renders a JSON attribute path without treating it as a relationship', function (): void {
    $user = User::factory()->create(['json' => ['color' => 'red']]);

    $entry = TextEntry::make('json.color')
        ->container(Schema::make(Livewire::make())->record($user));

    expect($entry->toHtml())->toContain('red');
});

it('injects `$state` and `$relatedRecord` into nested numeric configuration', function (): void {
    $relatedRecord = new User(['email' => 'user@example.com']);

    $formattedState = TextEntry::make('cost')
        ->numeric(
            decimalPlaces: static fn (float $state, User $relatedRecord): int => (($state === 1234.5) && ($relatedRecord->email === 'user@example.com')) ? 1 : 0,
            decimalSeparator: static fn (float $state, User $relatedRecord): string => (($state === 1234.5) && ($relatedRecord->email === 'user@example.com')) ? '.' : ',',
            thousandsSeparator: static fn (float $state, User $relatedRecord): string => (($state === 1234.5) && ($relatedRecord->email === 'user@example.com')) ? '' : ',',
        )
        ->container(Schema::make(Livewire::make()))
        ->formatState(1234.5, $relatedRecord);

    expect($formattedState)->toBe('1234.5');
});

it('keeps the decimal places of `numeric()` formatted state with custom separators', function (): void {
    $container = Schema::make(Livewire::make());

    expect(TextEntry::make('cost')->numeric(decimalSeparator: ',', thousandsSeparator: '.')->container($container)->formatState(1234.5))->toBe('1.234,5')
        ->and(TextEntry::make('cost')->numeric(thousandsSeparator: ' ', maxDecimalPlaces: 1)->container($container)->formatState('1234.56'))->toBe('1 234.6')
        ->and(TextEntry::make('cost')->numeric(decimalPlaces: 2, decimalSeparator: ',', thousandsSeparator: '.')->container($container)->formatState(1234.5))->toBe('1.234,50');
});

it('uses the default Filament timezone when displaying only the time of a timestamp', function (string $method, string $format): void {
    config(['app.timezone' => 'UTC']);
    FilamentTimezone::set('America/New_York');

    $component = TextEntry::make('created_at')->container(Schema::make(Livewire::make())->record(new Post));

    expect($component->{$method}($format)->formatState('2025-01-15T01:30:45+00:00'))
        ->toBe('20:30:45');
})->with([
    'PHP time format' => ['time', 'H:i:s'],
    'ISO time format' => ['isoTime', 'HH:mm:ss'],
]);

it('keeps the app timezone for date-only formatting', function (string $method, string $format): void {
    config(['app.timezone' => 'UTC']);
    FilamentTimezone::set('America/New_York');

    $component = TextEntry::make('created_at')->container(Schema::make(Livewire::make())->record(new Post));

    expect($component->{$method}($format)->formatState('2025-01-15T01:30:45+00:00'))
        ->toBe('2025-01-15');
})->with([
    'PHP date format' => ['date', 'Y-m-d'],
    'ISO date format' => ['isoDate', 'YYYY-MM-DD'],
]);

it('keeps the default Filament timezone for date-time formatting', function (string $method, string $format): void {
    config(['app.timezone' => 'UTC']);
    FilamentTimezone::set('America/New_York');

    $component = TextEntry::make('created_at')->container(Schema::make(Livewire::make())->record(new Post));

    expect($component->{$method}($format)->formatState('2025-01-15T01:30:45+00:00'))
        ->toBe('2025-01-14 20:30:45');
})->with([
    'PHP date-time format' => ['dateTime', 'Y-m-d H:i:s'],
    'ISO date-time format' => ['isoDateTime', 'YYYY-MM-DD HH:mm:ss'],
]);

it('keeps an explicit component timezone for time-only formatting', function (string $method, string $format): void {
    config(['app.timezone' => 'UTC']);
    FilamentTimezone::set('America/New_York');

    $component = TextEntry::make('created_at')->container(Schema::make(Livewire::make())->record(new Post));

    expect($component->timezone(static fn (): string => 'Asia/Tokyo')->{$method}($format)->formatState('2025-01-15T01:30:45+00:00'))
        ->toBe('10:30:45');
})->with([
    'PHP time format' => ['time', 'H:i:s'],
    'ISO time format' => ['isoTime', 'HH:mm:ss'],
]);

it('keeps a method timezone ahead of component and default timezones', function (string $method, string $format): void {
    config(['app.timezone' => 'UTC']);
    FilamentTimezone::set('America/New_York');

    $component = TextEntry::make('created_at')->container(Schema::make(Livewire::make())->record(new Post));

    expect($component->timezone('Asia/Tokyo')->{$method}($format, timezone: 'Europe/London')->formatState('2025-01-15T01:30:45+00:00'))
        ->toBe('01:30:45');
})->with([
    'PHP time format' => ['time', 'H:i:s'],
    'ISO time format' => ['isoTime', 'HH:mm:ss'],
]);

it('falls back to the app timezone for time-only formatting without a Filament timezone', function (string $method, string $format): void {
    config(['app.timezone' => 'UTC']);
    FilamentTimezone::set(null);

    $component = TextEntry::make('created_at')->container(Schema::make(Livewire::make())->record(new Post));

    expect($component->{$method}($format)->formatState('2025-01-15T01:30:45+00:00'))
        ->toBe('01:30:45');
})->with([
    'PHP time format' => ['time', 'H:i:s'],
    'ISO time format' => ['isoTime', 'HH:mm:ss'],
]);

it('uses the default timezone for a bare time unless explicitly overridden', function (string $method, string $format): void {
    config(['app.timezone' => 'UTC']);
    FilamentTimezone::set('America/New_York');

    $previousTestNow = Carbon::getTestNow();
    Carbon::setTestNow(Carbon::parse('2025-01-15T00:00:00+00:00'));

    try {
        $component = TextEntry::make('created_at')->container(Schema::make(Livewire::make())->record(new Post));
        $component->{$method}($format);

        expect($component->timezone('UTC')->formatState('01:30:45'))
            ->toBe('01:30:45')
            ->and($component->timezone(null)->formatState('01:30:45'))
            ->toBe('20:30:45');
    } finally {
        Carbon::setTestNow($previousTestNow);
    }
})->with([
    'PHP time format' => ['time', 'H:i:s'],
    'ISO time format' => ['isoTime', 'HH:mm:ss'],
]);

it('keeps the app timezone when date formatting replaces time formatting', function (string $timeMethod, string $timeFormat, string $dateMethod, string $dateFormat, string $state): void {
    config(['app.timezone' => 'UTC']);
    FilamentTimezone::set('America/New_York');

    $component = TextEntry::make('created_at')->container(Schema::make(Livewire::make())->record(new Post));

    expect($component->{$timeMethod}($timeFormat)->{$dateMethod}($dateFormat)->formatState($state))
        ->toBe('2025-01-15');
})->with([
    'PHP date format' => ['time', 'H:i:s', 'date', 'Y-m-d'],
    'ISO date format' => ['isoTime', 'HH:mm:ss', 'isoDate', 'YYYY-MM-DD'],
])->with([
    'date-only value' => ['2025-01-15'],
    'full timestamp' => ['2025-01-15T01:30:45+00:00'],
]);

it('uses the displayed collapsed-list state for the clipboard', function (): void {
    $entry = TextEntry::make('items')
        ->state([1, 2])
        ->numeric()
        ->prefix('!')
        ->copyable()
        ->container(Schema::make(Livewire::make()));

    expect($entry->toEmbeddedHtml())->toContain("clipboard.writeText('!1, !2')");
});

it('copies non-finite numbers as text', function (): void {
    $entry = TextEntry::make('rating')
        ->state(INF)
        ->copyable()
        ->container(Schema::make(Livewire::make()));

    expect($entry->toEmbeddedHtml())->toContain("clipboard.writeText('INF')");
});

it('renders array state as JSON instead of crashing', function (): void {
    livewire(TestComponentWithArrayStateTextEntry::class)
        ->assertSuccessful()
        ->assertSeeText('{"key":"value"}');
});

it('can display multiple values', function (): void {
    livewire(TestComponentWithMultipleTextEntry::class)
        ->assertSuccessful()
        ->assertSeeText('Tag 1')
        ->assertSeeText('Tag 2')
        ->assertSeeText('Tag 3');
});

it('injects the correct related model throughout every relationship item rendering path', function (): void {
    $team = Team::factory()->create(['name' => 'Framework team']);
    $users = collect([
        User::factory()->create([
            'name' => '',
            'email' => 'first@example.com',
            'json' => ['color' => '#ff0000', 'duplicate' => 'Duplicate', 'icon' => 'first', 'image' => 'https://example.com/first.jpg'],
        ]),
        User::factory()->create([
            'name' => 'Duplicate name',
            'email' => 'second@example.com',
            'json' => ['color' => '#00ff00', 'duplicate' => 'Duplicate', 'icon' => 'second', 'image' => 'https://example.com/second.jpg'],
        ]),
        User::factory()->create([
            'name' => 'Duplicate name',
            'email' => 'third@example.com',
            'json' => ['color' => '#0000ff', 'duplicate' => 'Duplicate', 'icon' => 'third', 'image' => 'https://example.com/third.jpg'],
        ]),
    ]);

    $team->users()->attach($users);

    $component = livewire(RenderEntriesWithRelatedRecords::class, ['team' => $team])
        ->assertSuccessful()
        ->assertSeeText("Duplicate name:{$users[1]->getKey()}:Framework team:second@example.com:Duplicate name")
        ->assertSeeText("Duplicate name:{$users[2]->getKey()}:Framework team:third@example.com:Duplicate name")
        ->assertSeeHtml('href="/users/' . $users[1]->getKey() . '"')
        ->assertSeeHtml('href="/users/' . $users[2]->getKey() . '"')
        ->assertSeeText($users->map(fn (User $user): string => "{$user->getKey()}:{$user->email}:{$user->email}")->implode(', '))
        ->assertSeeText('distinct:second@example.com:Duplicate name')
        ->assertDontSeeText('distinct:third@example.com:Duplicate name')
        ->assertSeeHtml('alt="image-' . $users[0]->getKey() . '-' . $users[0]->email . '"')
        ->assertSeeHtml('alt="image-' . $users[1]->getKey() . '-' . $users[1]->email . '"')
        ->assertDontSeeHtml('alt="image-' . $users[2]->getKey() . '-' . $users[2]->email . '"')
        ->assertSeeHtml('icon-' . $users[2]->getKey())
        ->assertSeeHtml('color-' . $users[2]->getKey())
        ->assertSeeHtml('copy-' . $users[2]->getKey());

    expect(substr_count($component->html(), 'fi-prose'))->toBeGreaterThanOrEqual(2);
});

it('can set `badge()`', function (): void {
    $entry = TextEntry::make('name');
    expect($entry->isBadge())->toBeFalse();
    $entry->badge();
    expect($entry->isBadge())->toBeTrue();
});

it('can set `badge()` to false to undo', function (): void {
    $entry = TextEntry::make('name')->badge()->badge(false);
    expect($entry->isBadge())->toBeFalse();
});

it('can set `bulleted()`', function (): void {
    $entry = TextEntry::make('name');
    expect($entry->isBulleted())->toBeFalse();
    $entry->bulleted();
    expect($entry->isBulleted())->toBeTrue();
});

it('can set `listWithLineBreaks()`', function (): void {
    $entry = TextEntry::make('name');
    expect($entry->isListWithLineBreaks())->toBeFalse();
    $entry->listWithLineBreaks();
    expect($entry->isListWithLineBreaks())->toBeTrue();
});

test('`isListWithLineBreaks()` returns true when `bulleted()` is set', function (): void {
    $entry = TextEntry::make('name')->bulleted();
    expect($entry->isListWithLineBreaks())->toBeTrue();
});

it('can set `limitList()`', function (): void {
    $entry = TextEntry::make('name')->limitList(5);
    expect($entry->getListLimit())->toBe(5);
});

it('returns the default limit of `3` for `getListLimit()` when calling `limitList()` with no argument', function (): void {
    $entry = TextEntry::make('name')->limitList();
    expect($entry->getListLimit())->toBe(3);
});

it('returns `null` for `getListLimit()` by default', function (): void {
    $entry = TextEntry::make('name');
    expect($entry->getListLimit())->toBeNull();
});

it('can set `prose()`', function (): void {
    livewire(TestComponentWithProseTextEntry::class)
        ->assertSuccessful();
});

it('can set `size()`', function (): void {
    $entry = TextEntry::make('name')->size(TextSize::Large);
    expect($entry->getSize(null))->toBe(TextSize::Large);
});

it('returns `TextSize::Small` for `getSize()` when no size is set', function (): void {
    $entry = TextEntry::make('name');
    expect($entry->getSize(null))->toBe(TextSize::Small);
});

it('converts `"base"` string to `TextSize::Medium` in `getSize()`', function (): void {
    $entry = TextEntry::make('name')->size('base');
    expect($entry->getSize(null))->toBe(TextSize::Medium);
});

it('can set `expandableLimitedList()`', function (): void {
    $entry = TextEntry::make('name');
    expect($entry->isLimitedListExpandable())->toBeFalse();
    $entry->expandableLimitedList();
    expect($entry->isLimitedListExpandable())->toBeTrue();
});

it('returns `true` for `canWrapByDefault()`', function (): void {
    $entry = TextEntry::make('name');
    expect($entry->canWrapByDefault())->toBeTrue();
});

it('can set `badge()` with a `Closure`', function (): void {
    $entry = TextEntry::make('title')
        ->badge(static fn (): bool => true);

    expect($entry->isBadge())->toBeTrue();
});

it('can set `limitList()` with a `Closure`', function (): void {
    $entry = TextEntry::make('tags')
        ->limitList(static fn (): int => 5);

    expect($entry->getListLimit())->toBe(5);
});

it('can set `size()` with a `Closure`', function (): void {
    $entry = TextEntry::make('title')
        ->size(static fn (): TextSize => TextSize::Large);

    expect($entry->getSize(null))->toBe(TextSize::Large);
});

it('can set `size()` with a string enum value', function (): void {
    $entry = TextEntry::make('title')
        ->size('lg');

    expect($entry->getSize(null))->toBe(TextSize::Large);
});

it('can set `expandableLimitedList()` with a `Closure`', function (): void {
    $entry = TextEntry::make('tags')
        ->expandableLimitedList(static fn (): bool => true);

    expect($entry->isLimitedListExpandable())->toBeTrue();
});

it('returns fluent `$this` from aggregate methods', function (): void {
    $entry = TextEntry::make('posts_count');

    expect($entry->avg('posts', 'rating'))->toBe($entry);
    expect($entry->counts('posts'))->toBe($entry);
    expect($entry->max('posts', 'rating'))->toBe($entry);
    expect($entry->min('posts', 'rating'))->toBe($entry);
    expect($entry->sum('posts', 'rating'))->toBe($entry);
});

it('defaults `isBulleted()` to `false`', function (): void {
    expect(TextEntry::make('tags')->isBulleted())->toBeFalse();
});

it('defaults `isListWithLineBreaks()` to `false`', function (): void {
    expect(TextEntry::make('tags')->isListWithLineBreaks())->toBeFalse();
});

it('defaults `isLimitedListExpandable()` to `false`', function (): void {
    expect(TextEntry::make('tags')->isLimitedListExpandable())->toBeFalse();
});

describe('formatting trust boundaries', function (): void {
    it('renders plain backed enums with rich formatting', function (BackedEnum $state, string $mode, string $expected): void {
        $entry = TextEntry::make('status')->container(Schema::make());
        $entry->{$mode}();

        expect(e($entry->formatState($state)))->toBe($expected);
    })->with([
        [StringBackedEnum::Two, 'html', 'two'],
        [IntegerBackedEnum::Zero, 'html', '0'],
        [StringBackedEnum::Two, 'markdown', "<p>two</p>\n"],
    ]);

    it('keeps plain formatter output and string affixes untrusted', function (): void {
        $entry = TextEntry::make('content')
            ->container(Schema::make())
            ->formatStateUsing(static fn (string $state): string => '<script>' . $state . '</script>')
            ->prefix('<b>Before &</b>')
            ->suffix('<i>After</i>');

        expect($entry->formatState('alert(1)'))
            ->toBe('<b>Before &</b><script>alert(1)</script><i>After</i>');
    });

    it('sanitizes formatter output in rich modes without truncating HTML', function (string $mode, string $input, string $expected): void {
        $entry = TextEntry::make('content')
            ->container(Schema::make())
            ->{$mode}(static fn (): bool => true)
            ->formatStateUsing(static fn (): string => $input)
            ->limit(2)
            ->words(1)
            ->prefix('<before>')
            ->suffix('<after>');

        $formatted = $entry->formatState('Original safe value');

        expect($formatted)->toBeInstanceOf(HtmlString::class)
            ->and($formatted->toHtml())->toBe('&lt;before&gt;' . $expected . '&lt;after&gt;');
    })->with([
        'HTML' => ['html', '<strong onclick="alert(1)">Alpha beta</strong><script>alert(2)</script><a href="javascript:alert(3)">Unsafe link</a>', '<strong>Alpha beta</strong><a>Unsafe link</a>'],
        'prose alone' => ['prose', '<strong onclick="alert(1)">Alpha beta</strong><script>alert(2)</script><a href="javascript:alert(3)">Unsafe link</a>', '<strong>Alpha beta</strong><a>Unsafe link</a>'],
        'Markdown' => ['markdown', '**Alpha beta** <i onclick="alert(1)">Gamma</i> [Unsafe link](javascript:alert%283%29)', "<p><strong>Alpha beta</strong> <i>Gamma</i> <a>Unsafe link</a></p>\n"],
    ]);

    it('honors disabled rich modes', function (): void {
        $entry = TextEntry::make('content')
            ->container(Schema::make())
            ->html()->html(static fn (): bool => false)
            ->markdown()->markdown(false)
            ->prose()->prose(false);

        expect($entry->formatState('<b onclick="alert(1)">Plain</b>'))
            ->toBe('<b onclick="alert(1)">Plain</b>');
    });

    it('preserves explicitly trusted formatter output even in rich modes', function (string $mode): void {
        $content = new class implements HasLabel, Htmlable
        {
            public function toHtml(): string
            {
                return '<span onclick="trusted()">**Alpha beta**</span>';
            }

            public function getLabel(): string
            {
                return 'Unused label';
            }
        };

        $entry = TextEntry::make('content')
            ->container(Schema::make())
            ->{$mode}()
            ->formatStateUsing(static fn (): Htmlable => $content)
            ->limit(2)
            ->words(1);

        expect($entry->formatState('Original')->toHtml())
            ->toBe('<span onclick="trusted()">**Alpha beta**</span>');
    })->with(['html', 'markdown', 'prose']);

    it('sanitizes `RichContentAttribute` before the general `Htmlable` bypass', function (bool $isMarkdown): void {
        // Return unsafe HTML at the boundary so the renderer's own sanitizer cannot mask a regression here.
        $content = Mockery::mock(RichContentAttribute::class);
        $content->shouldReceive('toHtml')
            ->andReturn('<p onclick="alert(1)">Alpha beta</p><script>alert(2)</script>');

        $entry = TextEntry::make('content')
            ->container(Schema::make())
            ->markdown($isMarkdown)
            ->limit(2)
            ->words(1);

        expect($entry->formatState($content)->toHtml())->toBe('<p>Alpha beta</p>');
    })->with([false, true]);

    it('resolves enum labels after the formatter but before rich formatting', function (string $mode, string $expected): void {
        $entry = TextEntry::make('content')
            ->container(Schema::make())
            ->{$mode}()
            ->formatStateUsing(static function (NavigationGroupEnum $state): NavigationGroupEnum {
                expect($state)->toBe(NavigationGroupEnum::Users);

                return NavigationGroupEnum::Settings;
            });

        expect($entry->formatState(NavigationGroupEnum::Users)->toHtml())->toBe($expected);
    })->with([
        ['html', 'System Settings'],
        ['prose', 'System Settings'],
        ['markdown', "<p>System Settings</p>\n"],
    ]);

    it('formats non-stringable labels according to their trust in rich modes', function (string $mode, string | Htmlable | null $label, string $expected): void {
        $state = new class($label) implements HasLabel
        {
            public function __construct(
                protected string | Htmlable | null $label,
            ) {}

            public function getLabel(): string | Htmlable | null
            {
                return $this->label;
            }
        };

        $entry = TextEntry::make('content')
            ->container(Schema::make())
            ->{$mode}()
            ->prefix('<before>');

        expect($entry->formatState($state)->toHtml())->toBe($expected);
    })->with([
        ['html', '<b onclick="alert(1)">Label</b><script>alert(2)</script>', '&lt;before&gt;<b>Label</b>'],
        ['html', null, '&lt;before&gt;'],
        ['markdown', null, '&lt;before&gt;'],
        ['markdown', new HtmlString('<b onclick="trusted()">**Label**</b>'), '&lt;before&gt;<b onclick="trusted()">**Label**</b>'],
    ]);

    it('preserves plain-mode label escaping and truncation', function (?int $limit, ?string $prefix, bool $isTrusted, string $expected): void {
        $state = new class implements HasLabel
        {
            public function getLabel(): HtmlString
            {
                return new HtmlString('<b onclick="trusted()">Alpha beta</b>');
            }
        };

        $entry = TextEntry::make('content')
            ->container(Schema::make())
            ->limit($limit)
            ->prefix($prefix);

        $formatted = $entry->formatState($state);

        expect($formatted instanceof Htmlable)->toBe($isTrusted)
            ->and(e($formatted))->toBe($expected);

        if (! $isTrusted) {
            expect($formatted)->toBeString();
        }
    })->with([
        'unformatted' => [null, null, true, '<b onclick="trusted()">Alpha beta</b>'],
        'non-truncating limit' => [100, null, true, '<b onclick="trusted()">Alpha beta</b>'],
        'truncating limit' => [2, null, false, '&lt;b...'],
        'string prefix' => [null, 'Label: ', false, 'Label: &lt;b onclick=&quot;trusted()&quot;&gt;Alpha beta&lt;/b&gt;'],
    ]);

    it('preserves sanitized `Stringable` output instead of switching to a trusted label', function (string $mode, string $expected): void {
        $state = Mockery::mock(HasLabel::class);
        $state->shouldReceive('__toString')->andReturn('<b onclick="alert(1)">Original</b>');
        $state->shouldNotReceive('getLabel');

        $entry = TextEntry::make('content')
            ->container(Schema::make())
            ->{$mode}();

        expect($entry->formatState($state)->toHtml())->toBe($expected);
    })->with([
        ['html', '<b>Original</b>'],
        ['prose', '<b>Original</b>'],
        ['markdown', "<p><b>Original</b></p>\n"],
    ]);

    it('escapes only untrusted parts when affixes promote plain state to HTML', function (bool $trustedPrefix, bool $trustedSuffix, string $expected): void {
        $entry = TextEntry::make('content')
            ->container(Schema::make())
            ->prefix(static fn (): string | HtmlString => $trustedPrefix ? new HtmlString('<b onclick="before()">Before</b>') : '<b>Before &</b>')
            ->suffix(static fn (): string | HtmlString => $trustedSuffix ? new HtmlString('<i onclick="after()">After</i>') : '<i>After "</i>');

        expect($entry->formatState('<script>alert(1)</script>&')->toHtml())->toBe($expected);
    })->with([
        'trusted prefix' => [true, false, '<b onclick="before()">Before</b>&lt;script&gt;alert(1)&lt;/script&gt;&amp;&lt;i&gt;After &quot;&lt;/i&gt;'],
        'trusted suffix' => [false, true, '&lt;b&gt;Before &amp;&lt;/b&gt;&lt;script&gt;alert(1)&lt;/script&gt;&amp;<i onclick="after()">After</i>'],
        'both trusted' => [true, true, '<b onclick="before()">Before</b>&lt;script&gt;alert(1)&lt;/script&gt;&amp;<i onclick="after()">After</i>'],
    ]);

    it('applies character then word limits before escaping and adding trusted affixes', function (int $limit, string $expected): void {
        $entry = TextEntry::make('content')
            ->container(Schema::make())
            ->formatStateUsing(static fn (): string => 'alpha beta gamma delta')
            ->limit(static fn (): int => $limit, end: static fn (): string => '<cut>')
            ->words(static fn (): int => 1, end: static fn (): string => '<word>')
            ->prefix(new HtmlString('<i>Before</i>'))
            ->suffix('<tail>');

        expect($entry->formatState('Original')->toHtml())->toBe($expected);
    })->with([
        'character limit inside first word' => [3, '<i>Before</i>alp&lt;cut&gt;&lt;tail&gt;'],
        'word limit after character limit' => [8, '<i>Before</i>alpha&lt;word&gt;&lt;tail&gt;'],
    ]);

    it('escapes plain state without double escaping trusted content across render paths', function (string $path): void {
        $entry = TextEntry::make('content')
            ->container(Schema::make(Livewire::make()))
            ->state($path === 'single' ? '<script>alert(1)</script>&' : ['<script>alert(1)</script>&', new HtmlString('<em>Trusted second</em>')])
            ->prefix('<before>')
            ->suffix('<after>');

        match ($path) {
            'badges' => $entry->badge(),
            'bullets' => $entry->bulleted(),
            'expandable' => $entry->listWithLineBreaks()->limitList(1)->expandableLimitedList(),
            'linked' => $entry->url('https://example.com'),
            default => null,
        };

        $html = $entry->toHtml();

        expect($html)
            ->toContain('&lt;before&gt;&lt;script&gt;alert(1)&lt;/script&gt;&amp;&lt;after&gt;')
            ->not->toContain('<script>', '<before>', '<after>');

        if ($path !== 'single') {
            expect($html)->toContain('&lt;before&gt;<em>Trusted second</em>&lt;after&gt;');
        }
    })->with(['single', 'collapsed', 'badges', 'bullets', 'expandable', 'linked']);
});

describe('rendering', function (): void {
    it('can render with `badge()`', function (): void {
        livewire(RenderTextEntryWithBadge::class)->assertSuccessful();
    });

    it('can render with `badge()` set via `Closure`', function (): void {
        livewire(RenderTextEntryWithClosureBadge::class)->assertSuccessful();
    });

    it('can render with `badge(false)` undone', function (): void {
        livewire(RenderTextEntryWithBadgeFalse::class)->assertSuccessful();
    });

    it('can render with `bulleted()`', function (): void {
        livewire(RenderTextEntryWithBulleted::class)->assertSuccessful();
    });

    it('can render with `listWithLineBreaks()`', function (): void {
        livewire(RenderTextEntryWithListWithLineBreaks::class)->assertSuccessful();
    });

    it('can render with `limitList()`', function (): void {
        livewire(RenderTextEntryWithLimitList::class)->assertSuccessful();
    });

    it('can render with `limitList()` set via `Closure`', function (): void {
        livewire(RenderTextEntryWithClosureLimitList::class)->assertSuccessful();
    });

    it('can render with `limitList()` default', function (): void {
        livewire(RenderTextEntryWithDefaultLimitList::class)->assertSuccessful();
    });

    it('can render with `size()` enum', function (): void {
        livewire(RenderTextEntryWithSizeEnum::class)->assertSuccessful();
    });

    it('can render with `size()` set via `Closure`', function (): void {
        livewire(RenderTextEntryWithClosureSize::class)->assertSuccessful();
    });

    it('can render with `size()` string "base"', function (): void {
        livewire(RenderTextEntryWithSizeBase::class)->assertSuccessful();
    });

    it('can render with `size()` string enum value', function (): void {
        livewire(RenderTextEntryWithSizeString::class)->assertSuccessful();
    });

    it('can render with `expandableLimitedList()`', function (): void {
        livewire(RenderTextEntryWithExpandableLimitedList::class)->assertSuccessful();
    });

    it('can render with `expandableLimitedList()` set via `Closure`', function (): void {
        livewire(RenderTextEntryWithClosureExpandableLimitedList::class)->assertSuccessful();
    });
});

it('renders labels and wrapper URLs', function (): void {
    Artisan::call('filament:assets');

    $this->actingAs(User::factory()->create());

    visit('/infolist-entries-browser-test', [
        'permissions' => ['clipboard-read', 'clipboard-write'],
    ])
        ->assertNoSmoke()
        ->assertSeeIn('[data-testid="enum-label"]', 'User Management')
        ->assertSeeIn('[data-testid="enum-value-entry"]', 'Value: tw...')
        ->assertSeeIn('[data-testid="enum-zero-entry"]', '0')
        ->click('[data-testid="enum-zero-entry"] [role="button"]')
        ->assertScript('navigator.clipboard.readText()', '0')
        ->assertSeeIn('[data-testid="trusted-label"]', 'Label: <strong>Alpha beta</strong> (label)')
        ->assertNotPresent('[data-testid="trusted-label"] strong')
        ->assertCount('[data-testid="linked-entry"] a', 1);
});

it("renders an `action()` shared by several entries with each entry's own key", function (): void {
    livewire(TestComponentWithSharedActionTextEntries::class)
        ->assertSeeHtml('\\u0022schemaComponent\\u0022:\\u0022infolist.first\\u0022')
        ->assertSeeHtml('\\u0022schemaComponent\\u0022:\\u0022infolist.second\\u0022')
        ->call('mountAction', 'open', [], ['schemaComponent' => 'infolist.second'])
        ->assertMountedActionModalSee('Second value');
});

class TestComponentWithTextEntry extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->state([
                'name' => 'Test Name',
            ])
            ->components([
                TextEntry::make('name'),
            ]);
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                {{ $this->infolist }}
            </div>
            BLADE;
    }
}

class RenderEntriesWithRelatedRecords extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public Team $team;

    public function mount(Team $team): void
    {
        $team->load(['users' => static fn ($query) => $query->orderBy('users.id')]);

        $this->team = $team;
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->record($this->team)
            ->components([
                TextEntry::make('users.name')
                    ->badge()
                    ->prefix(static fn (string $state, User $relatedRecord): string => "{$state}:{$relatedRecord->getKey()}:")
                    ->colors(static fn (string $state, User $relatedRecord): array => [
                        'success' => static fn (string $state, User $relatedRecord): bool => $state === $relatedRecord->name,
                    ])
                    ->icons(static fn (string $state, User $relatedRecord): array => [
                        'heroicon-o-check' => static fn (string $state, User $relatedRecord): bool => $state === $relatedRecord->name,
                    ])
                    ->formatStateUsing(static fn (Team $record, User $relatedRecord, string $state): string => "{$record->name}:{$relatedRecord->email}:{$state}")
                    ->url(static fn (string $state, User $relatedRecord): string => ($state === $relatedRecord->name) ? "/users/{$relatedRecord->getKey()}" : '/invalid')
                    ->tooltip(static fn (string $state, User $relatedRecord): string => "text-{$relatedRecord->getKey()}-{$state}"),
                TextEntry::make('users.email')
                    ->key('collapsed-copyable-users')
                    ->copyable()
                    ->prefix(static fn (string $state, User $relatedRecord): string => "{$relatedRecord->getKey()}:{$state}:"),
                TextEntry::make('users.name')
                    ->key('distinct-users')
                    ->distinctList()
                    ->badge()
                    ->formatStateUsing(static fn (User $relatedRecord, string $state): string => "distinct:{$relatedRecord->email}:{$state}"),
                TextEntry::make('users.email')
                    ->key('prose-users')
                    ->formatStateUsing(static fn (string $state): string => "prose:{$state}")
                    ->prose(static fn (string $state, User $relatedRecord): bool => $state === $relatedRecord->email),
                TextEntry::make('users.email')
                    ->key('markdown-users')
                    ->formatStateUsing(static fn (string $state): string => "markdown:{$state}")
                    ->markdown(static fn (string $state, User $relatedRecord): bool => $state === $relatedRecord->email)
                    ->commonMarkOptions(static fn (string $state, User $relatedRecord): array => $state === $relatedRecord->email ? [] : ['html_input' => 'strip']),
                ImageEntry::make('users.email')
                    ->key('user-images')
                    ->checkFileExistence(static fn (string $state, User $relatedRecord): bool => $state !== $relatedRecord->email)
                    ->limit(2)
                    ->alt(static fn (string $state, User $relatedRecord): string => "image-{$relatedRecord->getKey()}-{$state}"),
                IconEntry::make('users.email')
                    ->key('user-icons')
                    ->icon(Heroicon::Check)
                    ->tooltip(static fn (string $state, User $relatedRecord): string => "icon-{$relatedRecord->getKey()}-{$state}"),
                ColorEntry::make('users.email')
                    ->key('user-colors')
                    ->copyable(static fn (string $state, User $relatedRecord): bool => $state === $relatedRecord->email)
                    ->copyableState(static fn (string $state, User $relatedRecord): string => "copy-{$relatedRecord->getKey()}-{$state}")
                    ->tooltip(static fn (string $state, User $relatedRecord): string => "color-{$relatedRecord->getKey()}-{$state}"),
            ]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class TestComponentWithFormattedTextEntry extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->state([
                'message' => 'hello world',
            ])
            ->components([
                TextEntry::make('message')
                    ->formatStateUsing(fn (string $state): string => strtoupper($state)),
            ]);
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                {{ $this->infolist }}
            </div>
            BLADE;
    }
}

class TestComponentWithArrayStateTextEntry extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->state([
                'data' => 'placeholder',
            ])
            ->components([
                TextEntry::make('data')
                    ->formatStateUsing(fn (): array => ['key' => 'value']),
            ]);
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                {{ $this->infolist }}
            </div>
            BLADE;
    }
}

class TestComponentWithMultipleTextEntry extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->state([
                'tags' => ['Tag 1', 'Tag 2', 'Tag 3'],
            ])
            ->components([
                TextEntry::make('tags'),
            ]);
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                {{ $this->infolist }}
            </div>
            BLADE;
    }
}

class TestComponentWithProseTextEntry extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->state([
                'description' => '<p>Hello world</p>',
            ])
            ->components([
                TextEntry::make('description')->prose(),
            ]);
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                {{ $this->infolist }}
            </div>
            BLADE;
    }
}

class RenderTextEntryWithBadge extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['name' => 'Test'])->components([TextEntry::make('name')->badge()]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderTextEntryWithClosureBadge extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['name' => 'Test'])->components([TextEntry::make('name')->badge(static fn (): bool => true)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderTextEntryWithBadgeFalse extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['name' => 'Test'])->components([TextEntry::make('name')->badge()->badge(false)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderTextEntryWithBulleted extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['tags' => ['A', 'B']])->components([TextEntry::make('tags')->bulleted()]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderTextEntryWithListWithLineBreaks extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['tags' => ['A', 'B']])->components([TextEntry::make('tags')->listWithLineBreaks()]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderTextEntryWithLimitList extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['tags' => ['A', 'B', 'C', 'D']])->components([TextEntry::make('tags')->limitList(2)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderTextEntryWithClosureLimitList extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['tags' => ['A', 'B', 'C']])->components([TextEntry::make('tags')->limitList(static fn (): int => 5)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderTextEntryWithDefaultLimitList extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['tags' => ['A', 'B', 'C', 'D']])->components([TextEntry::make('tags')->limitList()]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderTextEntryWithSizeEnum extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['name' => 'Test'])->components([TextEntry::make('name')->size(TextSize::Large)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderTextEntryWithClosureSize extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['name' => 'Test'])->components([TextEntry::make('name')->size(static fn (): TextSize => TextSize::Large)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderTextEntryWithSizeBase extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['name' => 'Test'])->components([TextEntry::make('name')->size('base')]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderTextEntryWithSizeString extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['name' => 'Test'])->components([TextEntry::make('name')->size('lg')]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderTextEntryWithExpandableLimitedList extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['tags' => ['A', 'B', 'C', 'D']])->components([
            TextEntry::make('tags')->listWithLineBreaks()->limitList(2)->expandableLimitedList(),
        ]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderTextEntryWithClosureExpandableLimitedList extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['tags' => ['A', 'B', 'C', 'D']])->components([
            TextEntry::make('tags')->listWithLineBreaks()->limitList(2)->expandableLimitedList(static fn (): bool => true),
        ]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class TestComponentWithSharedActionTextEntries extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        $action = Action::make('open')
            ->modalDescription(static fn (TextEntry $component): string => $component->getState())
            ->modalSubmitAction(false);

        return $schema
            ->state([
                'first' => 'First value',
                'second' => 'Second value',
            ])
            ->components([
                TextEntry::make('first')->action($action),
                TextEntry::make('second')->action($action),
            ]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}
