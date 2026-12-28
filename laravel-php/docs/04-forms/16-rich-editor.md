---
title: Rich editor
---

## Introduction

The rich editor lets users format text, add headings, create lists and insert links. It submits HTML by default and `null` when empty:

```php
use Filament\Forms\Components\RichEditor;

RichEditor::make('body')
    ->placeholder('Write your post…');
```

<DynamicSetting language="php" methods="placeholder()" expressions="browser" />

You may fill the editor with HTML or a TipTap document. The browser sends only `null` or an object with a single `document` key containing the document as a JSON string. Filament rejects raw HTML in browser requests.

Two rich editors with different keys may [share a state path](../schemas/overview#sharing-a-state-path-between-fields). Give plain and rich text fields separate paths, even when a live field switches between them.

Filament rejects plain text sent to an editor before update hooks run. If the hook itself switches the field type, it can set a TipTap document at the same time.

Before importing external HTML, limit its size and check that the editor supports its formatting. Deep nesting or unclosed formatting tags can exhaust memory or leave the field empty. Saving removes unsupported nodes and content nested more than 100 levels deep.

When reading the field before submission, pass its raw state to `RichContentRenderer::make($get('body'))`. Use `toArray()` to read the document or `toText()` to read the text.

## Using the toolbar with a keyboard

Use Ctrl+B or Command+B to toggle bold. Press Alt+F10 to focus the toolbar, use the arrow keys to move between tools and press Escape to return to the editor. Tab and Shift+Tab move past the toolbar in one step.

## Storing content as JSON

Use `json()` to submit a [TipTap](https://tiptap.dev) document instead of HTML. When saving it to an Eloquent model, add an `array` cast to the attribute.

```php
use Filament\Forms\Components\RichEditor;

RichEditor::make('body')
    ->json();
```

<DynamicSetting language="php" methods="json()" expressions="server" />

## Rendering rich content

Treat stored HTML and JSON as untrusted. `RichContentRenderer` keeps supported formatting, removes unsafe links and escapes text before rendering HTML:

```php
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Filament\Infolists\Components\TextEntry;

$renderer = RichContentRenderer::make('<h2>Studio hours</h2><p>Open <strong>Saturday</strong>.</p>');

TextEntry::make('body')
    ->state($renderer->toHtml())
    ->html()
    ->prose();
```

Use [TextEntry](../infolists/text-entry#rendering-html) for headings, paragraphs and lists. For inline formatting with a plain text fallback, use [Text](../schemas/primes) with `Text::make($renderer)`.

Both components keep only relative and HTTP(S) links and open them in the same tab. In a Blade view, `{{ $renderer }}` preserves the renderer's allowed links and new-tab settings.

Use `toHtml()` for an HTML string, `toText()` for plain text or `toArray()` for the document. Use `content()` to replace the HTML or document, or `content(null)` to clear it without changing the renderer's settings.

## Sharing the content settings

Use `RichContent` to give the editor and renderer the same settings. `linkProtocols()` restricts links to a subset of `http`, `https`, `mailto` and `tel`. Relative links are always allowed.

```php
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContent;

$content = RichContent::make()
    ->json()
    ->linkProtocols(['https', 'mailto']);

RichEditor::make('body')
    ->richContent($content);

$body = '<p>Read the <a href="/schedule">schedule</a>.</p>';
$html = $content->getRenderer($body)->toHtml();
```

Use `json(false)` on a field to submit HTML instead, or `json(null)` to inherit the shared setting again. Use `richContent(null)` to remove the shared settings.

You can also set `linkProtocols()` on the field or renderer. Use `linkProtocols(null)` to inherit the shared protocols again. Only the field accepts a callback:

<DynamicSetting language="php" methods="linkProtocols()" expressions="none" />

## Validating the content

`required()` rejects empty paragraphs. `minLength()`, `maxLength()` and `length()` count the text, including line breaks, without counting formatting or the markup used to encode characters.

```php
use Filament\Forms\Components\RichEditor;

RichEditor::make('body')
    ->required()
    ->minLength(10)
    ->maxLength(5000);
```

<DynamicSetting language="php" methods="minLength() maxLength() length()" expressions="server" />

## Customizing the loading placeholder

Use `loadingPlaceholder()` to change the message shown while the editor loads, or `loadingPlaceholder(null)` to restore the default:

```php
use Filament\Forms\Components\RichEditor;

RichEditor::make('body')
    ->loadingPlaceholder('Loading the post editor…');
```

<DynamicSetting language="php" methods="loadingPlaceholder()" expressions="browser" />

## Generating content for tests

Use the renderer to turn sample HTML into a valid document for a JSON attribute:

```php
use Filament\Forms\Components\RichEditor\RichContentRenderer;

$body = RichContentRenderer::make(
    '<h2>Studio hours</h2><p>We open at <strong>8 am</strong> on weekdays.</p><ul><li>Saturday: 10 am</li><li>Sunday: closed</li></ul>',
)->toArray();
```
