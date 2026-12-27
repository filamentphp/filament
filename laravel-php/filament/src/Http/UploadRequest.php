<?php

namespace Filament\Http;

use Filament\Context;
use Filament\Forms\FormState;
use Filament\Localization;
use Filament\Schemas\ResolvedComponent;
use Filament\Upload;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use stdClass;

/** @internal */
class UploadRequest
{
    protected const int OVERHEAD = 64 * 1024;

    public string $component;

    public ?string $form;

    /** @var array<string, mixed> */
    public array $state;

    protected stdClass $body;

    protected int $stateBytes = 0;

    public function __construct(
        protected Request $request,
        protected string $operation,
    ) {
        if ($request->headers->has('X-Inertia')) {
            abort(response()->json(['message' => Localization::get('filament-forms::uploads.errors.inertia_visit')], 400));
        }

        if (! in_array($operation, ['upload', 'metadata', 'sign', 'finish', 'start', 'sign-part', 'complete', 'abort'], true)) {
            abort(response()->json(['message' => Localization::get('filament-forms::uploads.errors.not_found')], 404));
        }

        $multipart = $operation === 'upload';
        $type = strtolower(trim(explode(';', $request->headers->get('Content-Type') ?? '', 2)[0]));

        if ($type !== ($multipart ? 'multipart/form-data' : 'application/json')) {
            abort(response()->json(['message' => Localization::get('filament-forms::uploads.errors.content_type')], 415));
        }

        $fields = $multipart ? $request->request->all() : [];
        $hasState = array_key_exists('state', $fields);
        $json = $multipart ? ($hasState ? $fields['state'] : '{}') : $request->getContent();

        if (! is_string($json)) {
            abort(response()->json(['message' => Localization::get('filament-forms::uploads.errors.invalid_request')], 422));
        }

        if (strlen($json) > MethodController::MAX_BODY_BYTES) {
            abort(response()->json(['message' => Localization::get('filament-forms::uploads.errors.too_large')], 413));
        }

        $body = json_decode($json, depth: $multipart ? 64 : 65);

        if (! $body instanceof stdClass || (! $multipart && property_exists($body, 'state') && ! $body->state instanceof stdClass)) {
            abort(response()->json(['message' => Localization::get('filament-forms::uploads.errors.invalid_request')], 422));
        }

        if ($multipart) {
            $this->stateBytes = $hasState ? strlen($json) : 0;
            unset($fields['state']);
            $body = (object) $fields;
        } else {
            unset($body->state);
        }

        $parameters = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($parameters === false) {
            abort(response()->json(['message' => Localization::get('filament-forms::uploads.errors.invalid_request')], 422));
        }

        if (strlen($parameters) > self::OVERHEAD || $this->stateBytes + strlen($parameters) > MethodController::MAX_BODY_BYTES) {
            abort(response()->json(['message' => Localization::get('filament-forms::uploads.errors.too_large')], 413));
        }

        $component = $body->component ?? null;

        if (! is_string($component) || trim($component) === '' || strlen($component) > 1024) {
            abort(response()->json(['message' => Localization::get('filament-forms::uploads.errors.component_required')], 422));
        }

        $form = $body->form ?? null;

        if ($form !== null && (! is_string($form) || strlen($form) > 1024)) {
            abort(response()->json(['message' => Localization::get('filament-forms::uploads.errors.invalid_form')], 422));
        }

        // Decode the verified object again to match the associative values used by component methods.
        if ($multipart) {
            /** @var array<string, mixed> $state */
            $state = json_decode($json, associative: true, depth: 64, flags: JSON_THROW_ON_ERROR);
            $decoded = $fields + ['state' => $state];
        } else {
            /** @var array{state?: array<string, mixed>} $decoded */
            $decoded = json_decode($json, associative: true, depth: 65, flags: JSON_THROW_ON_ERROR);
            $state = $decoded['state'] ?? [];
        }

        if (count($decoded, COUNT_RECURSIVE) > 1000) {
            abort(response()->json(['message' => Localization::get('filament-forms::uploads.errors.too_large')], 413));
        }

        $this->component = $component;
        $this->form = $form;
        $this->state = $state;
        $this->body = $body;
    }

