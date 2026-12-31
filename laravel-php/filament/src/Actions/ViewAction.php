<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Expression\Operand;
use Filament\Heroicon;
use Filament\Inspection;
use Filament\Localization;
use Filament\Panel;
use Filament\Resources\Record;
use Filament\Resources\ViewSchema;
use Filament\Schema;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class ViewAction extends RecordAction
{
    protected bool $refreshesRecord = true;

    protected ?Closure $mutateRecordDataUsing = null;

    private ?Closure $configureEditActionUrl = null;

    /** @internal */
    public function configureEditActionUrlUsing(Closure $callback): void
    {
        $this->configureEditActionUrl = $callback;
    }

    public static function getDefaultName(): string
    {
        return 'view';
    }

    public static function make(?string $key = null): static
    {
        return parent::make($key ?? static::getDefaultName())
            ->openFromUrl()
            ->label(static fn (): string => Localization::get('filament-actions::view.single.label'))
            ->color('gray');
    }

    public function mutateRecordDataUsing(?Closure $callback): static
    {
        $this->mutateRecordDataUsing = $callback;

        return $this;
    }

    protected function inspectPolicy(Inspection $inspection): ?array
    {
        return $this->resource?->inspectAuthorization($inspection, 'view');
    }

    public function isAuthorized(Context $context): bool
    {
        $this->ensureRegistered?->__invoke($context);

        return ($this->resource === null || Panel::fromRequest($context->request)->hasRegisteredResource($this->resource)) && parent::isAuthorized($context);
    }

    protected function hasModal(): bool
    {
        return $this->url === null;
    }

    protected function resolveSurfaces(): array
    {
        if ($this->url !== null) {
            return [];
        }

        if ($this->hasOperation() || $this->using !== null || $this->requiresConfirmation || $this->fillFormFromArgument !== null) {
            throw new LogicException('A view action only displays a record.');
        }

        $resource = $this->resource;
        $modal = $this->configuredModal()
            ->withDefaultHeading(fn (Context $context): string => Localization::get('filament-actions::view.single.modal.heading', ['label' => $this->getRecordTitle($context)]))
            ->withActionSchema($this->details(...), null, null)
            ->lazy();

        if ($resource !== null && in_array('edit', $resource->getRegisteredActionNames(), true) && ($edit = $resource->getAction('edit')) instanceof EditAction) {
            $this->configureEditActionUrl?->__invoke($edit);

            // A successful edit would leave the previous record values on screen.
            if ($edit->hasModal() && $edit->cancelParentActions === false) {
                $edit->cancelParentActions($this->getKey() ?? static::getDefaultName());
            }

            $modal = $modal->withDefaultExtraFooterAction($edit);
        }

        return [...$this->surfaces, 'modal' => $modal];
    }

    private function details(Context $context): Schema
    {
        $resource = $this->resource;
        $record = $context->getSubject();

        if (! $record instanceof Model && ! $record instanceof Record) {
            abort(404);
        }

        $parameters = ['record' => $record, 'resource' => $resource, 'action' => $this, 'user' => Context::currentUser()];
        $override = $this->evaluate($this->actionSchema, $context, $parameters);
        $mutate = null;

        if ($this->fillForm !== null || $this->mutateRecordDataUsing !== null) {
            $mutate = function (array $data) use ($context, $parameters): array {
                $changed = $this->evaluate($this->fillForm ?? $this->mutateRecordDataUsing, $context, [...$parameters, 'data' => $data]);

                if (! is_array($changed)) {
                    throw new LogicException('A view action fill callback must return an array.');
                }

                return is_array($this->fillForm) ? array_map(static fn (mixed $value): mixed => $value instanceof Operand ? $value->evaluate($context) : $value, $changed) : $changed;
            };
        }

        return ViewSchema::resolve(
            $resource,
            ViewSchema::subject($resource, $record, $mutate, replace: $this->fillForm !== null),
            $context->forSurface('modal'),
            $override === null ? null : Schema::from($override),
        );
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);

        if ($this->isInMenu && $this->icon === null) {
            $props['icon'] = Heroicon::Eye->value;
        }

        return $props;
    }
}
