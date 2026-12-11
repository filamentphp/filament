<?php

namespace Filament\Resources\Concerns;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use ReflectionMethod;

use function Filament\get_authorization_response;

trait InteractsWithRelationshipTable
{
    use HasTabs;
    use Tables\Concerns\InteractsWithTable {
        makeTable as makeBaseTable;
    }

    protected static string $relationship;

    protected static bool $shouldCheckPolicyExistence = true;

    protected static bool $shouldSkipAuthorization = false;

    protected static ?string $relatedResource = null;

    protected static ?string $relationshipTitle = null;

    #[Unexposed]
    public static function getRelatedResource(): ?string
    {
        return static::$relatedResource;
    }

    #[Unexposed]
    public static function checkPolicyExistence(bool $condition = true): void
    {
        static::$shouldCheckPolicyExistence = $condition;
    }

    #[Unexposed]
    public static function skipAuthorization(bool $condition = true): void
    {
        static::$shouldSkipAuthorization = $condition;
    }

    #[Unexposed]
    public static function shouldCheckPolicyExistence(): bool
    {
        return static::$shouldCheckPolicyExistence;
    }

    #[Unexposed]
    public static function shouldSkipAuthorization(): bool
    {
        return static::$shouldSkipAuthorization;
    }

    #[Unexposed]
    public function getRelationship(): Relation | Builder
    {
        return $this->getOwnerRecord()->{static::getRelationshipName()}();
    }

    #[Unexposed]
    public static function getRelationshipName(): string
    {
        if (isset(static::$relationship)) {
            return static::$relationship;
        }

        return static::getRelatedResource()::getParentResourceRegistration()->getRelationshipName();
    }

    #[Unexposed]
    public function defaultForm(Schema $schema): Schema
    {
        if (! $schema->hasCustomColumns()) {
            $schema->columns(2);
        }

        return $schema;
    }

    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        if (static::getRelatedResource()) {
            static::getRelatedResource()::form($schema);
        }

