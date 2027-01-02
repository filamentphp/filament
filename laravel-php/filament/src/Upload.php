<?php

namespace Filament;

use Aws\Exception\AwsException;
use Aws\ResultInterface;
use Closure;
use DateTimeInterface;
use Filament\Actions\Files\FileDisk;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Item;
use Filament\Forms\PendingUploadMoves;
use Filament\Schemas\ComponentOrigin;
use Filament\Schemas\ResolvedComponent;
use finfo;
use GuzzleHttp\Psr7\StreamWrapper;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\CorruptedPathDetected;
use League\Flysystem\FilesystemException;
use League\Flysystem\PathTraversalDetected;
use League\Flysystem\WhitespacePathNormalizer;
use LogicException;
use Psr\Http\Message\StreamInterface;
use ReflectionFunction;
use ReflectionParameter;
use stdClass;

/**
 * @phpstan-type UploadFile array{reference: string, size: int, mimeType: string, previewUrl?: string, openUrl?: string, thumbnailUrl?: string, downloadUrl?: string}
 * @phpstan-type CheckedFile array{disk: string, path: string, size: int, mimeType: string}
 * @phpstan-type S3Object array{body: StreamInterface, length: int, modified: mixed}
 */
class Upload
{
    private const string TEMPORARY_PREFIX = 'filament-uploads/';

    private const string SIMPLE_NAME = '/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,127}\z/';

    private const array DEFAULT_FILE_TYPES = ['image/jpeg', 'image/png'];

    private const int MAX_PARTS = 1000;

    private const int MAX_PUT_BYTES = 5 * 1024 ** 3;

    protected ?Context $context = null;

    protected ResolvedComponent $entry;

    protected string $temporaryDisk = 'local';

    protected int $expiresAfter = 3600;

    protected bool $isDirect = false;

    protected int $rateLimit = 60;

    protected int $metadataRateLimit = 60;

    protected ?Closure $scopeUsing = null;

    /** @var list<string> */
    protected array $acceptedFileTypes = self::DEFAULT_FILE_TYPES;

    protected int $maxSize = 12 * 1024;

    protected ?int $minSize = null;

    protected ?int $chunkSize = null;

    protected string | Closure | null $diskName = null;

    protected string | Closure | null $directory = null;

    protected string | Closure | null $visibility = null;

    protected ?Closure $getUploadedFileNameForStorageUsing = null;

    protected ?Closure $acceptUsing = null;

    protected ?Closure $resolveExistingUsing = null;

    /** @var Closure(Context): bool | null */
    protected ?Closure $canAttach = null;

    protected ?Closure $previewUrlUsing = null;

    protected ?Closure $getOpenableFileUrlUsing = null;

    protected ?Closure $thumbnailUrlUsing = null;

    protected ?Closure $getDownloadableFileUrlUsing = null;

    public function __construct(
        protected string $name,
    ) {}

