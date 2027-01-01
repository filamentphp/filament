<?php

namespace Filament\Resources\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Context;
use Filament\Localization;
use Filament\Resources\Resource;
use Filament\Resources\ViewSchema;
use Filament\Schema;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use ReflectionMethod;

class ViewRecord extends RecordPage
{
    use Concerns\HasRelationManagers;

    protected function getRecordAccessResponse(): Response
    {
        // A user who may restore or delete a trashed record can still view it.
        return $this->getResource()->canView($this->getRecord()) ? Response::allow() : Response::denyAsNotFound();
    }

    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : Localization::get('filament-panels::resources/pages/view-record.title', ['label' => $this->getRecordTitle()]);
    }

    public function getNavigationLabel(): string
    {
        return filled($this->navigationLabel) ? $this->navigationLabel : Localization::get('filament-panels::resources/pages/view-record.navigation_label');
    }

    public function getNavigationIcon(): string | BackedEnum | null
    {
        return parent::getNavigationIcon() ?? 'panels::resources.pages.view-record.navigation-item';
    }

    public function getBreadcrumb(): string
    {
        return $this->breadcrumb ?? Localization::get('filament-panels::resources/pages/view-record.breadcrumb');
    }

    public function getHeaderActions(): array
    {
        if ($this->headerActions !== null) {
            return parent::getHeaderActions();
        }

        $resource = $this->getResource();

        if (! $resource->hasPage('edit')) {
            return [];
        }

        return [Action::make('edit')
            ->label(static fn (): string => Localization::get('filament-actions::edit.single.label'))
            ->authorize(static fn (Model $record): bool => ! Resource::isRecordTrashed($record) && $resource->canAccessRecordPage('edit', $record))
            ->url(static fn (Model $record): string => $resource->getUrl('edit', ['record' => $record]))];
    }

    public function getContent(): Schema
    {
        $resource = $this->getResource();
        $source = $this->record === null ? null : ViewSchema::subject($resource, $this->record);
        $schema = parent::getContent();

        return $this->withRelationManagers(ViewSchema::resolve(
            $resource,
            $source,
            $this->record === null ? null : app(Context::class, ['request' => request()]),
            override: $this->content === [] && $schema->getComponents() === [] ? null : $schema,
            formHook: $this->callFormHook(...),
        ));
    }

    private function callFormHook(string $event, Context $context): void
    {
        if ($event === 'mutateFormDataBeforeFill') {
            $scope = $context->getSubjectScope();

            if ($scope !== null && new ReflectionMethod($this, $event)->getDeclaringClass()->name !== self::class) {
                $scope->display = ViewSchema::subject($this->getResource(), $this->getRecord(), $this->mutateFormDataBeforeFill(...));
            }

            return;
        }

        $hook = match ($event) {
            'beforeFormFilled' => 'beforeFill',
            'afterFormFilled' => 'afterFill',
            default => null,
        };

        if ($hook === null) {
            return;
        }

        $traitHooks = array_map(static fn (string $trait): string => $hook . class_basename($trait), class_uses_recursive($this));

        foreach (array_unique([$hook, ...$traitHooks]) as $method) {
            if (method_exists($this, $method)) {
                $context->evaluate($this->{$method}(...));
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return $data;
    }
}
