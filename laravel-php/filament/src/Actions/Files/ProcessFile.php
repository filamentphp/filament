<?php

namespace Filament\Actions\Files;

use Filament\Actions\ActionReceiptIdentity;
use Filament\Actions\ActionReceipts;
use Filament\Actions\Imports\Importer;
use Filament\Context;
use Filament\Http\DownloadFile;
use Filament\Http\QueuedPage;
use Filament\Localization;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as LaravelNotification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/** @internal */
class ProcessFile implements ShouldBeEncrypted, ShouldQueue
{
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

        abort_if($identity->target !== null, 404);

        QueuedPage::run([
            ...array_intersect_key($this->payload, array_flip(['route', 'page', 'record', 'parents', 'query', 'tenant'])),
            'panel' => $identity->panel,
            'guard' => $identity->guard,
            'requesterType' => $identity->requesterType,
            'requesterId' => $identity->requesterId,
            'tenantType' => $identity->tenantType,
            'tenantId' => $identity->tenantId,
            'locale' => $this->locale,
        ], function (Context $context, Authenticatable $user) use ($receipts, $identity): void {
            $component = $this->payload['component'] ?? null;

            if (! $user instanceof Model || ! is_string($component)) {
                abort(404);
            }

            [$action, $context] = FileAccess::resolve($context, downloadTenant: null, resource: $identity->resource, action: $identity->action, component: $component, mount: $identity->mount, import: $this->import);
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

    private function publish(ActionReceipts $receipts, ActionReceiptIdentity $identity, Context $context, Model & Authenticatable $user, FileResult $result): void
    {
        if ($this->import && $result->failed === 0) {
            $this->notify($receipts, $identity, $context, $user, $result, path: null);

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
