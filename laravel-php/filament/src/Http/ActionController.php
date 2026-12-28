<?php

namespace Filament\Http;

use Filament\Actions\Action;
use Filament\Actions\ActionReceipt;
use Filament\Actions\ActionReceipts;
use Filament\Actions\ApprovalConflict;
use Filament\Actions\StaleRecord;
use Filament\Context;
use Filament\Localization;
use Filament\Panel;
use Filament\Resources\Api;
use Illuminate\Auth\Access\AuthorizationException;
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
        /** @var string $name */
        $name = $request->route('filamentAction');
        $action = $panel->getApiAction($slug, $name);
        $api = $action->getApi() ?? abort(404);
        abort_if($request->getQueryString() !== null, 400);
        $requestId = $request->route('requestId');

        if (is_string($requestId)) {
            abort_unless(ActionReceipts::isValidRequestId($requestId), 400);

            return $this->receiptResponse($action, $requestId, $panel->getResourceApi($slug));
        }

        /** @var string $key */
        $key = $request->route('key');
        $recordKey = ResourceController::recordKey($panel->getResource($slug), $key);
        abort_unless(strtolower(trim(explode(';', $request->headers->get('Content-Type') ?? '')[0])) === JsonApi::MEDIA_TYPE, 415);
        $document = json_decode($request->getContent());

        if (! ($document instanceof stdClass) || ! (($document->meta ?? null) instanceof stdClass) || array_diff_key((array) $document, ['meta' => true]) !== []) {
            abort(400);
        }

        $meta = $document->meta;

        if (! (($meta->input ?? null) instanceof stdClass) || array_diff_key((array) $meta, ['input' => true, 'readIdentifier' => true, 'requestId' => true, 'approvalId' => true]) !== []) {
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

        foreach (get_object_vars($meta->input) as $field => $value) {
            if (! is_string($field) || is_numeric($field) || blank($field)) {
                abort(400);
            }

            $input[$field] = static::toArrays($value);
        }

        $context = app(Context::class, ['request' => $request]);
        $started = false;

        try {
            $result = $action->runForApi($context, $recordKey, $input, $identifier, $requestId, $approvalId, $started);
        } catch (StaleRecord $exception) {
            return $this->response(['meta' => ['outcome' => 'rejected'], 'errors' => [['status' => '409', 'code' => 'stale', 'detail' => $exception->getMessage()]]], 409);
        } catch (ValidationException $exception) {
            $errors = [];

            $messages = $exception->validator->errors();

            foreach ($messages->keys() as $field) {
                $name = $api->inputName((string) $field);

                foreach ($messages->get($field) as $message) {
                    $error = ['status' => '422', 'detail' => $message];

                    if ($name !== null) {
                        $error['source'] = ['pointer' => '/meta/input/' . strtr($name, ['~' => '~0', '/' => '~1'])];
                    }

                    $errors[] = $error;
                }
            }

            return $this->response(['meta' => ['outcome' => 'rejected'], 'errors' => $errors], 422);
        } catch (AuthorizationException | ModelNotFoundException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            if (! $started && $exception instanceof ApprovalConflict) {
                return $this->response(['meta' => ['outcome' => 'rejected'], 'errors' => [['status' => '409', 'detail' => $exception->getMessage()]]], 409);
            }

            if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() >= 400 && $exception->getStatusCode() < 500) {
                throw $exception;
            }

            return $this->unknown($exception);
        }

        if ($result instanceof ActionReceipt && $result->outcome === 'accepted') {
            $requestId = $result->id;
        }

        if ($requestId !== null) {
            return $this->receiptResponse($action, $requestId, $panel->getResourceApi($slug), submitted: true);
        }

        // Even a validation exception from a result mapper may follow a committed write.
        try {
            return $this->response(['meta' => $action->apiResult($context, $result, $approvalId)]);
        } catch (Throwable $exception) {
            return $this->unknown($exception);
        }
    }

    /** Converts nested objects to arrays, as in Laravel's JSON requests, so validation rules can reach them. */
    protected static function toArrays(mixed $value): mixed
    {
        return ($value instanceof stdClass || is_array($value)) ? array_map(static::toArrays(...), (array) $value) : $value;
    }

    private function receiptResponse(Action $action, string $requestId, Api $api, bool $submitted = false): JsonResponse
    {
        try {
            $receipt = $action->resolveResult($requestId, $api);
        } catch (StaleRecord | ValidationException $exception) {
            return $this->unknown($exception);
        }

        if ($submitted && $receipt->outcome === 'accepted') {
            return $this->response(['meta' => ['outcome' => 'accepted', 'requestId' => $requestId]], 202);
        }

        $data = array_filter($receipt->data, JsonApi::isAttribute(...), ARRAY_FILTER_USE_KEY);

        return $this->response(['meta' => ['outcome' => $receipt->outcome, ...($data === [] ? [] : ['result' => $data])]]);
    }

    private function unknown(Throwable $exception): JsonResponse
    {
        report($exception);

        return $this->response(['meta' => ['outcome' => 'unknown'], 'errors' => [['status' => '500', 'title' => Localization::get('filament-actions::action.errors.unknown')]]], 500);
    }

    /** @param array<string, mixed> $document */
    private function response(array $document, int $status = 200): JsonResponse
    {
        return response()->json($document, $status, ['Content-Type' => JsonApi::MEDIA_TYPE, 'Cache-Control' => 'private, no-store']);
    }
}
