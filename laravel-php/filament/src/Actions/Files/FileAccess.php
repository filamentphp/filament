<?php

namespace Filament\Actions\Files;

use Filament\Context;
use Filament\Http\QueuedPage;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** @internal */
class FileAccess
{
    /** @return array{FileAction, Context} */
    public static function resolve(Context $context, ?Model $downloadTenant, ?string $resource, string $action, string $component, ?string $mount, bool $import): array
    {
        $request = $context->request;
        $panel = Panel::fromRequest($request);

        if ($downloadTenant !== null) {
            QueuedPage::bindTenant($request, $downloadTenant);
        }

        /** @var string $slug */
        $slug = $request->route('filamentPage');
        $page = $panel->getPage($slug);

        if ($resource === null) {
            abort_if($mount === null, 404);
            [$mounted, $context] = FileAction::resolveMountedAction($context, $page, $component, registered: null, mount: $mount, import: $import);
            abort_unless($mounted->getKey() === $action, 404);

            return [$mounted, $context];
        }

        try {
            $owner = $panel->getResource($resource);
            $registered = $owner->getAction($action);
        } catch (LogicException) {
            abort(404);
        }

        if (! $panel->hasRegisteredResource($owner) || ! $registered instanceof FileAction
            || $registered->getRegistration() !== [$resource, $action] || $registered->isHidden($context) || $registered->isDisabled($context)) {
            abort(404);
        }

        return FileAction::resolveMountedAction($context, $page, $component, $registered, $mount, $import);
    }
}
