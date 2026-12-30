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

## Storing content as JSON

Use `json()` to submit a [TipTap](https://tiptap.dev) document instead of HTML. When saving it to an Eloquent model, add an `array` cast to the attribute.

```php
use Filament\Forms\Components\RichEditor;

RichEditor::make('body')
    ->json();
```

<DynamicSetting language="php" methods="json()" expressions="server" />

## Filling the editor

You may fill the editor with HTML or a [TipTap](https://tiptap.dev) document. Limit the size of imported HTML and check that the editor supports its formatting: deep nesting or unclosed formatting tags can exhaust memory or leave the field empty.

Saving removes unsupported nodes and content nested more than 100 levels deep.

Two rich editors with different keys may [share a state path](../schemas/overview#sharing-a-state-path-between-fields). Give plain and rich text fields separate paths, even when a live field switches between them.

## Customizing the toolbar buttons

Use `toolbarButtons()` to choose the buttons and their order. Each nested array groups related buttons. These are the defaults:

```php
use Filament\Forms\Components\RichEditor;

RichEditor::make('body')
    ->toolbarButtons([
        ['bold', 'italic', 'underline', 'strike', 'subscript', 'superscript', 'link'],
        ['h2', 'h3'],
        ['alignStart', 'alignCenter', 'alignEnd'],
        ['blockquote', 'codeBlock', 'bulletList', 'orderedList'],
        ['table'],
        ['undo', 'redo'],
    ]);
```

You may also use `paragraph`, `h1`, `h4`, `h5`, `h6`, `alignJustify`, `code`, `highlight`, `small`, `lead`, `textColor`, `horizontalRule`, `details`, `grid` and `clearFormatting`.

An [image policy](#attaching-images) adds `attachFiles` next to `table` on the default toolbar. Users can edit existing images. To allow new uploads and replacements, configure `saveUploadedFileAttachmentUsing()` too.

Grids support up to 12 columns; tables support up to 100 columns and 10,000 cells after expanding row and column spans. Importing a larger grid or table keeps its text as a plain paragraph instead of preserving the layout.

To change only a few buttons, use `enableToolbarButtons()` and `disableToolbarButtons()`. Filament applies these changes in order, after resolving the toolbar and any plugin changes:

```php
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Get;

RichEditor::make('body')
    ->toolbarButtons(static fn (Get $get): array => $get('is_summary') ? ['bold', 'italic'] : ['bold', 'italic', 'table'])
    ->disableToolbarButtons(['italic'])
    ->enableToolbarButtons(['link']);
```

`disableAllToolbarButtons()` clears the toolbar. Calling `toolbarButtons(null)` restores the default layout and clears earlier changes. Hiding a formatting button doesn't restrict pasted formatting or keyboard shortcuts.

<DynamicSetting language="php" methods="toolbarButtons() enableToolbarButtons() disableToolbarButtons() disableAllToolbarButtons()" expressions="none" />

### Using the toolbar with a keyboard

Use Ctrl+B or Command+B to toggle bold. Press Alt+F10 to cycle through the available toolbars, use the arrow keys to move between tools and press Escape to return to the editor.

Opening a dialog preserves the selection or cursor position. When the dialog closes, focus returns to the button or dropdown that opened it on the main toolbar, or to the editor for a floating toolbar.

### Customizing floating toolbars

Use `floatingToolbars()` to pair node names with buttons in keyboard navigation order. By default, only grids and tables have floating toolbars. This example adds a toolbar for selected paragraph text:

```php
use Filament\Forms\Components\RichEditor;

RichEditor::make('body')
    ->floatingToolbars([
        'paragraph' => ['bold', 'italic', 'link'],
        'grid' => ['gridAddColumnBefore', 'gridAddColumnAfter', 'gridDeleteColumn', 'gridDelete'],
        'table' => [
            'tableAddColumnBefore', 'tableAddColumnAfter', 'tableDeleteColumn',
            'tableAddRowBefore', 'tableAddRowAfter', 'tableDeleteRow',
            'tableMergeCells', 'tableSplitCell', 'tableToggleHeaderRow', 'tableToggleHeaderCell', 'tableDelete',
        ],
    ]);
```

Pass `[]` to remove floating toolbars or `null` to restore the defaults.

<DynamicSetting language="php" methods="floatingToolbars()" expressions="none" />

### Grouping toolbar buttons into dropdowns

Use `ToolbarButtonGroup` to put several buttons in a dropdown. Use `icon()` to give the dropdown a fixed icon instead of the active tool's icon:

```php
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\ToolbarButtonGroup;

RichEditor::make('body')
    ->toolbarButtons([
        ToolbarButtonGroup::make('Style', ['paragraph', 'h2', 'h3']),
        ['bold', 'italic', 'link'],
    ]);
```

<DynamicSetting language="php" methods="buttons()" expressions="none" />
<DynamicSetting language="php" methods="icon()" expressions="server" />

### Using textual dropdown toolbar buttons

Use `textualButtons()` on a `ToolbarButtonGroup` to show text labels beside the icons in its dropdown:

```php
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\ToolbarButtonGroup;

RichEditor::make('body')
    ->toolbarButtons([
        ToolbarButtonGroup::make('Style', ['paragraph', 'h2', 'h3'])
            ->textualButtons(),
        ['bold', 'italic', 'link'],
    ]);
```

<DynamicSetting language="php" methods="textualButtons()" expressions="none" />

## Setting the height

The editor starts at `10rem` and grows with the content. Set a maximum height to scroll longer content inside the editor:

```php
use Filament\Forms\Components\RichEditor;

RichEditor::make('body')
    ->minHeight('12rem')
    ->maxHeight('28rem');
```

<DynamicSetting language="php" methods="minHeight() maxHeight()" expressions="browser" />

## Keeping the toolbar visible

Use `stickyToolbar()` to keep the toolbar visible while scrolling the page:

```php
use Filament\Forms\Components\RichEditor;

RichEditor::make('body')
    ->stickyToolbar();
```

<DynamicSetting language="php" methods="stickyToolbar()" expressions="browser" />

## Customizing text colors

Enable `textColor` to offer the default palette. Use `textColors()` to replace it. A `TextColor` can have a separate dark mode color. Add `customTextColors()` to let users enter a hex color:

```php
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\RichEditor\TextColor;
use Filament\Infolists\Components\TextEntry;

$content = RichContent::make()
    ->textColors([
        'brand' => TextColor::make('Brand', '#123456', darkColor: '#abcdef'),
        '#0369a1' => 'Ocean',
    ])
    ->customTextColors();

RichEditor::make('body')
    ->richContent($content)
    ->enableToolbarButtons(['textColor']);

TextEntry::make('body')
    ->richContent($content);
```

Set `textColors()` on an individual field or renderer to override the shared palette. Pass `null` to inherit it again. Only the field accepts callbacks:

<DynamicSetting language="php" methods="textColors()" expressions="none" />
<DynamicSetting language="php" methods="customTextColors()" expressions="server" />

## Attaching images

Use an [upload policy](upload-policies) on `RichContent` to share file access between the editor and the saved post. The editor stores an image ID, alternative text and an optional width. It ignores image URLs in the document.

This example uses a private `local` disk with [temporary URLs](https://laravel.com/docs/filesystem#temporary-urls) enabled and an `attachments` table with an auto-incrementing integer ID, `user_id` and `path`:

```php
use Filament\Context;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Infolists\Components\TextEntry;
use Filament\Upload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

$policy = Upload::make('post-images')
    ->disk('local')
    ->directory('post-images')
    ->acceptedFileTypes(['image/jpeg', 'image/png'])
    ->maxSize(2048)
    ->resolveExistingUsing(static function (Request $request, string $reference): ?string {
        if (! preg_match('/\A[1-9][0-9]{0,17}\z/', $reference)) {
            return null;
        }

        return DB::table('attachments')
            ->where('id', $reference)
            ->where('user_id', $request->user()?->getAuthIdentifier())
            ->value('path');
    })
    ->previewUrlUsing(static fn (string $file): string => URL::temporarySignedRoute('storage.local', now()->addMinutes(5), ['path' => $file], absolute: false));

$content = RichContent::make()
    ->upload($policy);

RichEditor::make('body')
    ->richContent($content)
    ->saveUploadedFileAttachmentUsing(static fn (Context $context, string $reference): string => (string) DB::table('attachments')->insertGetId([
        'user_id' => $context->request->user()?->getAuthIdentifier(),
        'path' => $context->upload()->store($reference),
    ]))
    ->resizableImages();

TextEntry::make('body')
    ->richContent($content);
```

`resolveExistingUsing()` must authorize each ID, including IDs already in a saved document. Return `null` to deny access. Filament checks the file before showing it and rejects a submission that references an inaccessible file.

`TextEntry` supplies the current context. When rendering elsewhere, use `$content->getRenderer($body)->toHtml($context)`. Without a context, access or a preview URL, the renderer shows the escaped alternative text.

### Displaying public images

Use `disk('public')` and `visibility('public')` on the policy. In `previewUrlUsing()`, request both `string $reference` and `string $file`. Return a private temporary URL when `str_starts_with($reference, 'tmp:')` and a public URL for permanent files.

The example only lets the uploader resolve an ID. For other readers, check that the image belongs to a post they can read. For guests, use `scopeUsing()` on a separate display policy that isn't bound to an upload field.

### Validating uploaded images

The policy accepts JPEG and PNG files up to 12,288 KB by default. The example lowers the limit to 2,048 KB. You can also allow AVIF, BMP, GIF, ICO and WebP, but not SVG or non-image files.

Filament reads each distinct saved image to check these rules when displaying or submitting it. On a remote disk such as S3, each check downloads the file.

### Uploading and resizing images

Users can choose, paste or drop images. Select an image to replace it or edit its alternative text. Press **F2** on a selected image to open **Edit image**, even without a toolbar button.

`resizableImages()` lets users drag a corner or enter a width from 1 to 10,000 pixels in **Edit image**. Clear the width to restore the original size. Filament preserves the aspect ratio and doesn't change the original file.

Use `fileAttachments(false)` to prevent new uploads and remove `attachFiles` from the default toolbar, or `fileAttachments(null)` to follow the toolbar again. On a custom toolbar, include `attachFiles` or use `fileAttachments(true)` to allow pasting and dropping without a button.

Modals and slide-overs let users edit existing images but don't accept new uploads. Call `saveUploadedFileAttachmentUsing(null)` to disable uploads and the replacement picker on a page too.

Users can still submit other attachment IDs that your resolver allows. To prevent substitutions, compare the submitted IDs with those in the saved document.

Use `upload(null)` on the editor to restore the shared policy. On `RichContent`, it removes the policy.

Use `uploadingFileMessage('Uploading photo…')` to change the progress message. Pass `null` to restore the default.

<DynamicSetting language="php" methods="fileAttachments()" expressions="none" />
<DynamicSetting language="php" methods="resizableImages() uploadingFileMessage()" expressions="server" />

### Cleaning up attachments

Filament calls `saveUploadedFileAttachmentUsing()` once per distinct new image in the field after validation succeeds. Return a permanent ID without the reserved `tmp:` or `stage:` prefix. Existing IDs stay unchanged.

If validation fails, users can retry with the same temporary upload until it expires. [Schedule cleanup](upload-policies#cleaning-up-files) for expired uploads, including abandoned edits. Your application must remove unused permanent files and attachment records if a later save fails or an image is removed from its last post.

## Reading the field before submission

Pass the field's raw state to `RichContentRenderer::make($get('body'))`. Use `toArray()` to read the document or `toText()` to read the text.

For custom frontend fields, see [Reusing the rich editor](../../../ui/docs/04-custom-fields.md#reusing-the-rich-editor) for the field's value format.

## Rendering rich content

Treat stored HTML and JSON as untrusted. `RichContentRenderer` keeps supported formatting, removes unsafe links and escapes text before rendering HTML:

```php
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Infolists\Components\TextEntry;

$content = RichContent::make();
$body = '<h2>Studio hours</h2><p>Open <strong>Saturday</strong>.</p>';
$renderer = $content->getRenderer($body);

TextEntry::make('body')
    ->state($body)
    ->richContent($content);
```

Use [TextEntry](../infolists/text-entry#rendering-html) with `richContent()` for whole documents, including colors, alignment, grids and tables. For inline formatting with a plain text fallback, use [Text](../schemas/primes) with `Text::make($renderer)`.

Both components support relative, HTTP(S), `mailto:` and `tel:` links allowed by the renderer. `richContent()` preserves new-tab links. In a Blade view, `{{ $renderer }}` preserves the renderer's allowed links and new-tab settings.

Use `toHtml()` for an HTML string, `toText()` for plain text or `toArray()` for the document. Use `content()` to replace the HTML or document, or `content(null)` to clear it without changing the renderer's settings.

### Modifying nodes when rendering HTML

Use `processNodesUsing()` to change nodes for HTML output only. For example, you can lower headings by one level without changing the stored document, `toArray()` or `toText()`:

```php
use Filament\Forms\Components\RichEditor\RichContentRenderer;

$html = RichContentRenderer::make('<h2>Studio hours</h2>')
    ->processNodesUsing(static function (object $node): void {
        if ($node->type === 'heading') {
            $node->attrs->level = min(6, $node->attrs->level + 1);
        }
    })
    ->toHtml();
```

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

## Using custom blocks

Register a `RichContentCustomBlock` class on the shared content settings. Give the block a stable ID. Filament stores the ID and configuration, so changing the preview or the rendered HTML doesn't require updating existing documents.

```php
use Filament\Actions\Action;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\RichEditor\RichContentCustomBlock;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;

class HeroBlock extends RichContentCustomBlock
{
    public static function getId(): string
    {
        return 'hero';
    }

    public static function getIcon(): string
    {
        return 'heroicon-o-photo';
    }

    public static function configureEditorAction(Action $action): Action
    {
        return $action->schema([
            TextInput::make('heading')
                ->required()
                ->maxLength(120),
        ]);
    }

    public static function toPreviewHtml(array $config): string
    {
        return static::toHtml($config, []);
    }

    public static function toHtml(array $config, array $data): string
    {
        $heading = is_string($config['heading'] ?? null) ? $config['heading'] : 'Welcome';

        return '<section class="hero"><h2>' . e($heading) . '</h2>' . e($data['siteName'] ?? '') . '</section>';
    }
}

$content = RichContent::make()
    ->customBlocks([
        'Layout' => [
            HeroBlock::class => static fn (): array => ['siteName' => config('app.name')],
        ],
    ]);

RichEditor::make('body')
    ->richContent($content);

TextEntry::make('body')
    ->richContent($content);

$body = ['type' => 'doc', 'content' => [
    ['type' => 'customBlock', 'attrs' => ['id' => 'hero', 'config' => ['heading' => 'Summer workshops']]],
]];

$html = $content->getRenderer($body)->toHtml();
```

> [!CAUTION]
> Filament treats HTML returned by your registered block as application HTML. Treat `$config` as untrusted even after saving. Check types, escape text with `e()` or Blade's `{{ }}`, validate URLs and authorize any record lookups in both methods.

Use the class as an array key to pass additional data to `toHtml()`. The editor doesn't receive this data. A closure supplies it when the renderer encounters the block. If you don't need extra data, use `customBlocks([HeroBlock::class])`.

On the field or renderer, `customBlocks([])` disables the shared blocks and `customBlocks(null)` restores them. Blocks without a registered class produce no HTML.

If the field no longer registers a block or the user can't run its action, they can keep, move or remove existing copies. The form rejects new copies and changes to their settings. Use the `custom_block` key in [`validationMessages()`](validation#validation-messages) to change the error message.

In an action dialog, Filament checks existing blocks and mentions against the record, the server fill or a fixed default in a fixed schema. Load authorized content in a `fillForm()` callback instead of the field's `fillUsing()` callback.

Filament trusts the values your `fillForm()` callback returns. Don't return browser input. Use [a state expression](../actions/overview#collecting-input-before-running-an-action) to copy a draft value or [`fillFormFromArgument()`](../actions/overview#filling-a-form-from-an-argument) for opening arguments.

Form validation doesn't cover imports or direct API writes. Apply the same restrictions there.

Store large integer IDs in block settings as strings. JavaScript can round integers above `9007199254740991` when the user edits the document.

Only the field accepts a callback for the list of blocks:

<DynamicSetting language="php" methods="customBlocks()" expressions="none" />

### Configuring the block form and preview

When a user selects or drags a block into the editor, Filament opens the [action form](../actions/overview#filling-a-form-from-an-argument) defined in `configureEditorAction()`. Users can edit the block even if its saved settings are empty.

For a block without settings, return `$action->requiresConfirmation()` to ask before inserting it, or omit `configureEditorAction()` to insert it immediately. Neither option shows an edit button. [Embedded actions](custom-fields#providing-default-modals) can't use `validateParentForm()`.

Override `getLabel()` to change the name derived from the ID, or `getPreviewLabel(array $config)` to give each instance its own label. `getIcon()` accepts a [registered icon name](../../../ui/docs/10-icons.md) or a string-backed enum.

Without `toPreviewHtml()`, the editor shows the label alone. Return `true` from `shouldApplyProseStylingToPreview(array $config)` to use the editor's typography inside the preview.

Previews keep the CSS classes on [supported elements](../../../ui/docs/03-custom-components.md#rendering-formatted-content), but show links and expandable sections as non-interactive content.

### Customizing the blocks panel

The **Blocks** button opens a list. If you set your own toolbar buttons, include `customBlocks`. Use group names as keys in `customBlocks()` as shown above. Ungrouped blocks appear first.

After registering your blocks, you can customize how the editor shows them:

```php
use Filament\Forms\Components\RichEditor;

RichEditor::make('body')
    ->activePanel('customBlocks')
    ->searchableCustomBlocks()
    ->customBlocksGrid()
    ->stickyPanels()
    ->minimalCustomBlockControls();
```

`activePanel('customBlocks')` opens the panel on load. `searchableCustomBlocks()` matches block and group labels. `customBlocksGrid()` replaces the list with a grid, and `stickyPanels()` keeps the panel in view as you scroll.

`minimalCustomBlockControls()` hides the visible header on blocks with previews. Pass `false` to turn off any of these switches or `activePanel(null)` to start with the panel closed.

<DynamicSetting language="php" methods="activePanel() searchableCustomBlocks() customBlocksGrid() stickyPanels() minimalCustomBlockControls()" expressions="browser" />

## Using merge tags

Use `mergeTags()` to offer placeholders. Users can type `{{` to search by name or label, or open **Merge tags** and click or drag a tag into the document.

```php
use Filament\Forms\Components\RichEditor;

RichEditor::make('body')
    ->mergeTags(['name' => 'Customer name', 'today' => 'Today'])
    ->activePanel('mergeTags')
    ->noMergeTagSearchResultsMessage('No matching placeholders.');
```

Pass a list like `['name', 'today']` to use each name as its label. If you customize the toolbar, include `mergeTags` to keep the panel button.

<DynamicSetting language="php" methods="mergeTags()" expressions="none" />
<DynamicSetting language="php" methods="noMergeTagSearchResultsMessage()" expressions="browser" />

### Rendering content with merge tags

Set the replacement values on `RichContent` and use `mergeTagLabels()` for the names users see in the editor. The field saves the tag ID. The renderer evaluates a closure only if the document uses its tag.

```php
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContent;

$content = RichContent::make()
    ->mergeTags([
        'name' => 'Ada Brooks',
        'today' => static fn (): string => now()->toFormattedDateString(),
    ])
    ->mergeTagLabels(['name' => 'Customer name', 'today' => 'Today']);

RichEditor::make('body')
    ->richContent($content);

$html = $content->getRenderer('<p>Hello <span data-type="mergeTag" data-id="name"></span></p>')
    ->toHtml();
```

Only register values the reader may see. A stored document can reference any tag by ID, even if you hide it from the picker. Filament escapes text. Return an `Htmlable` such as a Blade view for application HTML, and escape user input in the view.

You may override the replacements with `mergeTags()` on the renderer. `toArray()` includes the replacements, so save the submitted field value instead. An unknown tag renders as empty text.

## Using mentions

Register a `MentionProvider` for each unique trigger. Merge tags reserve `{{` when enabled. `items()` sends the options to the browser so users can filter them as they type:

```php
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\MentionProvider;
use Filament\Forms\Components\RichEditor\RichContent;

$content = RichContent::make()
    ->mentions([
        MentionProvider::make('@')
            ->items([1 => 'Ada Brooks', 2 => 'Lin Chen'])
            ->extraAttributes(['class' => 'author']),
        MentionProvider::make('#')
            ->items(['news' => 'News', 'events' => 'Events']),
    ]);

RichEditor::make('body')
    ->richContent($content);
```

Use `mentions()` on the editor or renderer to replace the shared providers. For both `mentions()` and `mergeTags()`, pass `[]` to disable the shared setting or `null` to inherit it again.

<DynamicSetting language="php" methods="mentions()" expressions="none" />

### Searching mentions from the database

For larger lists, return an ID-to-label array from `getSearchResultsUsing()` and `getLabelsUsing()`. Restrict **both queries** to records the current user may see. For example, to search the signed-in user's contacts:

```php
use Filament\Forms\Components\RichEditor\MentionProvider;
use Illuminate\Support\Facades\DB;

$contacts = static fn () => DB::table('contacts')
    ->where('user_id', request()->user()->getKey());

$people = MentionProvider::make('@')
    ->getSearchResultsUsing(static fn (string $search): array => $contacts()
        ->whereLike('name', "%{$search}%")
        ->orderBy('name')
        ->limit(10)
        ->pluck('name', 'id')
        ->all())
    ->getLabelsUsing(static fn (array $ids): array => $contacts()
        ->whereIn('id', array_filter($ids, static fn (string $id): bool => filter_var($id, FILTER_VALIDATE_INT) !== false))
        ->pluck('name', 'id')
        ->all())
    ->url(static fn (string $id, string $label): string => route('contacts.show', $id));
```

Register `$people` with `mentions([$people])`. Filament requests up to 100 distinct IDs at a time per trigger. You may customize the messages with `searchPrompt()`, `searchingMessage()`, `noItemsMessage()` and `noSearchResultsMessage()`.

### Rendering content with mentions

Use the same `RichContent` when [displaying the document](#rendering-rich-content). Filament stores the trigger and ID, looks up the current label and calls `url()` only for a resolved mention. The same [link protocols](#sharing-the-content-settings) apply.

If a mention is no longer available, Filament shows the trigger and ID without a link. Users can keep, move or remove that mention, but they can't add another copy.

## Validating the content

`required()` rejects a document containing only empty paragraphs. Images, tables, grids, details, horizontal rules, custom blocks, merge tags, mentions and plugin nodes count as content even without text.

`minLength()`, `maxLength()` and `length()` count the text, including image alternative text, line breaks and mention triggers and IDs. They exclude formatting and merge tag replacements.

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

In a model factory, generate the settings that the [block form](#using-custom-blocks) accepts. For example, the `hero` block requires a heading of up to 120 characters:

```php
use App\Models\Post;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Post> */
class PostFactory extends Factory
{
    public function definition(): array
    {
        $title = fake()->sentence(4);

        return [
            'title' => $title,
            'body' => ['type' => 'doc', 'content' => [
                ['type' => 'customBlock', 'attrs' => ['id' => 'hero', 'config' => ['heading' => $title]]],
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => fake()->paragraph()]]],
            ]],
        ];
    }
}
```

For a template, use a registered merge tag ID and an ID your mention provider can resolve. For example, with the `name` tag and the `@` provider above:

```php
$paragraph = ['type' => 'paragraph', 'content' => [
    ['type' => 'text', 'text' => 'Hello '],
    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
    ['type' => 'text', 'text' => ', please contact '],
    ['type' => 'mention', 'attrs' => ['char' => '@', 'id' => '2']],
]];
```

## Extending the rich editor

Use `tools()` to define a button and `enableToolbarButtons()` to show it. [Register the handler](../../../ui/docs/04-custom-fields.md#registering-rich-editor-tools) under the same name in your frontend. Use `toggle()` for a button that indicates whether formatting is active:

```php
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichEditorTool;

RichEditor::make('body')
    ->tools([
        RichEditorTool::make('title')
            ->label('Title')
            ->activeKey('heading')
            ->activeOptions(['level' => 2])
            ->toggle(),
    ])
    ->enableToolbarButtons(['title']);
```

Use `disabledWhenNotActive()` to make a tool available only when its formatting is active. Use `activeStyling(false)` to turn off the visual highlight. Set `icon()` and `hiddenLabel(false)` to show both an icon and a label.

<DynamicSetting language="php" methods="tools() label() activeKey() activeOptions() toggle() disabledWhenNotActive() activeStyling() hiddenLabel()" expressions="none" />
<DynamicSetting language="php" methods="icon()" expressions="server" />

### Opening a dialog from a tool

Use `action()` to open a [modal](../actions/modals) with the same name as the tool, or pass a different name to `action('source')`. Return the validated values from `applyUsing()` to the registered handler:

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichEditorTool;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Modal;

RichEditor::make('body')
    ->tools([
        RichEditorTool::make('citation')
            ->action(),
    ])
    ->enableToolbarButtons(['citation'])
    ->surface('citation', Modal::make()
        ->heading('Citation')
        ->schema([
            Form::make('source')
                ->schema([
                    TextInput::make('author')
                        ->required()
                        ->maxLength(100),
                ]),
        ])
        ->applyUsing('source', static fn (array $data): array => $data));
```

<DynamicSetting language="php" methods="action()" expressions="none" />

### Registering a plugin

Use `RichContentPlugin` to share TipTap extensions, tools and dialogs. Register the plugin on `RichContent` so the editor and renderer both recognize the new formatting. This example pairs a PHP mark with a [registered JavaScript extension](../../../ui/docs/04-custom-fields.md#registering-rich-editor-extensions) for keyboard shortcuts:

```php
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\Plugins\Contracts\RichContentPlugin;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\RichEditor\RichEditorTool;
use Tiptap\Core\Mark;

class KeyboardMark extends Mark
{
    public static $name = 'keyboard';

    public function parseHTML(): array
    {
        return [['tag' => 'kbd']];
    }

    public function renderHTML($mark): array
    {
        return ['kbd', 0];
    }
}

class KeyboardPlugin implements RichContentPlugin
{
    public function getTipTapPhpExtensions(): array
    {
        return [app(KeyboardMark::class)];
    }

    public function getTipTapJsExtensions(): array
    {
        return ['keyboard'];
    }

    public function getEditorTools(): array
    {
        return [
            RichEditorTool::make('keyboard')
                ->toggle(),
        ];
    }

    public function getEditorActions(): array
    {
        return [];
    }
}

$content = RichContent::make()
    ->plugins([app(KeyboardPlugin::class)]);

RichEditor::make('body')
    ->richContent($content)
    ->enableToolbarButtons(['keyboard']);

$html = $content->getRenderer('<p>Press <kbd>Enter</kbd>.</p>')->toHtml();
```

`getEditorActions()` returns modals keyed by action name. To change the toolbar from a plugin, implement `Filament\Forms\Components\RichEditor\Plugins\Contracts\HasToolbarButtons` and return the buttons from `getEnabledToolbarButtons()` and `getDisabledToolbarButtons()`.

You may also call `plugins()` on an individual field or renderer to add plugins after the shared ones. Only the field accepts a callback:

<DynamicSetting language="php" methods="plugins()" expressions="none" />

Declared text attributes may contain punctuation, such as `ABC/123` or `O'Reilly`. Use nonempty values up to 256 UTF-8 bytes without control characters.

Treat document attributes as user input. Return them in TipTap's attribute array so it escapes their values. Validate destinations before using them as links. Never put executable JavaScript or extension URLs in the field settings.
