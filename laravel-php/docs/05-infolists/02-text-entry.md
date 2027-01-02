---
title: Text entry
---

## Introduction

Text entries display simple text:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('title');
```

## Customizing the color

You may set a color for the text:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('status')
    ->color('primary');
```

Choose `gray` (the default), `primary`, `success`, `info`, `warning`, `danger` or a Tailwind CSS palette such as `indigo`. You may also pass a `Filament\Color` case.

<DynamicSetting language="php" methods="color()" expressions="browser" />

## Adding an icon

Text entries may also have an icon:

```php
use Filament\Heroicon;
use Filament\Infolists\Components\TextEntry;

TextEntry::make('email')
    ->icon(Heroicon::OutlinedEnvelope);
```

The icon appears before the text by default. You may move it after the text using `iconPosition()`:

```php
use Filament\Heroicon;
use Filament\IconPosition;
use Filament\Infolists\Components\TextEntry;

TextEntry::make('email')
    ->icon(Heroicon::OutlinedEnvelope)
    ->iconPosition(IconPosition::After);
```

The icon color defaults to the text color, but you may customize it separately using `iconColor()`:

```php
use Filament\Heroicon;
use Filament\Infolists\Components\TextEntry;

TextEntry::make('email')
    ->icon(Heroicon::OutlinedEnvelope)
    ->iconColor('primary');
```

<DynamicSetting language="php" methods="icon() iconPosition() iconColor()" expressions="browser" />

## Displaying as a "badge"

