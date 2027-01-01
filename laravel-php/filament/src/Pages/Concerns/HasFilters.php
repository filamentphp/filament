<?php

namespace Filament\Pages\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Context;
use Filament\Localization;
use Filament\Resources\Filters\FilterForm;
use Filament\Schema;
use Filament\Schemas\Columns;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Modal;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Http\Request;
use LogicException;
use WeakMap;

trait HasFilters
{
    /** @var list<Component | string | Htmlable> | Schema */
    protected array | Schema $filtersForm = [];

    protected bool | Closure $hasDeferredFilters = false;

    protected bool | Closure $persistsFiltersInSession = true;

    protected FiltersLayout $filtersLayout = FiltersLayout::AboveContent;

    /** @var int | array<string, int | null> | null */
    protected int | array | null $filtersFormColumns = null;

    protected ?Closure $filtersTriggerAction = null;

    /** @var WeakMap<Request, array<array-key, mixed>> | null */
    private static ?WeakMap $appliedFilters = null;

    /** @param list<Component | string | Htmlable> | Schema $components */
    public function filtersForm(array | Schema $components): static
    {
        $this->filtersForm = Schema::from($components);

        return $this;
    }

    public function getFiltersForm(): Schema
    {
        return $this->configureFiltersForm(Schema::from($this->filtersForm));
    }

    public function configureFiltersForm(Schema $schema): Schema
    {
        return $schema;
    }

    public function deferFilters(bool | Closure $condition = true): static
    {
        $this->hasDeferredFilters = $condition;

        return $this;
    }

    public function hasDeferredFilters(Context $context): bool
    {
        return $context->evaluateBoolean($this->hasDeferredFilters);
    }

    public function persistFiltersInSession(bool | Closure $condition = true): static
    {
        $this->persistsFiltersInSession = $condition;

        return $this;
    }

    public function persistsFiltersInSession(Context $context): bool
    {
        return $context->evaluateBoolean($this->persistsFiltersInSession);
    }

    public function filtersLayout(?FiltersLayout $layout): static
    {
        if ($layout !== null && ! in_array($layout, [FiltersLayout::AboveContent, FiltersLayout::Dropdown, FiltersLayout::Modal], true)) {
            throw new LogicException('Page filters display above the content, in a dropdown or in a modal.');
        }

        $this->filtersLayout = $layout ?? FiltersLayout::AboveContent;

        return $this;
    }

    public function getFiltersLayout(): FiltersLayout
    {
        return $this->filtersLayout;
    }

    /** @param int | array<string, int | null> | null $columns */
    public function filtersFormColumns(int | array | null $columns): static
    {
        $this->filtersFormColumns = $columns;

        return $this;
    }

    /** @return array<string, int> */
    public function getFiltersFormColumns(): array
    {
        $columns = $this->filtersFormColumns ?? ($this->getFiltersLayout() === FiltersLayout::AboveContent
            ? ['md' => 2, 'xl' => 3, '2xl' => 4]
            : 1);

        if (is_array($columns)) {
            $columns = array_filter($columns, static fn (?int $count): bool => $count !== null) ?: 1;
        }

        return Columns::merge([], $columns);
    }

    public function filtersTriggerAction(?Closure $callback): static
    {
        $this->filtersTriggerAction = $callback;

        return $this;
    }

    public function getFiltersTriggerAction(Context $context): Action
    {
        $action = Action::make('openFilters')
            ->label(Localization::get('filament-panels::pages/dashboard.actions.filter.label'))
            ->icon('panels::pages.dashboard.actions.filter')
            ->color('gray');

        if ($this->getFiltersLayout() === FiltersLayout::Modal) {
            $action->modal(Modal::make()
                ->heading(Localization::get('filament-panels::pages/dashboard.actions.filter.modal.heading'))
                ->cancelActionLabel(Localization::get('filament-actions::modal.actions.cancel.label'))
                ->slideOver()
                ->width(Width::Medium));
        }

        $action = $context->evaluate($this->filtersTriggerAction, parameters: ['action' => $action]) ?? $action;

        if (! $action instanceof Action) {
            throw new LogicException('Return the filters trigger action or nothing.');
        }

        return $action;
    }

