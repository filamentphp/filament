<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Expression\Operand;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Heroicon;
use Filament\Inspection;
use Filament\Localization;
use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Contracts\HasDisplayItems;
use Filament\Schemas\Tree;
use Filament\Subject\DisplaySubject;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class ViewAction extends ResourceAction
{
    protected bool $refreshesRecord = true;

    protected ?Closure $mutateRecordDataUsing = null;

    public static function getDefaultName(): string
    {
        return 'view';
    }

    public static function make(?string $key = null): static
    {
        return parent::make($key ?? static::getDefaultName())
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

    protected function resourceAuthorizationResponse(Resource $resource, ?Model $record): Response
    {
        return $record === null ? Response::denyAsNotFound() : $resource->getViewAuthorizationResponse($record);
    }

    public function isAuthorized(Context $context): bool
    {
        $this->ensureRegistered?->__invoke($context);

        return Panel::fromRequest($context->request)->hasRegisteredResource($this->resource()) && parent::isAuthorized($context);
    }

    protected function hasModal(): bool
    {
        return true;
    }

    protected function resolveSurfaces(): array
    {
        if ($this->hasOperation() || $this->using !== null || $this->requiresConfirmation) {
            throw new LogicException('A view action only displays a record.');
        }

        $resource = $this->resource();
        $modal = $this->configuredModal()
            ->withDefaultHeading(fn (Context $context): string => Localization::get('filament-actions::view.single.modal.heading', ['label' => $this->getRecordTitle($context)]))
            ->withActionSchema($this->details(...), null, null)
            ->lazy();

        if (in_array('edit', $resource->getRegisteredActionNames(), true) && ($edit = $resource->getAction('edit')) instanceof EditAction) {
            // A successful edit would leave the previous record values on screen.
            if ($edit->cancelParentActions === false) {
                $edit->cancelParentActions($this->getKey() ?? static::getDefaultName());
            }

            $modal = $modal->withDefaultExtraFooterAction($edit);
        }

        return [...$this->surfaces, 'modal' => $modal];
    }

    private function details(Context $context): Schema
    {
        $resource = $this->resource();
        $record = $context->getSubject();

        if (! $record instanceof Model) {
            abort(404);
        }

        $parameters = ['record' => $record, 'resource' => $resource, 'action' => $this, 'user' => Context::currentUser()];
        $override = $this->evaluate($this->actionSchema, $context, $parameters);
        $schema = $override === null ? $resource->getInfolist() : Schema::from($override);
        $useForm = $override === null && $schema->getComponents() === [];

        if ($useForm) {
            $schema = $resource->getForm();
        }

        $preloaded = $record->getRelations();
        $read = static fn (?array $paths): array => $resource->getViewData($record, $paths, $preloaded);

        if ($this->fillForm !== null || $this->mutateRecordDataUsing !== null) {
            $data = $read(null);
            $changed = $this->evaluate($this->fillForm ?? $this->mutateRecordDataUsing, $context, [...$parameters, 'data' => $data]);

            if (! is_array($changed)) {
                throw new LogicException('A view action fill callback must return an array.');
            }

            $values = array_filter($changed, static fn (string $name): bool => array_key_exists($name, $data)
                || (! str_contains($name, '.') && ! $record->hasAttribute($name) && ! $record->isRelation($name) && ! $resource->hasDeclaredAttributes()), ARRAY_FILTER_USE_KEY);

            if (is_array($this->fillForm)) {
                $values = array_map(static fn (mixed $value): mixed => $value instanceof Operand ? $value->evaluate($context) : $value, $values);
            }

            // Inferred relationships are requested by the schema, not part of the model's own attributes.
            $inferRelationships = $this->fillForm === null && ! $resource->hasDeclaredAttributes();
            $read = static function (?array $paths) use ($values, $inferRelationships, $read): array {
                $related = $inferRelationships ? array_filter($paths ?? [], static fn (mixed $path): bool => is_string($path) && str_contains($path, '.')) : [];

                return $related === [] ? $values : $values + $read($related);
            };
        }

        $source = app(DisplaySubject::class, [
            'read' => $read,
            'record' => static fn (): Model => $record,
            'resource' => $resource,
        ]);

        if (! $useForm) {
            $useForm = $this->hasFields($schema);

            if ($useForm === null) {
                // Resolve dynamic layouts with their own subjects, visibility and state paths.
                $surface = $context->forSurface('modal');
                $useForm = (new Tree((clone $schema)->subject($source), $surface, $surface->state))->fields() !== [];
            }

            if (! $useForm) {
                return $schema->subject($source);
            }
        }

        $form = Form::make('form')->subject($source)->disabled()->submitAction(false)->schema($schema);

        return Schema::make()->subject($record)->components([$form]);
    }

    private function hasFields(Schema $schema): ?bool
    {
        $components = $schema->getComponents();
        $dynamic = false;

        while ($component = array_pop($components)) {
            if ($component instanceof Field) {
                return true;
            }

            array_push($components, ...$component->getSlots());

            if ($component instanceof HasDisplayItems) {
                continue;
            }

            if ($component->hasDynamicSchema()) {
                $dynamic = true;
            } else {
                array_push($components, ...$component->getSchema()->getComponents());
            }
        }

        return $dynamic ? null : false;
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