        return $schema;
    }

    #[Unexposed]
    public function defaultInfolist(Schema $schema): Schema
    {
        if (! $schema->hasCustomColumns()) {
            $schema->columns(2);
        }

        return $schema;
    }

    #[Unexposed]
    public function infolist(Schema $schema): Schema
    {
        if (static::getRelatedResource()) {
            static::getRelatedResource()::infolist($schema);
        }

        return $schema;
    }

    protected function makeTable(): Table
    {
        $table = $this->makeBaseTable()
            ->relationship(fn (): Relation | Builder => $this->getRelationship())
            ->modifyQueryUsing($this->modifyQueryWithActiveTab(...))
            ->queryStringIdentifier(Str::lcfirst(class_basename(static::class)))
            ->recordAction(function (Model $record, Table $table): ?string {
                foreach (['view', 'edit'] as $action) {
                    $action = $table->getAction($action);

                    if (! $action instanceof Action) {
                        continue;
                    }

                    if (($actionGroup = $action->getRootGroup()) instanceof ActionGroup) {
                        $actionName = $action->getName();
                        $actionGroup = $actionGroup->getClone()->record($record);

                        $findActionInGroup = function (ActionGroup $actionGroup) use (&$findActionInGroup, $actionName): ?Action {
                            foreach ($actionGroup->getActions() as $groupedAction) {
                                if ($groupedAction instanceof Action) {
                                    if ($groupedAction->getName() === $actionName) {
                                        return $groupedAction;
                                    }

                                    continue;
                                }

                                if (($nestedAction = $findActionInGroup($groupedAction)) instanceof Action) {
                                    return $nestedAction;
                                }
                            }

                            return null;
                        };

                        $action = $findActionInGroup($actionGroup);

                        assert($action instanceof Action);
                    } else {
                        $action = clone $action;
                    }

                    $action->record($record);

                    $actionGroup = $action->getGroup();

                    while ($actionGroup instanceof ActionGroup) {
                        $actionGroup->record($record);

                        $actionGroup = $actionGroup->getGroup();
                    }

                    if ($action->isHidden()) {
                        continue;
                    }

                    if ($action->getUrl()) {
                        continue;
                    }

                    return $action->getName();
                }

                return null;
            });

        if (! $table->hasCustomRecordUrl()) {
            $table->recordUrl(function (Model $record, Table $table): ?string {
                foreach (['view', 'edit'] as $action) {
                    $action = $table->getAction($action);

                    if (! $action instanceof Action) {
                        continue;
                    }

                    if (($actionGroup = $action->getRootGroup()) instanceof ActionGroup) {
                        $actionName = $action->getName();
                        $actionGroup = $actionGroup->getClone()->record($record);

                        $findActionInGroup = function (ActionGroup $actionGroup) use (&$findActionInGroup, $actionName): ?Action {
                            foreach ($actionGroup->getActions() as $groupedAction) {
                                if ($groupedAction instanceof Action) {
                                    if ($groupedAction->getName() === $actionName) {
                                        return $groupedAction;
                                    }

                                    continue;
                                }

                                if (($nestedAction = $findActionInGroup($groupedAction)) instanceof Action) {
                                    return $nestedAction;
                                }
                            }

                            return null;
                        };

                        $action = $findActionInGroup($actionGroup);

                        assert($action instanceof Action);
                    } else {
                        $action = clone $action;
                    }

                    $action->record($record);

                    $actionGroup = $action->getGroup();

                    while ($actionGroup instanceof ActionGroup) {
                        $actionGroup->record($record);

                        $actionGroup = $actionGroup->getGroup();
                    }

                    if ($action->isHidden()) {
                        continue;
                    }

                    $url = $action->getUrl();

                    if (! $url) {
                        continue;
                    }

                    return $url;
                }

                return null;
            });
        }

        if ($relatedResource = static::getRelatedResource()) {
            $table->modelLabel($relatedResource::getModelLabel());
            $table->pluralModelLabel($relatedResource::getPluralModelLabel());

            $relatedResource::configureTable($table);

            $table->markRecordTitleAsInherited();
        }

        $reorderAuthorization = $table->getReorderAuthorization();

        $table->authorizeReorder(fn (): bool => $this->canReorder() &&
            $table->evaluate($reorderAuthorization));

        return $table;
    }

    protected function getAssociateAuthorizationResponse(): Response
    {
        return $this->getAuthorizationResponse('associate');
    }

    protected function getAttachAuthorizationResponse(): Response
    {
        return $this->getAuthorizationResponse('attach');
    }

    protected function getCreateAuthorizationResponse(): Response
    {
        return $this->getAuthorizationResponse('create');
    }

    protected function getDeleteAuthorizationResponse(Model $record): Response
    {
        return $this->getAuthorizationResponse('delete', $record);
    }

    protected function getDeleteAnyAuthorizationResponse(): Response
    {
        return $this->getAuthorizationResponse('deleteAny');
    }

    protected function getDetachAuthorizationResponse(Model $record): Response
    {
        return $this->getAuthorizationResponse('detach', $record);
    }

    protected function getDetachAnyAuthorizationResponse(): Response
    {
        return $this->getAuthorizationResponse('detachAny');
    }

    protected function getDissociateAuthorizationResponse(Model $record): Response
    {
        return $this->getAuthorizationResponse('dissociate', $record);
    }

    protected function getDissociateAnyAuthorizationResponse(): Response
    {
        return $this->getAuthorizationResponse('dissociateAny');
    }

    protected function getEditAuthorizationResponse(Model $record): Response
    {
        return $this->getAuthorizationResponse('update', $record);
    }

    protected function getForceDeleteAuthorizationResponse(Model $record): Response
    {
        return $this->getAuthorizationResponse('forceDelete', $record);
    }

    protected function getForceDeleteAnyAuthorizationResponse(): Response
    {
        return $this->getAuthorizationResponse('forceDeleteAny');
    }

    protected function getReorderAuthorizationResponse(): Response
    {
        return $this->getAuthorizationResponse('reorder');
    }

    protected function getReplicateAuthorizationResponse(Model $record): Response
    {
        return $this->getAuthorizationResponse('replicate', $record);
    }

    protected function getRestoreAuthorizationResponse(Model $record): Response
    {
        return $this->getAuthorizationResponse('restore', $record);
    }

    protected function getRestoreAnyAuthorizationResponse(): Response
    {
        return $this->getAuthorizationResponse('restoreAny');
    }

    protected function getViewAnyAuthorizationResponse(): Response
    {
        return $this->getAuthorizationResponse('viewAny');
    }

    protected function getViewAuthorizationResponse(Model $record): Response
    {
        return $this->getAuthorizationResponse('view', $record);
    }

    protected function canAssociate(): bool
    {
        return $this->getAssociateAuthorizationResponse()->allowed();
    }

    protected function canAttach(): bool
    {
        return $this->getAttachAuthorizationResponse()->allowed();
    }

    protected function canCreate(): bool
    {
        return $this->getCreateAuthorizationResponse()->allowed();
    }

    protected function canDelete(Model $record): bool
    {
        return $this->getDeleteAuthorizationResponse($record)->allowed();
    }

    protected function canDeleteAny(): bool
    {
        return $this->getDeleteAnyAuthorizationResponse()->allowed();
    }

    protected function canDetach(Model $record): bool
    {
        return $this->getDetachAuthorizationResponse($record)->allowed();
    }

    protected function canDetachAny(): bool
    {
        return $this->getDetachAnyAuthorizationResponse()->allowed();
    }

    protected function canDissociate(Model $record): bool
    {
        return $this->getDissociateAuthorizationResponse($record)->allowed();
    }

    protected function canDissociateAny(): bool
    {
        return $this->getDissociateAnyAuthorizationResponse()->allowed();
    }

    protected function canEdit(Model $record): bool
    {
        return $this->getEditAuthorizationResponse($record)->allowed();
    }

    protected function canForceDelete(Model $record): bool
    {
        return $this->getForceDeleteAuthorizationResponse($record)->allowed();
    }

    protected function canForceDeleteAny(): bool
    {
        return $this->getForceDeleteAnyAuthorizationResponse()->allowed();
    }

    protected function canReorder(): bool
    {
        return $this->getReorderAuthorizationResponse()->allowed();
    }

    protected function canReplicate(Model $record): bool
    {
        return $this->getReplicateAuthorizationResponse($record)->allowed();
    }

    protected function canRestore(Model $record): bool
    {
        return $this->getRestoreAuthorizationResponse($record)->allowed();
    }

    protected function canRestoreAny(): bool
    {
        return $this->getRestoreAnyAuthorizationResponse()->allowed();
    }

    protected function canViewAny(): bool
    {
        return $this->getViewAnyAuthorizationResponse()->allowed();
    }

    protected function canView(Model $record): bool
    {
        return $this->getViewAuthorizationResponse($record)->allowed();
    }

    #[Unexposed]
    public function getAuthorizationResponse(string $action, ?Model $record = null): Response
    {
        if (static::shouldSkipAuthorization()) {
            return Response::allow();
        }

        if (
            ($relatedResource = static::getRelatedResource()) &&
            (blank($record) || is_a($record, $relatedResource::getModel()))
        ) {
            $method = match ($action) {
                'update' => 'getEditAuthorizationResponse',
                default => 'get' . Str::lcfirst($action) . 'AuthorizationResponse',
            };

            return method_exists($relatedResource, $method)
                ? $relatedResource::{$method}($record)
                : $relatedResource::getAuthorizationResponse($action, $record);
        }

        return get_authorization_response($action, $record ?? $this->getTable()->getModel(), static::shouldCheckPolicyExistence());
    }

    protected function can(string $action, ?Model $record = null): bool
    {
        return $this->getAuthorizationResponse($action, $record)->allowed();
    }

    protected function getOverriddenAuthorizationResponse(string $method, ?Model $record = null): ?Response
    {
        // `AssociateAction`, `AttachAction`, `DetachAction`, `DissociateAction` and their bulk versions do not check model policies by default, so their `get*AuthorizationResponse()` methods are only used when a class overrides them.
        if ((new ReflectionMethod($this, $method))->getDeclaringClass()->getName() === self::class) {
            return null;
        }

        return $record instanceof Model ? $this->{$method}($record) : $this->{$method}();
    }

    #[Unexposed]
    public static function getRelationshipTitle(): string
    {
        if (filled(static::$relationshipTitle)) {
            return static::$relationshipTitle;
        }

        if ($relatedResource = static::getRelatedResource()) {
            return $relatedResource::getTitleCasePluralModelLabel();
        }

        return (string) str(static::getRelationshipName())
            ->kebab()
            ->replace('-', ' ')
            ->ucwords();
    }
}
