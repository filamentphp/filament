<?php

namespace Filament\Resources\Pages;

use BackedEnum;
use Filament\Localization;
use Filament\Resources\Concerns\InteractsWithRelationshipTable;
use Filament\Schema;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

class ManageRelatedRecords extends RecordPage
{
    use InteractsWithRelationshipTable;

    public function getOwnerRecord(): Model
    {
        return $this->getRecord();
    }

    protected function getRecordAccessResponse(): Response
    {
        $access = parent::getRecordAccessResponse();

        return $access->denied() ? $access : $this->getRelationshipAuthorizationResponse();
    }

    public function getTitle(): string
    {
        return $this->title ?? Localization::get('filament-panels::resources/pages/manage-related-records.title', [
            'label' => $this->getRecordTitle(),
            'relationship' => $this->record ? $this->getRelationshipTitle() : parent::getTitle(),
        ]);
    }

    public function getBreadcrumb(): string
    {
        return $this->breadcrumb ?? ($this->record ? $this->getRelationshipTitle() : parent::getBreadcrumb());
    }

    public function getNavigationLabel(): string
    {
        return filled($this->navigationLabel) ? $this->navigationLabel : $this->getRelationshipTitle();
    }

    public function getNavigationIcon(): string | BackedEnum | null
    {
        return parent::getNavigationIcon() ?? $this->getRelatedResource()?->getNavigationIcon() ?? 'panels::resources.pages.manage-related-records.navigation-item';
    }

    public function configureContent(Schema $schema): Schema
    {
        if (! $this->record || $this->content !== []) {
            return $schema;
        }

        return $schema->components([$this->getRelationshipTable($this->getRelationshipTitle(), false)]);
    }
}
