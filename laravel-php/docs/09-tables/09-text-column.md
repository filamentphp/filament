---
title: Text column
---

## Introduction

Text columns display simple text:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('title');
```

Formatting changes only what the cell displays. Sorting, searching and filtering still use the stored value.

## Customizing the color

You may set a color for the text:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('status')
    ->color('primary');
```

Choose `gray` (the default), `primary`, `success`, `info`, `warning`, `danger` or a Tailwind CSS palette such as `indigo`. You may also pass a `Filament\Color` case.

## Adding an icon

Text columns may also have an icon:

```php
use Filament\Heroicon;
use Filament\Tables\Columns\TextColumn;

TextColumn::make('email')
    ->icon(Heroicon::OutlinedEnvelope);
```

The icon appears before the text by default. You may move it after the text using `iconPosition()`, and give it its own color using `iconColor()`:

```php
use Filament\Heroicon;
use Filament\IconPosition;
use Filament\Tables\Columns\TextColumn;

TextColumn::make('email')
    ->icon(Heroicon::OutlinedEnvelope)
    ->iconPosition(IconPosition::After)
    ->iconColor('primary');
```

<DynamicSetting language="php" methods="color() icon() iconPosition() iconColor()" expressions="server" />

## Displaying as a "badge"

You may display the text as a badge using the `badge()` method. Combine it with a [color](#customizing-the-color) that matches each status:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('status')
    ->badge()
    ->color(static fn (string $state): string => match ($state) {
        'draft' => 'gray',
        'reviewing' => 'warning',
        'published' => 'success',
        'rejected' => 'danger',
        default => 'gray',
    });
```

<DynamicSetting language="php" methods="badge()" expressions="server" />

When the state is an [enum](../resources/enums#displaying-enum-values) or a list of cases, the column uses each case's label, color and icon. Set `color()` or `icon()` to override it, or pass `false` to hide it.

## Formatting

Use `formatStateUsing()` to change the displayed text. The callback receives the state and returns the text:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('status')
    ->formatStateUsing(static fn (string $state): string => __("statuses.{$state}"));
```

Other callbacks, such as `color()` and `tooltip()`, still receive the original `$state`. Each format method replaces the previous one. Use `formatStateUsing(null)` to remove the current format.

<DynamicSetting language="php" methods="formatStateUsing()" expressions="none" />

By default, `DateTimeInterface` values, including Carbon dates, display in the `Y-m-d H:i:s` format.

### Date formatting

You may use the `date()`, `dateTime()` and `time()` methods to format the column's state using [PHP date formatting tokens](https://www.php.net/manual/en/datetime.format.php):

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('created_at')
    ->dateTime('j F Y H:i');
```

Dates use Laravel's locale for the current request, as described for [text entries](../infolists/text-entry#localizing-dates-and-times).

#### Date formatting using Carbon macro formats

You may use the `isoDate()`, `isoDateTime()` and `isoTime()` methods to format the state using [Carbon's macro formats](https://carbon.nesbot.com/guide/date-time-manipulation/common-formats.html), which depend on the app's locale:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('created_at')
    ->isoDateTime();
```

#### Relative date formatting

You may use `since()` to format the state relative to now, such as "3 days ago":

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('created_at')
    ->since();
```

#### Displaying a formatted date in a tooltip

You may use `dateTooltip()`, `dateTimeTooltip()`, `timeTooltip()`, `isoDateTooltip()`, `isoDateTimeTooltip()`, `isoTimeTooltip()` or `sinceTooltip()` to show a formatted date in a tooltip:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('created_at')
    ->since()
    ->dateTimeTooltip();
```

#### Setting the timezone for date formatting

Each date method accepts a `timezone` argument. Use `timezone()` to set one for every date method on the column:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('created_at')
    ->dateTime()
    ->timezone('America/New_York');
```

### Number formatting

The `numeric()` method formats a column as a number in the app's locale:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('stock')
    ->numeric(decimalPlaces: 0);
```

You may also pass a `locale`, or set `decimalSeparator` and `thousandsSeparator` yourself.

### Money formatting

The `money()` method formats a number as an amount of a currency. Use `divideBy` to convert stored minor units, such as cents:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('price')
    ->money('EUR', divideBy: 100);
```

### Rendering Markdown

The `markdown()` method renders the state as Markdown:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('description')
    ->markdown();
```

### Rendering HTML

The `html()` method renders the state as HTML:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('description')
    ->html();
```

The browser renders Markdown and HTML and sanitizes the result with DOMPurify, removing scripts and event handlers. Install the `marked` and `dompurify` packages described in the [installation guide](../introduction/installation#installing-the-frontend).

<DynamicSetting language="php" methods="markdown() html()" expressions="none" />

#### Returning HTML from a formatter

Strings display literally by default. To mark an individual result as HTML, return an `HtmlString` from `formatStateUsing()`:

```php
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\HtmlString;

TextColumn::make('reference')
    ->formatStateUsing(static fn (string $state): HtmlString => new HtmlString('<strong>' . e($state) . '</strong>'));
```

Escape interpolated values, and use ordinary strings for user content.

## Displaying a description

Descriptions display smaller text below the value:

```php
use Filament\Resources\Record;
use Filament\Tables\Columns\TextColumn;

TextColumn::make('title')
    ->description(static fn (Record $record): ?string => $record->attributes['subtitle'] ?? null);
```

Pass `position: 'above'` to display it above the value instead. A column may have one description above and one below:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('title')
    ->description('Internal', position: 'above')
    ->description('Reviewed');
```

<DynamicSetting language="php" methods="description()" expressions="none" />

## Setting a default value

Use `default()` to display a value when the record's value is `null`, blank text or an empty list:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('status')
    ->default('draft');
```

<DynamicSetting language="php" methods="default()" expressions="none" />

## Displaying a placeholder

Use `placeholder()` to display muted text in an empty cell, without treating it as the value:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('notes')
    ->placeholder('No notes');
```

<DynamicSetting language="php" methods="placeholder()" expressions="server" />

## Listing multiple values

A text column displays a list as comma-separated values. You may use `listWithLineBreaks()` to put each value on its own line, or `bulleted()` to add a bullet point to each one:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('authors')
    ->listWithLineBreaks();
```

Callbacks such as `color()`, `icon()` and `tooltip()` run once for each value and receive it as `$state`. `badge()` receives the whole list.

<DynamicSetting language="php" methods="listWithLineBreaks() bulleted()" expressions="server" />

### Limiting the number of values in the list

You can limit the number of values in the list using `limitList()`. The cell shows how many items it left out:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('authors')
    ->listWithLineBreaks()
    ->limitList(3);
```

#### Expanding the limited list

You can let users expand and collapse the limited items using `expandableLimitedList()`:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('authors')
    ->listWithLineBreaks()
    ->limitList(3)
    ->expandableLimitedList();
```

Users can expand the list only when `listWithLineBreaks()` or `bulleted()` puts each item on its own line.

### Splitting a single value into multiple list items

You may split a text value into list items using `separator()`. This is useful for displaying comma-separated tags [as badges](#displaying-as-a-badge):

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('tags')
    ->badge()
    ->separator(',');
```

<DynamicSetting language="php" methods="limitList() expandableLimitedList() separator()" expressions="none" />

## Customizing the text size

Text columns use the body text size by default. You may change it to `TextSize::ExtraSmall`, `TextSize::Small`, `TextSize::Medium`, `TextSize::Large` or `TextSize::ExtraLarge`:

```php
use Filament\Tables\Columns\TextColumn;
use Filament\TextSize;

TextColumn::make('title')
    ->size(TextSize::Large);
```

## Customizing the font weight

Text columns have regular font weight by default. You may change it to `FontWeight::Thin`, `FontWeight::ExtraLight`, `FontWeight::Light`, `FontWeight::Medium`, `FontWeight::SemiBold`, `FontWeight::Bold`, `FontWeight::ExtraBold` or `FontWeight::Black`:

```php
use Filament\FontWeight;
use Filament\Tables\Columns\TextColumn;

TextColumn::make('title')
    ->weight(FontWeight::Bold);
```

## Customizing the font family

Text columns use the panel's font by default. You may change it to `FontFamily::Sans`, `FontFamily::Serif` or `FontFamily::Mono`:

```php
use Filament\FontFamily;
use Filament\Tables\Columns\TextColumn;

TextColumn::make('sku')
    ->fontFamily(FontFamily::Mono);
```

<DynamicSetting language="php" methods="size() weight() fontFamily()" expressions="server" />

## Handling long text

### Limiting text length

You may `limit()` the length of the column's value:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('description')
    ->limit(50);
```

By default, Filament appends an ellipsis (`...`) to truncated text. You may pass a custom string to `end`:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('description')
    ->limit(50, end: ' (more)');
```

### Limiting word count

You may limit the number of `words()` displayed in the column:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('description')
    ->words(10);
```

`words()` accepts the same `end` argument. Neither limit applies to Markdown or HTML.

<DynamicSetting language="php" methods="limit() words()" expressions="none" />

The cell sends only the shortened text. If the user may see the full value, show it in a [tooltip](#adding-a-tooltip) and let them [copy it](#allowing-the-text-to-be-copied-to-the-clipboard):

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('description')
    ->words(10)
    ->tooltip(static fn (?string $state): ?string => $state)
    ->copyable()
    ->copyableState(static fn (string $state): string => $state);
```

### Allowing text wrapping

Text columns don't wrap by default. Use `wrap()` to let the text continue on the next line:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('description')
    ->wrap();
```

<DynamicSetting language="php" methods="wrap()" expressions="server" />

#### Limiting text to a specific number of lines

You may clamp wrapped text to a number of lines using `lineClamp()`. Clamping only changes what is visible. The browser still receives and copies the full text:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('description')
    ->wrap()
    ->lineClamp(2);
```

<DynamicSetting language="php" methods="lineClamp()" expressions="none" />

## Adding a prefix or suffix

You may add text before or after the value using `prefix()` and `suffix()`:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('domain')
    ->prefix('https://')
    ->suffix('.com');
```

<DynamicSetting language="php" methods="prefix() suffix()" expressions="none" />

## Adding a tooltip

Use `tooltip()` to show text on hover and keyboard focus:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('status')
    ->tooltip('Updated nightly');
```

<DynamicSetting language="php" methods="tooltip()" expressions="server" />

## Allowing the text to be copied to the clipboard

Use `copyable()` to let the user click the text to copy it to the clipboard. You may customize the confirmation message using `copyMessage()`:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('email')
    ->copyable()
    ->copyMessage('Email address copied');
```

Copying doesn't open the record. By default, it uses the displayed plain text, including the prefix and suffix. `copyableState()` overrides it. Copying needs a secure (HTTPS) connection.

<DynamicSetting language="php" methods="copyable() copyMessage()" expressions="server" />

<DynamicSetting language="php" methods="copyableState()" expressions="none" />
