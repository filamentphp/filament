---
title: Localization
---

## Choosing a language

Filament uses Laravel's current locale. Set `APP_LOCALE=ar` for Arabic, or call `app()->setLocale('ar')` in [middleware](overview#protecting-a-panel) for each request, including form submissions and component calls.

Filament includes English and Arabic. Laravel supplies its own validation messages from `lang/{locale}/validation.php`.

## Overriding built-in text

To change a single line, create `lang/vendor/filament-panels/ar/layout.php` with just the keys you need:

```php
return [
    'actions' => [
        'logout' => ['label' => 'خروج'],
    ],
];
```

You may read the label with `__('filament-panels::layout.actions.logout.label')`. To publish the complete language files for a namespace, run:

```bash
php artisan vendor:publish --tag=filament-panels-translations
```

Use `filament-forms-translations` for forms, `filament-tables-translations` for tables and `filament-translations` for shared controls. For example, `filament::components/pagination.actions.next.label` comes from `lang/vendor/filament/ar/components/pagination.php`, even though the browser renders the button.

## Choosing a plural form in the browser

Use Laravel's `trans_choice()` syntax for counts that change in the browser. For example, set `modal.unread_count` in `lang/vendor/filament-notifications/en/database.php` to `'{1} One unread notification|[2,*] :count unread notifications'`.

## Translating your own labels

Read your application's translations in a callback so the label uses the current request's language:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('name')
    ->label(static fn (): string => __('orders.name'));
```

This changes the label, not the name stored in the record.

## Using a right-to-left layout

Arabic panels use `dir="rtl"`. To add another right-to-left language, set `'direction' => 'rtl'` in its `filament-panels` `layout.php` file. The panel updates the document language and direction on navigation.

To set both before the page loads, update the opening tag in your root view:

```blade
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ __('filament-panels::layout.direction') === 'rtl' ? 'rtl' : 'ltr' }}">
```
