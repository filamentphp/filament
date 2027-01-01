<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\RecordAction;
use Filament\Alignment;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Localization;
use Filament\Schema;
use Filament\Schemas\Concerns\HasIcon;
use Filament\Schemas\Method;
use Filament\Schemas\Surface;
use Filament\SlideOverPosition;
use Filament\Width;
use LogicException;

/** Presents separately mounted schema content as a modal. */
class Modal extends Surface
{
    use HasIcon;

    /** @var array<string, mixed> */
    protected array $options = [];

    /** @var Width | string | Expression<Width | string | null> | Closure | null */
    protected Width | string | Expression | Closure | null $width = null;

    /** @var SlideOverPosition | string | Expression<SlideOverPosition | string> | Closure | null */
    protected SlideOverPosition | string | Expression | Closure | null $slideOverPosition = null;

    /** @var Alignment | Expression<Alignment | string> | Closure(mixed ...): (Alignment | string) | null */
    protected Alignment | Expression | Closure | null $alignment = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isSlideOver = false;

    protected bool $hasOperation = false;

    protected bool $hasActionForm = false;

    protected ?Form $submitForm = null;

    /** @var Closure(mixed ...): array<string, mixed> | null */
    protected ?Closure $fillActionForm = null;

    protected ?string $fillFormFromArgument = null;

    /** @var list<Action | ActionGroup> */
    protected array $extraFooterActions = [];

    protected Closure | false | null $submitAction = null;

    protected Closure | false | null $cancelAction = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $heading = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $description = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $submitActionLabel = null;

    protected ?string $defaultSubmitActionLabel = null;

    protected ?string $defaultSubmitActionColor = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $cancelActionLabel = null;

    public static function make(): static
    {
        return app(static::class);
    }

    /** @param Width | string | Expression<Width | string | null> | Closure | null $width */
    public function width(Width | string | Expression | Closure | null $width): static
    {
        $this->width = $width;

        return $this;
    }

    /** @param Alignment | Expression<Alignment | string> | Closure | null $alignment */
    public function alignment(Alignment | Expression | Closure | null $alignment): static
    {
        $this->alignment = $alignment;

        return $this;
    }