    public function getFiltersSessionKey(Context $context): string
    {
        $user = Context::currentUser();

        return 'filament.pages.' . hash('sha256', serialize([
            $context->request->route('filamentPanel'), $context->getTenantIdentity(),
            $user === null ? null : [$user::class, $user->getAuthIdentifier()],
            $this->getSlug(),
        ])) . '.filters';
    }

    /**
     * The applied filters, validated, for the current request.
     *
     * @internal
     *
     * @return array<array-key, mixed>
     */
    public function getAppliedFilters(Context $context): array
    {
        $form = $this->getFilterForm();

        if ($form === null) {
            return [];
        }

        $input = $context->readPageState('pageFilters');
        $values = self::$appliedFilters[$context->request] ?? null;

        if ($values !== null) {
            return $values;
        }

        // Defaults that don't pass validation are shown without being applied, so an empty input applies nothing.
        [$defaults, $defaultValues] = $input === [] ? $form->resolveInitialInput($context, null) : [null, []];
        $values = match (true) {
            $defaults === [] => $defaultValues,
            is_array($input) => $form->validatedRequestData($input),
            default => $this->resolveInitialFilters($context, $form)[1],
        };
        $applied = self::$appliedFilters ??= new WeakMap;
        $applied[$context->request] = $values;

        return $values;
    }

    /**
     * Applies the filters a user chose, or their defaults, returning what the browser sends from now on.
     *
     * @internal
     *
     * @param  array<string, mixed>  $arguments
     * @return array{filters: object, drafts?: object}
     */
    public function applyFilters(Context $context, string $method, array $arguments): array
    {
        $form = $this->getFilterForm() ?? abort(404);
        $drafts = [];

        if ($method === 'reset') {
            [$input, , $drafts] = $form->resolveInitialInput($context, null);
        } elseif ($method === 'apply' && is_array($input = $arguments['filters'] ?? null) && ! (array_is_list($input) && $input !== [])) {
            $form->validatedRequestData($input);
        } else {
            abort(422);
        }

        if ($context->request->hasSession() && $this->persistsFiltersInSession($context)) {
            $context->request->session()->put($this->getFiltersSessionKey($context), $input);
        }

        return ['filters' => (object) $input, ...$drafts === [] ? [] : ['drafts' => (object) $drafts]];
    }

    /**
     * @internal
     *
     * @return array{filters?: array<string, mixed>}
     */
    public function getFiltersProps(Context $context): array
    {
        $form = $this->getFilterForm();

        if ($form === null) {
            return [];
        }

        [$input, $values, $drafts] = $this->resolveInitialFilters($context, $form);
        $applied = self::$appliedFilters ??= new WeakMap;
        $applied[$context->request] = $values;
        $layout = $this->getFiltersLayout();

        return ['filters' => [
            ...$form->getFiltersProps($context, $input, $drafts),
            ...$this->hasDeferredFilters($context) ? ['deferred' => true] : [],
            ...$layout === FiltersLayout::AboveContent ? [] : ['layout' => $layout->value],
            'columns' => $this->getFiltersFormColumns(),
            ...$layout === FiltersLayout::AboveContent ? [] : ['triggerAction' => $this->getFiltersTriggerAction($context)->renderStandaloneTrigger($context)],
        ]];
    }

    protected function getFilterForm(): ?FilterForm
    {
        $schema = $this->getFiltersForm();

        if ($schema->getComponents() === []) {
            return null;
        }

        return FilterForm::make('pageFilters')->submitAction(false)->submitDirectly()->schema($schema);
    }

    /** @return array{array<string, mixed>, array<array-key, mixed>, array<string, mixed>} */
    protected function resolveInitialFilters(Context $context, FilterForm $form): array
    {
        $session = $context->request->hasSession() && $this->persistsFiltersInSession($context) ? $context->request->session() : null;
        $key = $this->getFiltersSessionKey($context);
        $stored = $session?->get($key);

        return $form->resolveInitialInput($context, is_array($stored) ? $stored : null, static fn () => $session?->forget($key));
    }
}
