<?php

namespace Filament\Actions\Files;

use Filament\Actions\ActionReceiptIdentity;
use Filament\Actions\ActionReceipts;
use Filament\Actions\Imports\Importer;
use Filament\Actor;
use Filament\Context;
use Filament\Http\AuthenticatePanel;
use Filament\Http\DownloadFile;
use Filament\Localization;
use Filament\Notifications\Notification;
use Filament\Panel;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\NullDispatcher;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as LaravelNotification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Traits\Localizable;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/** @internal */
class ProcessFile implements ShouldBeEncrypted, ShouldQueue
{
    use Localizable;
    use Queueable;

    public int $tries = 1;

    private readonly string $locale;

    private bool $import = false;

    /** @var array{disk: string, path: string} | null */
    private ?array $report = null;

    /** @param array<string, mixed> $payload */
    public function __construct(
        private readonly string $receiptId,
        private readonly array $payload,
    ) {
        $this->import = isset($payload['importer']);
        $this->locale = app()->getLocale();
        array_walk_recursive($payload, static function (mixed $value): void {
            if (! is_scalar($value) && $value !== null) {
                throw new InvalidArgumentException('File jobs only accept scalar data.');
            }
        });
    }

    public function handle(ActionReceipts $receipts): void
    {
        if ($this->import) {
            try {
                DB::transaction(function () use ($receipts): void {
                    // Serialize deliveries before the first row, not just when publishing the result.
                    $receipts->lockAccepted($this->receiptId);
                    $this->run($receipts, $receipts->acceptedIdentity($this->receiptId));
                });
            } catch (Throwable $exception) {
                // A deferred constraint can leave SQLite's transaction open after Laravel has unwound it.
                $connection = DB::connection()->getRawPdo();

                if (DB::transactionLevel() === 0 && $connection instanceof PDO && $connection->inTransaction()) {
                    $connection->rollBack();
                }

                // A lost commit acknowledgement can still leave a published notification.
                if ($receipts->fail($this->receiptId) && $this->report !== null) {
                    Storage::disk($this->report['disk'])->delete($this->report['path']);
                }

                // The exception message and trace can include sensitive cells.
                Log::error('Import job failed.', ['type' => $exception::class]);
            }

            self::deleteInput($this->payload);

            return;
        }

        $identity = $receipts->acceptedIdentity($this->receiptId);

        try {
            $this->run($receipts, $identity);
        } catch (Throwable $exception) {
            $receipts->fail($this->receiptId);
            report($exception);
        }
    }

    private function run(ActionReceipts $receipts, ?ActionReceiptIdentity $identity): void
    {
        if ($identity === null) {
            return;
        }

        $tenant = $this->payload['tenant'] ?? null;

        if ($identity->panel === null || $identity->target !== null || (! is_string($tenant) && ! is_int($tenant) && $tenant !== null)) {
            abort(404);
        }

        FileAccess::onPage($identity->panel, $this->payload, $tenant === null ? null : (string) $tenant, function (Request $request, Panel $panel) use ($receipts, $identity): void {
            $this->withLocale($this->locale, fn () => $this->process($receipts, $identity, $request, $panel));
        });
    }

    public function failed(?Throwable $exception): void
    {
        app(ActionReceipts::class)->unknown($this->receiptId);

        if ($this->import) {
            self::deleteInput($this->payload);
        }
    }

    /** @param array<string, mixed> $payload */
    public static function deleteInput(array $payload): void
    {
        $disk = $payload['inputDisk'] ?? null;
        $path = $payload['inputPath'] ?? null;

        if (is_string($disk) && is_string($path) && preg_match('~^filament-imports/[a-zA-Z0-9_-]+\.csv$~D', $path)) {
            rescue(static fn (): bool => Storage::disk($disk)->delete($path), report: false);
        }
    }

