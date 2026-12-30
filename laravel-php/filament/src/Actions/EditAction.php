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
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Resource;
use Filament\Schema;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class EditAction extends ResourceAction
{
    use SavesRecords;

    protected const string SUCCESS_TITLE_KEY = 'filament-actions::edit.single.notifications.saved.title';

    protected bool $requiresRecordLock = true;

    protected bool $refreshesRecord = true;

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
        if ($record === null || ! $resource->canView($record) || Resource::isRecordTrashed($record)) {
            return Response::denyAsNotFound(Localization::get('filament-actions::edit.single.unavailable'));
        }

        return $resource->getEditAuthorizationResponse($record);
    }

    /** @internal */
    public function getPageAuthorizationResponse(Context $context): Response
    {
        $record = $context->getSubject();
        $access = $this->resourceAuthorizationResponse($this->resource(), $record instanceof Model ? $record : null);

        return $access->denied() ? $access : $this->getActionAuthorizationResponse($context);
    }

    protected function makeForm(string $key): Form
    {
        $mapping = ModelPersistence::make()->forResourceEdit($this->resource(), $this->getActionAuthorizationResponse(...));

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

    /** @internal */
    public function getPageForm(EditRecord $page): Form
    {
        $resource = $this->resource();
        $form = $this->makeForm($this->key ?? static::getDefaultName())
            ->subject($page->getRecord(...))
            ->submitActionLabel(static fn (): string => Localization::get('filament-panels::resources/pages/edit-record.form.actions.save.label'))
            ->submitAction(static fn (Action $action): Action => $action->keyBindings(['mod+s']));

        if ($resource->hasPage('index')) {
            $form->footer(Schema::start([
                Action::make('cancel')
                    ->label(static fn (): string => Localization::get('filament-panels::resources/pages/edit-record.form.actions.cancel.label'))
                    ->color('gray')
                    ->visible(static fn (Context $context): bool => $resource->getAccessibleIndexUrl($context) !== null)
                    ->url(static fn (): string => $resource->getUrl()),
            ]));
        }

        return $form;
    }

    protected function resolveSurfaces(): array
    {
        $form = $this->makeForm('form')->submitAction(false);
        $modal = $this->configuredModal()->withDefaultHeading(fn (Context $context): string => Localization::get('filament-actions::edit.single.modal.heading', ['label' => $this->getRecordTitle($context)]));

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
