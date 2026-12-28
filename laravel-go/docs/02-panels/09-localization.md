---
title: Localization
---

## Choosing a language

Filament uses Laravel's current locale. Set `APP_LOCALE=ar` for Arabic, or pass the language to `lang.WithLocale()` in [middleware](overview#protecting-a-panel) for each request, including form submissions and component calls:

```go
import (
    "github.com/filamentphp/filament-laravel-go"
    "go.laravel.com/lang"
    "go.laravel.com/web"
)

filament.NewPanel("admin").
    Middleware(web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
        return next(request.WithContext(lang.WithLocale(request, "ar")))
    }))
```

Filament includes English and Arabic. Laravel checks the request locale, its parent locales and the configured fallback locale.

## Overriding built-in text

To change individual lines, add their keys to your application's `lang/ar.json`. Set `laravel.Options.Translations` to the filesystem containing `ar.json` at its root. The same file supplies server labels and browser controls:

```json
{
    "filament-panels::layout.actions.logout.label": "خروج",
    "filament::components/pagination.actions.next.label": "الصفحة التالية"
}
```

You may read the label with `lang.Get(ctx, "filament-panels::layout.actions.logout.label")`.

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

```go
import (
    "github.com/filamentphp/filament-laravel-go"
    "github.com/filamentphp/filament-laravel-go/forms"
    "go.laravel.com/lang"
)

forms.NewTextInput("name").
    Label(func(ctx *filament.Context) (string, error) {
        return lang.Get(ctx, "Order name"), nil
    })
```

Add `"Order name": "اسم الطلب"` to `lang/ar.json`. This changes the label, not the name stored in the record.

## Using a right-to-left layout

Arabic panels use `dir="rtl"`. To add another right-to-left language, set `"filament-panels::layout.direction": "rtl"` in its language file. The panel updates the document language and direction on navigation.

To set both before the page loads, use `<html lang="{{htmlLang}}" dir="{{if eq (__ "filament-panels::layout.direction") "rtl"}}rtl{{else}}ltr{{end}}">` in your root view.
