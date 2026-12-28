<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Concerns\CanBeLengthConstrained;
use Filament\Forms\Components\Concerns\HasPlaceholder;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Filament\Schemas\Components\Modal;
use Filament\Width;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RichEditor extends Field
{
    use CanBeLengthConstrained;
    use HasPlaceholder;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    protected ?RichContent $richContent = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): ?bool | null */
    protected bool | Expression | Closure | null $isJson = null;

    /** @var list<string> | Closure(mixed ...): list<string> | null */
    protected array | Closure | null $linkProtocols = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $loadingPlaceholder = null;

    public function getType(): string
    {
        return 'rich-editor';
    }

    public function richContent(?RichContent $content): static
    {
        $this->richContent = $content;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure(mixed ...): ?bool | null $condition */
    public function json(bool | Expression | Closure | null $condition = true): static
    {
        $this->isJson = $condition;

        return $this;
    }

    public function isJson(Context $context): bool
    {
        if ($this->isJson instanceof Expression) {
            return $this->evaluateBoolean($this->isJson, $context);
        }

        return $this->evaluate($this->isJson, $context->inside('')) ?? $this->richContent?->isJson() ?? false;
    }

    /** @param list<string> | Closure | null $protocols */
    public function linkProtocols(array | Closure | null $protocols): static
    {
        $this->linkProtocols = $protocols;

        return $this;
    }

    public function getRichContent(Context $context): RichContent
    {
        $content = $this->richContent ?? RichContent::make();
        $protocols = $this->evaluate($this->linkProtocols, $context->inside(''));

        return $protocols === null ? $content : (clone $content)->linkProtocols($protocols);
    }

    /** @return list<string> */
    public function getLinkProtocols(Context $context): array
    {
        return $this->getRichContent($context)->getLinkProtocols();
    }

    /** @param string | Expression<string> | Closure | null $loadingPlaceholder */
    public function loadingPlaceholder(string | Expression | Closure | null $loadingPlaceholder): static
    {
        $this->loadingPlaceholder = $loadingPlaceholder;

        return $this;
    }

    public function getLoadingPlaceholder(Context $context): string
    {
        $placeholder = $this->loadingPlaceholder;
        $text = $this->evaluateText($placeholder instanceof Expression ? $placeholder->orIfBlank('Loading…') : $placeholder, $context, 'loadingPlaceholder');

        return blank($text) ? 'Loading…' : $text;
    }

    public function getBrowserStateFormat(): string
    {
        return 'tiptap';
    }

    public function validateBrowserState(string $path, mixed $value): void
    {
        if ($value === null) {
            return;
        }

        if (is_array($value) && count($value) === 1 && is_string($value['document'] ?? null)) {
            $document = json_decode($value['document'], depth: 210);

            if (is_object($document) && ($document->type ?? null) === 'doc' && is_array($document->content ?? null)) {
                return;
            }
        }

        throw ValidationException::withMessages([$path => 'The editor value must be a document.']);
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        $document = $this->getRichContent($context)->getRenderer(is_array($value) || is_string($value) ? $value : null)->toArray();

        // A document is one field value, regardless of how many paragraphs it contains.
        return $document['content'] === [] ? null : ['document' => json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        $renderer = $this->getRichContent($context)->getRenderer(is_array($value) || is_string($value) ? $value : null);

        if (! preg_match('/\S/u', $renderer->toText())) {
            return null;
        }

        return $this->isJson($context) ? $renderer->toArray() : $renderer->toHtml();
    }

    protected function getTypeRules(Context $context): array
    {
        $rules = $this->getLengthValidationRules($context);

        if ($rules === []) {
            return [];
        }

        return [function (string $attribute, mixed $value, Closure $fail) use ($context, $rules): void {
            $text = RichContentRenderer::make(is_array($value) || is_string($value) ? $value : null)->toText();
            $validator = Validator::make(['text' => $text], ['text' => $rules], $this->getValidationMessages($context), ['text' => $this->getValidationAttribute($context)]);

            foreach ($validator->errors()->all() as $message) {
                $fail($message);
            }
        }];
    }

    public function getProps(Context $context): array
    {
        return [
            ...parent::getProps($context),
            'placeholder' => $this->getPlaceholder($context),
            'loadingPlaceholder' => $this->getLoadingPlaceholder($context),
            'linkProtocols' => $this->getLinkProtocols($context),
        ];
    }

    protected function resolveSurfaces(): array
    {
        return parent::resolveSurfaces() + [
            'link' => Modal::make()->heading('Link')->width(Width::Large)->submitActionLabel('Apply')->lazy()
                ->schema(function (Context $context): array {
                    $content = $this->getRichContent($context);

                    return [Form::make('link')->submitActionLabel(null)
                        ->fillUsing(static fn (array $arguments): array => [
                            'url' => is_string($arguments['url'] ?? null) ? $arguments['url'] : '',
                            'shouldOpenInNewTab' => ($arguments['shouldOpenInNewTab'] ?? false) === true,
                        ])
                        ->schema([
                            TextInput::make('url')->label('URL')->inputMode('url')->autofocus()->trim()
                                ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($content): void {
                                    if (! is_string($value) || ! $content->allowsLink($value)) {
                                        $fail('Enter a valid link.');
                                    }
                                }),
                            Checkbox::make('shouldOpenInNewTab')->label('Open in a new tab'),
                        ])];
                })
                ->applyUsing('link', static fn (array $data): array => $data),
        ];
    }
}
