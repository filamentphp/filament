<?php

namespace Filament\Resources\Pages;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\AssociateAction;
use Filament\Actions\AttachAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\DetachAction;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\DissociateAction;
use Filament\Actions\DissociateBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Resources\Concerns\InteractsWithRelationshipTable;
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\RelationManagers\RelationManagerConfiguration;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\View\PanelsIconAlias;
use Filament\View\PanelsRenderHook;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

use function Filament\authorize;

/**
 * @template TModel of Model = Model
 */
class ManageRelatedRecords extends Page implements Tables\Contracts\HasTable
{
    use Concerns\HasRelationManagers;
    use Concerns\InteractsWithRecord {
        getRecord as getBaseRecord;
    }
    use InteractsWithRelationshipTable;

    #[Locked]
    public ?string $previousUrl = null;

    #[Url(as: 'reordering')]
    #[Locked]
    public bool $isTableReordering = false;

    /**
     * @var array<string, mixed> | null
     */
    #[Url(as: 'filters')]
    public ?array $tableFilters = null;

    #[Url(as: 'grouping')]
    public ?string $tableGrouping = null;

    /**
     * @var ?string
     */
    #[Url(as: 'search')]
    public $tableSearch = '';

    #[Url(as: 'sort')]
    public ?string $tableSort = null;

    #[Url(as: 'tab')]
    public ?string $activeTab = null;

    #[Unexposed]
    public static function getNavigationIcon(): string | BackedEnum | Htmlable | null
    {
        return static::$navigationIcon
            ?? (filled($relatedResource = static::getRelatedResource()) ? $relatedResource::getNavigationIcon() : null)
            ?? FilamentIcon::resolve(PanelsIconAlias::RESOURCES_PAGES_MANAGE_RELATED_RECORDS_NAVIGATION_ITEM)
            ?? Heroicon::OutlinedRectangleStack;
    }

    #[Unexposed]
    public function mount(int | string $record): void
    {
        $this->record = $this->resolveRecord($record);

        $this->authorizeAccess();

        $this->previousUrl = url()->previous();

        $this->loadDefaultActiveTab();
    }

    protected function authorizeAccess(): void
    {
        abort_unless(static::canAccess(['record' => $this->getRecord()]), 403);
    }

