<?php

namespace Filament\Actions\Files;

use Filament\Actions\ImportAction;
use Filament\Actions\ResourceAction;
use Filament\Context;
use Filament\Page;
use Filament\Schemas\Tree;

/** @internal */
abstract class FileAction extends ResourceAction
{
    use HandlesFileRows;

    /** @return array{self, Context} */
    public static function resolveMountedAction(Context $context, Page $page, string $component, string $name, ?self $registered, bool $import): array
    {
        $tree = new Tree($page->getPageSchema(), $context, $context->state);
        $entry = $tree->find($component) ?? abort(404);
        $action = $entry->component;

        if (! $action instanceof self || ($action instanceof ImportAction) !== $import) {
            abort(404);
        }

        if ($registered === null) {
            abort_unless($action->isStandaloneImport() && $action->getKey() === $name, 404);
        } elseif ($action::class !== $registered::class || $action->getRegistration() !== $registered->getRegistration() || $action->resource() !== $registered->resource()) {
            abort(404);
        }

        $action->ensureRegistered?->__invoke($context);
        abort_if($entry->isHidden($context, $context->state) || $entry->isDisabled($context, $context->state), 404);

        return [$action, $entry->context($context, $context->state)];
    }

    /** @param array<string, mixed> $payload */
    abstract public function processFile(Context $context, array $payload): FileResult;
}
