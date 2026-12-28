<?php

namespace Filament\Actions\Files;

use Filament\Actions\ActionReceiptIdentity;
use Filament\Actions\ActionReceipts;
use Filament\Actor;
use Filament\Context;
use Filament\Http\AuthenticatePanel;
use Filament\Http\DownloadFile;
use Filament\Localization;
use Filament\Notifications\Notification;
use Filament\Panel;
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
use Illuminate\Support\Facades\Notification as LaravelNotification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Traits\Localizable;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** @internal */
class ProcessFile implements ShouldBeEncrypted, ShouldQueue
{
    use Localizable;
    use Queueable;

    public int $tries = 1;

    private readonly string $locale;

    /** @param array<string, mixed> $payload */
    public function __construct(
        private readonly string $receiptId,
        private readonly array $payload,
    ) {
        $this->locale = app()->getLocale();
        array_walk_recursive($payload, static function (mixed $value): void {
            if (! is_scalar($value) && $value !== null) {
                throw new InvalidArgumentException('File jobs only accept scalar data.');
            }
        });
    }

    public function handle(ActionReceipts $receipts): void
    {
        $identity = $receipts->acceptedIdentity($this->receiptId);

        if ($identity === null) {
            return;
        }

        try {
            $tenant = $this->payload['tenant'] ?? null;

            if ($identity->panel === null || $identity->target !== null || (! is_string($tenant) && ! is_int($tenant) && $tenant !== null)) {
                abort(404);
            }

            FileAccess::onPage($identity->panel, $this->payload, $tenant === null ? null : (string) $tenant, function (Request $request, Panel $panel) use ($receipts, $identity): void {
                $this->withLocale($this->locale, fn () => $this->process($receipts, $identity, $request, $panel));
            });
        } catch (Throwable $exception) {
            $receipts->fail($this->receiptId);
            report($exception);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(ActionReceipts::class)->unknown($this->receiptId);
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

            [$action, $context] = FileAccess::resolve($context, $tenant, $identity->resource, $identity->action, $component);
            $result = $action->processFile($context, $this->payload);

            try {
                $this->publish($receipts, $identity, $context, $user, $result);
            } finally {
                unlink($result->path);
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

            $published = DB::transaction(function () use ($receipts, $identity, $context, $user, $result, $path): bool {
                if (! $receipts->complete($this->receiptId, ['rows' => $result->rows])) {
                    return false;
                }

                $url = DownloadFile::url($context, $user, $identity, $result->disk, $path);
                $notification = Notification::make()->success()->title($result->title)
                    ->body(new HtmlString(e($result->body) . ' <a href="' . e($url) . '">' . e(Localization::get('filament-actions::files.download.label')) . '</a>'));

                // Store the link with the winning transition, without queuing a second job.
                LaravelNotification::sendNow($user, $notification->toDatabase());

                return true;
            });
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }

            if (! $published) {
                $disk->delete($path);
            }
        }
    }
}