    public function resolve(?ResolvedComponent $entry, Context $context, FormState $state, bool $isDisabled = false): Upload
    {
        if ($entry === null || $entry->component->getUpload() === null || $entry->isHidden($context, $state)) {
            abort(response()->json(['message' => Localization::get('filament-forms::uploads.errors.not_found')], 404));
        }

        if ($this->operation !== 'metadata' && ($isDisabled || $entry->isDisabled($context, $state))) {
            abort(response()->json(['message' => Localization::get('filament-forms::uploads.errors.access_denied')], 403));
        }

        return $entry->context($context, $state)->upload();
    }

    public function respond(Upload $upload): JsonResponse | Response
    {
        $request = $this->request;
        $operation = $this->operation;
        $body = $this->body;
        $enabled = match ($operation) {
            'sign', 'finish' => $upload->isDirect(),
            'start', 'sign-part', 'complete', 'abort' => $upload->isDirect() && $upload->getChunkSize() !== null,
            default => true,
        };

        if (! $enabled) {
            return response()->json(['message' => Localization::get('filament-forms::uploads.errors.not_found')], 404);
        }

        $bucket = match ($operation) {
            'metadata' => 'metadata',
            'sign', 'start', 'sign-part' => 'sign',
            default => 'multipart',
        };
        $limit = $bucket === 'metadata' ? $upload->getMetadataRateLimit() : $upload->getRateLimit();
        $user = $request->user();
        $client = $user instanceof Authenticatable ? ['user', $user->getAuthIdentifier()] : ['ip', $request->ip()];
        $key = 'filament:uploads:' . hash('sha256', serialize([$request->route('filamentPanel'), $upload->getName(), $bucket, $client]));

        if (RateLimiter::hit($key) > $limit) {
            return response()->json(['message' => Localization::get('filament-forms::uploads.errors.too_many_requests')], 429, ['Retry-After' => RateLimiter::availableIn($key)]);
        }

        if ($operation === 'upload') {
            if ((int) $request->headers->get('Content-Length') - $this->stateBytes > $upload->getMaxSize() * 1024 + self::OVERHEAD) {
                return response()->json(['message' => Localization::get('filament-forms::uploads.errors.too_large')], 413);
            }

            $file = count($request->allFiles()) === 1 ? $request->file('file') : null;
            $file = $file instanceof UploadedFile ? $file : null;

            return response()->json($upload->receive($file), 201);
        }

        if ($operation === 'sign' || $operation === 'start') {
            $size = $body->size ?? null;

            if (! is_int($size) || $size < 1) {
                return response()->json(['message' => Localization::get('filament-forms::uploads.errors.size_required')], 422);
            }

            return response()->json($operation === 'sign' ? $upload->sign($size) : $upload->start($size));
        }

        if ($operation === 'metadata') {
            $reference = $body->reference ?? null;

            if (! is_string($reference)) {
                return response()->json(['message' => Localization::get('filament-forms::uploads.errors.reference_required')], 422);
            }

            return response()->json($upload->resolve($reference));
        }

        $ticket = $body->ticket ?? null;

        if (! is_string($ticket) || trim($ticket) === '') {
            return response()->json(['message' => Localization::get('filament-forms::uploads.errors.ticket_required')], 422);
        }

        if ($operation === 'abort') {
            $upload->abort($ticket);

            return response()->noContent();
        }

        if ($operation === 'sign-part') {
            if (! is_int($body->partNumber ?? null)) {
                return response()->json(['message' => Localization::get('filament-forms::uploads.errors.part_number_required')], 422);
            }

            return response()->json($upload->signPart($ticket, $body->partNumber));
        }

        return response()->json($operation === 'finish' ? $upload->finish($ticket) : $upload->complete($ticket), 201);
    }
}
