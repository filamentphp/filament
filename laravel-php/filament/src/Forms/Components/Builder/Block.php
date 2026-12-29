<?php

namespace Filament\Forms\Components\Builder;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Html;
use Filament\Localization;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Concerns\HasIcon;
use Filament\Schemas\Concerns\HasName;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LogicException;

class Block extends Component
{
    use HasIcon;
    use HasName;

    /** @var string | Htmlable | Expression<string | Htmlable | null> | Closure(mixed ...): (string | Htmlable | null) | null */
    protected string | Htmlable | Expression | Closure | null $label = null;

    protected bool | Expression | Closure $isLabelHidden = false;

    protected bool $shouldTranslateLabel = false;

    protected int | Expression | Closure | null $maxItems = null;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $preview = null;

    protected bool | string | Closure $authorization = true;

    public function __construct(
        protected string $name,
    ) {
        if (blank($name)) {
            throw new InvalidArgumentException('A builder block needs a name.');
        }
    }

    public static function make(?string $name = null): static
    {
        return app(static::class, ['name' => $name ?? static::getDefaultName() ?? '']);
    }

    public static function getDefaultName(): ?string
    {
        return null;
    }

    public function getType(): string
    {
        return 'builder-item';
    }

    /** @param string | Htmlable | Expression<string | Htmlable | null> | Closure | null $label */
    public function label(string | Htmlable | Expression | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function hiddenLabel(bool | Expression | Closure $condition = true): static
    {
        $this->isLabelHidden = $condition;

        return $this;
    }

    public function isLabelHidden(Context $context): bool
    {
        return $this->evaluateBoolean($this->isLabelHidden, $context);
    }

    public function translateLabel(bool $shouldTranslateLabel = true): static
    {
        $this->shouldTranslateLabel = $shouldTranslateLabel;

        return $this;
    }

    public function getLabel(Context $context, bool $inPicker = false): string
    {
        $key = $inPicker ? null : $context->getItemKey();
        $label = $this->evaluate($this->label, $context, [
            'state' => $inPicker ? null : ($context->get('') ?? []),
            'index' => $inPicker ? null : $context->getItemIndex(),
            'key' => $key,
            'uuid' => $key,
        ]);

        if ($label instanceof Htmlable) {
            $label = Html::content($label)['plain'] ?? '';
        }

        $label = is_string($label) && filled($label) ? $label : static::generateDefaultLabel($this->name);

        return $this->shouldTranslateLabel ? Localization::get($label) : $label;
    }

    public function getIcon(Context $context): ?string
    {
        return $this->normalizeIcon($this->evaluate($this->icon, $context));
    }

    public function preview(string | Closure | null $preview): static
    {
        $this->preview = $preview;

        return $this;
    }

    public function getPreview(Context $context): ?string
    {
        return $this->evaluate($this->preview, $context, ['state' => $context->get('') ?? []]);
    }

    public function maxItems(int | Expression | Closure | null $maxItems): static
    {
        $this->maxItems = $maxItems;

        return $this;
    }

    public function getMaxItems(Context $context): ?int
    {
        $maximum = $this->evaluate($this->maxItems, $context);

        if ($maximum !== null && (! is_int($maximum) || $maximum < 0)) {
            throw new LogicException('A block needs a non-negative maxItems() or null.');
        }

        return $maximum;
    }

    public function authorize(bool | string | Closure $condition = true): static
    {
        $this->authorization = $condition;

        return $this;
    }

    public function getAuthorizationResponse(Context $context): Response
    {
        if (is_string($this->authorization)) {
            return Gate::forUser(Context::currentUser())->inspect($this->authorization, $context->getSubject() ?? $context->getSubjectType() ?? []);
        }

        $response = $this->evaluate($this->authorization, $context);

        return $response instanceof Response ? $response : ($response === true ? Response::allow() : Response::deny());
    }
}