You may display the text as a badge using the `badge()` method. Combine it with a [color](#customizing-the-color) that matches each status:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('status')
    ->badge()
    ->color(static fn (string $state): string => match ($state) {
        'draft' => 'gray',
        'reviewing' => 'warning',
        'published' => 'success',
        'rejected' => 'danger',
        default => 'gray',
    });
```

You may add other things to the badge, like an [icon](#adding-an-icon).

<DynamicSetting language="php" methods="badge()" expressions="browser" />

When the state is an [enum](../resources/enums#displaying-enum-values) or a list of cases, the entry uses each case's label, color and icon. Set `color()` or `icon()` to override it, or pass `false` to hide it.

## Formatting

Use `formatStateUsing()` to change the displayed text without changing the entry's state. The callback receives the state and returns the text:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('status')
    ->formatStateUsing(static fn (string $state): string => __("statuses.{$state}"));
```

Other callbacks, such as `color()` and `tooltip()`, still receive the original `$state`. Formatting runs on the server, so a formatted entry doesn't follow a [browser expression](overview#showing-entries-alongside-fields).

Each format method replaces the previous one. Use `formatStateUsing(null)` to remove the current format.

<DynamicSetting language="php" methods="formatStateUsing()" expressions="none" />

### Date formatting

You may use the `date()`, `dateTime()` and `time()` methods to format the entry's state using [PHP date formatting tokens](https://www.php.net/manual/en/datetime.format.php):

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('created_at')
    ->dateTime();
```

You may pass a custom format to any of them:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('created_at')
    ->dateTime('j F Y H:i');
```

#### Localizing dates and times

Dates, times, relative text and tooltips use Laravel's locale for the current request. You may set it in middleware with `app()->setLocale('fr')`. Unsupported request locales fall back to English. A Carbon instance with its own locale keeps it.

The locale translates month, weekday and AM/PM names without changing your format or time zone.

#### Date formatting using Carbon macro formats

You may use the `isoDate()`, `isoDateTime()` and `isoTime()` methods to format the state using [Carbon's macro formats](https://carbon.nesbot.com/guide/date-time-manipulation/common-formats.html), which depend on the app's locale:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('created_at')
    ->isoDateTime();
```

#### Relative date formatting

You may use `since()` to format the state relative to now, using [Carbon's `diffForHumans()`](https://carbon.nesbot.com/guide/date-time-manipulation/difference-for-humans.html):

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('created_at')
    ->since();
```

#### Displaying a formatted date in a tooltip

You may use `dateTooltip()`, `dateTimeTooltip()`, `timeTooltip()`, `isoDateTooltip()`, `isoDateTimeTooltip()`, `isoTimeTooltip()` or `sinceTooltip()` to show a formatted date in a tooltip, often to give more detail:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('created_at')
    ->since()
    ->dateTimeTooltip();
```

#### Setting the timezone for date formatting

Each date method accepts a `timezone` argument. Use `timezone()` to set one for every date method on the entry:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('created_at')
    ->dateTime()
    ->timezone('America/New_York');
```

Without one, dates use the app's timezone.

<DynamicSetting language="php" methods="timezone()" expressions="none" />

### Number formatting

The `numeric()` method formats an entry as a number:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('stock')
    ->numeric();
```

You may customize the number of decimal places:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('stock')
    ->numeric(decimalPlaces: 0);
```

By default, the app's locale chooses the formatting. You may pass another `locale`, or set `decimalSeparator` and `thousandsSeparator` yourself:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('stock')
    ->numeric(decimalPlaces: 2, decimalSeparator: ',', thousandsSeparator: '.');
```

### Money formatting

The `money()` method formats a number as an amount of a currency:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('price')
    ->money('EUR');
```

Use `divideBy` to convert stored minor units, such as cents:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('price')
    ->money('EUR', divideBy: 100, locale: 'de-DE');
```

This displays `123450` as `1.234,50 €`. You may also pass `decimalPlaces` to override the currency's precision. Values that aren't numeric display unchanged.

Both `numeric()` and `money()` accept a `locale` callback, so you can use the browser's preferred language:

```php
use Filament\Infolists\Components\TextEntry;
use Illuminate\Http\Request;

TextEntry::make('price')
    ->money('EUR', locale: static fn (Request $request): ?string => $request->getPreferredLanguage(['en', 'de']));
```

### Rendering Markdown

The `markdown()` method renders the state as Markdown:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('description')
    ->markdown();
```

### Rendering HTML

The `html()` method renders the state as HTML:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('description')
    ->html();
```

The browser renders Markdown and HTML and sanitizes the result with DOMPurify, removing scripts and event handlers. Install the `marked` and `dompurify` packages described in the [installation guide](../introduction/installation#installing-the-frontend).

Use `prose()` to give the rendered content typographic styles for headings, paragraphs and lists. Markdown has them by default.

<DynamicSetting language="php" methods="prose()" expressions="browser" />

<DynamicSetting language="php" methods="markdown() html()" expressions="none" />

#### Returning HTML from a formatter

Strings display literally by default. To mark an individual result as HTML, return an `HtmlString` from `formatStateUsing()`:

```php
use Filament\Infolists\Components\TextEntry;
use Illuminate\Support\HtmlString;

TextEntry::make('reference')
    ->formatStateUsing(static fn (string $state): HtmlString => new HtmlString('<strong>' . e($state) . '</strong>'));
```

Filament sanitizes `HtmlString` and Laravel views without parsing them as Markdown. They can include CSS classes and images, so escape interpolated values and check image URLs. Use ordinary strings for user content.

For [rich editor content](../forms/rich-editor#rendering-rich-content), pass the editor's `RichContent` configuration to `richContent()` to display HTML or a TipTap document with its colors, alignment, grids and tables. Ordinary `html()` removes inline styles.

Links inside the content become plain text when the entry has a URL, an action or copying enabled.

## Listing multiple values

A text entry displays a list as comma-separated values. You may use `listWithLineBreaks()` to put each value on its own line:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('authors')
    ->listWithLineBreaks();
```

The state may be a list or a collection, and a keyed array throws a `LogicException`. Callbacks such as `color()`, `icon()`, `url()` and `tooltip()` run once for each value and receive it as `$state`.

### Adding bullet points to the list

You may add a bullet point to each list item using `bulleted()`:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('authors')
    ->bulleted();
```

<DynamicSetting language="php" methods="listWithLineBreaks() bulleted()" expressions="browser" />

### Limiting the number of values in the list

You can limit the number of values in the list using `limitList()`:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('authors')
    ->listWithLineBreaks()
    ->limitList(3);
```

#### Expanding the limited list

You can let users expand and collapse the limited items using `expandableLimitedList()`:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('authors')
    ->listWithLineBreaks()
    ->limitList(3)
    ->expandableLimitedList();
```

Users can expand the list only when `listWithLineBreaks()` or `bulleted()` puts each item on its own line. If an expression controls either setting, Filament sends all items for the expandable list even when it starts inline.

### Splitting a single value into multiple list items

You may split a text value into list items using `separator()`. This is useful for displaying comma-separated tags [as badges](#displaying-as-a-badge):

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('tags')
    ->badge()
    ->separator(',');
```

<DynamicSetting language="php" methods="limitList() expandableLimitedList() separator()" expressions="none" />

## Aggregating relationships

Use `counts()` to count records in a loaded relationship, or `sum()`, `avg()`, `min()` and `max()` to summarize a numeric column. Load only the rows the user may see on the [subject](overview#reading-a-subject-and-related-data):

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('orders_count')
    ->counts('orders')
    ->placeholder('Not loaded');

TextEntry::make('subtotal')
    ->sum('orders', 'total')
    ->money('EUR');
```

Filament reads an array or eager `Collection` from the current subject's loaded Eloquent relationship, array key or public property. It doesn't run a query or iterate a lazy collection. For Eloquent rows, it uses the stored attributes before casts and accessors.

An unloaded relationship has no value. An empty collection has a count of zero. Column summaries skip `null` and have no value if no numbers remain. Missing or nonnumeric columns raise a `LogicException`.

You may return the rows from a callback, for example to summarize only paid orders. The column name may also come from a callback:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('paid_total')
    ->sum(static fn (array $subject): array => array_filter($subject['orders'], static fn (array $order): bool => $order['paid']), 'total');
```

<DynamicSetting language="php" methods="counts() sum() avg() min() max()" expressions="none" />

If you load one page of orders, the summary covers only that page. For a total across all authorized orders, calculate it in your query and pass the result through `state()` instead:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('total')
    ->state(static fn (array $subject) => $subject['orders_sum_total'])
    ->money('EUR');
```

## Customizing the text size

Text entries use the body text size by default. You may change it to `TextSize::ExtraSmall`, `TextSize::Small`, `TextSize::Medium`, `TextSize::Large` or `TextSize::ExtraLarge`:

```php
use Filament\Infolists\Components\TextEntry;
use Filament\TextSize;

TextEntry::make('title')
    ->size(TextSize::Large);
```

## Customizing the font weight

Text entries have regular font weight by default. You may change it to `FontWeight::Thin`, `FontWeight::ExtraLight`, `FontWeight::Light`, `FontWeight::Medium`, `FontWeight::SemiBold`, `FontWeight::Bold`, `FontWeight::ExtraBold` or `FontWeight::Black`:

```php
use Filament\FontWeight;
use Filament\Infolists\Components\TextEntry;

TextEntry::make('title')
    ->weight(FontWeight::Bold);
```

## Customizing the font family

Text entries use the panel's font by default. You may change it to `FontFamily::Sans`, `FontFamily::Serif` or `FontFamily::Mono`:

```php
use Filament\FontFamily;
use Filament\Infolists\Components\TextEntry;

TextEntry::make('api_key')
    ->label('API key')
    ->fontFamily(FontFamily::Mono);
```

<DynamicSetting language="php" methods="size() weight() fontFamily()" expressions="browser" />

## Handling long text

### Limiting text length

You may `limit()` the length of the entry's value:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('description')
    ->limit(50);
```

By default, Filament appends an ellipsis (`...`) to truncated text. You may pass a custom string to `end`:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('description')
    ->limit(50, end: ' (more)');
```

### Limiting word count

You may limit the number of `words()` displayed in the entry:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('description')
    ->words(10);
```

`words()` accepts the same `end` argument. Neither limit applies to Markdown or HTML.

<DynamicSetting language="php" methods="limit() words()" expressions="none" />

The entry sends only the shortened text by default. If the user may see the full value, you can show it on hover and keyboard focus and let them copy it:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('description')
    ->words(10)
    ->tooltip(static fn (?string $state): ?string => $state)
    ->copyable()
    ->copyableState(static fn (string $state): string => $state);
```

Keep essential details visible in the entry or its helper text, since touch users may miss a tooltip.

### Limiting text to a specific number of lines

You may clamp the text to a number of lines using `lineClamp()`:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('description')
    ->lineClamp(2);
```

Clamping only changes what is visible. The browser still receives and copies the full text.

### Preventing text wrapping

Text wraps to the next line by default. You can prevent this using `wrap(false)`:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('description')
    ->wrap(false);
```

<DynamicSetting language="php" methods="lineClamp()" expressions="none" />

<DynamicSetting language="php" methods="wrap()" expressions="browser" />

## Adding a prefix or suffix

You may add text before or after the value using `prefix()` and `suffix()`:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('domain')
    ->prefix('https://')
    ->suffix('.com');
```

<DynamicSetting language="php" methods="prefix() suffix()" expressions="none" />

## Allowing the text to be copied to the clipboard

Use `copyable()` to let the user click the text to copy it to the clipboard. You may customize the confirmation message using `copyMessage()`:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('api_key')
    ->label('API key')
    ->copyable()
    ->copyMessage('API key copied');
```

By default, copying uses the displayed plain text, including the prefix and suffix, without Markdown or HTML tags. `copyableState()` overrides it. Copying needs a secure (HTTPS) connection. A [URL](overview#presenting-the-value) or action on the value takes precedence.

<DynamicSetting language="php" methods="copyable() copyMessage()" expressions="browser" />

<DynamicSetting language="php" methods="copyableState()" expressions="none" />

## Adding suffix and prefix actions

Prefix and suffix actions default to small icon buttons. Give each action an icon or choose another trigger.

You may place an [action](../actions/overview) before and after the entry using `prefixAction()` and `suffixAction()`:

```php
use Filament\Actions\Action;
use Filament\Heroicon;
use Filament\Infolists\Components\TextEntry;

TextEntry::make('cost')
    ->prefix('€')
    ->suffixAction(Action::make('copyCostToPrice')->icon(Heroicon::DocumentDuplicate));
```

Use `prefixActions()` and `suffixActions()` to add several. Each call appends actions in the order you register them.
