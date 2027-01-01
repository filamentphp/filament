<?php

namespace Filament\Http;

use Filament\Actions\Action;
use Filament\Actions\ActionFailed;
use Filament\Actions\ActionInterrupted;
use Filament\Actions\ActionReceipt;
use Filament\Actions\ActionReceipts;
use Filament\Actions\ApprovalConflict;
use Filament\Actions\StaleRecord;
use Filament\Context;
use Filament\Localization;
use Filament\Panel;
use Filament\Resources\Api;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class ActionController
{
    public function __invoke(Request $request): JsonResponse
    {
        $panel = Panel::fromRequest($request);
        /** @var string $slug */
        $slug = $request->route('filamentResource');
        /** @var string | null $operation */
        $operation = $request->route('filamentWrite');

        if ($operation === null) {
            /** @var string $name */
            $name = $request->route('filamentAction');
            $action = $panel->getApiAction($slug, $name);
        } else {
            $action = $panel->getApiWriteAction($slug, $operation);

            if (($parent = $action->getParentRelationship()) !== null) {
                $parentKey = $parent->registration === null ? null : $request->route($parent->registration->getParentRouteParameterName($panel));

                if (! is_string($parentKey)) {
                    abort(404);
                }

                $action = $action->forParent(ResourceController::recordKey($parent->registration->getParentResource($panel), $parentKey));
                $action->getParentRelationship()?->resolve($panel->getResource($slug));
            }
        }

        $api = $panel->getResourceApi($slug);
        abort_if($request->getQueryString() !== null, 400);
        $requestId = $request->route('requestId');

        if (is_string($requestId)) {
            abort_unless(ActionReceipts::isValidRequestId($requestId), 400);

            return self::receiptResponse($action, $requestId, $api);
        }

        /** @var string | null $key */
        $key = $request->route('key');
        $resource = $panel->getResource($slug);
        $recordKey = $key === null ? null : ResourceController::recordKey($resource, $key);
        $emptyDelete = $operation === 'delete' && $request->getContent() === '';
        abort_unless($emptyDelete || strtolower(trim(explode(';', $request->headers->get('Content-Type') ?? '')[0])) === JsonApi::MEDIA_TYPE, 415);
        $document = $emptyDelete ? new stdClass : json_decode($request->getContent());

        if (! $document instanceof stdClass) {
            abort(400);
        }

        $meta = property_exists($document, 'meta') ? $document->meta : new stdClass;

        if (! $meta instanceof stdClass) {
            abort(400);
        }

        $fields = new stdClass;
        $pivot = null;
        // A related write may send values for the link to the parent in `data.meta.pivot`.
        $isRelated = $operation !== null && $action->getParentRelationship() !== null;

        if ($operation === null) {
            if (! ($meta->input ?? null) instanceof stdClass) {
                abort(400);
            }

            $fields = $meta->input;
            unset($meta->input);
        } elseif ($operation !== 'delete') {
            $data = $document->data ?? null;

            if (! $data instanceof stdClass || ! is_string($data->type ?? null) || ! ($data->attributes ?? null) instanceof stdClass) {
                abort(400);
            }

            abort_unless($data->type === $slug, 409);

            if ($operation === 'update') {
                abort_unless(is_string($data->id ?? null), 400);
                abort_unless($data->id === $key, 409);
                unset($data->id);
            }

            abort_if(array_diff_key((array) $data, ['type' => true, 'attributes' => true, ...($isRelated ? ['meta' => true] : [])]) !== [], 400);
            $fields = $data->attributes;

            if (property_exists($data, 'meta')) {
                $recordMeta = $data->meta;
                $pivot = $recordMeta instanceof stdClass && array_diff_key((array) $recordMeta, ['pivot' => true]) === [] ? ($recordMeta->pivot ?? null) : null;

                if (! $pivot instanceof stdClass) {
                    abort(400);
                }
            }

            unset($document->data);
        }

        if (array_diff_key((array) $document, ['meta' => true]) !== [] || array_diff_key((array) $meta, ['readIdentifier' => true, 'requestId' => true, 'approvalId' => true]) !== []) {
            abort(400);
        }

        $approvalId = null;

        if (property_exists($meta, 'approvalId')) {
            $approvalId = $meta->approvalId;

            if (! is_string($approvalId) || ! Str::isUuid($approvalId) || $action->getApproval() === null) {
                abort(400);
            }
        }

        $requestId = null;

        if (property_exists($meta, 'requestId')) {
            $requestId = $meta->requestId;

            if (! is_string($requestId) || ! ActionReceipts::isValidRequestId($requestId)) {
                abort(400);
            }
        }

        $identifier = null;

        if (property_exists($meta, 'readIdentifier')) {
            $identifier = $meta->readIdentifier;

            if (! is_string($identifier)) {
                abort(400);
            }
        }

        $input = [];

        foreach (get_object_vars($fields) as $field => $value) {
            if (! is_string($field) || is_numeric($field) || blank($field)) {
                abort(400);
            }

            $input[$field] = static::toArrays($value);
        }

        $pivotInput = $pivot === null ? null : static::toArrays($pivot);

        return self::run($action, app(Context::class, ['request' => $request]), $resource, $slug, $api, $operation, $recordKey, $input, $identifier, $requestId, $approvalId, is_array($pivotInput) ? $pivotInput : null);
    }

    /**
     * Runs an action or resource write with input already read from a request.
     *
     * @param  array<string, mixed>  $input
     * @param  array<array-key, mixed> | null  $pivot  The values a related write sends for the link to the parent, apart from the record's attributes.
     *
     * @internal
     */
    public static function run(Action $action, Context $context, Resource $resource, string $slug, Api $api, ?string $operation, int | string | null $recordKey, array $input, ?string $identifier, ?string $requestId, ?string $approvalId, ?array $pivot = null): JsonResponse
    {
        if (($operation !== null) && ($action->getParentRelationship() !== null)) {
            if (array_key_exists('pivot', $input)) {
                return self::response(['meta' => ['outcome' => 'rejected'], 'errors' => [[
                    'status' => '422', 'detail' => Localization::get('filament-actions::action.validation.unexpected_input'), 'source' => ['pointer' => '/data/attributes/pivot'],
                ]]], 422);
            }

            if ($pivot !== null) {
                $input['pivot'] = [];

                foreach ($pivot as $field => $value) {
                    if (! is_string($field) || is_numeric($field) || blank($field)) {
                        abort(400);
                    }

                    $input['pivot'][$field] = $value;
                }
            }
        } elseif ($pivot !== null) {
            abort(400);
        }

        $started = false;

        try {
            $result = $action->runForApi($context, $recordKey, $input, $identifier, $requestId, $approvalId, $started, $operation === null ? null : $api);
        } catch (StaleRecord $exception) {
            return self::response(['meta' => ['outcome' => 'rejected'], 'errors' => [['status' => '409', 'code' => 'stale', 'detail' => $exception->getMessage()]]], 409);
        } catch (ActionFailed | ActionInterrupted $exception) {
            if ($operation === null || ($exception instanceof ActionInterrupted && ($started || $exception->outcome === 'unknown'))) {
                return self::unknown($exception);
            }

            return self::response(['meta' => ['outcome' => 'rejected'], 'errors' => [['status' => '422', 'detail' => $exception->getMessage() ?: Localization::get('filament-actions::action.errors.failure')]]], 422);
        } catch (ValidationException $exception) {
            $errors = [];

            foreach ($exception->validator->errors()->messages() as $field => $messages) {
                $name = match ($operation) {
                    null => $action->getApi()?->inputName((string) $field),
                    'delete' => null,
                    default => $field === '' ? null : (string) $field,
                };

                foreach ($messages as $message) {
                    $error = ['status' => '422', 'detail' => $message];

                    if ($name !== null) {
                        $error['source'] = ['pointer' => match (true) {
                            $operation === null => '/meta/input/' . strtr($name, ['~' => '~0', '/' => '~1']),
                            str_starts_with($name, 'pivot.') => '/data/meta/pivot/' . strtr(substr($name, 6), ['~' => '~0', '/' => '~1']),
                            default => '/data/attributes/' . strtr($name, ['~' => '~0', '/' => '~1']),
                        }];
                    }

                    $errors[] = $error;
                }
            }

            return self::response(['meta' => ['outcome' => 'rejected'], 'errors' => $errors], 422);
        } catch (AuthorizationException | ModelNotFoundException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            if (! $started && $exception instanceof ApprovalConflict) {
                return self::response(['meta' => ['outcome' => 'rejected'], 'errors' => [['status' => '409', 'detail' => $exception->getMessage()]]], 409);
            }

            if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() >= 400 && $exception->getStatusCode() < 500) {
                throw $exception;
            }

            return self::unknown($exception);
        }

        if ($result instanceof ActionReceipt && $result->outcome === 'accepted') {
            $requestId = $result->id;
        }

        if ($requestId !== null && ($operation === null || $result === null || $result instanceof ActionReceipt)) {
            return self::receiptResponse($action, $requestId, $api, submitted: true);
        }

        // Even a validation exception from a result mapper may follow a committed write.
        try {
            if ($operation !== null) {
                if ($approvalId !== null) {
                    $action->getApproval()?->rounds()->finish($approvalId, 'success');
                }

                $saved = null;
                $pivot = [];

                if ($operation !== 'delete' && $result instanceof Record) {
                    $saved = $resource->projectSourceRecord($result, $api);
                } elseif ($operation !== 'delete' && $result instanceof Model) {
                    $savedKey = $result->getKey();

                    if (is_int($savedKey) || is_string($savedKey)) {
                        $saved = $result->getConnection()->usingWritePdo(static fn (): ?Record => $resource->findForApi($api, $savedKey));
                        $pivot = $resource->getParentPivotValues([$savedKey], useWritePdo: true)[$savedKey] ?? [];
                    }
                }

                return self::response([
                    'meta' => ['outcome' => 'success'],
                    ...($saved === null ? [] : ['data' => ResourceController::record($saved, $slug, pivot: $pivot)]),
                ], $operation === 'create' ? 201 : 200);
            }

            return self::response(['meta' => $action->apiResult($context, $result, $approvalId)]);
        } catch (Throwable $exception) {
            return self::unknown($exception);
        }
    }

    /** Converts nested objects to arrays, as in Laravel's JSON requests, so validation rules can reach them. */
    protected static function toArrays(mixed $value): mixed
    {
        return ($value instanceof stdClass || is_array($value)) ? array_map(static::toArrays(...), (array) $value) : $value;
    }

    private static function receiptResponse(Action $action, string $requestId, Api $api, bool $submitted = false): JsonResponse
    {
        try {
            $receipt = $action->resolveResult($requestId, $api);
        } catch (StaleRecord | ValidationException $exception) {
            return self::unknown($exception);
        }

        if ($submitted && $receipt->outcome === 'accepted') {
            return self::response(['meta' => ['outcome' => 'accepted', 'requestId' => $requestId]], 202);
        }

        $data = array_filter($receipt->data, JsonApi::isAttribute(...), ARRAY_FILTER_USE_KEY);

        return self::response(['meta' => ['outcome' => $receipt->outcome, ...($data === [] ? [] : ['result' => $data])]]);
    }

    private static function unknown(Throwable $exception): JsonResponse
    {
        report($exception);

        return self::response(['meta' => ['outcome' => 'unknown'], 'errors' => [['status' => '500', 'title' => Localization::get('filament-actions::action.errors.unknown')]]], 500);
    }

    /** @param array<string, mixed> $document */
    private static function response(array $document, int $status = 200): JsonResponse
    {
        return response()->json($document, $status, ['Content-Type' => JsonApi::MEDIA_TYPE, 'Cache-Control' => 'private, no-store']);
    }
}
