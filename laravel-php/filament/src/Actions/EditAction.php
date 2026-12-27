<?php

namespace Filament\Actions;

use Closure;
use Filament\Actions\Concerns\SavesRecords;
use Filament\Context;
use Filament\Expression\Operand;
use Filament\Forms\Components\Form;
use Filament\Heroicon;
use Filament\Inspection;
use Filament\Localization;
use Filament\Persistence\ModelPersistence;
use Filament\Resources\Resource;
use Filament\Subject\SubjectScope;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;

class EditAction extends ResourceAction
{
    use SavesRecords;

    protected const string SUCCESS_TITLE_KEY = 'filament-actions::edit.single.notifications.saved.title';

    protected bool $requiresRecordLock = true;

    protected ?Closure $mutateRecordDataUsing = null;

    public static function getDefaultName(): string
    {
        return 'edit';
    }

    public static function make(?string $key = null): static
    {
        return parent::make($key ?? static::getDefaultName())->action(SaveRecord::class)
            ->label(static fn (): string => Localization::get('filament-actions::edit.single.label'))
            ->successNotificationTitle(static fn (): string => Localization::get(static::SUCCESS_TITLE_KEY));
    }

    public function mutateRecordDataUsing(?Closure $callback): static
    {
        $this->mutateRecordDataUsing = $callback;

        return $this;
    }

    /** @internal */
    public function ensureReceiptConfiguration(): void
    {
        // Both operations must start outside the edit comparison transaction.
        if ($this->approval !== null || $this->isRetryable()) {
            throw new LogicException('Edit actions cannot require approval or be retryable.');
        }
    }

    protected function inspectPolicy(Inspection $inspection): ?array
    {
        return $this->resource?->inspectAuthorization($inspection, 'update');
    }

    protected function resourceAuthorizationResponse(Resource $resource, ?Model $record): Response
    {
        if ($record === null || ! $resource->canView($record) || (method_exists($record, 'trashed') && $record->trashed())) {
            return Response::denyAsNotFound(Localization::get('filament-actions::edit.single.unavailable'));
        }

        return $resource->getEditAuthorizationResponse($record);
    }

    public function bindSubjectContext(Context $context, string $address): Context
    {
        $bound = parent::bindSubjectContext($context, $address);

        if ($this->subjectBinding === null && $context->getSubjectScope() === null) {
            return $bound;
        }

        $resource = $this->resource();
        $isRecordAction = $context->getResolvedComponent()?->isRecordAction();

        if ($isRecordAction && $bound->getSubjectScope()?->resource === $resource) {
            return $bound;
        }

        $model = $resource->getModel();
        $record = $bound->getSubject();

        if (! $record instanceof $model || ! $record->exists || ! Context::currentUser() || ! $resource->canViewAny()) {
            return $bound->withSubjectScope(null);
        }

        $key = $record->getKey();

        if (! is_int($key) && ! is_string($key)) {
            return $bound->withSubjectScope(null);
        }

        try {
            $fresh = $resource->resolveActionRecord($key);
        } catch (ModelNotFoundException) {
            return $bound->withSubjectScope(null);
        }

        if ($isRecordAction && ! $record->is($fresh)) {
            return $bound->withSubjectScope(null);
        }

        return $bound->withSubjectScope(new SubjectScope($model, $fresh, $bound->getSubjectScope()?->parent));
    }

    protected function makeForm(string $key): Form
    {
        $mapping = ModelPersistence::make()->forResourceEdit($this->resource());

        if ($this->fillForm !== null || $this->mutateRecordDataUsing !== null) {
            $mapping->mutateDataBeforeFillUsing(function (Context $context, array $data): array {
                // The opening form supplies the draft, while the locked record supplies the subject.
                if ($this->fillForm !== null) {
                    $context = $context->withSurfaceOwnerState();
                }

                if (is_array($this->fillForm)) {
                    return array_map(static fn (mixed $value): mixed => $value instanceof Operand ? $value->evaluate($context) : $value, $this->fillForm);
                }

                return $this->formData($this->evaluate($this->fillForm ?? $this->mutateRecordDataUsing, $context, [
                    'action' => $this, 'record' => $context->getSubject(), 'data' => $data,
                ]));
            });
        }

        return $this->makeActionForm($key)->persistence($mapping)->protectAgainstConflicts();
    }

    public function getForm(): Form
    {
        return $this->makeForm($this->key ?? static::getDefaultName())->submitActionLabel(static fn (): string => Localization::get('filament-actions::edit.single.modal.actions.save.label'))
            ->subject(function (Context $context) {
                $bound = $this->bindSubjectContext($context, 'record');
                abort_unless($this->isAuthorized($bound), 404);

                return $bound->getSubject();
            });
    }

    protected function resolveSurfaces(): array
    {
        $resource = $this->resource();
        $form = $this->makeForm('form')->submitAction(false);
        $modal = $this->configuredModal()->withDefaultHeading(static function (Context $context) use ($resource): string {
            $record = $context->getSubject();
            $attribute = $resource->getRecordTitleAttribute();
            $title = $record instanceof Model && $attribute !== null && $resource->canReadFormAttribute($record, $attribute) ? $record->getAttribute($attribute) : null;

            return Localization::get('filament-actions::edit.single.modal.heading', ['label' => is_scalar($title) && filled($title) ? (string) $title : $resource->getTitleCaseModelLabel()]);
        });

        $bindings = is_array($this->fillForm) ? array_filter($this->fillForm, static fn (mixed $value): bool => $value instanceof Operand) : null;

        return [...$this->surfaces, 'modal' => $modal->lazy()->withSubmitForm($form, null, Localization::get('filament-actions::edit.single.modal.actions.save.label'), $bindings)];
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);

        if ($this->isInMenu && $this->icon === null) {
            $props['icon'] = Heroicon::PencilSquare->value;
        }

        return $props;
    }
}
