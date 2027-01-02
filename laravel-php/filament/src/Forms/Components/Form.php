<?php

namespace Filament\Forms\Components;

use ArrayObject;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionInterrupted;
use Filament\Actions\ActionReceipt;
use Filament\Actions\ActionResult;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\FormState;
use Filament\Forms\HookState;
use Filament\Forms\InvalidItemArguments;
use Filament\Forms\Items;
use Filament\Forms\LocalItems;
use Filament\Forms\PendingUploadMoves;
use Filament\Forms\Submission;
use Filament\History\Change;
use Filament\Http\UploadRequest;
use Filament\Localization;
use Filament\Notifications\Notification;
use Filament\Persistence\AfterSaveException;
use Filament\Persistence\EditConflict;
use Filament\Persistence\EditSnapshot;
use Filament\Persistence\ModelPersistence;
use Filament\Realtime;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Concerns\CanLimitItemsForProcessing;
use Filament\Schemas\ResolvedComponent;
use Filament\Schemas\Slot;
use Filament\Schemas\Tree;
use Filament\Subject\DisplaySubject;
use Filament\Subject\SubjectScope;
use Filament\Upload;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Connection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\ValidationRuleParser;
use LogicException;
use stdClass;

/**
 * @phpstan-import-type Layout from Schema
 *
 * @phpstan-type SubmissionResponse array{errors?: object, formErrors?: list<string>, conflict?: array<string, mixed>, validatedPaths?: list<string>, savedPaths?: list<string>, validationDraft?: FormState}
 */
class Form extends Component
{
    use CanLimitItemsForProcessing;

    public const DEFAULT_MAX_ITEMS_FOR_PROCESSING = 500;

    public const MAX_HOOKED_CHANGES = 100;

    /** @var Closure(mixed ...): (array<string, mixed> | null) | null */
    protected ?Closure $fillUsing = null;

    /** @var Closure(mixed ...): mixed | null */
    protected ?Closure $submitUsing = null;

    protected ?Closure $submitActionUsing = null;

    protected ?Closure $claimSubmissionUsing = null;

    protected bool $shouldUseFreshDefaults = false;

    protected ?Closure $formHook = null;

    /** @var list<string> */
    protected array $pivotAttributes = [];

    /** @var Closure(Context): ?object | null */
    protected ?Closure $pivotOwnerUsing = null;

    protected ?ModelPersistence $persistence = null;

    protected ?bool $shouldProtectAgainstConflicts = null;

    /** @var array{array<string, mixed>, array<string, mixed>} | null */
    protected ?array $openedFrom = null;

    protected ?string $openingArgument = null;

    protected bool $shouldSubmitDirectly = false;

    /** @var (Closure(Context): (string | false | null)) | null */
    protected ?Closure $refreshPageUsing = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $submitActionLabel;

    protected Closure | false | null $submitAction = null;

    protected ?Action $configuredSubmitAction = null;

    /** @var array{notification: Notification | Closure | null} | array{title: string | Expression<string> | Closure | null} | null */
    protected ?array $successNotification = null;

    /** @var array{notification: Notification | Closure | null} | array{title: string | Expression<string> | Closure | null} | null */
    protected ?array $failureNotification = null;

    public function __construct(string $key)
    {
        $this->key = $key;
        $this->submitActionLabel = static fn (): string => Localization::get('filament-forms::components.form.actions.save.label');
    }

    public function __clone(): void
    {
        parent::__clone();

        // The cached action evaluates its label against the original form.
        $this->configuredSubmitAction = null;
    }

    public static function make(string $key): static
    {
        return app(static::class, ['key' => $key]);
    }

    public function getType(): string
    {
        return 'form';
    }

    public function statePath(?string $path): static
    {
        if (($path ?? '') !== '') {
            throw new LogicException('A form starts a fresh state boundary. Set state paths on layouts inside the form.');
        }

        return $this;
    }

    public function persistence(?ModelPersistence $mapping): static
    {
        $this->persistence = $mapping;

        return $this;
    }

    public function getPersistence(?Context $context = null): ?ModelPersistence
    {
        $mapping = $this->persistence?->withSchema($this->getSchemaWithSlots());
        $subjectType = $context === null ? $this->subjectBinding?->getSubjectType() : $context->getSubjectType();

        if ($mapping !== null && $context !== null && $subjectType === null) {
            throw new LogicException('ModelPersistence requires an Eloquent model.');
        }

        return $subjectType === null ? $mapping : $mapping?->withModel($subjectType);
    }

    public function protectAgainstConflicts(bool $condition = true): static
    {
        $this->shouldProtectAgainstConflicts = $condition;

        return $this;
    }

    public function shouldProtectAgainstConflicts(): bool
    {
        return $this->shouldProtectAgainstConflicts ?? false;
    }

    /** @internal */
    public function withDefaultConflictProtection(): static
    {
        if ($this->shouldProtectAgainstConflicts !== null || $this->shouldSubmitDirectly() || ! $this->subjectBinding?->canSupplyInstance()) {
            return $this;
        }

        if ($this->persistence === null && ! $this->isManualEditor()) {
            return $this;
        }

        return (clone $this)->protectAgainstConflicts();
    }

    private function isManualEditor(): bool
    {
        return $this->subjectBinding?->isDynamic() && filled($this->subjectKey) && $this->fillUsing !== null && $this->submitUsing !== null;
    }

    /**
     * Compare the next submission with stored values instead of the subject's values when it opens.
     *
     * @param  array<string, mixed>  $original
     * @param  array<string, mixed>  $draft
     *
     * @internal
     */
    public function openFrom(array $original, array $draft): static
    {
        $this->openedFrom = [$original, $draft];

        return $this;
    }

    /** @internal */
    public function openFromArgument(string $name): static
    {
        $this->openingArgument = $name;

        return $this;
    }

    public function validate(): void
    {
        if ($this->hasRealtimeConfiguration() && ! $this->shouldProtectAgainstConflicts()) {
            throw new LogicException('Real-time forms require `protectAgainstConflicts()`.');
        }

        if ($this->shouldSubmitDirectly() && $this->shouldProtectAgainstConflicts()) {
            throw new LogicException('A form cannot combine `submitDirectly()` with `protectAgainstConflicts()`.');
        }

        if ($this->shouldSubmitDirectly() && $this->claimSubmissionUsing !== null) {
            throw new LogicException('A retryable create page form requires a request ID and cannot use `submitDirectly()`.');
        }

        if (isset($this->methods['submit']) || isset($this->methods['afterStateUpdated'])) {
            throw new LogicException('A form cannot override its submit or afterStateUpdated methods.');
        }

        if ($this->persistence === null) {
            if ($this->shouldProtectAgainstConflicts() && ! $this->isManualEditor()) {
                throw new LogicException('Without model persistence, `protectAgainstConflicts()` requires a `subject()` resolver, `subjectKey()`, `fillUsing()` and `submitUsing()`.');
            }

            return;
        }

        if ($this->subjectBinding === null || ($this->subjectBinding->getSubjectType() === null && ! $this->subjectBinding->isDynamic())) {
            throw new LogicException('ModelPersistence requires an Eloquent model. Configure the form with subject().');
        }

        if ($this->fillUsing !== null || $this->submitUsing !== null) {
            throw new LogicException('ModelPersistence cannot be combined with fillUsing() or submitUsing().');
        }
        $this->getPersistence()?->validate();
    }

    public function bindSubjectContext(Context $context, string $address): Context
    {
        $this->validate();
        $context = parent::bindSubjectContext($context->withEntryScope(null)->withCollectionFields(new ArrayObject), $address);
        $context->pivotAttributes = $this->pivotAttributes;
        $scope = $context->getSubjectScope();

        // A related record's form reads values on the link to its owner, such as a pivot field, through the parent subject.
        if ($this->pivotOwnerUsing !== null && $scope !== null && $scope->parent === null && ($owner = ($this->pivotOwnerUsing)($context)) !== null) {
            // Other forms may share the resolved scope, so bind a copy with the owner as its parent.
            $bound = new SubjectScope($scope->type, $scope->instance, new SubjectScope($owner::class, $owner), $scope->resource, $scope->display, $scope->displayModel);
            $bound->revision = $scope->revision;
            $bound->resolution = $scope->resolution;

            // Rebinding the form later in the request must find the copy, including a subject saved into it.
            if (($context->subjects[$address]['scope'] ?? null) === $scope) {
                $context->subjects[$address] = ['scope' => $bound] + $context->subjects[$address];
            }

            $context = $context->withSubjectScope($bound);
        }

        if ($this->shouldProtectAgainstConflicts() && $this->persistence === null && $context->getSubject() === null) {
            throw new LogicException('A protected manual form must resolve an existing subject.');
        }

        $persistence = $this->getPersistence($context);
        $persistence?->validate();
        $persistence?->authorizeContext($context);

        return $context;
    }

