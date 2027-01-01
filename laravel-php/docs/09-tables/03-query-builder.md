---
title: Query builder
---

## Introduction

Add `QueryBuilder` to your table's `filters()` to let users combine rules with AND and OR. For example, they can find projects whose name contains “migration” or whose code starts with “MIG”:

```php
use Filament\QueryBuilder\Constraints\TextConstraint;
use Filament\Resources\Filters\QueryBuilder;

QueryBuilder::make()
    ->constraints([
        TextConstraint::make('name'),
        TextConstraint::make('code'),
    ]);
```

Each constraint must target a direct attribute the caller can view without a record on this table or API list. Filament excludes relationship paths such as `owner.name` and JSON paths such as `metadata->code`, except for [number constraints on related records](#comparing-related-records), and rejects rules on unavailable attributes.

Users can add, edit, clone and delete rules and nested groups. **Apply filters** updates the results and shows a summary of the applied rules. Removing the indicator clears the whole query.

## Inferring constraints from attributes

Omit `constraints()` to offer text constraints for readable model attributes with a known string type and no options, number constraints for attributes cast to an integer, float or decimal, date constraints for attributes cast to a date or date and time, including timestamps, and boolean constraints for attributes cast to `boolean`. Number constraints for integers use [`integer()`](#allowing-only-integers), and a table's [count and aggregate columns](#comparing-counts-and-aggregates) also get number constraints. Date constraints for dates and times use [`time()`](#filtering-dates-and-times). For example, cast `name` to `string` on the model:

```php
use Filament\Resources\Filters\QueryBuilder;

QueryBuilder::make();
```

Filament doesn't infer a constraint for the model's key. Use `constraints()` to replace inference, including for columns without a declared type. To use an [attribute](../resources/attributes)'s label and view rules, pass its enum case to `TextConstraint::fromAttribute()`, `BooleanConstraint::fromAttribute()`, `NumberConstraint::fromAttribute()` or `DateConstraint::fromAttribute()`.

## Using text constraints

Users can check whether the text contains, starts with, ends with or equals a value, or choose the opposite of each operator. Filament trims the search text and treats `%` and `_` literally.

Search text can't contain null bytes or produce a pattern longer than 50,000 bytes after escaping and adding wildcards.

Inferred text constraints also offer **Is blank** and **Is filled**. Use `nullable()` to add these operators to an explicit constraint. Blank means `null` or an empty string, so `0` counts as filled:

```php
use Filament\QueryBuilder\Constraints\TextConstraint;

TextConstraint::make('code')
    ->nullable();
```

<DynamicSetting language="php" methods="nullable()" expressions="none" />

## Using boolean constraints

Use `BooleanConstraint` to filter true and false values. Users can check whether the value is true or false:

```php
use Filament\QueryBuilder\Constraints\BooleanConstraint;

BooleanConstraint::make('is_archived');
```

Neither operator matches blank values. Inferred boolean constraints also offer **Is blank** and **Is filled**, and `nullable()` adds them to an explicit constraint. Blank means `null`, so `false` counts as filled.

<DynamicSetting language="php" methods="nullable()" expressions="none" />

## Using number constraints

Use `NumberConstraint` to filter numbers. Users can check whether the number is a minimum, a maximum, between two numbers or equal to a number, or choose the opposite of each operator, such as “is less than” or “is not between”:

```php
use Filament\QueryBuilder\Constraints\NumberConstraint;

NumberConstraint::make('total');
```

“Is minimum”, “is maximum” and “is between” include the numbers the user enters. Filament validates the numbers on the server and compares them with stored values at their full precision. Rules never match blank numbers, in either direction.

Inferred number constraints on attributes also offer **Is blank** and **Is filled**, and `nullable()` adds them to an explicit constraint. Rules on related values, counts and aggregates don't offer them.

<DynamicSetting language="php" methods="nullable()" expressions="none" />

### Allowing only integers

Use `integer()` to accept only whole numbers:

```php
use Filament\QueryBuilder\Constraints\NumberConstraint;

NumberConstraint::make('stock')
    ->integer();
```

<DynamicSetting language="php" methods="integer()" expressions="none" />

### Comparing related records

Target a related attribute that the table shows, such as a `lines.amount` column, to compare related records. Users can choose to compare the sum, average, minimum or maximum of the related values. Without an aggregate, a rule matches when any related record matches:

```php
use Filament\QueryBuilder\Constraints\NumberConstraint;
use Filament\Tables\Columns\TextColumn;

TextColumn::make('lines.amount');

NumberConstraint::make('amount')
    ->attribute('lines.amount')
    ->label('Line amount');
```

Rules only compare related records the caller can read, through relationships the resource allows, and need the caller to view the related attribute. Filament offers only the number operators and custom operators with `baseQuery()` on these constraints. A `baseQuery()` callback receives the model's query, not the related value, so it must add the relationship condition itself.

### Comparing counts and aggregates

A number constraint on a column that [counts](overview#counting-relationships) or [aggregates](overview#aggregating-relationships) related records compares the column's value, such as the number of lines on each order:

```php
use Filament\QueryBuilder\Constraints\NumberConstraint;
use Filament\Tables\Columns\TextColumn;

TextColumn::make('lines_count')
    ->counts('lines');

NumberConstraint::make('lines_count')
    ->integer();
```

## Using date constraints

Use `DateConstraint` to filter dates. Users can check whether the date is after, before or on a date, in a month or in a year, or choose the opposite of each operator:

```php
use Filament\QueryBuilder\Constraints\DateConstraint;

DateConstraint::make('placed_on');
```

“Is after” and “is before” include the chosen date, so “is after 1 March” matches 1 March. Their opposites match the remaining dates. Rules never match blank dates, in either direction. Inferred date constraints also offer **Is blank** and **Is filled**, and `nullable()` adds them to an explicit constraint.

“Is after” and “is before” also accept a rolling window, such as the past month or the next 2 weeks, counted from today.

<DynamicSetting language="php" methods="nullable()" expressions="none" />

### Filtering dates and times

Use `time()` when the attribute stores a date and time. Users can then pick a time for “is after” and “is before”, and windows such as the past hour. “Is after” and “is before” include the chosen second:

```php
use Filament\QueryBuilder\Constraints\DateConstraint;

DateConstraint::make('placed_at')
    ->time();
```

<DynamicSetting language="php" methods="time()" expressions="none" />

### Setting the time zone

Use `timezone()` to filter in another time zone, such as the user's. Users pick times in it, rolling windows count from its current date and time, and days and years start at its midnight. Filament converts each boundary to the application's time zone before comparing it with stored values:

```php
use Filament\QueryBuilder\Constraints\DateConstraint;

DateConstraint::make('placed_at')
    ->time()
    ->timezone('America/New_York');
```

Without one, the constraint uses the application's time zone. A date constraint without `time()` uses the time zone only to find today's date for rolling windows.

“Is month” reads the month from the stored value, in the application's time zone.

<DynamicSetting language="php" methods="timezone()" expressions="none" />

## Limiting the size of the rule tree

By default, Filament allows 50 rules across all groups and 5 levels of groups, counting the outer group as level 1. The server rejects queries that exceed either limit:

```php
use Filament\Resources\Filters\QueryBuilder;

QueryBuilder::make()
    ->maxRules(10)
    ->maxNestingDepth(2);
```

Pass `null` to restore either default.

<DynamicSetting language="php" methods="maxRules() maxNestingDepth()" expressions="none" />

## Grouping constraints

Use a group name as the array key to group constraints in the picker:

```php
use Filament\QueryBuilder\Constraints\TextConstraint;
use Filament\Resources\Filters\QueryBuilder;

QueryBuilder::make()
    ->constraints([
        'Project' => [
            TextConstraint::make('name'),
            TextConstraint::make('code'),
        ],
    ]);
```

## Customizing constraint names and labels

The constraint's name identifies it in submitted rules. Use `attribute()` when it differs from the column, `label()` to change the picker label and `attributeLabel()` to change the label in summaries:

```php
use Filament\QueryBuilder\Constraints\TextConstraint;

TextConstraint::make('title')
    ->attribute('name')
    ->label('Project title')
    ->attributeLabel('Title');
```

Use `attribute(null)` to target the constraint's name again or `attributeLabel(null)` to use its label in summaries.

<DynamicSetting language="php" methods="attribute() attributeLabel()" expressions="none" />

<DynamicSetting language="php" methods="label()" expressions="server" />

## Customizing the constraint icon

Use `icon()` to change the constraint's icon:

```php
use Filament\Heroicon;
use Filament\QueryBuilder\Constraints\TextConstraint;

TextConstraint::make('name')
    ->icon(Heroicon::DocumentText);
```

Use `icon(null)` to remove the icon.

<DynamicSetting language="php" methods="icon()" expressions="none" />

## Overriding the default operators

Use `operators()` to replace the available operators. Use `pushOperators()` to append operators or `unshiftOperators()` to put them first:

```php
use Filament\QueryBuilder\Constraints\TextConstraint;
use Filament\QueryBuilder\Constraints\TextConstraint\Operators\EqualsOperator;
use Filament\QueryBuilder\Constraints\TextConstraint\Operators\StartsWithOperator;

TextConstraint::make('code')
    ->operators([
        EqualsOperator::class,
        StartsWithOperator::make()->label(static fn (bool $isInverse): string => $isInverse ? 'Does not begin with' : 'Begins with'),
    ]);
```

Use `hidden()` or `visible()` on an operator to control whether users can select it or submit it. An operator and its inverse share the same visibility and settings form.

## Creating custom constraints and operators

Use `operators()` on a `Constraint` to define its operators. Use `form()` to collect settings with [filter fields](filters#using-a-custom-filter-form), `query()` to apply the rule and `summary()` to describe it in the indicator:

```php
use Filament\Forms\Components\TextInput;
use Filament\QueryBuilder\Constraints\Constraint;
use Filament\QueryBuilder\Constraints\Operators\Operator;
use Illuminate\Database\Eloquent\Builder;

Constraint::make('code')
    ->operators([
        Operator::make('matches')
            ->label(static fn (bool $isInverse): string => $isInverse ? 'Does not match' : 'Matches')
            ->form([
                TextInput::make('value')
                    ->required()
                    ->trim(),
            ])
            ->query(static fn (Builder $query, string $column, array $settings, bool $isInverse) => $query
                ->where($column, $isInverse ? '!=' : '=', $settings['value']))
            ->summary(static fn (array $settings, bool $isInverse): string => $isInverse
                ? 'Code does not match ' . $settings['value']
                : 'Code matches ' . $settings['value']),
    ]);
```

The form and visibility callbacks may request `$constraint` and `$operator`. The query and summary callbacks also receive `$isInverse` and the validated `$settings`. In the query, `$column` is the qualified column name.

Use `form(null)` to remove the fields or `summary(null)` to restore the default indicator. To reuse an operator in a class, extend `Operator` and override `getFormSchema()` and `apply()`.

<DynamicSetting language="php" methods="form() summary()" expressions="none" />

An operator's `baseQuery()` replaces its `query()` for that rule.

Use `query(null)` or `baseQuery(null)` to remove the respective callback.

When adding `IsFilledOperator` to a custom constraint for a numeric attribute, use `IsFilledOperator::make()->castToString()` so MySQL and MariaDB don't treat zero as an empty string.

## Passing rules to the API

Declare the attributes on your resource and add the filter to the [list](../resources/overview#filtering-and-sorting-a-list) you expose through the API:

```php
use App\Models\Project;
use Filament\QueryBuilder\Constraints\TextConstraint;
use Filament\Resources\Attribute;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->attributes([Attribute::make('name'), Attribute::make('code')])
    ->list(RecordList::make()
        ->filters([
            QueryBuilder::make()
                ->constraints([
                    TextConstraint::make('name'),
                    TextConstraint::make('code'),
                ]),
        ]))
    ->api();
```

Send the following JSON as the URL-encoded value of `filter[queryBuilder]`. Each group needs a `boolean` of `and` or `or` and a non-empty `rules` array:

```json
{
    "boolean": "or",
    "rules": [
        { "constraint": "name", "operator": "contains", "settings": { "text": "migration" } },
        { "constraint": "code", "operator": "startsWith", "settings": { "text": "MIG" } }
    ]
}
```

The text operators are `contains`, `startsWith`, `endsWith` and `equals`. Append `.inverse` to negate an operator. `isFilled` and `isFilled.inverse` (blank) take no settings.

The boolean operators are `isTrue` and `isTrue.inverse` (false). They take no settings.

The number operators are `isMin`, `isMax` and `equals`, which take a `number`, and `isBetween`, which takes `from` and `to`. Send numbers as JSON numbers. On tables, rules on related records also take an `aggregate` of `sum`, `avg`, `max` or `min`.

The date operators take these settings:

| Operator | Settings |
| --- | --- |
| `isAfter`, `isBefore` | `date`, or `mode` set to `relative` with a `preset` such as `past_month` |
| `isDate` | `date` |
| `isMonth` | `month`, from `"1"` to `"12"` |
| `isYear` | `year`, from 1 to 9999 |

Send a `date` as `YYYY-MM-DD`, or as `YYYY-MM-DDTHH:MM:SS` in the constraint's time zone when it uses `time()`. A `custom` preset also takes a `tense` of `past` or `future`, a `relative_value` and a `relative_unit` of `day`, `week`, `month`, `quarter` or `year`, or with `time()` also `second`, `minute` or `hour`. Rolling windows must stay between the years 1 and 9999.

For example, find orders placed in the past 30 days:

```json
{
    "boolean": "and",
    "rules": [
        {
            "constraint": "placed_at",
            "operator": "isAfter",
            "settings": { "mode": "relative", "preset": "custom", "tense": "past", "relative_value": 30, "relative_unit": "day" }
        }
    ]
}
```

Use `QueryBuilder::make('search')` to change the parameter to `filter[search]`. The OpenAPI parameter lists the available operators by constraint in `x-constraints`.

## Filtering other data sources

For [your own records](overview#supplying-your-own-records), define constraints explicitly and apply `$filters['queryBuilder']` in `records()`. Filament passes the same groups with validated settings and adds the resolved `attribute` to each rule. It doesn't run the operators' database callbacks.

Boolean rules also receive the `value` to match: `true` for `isTrue` and `false` for `isTrue.inverse`. Neither matches `null`.

Number rules receive their validated numbers as decimal text, such as `"19.99"`, or as integers for [`integer()`](#allowing-only-integers) constraints. Related records and aggregates are only available on model tables.

Date rules also receive the dates to compare, already resolved from rolling windows and time zones. `isMonth` rules receive the `month` number. Other date rules receive a `range` with an inclusive `from` and an exclusive `until`, either of which may be `null`. Dates are `YYYY-MM-DD`, or ISO 8601 times in the application's time zone with `time()`. An inverse rule matches values outside the range:

```php
$rule = [
    'constraint' => 'placed_at',
    'attribute' => 'placed_at',
    'operator' => 'isDate',
    'settings' => ['date' => '2026-03-01'],
    'range' => ['from' => '2026-02-28T22:00:00+00:00', 'until' => '2026-03-01T22:00:00+00:00'],
];
```
