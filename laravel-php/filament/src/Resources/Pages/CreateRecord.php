<?php

namespace Filament\Resources\Pages;

use Filament\Actions\CreateAction;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Localization;
use Filament\Panel;
use Filament\Resources\Record;
use Filament\Schema;
use Illuminate\Database\Eloquent\Model;

class CreateRecord extends Page
{
    public function hasUnsavedDataChangesAlert(): bool
    {
        return $this->hasUnsavedDataChangesAlert ?? Panel::fromRequest(request())->hasUnsavedChangesAlerts();
    }

    public function getBreadcrumb(): string
    {
        return $this->breadcrumb ?? Localization::get('filament-panels::resources/pages/create-record.breadcrumb');
    }

    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : Localization::get('filament-panels::resources/pages/create-record.title', ['label' => $this->getResource()->getTitleCaseModelLabel()]);
    }

    public function getFormContentComponent(): Form
    {
        return $this->getFormAction(CreateAction::class)->getPageForm(
            $this->getRedirectUrl(...),
            $this->getCancelFormAction('filament-panels::resources/pages/create-record.form.actions.cancel.label'),
        );
    }

    protected function getRedirectUrl(Context $context, Model | Record $record): ?string
    {
        $resource = $this->getResource();

        if ($record instanceof Model && $resource->hasPage('edit')) {
            $page = Panel::fromRequest($context->request)->getResourcePage($resource, 'edit');

            if ($page instanceof EditRecord && ($fresh = $page->resolveAccessibleRecord($context, $record)) !== null) {
                return $resource->getUrl('edit', ['record' => $fresh]);
            }
        }

        return $resource->getAccessibleIndexUrl($context);
    }

    public function configureContent(Schema $schema): Schema
    {
        return $this->content === [] ? $schema->components([$this->getFormContentComponent()]) : $schema;
    }
}
