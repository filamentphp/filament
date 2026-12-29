---
title: Localization
---

## Choosing a language

Filament uses Laravel's current locale. Set `APP_LOCALE=ar` for Arabic, or call `laravel::lang::set_locale("ar")` in [middleware](overview#protecting-a-panel) for each request, including form submissions and component calls.

Filament includes English and Arabic. Laravel checks the request locale, its parent locales and the configured fallback locale.

## Overriding built-in text

To change individual lines, add their keys to your application's `lang/ar.json`. The same file supplies server labels and browser controls:

```json
{
    "filament-panels::layout.actions.logout.label": "خروج",
    "filament::components/pagination.actions.next.label": "الصفحة التالية"
}
```

You may read the label with `lang::get!("filament-panels::layout.actions.logout.label")`.

Laravel translates validation rules by their English message. For example, add `"The :attribute field is required.": "حقل :attribute مطلوب."` to `lang/ar.json`.

## Choosing a plural form in the browser

For counts that change in the browser, supply one string with the forms separated by `|`. For example, in `lang/en.json`:

```json
{
    "filament-notifications::database.modal.unread_count": "{1} One unread notification|[2,*] :count unread notifications"
}
```

If a line matches the fallback translation exactly, Filament uses the fallback language's plural rules. Use explicit counts and ranges as shown above when the languages have different rules.

## Translating your own labels

Read your application's translations in a callback so the label uses the current request's language:

```rust
use filament::{Context, forms::TextInput};
use laravel::lang;

TextInput::new("name")
    .label(|_: Context| async { Ok(lang::get!("Order name")) })
```

Add `"Order name": "اسم الطلب"` to `lang/ar.json`. This changes the label, not the name stored in the record.

## Using a right-to-left layout

Arabic panels use `dir="rtl"`. To add another right-to-left language, set `"filament-panels::layout.direction": "rtl"` in its language file. The panel updates the document language and direction on navigation.

To set both before the page loads, update the opening tag in your root view:

```html
<html lang="{{ page.props.localization.locale|default('en')|replace('_', '-') }}" dir="{{ page.props.localization.direction|default('ltr') }}">
```