    /** @param SlideOverPosition | string | Expression<SlideOverPosition | string> | Closure | null $position */
    public function slideOverPosition(SlideOverPosition | string | Expression | Closure | null $position): static
    {
        $this->slideOverPosition = $position;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function stickyHeader(bool | Expression | Closure $condition = true): static
    {
        $this->options['stickyHeader'] = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function stickyFooter(bool | Expression | Closure $condition = true): static
    {
        $this->options['stickyFooter'] = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function closeButton(bool | Expression | Closure $condition = true): static
    {
        $this->options['closeButton'] = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function closeByClickingAway(bool | Expression | Closure $condition = true): static
    {
        $this->options['closeByClickingAway'] = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function closeByEscaping(bool | Expression | Closure $condition = true): static
    {
        $this->options['closeByEscaping'] = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function autofocus(bool | Expression | Closure $condition = true): static
    {
        $this->options['autofocus'] = $condition;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $eyebrow */
    public function eyebrow(string | Expression | Closure | null $eyebrow): static
    {
        $this->options['eyebrow'] = $eyebrow;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function slideOver(bool | Expression | Closure $condition = true): static
    {
        $this->isSlideOver = $condition;

        return $this;
    }

    /** @param string | Expression<string> | Closure $heading */
    public function heading(string | Expression | Closure $heading): static
    {
        $this->heading = $heading;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $description */
    public function description(string | Expression | Closure | null $description): static
    {
        $this->description = $description;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function submitActionLabel(string | Expression | Closure | null $label): static
    {
        $this->submitActionLabel = $label;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function cancelActionLabel(string | Expression | Closure | null $label): static
    {
        $this->cancelActionLabel = $label;

        return $this;
    }

    /** @param list<Action | ActionGroup> $actions */
    public function extraFooterActions(array $actions): static
    {
        $this->extraFooterActions = $actions;

        return $this;
    }

    /** @internal */
    public function withDefaultExtraFooterAction(Action $action): static
    {
        return $this->extraFooterActions === [] ? $this->withExtraFooterAction($action) : clone $this;
    }

    /** @internal */
    public function withExtraFooterAction(Action $action): static
    {
        $modal = clone $this;
        $modal->extraFooterActions[] = $action;

        return $modal;
    }

    public function submitAction(Closure | false | null $action): static
    {
        $this->submitAction = $action;

        return $this;
    }

    public function cancelAction(Closure | false | null $action): static
    {
        $this->cancelAction = $action;

        return $this;
    }

    protected function defaultFooter(): Schema
    {
        foreach ($this->extraFooterActions as $action) {
            if ($action->getKey() === 'submit') {
                throw new LogicException('The default footer reserves the `submit` key for its primary action.');
            }
        }

        $cancel = Action::make('cancel')->close()->modalLabel('cancel', $this->defaultCancelLabel())->configureFooterAction($this->cancelAction);
        $submit = $this->hasOperation || $this->applyForm !== null
            ? Action::make('submit')->submit()->modalLabel('submit', $this->defaultSubmitLabel())->color($this->defaultSubmitActionColor)->configureFooterAction($this->submitAction)
            : null;

        return Schema::make()->components([
            ...($submit === null ? [] : [$submit]),
            ...$this->extraFooterActions,
            ...($cancel === null ? [] : [$cancel]),
        ]);
    }

    protected function defaultCancelLabel(): string
    {
        return $this->hasOperation || $this->applyForm !== null ? Localization::get('filament-actions::modal.actions.cancel.label') : Localization::get('filament-actions::view.single.modal.actions.close.label');
    }

    protected function defaultSubmitLabel(): string
    {
        return $this->defaultSubmitActionLabel ?? ($this->applyForm === null ? Localization::get('filament-actions::modal.actions.confirm.label') : Localization::get('filament-actions::modal.actions.submit.label'));
    }

    /**
     * @param  string | Expression<string> | Closure  $heading
     *
     * @internal
     */
    public function withDefaultHeading(string | Expression | Closure $heading): static
    {
        $modal = clone $this;
        $modal->heading ??= $heading;

        return $modal;
    }

    /** @internal */
    public function withDefaultDescription(string | Closure $description): static
    {
        $modal = clone $this;
        $modal->description ??= $description;

        return $modal;
    }

    /** @internal */
    public function withDefaultSubmitActionColor(string $color): static
    {
        $modal = clone $this;
        $modal->defaultSubmitActionColor = $color;

        return $modal;
    }

    /** @internal */
    public function withDefaultWidth(Closure $width): static
    {
        $modal = clone $this;
        $modal->width ??= $width;

        return $modal;
    }

    /**
     * @internal
     *
     * @param  string | Closure(Context, string): string  $label
     */
    public function withDefaultSubmitActionLabel(string | Closure $label): static
    {
        $modal = clone $this;

        if ($label instanceof Closure) {
            if ($this->submitActionLabel === null) {
                $modal->submitActionLabel(fn (Context $context): string => $label($context, $this->defaultSubmitLabel()));
            }
        } else {
            $modal->defaultSubmitActionLabel = $label;
        }

        return $modal;
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    public function confirmation(Context $context, string $label): array
    {
        return [
            'heading' => $context->evaluate($this->heading ?? $label),
            'description' => $context->evaluate($this->description ?? Localization::get('filament-actions::modal.confirmation')),
            'submitActionLabel' => $context->evaluate($this->submitActionLabel ?? $this->defaultSubmitActionLabel ?? $label),
            'cancelActionLabel' => $context->evaluate($this->cancelActionLabel ?? Localization::get('filament-actions::modal.actions.cancel.label')),
        ];
    }

    /** @internal */
    public function withOperation(): static
    {
        if ($this->applyForm !== null) {
            throw new LogicException('Configure the operation on the action or the modal form, not both.');
        }

        $modal = clone $this;
        $modal->hasOperation = true;

        return $modal;
    }

    /** @internal */
    public function hasBody(): bool
    {
        return $this->applyForm !== null || $this->fill !== [] || $this->schema instanceof Closure || Schema::from($this->schema)->getComponents() !== [];
    }

    /**
     * @param  array<string, mixed> | Closure | null  $fill
     *
     * @internal
     */
    public function withSubmitForm(Form $form, ?Action $another, string $label, array | Closure | null $fill): static
    {
        if ($this->hasBody()) {
            throw new LogicException('Configure the form on the action or the modal, not both.');
        }

        $modal = $another === null ? clone $this : $this->withExtraFooterAction($another);
        $modal->isLazy ??= true;
        $modal->submitActionLabel ??= $label;
        $modal->submitForm = $form;
        $modal->fillAction($fill);

        return $modal->applyUsing('form', static fn (mixed $result): mixed => $result);
    }

    /**
     * @param  array<string, mixed> | Closure | null  $fill
     *
     * @internal
     */
    public function withActionSchema(Schema | Closure $schema, array | Closure | null $fill, ?Method $handler, ?string $fillFromArgument = null): static
    {
        if ($this->hasBody()) {
            throw new LogicException('Configure the form, fill and handler on the action or the modal, not both.');
        }

        $modal = clone $this;
        $modal->schema($schema);
        $modal->isLazy ??= true;

        if ($handler === null) {
            return $modal;
        }

        $modal->hasActionForm = true;
        $modal->applyForm = 'form';
        $modal->applyUsing = $handler;
        $modal->fillAction($fill);

        if ($fillFromArgument !== null) {
            $modal->isLazy = true;
            $modal->fillFormFromArgument = $fillFromArgument;
        }

        return $modal;
    }

    /** @param array<string, mixed> | Closure | null $fill */
    private function fillAction(array | Closure | null $fill): void
    {
        if ($fill instanceof Closure) {
            $this->fillActionForm = $fill;
        } elseif ($fill !== null && $fill !== []) {
            $this->fill(['form' => $fill]);
        }
    }

    protected function resolveSchema(Component $owner, ?Context $context = null): Schema
    {
        $schema = parent::resolveSchema($owner, $context);

        if (! $this->hasActionForm && $this->submitForm === null) {
            return $schema;
        }

        $form = $this->submitForm === null ? Form::make('form')->schema($schema)->submitAction(false) : clone $this->submitForm;
        $fill = $this->fillActionForm;

        if ($context !== null && $owner instanceof RecordAction && $owner->requiresExistingRecord()) {
            $form->subject($context->getSubject() ?? abort(404));
        }

        if ($context !== null && $fill !== null) {
            $form->fillUsing(static fn (): array => $context->inside('')->evaluate($fill, $owner, ['schema' => $schema]));
        }

        if ($this->fillFormFromArgument !== null) {
            $form->openFromArgument($this->fillFormFromArgument);
        }

        return Schema::make()->components([$form]);
    }

    public function prepare(Context $context, ?array $arguments, Component $owner, string $name): array
    {
        $content = parent::prepare($context, $arguments, $owner, $name);

        if ($arguments !== null && $this->heading instanceof Closure) {
            $content['heading'] = $context->withArguments($arguments)->inside('')->evaluate($this->heading);
        }

        if ($arguments !== null && $this->submitActionLabel instanceof Closure) {
            $content['submitActionLabel'] = $context->withArguments($arguments)->inside('')->evaluate($this->submitActionLabel);
        }

        return $content;
    }

    public function definition(Context $context, string $name, Component $owner): array
    {
        return [
            ...parent::definition($context, $name, $owner),
            'action' => $this->hasOperation,
            'defaultFooter' => $this->footer === null,
            'closeAfterSubmit' => $this->shouldCloseAfterSubmit,
        ];
    }

    /** @internal */
    public function presentation(Context $context): array
    {
        $context = $context->inside('');
        $props = [
            'slideOver' => $context->evaluateBoolean($this->isSlideOver, prop: 'slideOver'),
            'heading' => $context->prop('heading', $this->heading ?? Localization::get('filament::components/modal.details')),
            'description' => $context->prop('description', $this->description ?? ($this->hasOperation ? Localization::get('filament-actions::modal.confirmation') : null)),
            'submitActionLabel' => $context->prop('submitActionLabel', $this->submitActionLabel ?? $this->defaultSubmitLabel()),
            'cancelActionLabel' => $context->prop('cancelActionLabel', $this->cancelActionLabel ?? $this->defaultCancelLabel()),
            ...$this->getIconProps($context),
        ];

        if ($this->width !== null) {
            $props['width'] = Width::resolve($this->width, $context, 'width');
        }

        if ($this->slideOverPosition !== null) {
            $normalize = static fn (mixed $position): string => match ($position) {
                SlideOverPosition::Start, 'start' => 'start',
                SlideOverPosition::End, 'end' => 'end',
                default => throw new LogicException('A slide-over position must be start or end.'),
            };
            $position = $this->slideOverPosition;
            $props['slideOverPosition'] = $normalize($context->prop('slideOverPosition', $position instanceof Expression ? $position->mapResults($normalize) : $position));
        }

        if ($this->alignment !== null) {
            $props['alignment'] = Alignment::resolve($this->alignment, $context, 'alignment');
        }

        foreach ($this->options as $name => $value) {
            if (in_array($name, ['stickyHeader', 'stickyFooter', 'closeButton', 'closeByClickingAway', 'closeByEscaping', 'autofocus'], true)) {
                /** @var bool | Expression<bool> | Closure $value */
                $props[$name] = $context->evaluateBoolean($value, prop: $name);

                continue;
            }

            if ($value !== null) {
                $props[$name] = $context->prop($name, $value);
            }
        }

        return ['props' => $props, 'expressions' => (object) $context->getExpressions()];
    }
}
