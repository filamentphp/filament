<?php

namespace Filament\Resources\Pages;

use Filament\Actions\EditAction;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Localization;
use Filament\Page as BasePage;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\ComponentOrigin;
use Filament\Schemas\Components\Component;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class EditRecord extends RecordPage
{
    protected ?Schema $form = null;

    protected function getRecordAccessResponse(): Response
    {
        return $this->getEditAction()->getPageAuthorizationResponse($this->recordContext(app(Context::class)));
    }

    /** @internal */
    final public function resolveAccessibleRecord(Context $context, Model $record): ?Model
    {
        $key = $record->getRouteKey();

        if ($record->getRouteKeyName() !== $record->getKeyName()) {
            // A save hook may have changed a custom route key through a separate instance.
            $query = $this->getResource()->scopedQuery();
            $query->useWritePdo();
            $key = $query->whereKey($record)->first()?->getRouteKey();
        }

        if ((! is_string($key) && ! is_int($key)) || in_array($key, ['', '.', '..'], true) || strpbrk((string) $key, '/\\') !== false) {
            return null;
        }

        $panel = Panel::fromRequest($context->request);

        return ComponentOrigin::resolvePage($context, [
            'route' => "filament.{$panel->getId()}.resources.{$this->getResource()->getSlug()}.{$this->getName()}",
            'page' => $this->getSlug(),
            'record' => (string) $key,
            'query' => $this->record !== null && (string) $key === $context->request->route('record') ? $context->request->query->all() : [],
        ], static fn (Context $context, BasePage $page): ?Model => $page instanceof self && $record->is($page->getRecord()) ? $page->getRecord() : null);
    }

    public function hasUnsavedDataChangesAlert(): bool
    {
        return $this->hasUnsavedDataChangesAlert ?? Panel::fromRequest(request())->hasUnsavedChangesAlerts();
    }

    public function getBreadcrumb(): string
    {
        return $this->breadcrumb ?? Localization::get('filament-panels::resources/pages/edit-record.breadcrumb');
    }

    protected function getDefaultBreadcrumbs(): array
    {
        // Edit pages show only the resource and **Edit**, without the record title.
        return Page::getDefaultBreadcrumbs();
    }

    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : Localization::get('filament-panels::resources/pages/edit-record.title', [
            'label' => $this->getRecordTitle(),
        ]);
    }

    /** @param list<Component | string | Htmlable> | Schema | null $components */
    public function form(array | Schema | null $components): static
    {
        $this->form = $components === null ? null : Schema::from($components);

        return $this;
    }

    public function getForm(): Schema
    {
        return $this->configureForm($this->form === null ? Schema::make() : Schema::forConfiguration($this->form));
    }

    public function configureForm(Schema $schema): Schema
    {
        return $schema;
    }

    private function getEditAction(): EditAction
    {
        $action = $this->getResource()->getAction('edit');

        if (! $action instanceof EditAction) {
            throw new LogicException('Register `EditAction::make()` on the resource to use an edit page.');
        }

        return $action;
    }

    public function getFormContentComponent(): Form
    {
        return $this->getEditAction()->getPageForm($this)->refreshPageUsing($this->refreshAfterSave(...));
    }

    private function refreshAfterSave(Context $context): string | false | null
    {
        $record = $context->getSubject();
        $fresh = $record instanceof Model ? $this->resolveAccessibleRecord($context, $record) : null;

        if ($fresh === null) {
            return $this->getResource()->getAccessibleIndexUrl($context) ?? false;
        }

        $key = $fresh->getRouteKey();

        if ((is_int($key) ? (string) $key : $key) !== $context->request->route('record')) {
            return $this->getResource()->getUrl($this->getName(), ['record' => $fresh]);
        }

        $this->record = $fresh;
        $writing = $context->writingSubjects();
        $writing->replaceSubject($fresh);
        $writing->publishSubjects();

        return null;
    }

    public function configureContent(Schema $schema): Schema
    {
        if ($this->content === []) {
            return $schema->components([$this->getFormContentComponent()]);
        }

        if ($this->getForm()->getComponents() !== []) {
            throw new LogicException('An edit page can\'t combine `content()` with `form()`.');
        }

        return $schema;
    }
}