    private function process(ActionReceipts $receipts, ActionReceiptIdentity $identity, Request $request, Panel $panel): void
    {
        $provider = config()->string("auth.guards.{$identity->guard}.provider");
        $user = Auth::createUserProvider($provider)?->retrieveById($identity->requesterId);

        if (! $user instanceof Model || ! $user->exists || $user->getMorphClass() !== $identity->requesterType || Actor::user($user)->name !== $identity->requesterId) {
            abort(404);
        }

        $previousDriver = Auth::getDefaultDriver();
        $resolver = Auth::userResolver();
        $guard = Auth::guard($identity->guard);
        $previous = $guard->hasUser() ? $guard->user() : null;
        $events = $guard instanceof SessionGuard ? $guard->getDispatcher() : null;

        if (! method_exists($guard, 'forgetUser')) {
            throw new RuntimeException('File jobs require a guard that can forget the requester.');
        }

        try {
            Auth::shouldUse($identity->guard);

            // Restoring a requester is not a new sign-in.
            if ($guard instanceof SessionGuard && $events !== null) {
                $guard->setDispatcher(new NullDispatcher($events));
            }

            $guard->setUser($user);
            $request->setUserResolver(Auth::userResolver());
            $panel->bootPlugins();

            // Replay authorization without running session or other HTTP-only middleware in the worker.
            foreach (app(Router::class)->gatherRouteMiddleware($request->route() ?? abort(404)) as $middleware) {
                if ($middleware === AuthenticatePanel::class) {
                    app(AuthenticatePanel::class)->handle($request, static fn () => response()->noContent(), 'api');
                } elseif ($this->import && is_string($middleware) && str_starts_with($middleware, Authenticate::class . ':')) {
                    abort_unless(in_array($identity->guard, explode(',', substr($middleware, strlen(Authenticate::class) + 1)), true), 403);
                } elseif (is_string($middleware) && str_starts_with($middleware, Authorize::class . ':')) {
                    app(Authorize::class)->handle($request, static fn () => response()->noContent(), ...explode(',', substr($middleware, strlen(Authorize::class) + 1)));
                }
            }

            $tenant = $panel->hasTenancy() ? $panel->identifyTenant($request) : null;
            $key = $tenant?->getKey();
            $tenantId = is_string($key) || is_int($key) ? (string) $key : null;

            abort_unless($tenant?->getMorphClass() === $identity->tenantType && $tenantId === $identity->tenantId, 404);

            $context = app(Context::class, ['request' => $request]);
            $component = $this->payload['component'] ?? null;

            if (! is_string($component)) {
                abort(404);
            }

            [$action, $context] = FileAccess::resolve($context, $tenant, $identity->resource, $identity->action, $component, $identity->mount, $this->import);
            $result = $action->processFile($context, $this->payload);

            try {
                if ($this->import && (! DB::transactionLevel() || ! DB::connection()->getPdo()->inTransaction())) {
                    throw new RuntimeException('The import lost its transaction.');
                }

                $this->publish($receipts, $identity, $context, $user, $result);
            } finally {
                if ($result->path !== null) {
                    unlink($result->path);
                }
            }
        } finally {
            Auth::setDefaultDriver($previousDriver);
            Auth::resolveUsersUsing($resolver);

            if ($previous === null) {
                $guard->forgetUser();
            } else {
                $guard->setUser($previous);
            }

            if ($guard instanceof SessionGuard && $events !== null) {
                $guard->setDispatcher($events);
            }
        }
    }

    private function publish(ActionReceipts $receipts, ActionReceiptIdentity $identity, Context $context, Model & Authenticatable $user, FileResult $result): void
    {
        if ($this->import && $result->failed === 0) {
            $this->notify($receipts, $identity, $context, $user, $result, null);

            return;
        }

        if ($result->path === null) {
            throw new RuntimeException('Missing completed file.');
        }

        FileDisk::validate($result->disk);
        FileDisk::validateName($result->name);
        $disk = Storage::disk($result->disk);

        // Concurrent deliveries must never overwrite or clean up another attempt's file.
        $path = 'filament-files/' . bin2hex(random_bytes(32)) . '/' . $result->name;
        $stream = fopen($result->path, 'rb');

        if ($stream === false) {
            throw new RuntimeException('Could not open the completed file.');
        }

        $published = false;

        try {
            if (! $disk->put($path, $stream, ['visibility' => 'private'])) {
                throw new RuntimeException('Could not store the completed file.');
            }

            if ($this->import) {
                $published = $this->notify($receipts, $identity, $context, $user, $result, $path);
                $this->report = ['disk' => $result->disk, 'path' => $path];
            } else {
                $published = DB::transaction(fn (): bool => $this->notify($receipts, $identity, $context, $user, $result, $path));
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }

            if (! $published) {
                $disk->delete($path);
            }
        }
    }

    private function notify(ActionReceipts $receipts, ActionReceiptIdentity $identity, Context $context, Model & Authenticatable $user, FileResult $result, ?string $path): bool
    {
        $notification = Notification::make()->title($result->title)->body($result->body);
        $data = ['rows' => $result->rows];

        if ($this->import) {
            $data += ['failed' => $result->failed, 'skipped' => $result->skipped];
        }

        if (! $this->import || $result->failed === 0) {
            $settled = $receipts->complete($this->receiptId, $data);
            $notification->success();
        } elseif ($result->rows > 0) {
            $settled = $receipts->partialSuccess($this->receiptId, $data);
            $notification->warning();
        } else {
            $settled = $receipts->fail($this->receiptId, $data);
            $notification->danger();
        }

        if (! $settled) {
            if ($this->import) {
                throw new RuntimeException('Could not settle the import receipt.');
            }

            return false;
        }

        if ($path !== null) {
            $url = DownloadFile::url($context, $user, $identity, $result->disk, $path, $this->import);
            $label = Localization::get($this->import ? 'filament-actions::import.notifications.completed.actions.download_failed_rows_csv.label' : 'filament-actions::files.download.label');
            $notification->body(new HtmlString(e($result->body) . ' <a href="' . e($url) . '">' . e($label) . '</a>'));
        }

        if ($this->import) {
            /** @var class-string<Importer> $importer */
            $importer = $this->payload['importer'];
            $notification = $importer::modifyCompletedNotification($notification, $result->rows, $result->failed, $result->skipped);
        }

        // Store the notification with the winning transition, without queuing a second job.
        LaravelNotification::sendNow($user, $notification->toDatabase());

        return true;
    }
}