    public function schema(array | Schema | Closure $components): static
    {
        if ($components instanceof Closure) {
            throw new LogicException('A form schema must be fixed. Put dynamic components in a section.');
        }

        return parent::schema($components);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure | null $components */
    public function header(array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        return $this->contentSlot('header', $components);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure | null $components */
    public function footer(array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        return $this->contentSlot('footer', $components);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure(mixed ...): (list<Component | string | Htmlable> | Schema | Component | string | Htmlable | null) | null $components */
    protected function contentSlot(string $name, array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        if ($components === null) {
            unset($this->slots[$name]);

            return $this;
        }

        $this->slots[$name] = app(Slot::class, ['name' => $name, 'owner' => $this])->schema($components instanceof Closure
            ? static fn (Context $context, Form $component): Schema => Slot::toContentSchema($component->evaluate($components, $context))
            : Slot::toContentSchema($components));

        return $this;
    }

    protected function getSchemaWithSlots(): Schema
    {
        $schema = $this->getSchema();

        if ($this->slots === []) {
            return $schema;
        }

        return $schema->components([
            ...isset($this->slots['header']) ? [$this->slots['header']] : [],
            ...$schema->getComponents(),
            ...isset($this->slots['footer']) ? [$this->slots['footer']] : [],
        ]);
    }

    public function fillUsing(Closure $callback): static
    {
        $this->fillUsing = $callback;

        return $this;
    }

    /** @internal */
    public function forDisplay(?DisplaySubject $subject, ?Closure $formHook = null): static
    {
        $this->formHook = $formHook;

        return $this->subject($subject)->disabled()->submitAction(false);
    }

    /** @internal */
    public function isDisplayForm(): bool
    {
        return $this->subjectBinding?->getSubjectType() === DisplaySubject::class;
    }

    public function submitDirectly(bool $condition = true): static
    {
        $this->shouldSubmitDirectly = $condition;

        return $this;
    }

    public function shouldSubmitDirectly(): bool
    {
        return $this->shouldSubmitDirectly;
    }

    public function submitUsing(Closure $callback): static
    {
        $this->submitUsing = $callback;

        return $this;
    }

    /**
     * @internal
     *
     * @param  list<string>  $attributes  The names of the pivot attributes that the form's fields may show.
     * @param  Closure(Context): ?object | null  $owner  Resolves the parent record whose link to the subject holds their values.
     */
    public function pivotAttributes(array $attributes, ?Closure $owner): static
    {
        $this->pivotAttributes = $attributes;
        $this->pivotOwnerUsing = $owner;

        return $this;
    }

    /**
     * @internal
     *
     * @param  Closure(Context, FormState, Tree, array<string, bool>, ?ActionReceipt): mixed  $callback
     */
    public function submitActionUsing(Closure $callback, ?Closure $formHook = null): static
    {
        $this->submitActionUsing = $callback;
        $this->formHook = $formHook ?? $this->formHook;

        return $this;
    }

    /**
     * @internal
     *
     * @param  Closure(Context): (string | false | null)  $callback  Return a redirect URL, `false` if access was lost, or `null` to refill.
     */
    public function refreshPageUsing(Closure $callback): static
    {
        $this->refreshPageUsing = $callback;

        return $this;
    }

    /** @internal */
    public function claimSubmissionUsing(Closure $callback): static
    {
        $this->claimSubmissionUsing = $callback;

        return $this;
    }

    /** @internal Start the next draft from the defaults the submission returns, not the opening values. */
    public function useFreshDefaults(bool $condition = true): static
    {
        $this->shouldUseFreshDefaults = $condition;

        return $this;
    }

    /**
     * Submit without refreshing the draft.
     *
     * @internal
     *
     * @param  array<string, mixed>  $input
     */
    public function submitOnce(Context $context, string $key, array $input): mixed
    {
        $context = $this->bindSubjectContext($context->at(new FormState)->withSubjectScope(null), $key);
        $initial = null;
        $state = $this->browserState($context, $key, $input, $initial);
        $errors = $this->handleSubmit($context, $state, $key, $input, $result, null, $initial);

        if ($errors !== []) {
            throw ValidationException::withMessages([
                ...(array) ($errors['errors'] ?? []),
                ...isset($errors['formErrors']) ? [$key => $errors['formErrors']] : [],
            ]);
        }

        return $result;
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function submitActionLabel(string | Expression | Closure | null $label): static
    {
        $this->submitActionLabel = $label;
        $this->configuredSubmitAction = null;

        return $this;
    }

    public function submitAction(Closure | false | null $action): static
    {
        $this->submitAction = $action;
        $this->configuredSubmitAction = null;

        return $this;
    }

    public function successNotification(Notification | Closure | null $notification): static
    {
        $this->successNotification = ['notification' => $notification];

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $title */
    public function successNotificationTitle(string | Expression | Closure | null $title): static
    {
        $this->successNotification = ['title' => $title];

        return $this;
    }

    public function failureNotification(Notification | Closure | null $notification): static
    {
        $this->failureNotification = ['notification' => $notification];

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $title */
    public function failureNotificationTitle(string | Expression | Closure | null $title): static
    {
        $this->failureNotification = ['title' => $title];

        return $this;
    }

    /** @internal */
    public function getSchemaWithActions(): Schema
    {
        $schema = $this->getSchemaWithSlots();

        if (! $this->submitAction instanceof Closure || $this->submitActionLabel === null) {
            return $schema;
        }

        $label = $this->submitActionLabel;
        $action = $this->configuredSubmitAction ??= Action::make('submit')
            ->submit()
            ->label($label instanceof Closure ? fn (Context $context): string => $this->evaluate($label, $context) : $label)
            ->configureFooterAction($this->submitAction);

        $slot = app(Slot::class, ['name' => 'submitAction', 'owner' => $this])->statePath('')->schema([$action]);

        return $schema->components([...$schema->getComponents(), $slot]);
    }

    /**
     * @internal
     *
     * @param  array<string, bool> | null  $filledCollections
     * @param  array<string, int>  $fixedItemCounts
     */
    public function tree(Context $context, FormState $state, string $key, bool $isDisabled = false, bool $isBrowserInput = false, ?array $filledCollections = null, array $fixedItemCounts = []): Tree
    {
        return new Tree($this->getSchemaWithActions(), $context, $state, $key, $isDisabled, $this->getMaxItemsForProcessing($context), $isBrowserInput, $this->persistence === null ? null : $context->getSubjectScope(), direct: $this->shouldSubmitDirectly(), filledCollections: $filledCollections, fixedItemCounts: $fixedItemCounts);
    }

    /** @internal */
    public static function validateDirectComponent(Component $component, string $key): void
    {
        if ($component->hasPollingConfiguration() || $component->getUpload() !== null || ($component instanceof Field && $component->getItemSchema() !== null)) {
            throw new LogicException("Component [{$key}] needs an ordinary form for uploads, collections or polling. Remove `submitDirectly()`.");
        }
    }

    /**
     * @param  list<string>  $fillPaths  Internal surface opening targets, validated against this preparation.
     * @return array{props: array{state: object, editBaseline?: string, realtime?: array{channel: string, scope: string}, submitActionLabel: string | null, successNotification?: array<string, mixed>, failureNotification?: array<string, mixed>, submitDirectly?: true, localItems?: array<string, mixed>}, schema: list<array<string, mixed>>, surfaces?: object, schemaLayout?: Layout, columnSpan?: array<array-key, mixed>, columnStart?: array<array-key, mixed>, columnOrder?: array<array-key, mixed>, gridContainer?: true}
     */
    public function render(Context $context, string $key, bool $isDisabled = false, array $fillPaths = [], bool $withLocalItems = true): array
    {
        $context = $this->bindSubjectContext($context->at(new FormState)->withSubjectScope(null), $key);
        $snapshot = $this->shouldProtectAgainstConflicts() && $context->getSubject() !== null ? new EditSnapshot($context, $key) : null;
        $this->formHook?->__invoke('beforeFormFilled', $context);
        $state = $this->initialState($context, $key, $snapshot, filled: $this->opensFromStoredValues($context, $key, $snapshot) ? $this->openedFrom[0] : null);
        $this->formHook?->__invoke('afterFormFilled', $context->at($state));

        if ($this->openingArgument !== null && ! $isDisabled) {
            $input = $context->getArguments()[$this->openingArgument] ?? [];

            if (! is_array($input) || ($input !== [] && array_is_list($input))) {
                abort(422);
            }

            if ($input !== []) {
                $state = $this->browserState($context, $key, array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY), $state, fromArgument: true);
            }
        }

        if ($snapshot !== null && $context->editSnapshot !== null && $context->request->attributes->get('filament.savedForm') === $key && ! $context->editSnapshot->matchesOriginalSubject($snapshot)) {
            throw new AfterSaveException("Form [{$key}] resolved a different subject after saving.");
        }

        $tree = $this->tree($context, $state, $key, $isDisabled);

        if ($fillPaths !== []) {
            $allowed = [];

            foreach ($tree->fields() as $entry) {
                /** @var Field $field */
                $field = $entry->component;

                if (! $isDisabled && $field->getItemSchema() === null && ! array_key_exists($entry->path, $entry->getItemIdentities($state)) && ! $entry->isHidden($context, $state) && ! $entry->isDisabled($context, $state)) {
                    $allowed[$entry->path] = $entry;
                }
            }

            foreach ($fillPaths as $path) {
                if (! isset($allowed[$path])) {
                    throw new LogicException("Surface fill() target [{$key}.{$path}] must be an existing editable non-collection field, not an item identity.");
                }

                // Opening bindings check editability before and after applying the values.
                $allowed[$path]->revealLazyAncestors();
            }
        }

        $settings = $context->withExpressionValues(static fn (string $path): mixed => $tree->expressionValue($context, $state, $path));
        $label = $this->submitAction !== null ? null : $this->evaluate($this->submitActionLabel, $settings->at(clone $state));
        $surfaces = $this->renderOwnSurfaces($context, $state, $tree);
        $visible = $tree->flat($context, $state);
        $props = ['state' => (object) $visible, 'submitActionLabel' => $label];

        if ($this->refreshPageUsing !== null) {
            $props['refreshPage'] = true;
        }

        if ($this->claimSubmissionUsing !== null) {
            $props['requiresRequestId'] = true;
        }

        if ($this->shouldUseFreshDefaults) {
            $props['usesFreshDefaults'] = true;
        }

        $notifications = [
            'successNotification' => $this->successNotification ?? ($this->shouldSubmitDirectly() ? null : ['title' => Localization::get('filament-forms::components.form.notifications.saved.title')]),
            'failureNotification' => $this->failureNotification,
        ];

        foreach ($notifications as $name => $notification) {
            if ($notification !== null && ($popup = $this->resolveNotification($notification, $settings->at(clone $state))) !== null) {
                $props[$name] = $popup;
            }
        }

        if ($snapshot !== null) {
            $snapshot->capture($context, $state, $tree);
            $props['editBaseline'] = $snapshot->seal($tree, $visible);

            if ($this->opensFromStoredValues($context, $key, $snapshot)) {
                $draft = $this->initialState($context, $key, filled: $this->openedFrom[1]);
                $props['baselineState'] = $props['state'];
                $props['state'] = (object) $this->tree($context, $draft, $key, $isDisabled)->flat($context, $draft);
            }

            if ($this->isRealtime($context)) {
                $props['realtime'] = app(Realtime::class)->subscription($context, $this, $key);
            }
        }

        if ($this->shouldSubmitDirectly()) {
            $props['submitDirectly'] = true;
        }

        if (($attributes = $this->getExtraAttributes($context->at(clone $state))) !== []) {
            $props['extraAttributes'] = $attributes;
        }

        $schema = $tree->render($context, $state);

        if ($withLocalItems && ($collections = $tree->getCollectionPaths()) !== [] && ! $isDisabled && $this->isDisabled === false
            && static::class === self::class && $this->hasFixedMaxItemsForProcessing()) {
            $props += LocalItems::props($this->getSchemaWithActions(), $schema, $context->forItemTemplate(), $key, $this->getMaxItemsForProcessing($context), $collections);
        }

        $layout = $settings->at($state);

        return [
            ...$this->getGridProps($layout),
            'props' => $props,
            'schema' => $schema,
            ...($surfaces === [] ? [] : ['surfaces' => (object) $surfaces]),
            ...$this->getSchema()->getLayoutProps($layout, $this),
        ];
    }

    /**
     * @internal
     *
     * @return array{Context, FormState, Tree}
     */
    public function resolveInitialState(Context $context, string $key): array
    {
        $context = $this->bindSubjectContext($context->at(new FormState)->withSubjectScope(null), $key);
        $state = $this->initialState($context, $key);

        return [$context, $state, $this->tree($context, $state, $key)];
    }

    /**
     * @param  array{notification: Notification | Closure | null} | array{title: string | Expression<string> | Closure | null}  $setting
     * @return array<string, mixed> | null
     */
    protected function resolveNotification(array $setting, Context $context): ?array
    {
        if (array_key_exists('title', $setting)) {
            $title = $this->evaluate($setting['title'], $context);

            return filled($title) ? ['title' => $title] : null;
        }

        $notification = $this->evaluate($setting['notification'], $context);

        if ($notification !== null && ! $notification instanceof Notification) {
            throw new LogicException('A form notification callback must return a notification or null.');
        }

        return $notification?->popup();
    }

    /** @phpstan-assert-if-true !null $this->openedFrom */
    private function opensFromStoredValues(Context $context, string $key, ?EditSnapshot $snapshot): bool
    {
        // After a save, the form shows what it loads again.
        return $this->openedFrom !== null && $snapshot !== null && $context->request->attributes->get('filament.savedForm') !== $key;
    }

    /** @param array<string, mixed> | null $filled */
    protected function initialState(Context $context, string $key, ?EditSnapshot $snapshot = null, ?FormState $shape = null, ?array $filled = null): FormState
    {
        if ($this->isDisplayForm()) {
            $this->formHook?->__invoke('mutateFormDataBeforeFill', $context);
        }

        $persistence = $this->getPersistence($context);
        $filled ??= $persistence?->load($context, $snapshot, $shape) ?? ($this->fillUsing === null ? [] : ($this->evaluate($this->fillUsing, $context->at(new FormState)) ?? []));
        $state = new FormState;

        if ($snapshot !== null && $persistence === null) {
            $subjectKey = $this->getSubjectKey($context);

            if ($subjectKey === null || trim($subjectKey) === '') {
                throw new LogicException('A protected manual form requires a nonempty subject key.');
            }
            $snapshot->subject($subjectKey);
        }

        if ($shape !== null) {
            foreach ($this->tree($context, $shape, $key)->fields() as $entry) {
                if (! $entry->isCollectionField() && ! array_any($entry->getStateAncestors(), static fn (ResolvedComponent $ancestor): bool => $ancestor->isCollectionField()) && ! Arr::has($filled, $entry->path)) {
                    Arr::set($filled, $entry->path, $shape->get($entry->path));
                }
            }
        }
        $this->complete($context, $state, $key, $filled, true, snapshot: $snapshot);

        return $state;
    }

    /** @return array<string, array<string, mixed>> */
    protected function renderOwnSurfaces(Context $context, FormState $state, Tree $tree): array
    {
        return $this->renderSurfaces($context->at(clone $state)
            ->withExpressionValues(static fn (string $path): mixed => $tree->expressionValue($context, $state, $path)));
    }

    /**
     * @param  array<array-key, mixed> | Closure(string, ?Field=, bool=): array{bool, mixed, writtenItems?: array<array-key, array{}>, argument?: FormState}  $source
     * @param  array<string, mixed>  $defaults
     * @param  array<string, true>  $restore
     */
    protected function complete(Context $context, FormState $state, string $key, array | Closure $source = [], bool $convert = false, bool $isBrowserInput = false, array &$defaults = [], ?Closure $convertProtected = null, array $restore = [], ?EditSnapshot $snapshot = null): void
    {
        $filled = [];
        $filledItems = [];
        $argumentFields = [];
        $attributeCollections = [];
        $defaultCollections = [];
        $fixedItemCounts = [];
        $itemSources = new FormState;
        $display = $convert ? $context->getSubjectScope()?->display : null;
        $editsDraft = $convert && $this->getSchema()->editsDraft;

        for ($pass = 0; $pass < 32; $pass++) {
            $tree = $this->tree($context, $state, $key, isBrowserInput: $isBrowserInput, filledCollections: $convert ? [] : $filled, fixedItemCounts: $fixedItemCounts);
            $itemCount = $tree->getItemCount();
            $missing = [];
            $relationships = [];
            $replaced = [];
            $reprojected = false;
            $invalidCollection = false;
            $pendingFixedRows = false;

            // A field inside a fixed row can replace a provisional repeater with a select.
            $fixedItemCounts = [];

            if (! $convert && $tree->getCollectionPaths() !== []) {
                foreach ($tree->fields() as $entry) {
                    if ($entry->isFromDynamicSchema()) {
                        continue;
                    }

                    if ($entry->isCollectionField()) {
                        $fixedItemCounts[$entry->path] = 0;
                    }

                    if (! $state->has($entry->path) && ($entry->isCollectionField() || array_any($entry->ancestors, static fn (ResolvedComponent $ancestor): bool => $ancestor->component instanceof Item))) {
                        $pendingFixedRows = true;
                    }
                }
            }

            foreach ($tree->fieldsForFill(preferCollections: ! $convert) as $entry) {
                if ($pendingFixedRows && $entry->isCollectionField() && ! isset($fixedItemCounts[$entry->path]) && ! $state->has($entry->path)) {
                    continue;
                }

                if ($replaced !== [] && $this->hasAncestorPath($replaced, $entry->path)) {
                    // Resolve children again after replacing their parent's rows.
                    unset($filled[$entry->path], $filledItems[$entry->path], $argumentFields[$entry->path], $attributeCollections[$entry->path], $defaults[$entry->path], $defaultCollections[$entry->path]);

                    continue;
                }

                /** @var Field $field */
                $field = $entry->component;
                $fromFill = $filledItems !== [] && $this->hasAncestorPath($filledItems, $entry->path);
                $filling = $convert || $fromFill;
                $argument = $argumentFields[$entry->path] ?? null;

                // A later schema pass can reveal a relationship where a plain repeater already supplied a value.
                if (isset($attributeCollections[$entry->path]) && $field->getRelationship() !== null) {
                    $replaced[$entry->path] = true;
                    unset($filledItems[$entry->path], $attributeCollections[$entry->path], $defaults[$entry->path], $defaultCollections[$entry->path]);
                } elseif ($argument !== null && $field->getItemSchema() === null) {
                    // A sibling can change how the same field converts its stored value, e.g. a multiple select.
                    $value = $field->toBrowser($entry->context($context, $state), $argument['value']);
                    $field->validateBrowserState($entry->path, $value);
                    $argumentFields[$entry->path]['rows'] = null;

                    if ($state->get($entry->path) !== $value) {
                        $state->set($entry->path, $value);
                        $reprojected = true;
                    }

                    continue;
                } elseif ($argument === null && ($filling ? isset($filled[$entry->path]) : $state->has($entry->path))) {
                    if ($filling || ! isset($filled[$entry->path]) || $filled[$entry->path] === $entry->isCollectionField()) {
                        continue;
                    }

                    // Re-read a list as row keys or selected values, using the new field's own default if absent.
                    unset($defaults[$entry->path], $defaultCollections[$entry->path], $filledItems[$entry->path], $attributeCollections[$entry->path]);
                }

                // Place source values first, so defaults can read later filled fields.
                $provided = [];

                if ($filling && isset($replaced[$entry->path])) {
                    $has = false;
                    $value = null;
                } elseif ($display !== null && ($sourceDisplay = $entry->subject?->display) !== null && (! $fromFill || $sourceDisplay !== $display)) {
                    [$has, $value] = $sourceDisplay->fieldValue($entry->context($context, $state), $entry);
                } elseif ($fromFill && is_array($source) && array_key_exists($entry->path, $source)) {
                    // A dotted prefill overrides one existing item field without replacing the collection.
                    $has = true;
                    $value = $source[$entry->path];
                } elseif ($fromFill) {
                    // A hook can write one field before the browser has ever seen its row.
                    $provided = $isBrowserInput && $source instanceof Closure ? $source($entry->path, $field, true) : [false, null];
                    [$has, $value] = $provided;

                    if ($has) {
                        $filling = false;
                    } else {
                        $has = $itemSources->has($entry->path);
                        $value = $itemSources->get($entry->path);
                    }
                } elseif ($argument !== null) {
                    $has = true;
                    $value = $argument['value'];
                } elseif ($source instanceof Closure) {
                    $provided = $source($entry->path, $field);
                    [$has, $value] = $provided;
                } else {
                    $has = Arr::has($source, $entry->path);
                    $value = Arr::get($source, $entry->path);
                }

                if (isset($provided['argument'])) {
                    $argument = $argumentFields[$entry->path] = ['source' => $provided['argument'], 'value' => $value, 'rows' => null];
                }

                if ($argument !== null && $entry->isCollectionField()) {
                    $rows = $value === null || (is_array($value) && ($field->getMapItem() !== null || array_is_list($value)))
                        ? $field->prepareItems($value ?? [])
                        : null;

                    if (! is_array($rows) || ! array_all($rows, static fn (mixed $row): bool => is_array($row) && ($row === [] || ! array_is_list($row)))) {
                        // A sibling may still replace this repeater with a scalar field or a multiple select.
                        $invalidCollection = true;

                        continue;
                    }

                    if ($argument['rows'] === $rows) {
                        continue;
                    }

                    // Expose only row keys to siblings. Each declared child reads its own edit.
                    $argument['source']->set($entry->path, $rows);
                    $argumentFields[$entry->path]['rows'] = $rows;
                    $replaced[$entry->path] = true;
                    $value = array_map(strval(...), array_keys($rows));
                }

                if ($entry->isCollectionField() && ($filled[$entry->path] ?? true) && is_array($previous = $state->get($entry->path))) {
                    $itemCount -= count($previous);
                }

                if (! $has && $this->persistence !== null) {
                    $hasRecordScope = $filling || $field->getItemSchema() === null || $field->getRelationship() !== null;

                    if ($hasRecordScope || isset($restore[$entry->path])) {
                        foreach (array_reverse($entry->getStateAncestors()) as $ancestor) {
                            if ($ancestor->isCollectionField()) {
                                $hasRecordScope = $ancestor->component->getRelationship() !== null;

                                break;
                            }
                        }
                    }

                    if ($hasRecordScope) {
                        if ($field->getRelationship() !== null) {
                            $relationships[count($missing)] = [$this->persistence, $entry, $provided['writtenItems'] ?? []];
                        } else {
                            $value = $this->persistence->loadField($context, $state, $entry, $has);
                        }
                        $filling = true;
                    }
                }

                if ($has) {
                    $state->set($entry->path, $value);
                }

                $missing[] = [$entry, $has, $value, $filling, $provided['writtenItems'] ?? []];
            }

            // Resolve item schemas after the collection's visibility can read all supplied siblings.
            foreach ($relationships as $index => [$persistence, $entry, $writtenItems]) {
                $value = $persistence->loadField($context, $state, $entry, $has, $snapshot);

                if ($has) {
                    $state->set($entry->path, $value);
                }

                $missing[$index] = [$entry, $has, $value, true, $writtenItems];
            }

            if ($missing === []) {
                if ($reprojected) {
                    continue;
                }

                if ($tree->itemLimitError !== null) {
                    throw $tree->itemLimitError;
                }

                abort_if($invalidCollection, 422);

                if ($convert) {
                    $changed = false;

                    foreach ($this->derivedValues($tree, $context, $state) as $path => $value) {
                        if ($state->get((string) $path) !== $value) {
                            if ($context->hasDynamicSurfaceSchema !== null) {
                                $state->dynamicInitialPaths[$path] = true;
                            }

                            $state->set((string) $path, $value);
                            $changed = true;
                        }
                    }

                    if ($changed) {
                        continue;
                    }
                }

                foreach ($defaultCollections as $path) {
                    $defaults[$path] = $state->get($path);
                }

                return;
            }

            // Supplied rows consume the same budget even when their field follows a default.
            $reserved = [];

            foreach ($missing as [$entry, $has, $value]) {
                if ($has && $entry->isCollectionField() && (is_array($value) || $value instanceof stdClass)) {
                    $reserved[$entry->path] = count((array) $value);
                    $itemCount += $reserved[$entry->path];
                }
            }

            foreach ($missing as [$entry, $has, $value, $filling, $writtenItems]) {
                /** @var Field $field */
                $field = $entry->component;
                $here = $entry->context($context, $state);
                $cachedDefault = ! $has && array_key_exists($entry->path, $defaults);

                // Opening arguments can influence a field or the entire row it was filled from.
                if ($convert && $context->hasDynamicSurfaceSchema !== null) {
                    if (! $has) {
                        $state->dynamicInitialPaths[$entry->path] = $context->hasDynamicSurfaceSchema || $entry->isFromDynamicSchema() || ! $field->hasConstantDefault();
                    } elseif ($field->hasFillCallback()) {
                        $state->dynamicInitialPaths[$entry->path] = true;
                    } elseif (is_array($source) && array_key_exists($entry->path, $source)) {
                        $state->dynamicInitialPaths[$entry->path] = false;
                    }
                }

                if (! $has) {
                    if ($entry->isCollectionField() && ! $cachedDefault) {
                        $here->checkDefaultItems = static fn (int $count) => $tree->checkItemCount($entry->path, $count, $itemCount);
                    }

                    $value = $cachedDefault ? $defaults[$entry->path] : ($defaults[$entry->path] = $field->getDefault($here));
                } elseif ($filling) {
                    if (! $editsDraft) {
                        $value = $field->fillValue($here, $value);
                    }
                } elseif (isset($argumentFields[$entry->path]) && $field->getItemSchema() === null) {
                    $value = $field->toBrowser($here, $value);
                    $field->validateBrowserState($entry->path, $value);
                } elseif ($field->getItemSchema() === null && $convertProtected !== null) {
                    $value = $convertProtected($entry->path, $field, $here, $value);
                } elseif ($field->getItemSchema() !== null) {
                    $value = Items::browser($value) + $writtenItems;

                    if (($identity = $field->getItemIdentity()) !== null && $source instanceof Closure) {
                        foreach (array_keys($value) as $itemKey) {
                            $value[$itemKey][$identity] = $source("{$entry->path}.{$itemKey}.{$identity}")[1];
                        }
                    }

                    if (($dataPath = $field->getItemDataPath()) !== '') {
                        $value = Items::skeleton($value, $identity, $dataPath);
                    }
                }

                $filled[$entry->path] = $entry->isCollectionField();

                if ($this->persistence !== null && $entry->isAttributeCollection()) {
                    $attributeCollections[$entry->path] = true;
                }

                if (($filling || ! $has) && ! $cachedDefault && $field->getItemSchema() !== null) {
                    $filledItems[$entry->path] = true;

                    if (! $has) {
                        $defaultCollections[$entry->path] = $entry->path;
                    }
                    $items = Items::keyed($value, $field->getItemDataPath()) + $writtenItems;

                    if ($isBrowserInput && $source instanceof Closure && $field->getRelationship() !== null && ($identity = $field->getItemIdentity()) !== null) {
                        foreach ($items as $itemKey => $item) {
                            [$written, $selector] = $source("{$entry->path}.{$itemKey}.{$identity}", null, true);

                            if ($written && $selector !== ($item[$identity] ?? null)) {
                                $items[$itemKey] = [$identity => $selector];
                            }
                        }
                    }

                    $itemSources->set($entry->path, $items);
                    $value = Items::skeleton($items, $field->getItemIdentity(), $field->getItemDataPath());
                }

                if ($entry->isCollectionField() && is_array($value)) {
                    $itemCount += count($value) - ($reserved[$entry->path] ?? 0);
                }
                $state->set($entry->path, $value);
            }

            foreach ($fixedItemCounts as $path => $_) {
                $fixedItemCounts[$path] = count((array) $state->get((string) $path));
            }
        }

        throw new LogicException("The components of form [{$key}] kept changing as their values filled in.");
    }

    /**
     * The components resolved for the state's values, with their fields by path. Resolving runs schema callbacks, so this resolves again only once the values change.
     *
     * @param  array<string, mixed>  $input
     * @param  array{array<array-key, mixed>, Tree, array<string, list<ResolvedComponent>>} | null  $memo
     * @return array{array<array-key, mixed>, Tree, array<string, list<ResolvedComponent>>}
     */
    protected function resolved(Context $context, FormState $state, string $key, array $input, ?array &$memo, ?Tree $tree = null): array
    {
        if ($memo === null || $memo[0] !== $state->all()) {
            if ($tree === null) {
                $tree = $this->tree($context, $state, $key);
                $this->validateBrowserState($tree, $state, $input);
            }

            $fields = [];

            foreach ($tree->fields() as $field) {
                $fields[$field->path][] = $field;
            }
            $memo = [$state->all(), $tree, $fields];
        }

        return $memo;
    }

    /** @return list<string> */
    protected function lockedPaths(Tree $tree, Context $context, FormState $state): array
    {
        $locked = [];

        foreach ($tree->fields() as $entry) {
            $path = $entry->path;
            $locked[$path] = ($locked[$path] ?? true) && ($entry->isServerHidden($context, $state) || $entry->isDisabled($context, $state));
        }

        return array_map(strval(...), array_keys(array_filter($locked)));
    }

    /** @return array<string, mixed> */
    private function derivedValues(Tree $tree, Context $context, FormState $state): array
    {
        $values = [];

        foreach ($tree->fields() as $entry) {
            /** @var Field $field */
            $field = $entry->component;

            if (! $field->hasDerivedState() || ! $entry->isDisabled($context, $state)) {
                continue;
            }

            $here = $entry->context($context, $state);

            if (! $field->isSubmittedWhenDisabled($here) || $field->isUpdateRestricted($here)) {
                continue;
            }

            $values[$entry->path] = $field->getDerivedState($here);
        }

        return $values;
    }

    /** @param array<string, mixed> $paths */
    private function hasAncestorPath(array $paths, string $path): bool
    {
        while (($separator = strrpos($path, '.')) !== false) {
            $path = substr($path, 0, $separator);

            if (array_key_exists($path, $paths)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> | FormState $input */
    protected function browserState(Context $context, string $key, array | FormState $input, ?FormState &$initial, bool $fromArgument = false): FormState
    {
        $isBrowserInput = is_array($input) || $input instanceof HookState;
        $locked = [];
        $restored = new FormState;
        $projected = new FormState;
        $loadedRoots = [];
        $previousPaths = [];
        $derived = [];

        for ($pass = 0; $pass < 32; $pass++) {
            $revealed = [];
            $state = new FormState;
            $argument = $fromArgument && is_array($input) ? new FormState($input) : null;

            // Read a field only when the schema declares it. A sibling's default may reveal a field a hook already set.
            $source = function (string $path, ?Field $field = null, bool $onlyWrites = false) use ($context, $input, $argument, $locked, $restored, $projected, $loadedRoots, $derived, &$revealed, $state): array {
                $isLocked = isset($locked[$path]) || $this->hasAncestorPath($locked, $path);

                if ($isLocked && $field?->hasDerivedState() && array_key_exists($path, $derived)) {
                    return [true, $derived[$path]];
                }

                $values = $isLocked ? $restored : $input;
                $inRevealedList = $revealed !== [] && $this->hasAncestorPath($revealed, $path);
                $wasWritten = $values instanceof HookState && $values->wasWritten($path, $revealed);

                $items = null;

                if ($values instanceof FormState && $field?->getItemSchema() !== null) {
                    // A sibling may still replace the repeater with a text input or a multiple select.
                    $list = $values->get($path);
                    $items = ($list === null || is_scalar($list) || Items::isKeyList($list))
                        ? Items::browser($list)
                        : Items::normalize($values, $path, $field);
                }

                if (
                    $values instanceof HookState && $items !== null &&
                    ($this->persistence === null || $field->getRelationship() !== null) &&
                    $values->isRevealedCollection($path, $wasWritten, $this->persistence !== null)
                ) {
                    [$has, $value] = $onlyWrites ? [false, null] : $values->retainedValue($path, $state, $revealed);
                    $revealed[$path] = Items::browser($value);
                    $writtenItems = $values->writtenItems($path, $items);

                    // A partial write cannot restore a removed row in a manual list.
                    if ($this->persistence === null && array_diff_key($writtenItems, $revealed[$path]) !== []) {
                        throw new EditConflict;
                    }

                    return [$has, $value, 'writtenItems' => $writtenItems];
                }

                // A whole item written without a selector represents a new record.
                if ($onlyWrites && $field === null && $inRevealedList && $wasWritten) {
                    return [true, $values->get($path)];
                }

                if ($onlyWrites && (! $inRevealedList || ! $wasWritten || ! $values->has($path))) {
                    return [false, null];
                }

                if ($values instanceof HookState && $inRevealedList && ! $wasWritten) {
                    return $values->retainedValue($path, $state, $revealed);
                }

                // Later siblings start from the last projection, while conversion keeps its original source.
                if ($isLocked && $field?->getItemSchema() === null && $restored->has($path) && $projected->has($path) && (isset($loadedRoots[$path]) || $this->hasAncestorPath($loadedRoots, $path))) {
                    return [true, $projected->get($path)];
                }

                if (is_array($values)) {
                    if ($argument !== null) {
                        return $argument->has($path) ? [true, $argument->get($path), 'argument' => $argument] : [false, null];
                    }

                    if ($field?->getItemIdentity() === 'type' && array_key_exists($path, $values)) {
                        // Only the key list, selectors and individual schema fields cross the wire, never whole items or their data.
                        $keys = $values[$path];
                        $items = Items::browser($keys);

                        if (($context->wireRequest->state->{$path} ?? null) instanceof stdClass || ! is_array($keys) || count($items) !== count($keys)) {
                            throw ValidationException::withMessages([$path => Localization::get('validation.list', ['attribute' => $path])]);
                        }

                        $dataPath = $field->getItemDataPath();

                        foreach (array_keys($items) as $key) {
                            $item = "{$path}.{$key}";
                            $type = $values[$item . '.type'] ?? null;

                            if (! is_string($type) || blank($type) || array_key_exists($item, $values) || ($dataPath !== '' && array_key_exists($item . '.' . $dataPath, $values))) {
                                throw ValidationException::withMessages([$item => Localization::get('validation.in', ['attribute' => $item])]);
                            }
                        }
                    }

                    if (isset($values[$path])) {
                        $field?->validateBrowserState($path, $values[$path]);
                    }

                    return [array_key_exists($path, $values), $values[$path] ?? null];
                }

                if (! $values->has($path)) {
                    if ($values instanceof HookState && $field !== null && $field->getItemSchema() === null) {
                        return $values->retainedValue($path, $state, $revealed);
                    }

                    return [false, null];
                }

                return [true, $items === null ? $values->get($path) : array_map(strval(...), array_keys($items))];
            };

            $passDefaults = [];
            $converted = false;
            $nextProjected = new FormState;
            $this->complete(
                $context,
                $state,
                $key,
                $source,
                isBrowserInput: $isBrowserInput,
                defaults: $passDefaults,
                convertProtected: function (string $path, Field $field, Context $here, mixed $value) use ($restored, $loadedRoots, $nextProjected, $derived, &$converted): mixed {
                    if ($field->hasDerivedState() && array_key_exists($path, $derived)) {
                        return $value;
                    }

                    if (! isset($loadedRoots[$path]) && ! $this->hasAncestorPath($loadedRoots, $path)) {
                        return $value;
                    }

                    $normalized = $field->toBrowser($here, $restored->get($path));
                    $converted = $converted || $normalized !== $value;
                    $nextProjected->set($path, $normalized);

                    return $normalized;
                },
            );

            $tree = $this->tree($context, $state, $key);
            $paths = $this->lockedPaths($tree, $context, $state);

            if ($paths === $previousPaths && ! $converted) {
                // Only derive from restored values. Rebuild defaults and protections that read the result.
                $nextDerived = $this->derivedValues($tree, $context, $state);

                if ($nextDerived === $derived) {
                    if (is_array($input) && ! $fromArgument) {
                        $this->validateBrowserState($tree, $state, $input);
                    }

                    return $state;
                }

                $derived = $nextDerived;
            }

            $initial ??= $this->initialState($context, $key);
            $previousPaths = $paths;
            $pathSet = array_fill_keys($paths, true);
            $projected = $nextProjected;
            $conversionSources = $restored;
            $restored = clone $state;
            $loadedRoots = [];
            $roots = [];
            $missing = [];

            foreach ($tree->fieldsForFill() as $entry) {
                if (! isset($pathSet[$entry->path])) {
                    continue;
                }

                if ($this->hasAncestorPath($roots, $entry->path)) {
                    continue;
                }

                $roots[$entry->path] = true;
                [$hasInitial, $initialValue] = $this->initialValue($initial, $restored, $entry);

                if (array_key_exists($entry->path, $derived) && $entry->component instanceof Field && $entry->component->hasDerivedState()) {
                    $restored->set($entry->path, $derived[$entry->path]);
                } elseif ($hasInitial) {
                    $restored->set($entry->path, $initialValue);
                    $loadedRoots[$entry->path] = true;
                } else {
                    $missing[] = $entry->path;
                }
            }

            if ($missing !== []) {
                // Fill missing protected subtrees together, without their browser descendants.
                $defaultState = new FormState;
                $fallbackSources = new FormState;
                $missingSet = array_fill_keys($missing, true);
                $current = $this->tree($context, $restored, $key);

                foreach ($current->fieldsForFill() as $entry) {
                    $path = $entry->path;
                    // Leave out this pass's editable defaults too, which may have read forged values, so they are computed again from the restored ones.
                    $isEditableDefault = (array_key_exists($path, $passDefaults) || $this->hasAncestorPath($passDefaults, $path)) && ! isset($roots[$path]) && ! $this->hasAncestorPath($roots, $path);

                    if (isset($missingSet[$path]) || $this->hasAncestorPath($missingSet, $path) || $isEditableDefault) {
                        continue;
                    }

                    /** @var Field $field */
                    $field = $entry->component;
                    $value = $restored->get($path);

                    if ($field->getItemSchema() === null && (isset($loadedRoots[$path]) || $this->hasAncestorPath($loadedRoots, $path)) && $restored->has($path)) {
                        $fallbackSources->set($path, $value);

                        continue;
                    }

                    $defaultState->set($path, $field->getItemSchema() === null ? $value : Items::skeleton(Items::keyed($value), $field->getItemIdentity(), $field->getItemDataPath()));
                }

                // Compute them again on every pass, as an earlier pass may have read values that were protected only later.
                $protectedDefaults = [];
                $this->complete(
                    $context,
                    $defaultState,
                    $key,
                    source: static function (string $path) use ($fallbackSources, $conversionSources, $nextProjected): array {
                        if (! $fallbackSources->has($path)) {
                            return [false, null];
                        }

                        $value = $fallbackSources->get($path);

                        return [true, $conversionSources->has($path) && $conversionSources->get($path) === $value && $nextProjected->has($path) ? $nextProjected->get($path) : $value];
                    },
                    defaults: $protectedDefaults,
                    convertProtected: static function (string $path, Field $field, Context $here, mixed $value) use ($fallbackSources, $nextProjected): mixed {
                        if (! $fallbackSources->has($path)) {
                            return $value;
                        }

                        $normalized = $field->toBrowser($here, $fallbackSources->get($path));
                        $nextProjected->set($path, $normalized);

                        return $normalized;
                    },
                    restore: $missingSet,
                );

                foreach ($missing as $path) {
                    $restored->set($path, $defaultState->get($path));
                }
            }

            $locked = [];
            $current = $this->tree($context, $restored, $key);

            foreach ($current->fields() as $entry) {
                $path = $entry->path;

                if (isset($pathSet[$path]) && ! $this->hasAncestorPath($locked, $path)) {
                    $locked[$path] = true;
                }
            }
        }

        if ($isBrowserInput) {
            throw ValidationException::withMessages(['state' => Localization::get('filament-forms::validation.form.protected_values')]);
        }

        throw new LogicException("The protected fields of form [{$key}] kept changing.");
    }

    /** @param array<string, mixed> $input */
    private function validateBrowserState(Tree $tree, FormState $state, array $input): void
    {
        // Siblings and hooks can change the field at a path that already holds a browser value.
        foreach ($tree->fields() as $entry) {
            if ($entry->component instanceof Field && isset($input[$entry->path]) && $state->get($entry->path) === $input[$entry->path]) {
                $entry->component->validateBrowserState($entry->path, $input[$entry->path]);
            }
        }
    }

    /** @return array{bool, mixed} */
    protected function initialValue(FormState $initial, FormState $state, ResolvedComponent $entry, bool $forValidation = false): array
    {
        $loaded = explode('.', $entry->path);

        foreach ($entry->getStateAncestors() as $ancestor) {
            if (! $ancestor->component instanceof Field || ($identity = $ancestor->component->getItemIdentity()) === null) {
                continue;
            }
            $index = substr_count($ancestor->path, '.') + 1;
            $prefix = implode('.', array_slice($loaded, 0, $index));
            $selector = $state->get($ancestor->path . '.' . $loaded[$index] . '.' . $identity);

            if ($selector === null) {
                return [false, null];
            }

            // A type selects the schema, not a record. Only the same key and type can retain a protected value.
            if ($identity === 'type') {
                if ($initial->get($prefix . '.' . $loaded[$index] . '.' . $identity) !== $selector) {
                    return [false, null];
                }

                continue;
            }

            $items = Items::keyed($initial->get($prefix));
            $matched = null;

            foreach ($items as $itemKey => $item) {
                $candidate = $item[$identity] ?? null;

                if ((is_string($selector) || is_int($selector)) && (is_string($candidate) || is_int($candidate)) && (string) $selector === (string) $candidate) {
                    $matched = (string) $itemKey;

                    break;
                }
            }

            if ($matched === null) {
                // A newly revealed relationship may have only a plain helper's rows at its initial path.
                // Its authorized items supply protected values when there are no initial selectors.
                if ($this->persistence !== null && $ancestor->component->getRelationship() !== null && ! array_any($items, static fn (array $item): bool => array_key_exists($identity, $item))) {
                    return [false, null];
                }

                throw ValidationException::withMessages([$entry->path => Localization::get('filament-forms::validation.invalid_identifier')]);
            }
            $loaded[$index] = $matched;
        }
        $loadedPath = implode('.', $loaded);

        if (! $initial->has($loadedPath)) {
            return [false, null];
        }

        if ($forValidation && $initial->isDynamicInitialPath($loadedPath)) {
            return [true, null];
        }

        return [true, $initial->get($loadedPath)];
    }

    /**
     * @param  UploadRequest | array{component: string, method: string, arguments: array<string, mixed>, state: array<string, mixed>, updated: list<string>, old: array<string, mixed>, loadedSchemas?: list<string>}  $request
     * @return ($request is UploadRequest ? Upload : array<string, mixed>)
     */
    public function call(Context $context, string $key, array | UploadRequest $request, bool $isDisabled = false, bool $readOnly = false, ?Closure $afterSubmit = null, bool $isMounted = false, bool $closeAfterSubmit = false): array | Upload
    {
        $context = $this->bindSubjectContext($context->at(new FormState)->withSubjectScope(null), $key);
        $initial = null;
        $input = $request instanceof UploadRequest ? $request->state : $request['state'];
        $refreshing = is_array($request) && $request['component'] === $key && $request['method'] === 'filament:refreshForm';

        if (is_array($request) && $request['component'] === $key && ($refreshing || $request['method'] === 'filament:authorizeForm')) {
            abort_unless($this->shouldProtectAgainstConflicts() && $context->getSubject() !== null, 404);
            $arguments = $request['arguments'];

            if (! $refreshing || isset($arguments['scope'])) {
                abort_unless($this->isRealtime($context), 404);
                $subscription = app(Realtime::class)->subscription($context, $this, $key);
                abort_unless(($arguments['scope'] ?? null) === $subscription['scope'], 404);

                if (! $refreshing) {
                    return ['result' => app(Realtime::class)->authorize($subscription['channel'], $arguments['socketId'] ?? null)];
                }
            }

            abort_unless(isset($context->wireRequest->editBaseline), 422);
        }

        if (is_array($request) && isset($context->wireRequest->editBaseline)) {
            if (! $this->shouldProtectAgainstConflicts()) {
                return ['result' => null, 'conflict' => ['fields' => [], 'reason' => 'reload']];
            }

            $context->editSnapshot = new EditSnapshot($context, $key);
            $context->editSnapshot->open($context->wireRequest->editBaseline, $request['state']);

            if ($context->editSnapshot->hasDifferentActor()) {
                return ['result' => null, 'conflict' => ['fields' => [], 'reason' => 'unavailable']];
            }
        }

        $isForm = is_array($request) && $request['component'] === $key && in_array($request['method'], ['submit', 'afterStateUpdated'], true);
        abort_if($isForm && $isDisabled, 403, Localization::get('filament-schemas::errors.disabled'));

        // Every field of a form that a disabled component encloses holds its initial value, whatever the browser sends.
        try {
            if ($refreshing && $context->editSnapshot !== null) {
                $snapshot = $context->editSnapshot;
                $only = null;

                if (isset($request['arguments']['only'])) {
                    $paths = $request['arguments']['only'];

                    if (! is_array($paths) || ! array_is_list($paths)) {
                        abort(422);
                    }

                    $only = [];

                    foreach ($paths as $path) {
                        if (! is_string($path) || blank($path)) {
                            abort(422);
                        }

                        $only[$path] = true;
                    }
                }

                $initial = $this->initialState($context, $key, $snapshot);
                $fresh = $initial;
                $freshTree = $this->tree($context, $fresh, $key);
                $snapshot->capture($context, $fresh, $freshTree);
                $draft = $isDisabled ? clone $fresh : $this->browserState($context, $key, $input, $initial);
                [$baseline, $draft] = $snapshot->refresh(
                    $context,
                    $fresh,
                    $draft,
                    fn (FormState $state): Tree => $this->tree($context, $state, $key),
                    fn (array $paths): FormState => $isDisabled ? $fresh : $this->browserState($context, $key, $snapshot->manualInput($freshTree->flat($context, $fresh, includeHidden: true), $paths), $initial),
                    $only,
                    $request['updated'],
                );
                $state = $this->persistence === null ? $draft : $this->browserState($context, $key, $draft, $initial);
                $tree = $this->tree($context, $state, $key, $isDisabled);

                return [
                    'result' => null,
                    'editBaseline' => $baseline,
                    'state' => (object) $tree->flat($context, $state),
                    'schema' => $tree->render($context, $state),
                    ...$this->layoutUpdate($context, $state, $tree),
                    'surfaces' => (object) $this->renderOwnSurfaces($context, $state, $tree),
                ];
            }

            $state = $isDisabled ? $this->initialState($context, $key) : $this->browserState($context, $key, $input, $initial);
            $restoreManual = null;

            if (is_array($request) && $context->editSnapshot !== null && $this->persistence === null && ! $isDisabled) {
                $restoreManual = $this->manualRestorer($context, $key, $context->editSnapshot, $request['updated'], $initial);
                $state = $restoreManual($state);
            }
        } catch (EditConflict) {
            return ['result' => null, 'conflict' => ['fields' => [], 'reason' => 'structure']];
        }

        // Uploads trust existing files the server fills, never values only the browser sent.
        // A mounted form's fill can read the browser's arguments and drafts, so it trusts nothing.
        if (! $isMounted) {
            $filled = $context;
            $context = $context->withFilledState(function () use ($filled, $key, &$initial): FormState {
                return $initial ??= $this->initialState($filled, $key);
            });
        }
        $tree = $this->tree($context, $state, $key, $isDisabled);

        if ($request instanceof UploadRequest) {
            return $request->resolve($tree->find($request->component), $context, $state, $isDisabled);
        }

        if ($request['method'] === 'filament:load') {
            return ['result' => $tree->load($request['component'], $context, $state, $request['arguments'])];
        }

        if ($request['method'] === 'filament:refresh') {
            return ['result' => $tree->refresh($request['component'], $context, $state, $request['arguments'])];
        }

        $entry = $isForm ? null : $this->methodOwner($tree, $context, $state, $key, $request['component']);
        $method = $entry?->component->getMethods()[$request['method']] ?? null;

        abort_unless($isForm || $method !== null, 404);
        abort_if($readOnly && ($isForm || ! $method?->isReading()), 403, Localization::get('filament-schemas::errors.read_only'));

        if (! $isForm) {
            if ($entry === null || $method === null || $entry->isHidden($context, $state) || ($isDisabled && $entry->component instanceof Action && $entry->component->doesRequireEnabledOwner())) {
                abort(404);
            }

            if (! $method->isWriting()) {
                abort_if((! $method->isReading() || $entry->isRecordAction()) && ($isDisabled || $entry->isDisabled($context, $state)), 403, Localization::get('filament-schemas::errors.disabled'));

                try {
                    return ActionResult::response($method->call($entry->context($context, $state), $request['arguments'], $entry->component));
                } catch (ActionInterrupted $interruption) {
                    return ['result' => null, ...$interruption->response($context->request)];
                }
            }

            abort_if($isDisabled || $entry->isDisabled($context, $state), 403, Localization::get('filament-schemas::errors.disabled'));
        }

        $itemIdentities = $entry?->getItemIdentities($state) ?? [];
        $actionMethod = in_array($request['method'], ['action', 'applySurface', 'validateParentForm'], true);
        $validating = $actionMethod && $entry?->component instanceof Action && $entry->component->shouldValidateParentForm();
        $before = clone $state;
        $updated = array_values(array_unique(array_reverse($request['updated'])));
        $updated = array_reverse($updated);
        $memo = null;
        [, , $fields] = $this->resolved($context, $state, $key, $input, $memo, $tree);
        $updated = array_values(array_filter($updated, static fn (string $path): bool => isset($fields[$path])));
        $hooked = 0;
        $collectionUpdated = false;
        $collectionHooked = false;

        foreach ($updated as $path) {
            foreach ($fields[$path] as $field) {
                $collectionUpdated = $collectionUpdated || $field->isCollectionField();

                foreach ([...$field->ancestors, $field] as $ancestor) {
                    if ($this->afterStateUpdated !== [] || $ancestor->component->getAfterStateUpdated() !== []) {
                        $hooked++;
                        $collectionHooked = $collectionHooked || $field->isCollectionField();

                        continue 3;
                    }
                }
            }
        }

        if ($hooked > static::MAX_HOOKED_CHANGES) {
            throw ValidationException::withMessages(['updated' => Localization::get('filament-forms::validation.form.too_many_changes')]);
        }

        if (($this->persistence !== null || $restoreManual !== null) && ($hooked > 0 || $method !== null)) {
            $state = new HookState($state->all(), $fields, $request['state']);
        }

        $bubbled = [];
        $laterUpdates = $hooked > 0 ? array_fill_keys($updated, true) : [];

        foreach ($hooked > 0 ? $updated : [] as $path) {
            unset($laterUpdates[$path]);

            // Resolve again only after a hook changed the values, as a hook may attach hooks to later paths.
            foreach ($this->resolved($context, $state, $key, $input, $memo)[2][$path] ?? [] as $field) {
                // A collection and its children can change together. Run its hook once during bubbling.
                if ($field->isCollectionField() || $field->isHidden($context, $state) || $field->isDisabled($context, $state)) {
                    continue;
                }

                if ($field->component->getAfterStateUpdated() !== []) {
                    /** @var Field $component */
                    $component = $field->component;
                    $old = $request['old'][$path] ?? null;

                    if ($old !== null) {
                        $component->validateBrowserState($path, $old);
                        $old = $component->toBrowser($field->context($context, $state), $old);
                    }

                    $here = $field->context($context, $state, true, $old);
                    $here->laterUpdates = $laterUpdates;
                    $component->callAfterStateUpdated($here);
                    unset($here);
                    $bubbled["direct:{$field->key}:{$field->path}"] = true;
                }
            }
        }

        $result = null;
        $changedComponent = null;
        $subjectsChanged = false;
        $actionResponse = [];
        $pendingUpdates = $updated;
        $settled = null;

        if ($method !== null) {
            $settlesUpdates = $method->settlesUpdates;

            if (($validating || $settlesUpdates) && $hooked > 0) {
                // A container hook can change both the values to validate and the action's availability.
                $this->bubble($context, $state, $key, $input, $updated, null, $memo, $bubbled, $request['component']);
                $pendingUpdates = [];

                try {
                    $settled = $this->settleWrites($context, $key, $state, $before, $initial, $restoreManual, $input);
                } catch (EditConflict) {
                    return ['result' => null, 'conflict' => ['fields' => [], 'reason' => 'structure']];
                }
                [$draft, $tree] = $settled;
                [, , $fields] = $this->resolved($context, $draft, $key, $input, $memo, $tree);
                $state = $state instanceof HookState ? new HookState($draft->all(), $fields, $request['state']) : clone $draft;
            }

            [, $methodTree] = $this->resolved($context, $state, $key, $input, $memo);
            $entry = $this->methodOwner($methodTree, $context, $state, $key, $request['component']);
            $method = $entry?->component->getMethods()[$request['method']] ?? null;

            if ($entry === null || ! $method?->isWriting() || $method->settlesUpdates !== $settlesUpdates || $entry->isHidden($context, $state)) {
                abort(404);
            }

            abort_if($actionMethod && $validating !== ($entry->component instanceof Action && $entry->component->shouldValidateParentForm()), 404);

            if ($entry->getItemIdentities($state) !== $itemIdentities) {
                throw ValidationException::withMessages(['arguments' => Localization::get('filament-forms::validation.items.stale_action')]);
            }
            abort_if($isDisabled || $entry->isDisabled($context, $state), 403, Localization::get('filament-schemas::errors.disabled'));
            $beforeMethod = clone $state;
            $writing = $entry->context($context, $state, true)->writingSubjects();

            if ($validating) {
                $parentData = new FormState;
                $actionResponse = $this->handleSubmit($context, $state, $key, $request['state'], $result, null, $initial, $parentData);
                $writing = $writing->withParentData($parentData->all());
            }

            if ($actionResponse !== []) {
                if ($request['method'] === 'applySurface') {
                    $result = new Submission(['result' => null, 'outcome' => 'halt']);
                } else {
                    $actionResponse['outcome'] = 'halt';
                }
            } else {
                $itemInput = $request['state'];
                $validatedPaths = null;
                $scopedFailure = null;
                $settleValidation = function (string $scope) use ($context, $state, $key, $methodTree, $beforeMethod, &$initial, $restoreManual, $itemInput): void {
                    if ($state->all() === $beforeMethod->all()) {
                        return;
                    }

                    if ($this->exceedsItemLimit($context, $key, $methodTree, $state)) {
                        $state->replaceWith($beforeMethod);

                        return;
                    }

                    [$draft] = $this->settleWrites($context, $key, $state, $beforeMethod, $initial, $restoreManual, $itemInput, $scope, $methodTree);
                    $state->replaceWith($draft);
                };
                $componentMoves = null;
                $writing->formComponentSaver = function (string $target) use ($context, $state, $key, $request, $settleValidation, &$initial, &$componentSave, &$componentMoves, &$actionResponse, &$validatedPaths): void {
                    if ($this->submitUsing === null && ($this->persistence === null || $context->getSubject() === null)) {
                        throw new LogicException('Saving a form component requires submitUsing() or an existing record.');
                    }

                    $scope = $key . '.' . $target;
                    $settleValidation($scope);
                    $componentMoves = new PendingUploadMoves(canStore: $this->persistence !== null || $this->fillUsing !== null);
                    $componentSave = $this->save($context, $state, $key, $request, $ignored, null, $initial, $scope, $componentMoves);

                    if (isset($componentSave['validatedPaths'])) {
                        $validatedPaths = [...($validatedPaths ?? []), ...$componentSave['validatedPaths']];
                    }

                    if (! isset($componentSave['savedPaths'])) {
                        $actionResponse = $componentSave;

                        throw new ActionInterrupted('halt', true);
                    }
                };
                $writing->schemaValidator = function (string $scope) use ($context, $state, $key, $itemInput, $methodTree, $entry, $settleValidation, &$initial, &$validatedPaths, &$scopedFailure): void {
                    if ($scope === '.' || str_starts_with($scope, './')) {
                        $scope = rtrim($entry->key . '.' . substr($scope, 2), '.');
                    }

                    $settleValidation($scope);
                    $ignored = null;
                    $response = $this->handleSubmit($context, $state, $key, $itemInput, $ignored, null, $initial, new FormState, scope: $scope, methodTree: $methodTree);

                    if (isset($response['conflict'])) {
                        throw new EditConflict;
                    }

                    $validatedPaths = [...($validatedPaths ?? []), ...($response['validatedPaths'] ?? [])];

                    if (isset($response['errors'])) {
                        $exception = ValidationException::withMessages((array) $response['errors']);
                        $scopedFailure = [$exception, $response];

                        throw $exception;
                    }
                };
                $writing = $writing->withItemStateResolver(function (string $path, bool $validate) use ($context, $state, $key, $itemInput, &$initial): array {
                    $values = new FormState;
                    $ignored = null;
                    $response = $this->handleSubmit($context, $state, $key, $itemInput, $ignored, null, $initial, $values, onlyPath: $path, validate: $validate);

                    if (isset($response['errors'])) {
                        throw ValidationException::withMessages((array) $response['errors']);
                    }
                    $item = $values->get($path);

                    return is_array($item) ? $item : [];
                });

                try {
                    $result = $method->call($writing, $request['arguments'], $entry->component);
                } catch (EditConflict) {
                    return ['result' => null, 'conflict' => ['fields' => [], 'reason' => 'structure']];
                } catch (ActionInterrupted $interruption) {
                    $actionResponse += $interruption->response($context->request);
                } catch (ValidationException $exception) {
                    if ($scopedFailure !== null && $scopedFailure[0] === $exception) {
                        $actionResponse = ['errors' => $scopedFailure[1]['errors']];
                        $validationDraft = $scopedFailure[1]['validationDraft'] ?? null;
                    } elseif ($exception instanceof InvalidItemArguments || ! ($entry->component instanceof Action) || $request['method'] !== 'action') {
                        throw $exception;
                    } else {
                        $actionResponse = $this->validationErrors($exception, []);
                    }
                } finally {
                    $componentMoves?->finish($context->request->attributes->get('filament.savedForm') === $key);
                }
            }

            if ($actionResponse !== [] || ($result instanceof Submission && ! $result->isAccepted())) {
                $state = $validationDraft ?? $beforeMethod;
            } else {
                $rollbackSubjects = $writing->publishSubjects($subjectsChanged);

                if ($this->exceedsItemLimit($context, $key, $methodTree, $state)) {
                    $state = $beforeMethod;
                    $rollbackSubjects();
                    $subjectsChanged = false;

                    if ($result instanceof Submission) {
                        if ($context->request->attributes->has('filament.savedForm')) {
                            throw new AfterSaveException('The form was saved but the change exceeds the owner form item limit.');
                        }

                        $context->request->attributes->remove('filament.appliedForm');
                        $result->reject(Localization::get('filament-forms::validation.form.item_limit_exceeded'));
                    } elseif ($result instanceof ActionResult) {
                        $result = $result->result;
                    }
                }
            }

            if ($state->all() !== $beforeMethod->all()) {
                $changedComponent = $entry;
            }

            if ($subjectsChanged) {
                // Components resolved for the replaced subjects may differ, even for the same values.
                $memo = null;
            }

            if (isset($parentData) && ! isset($componentSave)) {
                $actionResponse['errors'] ??= (object) [];
            }
        }

        if ($pendingUpdates !== [] || $changedComponent !== null) {
            $this->bubble($context, $state, $key, $input, $pendingUpdates, $changedComponent, $memo, $bubbled);
        }

        if (isset($componentSave['savedPaths']) && $context->request->attributes->get('filament.savedForm') === $key) {
            if ($this->refreshPageUsing !== null && ($this->refreshPageUsing)($context) !== null) {
                // Navigating after a section save would discard the rest of the draft.
                return ['result' => null, 'savedWithoutReload' => true];
            }

            $actionResponse += $componentSave;
            $savedPaths = $componentSave['savedPaths'];

            if ($this->persistence !== null || $this->fillUsing !== null) {
                if ($this->persistence === null && ! $context->getSubjectScope()?->revision) {
                    unset($context->subjects[$key]);
                }
                $context = $this->bindSubjectContext($context->at(new FormState)->withSubjectScope(null), $key);
                $previous = $context->editSnapshot;
                $snapshot = $previous === null ? null : new EditSnapshot($context, $key);
                $context->editSnapshot = $snapshot;
                $initial = $this->initialState($context, $key, $snapshot, $state);
                $state = new FormState($state->all());

                foreach ($savedPaths as $path) {
                    if ($initial->has($path)) {
                        $state->set($path, $initial->get($path));
                    }
                }

                if ($snapshot !== null) {
                    $freshTree = $this->tree($context, $initial, $key);
                    $snapshot->capture($context, $initial, $freshTree);
                    $actionResponse['editBaseline'] = $snapshot->seal($freshTree, $freshTree->flat($context, $initial), $previous, $savedPaths);
                    $context->editSnapshot = null;
                    $restoreManual = null;
                }
                $settled = null;
            }
        }

        $draftChanged = $changedComponent !== null || $subjectsChanged;

        if ($settled === null || $draftChanged) {
            // An action can change the input mode of an unchanged value, revealing more defaults.
            $convertUnchanged = $draftChanged && ($result instanceof Submission || ($entry?->component instanceof Action && $request['method'] === 'action'));

            try {
                $settled = $this->settleWrites($context, $key, $state, $convertUnchanged ? null : $before, $initial, $restoreManual, $input);
            } catch (EditConflict) {
                return ['result' => null, 'conflict' => ['fields' => [], 'reason' => 'structure']];
            }
        }
        [$state, $afterTree, $locked, $seen] = $settled;

        // Normalize outgoing browser edits without changing the input used for validation.
        $browserState = clone $state;
        $wireState = (array) ($context->wireRequest->state ?? $request['state']);

        foreach ($afterTree->fields() as $field) {
            // Never turn malformed keys into a shorter list that would delete persisted rows.
            if ($this->persistence !== null && $field->component->getRelationship() !== null && array_key_exists($field->path, $wireState)) {
                $keys = $wireState[$field->path];

                if (! is_array($keys) || count(Items::browser($keys)) !== count($keys)) {
                    throw ValidationException::withMessages([$field->path => Localization::get('filament-forms::validation.form.distinct_item_keys')]);
                }
            }

            if (isset($seen[$field->path]) || isset($locked[$field->path]) || $this->hasAncestorPath($locked, $field->path) || ! array_key_exists($field->path, $request['state'])) {
                continue;
            }

            /** @var Field $component */
            $component = $field->component;

            if ($component->getItemSchema() !== null) {
                continue;
            }

            $seen[$field->path] = true;
            $value = $component->toBrowser($field->context($context, $state), $state->get($field->path));
            $browserState->set($field->path, $value);
        }

        $afterTree = $this->tree($context, $browserState, $key);
        $response = [...ActionResult::response($result), ...$actionResponse];

        if (isset($validatedPaths)) {
            $response['validatedPaths'] = array_values(array_unique($validatedPaths));
        }
        $changes = [];
        $replaced = [];
        $flat = $afterTree->flat($context, $browserState);
        $serverValues = [];
        $selectionAvailabilityChanged = false;

        foreach ($afterTree->fields() as $entry) {
            if (! $entry->component instanceof Field) {
                continue;
            }

            if ($entry->component->hasDerivedState()) {
                $serverValues[$entry->path] = true;
            }

            // The read-only `null` marker needs the select's new props, even on a partial render.
            $sent = $request['state'][$entry->path] ?? null;
            $current = $flat[$entry->path] ?? null;

            if (
                ((is_array($sent) && $current === null) || ($sent === null && is_array($current)))
                && $entry->component->getAssociation() !== null
            ) {
                $selectionAvailabilityChanged = true;

                if ($current === null) {
                    $serverValues[$entry->path] = true;
                }
            }

            if (($identity = $entry->component->getItemIdentity()) === null) {
                continue;
            }

            foreach (Items::keyed($browserState->get($entry->path)) as $itemKey => $item) {
                $prefix = $entry->path . '.' . $itemKey . '.';

                if (($item[$identity] ?? null) !== ($request['state'][$prefix . $identity] ?? null)) {
                    $replaced[] = $prefix;
                }
            }
        }

        foreach ($flat as $path => $value) {
            if (! array_key_exists($path, $request['state']) || ($value !== $request['state'][$path] && (! isset($locked[$path]) || isset($serverValues[$path])))) {
                $changes[$path] = $value;
            }

            foreach ($replaced as $prefix) {
                if (str_starts_with($path, $prefix)) {
                    $changes[$path] = $value;

                    break;
                }
            }
        }

        if ($changes !== []) {
            $response['state'] = (object) $changes;
        }

        if ($isForm && $request['method'] === 'submit') {
            $errors = $this->save($context, $state, $key, $request, $result, $afterSubmit, $initial);

            if ($errors === []) {
                if ($isMounted || $this->submitActionUsing !== null) {
                    $response = [...$response, ...ActionResult::response($result)];
                }

                if ($this->refreshPageUsing !== null && ! isset($response['replacement'])) {
                    $success = $result instanceof ActionResult ? $result->success : [];
                    $redirect = $success['redirectUrl'] ?? ($this->refreshPageUsing)($context);

                    if ($redirect === false) {
                        return ['result' => null, 'savedWithoutReload' => true];
                    }

                    if ($redirect !== null) {
                        $response['actionSuccess'] = [...$success, 'redirectUrl' => $redirect];
                        $closeAfterSubmit = true;
                    }
                }

                // A successful edit can itself remove access. A closing editor needs no new draft.
                if ($closeAfterSubmit && $this->submitActionUsing !== null && $this->persistence !== null) {
                    return [
                        ...$response,
                        'submitted' => ['state' => (object) [], 'schema' => []],
                        ...$this->layoutUpdate($context, $browserState, $afterTree, rendered: []),
                    ];
                }

                // A manual saver may either publish the saved subject or let the resolver read it back.
                if ($this->shouldProtectAgainstConflicts() && $this->persistence === null) {
                    if (! $context->getSubjectScope()?->revision) {
                        unset($context->subjects[$key]);
                    }
                } else {
                    $context->editSnapshot = null;
                }
                $reloadAfterSubmit = ! $isMounted || $this->persistence !== null || $this->shouldProtectAgainstConflicts();
                $rendered = $reloadAfterSubmit ? $this->render($context, $key, withLocalItems: false) : [
                    'props' => ['state' => (object) $afterTree->flat($context, $browserState)],
                    'schema' => $afterTree->render($context, $browserState),
                ];
                $response['submitted'] = ['state' => $rendered['props']['state'], 'schema' => $rendered['schema']];

                if (isset($rendered['props']['editBaseline'])) {
                    $response['submitted']['editBaseline'] = $rendered['props']['editBaseline'];
                }

                if (isset($rendered['props']['realtime'])) {
                    $response['submitted']['realtime'] = $rendered['props']['realtime'];
                }
                $response += $this->layoutUpdate($context, $browserState, $afterTree, $reloadAfterSubmit ? $rendered : null);
                $surfaces = $reloadAfterSubmit ? ($rendered['surfaces'] ?? (object) []) : (object) $this->renderOwnSurfaces($context, $browserState, $afterTree);

                if (get_object_vars($surfaces) !== []) {
                    $response['surfaces'] = $surfaces;
                }

                return $response;
            }

            if (is_array($errors['conflict'] ?? null) && isset($errors['conflict']['reason'])) {
                return ['result' => null, ...$errors];
            }
            $response += $errors;
        }

        if ($this->persistence !== null && $context->editSnapshot !== null && $context->getSubject() !== null) {
            $extended = $context->editSnapshot->extend($browserState, $afterTree, function (EditSnapshot $snapshot) use ($context, $key, $browserState): void {
                $fresh = $this->initialState($context, $key, $snapshot, $browserState);
                $snapshot->capture($context, $fresh, $this->tree($context, $fresh, $key));
            });

            if ($extended !== null) {
                $response['editBaseline'] = $extended;
            }
        }

        if (($surfaces = $this->renderOwnSurfaces($context, $browserState, $afterTree)) !== []) {
            $response['surfaces'] = (object) $surfaces;
        }

        $forceFullRender = ($isForm && $request['method'] === 'afterStateUpdated' && ($request['arguments']['render'] ?? false) === true)
            || $selectionAvailabilityChanged || $subjectsChanged || $result instanceof Submission || $collectionHooked || ($method !== null && $tree->hasDisplayItems())
            || ($collectionUpdated && ($tree->hasDisplayItems() || $afterTree->hasDisplayItems()));

        return [...$response, ...$this->renderAfter($context, $browserState, $key, $updated, $method !== null ? $request['component'] : null, $forceFullRender, $request['loadedSchemas'] ?? [])];
    }

    /**
     * @param  list<string>  $pending
     * @return Closure(FormState, ?HookState=): FormState
     */
    private function manualRestorer(Context $context, string $key, EditSnapshot $snapshot, array $pending, ?FormState &$initial): Closure
    {
        $restored = [];
        $filled = null;

        // Restoring a value may reveal another field. Fill once and restore each path at most once, including after hooks.
        return function (FormState $draft, ?HookState $written = null) use ($context, $key, $snapshot, $pending, &$initial, &$filled, &$restored): FormState {
            while ($missing = $snapshot->missingManualValues($context, $this->tree($context, $draft, $key), $draft, $pending, $restored, $written)) {
                if ($filled === null || $initial === null) {
                    $initial = $this->initialState($context, $key, $snapshot);
                    $tree = $this->tree($context, $initial, $key);
                    $snapshot->capture($context, $initial, $tree);
                    $filled = $tree->flat($context, $initial, includeHidden: true);
                }

                $restored += $missing;
                $input = $snapshot->restoreManualValues($filled, $restored);

                if ($written !== null) {
                    foreach ($missing as $path => $_) {
                        $written->set($path, $initial->get($path));
                    }
                }

                $draft = $this->browserState($context, $key, $written ?? $input, $initial);
            }

            return $draft;
        };
    }

    private function exceedsItemLimit(Context $context, string $key, Tree $methodTree, FormState $state): bool
    {
        if ($methodTree->exceedsMaxItemsForProcessing($state)) {
            return true;
        }

        $tree = new Tree($this->getSchemaWithActions(), $context, $state, $key, maxItemsForProcessing: PHP_INT_MAX, persistenceOwner: $this->persistence === null ? null : $context->getSubjectScope());

        return $tree->getItemCount() > $this->getMaxItemsForProcessing($context);
    }

    /**
     * @param  (Closure(FormState, HookState): FormState)|null  $restoreManual
     * @param  array<string, mixed>  $input
     * @return array{FormState, Tree, array<string, true>, array<string, true>}
     */
    private function settleWrites(Context $context, string $key, FormState $written, ?FormState $before, ?FormState &$initial, ?Closure $restoreManual, array $input, ?string $scope = null, ?Tree $methodTree = null): array
    {
        // Keep writes separate from defaults: conversion can reveal fields or protect values that defaults read.
        $originals = [];

        for ($pass = 0; $pass < 32; $pass++) {
            // Hooks and methods cannot overwrite protected values or introduce unknown paths.
            $state = $this->browserState($context, $key, $written, $initial);

            if ($restoreManual !== null && $written instanceof HookState) {
                $state = $restoreManual($state, $written);
            }

            $tree = $this->tree($context, $state, $key);
            $this->validateBrowserState($tree, $state, $input);
            $locked = array_fill_keys($this->lockedPaths($tree, $context, $state), true);
            $converted = false;
            $seen = [];
            $fields = $tree->fields();

            // Convert a removed step's answers too, without overwriting protected values on surviving fields.
            if ($scope !== null && $tree->find($scope) === null && ($owner = $methodTree?->find($scope)) !== null) {
                $surviving = array_column($fields, null, 'path');

                foreach ($methodTree->fields() as $field) {
                    if (! isset($surviving[$field->path]) && in_array($owner, $field->ancestors, true) && $written->has($field->path)) {
                        $state->set($field->path, $written->get($field->path));
                        $fields[] = $field;
                    }
                }
            }

            foreach ($fields as $field) {
                $path = $field->path;

                if (isset($seen[$path]) || isset($locked[$path]) || $this->hasAncestorPath($locked, $path) || ! $written->has($path)) {
                    continue;
                }

                $current = $written->get($path);
                $original = array_key_exists($path, $originals) ? $originals[$path] : $current;

                if ($before?->has($path) && $original === $before->get($path)) {
                    continue;
                }

                /** @var Field $component */
                $component = $field->component;

                if ($component->getItemSchema() !== null) {
                    continue;
                }

                // A revealed relationship may have restored a different row at a helper's path.
                if ($written instanceof HookState && $current !== $state->get($path)) {
                    continue;
                }

                $seen[$path] = true;

                // Reconvert the original write when settings change, rather than a potentially lossy representation.
                $originals[$path] = $original;
                $value = $component->toBrowser($field->context($context, $state), $original);

                if ($value !== $state->get($path)) {
                    $written->set($path, $value);
                    $state->set($path, $value);
                    $converted = true;
                }
            }

            if (! $converted) {
                return [$state, $tree, $locked, $seen];
            }
        }

        throw new LogicException("The values of form [{$key}] kept changing as they converted to browser representation.");
    }

    protected function methodOwner(Tree $tree, Context $context, FormState $state, string $key, string $component): ?ResolvedComponent
    {
        if ($component !== $key) {
            return $tree->findMethodOwner($component, $context, $state);
        }

        $entry = app(ResolvedComponent::class, ['component' => $this, 'key' => $key, 'parentKey' => '', 'path' => '', 'container' => '', 'ancestors' => [], 'location' => '', 'tree' => $tree]);
        $entry->subject = $context->getSubjectScope();

        return $entry;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $updated
     * @param  array{array<array-key, mixed>, Tree, array<string, list<ResolvedComponent>>} | null  $memo
     * @param  array<string, true>  $ran
     */
    protected function bubble(Context $context, FormState $state, string $key, array $input, array $updated, ?ResolvedComponent $changedComponent, ?array &$memo, array &$ran, ?string $pendingMethod = null): void
    {
        $limit = null;
        $changed = false;

        for ($runs = 0; ; $runs++) {
            [, $tree, $fields] = $this->resolved($context, $state, $key, $input, $memo);
            $chains = [];

            foreach ($updated as $path) {
                $start = 0;

                foreach ($fields[$path] ?? [] as $field) {
                    if (! $field->isHidden($context, $state) && ! $field->isDisabled($context, $state)) {
                        $chains[$path . ':' . $start++] = $field->isCollectionField()
                            ? [...$field->ancestors, $field]
                            : $field->ancestors;
                    }
                }
            }

            if ($changedComponent !== null && ($entry = $tree->survivingOwner($changedComponent))) {
                $chains['method'] = [...$entry->ancestors, $entry];
            }

            $changed = $changed || $chains !== [];

            if ($pendingMethod !== null && ($entry = $tree->find($pendingMethod))) {
                $chains['method'] = $entry->ancestors;
            }

            $pending = [];

            foreach ($chains as $change => $chain) {
                $chain = array_values(array_filter($chain, static fn (ResolvedComponent $entry): bool => $entry->component->getAfterStateUpdated() !== []));

                foreach ($chain as $level => $entry) {
                    $identity = $change . ':' . $level;

                    // A slot edit must not repeat its owner's direct hook. A writing method is a separate change.
                    if ($change !== 'method' && $entry->component instanceof Field && isset($ran["direct:{$entry->key}:{$entry->path}"])) {
                        continue;
                    }

                    // Before validation, record shared ancestors without scheduling any extra hooks.
                    if ($change === 'method' && $pendingMethod !== null && ! isset($pending[$entry->location])) {
                        continue;
                    }

                    if (! isset($ran[$identity])) {
                        $pending[$entry->location]['entry'] = $entry;
                        $pending[$entry->location]['identities'][] = $identity;
                    }
                }
            }

            if ($pending === []) {
                if ($changed && $this->afterStateUpdated !== [] && ! isset($ran['form'])) {
                    $ran['form'] = true;
                    $this->callAfterStateUpdated($context->withoutItem()->at($state));
                }

                return;
            }

            $limit ??= count($pending) + 32;

            if ($runs >= $limit) {
                throw new LogicException("The components of form [{$key}] kept changing as their hooks ran.");
            }

            uasort($pending, static fn (array $first, array $second): int => count($second['entry']->ancestors) <=> count($first['entry']->ancestors));
            $next = reset($pending);

            foreach ($next['identities'] as $identity) {
                $ran[$identity] = true;
            }

            $entry = $next['entry'];

            if (! $entry->isHidden($context, $state) && ! $entry->isDisabled($context, $state)) {
                $entry->component->callAfterStateUpdated($entry->context($context, $state, true));
            }
        }
    }

    /**
     * @param-out FormState $initial
     *
     * @return array<string, mixed>
     */
    private function compareEdit(Context $context, string $key, FormState $merged, ?FormState &$initial, ?string $scope = null): array
    {
        $snapshot = new EditSnapshot($context, $key, locking: true);
        $context->editSnapshot = $snapshot;
        $initial = $this->initialState($context, $key, $snapshot);
        $snapshot->capture($context, $initial, $this->tree($context, $initial, $key));
        $draftTree = $this->tree($context, $merged, $key);
        $fresh = $initial;

        if ($this->persistence !== null && $snapshot->needsShape($draftTree, $merged)) {
            $snapshot = new EditSnapshot($context, $key, locking: true);
            $context->editSnapshot = $snapshot;
            $fresh = $this->initialState($context, $key, $snapshot, $merged);
            $snapshot->capture($context, $fresh, $this->tree($context, $fresh, $key));
        }

        try {
            return $snapshot->reconcile($context, $fresh, $merged, $draftTree, fn (): Tree => $this->tree($context, $merged, $key), $scope);
        } catch (EditConflict) {
            return ['fields' => [], 'reason' => 'structure'];
        }
    }

    /**
     * @param  array{state: array<string, mixed>, arguments: array<string, mixed>}  $request
     * @return SubmissionResponse | array{outcome: string, message?: string, requestId?: string}
     */
    private function save(Context $context, FormState $state, string $key, array $request, mixed &$result, ?Closure $afterSubmit, ?FormState &$initial, ?string $scope = null, ?PendingUploadMoves $moves = null): array
    {
        $moves ??= new PendingUploadMoves;
        $mayHaveSaved = false;

        try {
            $persistence = $this->getPersistence($context);
            $protected = $this->shouldProtectAgainstConflicts() && $context->getSubject() !== null;

            if (! $protected && isset($context->wireRequest->editBaseline)) {
                return ['conflict' => ['fields' => [], 'reason' => 'reload']];
            }

            $handoff = null;
            /** @return SubmissionResponse */
            $submit = function () use ($context, $state, $key, $request, &$result, $afterSubmit, $moves, &$initial, &$handoff, $protected, $scope): array {
                $merged = $state;

                if ($protected) {
                    $context = clone $context;
                    $merged = clone $state;
                    $conflict = $this->compareEdit($context, $key, $merged, $initial, $scope);

                    if ($conflict !== []) {
                        return ['conflict' => $conflict];
                    }
                    $merged = $this->browserState($context, $key, $merged, $initial);
                }

                try {
                    return $this->handleSubmit($context, $merged, $key, $request['state'], $result, $afterSubmit, $initial, arguments: $request['arguments'], moves: $moves, handoff: $handoff, scope: $scope);
                } catch (EditConflict $exception) {
                    if (! $protected || $this->persistence !== null) {
                        throw $exception;
                    }

                    // Compare the draft again without replaying the handler.
                    unset($context->subjects[$key]);
                    $fresh = $this->bindSubjectContext($context->at(new FormState)->withSubjectScope(null), $key);

                    return ['conflict' => $this->compareEdit($fresh, $key, clone $state, $initial, $scope) ?: ['fields' => []]];
                }
            };
            $errors = $protected && $persistence !== null ? $persistence->edit($context, $submit) : $submit();

            if ($protected && $handoff !== null) {
                try {
                    $handoff();
                } catch (ActionInterrupted | ValidationException $exception) {
                    throw new AfterSaveException("Form [{$key}] was saved but its handoff was rejected.", previous: $exception);
                }
            }

            return $errors;
        } catch (ActionInterrupted $interruption) {
            // The record may exist, so keep the files it could reference.
            $mayHaveSaved = $interruption->outcome === 'unknown';

            return $interruption->response($context->request);
        } catch (AfterSaveException $exception) {
            $context->request->attributes->set('filament.savedForm', $key);

            throw $exception;
        } finally {
            if ($scope === null) {
                $moves->finish($mayHaveSaved || $context->request->attributes->get('filament.savedForm') === $key);
            }
        }
    }

    /**
     * With `$validateOnly`, fills it with the submitted values instead of submitting. `$onlyPath` limits the fields to those
     * under one path, and `$validate` false skips their rules. A component `$scope` checks the component and its
     * descendants against the full draft. A scoped validation without a save stops before submission transformations.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $arguments
     * @return SubmissionResponse
     */
    protected function handleSubmit(Context $context, FormState $state, string $key, array $input, mixed &$result, ?Closure $afterSubmit, ?FormState &$initial, ?FormState $validateOnly = null, array $arguments = [], ?string $onlyPath = null, bool $validate = true, ?PendingUploadMoves $moves = null, ?Closure &$handoff = null, ?string $scope = null, ?Tree $methodTree = null): array
    {
        $wireState = (array) ($context->wireRequest->state ?? $input);

        if ($validateOnly === null) {
            $this->formHook?->__invoke('beforeFormValidated', $context->at($state));
        }

        $tree = $this->tree($context, $state, $key);

        // A hook can remove its own scope. Validate its original fields against the updated draft.
        if ($scope !== null && $tree->find($scope) === null && $methodTree !== null) {
            $tree = $methodTree;
        }

        if ($context->editSnapshot?->changesMapping($state, $tree)) {
            return ['conflict' => ['fields' => [], 'reason' => 'structure']];
        }
        $locked = array_fill_keys($this->lockedPaths($tree, $context, $state), true);
        $values = $validateOnly ?? new FormState;
        $errors = [];
        $submitted = [];
        $validationValues = new FormState;
        $fields = [];
        // Rules read a field with items as callbacks do, when they read another shape, even when it isn't validated.
        $ruleValues = [];
        $recordRuleValue = static function (Field $field, string $path, mixed $value) use (&$ruleValues): void {
            if (($field->getItemSchema() !== null) && (($ruleValue = $field->getCallbackState($value)) !== $value)) {
                $ruleValues[$path] = $ruleValue;
            }
        };
        $skipped = [];
        $excluded = [];
        $leftOut = [];
        $unvalidated = [];
        $itemPaths = [];
        $mapPaths = [];
        $itemIdentities = [];
        $outsideItem = [];
        $owner = $scope === null ? null : ($tree->find($scope) ?? abort(404));
        $validatedPaths = [];

        if ($owner !== null && $validateOnly === null) {
            abort_if(array_any($owner->getStateAncestors(), static fn (ResolvedComponent $ancestor): bool => $ancestor->isCollectionField()), 422);
        }

        foreach ($tree->fields() as $entry) {
            /** @var Field $field */
            $field = $entry->component;

            if ($onlyPath !== null && ! str_starts_with($entry->path, $onlyPath . '.')) {
                $outsideItem[$entry->path] = $entry;

                continue;
            }

            if ($field->getItemSchema() !== null) {
                $itemPaths[$entry->path] = [];
            }
            $here = $entry->context($context, $state);

            $inScope = $owner === null || $owner === $entry || in_array($owner, $entry->ancestors, true);

            if ($owner !== null && $inScope && ! $entry->isServerHidden($context, $state)) {
                $validatedPaths[] = $entry->path;
            }

            // The form keeps the stored value, but a request that changes it is refused rather than ignored.
            // Compare with what the browser got: JSON, so a date or a whole float comes back as text or an
            // integer, and a collection's item keys.
            if ($inScope && ($field->getAttributeCase() !== null) && array_key_exists($entry->path, $input)
                && ($input[$entry->path] !== ($field->getItemSchema() === null
                    ? json_decode(json_encode($state->get($entry->path), JSON_THROW_ON_ERROR), true)
                    : array_map(strval(...), array_keys(Items::keyed($state->get($entry->path))))))
                && ($denial = $field->getAttributeUpdateResponse($here))->denied()) {
                $errors[$entry->path] = $denial->message() ?? Localization::get('filament-forms::validation.form.unauthorized');
                $skipped[$entry->location] = true;

                continue;
            }

            $hidden = $entry->isHidden($context, $state);
            $disabled = $entry->isDisabled($context, $state);
            $submitHidden = ! $hidden;
            $submitDisabled = ! $disabled;

            foreach ([...$entry->ancestors, $entry] as $ancestor) {
                if ($ancestor->component instanceof Field) {
                    $submitHidden = $submitHidden || $ancestor->component->isSubmittedWhenHidden($ancestor->context($context, $state));
                    $submitDisabled = $submitDisabled || $ancestor->component->isSubmittedWhenDisabled($ancestor->context($context, $state));
                }
            }

            if (array_any($entry->ancestors, static fn (ResolvedComponent $ancestor): bool => isset($skipped[$ancestor->location]))) {
                continue;
            }

            // Loading a relationship for display does not mean the browser submitted its rows.
            $absentRelationship = $this->persistence !== null && $field->getRelationship() !== null && ! array_key_exists($entry->path, $input);

            if (! $submitHidden || ! $submitDisabled || $absentRelationship) {
                $validationValues->set($entry->path, $state->get($entry->path));
                $recordRuleValue($field, $entry->path, $state->get($entry->path));
                $skipped[$entry->location] = true;

                continue;
            }

            // A field left out of the submission, by itself or with a field around it, may opt out of validation, and so do the fields inside one that does.
            $isLeftOut = array_any($entry->ancestors, static fn (ResolvedComponent $ancestor): bool => isset($leftOut[$ancestor->location])) || ! $field->isSubmitted($here);

            if ($isLeftOut) {
                $leftOut[$entry->location] = true;
            }

            if (array_any($entry->ancestors, static fn (ResolvedComponent $ancestor): bool => isset($unvalidated[$ancestor->location])) || ($isLeftOut && ! $field->isValidated($here))) {
                $unvalidated[$entry->location] = true;
            }

            $value = $field->normalizeState($here, $state->get($entry->path));
            $validationValues->set($entry->path, $value);

            if ($inScope) {
                $fields[] = [$entry, $value];
            }
            $recordRuleValue($field, $entry->path, $value);
        }

        // An item action compares against siblings without validating them or running their `submitUsing()` callbacks.
        $resolveDistinctSibling = static function (string $path, mixed $raw) use ($validationValues, $outsideItem, $context, $state): mixed {
            if ($validationValues->has($path)) {
                return $validationValues->get($path);
            }

            $entry = $outsideItem[$path] ?? null;

            return $entry?->component instanceof Field ? $entry->component->normalizeState($entry->context($context, $state), $raw) : $raw;
        };

        // A Builder dialog only updates the draft. The parent form checks against its own server fill.
        $resolveInitialValue = $this->getSchema()->editsDraft ? null : function (ResolvedComponent $entry) use ($context, $key, $state, &$initial): mixed {
            $initial ??= $this->initialState($context, $key);
            [$exists, $value] = $this->initialValue($initial, $state, $entry, forValidation: true);
            $field = $entry->component;

            return ! $exists && ! $context->hasDynamicSurfaceSchema && $field instanceof Field && $field->hasConstantDefault() && ! $entry->isFromDynamicSchema()
                ? $field->getDefault($entry->context($context, $state))
                : $value;
        };

        foreach ($fields as [$entry, $value]) {
            /** @var Field $field */
            $field = $entry->component;
            $here = $entry->context($context, $state);
            $here->resolveDistinctSibling = $resolveDistinctSibling;
            $here->resolveInitialValue = $resolveInitialValue === null ? null : static fn (): mixed => $resolveInitialValue($entry);
            $protected = isset($locked[$entry->path]);
            $wireValue = ! $protected && $value === ($input[$entry->path] ?? null) ? ($wireState[$entry->path] ?? null) : null;
            $submissionRules = ! $validate || isset($unvalidated[$entry->location]) || ($protected && isset($leftOut[$entry->location]))
                ? []
                : $field->getSubmissionRules($here, $wireValue);

            if ($validate && ($submissionRules !== [] || ((! $protected || $field->hasDerivedState()) && ! isset($unvalidated[$entry->location])))) {
                // Validate against the field's container, so rule field names resolve relative to it, as `Get` does.
                $name = $entry->container === '' ? $entry->path : substr($entry->path, strlen($entry->container) + 1);
                $data = $entry->container === '' ? $validationValues->all() : $validationValues->get($entry->container);
                $data = is_array($data) ? $data : [];
                Arr::set($data, $name, $value);

                foreach ($ruleValues as $path => $ruleValue) {
                    if (($entry->container === '') || str_starts_with($path, $entry->container . '.')) {
                        Arr::set($data, ($entry->container === '') ? $path : substr($path, strlen($entry->container) + 1), $ruleValue);
                    }
                }
                $attributes = [$name => $field->getValidationAttribute($here)];
                // A field that shows every failing rule's message runs all of them.
                $showsAllMessages = $field->shouldShowAllValidationMessages($here);
                $rules = [$name => static::resolveRulePaths([...($showsAllMessages ? [] : ['bail']), ...$submissionRules, ...$field->getRules($here)], $entry->container, $validationValues, $data, $attributes, $ruleValues)];

                // Each item's messages name the field.
                if (($nestedRules = $field->getNestedRecursiveValidationRules($here)) !== []) {
                    $attributes["{$name}.*"] = $attributes[$name];
                    $rules["{$name}.*"] = static::resolveRulePaths([...($showsAllMessages ? [] : ['bail']), ...$nestedRules], $entry->container, $validationValues, $data, $attributes, $ruleValues);
                }

                $validator = Validator::make($data, $rules, Arr::prependKeysWith($field->getValidationMessages($here), $name . '.'), $attributes);

                // Let Laravel expand conditional rules before moving exclusions ahead of required/type checks.
                $exclusions = [];
                $rules = [];

                foreach (Arr::wrap($validator->getRules()[$name]) as $rule) {
                    if (is_string($rule) && in_array(ValidationRuleParser::parse($rule)[0], ['Exclude', 'ExcludeIf', 'ExcludeUnless', 'ExcludeWith', 'ExcludeWithout'], true)) {
                        $exclusions[] = $rule;
                    } else {
                        $rules[] = $rule;
                    }
                }

                if ($exclusions !== []) {
                    $validator->setRules([$name => [...$exclusions, ...$rules], ...Arr::except($validator->getRules(), $name)]);
                }

                if ($validator->fails()) {
                    $failures = $validator->errors();
                    $errors[$entry->path] = $showsAllMessages
                        ? collect([...$failures->get($name), ...$failures->get("{$name}.*")])->flatten()->unique()->values()->all()
                        : (($failures->first($name) !== '') ? $failures->first($name) : $failures->first("{$name}.*"));

                    continue;
                }

                if (! Arr::has($validator->validated(), $name)) {
                    $excluded[$entry->location] = true;

                    continue;
                }
            }

            if (isset($leftOut[$entry->location])) {
                continue;
            }

            if (array_any($entry->ancestors, static fn (ResolvedComponent $ancestor): bool => isset($excluded[$ancestor->location]))) {
                continue;
            }

            $submitted[] = [$entry, $value];

            // A later repeater sharing this path may supply the row selectors.
            if ($field->getItemSchema() !== null) {
                $itemIdentities[$entry->path] ??= $field->getItemIdentity();
            }
        }

        $response = $owner === null ? [] : ['validatedPaths' => $validatedPaths];

        if ($owner !== null && $validateOnly !== null) {
            if ($errors !== []) {
                $response['errors'] = (object) $errors;

                // Keep fields revealed by a hook editable, unless the hook removed their scope.
                if ($tree !== $methodTree && ! $owner->isHidden($context, $state)) {
                    $response['validationDraft'] = clone $state;
                }
            }

            return $response;
        }

        if ($errors !== []) {
            return $response + ['errors' => (object) $errors];
        }

        if ($owner !== null) {
            $savedPaths = [];

            foreach ($submitted as [$entry]) {
                if (! array_any($entry->getStateAncestors(), static fn (ResolvedComponent $ancestor): bool => $ancestor->isCollectionField())) {
                    $savedPaths[] = $entry->path;
                }
            }
            $savedPaths = array_values(array_unique($savedPaths));
            abort_if($savedPaths === [], 422);
        }

        if ($afterSubmit !== null && $this->getSchema()->editsDraft) {
            // Keep nested item keys and pending uploads until the owning form submits.
            $values = $state;
            $submitted = [];
        }

        $collections = [];
        $submittedLocations = [];
        $isSubmitting = $validateOnly === null && ($this->submitUsing !== null || $this->submitActionUsing !== null || $this->persistence !== null);
        $receipt = null;

        // Replays must not transform values or store uploads a second time.
        if ($isSubmitting && $this->claimSubmissionUsing !== null) {
            $receipt = ($this->claimSubmissionUsing)($input, $arguments);

            if ($receipt === null) {
                return [];
            }
        }

        foreach ($submitted as [$entry, $value]) {
            if ($this->persistence !== null || $this->submitActionUsing !== null || $afterSubmit !== null) {
                // A participating field can come from a default rather than the request.
                $provided = array_key_exists($entry->path, $input);

                foreach ([...$entry->ancestors, $entry] as $owner) {
                    $submittedLocations[$owner->location] = $provided || ($submittedLocations[$owner->location] ?? false);
                }
            }

            /** @var Field $field */
            $field = $entry->component;

            if ($field->getItemSchema() !== null) {
                if (! isset($collections[$entry->path])) {
                    $values->set($entry->path, Items::skeleton(Items::keyed($value), $itemIdentities[$entry->path], $field->getItemDataPath()));
                }
                $collections[$entry->path][] = $entry;
            } else {
                $here = $entry->context($context, $state);
                $here->pendingUploadMoves = $isSubmitting ? $moves : null;
                $values->set($entry->path, $field->submitValue($here, $value));
            }
        }

        // Components can share a state path. Project its keyed rows to a list or map only once, after all descendants.
        foreach (array_reverse($collections) as $entries) {
            $path = $entries[0]->path;
            /** @var Field $field */
            $field = $entries[0]->component;
            $keyed = Items::keyed($values->get($path));

            foreach ($entries as $entry) {
                /** @var Field $collection */
                $collection = $entry->component;
                $keyed = array_filter($keyed, $collection->shouldSubmitItem(...));
            }
            $items = array_values($keyed);

            // A simple repeater's items each become the value of the one field they hold.
            if (($name = $field->getSimpleItem()) !== null) {
                $items = array_map(static fn (array $item): mixed => Arr::get($item, $name), $items);
            }
            $namedPaths = [];

            if (($mapItem = $field->getMapItem()) !== null) {
                [$keyName, $valueName] = $mapItem;
                $items = [];

                foreach ($keyed as $itemKey => $item) {
                    $mapKey = Arr::get($item, $keyName);

                    // An unvalidated key can hold anything.
                    if ((is_string($mapKey) && $mapKey !== '') || is_int($mapKey) || is_float($mapKey)) {
                        $items[(string) $mapKey] = Arr::get($item, $valueName);
                        $namedPaths[(string) $mapKey] = $itemKey . '.' . $valueName;
                    }
                }
            }
            $transformed = $items;
            $canMap = true;
            // Reordering a map keeps each value under its key.
            $isUnchanged = static fn (mixed $transformed): bool => ($transformed === $items)
                || (($mapItem !== null) && is_array($transformed) && (count($transformed) === count($items))
                    && array_all($items, static fn (mixed $value, string | int $key): bool => array_key_exists($key, $transformed) && ($transformed[$key] === $value)));

            foreach (array_reverse($entries) as $entry) {
                /** @var Field $field */
                $field = $entry->component;
                $transformed = $field->submitValue($entry->context($context, $state), $transformed);
                $canMap = $canMap && $field->getSimpleItem() === $name && $field->getMapItem() === $mapItem && $isUnchanged($transformed);
            }

            if ($transformed !== $items && $context->editSnapshot?->changesCheckedItems($entries[0], $state, $items, $transformed)) {
                return ['conflict' => ['fields' => [], 'reason' => 'structure']];
            }
            $values->set($path, $transformed);

            // A collection transform can reorder or replace items, even when the count stays the same.
            if ($canMap && $mapItem !== null) {
                $mapPaths[$path] = $namedPaths;
            } elseif ($canMap) {
                $itemPaths[$path] = array_map(static fn (string | int $key): string => (string) $key . ($name === null ? '' : '.' . $name), array_keys($keyed));
            }
        }

        if ($validateOnly !== null) {
            return [];
        }

        if ($context->editSnapshot?->conflictsWithSubmission($context, $state, $tree, $submittedLocations)) {
            return ['conflict' => ['fields' => [], 'reason' => 'structure']];
        }

        try {
            $writing = null;
            $submittedResult = null;

            if ($isSubmitting) {
                // The values already have their submitted shape.
                $writing = $context->withFormUploads($tree, $state)->at($values)->withCollectionFields(null)->writingSubjects();

                if ($this->submitActionUsing !== null) {
                    $this->formHook?->__invoke('afterFormValidated', $writing);
                    $submittedResult = ($this->submitActionUsing)($writing->withArguments($arguments, merge: true), $state, $tree, $submittedLocations, $receipt);
                } elseif ($this->persistence !== null) {
                    // The signed-in user submitted this form.
                    $this->getPersistence($writing)?->save($writing, $state, $tree, $submittedLocations, Change::make('panel')->performedBy(Context::currentUser()));
                } else {
                    $submittedResult = $this->evaluate($this->submitUsing, $writing->withArguments($arguments, merge: true), ['data' => $values->all()]);
                }
                $context->request->attributes->set('filament.savedForm', $key);
            }

            $handoff = function () use ($afterSubmit, &$result, $values, $submittedResult, $context, $key, $writing, $tree, $state, $submittedLocations, $scope): void {
                if ($scope === null && $this->submitActionUsing !== null && $submittedResult instanceof Closure) {
                    $submittedResult = $submittedResult();
                }

                if ($afterSubmit !== null) {
                    // An action that persists this form needs the same resolved fields that passed validation.
                    $save = static fn (ModelPersistence $persistence, Context $target) => $persistence->save($target->at($values)->withCollectionFields(null), $state, $tree, $submittedLocations);
                    $result = $afterSubmit($values->all(), $submittedResult, $save);
                    $context->request->attributes->set('filament.appliedForm', $key);
                } else {
                    $result = $submittedResult;
                }
                $rollback = $writing?->publishSubjects();

                if ($scope !== null) {
                    // The triggering action's `after()` hook can still roll back its transaction.
                    $connection = DB::getConnections()[DB::getDefaultConnection()] ?? null;

                    if ($connection instanceof Connection && $connection->transactionLevel() > 0) {
                        $connection->afterRollBack(static function () use ($context, $rollback): void {
                            $context->request->attributes->remove('filament.savedForm');
                            $rollback?->__invoke();
                        });
                    }
                }
            };

            if ($context->editSnapshot === null) {
                $handoff();
            }
        } catch (ActionInterrupted | ValidationException $exception) {
            if ($context->request->attributes->has('filament.savedForm')) {
                throw new AfterSaveException("Form [{$key}] was saved but its handoff was rejected.", previous: $exception);
            }

            // Only component methods map validation exceptions to draft field paths.
            if ($exception instanceof ActionInterrupted || $context->wireRequest === null) {
                throw $exception;
            }

            return $response + $this->validationErrors($exception, $itemPaths, $mapPaths);
        }

        return isset($savedPaths) ? $response + ['savedPaths' => $savedPaths] : [];
    }

    /**
     * @param  array<string, list<string>>  $itemPaths
     * @param  array<string, array<array-key, string>>  $mapPaths
     * @return array{errors?: object, formErrors?: list<string>}
     */
    private function validationErrors(ValidationException $exception, array $itemPaths, array $mapPaths = []): array
    {
        $messages = $exception->validator->errors();

        if ($exception->status !== 422 || $exception->getResponse() !== null || $messages->isEmpty()) {
            throw $exception;
        }

        $errors = [];
        $formErrors = [];

        foreach ($messages->keys() as $path) {
            $fieldPath = $this->submittedErrorPath((string) $path, $itemPaths, $mapPaths);

            if ($fieldPath === null) {
                $formErrors[] = $messages->first($path);
            } else {
                $errors[$fieldPath] = $messages->first($path);
            }
        }

        return [
            ...($errors === [] ? [] : ['errors' => (object) $errors]),
            ...($formErrors === [] ? [] : ['formErrors' => $formErrors]),
        ];
    }

    /**
     * @param  array<string, list<string>>  $itemPaths
     * @param  array<string, array<array-key, string>>  $mapPaths
     */
    private function submittedErrorPath(string $path, array $itemPaths, array $mapPaths): ?string
    {
        $resolved = '';
        $segments = explode('.', $path);

        foreach ($segments as $position => $segment) {
            if (isset($mapPaths[$resolved])) {
                // The rest of the path is one key, which can contain dots.
                $valuePath = $mapPaths[$resolved][implode('.', array_slice($segments, $position))] ?? null;

                return $valuePath === null ? null : $resolved . '.' . $valuePath;
            }

            if (isset($itemPaths[$resolved])) {
                $index = (int) $segment;

                if ((string) $index !== $segment || ! isset($itemPaths[$resolved][$index])) {
                    return null;
                }

                $segment = $itemPaths[$resolved][$index];
            }

            $resolved = $resolved === '' ? $segment : $resolved . '.' . $segment;
        }

        return $resolved;
    }

    /**
     * @param  array{schemaLayout?: Layout, columnSpan?: array<array-key, mixed>, columnStart?: array<array-key, mixed>, columnOrder?: array<array-key, mixed>, gridContainer?: true} | null  $rendered
     * @return array{schemaLayout?: Layout | null, gridPlacement?: array<string, mixed> | null}
     */
    private function layoutUpdate(Context $context, FormState $state, Tree $tree, ?array $rendered = null): array
    {
        $schema = $this->getSchema();
        $layout = $schema->hasDynamicLayout();
        $placement = $this->hasDynamicGridPlacement();

        if (! $layout && ! $placement) {
            return [];
        }

        // A refilled form already resolved its layout against the saved state, not the submitted draft.
        if ($rendered === null) {
            $settings = $context->at($state)->withExpressionValues(static fn (string $path): mixed => $tree->expressionValue($context, $state, $path));
            $rendered = [
                ...($placement ? $this->getGridProps($settings) : []),
                ...($layout ? $schema->getLayoutProps($settings, $this) : []),
            ];
        }

        return [
            ...($layout ? ['schemaLayout' => $rendered['schemaLayout'] ?? null] : []),
            ...($placement ? ['gridPlacement' => array_intersect_key($rendered, array_flip(['columnSpan', 'columnStart', 'columnOrder', 'gridContainer'])) ?: null] : []),
        ];
    }

    /**
     * @param  list<string>  $updated
     * @param  list<string>  $loadedSchemas
     * @return array<string, mixed>
     */
    protected function renderAfter(Context $context, FormState $state, string $key, array $updated, ?string $methodKey, bool $forceFullRender = false, array $loadedSchemas = []): array
    {
        if (! $forceFullRender && $updated === [] && $methodKey === null) {
            return [];
        }

        $tree = $this->tree($context, $state, $key);
        $targets = [];
        $full = $forceFullRender || $methodKey !== null;
        $methodEntry = $methodKey === null ? null : $tree->find($methodKey);
        $methodEntry?->revealLazyAncestors();

        if (! $forceFullRender && $methodEntry?->isCollectionField()) {
            // A dynamic schema can introduce a preview that wasn't present before the write.
            $full = $tree->hasDisplayItems();
            $targets[$methodEntry->key] = $methodEntry;

            foreach ([...$methodEntry->ancestors, $methodEntry] as $ancestor) {
                if ($ancestor->component->getAfterStateUpdated() !== [] || $this->afterStateUpdated !== []) {
                    $full = true;

                    break;
                }
            }
        }

        $loaded = array_fill_keys($loadedSchemas, true);

        foreach ($tree->fields() as $entry) {
            if (! in_array($entry->path, $updated, true)) {
                if ($loaded !== [] && ! $entry->isServerHidden($context, $state)) {
                    $entry->revealLazyAncestors($loaded);
                }

                continue;
            }

            // A full render must not replace the live control with a placeholder.
            $entry->revealLazyAncestors();

            /** @var Field $field */
            $field = $entry->component;
            $keys = $field->getComponentsToPartiallyRenderAfterStateUpdated($entry->context($context, $state));
            $full = $full || $keys === [];

            foreach ($keys as $target) {
                $relativeParent = substr($entry->parentKey, strlen($key) + 1);
                $target = $tree->find($key . '.' . FormState::relative($relativeParent, $target));

                if ($target?->component instanceof Item && $target->ancestors !== []) {
                    $owner = $target->ancestors[array_key_last($target->ancestors)];

                    // A schema callback may have removed the collection's previous headings.
                    if ($owner->component instanceof Field && ($owner->component->shouldRenderWithItem() || $owner->isFromDynamicSchema())) {
                        $target = ($owner->component->getKey() ?? '') !== '' ? $owner : null;
                    }
                }

                if ($target === null) {
                    $full = true;
                } else {
                    $targets[$target->key] = $target;
                }
            }
        }

        if ($full || $targets === []) {
            return ['schema' => $tree->render($context, $state), ...$this->layoutUpdate($context, $state, $tree)];
        }

        $nodes = [];

        foreach ($targets as $target) {
            $nodes[$target->key] = $tree->renderNode($target, $context, $state);
        }

        return ['nodes' => (object) $nodes];
    }

    /**
     * Rewrites rule paths that leave the field's container, such as `same:../email` or `required_if:/type,business`,
     * to keys holding the values they name, since each field validates against its container.
     *
     * @param  list<mixed>  $rules
     * @param  array<array-key, mixed>  $data
     * @param  array<string, string>  $attributes
     * @param  array<string, mixed>  $ruleValues  The values rules read for fields with items, by state path.
     * @return list<mixed>
     */
    protected static function resolveRulePaths(array $rules, string $container, FormState $values, array &$data, array &$attributes, array $ruleValues = []): array
    {
        foreach ($rules as $index => $rule) {
            if (! is_string($rule) || ! str_contains($rule, ':')) {
                continue;
            }

            [$ruleName, $parameters] = ValidationRuleParser::parse($rule);
            $parameters = is_array($parameters) ? array_map(static fn (mixed $parameter): string => is_scalar($parameter) ? (string) $parameter : '', $parameters) : [];
            $count = match ($ruleName) {
                'Same', 'Different', 'Gt', 'Gte', 'Lt', 'Lte', 'After', 'AfterOrEqual', 'Before', 'BeforeOrEqual', 'DateEquals', 'Confirmed',
                'RequiredIf', 'RequiredUnless', 'RequiredIfAccepted', 'RequiredIfDeclined', 'ProhibitedIf', 'ProhibitedUnless', 'ProhibitedIfAccepted', 'ProhibitedIfDeclined',
                'AcceptedIf', 'DeclinedIf', 'ExcludeIf', 'ExcludeUnless', 'MissingIf', 'MissingUnless', 'PresentIf', 'PresentUnless' => 1,
                'RequiredWith', 'RequiredWithAll', 'RequiredWithout', 'RequiredWithoutAll', 'Prohibits', 'PresentWith', 'PresentWithAll',
                'MissingWith', 'MissingWithAll', 'ExcludeWith', 'ExcludeWithout' => count($parameters),
                default => 0,
            };
            $isChanged = false;

            foreach (array_slice($parameters, 0, $count, preserve_keys: true) as $position => $path) {
                if (! (str_starts_with($path, '/') || str_starts_with($path, '../'))) {
                    continue;
                }

                $path = FormState::relative($container, $path);
                $key = '__filament_path_' . count($attributes);
                $data[$key] = array_key_exists($path, $ruleValues) ? $ruleValues[$path] : $values->get($path);
                $attributes[$key] = str_replace('_', ' ', Str::snake(Str::afterLast($path, '.')));
                $parameters[$position] = $key;
                $isChanged = true;
            }

            if ($isChanged) {
                $rules[$index] = Str::before($rule, ':') . ':' . implode(',', $parameters);
            }
        }

        return $rules;
    }
}
