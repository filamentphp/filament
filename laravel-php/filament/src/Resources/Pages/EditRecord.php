<?php

namespace Filament\Resources\Pages;

use Filament\Actions\EditAction;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Http\UploadRequest;
use Filament\Localization;
use Filament\Page as BasePage;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\ComponentOrigin;
use Filament\Subject\SubjectScope;
use Filament\Upload;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class EditRecord extends Page
{
    private ?Model $record = null;

    /** @internal */
    final public function forRecord(int | string $key): static
    {
        $page = clone $this;
        $page->record = $this->getResource()->resolveRecordRouteBinding($key);

        return $page;
    }

    /** @internal */
    final public function getRecordAuthorizationResponse(): Response
    {
        if ($this->record === null) {
            return Response::denyAsNotFound();
        }

        return $this->getEditAction()->getPageAuthorizationResponse($this->recordContext(app(Context::class)));
    }

    public function getRecord(): Model
    {
        return $this->record ?? abort(404);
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

    private function recordContext(Context $context): Context
    {
        $resource = $this->getResource();

        return $context->withSubjectScope(new SubjectScope($resource->getModel(), $this->getRecord(), resource: $resource));
    }

    public function getProps(Context $context, string $url): array
    {
        return parent::getProps($this->recordContext($context), $url);
    }

    public function call(Context $context, array | UploadRequest $request, bool $readOnly = false): array | Upload
    {
        return parent::call($this->recordContext($context), $request, $readOnly);
    }

    public function getBreadcrumb(): string
    {
        return $this->breadcrumb ?? Localization::get('filament-panels::resources/pages/edit-record.breadcrumb');
    }

    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : Localization::get('filament-panels::resources/pages/edit-record.title', [
            'label' => $this->record ? $this->getResource()->getRecordTitle($this->record) : $this->getResource()->getTitleCaseModelLabel(),
        ]);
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
        return $this->content === [] ? $schema->components([$this->getFormContentComponent()]) : $schema;
    }
}
