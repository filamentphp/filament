<?php

namespace Filament\Resources\Pages;

use Filament\Actions\CreateAction;
use Filament\Forms\Components\Form;
use Filament\Localization;
use Filament\Panel;
use Filament\Schema;
use LogicException;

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
        $action = $this->getResource()->getAction('create');

        if (! $action instanceof CreateAction) {
            throw new LogicException('Register `CreateAction::make()` on the resource to use a create page.');
        }

        return $action->getPageForm();
    }

    public function configureContent(Schema $schema): Schema
    {
        return $this->content === [] ? $schema->components([$this->getFormContentComponent()]) : $schema;
    }
}
