<?php

namespace Filament\Resources\Pages\Concerns;

use Filament\Facades\Filament;
use Filament\Resources\Events\ListChangedBroadcast;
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

trait HasLiveListUpdates
{
    /** @var WeakMap<object, array<mixed>> */
    protected WeakMap $listRecordsFingerprintData;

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

        return ListChangedBroadcast::getChannel($panel, $resource, $model, $tenant);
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
    public function renderingHasLiveListUpdates(): void
    {
        if (! $this->hasLiveListUpdates()) {
            return;
        }

        // The table renders before the page root writes its fingerprint. Both need the same badge
        // values, and the records must be compared without relationships that rendering lazy-loads.
        if ($this->getCachedTabs()) {
            $this->getListTabBadges();
        }

        if ($this->canFingerprintListPage()) {
            $this->getListRecordsFingerprintData();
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
        if (! $this->canFingerprintListPage()) {
            return null;
        }

        $table = $this->getTable();

        $page = [
            'tabBadges' => $this->getListTabBadges(),
            'records' => $this->getListRecordsFingerprintData(),
        ];

        if ($table->isSelectionEnabled()) {
            $page['selectableRecordsCount'] = $table->getRenderedAllSelectableRecordsCount() ?? $table->getAllSelectableRecordsCount();
        }

        // Only the keyed digest leaves the server, including for hidden attributes.
        return hash_hmac('sha256', serialize($page), app('encrypter')->getKey());
    }

    protected function canFingerprintListPage(): bool
    {
        $table = $this->getTable();

        // These render values that the records alone don't capture, so the page always re-renders.
        return ! (
            $table->getGrouping() ||
            $table->hasColumnsLayout() ||
            $table->hasSummary(null) ||
            $table->getContent() ||
            $table->getContentFooter()
        );
    }

    /** @return array<mixed> */
    protected function getListRecordsFingerprintData(): array
    {
        $records = $this->getTableRecords();

        // Captured once per set of records, so later lazy loading does not change it.
        $this->listRecordsFingerprintData ??= new WeakMap;

        if (isset($this->listRecordsFingerprintData[$records])) {
            return $this->listRecordsFingerprintData[$records];
        }

        $data = [];
        $seen = new WeakMap;

        if ($records instanceof Paginator) {
            $data[] = [
                $records->currentPage(),
                $records->perPage(),
                $records->hasMorePages(),
                ($records instanceof LengthAwarePaginator) ? $records->total() : null,
            ];
        }

        foreach ($records as $record) {
            $data[] = $this->getListRecordFingerprintData($record, $seen);
        }

        return $this->listRecordsFingerprintData[$records] = $data;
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
                    ->map(fn (mixed $relatedRecord): mixed => ($relatedRecord instanceof Model) ? $this->getListRecordFingerprintData($relatedRecord, $seen) : $relatedRecord)
                    ->all(),
                default => $relation,
            };
        }

        return [$record::class, $record->getRawOriginal(), $relations];
    }
}