    #[Unexposed]
    public function hydrate(): void
    {
        $this->authorizeAccess();
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    #[Unexposed]
    public static function canAccess(array $parameters = []): bool
    {
        if ($relatedResource = static::getRelatedResource()) {
            return $relatedResource::canAccess();
        }

        $record = $parameters['record'] ?? null;

        if (! $record) {
            return false;
        }

        if (static::shouldSkipAuthorization()) {
            return true;
        }

        $model = $record->{static::getRelationshipName()}()->getQuery()->getModel()::class;

        try {
            return authorize('viewAny', $model, static::shouldCheckPolicyExistence())->allowed();
        } catch (AuthorizationException $authorizationException) {
            return $authorizationException->toResponse()->allowed();
        }
    }

    #[Unexposed]
    public function getBreadcrumb(): string
    {
        return static::$breadcrumb ?? static::getRelationshipTitle();
    }

    #[Unexposed]
    public static function getNavigationLabel(): string | Htmlable
    {
        return static::$navigationLabel ?? static::getRelationshipTitle();
    }

    /**
     * @return class-string<Page>
     */
    #[Unexposed]
    public function getPageClass(): string
    {
        return static::class;
    }

    #[Unexposed]
    public function getOwnerRecord(): Model
    {
        return $this->getRecord();
    }

    /**
     * @return array<class-string<RelationManager> | RelationGroup | RelationManagerConfiguration>
     */
    #[Unexposed]
    public function getRelationManagers(): array
    {
        return [];
    }

    #[Unexposed]
    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Group::make([
                    $this->getTabsContentComponent(),
                    RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_MANAGE_RELATED_RECORDS_TABLE_BEFORE),
                    EmbeddedTable::make(),
                    RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_MANAGE_RELATED_RECORDS_TABLE_AFTER),
                ])->visible(! empty($this->getTable()->getColumns())),
                $this->getRelationManagersContentComponent(),
            ]);
    }

    /**
     * @return array<string>
     */
    #[Unexposed]
    public function getPageClasses(): array
    {
        return [
            'fi-resource-manage-related-records-page',
            'fi-resource-' . str_replace('/', '-', $this->getResource()::getSlug(Filament::getCurrentOrDefaultPanel())),
            "fi-resource-record-{$this->getRecord()->getKey()}",
        ];
    }

    #[Unexposed]
    public function getDefaultActionRecord(Action $action): ?Model
    {
        if ($action instanceof CreateAction) {
            return null;
        }

        if ($action->getTable() instanceof Table) {
            return null;
        }

        return $this->getRecord();
    }

    #[Unexposed]
    public function getDefaultActionRelationship(Action $action): ?Relation
    {
        if ($action instanceof CreateAction) {
            return $this->getRelationship();
        }

        return null;
    }

    /**
     * @return ?class-string<Model>
     */
    #[Unexposed]
    public function getDefaultActionModel(Action $action): ?string
    {
        if ($action instanceof CreateAction) {
            return $this->getTable()->getModel();
        }

        return parent::getDefaultActionModel($action);
    }

    #[Unexposed]
    public function getDefaultActionModelLabel(Action $action): ?string
    {
        if ($action instanceof CreateAction) {
            return $this->getTable()->getModelLabel();
        }

        return parent::getDefaultActionModelLabel($action);
    }

    #[Unexposed]
    public function getDefaultActionRecordTitle(Action $action): ?string
    {
        if ($action instanceof CreateAction) {
            return null;
        }

        if ($action->getTable() instanceof Table) {
            return null;
        }

        return $this->getRecordTitle();
    }

    #[Unexposed]
    public function getDefaultActionSuccessRedirectUrl(Action $action): ?string
    {
        if ($action->getTable() instanceof Table) {
            return null;
        }

        return parent::getDefaultActionSuccessRedirectUrl($action);
    }

    #[Unexposed]
    public function getDefaultActionAuthorizationResponse(Action $action): ?Response
    {
        if ($action instanceof CreateAction) {
            return ($action->getModel() === $this->getTable()->getModel())
                ? $this->getCreateAuthorizationResponse()
                : Gate::inspect('create', $action->getModel());
        }

        if ($action->getTable() instanceof Table) {
            return match (true) {
                $action instanceof AssociateAction => $this->getOverriddenAuthorizationResponse('getAssociateAuthorizationResponse'),
                $action instanceof AttachAction => $this->getOverriddenAuthorizationResponse('getAttachAuthorizationResponse'),
                $action instanceof DetachAction => $this->getOverriddenAuthorizationResponse('getDetachAuthorizationResponse', $action->getRecord()),
                $action instanceof DetachBulkAction => $this->getOverriddenAuthorizationResponse('getDetachAnyAuthorizationResponse'),
                $action instanceof DissociateAction => $this->getOverriddenAuthorizationResponse('getDissociateAuthorizationResponse', $action->getRecord()),
                $action instanceof DissociateBulkAction => $this->getOverriddenAuthorizationResponse('getDissociateAnyAuthorizationResponse'),
                $action instanceof DeleteAction => $this->getDeleteAuthorizationResponse($action->getRecord()),
                $action instanceof EditAction => $this->getEditAuthorizationResponse($action->getRecord()),
                $action instanceof ForceDeleteAction => $this->getForceDeleteAuthorizationResponse($action->getRecord()),
                $action instanceof ReplicateAction => $this->getReplicateAuthorizationResponse($action->getRecord()),
                $action instanceof RestoreAction => $this->getRestoreAuthorizationResponse($action->getRecord()),
                $action instanceof ViewAction => $this->getViewAuthorizationResponse($action->getRecord()),
                $action instanceof DeleteBulkAction => $this->getDeleteAnyAuthorizationResponse(),
                $action instanceof ForceDeleteBulkAction => $this->getForceDeleteAnyAuthorizationResponse(),
                $action instanceof RestoreBulkAction => $this->getRestoreAnyAuthorizationResponse(),
                default => null,
            };
        }

        return parent::getDefaultActionAuthorizationResponse($action);
    }

    #[Unexposed]
    public function getDefaultActionIndividualRecordAuthorizationResponseResolver(Action $action): ?Closure
    {
        return match (true) {
            $action instanceof DeleteBulkAction => $this->getDeleteAuthorizationResponse(...),
            $action instanceof ForceDeleteBulkAction => $this->getForceDeleteAuthorizationResponse(...),
            $action instanceof RestoreBulkAction => $this->getRestoreAuthorizationResponse(...),
            default => null,
        };
    }

    #[Unexposed]
    public function getDefaultActionSchemaResolver(Action $action): ?Closure
    {
        return match (true) {
            $action instanceof CreateAction, $action instanceof EditAction => fn (Schema $schema): Schema => $this->form($this->defaultForm($schema)),
            $action instanceof ViewAction => fn (Schema $schema): Schema => $this->infolist($this->defaultInfolist($this->form($this->defaultForm($schema)))),
            default => null,
        };
    }

    #[Unexposed]
    public function getDefaultActionUrl(Action $action): ?string
    {
        $relatedResource = static::getRelatedResource();

        if (! $relatedResource) {
            return null;
        }

        $actionModel = $action->getModel();

        if (
            ($action instanceof CreateAction) &&
            ($relatedResource::hasPage('create')) &&
            (blank($actionModel) || ($actionModel === $relatedResource::getModel()))
        ) {
            return $relatedResource::getUrl('create', shouldGuessMissingParameters: true);
        }

        if (
            ($action instanceof EditAction) &&
            ($relatedResource::hasPage('edit')) &&
            (blank($actionModel) || ($actionModel === $relatedResource::getModel()))
        ) {
            return $relatedResource::getUrl('edit', ['record' => $action->getRecord()], shouldGuessMissingParameters: true);
        }

        if (
            ($action instanceof ViewAction) &&
            ($relatedResource::hasPage('view')) &&
            (blank($actionModel) || ($actionModel === $relatedResource::getModel()))
        ) {
            return $relatedResource::getUrl('view', ['record' => $action->getRecord()], shouldGuessMissingParameters: true);
        }

        return null;
    }

    #[Unexposed]
    public function getTitle(): string | Htmlable
    {
        if (filled(static::$title)) {
            return static::$title;
        }

        return __('filament-panels::resources/pages/manage-related-records.title', [
            'label' => $this->getRecordTitle(),
            'relationship' => static::getRelationshipTitle(),
        ]);
    }

    /**
     * @return TModel
     */
    #[Unexposed]
    public function getRecord(): Model
    {
        return $this->getBaseRecord();
    }
}
