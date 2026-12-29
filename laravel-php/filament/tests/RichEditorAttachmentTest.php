<?php

use Filament\Actions\Action;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Upload;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class PhotoReferenceField extends Field
{
    public function getType(): string
    {
        return 'photo-reference';
    }

    public function getSubmissionRules(Context $context, mixed $wireValue): array
    {
        return [static function (string $attribute, string $value, Closure $fail) use ($context): void {
            if (! $context->upload()->validateFile($value)) {
                $fail('Invalid photo.');
            }
        }];
    }

    protected function saveFileAttachments(Context $context, mixed $value): mixed
    {
        if (str_starts_with($value, 'tmp:')) {
            $context->upload()->store($value);

            return '7';
        }

        return $value;
    }
}

beforeEach(function (): void {
    $this->png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    $this->disk = Storage::fake('local');
    $this->multipart = ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data; boundary=files', 'X-Filament-Upload' => 'upload'];
    $this->target = ['component' => 'post.body'];
    $this->submit = ['component' => 'post', 'method' => 'submit'];
    $this->content = RichContent::make()->upload(Upload::make('images')
        ->scopeUsing(static fn (Request $request): ?string => $request->query('member'))
        ->directory('images')->acceptedFileTypes(['image/png', 'text/plain'])
        ->resolveExistingUsing(static fn (string $reference, string $scope): ?string => $scope === '1' && $reference === '7' ? 'images/photo.png' : null)
        ->previewUrlUsing(static fn (string $reference): string => "/preview/{$reference}"));
});

it('limits attachments to images regardless of when `acceptedFileTypes()` is set', function (): void {
    $policy = $this->content->getUpload();
    $attachments = $policy->forAttachments(static fn (Context $context): bool => true);

    expect($attachments->getAcceptedFileTypes())->toBe(['image/png']);
    $attachments->acceptedFileTypes(['text/plain', 'image/webp']);
    expect($attachments->getAcceptedFileTypes())->toBe(['image/webp'])
        ->and($policy->getAcceptedFileTypes())->toBe(['image/png', 'text/plain']);
});

it('lets a custom field save attachments before `submitUsing()` but not on parent validation', function (): void {
    $submitted = null;
    $field = PhotoReferenceField::make('body')
        ->upload($this->content->getUpload()->forAttachments(static fn (Context $context): bool => true))
        ->submitUsing(static fn (string $state): string => "photo:{$state}");
    Panel::make('admin')->pages([Page::make('edit')->content([
        Form::make('post')->schema([
            $field,
            Action::make('preview')->validateParentForm()->action(static fn (array $parentData): array => $parentData),
        ])->submitUsing(static function (array $data) use (&$submitted): void {
            $submitted = $data;
        }),
        Action::make('draft')->schema([Form::make('post')->schema([clone $field])->submitUsing(static fn (): null => null)]),
    ])])->register();
    $url = '/admin/edit?member=1';
    $reference = $this->post($url, $this->target + ['file' => UploadedFile::fake()->createWithContent('photo.png', $this->png)], $this->multipart)->assertCreated()->json('reference');
    $state = ['body' => $reference];
    $this->postJson($url, ['form' => 'post', 'component' => 'post.preview', 'method' => 'action', 'state' => $state])
        ->assertOk()->assertJsonPath('result.body', "photo:{$reference}");
    $this->postJson($url, [
        'component' => 'draft', 'method' => 'surface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => $this->submit + ['state' => $state, 'arguments' => (object) []]],
    ])->assertForbidden();
    $this->disk->assertDirectoryEmpty('images');
    $this->postJson($url, $this->submit + compact('state'))->assertOk()->assertJsonStructure(['submitted']);
    expect($submitted)->toBe(['body' => 'photo:7']);
    $this->disk->assertCount('images', 1);

    $this->disk->put('images/photo.png', $this->png);
    $this->postJson($url, [
        'component' => 'draft', 'method' => 'surface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => $this->submit + ['state' => ['body' => '7'], 'arguments' => (object) []]],
    ])->assertOk()->assertJsonStructure(['result' => ['submitted']]);
});

