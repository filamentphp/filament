<?php

namespace Filament\Resources\Pages;

use Filament\Schema;

class ListRecords extends Page
{
    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : $this->getResource()->getTitleCasePluralModelLabel();
    }

    public function configureContent(Schema $schema): Schema
    {
        return $this->content === [] ? $schema->components([$this->getResource()->getTable()]) : $schema;
    }
}