    public static function make(string $name): static
    {
        return app(static::class, ['name' => $name]);
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @param Closure(Context): bool $canAttach */
    public function forAttachments(Closure $canAttach): static
    {
        $upload = clone $this;
        $upload->canAttach = $canAttach;

        return $upload;
    }

    /** @internal */
    public function bind(Context $context, ResolvedComponent $entry): static
    {
        $upload = clone $this;
        $upload->context = $context->inside('');
        $upload->entry = $entry;

        return $upload;
    }

    protected function context(bool $writing = true, bool $validating = false): Context
    {
        $context = $this->context ?? throw new LogicException('Use the upload bound to a component through `Context::upload()`.');

        if (! $validating) {
            if ($this->entry->isHidden($context, $context->state)) {
                $this->fail(404);
            }

            if ($writing && $this->entry->isDisabled($context, $context->state)) {
                $this->fail(403);
            }
        }

        // Only policy callbacks receive the nearest item's selectors, not ancestor visibility checks.
        foreach (array_reverse($this->entry->ancestors) as $ancestor) {
            if ($ancestor->component instanceof Item) {
                $context = $context->withItem((string) $ancestor->component->getKey(), $ancestor->component->index);

                break;
            }
        }

        if ($writing && $this->canAttach !== null && ! ($this->canAttach)($context)) {
            $this->fail(403);
        }

        return $context;
    }

    public function scopeUsing(?Closure $callback): static
    {
        $this->scopeUsing = $callback;

        return $this;
    }

    /** @param array<string> $types */
    public function acceptedFileTypes(array $types): static
    {
        $this->acceptedFileTypes = array_values($types);

        return $this;
    }

    /** @return list<string> */
    public function getAcceptedFileTypes(): array
    {
        if ($this->canAttach === null) {
            return $this->acceptedFileTypes;
        }

        return array_values(array_intersect($this->acceptedFileTypes, [
            'image/avif', 'image/bmp', 'image/gif', 'image/jpeg', 'image/png', 'image/webp', 'image/x-icon', 'image/vnd.microsoft.icon',
        ]));
    }

    public function maxSize(int $size): static
    {
        $this->maxSize = $size;

        return $this;
    }

    public function getMaxSize(): int
    {
        return $this->maxSize;
    }

    public function minSize(?int $size): static
    {
        $this->minSize = $size;

        return $this;
    }

    public function getMinSize(): ?int
    {
        return $this->minSize;
    }

    public function chunkSize(?int $size): static
    {
        $this->chunkSize = $size;

        return $this;
    }

    public function getChunkSize(): ?int
    {
        return $this->chunkSize;
    }

    protected function maxBytes(): int
    {
        return $this->maxSize * 1024;
    }

    protected function minBytes(): int
    {
        return max(1, ($this->minSize ?? 0) * 1024);
    }

    protected function chunkBytes(): ?int
    {
        return $this->chunkSize === null ? null : $this->chunkSize * 1024;
    }

    public function temporaryDisk(string $disk): static
    {
        $this->temporaryDisk = $disk;

        return $this;
    }

    public function expiresAfter(int $seconds): static
    {
        $this->expiresAfter = $seconds;

        return $this;
    }

    public function direct(bool $condition = true): static
    {
        $this->isDirect = $condition;

        return $this;
    }

    public function isDirect(): bool
    {
        return $this->isDirect;
    }

    public function rateLimit(int $requestsPerMinute): static
    {
        $this->rateLimit = $requestsPerMinute;

        return $this;
    }

    public function getRateLimit(): int
    {
        return $this->rateLimit;
    }

    public function metadataRateLimit(int $requestsPerMinute): static
    {
        $this->metadataRateLimit = $requestsPerMinute;

        return $this;
    }

    public function getMetadataRateLimit(): int
    {
        return $this->metadataRateLimit;
    }

    public function disk(string | Closure | null $name): static
    {
        $this->diskName = $name;

        return $this;
    }

    public function directory(string | Closure | null $directory): static
    {
        $this->directory = $directory;

        return $this;
    }

    public function visibility(string | Closure | null $visibility): static
    {
        $this->visibility = $visibility;

        return $this;
    }

    public function getUploadedFileNameForStorageUsing(?Closure $callback): static
    {
        $this->getUploadedFileNameForStorageUsing = $callback;

        return $this;
    }

    public function acceptUsing(?Closure $callback): static
    {
        $this->acceptUsing = $callback;

        return $this;
    }

    public function resolveExistingUsing(?Closure $callback): static
    {
        $this->resolveExistingUsing = $callback;

        return $this;
    }

    public function previewUrlUsing(?Closure $callback): static
    {
        $this->previewUrlUsing = $callback;

        return $this;
    }

    public function getOpenableFileUrlUsing(?Closure $callback): static
    {
        $this->getOpenableFileUrlUsing = $callback;

        return $this;
    }

    public function thumbnailUrlUsing(?Closure $callback): static
    {
        $this->thumbnailUrlUsing = $callback;

        return $this;
    }

    public function getDownloadableFileUrlUsing(?Closure $callback): static
    {
        $this->getDownloadableFileUrlUsing = $callback;

        return $this;
    }

    public function validate(): void
    {
        if (! preg_match(self::SIMPLE_NAME, $this->getName())) {
            throw new LogicException('An upload requires a simple name.');
        }

        if ($this->getMaxSize() < 1 || $this->getMaxSize() > intdiv(PHP_INT_MAX, 1024) - 64 || $this->expiresAfter < 1 || $this->getAcceptedFileTypes() === []) {
            throw new LogicException('An upload requires a positive byte limit, expiration in seconds and accepted MIME types.');
        }

        if ($this->getMinSize() !== null && ($this->getMinSize() < 1 || $this->getMinSize() > $this->getMaxSize())) {
            throw new LogicException('minSize() must be positive and no greater than maxSize().');
        }

        $chunkBytes = $this->chunkBytes();

        if ($this->isDirect() && $chunkBytes === null && $this->maxBytes() > self::MAX_PUT_BYTES) {
            throw new LogicException('Direct uploads over 5 GiB require chunkSize().');
        }

        if ($chunkBytes !== null && (! $this->isDirect() || $chunkBytes < 5 * 1024 ** 2 || $chunkBytes > self::MAX_PUT_BYTES
            || $chunkBytes >= $this->maxBytes() || intdiv($this->maxBytes() - 1, $chunkBytes) >= self::MAX_PARTS)) {
            throw new LogicException('chunkSize() requires direct S3 uploads, 5120 to 5242880 kilobytes per part, less than maxSize() and at most 1000 parts.');
        }

        if ($this->getRateLimit() < 1 || $this->getMetadataRateLimit() < 1) {
            throw new LogicException('Upload rate limits must be positive.');
        }

        foreach ($this->getAcceptedFileTypes() as $type) {
            if (! preg_match('~\A[a-z0-9][a-z0-9!#$&^_.+-]*/[a-z0-9][a-z0-9!#$&^_.+-]*\z~', $type)) {
                throw new LogicException('Specify exact lowercase MIME types for uploads.');
            }
        }

        $this->validateDisk($this->temporaryDisk, temporary: true);

        if (! $this->diskName instanceof Closure) {
            $this->validateDisk($this->getDefaultDiskName());
        }

        $this->validateDestination($this->directory, $this->visibility);
    }

    /** @param array<string, true> $parents */
    protected function validateDisk(mixed $disk, bool $temporary = false, array $parents = []): void
    {
        FileDisk::validate($disk, private: $temporary, direct: $temporary && $this->isDirect(), parents: $parents);
    }

    protected function validateDestination(string | Closure | null $directory, string | Closure | null $visibility): void
    {
        if ((is_string($visibility) && ! in_array($visibility, ['private', 'public'], true))
            || (is_string($directory) && ! $this->isPermanentPath($directory))) {
            throw new LogicException('Invalid permanent upload storage settings.');
        }
    }

    /** @param array<string, mixed> $parameters */
    protected function evaluate(Context $context, mixed $value, array $parameters = []): mixed
    {
        if (! $value instanceof Closure) {
            return $value;
        }

        return $context->inside('')->evaluate($value, $this->entry->component ?? $context->getResolvedComponent()?->component, $parameters);
    }

    protected function getDefaultDiskName(): string
    {
        $disk = $this->diskName ?? config('filesystems.default');

        if (! is_string($disk)) {
            throw new LogicException('The upload disk must be a string.');
        }

        return $disk;
    }

    /** @param array<string, mixed> $parameters */
    protected function permanentDisk(Context $context, array $parameters = []): string
    {
        if (! $this->diskName instanceof Closure) {
            return $this->getDefaultDiskName();
        }

        $disk = $this->evaluate($context, $this->diskName, $parameters) ?? config('filesystems.default');

        if (! is_string($disk)) {
            throw new LogicException('The upload disk must be a string.');
        }

        $this->validateDisk($disk);

        return $disk;
    }

    /** @return UploadFile */
    public function receive(?UploadedFile $file): array
    {
        $context = $this->context();
        $scope = $this->scope($context);

        if ($file === null || ! $file->isValid()) {
            $this->fail($file?->getError() === UPLOAD_ERR_INI_SIZE ? 413 : 422);
        }

        return $this->writeTemporary($context, $scope, fopen($file->getPathname(), 'rb'));
    }

    /** @return array{ticket: string, url: string, headers: object} */
    public function sign(int $size): array
    {
        $context = $this->context();

        if (! $this->isDirect()) {
            $this->fail(404);
        }

        $scope = $this->scope($context);

        if ($size < $this->minBytes()) {
            $this->fail(422);
        }

        if ($size > $this->maxBytes() || $size > self::MAX_PUT_BYTES) {
            $this->fail(413);
        }

        $expiration = now()->addMinutes(5);
        $ticket = $this->stagingTicket($context, $scope, $size, $expiration->getTimestamp());
        $path = $this->stagingPath($context, $scope, $ticket);
        /** @var FilesystemAdapter $storage */
        $storage = Storage::disk($this->temporaryDisk);
        /** @var array{url: string, headers: array<string, list<string>>} $signed */
        $signed = $storage->temporaryUploadUrl($path, $expiration, ['ContentLength' => $size]);

        return ['ticket' => $ticket, 'url' => $signed['url'], 'headers' => $this->uploadHeaders($signed['headers'])];
    }

    /** @param array<string[]> $signedHeaders */
    protected function uploadHeaders(array $signedHeaders): object
    {
        $headers = [];

        foreach ($signedHeaders as $name => $values) {
            if (is_string($name) && ! in_array(strtolower($name), ['host', 'content-length'], true)) {
                $headers[$name] = implode(', ', $values);
            }
        }

        return (object) $headers;
    }

    /** @return UploadFile */
    public function finish(string $ticket): array
    {
        $context = $this->context();

        if (! $this->isDirect()) {
            $this->fail(404);
        }

        $scope = $this->scope($context);
        $size = $this->ticketSize($context, $scope, $ticket);

        if ($size < $this->minBytes() || $size > $this->maxBytes()) {
            $this->fail($size < $this->minBytes() ? 422 : 413);
        }

        $path = $this->stagingPath($context, $scope, $ticket);

        return $this->writeTemporary($context, $scope, $this->readStream($this->temporaryDisk, $path), $size);
    }

    /** @return array{ticket: string} */
    public function start(int $size): array
    {
        $context = $this->context();
        $scope = $this->scope($context);
        $chunkBytes = $this->chunkBytes() ?? $this->fail(404);

        if ($size > $this->maxBytes()) {
            $this->fail(413);
        }

        if ($size < $this->minBytes() || $size <= $chunkBytes) {
            $this->fail(422);
        }

        $storage = $this->multipartDisk();
        $id = bin2hex(random_bytes(32));
        $path = $this->temporaryObjectPath($context, $scope, $id);
        $object = ['Bucket' => $storage->getConfig()['bucket'], 'Key' => $storage->path($path)];

        $uploadId = $this->s3Command($storage, 'CreateMultipartUpload', $object + [
            'ContentType' => 'application/octet-stream',
        ] + $this->s3Options($storage))?->get('UploadId');

        if (! is_string($uploadId) || trim($uploadId) === '') {
            $this->fail(500);
        }

        $ticket = 'stage:' . Crypt::encryptString(json_encode([
            'disk' => $this->temporaryDisk,
            'expires' => now()->addHour()->getTimestamp(),
            'object' => $object,
            'id' => $id,
            'uploadId' => $uploadId,
            'size' => $size,
            'chunkBytes' => $chunkBytes,
        ], JSON_THROW_ON_ERROR));

        return ['ticket' => $ticket];
    }

    /** @return array{url: string, headers: object} */
    public function signPart(string $ticket, int $partNumber): array
    {
        $context = $this->context();
        $session = $this->multipartTicket($context, $this->scope($context), $ticket);
        $size = $session['size'];
        $chunkBytes = $session['chunkBytes'];

        if ($partNumber < 1 || $partNumber > intdiv($size - 1, $chunkBytes) + 1) {
            $this->fail(422);
        }

        $client = $session['storage']->getClient();
        $command = $client->getCommand('UploadPart', $session['parameters'] + [
            'PartNumber' => $partNumber,
            'ContentLength' => min($chunkBytes, $size - ($partNumber - 1) * $chunkBytes),
        ]);
        $now = now()->getTimestamp();
        $request = $client->createPresignedRequest($command, min($session['expires'], $now + 300), ['start_time' => $now]);

        return ['url' => (string) $request->getUri(), 'headers' => $this->uploadHeaders($request->getHeaders())];
    }

    /** @return UploadFile */
    public function complete(string $ticket): array
    {
        $context = $this->context();
        $scope = $this->scope($context);
        $session = $this->multipartTicket($context, $scope, $ticket);
        $listing = $this->s3Command($session['storage'], 'ListParts', $session['parameters'] + ['MaxParts' => self::MAX_PARTS]);

        if ($listing !== null) {
            $parts = $this->verifiedParts($listing, $session['size'], $session['chunkBytes']);
            $this->s3Command($session['storage'], 'CompleteMultipartUpload', $session['parameters'] + ['MultipartUpload' => ['Parts' => $parts]]);
        }

        // A lost completion response leaves `NoSuchUpload` but the same immutable private object.
        $object = $this->s3Object($session['storage'], $session['path']);

        if (! $object['modified'] instanceof DateTimeInterface) {
            $object['body']->close();
            $this->fail(500);
        }

        $expires = $object['modified']->getTimestamp() + $this->expiresAfter;

        if ($expires <= now()->getTimestamp()) {
            $object['body']->close();
            $this->fail(404);
        }

        return $this->inspect($context, $object, 422, function ($stream, int $size, string $mimeType) use ($context, $scope, $session, $expires): array {
            if ($expires <= now()->getTimestamp()) {
                $this->fail(404);
            }

            $reference = $this->temporaryReference($context, $scope, $session['id'], $expires);

            return $this->metadata($context, $reference, $this->temporaryDisk, $session['path'], $size, $mimeType);
        }, $session['size']);
    }

    /** @return list<array{PartNumber: int, ETag: string}> */
    protected function verifiedParts(ResultInterface $listing, int $size, int $chunkBytes): array
    {
        $parts = $listing->get('Parts');

        if ($listing->get('IsTruncated') || ! is_array($parts) || ! array_is_list($parts) || count($parts) !== intdiv($size - 1, $chunkBytes) + 1) {
            $this->fail(422);
        }

        $verified = [];

        foreach ($parts as $index => $part) {
            // The SDK may represent the S3 `long` size as a decimal string.
            $expected = min($chunkBytes, $size - $index * $chunkBytes);

            if (! is_array($part) || ($part['PartNumber'] ?? null) !== $index + 1
                || ! in_array($part['Size'] ?? null, [$expected, (string) $expected], true)
                || ! is_string($part['ETag'] ?? null) || trim($part['ETag']) === '') {
                $this->fail(422);
            }

            $verified[] = ['PartNumber' => $index + 1, 'ETag' => $part['ETag']];
        }

        return $verified;
    }

    public function abort(string $ticket): void
    {
        $context = $this->context();
        $session = $this->multipartTicket($context, $this->scope($context), $ticket);
        $this->s3Command($session['storage'], 'AbortMultipartUpload', $session['parameters']);
    }

    protected function multipartDisk(): AwsS3V3Adapter
    {
        if (! $this->isDirect() || $this->chunkBytes() === null) {
            $this->fail(404);
        }

        $storage = Storage::disk($this->temporaryDisk);

        if (! $storage instanceof AwsS3V3Adapter) {
            throw new LogicException('Multipart uploads require the Laravel S3 adapter.');
        }

        return $storage;
    }

    /** @return array{storage: AwsS3V3Adapter, parameters: array<string, mixed>, size: int, chunkBytes: int, expires: int, id: string, path: string} */
    protected function multipartTicket(Context $context, string $scope, string $ticket): array
    {
        if (! str_starts_with($ticket, 'stage:')) {
            $this->fail(404);
        }

        try {
            $payload = json_decode(Crypt::decryptString(substr($ticket, 6)), associative: true);
        } catch (DecryptException) {
            $this->fail(404);
        }

        $chunkBytes = $this->chunkBytes() ?? $this->fail(404);

        if (! is_array($payload) || ($payload['disk'] ?? null) !== $this->temporaryDisk
            || ! is_int($payload['expires'] ?? null) || $payload['expires'] <= now()->getTimestamp()
            || ($payload['chunkBytes'] ?? null) !== $chunkBytes || ! is_int($payload['size'] ?? null)
            || $payload['size'] <= $chunkBytes || $payload['size'] < $this->minBytes() || $payload['size'] > $this->maxBytes()
            || ! is_string($payload['id'] ?? null) || ! is_string($payload['uploadId'] ?? null)) {
            $this->fail(404);
        }

        $storage = $this->multipartDisk();
        $path = $this->temporaryObjectPath($context, $scope, $payload['id']);
        $object = ['Bucket' => $storage->getConfig()['bucket'], 'Key' => $storage->path($path)];

        if (($payload['object'] ?? null) !== $object) {
            $this->fail(404);
        }

        return [
            'storage' => $storage,
            'parameters' => $object + ['UploadId' => $payload['uploadId']],
            'size' => $payload['size'],
            'chunkBytes' => $chunkBytes,
            'expires' => $payload['expires'],
            'id' => $payload['id'],
            'path' => $path,
        ];
    }

    /** @param array<mixed> $parameters */
    protected function s3Command(AwsS3V3Adapter $storage, string $name, array $parameters): ?ResultInterface
    {
        $client = $storage->getClient();

        try {
            return $client->execute($client->getCommand($name, $parameters));
        } catch (AwsException $exception) {
            if ($exception->getAwsErrorCode() === 'NoSuchUpload' && in_array($name, ['ListParts', 'CompleteMultipartUpload'], true)) {
                return null;
            }

            $this->fail(match ($exception->getAwsErrorCode()) {
                'NoSuchUpload', 'NoSuchKey', 'NotFound' => 404,
                'InvalidPart', 'InvalidPartOrder', 'EntityTooSmall' => 422,
                default => $exception->getStatusCode() === 404 ? 404 : 500,
            });
        }
    }

    protected function stagingTicket(Context $context, string $scope, int $size, int $expires, ?string $id = null): string
    {
        $token = "stage:{$expires}.{$size}." . ($id ?? bin2hex(random_bytes(32)));

        return $token . '.' . hash_hmac('sha256', $this->scopedKey($context, $scope, $token), Crypt::getKey());
    }

    protected function ticketSize(Context $context, string $scope, string $ticket): int
    {
        if (! preg_match('/\Astage:([0-9]{1,19})\.([1-9][0-9]{0,18})\.([a-f0-9]{64})\.[a-f0-9]{64}\z/', $ticket, $matches) || (int) $matches[1] <= now()->getTimestamp()
            || ! hash_equals($this->stagingTicket($context, $scope, (int) $matches[2], (int) $matches[1], $matches[3]), $ticket)) {
            $this->fail(404);
        }

        return (int) $matches[2];
    }

    /** @return array<mixed> */
    protected function s3Options(AwsS3V3Adapter $storage): array
    {
        $options = $storage->getConfig()['options'] ?? [];

        if (! is_array($options)) {
            throw new LogicException('S3 disk options must be an array.');
        }

        return $options;
    }

    /** @return S3Object */
    protected function s3Object(AwsS3V3Adapter $storage, string $path): array
    {
        $options = $this->s3Options($storage);
        Arr::set($options, '@http.stream', true);
        $object = $this->s3Command($storage, 'GetObject', [
            'Bucket' => $storage->getConfig()['bucket'],
            'Key' => $storage->path($path),
        ] + $options) ?? $this->fail(500);
        $body = $object->get('Body');

        if (! $body instanceof StreamInterface) {
            $this->fail(500);
        }

        $length = filter_var($object->get('ContentLength') ?? $body->getSize(), FILTER_VALIDATE_INT);

        if ($length === false || $length < 0) {
            $body->close();
            $this->fail(500);
        }

        return ['body' => $body, 'length' => $length, 'modified' => $object->get('LastModified')];
    }

    /** @return resource | S3Object */
    protected function readStream(string $disk, string $path)
    {
        $storage = Storage::disk($disk);

        // Flysystem's `readStream()` discards the length of the S3 response.
        if ($storage instanceof AwsS3V3Adapter) {
            return $this->s3Object($storage, $path);
        }

        try {
            $stream = $storage->readStream($path);
        } catch (FilesystemException) {
            $this->fail(404);
        }

        if ($stream === null) {
            $this->fail(404);
        }

        return $stream;
    }

    protected function stagingPath(Context $context, string $scope, string $ticket): string
    {
        return self::TEMPORARY_PREFIX . 'staging/' . $this->scopedKey($context, $scope, $ticket);
    }

    /**
     * @param  resource | S3Object | false  $source
     * @return UploadFile
     */
    protected function writeTemporary(Context $context, string $scope, $source, ?int $expected = null): array
    {
        return $this->inspect($context, $source, 422, function ($stream, int $size, string $mimeType) use ($context, $scope): array {
            // A signed `PUT` can replace its staging object after inspection. Never copy by key.
            $reference = $this->temporaryReference($context, $scope, bin2hex(random_bytes(32)));
            $path = $this->temporaryPath($context, $scope, $reference);
            $this->write($this->temporaryDisk, $path, $stream, 'private', $mimeType);

            return $this->metadata($context, $reference, $this->temporaryDisk, $path, $size, $mimeType);
        }, $expected, $expected === null ? 422 : 413);
    }

    /** @return UploadFile */
    public function resolve(string $reference): array
    {
        $context = $this->context(writing: false);

        return $this->read($context, $reference, fn (array $file): array => $this->metadata($context, $reference, ...$file));
    }

    /** @internal */
    public function resolveAttachmentUrl(Context $context, string $reference): ?string
    {
        if ($this->canAttach === null || $this->previewUrlUsing === null || str_starts_with($reference, 'tmp:')) {
            return null;
        }

        return $this->read($context, $reference, function (array $file) use ($context, $reference): ?string {
            $url = $this->evaluate($context, $this->previewUrlUsing, [
                'reference' => $reference, 'disk' => $file['disk'], 'file' => $file['path'], 'size' => $file['size'], 'mimeType' => $file['mimeType'],
            ]);

            return is_string($url) ? $url : null;
        });
    }

    public function contents(string $reference): string
    {
        return $this->read($this->context(), $reference, fn (array $file, $stream): string => $this->streamContents($stream, $file['size']));
    }

    /** @param Closure(string): bool | null $check */
    public function validateFile(string $reference, ?Closure $check = null): bool
    {
        $context = $this->context(writing: str_starts_with($reference, 'tmp:'), validating: true);

        // The server filled this value itself, so it needs no check, as Classic doesn't check saved files.
        if (! str_starts_with($reference, 'tmp:') && ! str_starts_with($reference, 'stage:') && $this->filledContext($context, $reference) !== null) {
            return true;
        }

        return $this->read($context, $reference, fn (array $file, $stream): bool => $check === null || $check(stream_get_meta_data($stream)['uri'] ?? $this->fail(500)));
    }

    /** @return CheckedFile */
    public function temporaryFile(string $reference): array
    {
        return $this->read($this->context(), $reference, static fn (array $file): array => $file, temporaryOnly: true);
    }

    public function store(string $reference): string
    {
        return $this->storeFile($reference, move: false);
    }

    /** @internal Only for references already checked by the field's submission rules. */
    public function storeNewUsing(string $reference, Closure $callback): string
    {
        if (! str_starts_with($reference, 'tmp:')) {
            return $reference;
        }

        $stored = $this->evaluate($this->context(), $callback, ['reference' => $reference]);

        if (! is_string($stored) || preg_match('/\S/u', $stored) !== 1 || str_starts_with($stored, 'tmp:') || str_starts_with($stored, 'stage:')) {
            throw new LogicException('saveUploadedFileUsing() must return a permanent file ID.');
        }

        return $stored;
    }

    public function move(string $reference): string
    {
        return $this->storeFile($reference, move: true);
    }

    /** @internal */
    public function stageMove(string $reference, PendingUploadMoves $moves): string
    {
        return $this->storeFile($reference, $moves);
    }

    protected function storeFile(string $reference, bool | PendingUploadMoves $move): string
    {
        // Resolving an existing file writes nothing, so a disabled field can still submit it.
        $context = $this->context(writing: str_starts_with($reference, 'tmp:'));

        return $this->read($context, $reference, fn (array $file, $stream): string => str_starts_with($reference, 'tmp:')
            ? $this->storeTemporary($context, $reference, $file, $stream, $move)
            : $file['path']);
    }

    /**
     * @param  CheckedFile  $file
     * @param  resource  $stream
     */
    protected function storeTemporary(Context $context, string $reference, array $file, $stream, bool | PendingUploadMoves $move): string
    {
        $disk = $this->permanentDisk($context);
        $directory = $this->evaluate($context, $this->directory);
        $visibility = $this->evaluate($context, $this->visibility) ?? ($disk === 'public' ? 'public' : 'private');

        if (($directory !== null && ! is_string($directory)) || ! is_string($visibility)) {
            throw new LogicException('Invalid permanent upload storage settings.');
        }

        $this->validateDestination($directory, $visibility);

        $path = (filled($directory) ? $directory . '/' : '') . $this->storageFileName($context, $reference, $file);
        $this->write($disk, $path, $stream, $visibility, $file['mimeType']);

        if ($move instanceof PendingUploadMoves) {
            $move->add($file['disk'], $file['path'], $disk, $path);
        } elseif ($move) {
            try {
                if (! Storage::disk($file['disk'])->delete($file['path'])) {
                    $this->fail(500);
                }
            } catch (FilesystemException) {
                $this->fail(500);
            }
        }

        return $path;
    }

    /**
     * The file name, with the extension detected from its contents, that storing a checked temporary upload uses.
     *
     * @param  CheckedFile  $file
     */
    public function getUploadedFileNameForStorage(string $reference, array $file): string
    {
        return $this->storageFileName($this->context(), $reference, $file);
    }

    /** @param CheckedFile $file */
    protected function storageFileName(Context $context, string $reference, array $file): string
    {
        $name = $this->getUploadedFileNameForStorageUsing === null ? bin2hex(random_bytes(32)) : $this->evaluate($context, $this->getUploadedFileNameForStorageUsing, [
            'reference' => $reference,
            'mimeType' => $file['mimeType'],
            'size' => $file['size'],
        ]);

        if (! is_string($name) || ! preg_match(self::SIMPLE_NAME, $name)) {
            throw new LogicException('getUploadedFileNameForStorageUsing() must return a simple name without an extension.');
        }

        // Some disks infer the content type from the key instead of the write options.
        $extension = match ($file['mimeType']) {
            'image/avif' => '.avif',
            'image/bmp' => '.bmp',
            'image/x-icon', 'image/vnd.microsoft.icon' => '.ico',
            'image/png' => '.png',
            'image/jpeg' => '.jpg',
            'image/gif' => '.gif',
            'image/webp' => '.webp',
            'application/json' => '.json',
            'application/pdf' => '.pdf',
            'text/plain' => '.txt',
            default => '',
        };

        return $name . $extension;
    }

    protected function scope(Context $context): string
    {
        $user = $context->request->user();
        $identifier = $user instanceof Authenticatable ? $user->getAuthIdentifier() : null;
        $scope = $this->scopeUsing === null
            ? (is_int($identifier) || is_string($identifier) ? "user:{$identifier}" : null)
            : $this->evaluate($context, $this->scopeUsing);

        if (! is_string($scope) || trim($scope) === '') {
            $this->fail(403);
        }

        return $scope;
    }

    protected function temporaryReference(Context $context, string $scope, string $id, ?int $expires = null): string
    {
        // Multipart uploads need the key before validation and a stable expiry across retries.
        $expires ??= now()->getTimestamp() + $this->expiresAfter;
        $token = "tmp:{$expires}.{$id}";

        return $token . '.' . hash_hmac('sha256', $this->scopedKey($context, $scope, $token), Crypt::getKey());
    }

    protected function temporaryPath(Context $context, string $scope, string $reference): string
    {
        if (! preg_match('/\Atmp:([0-9]{1,19})\.([a-f0-9]{64})\.[a-f0-9]{64}\z/', $reference, $matches) || (int) $matches[1] <= now()->getTimestamp()
            || ! hash_equals($this->temporaryReference($context, $scope, $matches[2], (int) $matches[1]), $reference)) {
            $this->fail(404);
        }

        return $this->temporaryObjectPath($context, $scope, $matches[2]);
    }

    protected function temporaryObjectPath(Context $context, string $scope, string $id): string
    {
        return self::TEMPORARY_PREFIX . $this->scopedKey($context, $scope, $id);
    }

    protected function scopedKey(Context $context, string $scope, string $token): string
    {
        // The resolved tree starts at the owning form, or at the page for a standalone editor.
        $form = ($this->entry->ancestors[0] ?? $this->entry)->parentKey;
        $tenant = $context->getTenantIdentity();
        $user = $context->request->user();
        $record = $context->request->route()?->originalParameter('record');
        $parents = ComponentOrigin::parentParameters($context->request->route());

        return hash('sha256', serialize([
            $context->request->route('filamentPanel'), $context->request->route('filamentPage'),
            ...($record === null ? [] : [$record]),
            ...($parents === [] ? [] : [$parents]),
            ...($tenant === null ? [] : [$tenant, $user instanceof Authenticatable ? $user->getAuthIdentifier() : null]),
            $form, $this->entry->key, $this->getName(), $this->temporaryDisk, $scope, $token,
        ]));
    }

    /**
     * The context of the item the server filled with this reference, when the browser didn't supply it alone.
     * Items match in any order, as only this field's own filled values can move between them.
     */
    protected function filledContext(Context $context, string $reference): ?Context
    {
        // Even a server-filled document can contain IDs supplied by an untrusted author.
        if ($this->canAttach !== null) {
            return null;
        }

        $state = $context->getFilledState();

        if ($state !== null) {
            $segments = explode('.', $this->entry->path);
            $containerLength = $this->entry->container === '' ? 0 : substr_count($this->entry->container, '.') + 1;

            foreach ($this->entry->getStateAncestors() as $ancestor) {
                if ($ancestor->isCollectionField()) {
                    $segments[substr_count($ancestor->path, '.') + 1] = '*';
                }
            }

            $container = static::filledContainer($state->all(), array_values($segments), $containerLength, $reference);

            if ($container !== null) {
                return $context->at($state, $container);
            }
        }

        // A constant default also fills items the browser adds.
        $field = $this->entry->component;

        if ($field instanceof Field && $field->hasConstantDefault() && in_array($reference, static::references($field->getDefault($context)), true)) {
            return $context;
        }

        return null;
    }

    /**
     * @param  list<string>  $segments  The field's path, with `*` for each item key.
     * @param  list<string>  $path
     */
    protected static function filledContainer(mixed $value, array $segments, int $containerLength, string $reference, array $path = []): ?string
    {
        if (count($path) === count($segments)) {
            return in_array($reference, static::references($value), true) ? implode('.', array_slice($path, 0, $containerLength)) : null;
        }

        $value = $value instanceof stdClass ? (array) $value : $value;

        if (! is_array($value)) {
            return null;
        }

        $segment = $segments[count($path)];

        foreach ($segment === '*' ? array_keys($value) : [$segment] as $key) {
            if (array_key_exists($key, $value) && ($container = static::filledContainer($value[$key], $segments, $containerLength, $reference, [...$path, (string) $key])) !== null) {
                return $container;
            }
        }

        return null;
    }

    /** @return list<mixed> */
    protected static function references(mixed $value): array
    {
        $value = $value instanceof stdClass ? (array) $value : $value;

        if (! is_array($value) || array_key_exists('reference', $value)) {
            $value = [$value];
        }

        return array_map(static function (mixed $file): mixed {
            $file = $file instanceof stdClass ? (array) $file : $file;

            return is_array($file) ? ($file['reference'] ?? null) : $file;
        }, array_values($value));
    }

    protected function savesFileIds(): bool
    {
        return $this->entry->component instanceof FileUpload && $this->entry->component->savesUploadedFilesWithCallback();
    }

    protected function isResolvedPath(string $path): bool
    {
        try {
            // Check the path the disk will read, since Flysystem normalizes slashes and `.` segments.
            $path = new WhitespacePathNormalizer()->normalizePath($path);
        } catch (CorruptedPathDetected | PathTraversalDetected) {
            return false;
        }

        return ($path !== '') && ! str_starts_with(strtolower($path) . '/', self::TEMPORARY_PREFIX);
    }

    protected function isPermanentPath(string $path): bool
    {
        return ! str_starts_with(strtolower($path) . '/', self::TEMPORARY_PREFIX)
            && preg_match('~\A[a-zA-Z0-9_-]+(?:[./][a-zA-Z0-9_-]+)*\z~', $path) === 1;
    }

    /**
     * @template TResult
     *
     * @param  Closure(CheckedFile, resource): TResult  $using
     * @return TResult
     */
    protected function read(Context $context, string $reference, Closure $using, bool $temporaryOnly = false): mixed
    {
        $scope = $this->scope($context);

        if (trim($reference) === '') {
            $this->fail(422);
        }

        if (str_starts_with($reference, 'tmp:')) {
            if ($this->canAttach !== null && $context->getAncestorDrafts() !== []) {
                $this->fail(403);
            }

            $disk = $this->temporaryDisk;
            $path = $this->temporaryPath($context, $scope, $reference);
        } else {
            if ($temporaryOnly || str_starts_with($reference, 'stage:')) {
                $this->fail(404);
            }

            $filled = $this->filledContext($context, $reference);

            // A filled value is a disk path, unless the field saves files itself and stores their IDs.
            if ($filled !== null && ! $this->savesFileIds()) {
                if (! $this->isPermanentPath($reference)) {
                    $this->fail(404);
                }

                $path = $reference;
                $context = $filled;
            } else {
                if ($this->resolveExistingUsing === null) {
                    $this->fail(404);
                }

                $path = $this->evaluate($context, $this->resolveExistingUsing, ['reference' => $reference, 'scope' => $scope]);

                // The application chose this path, so it may use any name its storage allows.
                if (! is_string($path) || ! $this->isResolvedPath($path)) {
                    $this->fail(404);
                }
            }

            $disk = $this->permanentDisk($context, ['reference' => $reference]);
        }

        return $this->inspect($context, $this->readStream($disk, $path), 404, static fn ($stream, int $size, string $mimeType) => $using([
            'disk' => $disk, 'path' => $path, 'size' => $size, 'mimeType' => $mimeType,
        ], $stream));
    }

    /**
     * @template TResult
     *
     * @param  resource | S3Object | false  $source
     * @param  Closure(resource, int, string): TResult  $using
     * @return TResult
     */
    protected function inspect(Context $context, $source, int $failureStatus, Closure $using, ?int $expected = null, ?int $overflowStatus = null): mixed
    {
        if ($source === false) {
            $this->fail($failureStatus);
        }

        $object = is_array($source) ? $source : null;
        $stream = null;

        try {
            if (is_array($source)) {
                $source = StreamWrapper::getResource($source['body']);
            }

            $stream = tmpfile();

            if ($stream === false) {
                $this->fail(500);
            }

            $size = stream_copy_to_stream($source, $stream, $this->maxBytes() + 1);

            if ($size === false || ! rewind($stream)) {
                $this->fail(500);
            }

            if ($size > $this->maxBytes()) {
                $this->fail($overflowStatus ?? $failureStatus);
            }

            // An interrupted response is a storage failure, not an invalid or shorter file.
            if ($object !== null && $size !== $object['length']) {
                $this->fail(500);
            }

            if (! feof($source) || $size < $this->minBytes() || ($expected !== null && $size !== $expected)) {
                $this->fail($failureStatus);
            }

            $mimeType = new finfo(FILEINFO_MIME_TYPE)->file(stream_get_meta_data($stream)['uri'] ?? $this->fail(500));

            if (! in_array($mimeType, $this->getAcceptedFileTypes(), true)) {
                $this->fail($failureStatus);
            }

            if ($this->acceptUsing !== null) {
                $parameters = ['mimeType' => $mimeType];

                if (array_any(new ReflectionFunction($this->acceptUsing)->getParameters(), static fn (ReflectionParameter $parameter): bool => $parameter->getName() === 'contents')) {
                    $parameters['contents'] = $this->streamContents($stream, $size);
                }

                if ($this->evaluate($context, $this->acceptUsing, $parameters) !== true) {
                    $this->fail($failureStatus);
                }
                unset($parameters);
            }

            return $using($stream, $size, $mimeType);
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }

            if ($object !== null) {
                $object['body']->close();
            }

            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /** @param resource $stream */
    protected function streamContents($stream, int $size): string
    {
        $contents = stream_get_contents($stream);

        if ($contents === false || strlen($contents) !== $size || ! rewind($stream)) {
            $this->fail(500);
        }

        return $contents;
    }

    /** @param resource $stream */
    protected function write(string $disk, string $path, $stream, string $visibility, string $mimeType): void
    {
        try {
            $storage = Storage::disk($disk);

            if ($storage->exists($path) || ! $storage->put($path, $stream, ['visibility' => $visibility, 'mimetype' => $mimeType])) {
                $this->fail(500);
            }
        } catch (FilesystemException) {
            $this->fail(500);
        }
    }

    /** @return UploadFile */
    protected function metadata(Context $context, string $reference, string $disk, string $path, int $size, string $mimeType): array
    {
        $file = ['reference' => $reference, 'size' => $size, 'mimeType' => $mimeType];

        foreach (['previewUrl' => $this->previewUrlUsing, 'openUrl' => $this->getOpenableFileUrlUsing, 'thumbnailUrl' => $this->thumbnailUrlUsing, 'downloadUrl' => $this->getDownloadableFileUrlUsing] as $key => $callback) {
            if ($callback === null) {
                continue;
            }

            $url = $this->evaluate($context, $callback, ['reference' => $reference, 'disk' => $disk, 'file' => $path, 'size' => $size, 'mimeType' => $mimeType]);

            // Omit links that JavaScript's `trim()` would leave empty.
            if (is_string($url) && preg_match('/[^\p{Z}\x09-\x0D\x{FEFF}]/u', $url) === 1) {
                $file[$key] = $url;
            }
        }

        return $file;
    }

    protected function fail(int $status): never
    {
        abort(response()->json(['message' => match ($status) {
            403 => Localization::get('filament-forms::uploads.errors.access_denied'),
            404 => Localization::get('filament-forms::uploads.errors.not_found'),
            413 => Localization::get('filament-forms::uploads.errors.too_large'),
            422 => Localization::get('filament-forms::uploads.errors.invalid_file'),
            default => Localization::get('filament-forms::uploads.errors.storage_failed'),
        }], $status));
    }
}
