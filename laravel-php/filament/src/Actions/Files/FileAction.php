<?php

namespace Filament\Actions\Files;

use Filament\Actions\ExportAction;
use Filament\Actions\ImportAction;
use Filament\Actions\RecordAction;
use Filament\Context;
use Filament\Http\QueuedPage;
use Filament\Page;
use Filament\Resources\Record;
use Filament\Schemas\ComponentOrigin;
use Filament\Schemas\Tree;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/** @internal */
abstract class FileAction extends RecordAction
{
    use HandlesFileRows;

    protected function recordAccess(Model | Record | null $record): Response
    {
        return $this->records()->authorization('viewAny');
    }

    /** @return array{class-string<Model>, ?string, string} */
    protected static function fileModelIdentity(Model $model): array
    {
        return [$model::class, $model->getConnection()->getName(), $model->getTable()];
    }

    protected function fileMount(Context $context): string
    {
        abort_unless($this->handler === StartFile::class && $this->hasResultAuthorization(), 404);
        $records = $this->records($context);
        $model = $records->getModelPrototype() ?? $records->scopedQuery()->getModel();
        $processor = match (true) {
            $this instanceof ImportAction => $this->getImporter(),
            $this instanceof ExportAction => $this->getExporter(),
            default => abort(404),
        };

        return hash('sha256', json_encode([
            QueuedPage::origin($context), ComponentOrigin::key($context) ?? abort(404),
            static::class, $processor, self::fileModelIdentity($model), $this->resource?->getSlug(),
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array{self, Context} */
    public static function resolveMountedAction(Context $context, Page $page, string $component, ?self $registered, ?string $mount, bool $import): array
    {
        $tree = new Tree($page->getPageSchema(), $context, $context->state);
        $entry = $tree->find($component) ?? abort(404);
        $action = $entry->component;

        if (! $action instanceof self || ($action instanceof ImportAction) !== $import || $action->getRegistration() !== $registered?->getRegistration()
            || ($registered !== null && ($action::class !== $registered::class || $action->resource() !== $registered->resource()))) {
            abort(404);
        }

        $action->ensureRegistered?->__invoke($context);
        abort_if($entry->isHidden($context, $context->state) || $entry->isDisabled($context, $context->state), 404);
        $context = $entry->context($context, $context->state);

        if ($mount !== null && $action->fileMount($context) !== $mount) {
            abort(404);
        }

        return [$action, $context];
    }

    /** @param array<string, mixed> $payload */
    abstract public function processFile(Context $context, array $payload): FileResult;
}
