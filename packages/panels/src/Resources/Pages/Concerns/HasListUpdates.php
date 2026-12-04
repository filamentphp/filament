<?php

namespace Filament\Resources\Pages\Concerns;

use Filament\Facades\Filament;
use Filament\Resources\Events\ResourceListChangedBroadcast;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Facades\FilamentRealtime;
use Filament\Tables\Columns\Contracts\Editable;
use Filament\Tables\Enums\PaginationMode;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Renderless;
use WeakMap;

trait HasListUpdates
{
    #[Unexposed]
    public function hasLiveListUpdates(): bool
    {
        return static::getResource()::hasLiveListUpdates()
            && Filament::getCurrentOrDefaultPanel()->hasBroadcasting()
            && filled(config('filament.broadcasting.echo'))
            && filled(FilamentRealtime::getSubscription(static::getResource()::getModel())?->getEvents())
            && ($this->getListBroadcastChannel() !== null);
    }

    #[Unexposed]
    public function getListBroadcastChannel(): ?string
    {
        $panel = Filament::getCurrentOrDefaultPanel();
        $resource = static::getResource();
        $table = $this->getTable();
        $tenant = Filament::getTenant();

        if (
            ($panel->getModelResource($resource::getModel()) !== $resource) ||
            $resource::getParentResourceRegistration() ||
            (
                $panel->hasTenancy() &&
                $resource::isScopedToTenant() &&
                (! $tenant)
            ) ||
            (! $table->isLoaded()) ||
            (! $table->hasQuery()) ||
            ($table->getPaginationMode() === PaginationMode::Cursor)
        ) {
            return null;
        }

        foreach ($table->getColumns() as $column) {
            if ($column instanceof Editable) {
                return null;
            }
        }

        $model = $table->getQuery()?->getModel();

        if ((! $model) || ($model::class !== $resource::getModel())) {
            return null;
        }

        return ResourceListChangedBroadcast::getChannel($panel, $resource, $model, $tenant);
    }

    /** @return array<string, mixed> */
    #[Exposed]
    #[Renderless]
    public function authorizeListUpdates(string $channel, string $socketId): array
    {
        $this->authorizeAccess();
        abort_unless($this->hasLiveListUpdates(), 403);
        abort_unless($channel === $this->getListBroadcastChannel(), 403);

        Validator::make(['socketId' => $socketId], ['socketId' => ['required', 'regex:/\A\d+\.\d+\z/']])->validate();

        $request = clone request();
        $request->replace(['channel_name' => 'private-' . $channel, 'socket_id' => $socketId]);

        return Broadcast::connection()->validAuthenticationResponse($request, true);
    }

    #[Exposed]
    #[Renderless]
    public function refreshListPage(string $channel, ?string $fingerprint): bool
    {
        $this->authorizeAccess();
        abort_unless($this->hasLiveListUpdates(), 403);
        abort_unless($channel === $this->getListBroadcastChannel(), 403);

        if ($this->mountedActions || $this->isTableReordering()) {
            return true;
        }

        $this->flushCachedTableRecords();

        if (blank($fingerprint) || ($fingerprint !== $this->getListPageFingerprint())) {
            $this->forceRender();
        }

        return true;
    }

    #[Unexposed]
    public function renderingHasListUpdates(): void
    {
        if ($this->getCachedTabs() && $this->hasLiveListUpdates()) {
            // The tabs render before the page root writes its fingerprint. Both need the same badge values.
            $this->getListTabBadges();
        }
    }

    /** @return array<array-key, string | null> */
    protected function getListTabBadges(): array
    {
        $tabs = $this->getCachedTabs() ? $this->getSchema('content')?->getComponent('resourceTabs') : null;

        if (! $tabs instanceof Tabs) {
            return [];
        }

        $badges = [];

        foreach ($tabs->getChildSchema()->getComponents(withOriginalKeys: true) as $key => $tab) {
            if ((! $tab instanceof Tab) || $tab->isBadgeLazyLoaded()) {
                continue;
            }

            $badges[$key] = $badge = $tab->getBadge();

            // Render the same value that was compared, without repeating its count query.
            if ($tab->hasBadge()) {
                $tab->badge(static fn (): ?string => $badge);
            }
        }

        return $badges;
    }

    #[Unexposed]
    public function getListPageFingerprint(): ?string
    {
        $table = $this->getTable();

        if (
            $table->getGrouping() ||
            $table->hasColumnsLayout() ||
            $table->hasSummary(null) ||
            $table->getContent() ||
            $table->getContentFooter()
        ) {
            return null;
        }

        $records = $this->getTableRecords();
        $page = ['tabBadges' => $this->getListTabBadges()];
        $seen = new WeakMap;

        if ($table->isSelectionEnabled()) {
            $page['selectableRecordsCount'] = $table->getRenderedSelectableRecordsCount() ?? $table->getAllSelectableRecordsCount();
        }

        if ($records instanceof Paginator) {
            $page[] = [
                $records->currentPage(),
                $records->perPage(),
                $records->hasMorePages(),
                ($records instanceof LengthAwarePaginator) ? $records->total() : null,
            ];
        }

        foreach ($records as $record) {
            $page[] = $this->getListRecordFingerprintData($record, $seen);
        }

        // Only the keyed digest leaves the server, including for hidden attributes.
        return hash_hmac('sha256', serialize($page), app('encrypter')->getKey());
    }

    /**
     * @param  WeakMap<object, int>  $seen
     * @return array<mixed>
     */
    protected function getListRecordFingerprintData(Model $record, WeakMap $seen): array
    {
        // Inverse relationships can point back to a model already on this page.
        if (isset($seen[$record])) {
            return ['reference' => $seen[$record]];
        }

        $seen[$record] = count($seen);
        $relations = [];

        foreach ($record->getRelations() as $name => $relation) {
            $relations[$name] = match (true) {
                $relation instanceof Model => $this->getListRecordFingerprintData($relation, $seen),
                $relation instanceof Collection => $relation
                    ->map(fn (Model $relatedRecord): array => $this->getListRecordFingerprintData($relatedRecord, $seen))
                    ->all(),
                default => $relation,
            };
        }

        return [$record::class, $record->getRawOriginal(), $relations];
    }
}
