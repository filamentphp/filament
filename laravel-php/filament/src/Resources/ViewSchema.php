<?php

namespace Filament\Resources;

use Closure;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Schema;
use Filament\Schemas\Contracts\HasDisplayItems;
use Filament\Schemas\Tree;
use Filament\Subject\DisplaySubject;
use Illuminate\Database\Eloquent\Model;

/** @internal */
class ViewSchema
{
    public static function resolve(?Resource $resource, ?DisplaySubject $source, ?Context $context, ?Schema $override = null, ?Closure $formHook = null): Schema
    {
        $schema = $override ?? $resource?->getInfolist() ?? Schema::make();
        $fallback = $override === null && $schema->getComponents() === [];

        if (! $fallback) {
            $useForm = self::hasFields($schema);

            if ($useForm === null && $context !== null) {
                // Resolve dynamic layouts with their own subjects, visibility and state paths.
                $useForm = new Tree((clone $schema)->subject($source), $context, $context->state)->fields() !== [];
            }

            if (! $useForm) {
                return $schema->subject($source);
            }
        }

        $fields = $fallback ? ($resource?->getForm() ?? $schema) : $schema;
        $form = Form::make('form')->schema((clone $fields)->inheritSubject())->forDisplay($source, $formHook);

        return Schema::make()->subject($source)->components([$form]);
    }

    /** @param (Closure(array<string, mixed>): array<array-key, mixed>) | null $mutate */
    public static function subject(?Resource $resource, Model | Record $record, ?Closure $mutate = null, bool $replace = false): DisplaySubject
    {
        $preloaded = $record instanceof Model ? $record->getRelations() : [];
        $read = static fn (?array $paths): array => $resource?->getViewData($record, $paths, $preloaded) ?? ($record instanceof Model ? $record->attributesToArray() : []);

        if ($mutate !== null) {
            $data = $read(null);
            $values = array_filter($mutate($data), static fn (int | string $name): bool => array_key_exists($name, $data)
                || ($record instanceof Model && is_string($name) && ! str_contains($name, '.') && ! $record->hasAttribute($name) && ! $record->isRelation($name) && ! $resource?->hasDeclaredAttributes()), ARRAY_FILTER_USE_KEY);

            // Inferred relationships are requested by the schema, not part of the model's own attributes.
            $inferRelationships = $record instanceof Model && ! $replace && ! $resource?->hasDeclaredAttributes();
            $read = static function (?array $paths) use ($values, $inferRelationships, $read): array {
                $related = $inferRelationships ? array_filter($paths ?? [], static fn (mixed $path): bool => is_string($path) && str_contains($path, '.')) : [];

                return $related === [] ? $values : $values + $read($related);
            };
        }

        return app(DisplaySubject::class, [
            'read' => $read,
            'record' => static fn (): Model | Record => $record,
            'resource' => $resource,
        ]);
    }

    private static function hasFields(Schema $schema): ?bool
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
}
