<?php

namespace Filament\Resources\Concerns;

use Filament\Resources\Record;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

trait HasLabels
{
    protected ?string $modelLabel = null;

    protected ?string $pluralModelLabel = null;

    protected ?string $breadcrumb = null;

    protected bool $hasTitleCaseModelLabel = true;

    public function breadcrumb(?string $label): static
    {
        $this->breadcrumb = $label;

        return $this;
    }

    public function getBreadcrumb(): string
    {
        return $this->breadcrumb ?? $this->getTitleCasePluralModelLabel();
    }

    public function getRecordTitle(Model | Record $record): string
    {
        $attribute = $this->getRecordTitleAttribute();
        $title = null;

        if ($attribute !== null && $this->canReadFormAttribute($record, $attribute)) {
            $title = $record instanceof Record ? ($record->attributes[$attribute] ?? null) : $record->getAttribute($attribute);
        }

        return is_scalar($title) && filled($title) ? (string) $title : $this->getTitleCaseModelLabel();
    }

    public function modelLabel(?string $label): static
    {
        $this->modelLabel = $label;

        return $this;
    }

    public function getModelLabel(): string
    {
        return $this->modelLabel ?? str_replace('-', ' ', $this->source === null ? Str::kebab(class_basename($this->getModel())) : Str::singular($this->getSlug()));
    }

    public function getTitleCaseModelLabel(): string
    {
        return $this->hasTitleCaseModelLabel() ? Str::ucwords($this->getModelLabel()) : $this->getModelLabel();
    }

    public function pluralModelLabel(?string $label): static
    {
        $this->pluralModelLabel = $label;

        return $this;
    }

    public function getPluralModelLabel(): string
    {
        return filled($this->pluralModelLabel) ? $this->pluralModelLabel : Str::plural($this->getModelLabel());
    }

    public function getTitleCasePluralModelLabel(): string
    {
        return $this->hasTitleCaseModelLabel() ? Str::ucwords($this->getPluralModelLabel()) : $this->getPluralModelLabel();
    }

    public function titleCaseModelLabel(bool $condition = true): static
    {
        $this->hasTitleCaseModelLabel = $condition;

        return $this;
    }

    public function hasTitleCaseModelLabel(): bool
    {
        return $this->hasTitleCaseModelLabel;
    }
}
