<?php

namespace Filament\Actions\Files;

use Filament\Actions\ResourceAction;
use Filament\Context;
use Filament\Page;
use Filament\Schemas\Tree;

/** @internal */
abstract class FileAction extends ResourceAction
{
    use HandlesFileRows;

    /** @return array{self, Context} */
    public function resolveMountedAction(Context $context, Page $page, string $component): array
    {
        $tree = new Tree($page->getPageSchema(), $context, $context->state);
        $entry = $tree->find($component) ?? abort(404);
        $action = $entry->component;

        if (! $action instanceof self || $action::class !== static::class || $action->getRegistration() !== $this->getRegistration() || $action->resource() !== $this->resource()) {
            abort(404);
        }

        $action->ensureRegistered?->__invoke($context);
        abort_if($entry->isHidden($context, $context->state) || $entry->isDisabled($context, $context->state), 404);

        return [$action, $entry->context($context, $context->state)];
    }

    /** @param array<string, mixed> $payload */
    abstract public function processFile(Context $context, array $payload): FileResult;
}
