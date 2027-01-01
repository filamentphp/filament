<?php

namespace Filament\Http;

use Filament\Actions\ActionReceiptIdentity;
use Filament\Actions\Files\FileAccess;
use Filament\Actions\Files\FileDisk;
use Filament\Context;
use Filament\Notifications\DatabaseNotifications;
use Filament\Panel;
use Filament\Schemas\ComponentOrigin;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** @internal */
class DownloadFile
{
    public static function url(Context $context, Model & Authenticatable $user, ActionReceiptIdentity $identity, string $disk, string $path, bool $import): string
    {
        $tenant = $context->request->route()?->originalParameter('tenant');
        $file = Crypt::encryptString(json_encode([
            'owner' => new DatabaseNotifications($context, $user)->token(),
            ...QueuedPage::origin($context),
            'component' => ComponentOrigin::key($context),
            'resource' => $identity->resource,
            'action' => $identity->action,
            'import' => $import,
            'mount' => $identity->mount,
            'disk' => $disk,
            'path' => $path,
        ], JSON_THROW_ON_ERROR));

        return route("filament.{$identity->panel}.files.download", array_filter(['tenant' => $tenant, 'file' => $file], is_string(...)), false);
    }

    public function __invoke(Request $request): StreamedResponse
    {
        $user = $request->user();

        if (! $user instanceof Authenticatable || ! $user instanceof Model) {
            abort(401);
        }

        $file = $request->query('file');

        if (! is_string($file)) {
            abort(404);
        }

        try {
            $data = json_decode(Crypt::decryptString($file), true);
        } catch (DecryptException) {
            abort(404);
        }

        $owner = new DatabaseNotifications(app(Context::class, ['request' => $request]), $user)->token();

        if (! is_array($data) || ($data['owner'] ?? null) !== $owner || ! is_string($data['component'] ?? null)
            || ! is_string($data['action'] ?? null) || ! is_string($data['disk'] ?? null) || ! is_string($data['path'] ?? null)) {
            abort(404);
        }

        $resource = $data['resource'] ?? null;
        $mount = $data['mount'] ?? null;

        if (($resource !== null && ! is_string($resource)) || ($mount !== null && ! is_string($mount))) {
            abort(404);
        }

        $tenant = $request->attributes->get('filament.tenant');
        /** @var ?string $key */
        $key = $request->route()?->originalParameter('tenant');
        QueuedPage::onPage(Panel::fromRequest($request)->getId(), array_filter($data, is_string(...), ARRAY_FILTER_USE_KEY), $key, static function (Request $origin) use ($request, $tenant, $data, $resource, $mount): void {
            $origin->setUserResolver($request->getUserResolver());
            FileAccess::resolve(app(Context::class, ['request' => $origin]), $tenant instanceof Model ? $tenant : null, $resource, $data['action'], $data['component'], $mount, ($data['import'] ?? false) === true);
        });

        try {
            FileDisk::validate($data['disk']);
        } catch (LogicException) {
            abort(404);
        }

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk($data['disk']);
        abort_unless($disk->fileExists($data['path']), 404);

        return $disk->download($data['path'], headers: [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
