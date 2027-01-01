<?php

namespace Filament\Resources\Pages;

use Closure;
use Filament\Context;
use Filament\Http\UploadRequest;
use Filament\Navigation\NavigationItem;
use Filament\Resources\Resource;
use Filament\Subject\SubjectScope;
use Filament\Upload;
use Illuminate\Auth\Access\Response;
use LogicException;

class RecordPage extends Page
{
    use Concerns\InteractsWithRecord;

    /** @internal */
    final public function getRecordAuthorizationResponse(): Response
    {
        $access = $this->record === null ? Response::denyAsNotFound() : $this->getRecordAccessResponse();

        // The page's own check receives the record, so it runs after the record's checks.
        return $access->denied() ? $access : $this->getAccessAuthorizationResponse();
    }

    /** @internal */
    protected function getRecordAccessResponse(): Response
    {
        $record = $this->getRecord();

        return $this->getResource()->canView($record) && ! Resource::isRecordTrashed($record) ? Response::allow() : Response::denyAsNotFound();
    }

    public function getSubNavigation(): array
    {
        $resource = $this->getResource();
        $record = $this->getRecord();
        $panel = $resource->resolvePagePanel();
        $items = [];

        foreach ($resource->getRecordSubNavigation($this) as $entry) {
            if ($entry instanceof NavigationItem) {
                $items[] = $entry->withRecord($record);

                continue;
            }

            $page = $panel->getResourcePage($resource, $entry);

            if (! $page instanceof self) {
                throw new LogicException("Record sub-navigation page [{$entry}] must be a record page.");
            }

            $page = $page->withRecord($record);

            if (! $page->shouldRegisterNavigation() || ! $resource->canAccessRecordPage($entry, $record)) {
                continue;
            }

            $items[] = NavigationItem::fromPage($page, $resource->getUrl($entry, ['record' => $record], isAbsolute: false), current: null)
                ->key($entry)
                ->activeWhen(fn (): bool => $entry === $this->getName());
        }

        return $items;
    }

    protected function getDefaultBreadcrumbs(): array
    {
        $breadcrumbs = parent::getDefaultBreadcrumbs();

        if ($this->getResource()->getRecordTitleAttribute() !== null) {
            array_splice($breadcrumbs, -1, 0, [$this->getRecordTitle()]);
        }

        return $breadcrumbs;
    }

    protected function evaluate(Closure $callback, array $context = []): mixed
    {
        return parent::evaluate($callback, $this->record === null ? $context : ['record' => $this->record, ...$context]);
    }

    protected function recordContext(Context $context): Context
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
}