it('prepares only authorized image previews with safe URLs in modal drafts', function (): void {
    $this->disk->put('images/photo.png', $this->png);
    $this->content->getUpload()
        ->resolveExistingUsing(static fn (string $reference, string $scope): ?string => $scope === '1' && in_array($reference, ['7', '9'], true) ? 'images/photo.png' : null)
        ->previewUrlUsing(static fn (string $reference): string => $reference === '9' ? 'javascript:unsafe()' : "/preview/{$reference}");

    Panel::make('admin')->pages([Page::make('edit')->content([
        Action::make('draft')->schema([Form::make('post')->schema([
            RichEditor::make('body')->richContent($this->content)->default('<img data-id="7"><img data-id="8"><img data-id="9"><img data-id="tmp:expired">'),
        ])]),
    ])])->register();
    $request = ['component' => 'draft', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']];
    $this->postJson('/admin/edit?member=1', $request)->assertOk()
        ->assertJsonPath('result.schema.0.schema.0.props.toolbarButtons.4', ['table', 'attachFiles'])
        ->assertJsonPath('result.schema.0.schema.0.props.fileAttachments.enabled', false)
        ->assertJsonPath('result.schema.0.schema.0.props.fileAttachments.previews', [7 => '/preview/7']);
    $this->postJson('/admin/edit?member=2', $request)->assertOk()->assertJsonMissingPath('result.schema.0.schema.0.props.fileAttachments.previews');
});

it('rejects a page upload in a modal with matching field and form keys', function (): void {
    $editor = RichEditor::make('body')->richContent($this->content)->saveUploadedFileAttachmentUsing(static fn (): string => '7');
    Panel::make('admin')->pages([Page::make('edit')->content([
        Form::make('post')->schema([$editor]),
        Action::make('draft')->schema([Form::make('post')->schema([clone $editor])->submitUsing(static fn (): null => null)]),
    ])])->register();
    $url = '/admin/edit?member=1';
    $reference = $this->post($url, $this->target + ['file' => UploadedFile::fake()->createWithContent('photo.png', $this->png)], $this->multipart)->assertCreated()->json('reference');
    $body = ['document' => json_encode(['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['id' => $reference]]]], JSON_THROW_ON_ERROR)];
    $this->postJson($url, [
        'component' => 'draft', 'method' => 'surface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => $this->submit + ['state' => ['body' => $body], 'arguments' => (object) []]],
    ])->assertOk()->assertJsonStructure(['result' => ['errors' => ['body']]]);
    $this->postJson($url, ['component' => 'draft', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])
        ->assertOk()->assertJsonPath('result.schema.0.schema.0.props.fileAttachments.enabled', false);
});

it('keeps and rechecks images at the document depth limit when reopening stored HTML', function (): void {
    $node = ['type' => 'image', 'attrs' => ['id' => 'denied']];

    foreach (['paragraph', 'tableCell', 'tableRow', 'table', ...array_fill(0, 95, 'blockquote')] as $type) {
        $node = ['type' => $type, 'content' => [$node]];
    }
    $body = ['document' => json_encode(['type' => 'doc', 'content' => [$node]], JSON_THROW_ON_ERROR)];
    $editor = RichEditor::make('body')->richContent($this->content);
    $context = app(Context::class);
    $html = $editor->toSubmitted($context, $body);
    $reopened = $editor->toBrowser($context, $html);
    expect($html)->toContain('<img data-id="denied"')
        ->and($editor->toSubmitted($context, $reopened))->toBe($html);
    Panel::make('admin')->pages([Page::make('edit')->content([
        Form::make('post')->schema([$editor])->submitUsing(static fn (): null => null),
    ])])->register();
    $this->postJson('/admin/edit?member=1', $this->submit + ['state' => ['body' => $reopened]])->assertOk()->assertJsonStructure(['errors' => ['body']]);
});

it('stores a repeated temporary image once after validation and passes permanent IDs to `submitUsing()`', function (bool $json): void {
    $saved = null;
    $form = Form::make('post')->schema([
        RichEditor::make('body')->richContent($this->content)->json($json)->required()->resizableImages()
            ->saveUploadedFileAttachmentUsing(static function (Context $context, string $reference): string {
                $context->upload()->store($reference);

                return '7';
            }),
        TextInput::make('title')->required(),
    ])->submitUsing(static function (array $data) use (&$saved): void {
        $saved = $data['body'];
    });
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $url = '/admin/edit?member=1';
    $this->post($url, $this->target + ['file' => UploadedFile::fake()->createWithContent('photo.png', 'Not an image')], $this->multipart)->assertUnprocessable();
    $reference = $this->post($url, $this->target + ['file' => UploadedFile::fake()->createWithContent('photo.png', $this->png)], $this->multipart)->assertCreated()->json('reference');
    $image = ['type' => 'image', 'attrs' => ['id' => $reference, 'alt' => 'Tree', 'width' => 310, 'src' => '/fake']];
    $paragraph = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => "Oak\t{$reference}"]]];
    $body = ['document' => json_encode(['type' => 'doc', 'content' => [$paragraph, $image, ['type' => 'blockquote', 'content' => [['type' => 'paragraph', 'content' => [$image]]]]]], JSON_THROW_ON_ERROR)];
    $request = $this->submit + ['state' => ['body' => $body, 'title' => 'Forest']];
    $this->postJson('/admin/edit?member=2', $request)->assertOk()->assertJsonStructure(['errors' => ['body']]);
    $this->postJson($url, $this->submit + ['state' => ['body' => $body]])->assertOk()->assertJsonStructure(['errors' => ['title']]);
    $this->disk->assertDirectoryEmpty('images');
    $this->postJson($url, $request)->assertOk()->assertJsonStructure(['submitted']);
    $expected = ['type' => 'paragraph', 'content' => [['type' => 'image', 'attrs' => ['id' => '7', 'alt' => 'Tree', 'width' => 310]]]];
    expect($this->disk->files('images'))->toHaveCount(1)
        ->and($saved)->toBe($json
            ? ['type' => 'doc', 'content' => [$paragraph, $expected, ['type' => 'blockquote', 'content' => [$expected]]]]
            : "<p>Oak\t{$reference}</p>" . '<p><img data-id="7" alt="Tree" width="310"></p><blockquote><p><img data-id="7" alt="Tree" width="310"></p></blockquote>');
})->with([true, false]);

it('rechecks filled image IDs for the editor, submission and saved content even when new uploads are disabled', function (): void {
    $this->disk->put('images/photo.png', $this->png);
    $stored = '<img data-id="7" src="/forged" alt="Forest">';
    Panel::make('admin')->pages([Page::make('edit')->content([
        Form::make('post')->schema([
            RichEditor::make('body')->richContent($this->content)->default($stored)->fileAttachments(false)
                ->saveUploadedFileAttachmentUsing(static fn (): never => throw new LogicException('Existing file was saved twice.')),
        ])->submitUsing(static fn (): null => null),
        TextEntry::make('saved')->richContent($this->content)->state($stored),
    ])])->register();
    $url = '/admin/edit?member=1';
    $state = $this->get($url, ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.fileAttachments.enabled', false)
        ->assertJsonPath('props.page.schema.0.schema.0.props.toolbarButtons.4', ['table'])
        ->assertJsonPath('props.page.schema.1.props.items.0.text.html', '<p><img src="/preview/7" alt="Forest"></p>')
        ->json('props.page.schema.0.props.state');
    expect($state['body']['document'])->not->toContain('src', 'forged');
    $this->post($url, $this->target + ['file' => UploadedFile::fake()->createWithContent('photo.png', $this->png)], $this->multipart)->assertForbidden();
    $headers = ['X-Filament-Upload' => 'metadata'];
    $this->postJson($url, $this->target + ['reference' => '7'], $headers)->assertOk()->assertJsonPath('previewUrl', '/preview/7');
    $this->postJson($url, $this->submit + ['state' => $state])->assertOk()->assertJsonStructure(['submitted']);
    $denied = '/admin/edit?member=2';
    $this->get($denied, ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.1.props.items.0.text', ['html' => '<p>Forest</p>', 'plain' => 'Forest']);
    $this->postJson($denied, $this->target + ['reference' => '7'], $headers)->assertNotFound();
    $this->postJson($denied, $this->submit + ['state' => $state])->assertOk()->assertJsonStructure(['errors' => ['body']]);
    $context = app(Context::class, ['request' => Request::create($url)]);
    expect($this->content->getRenderer($stored)->toHtml($context))->toBe('<p><img src="/preview/7" alt="Forest"></p>')
        ->and($this->content->getRenderer('<img data-id="images/photo.png" alt="Denied">')->toHtml($context))->toBe('<p>Denied</p>');
});
