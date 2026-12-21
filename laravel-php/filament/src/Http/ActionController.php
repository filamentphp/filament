<?php

namespace Filament\Http;

use Filament\Actions\StaleRecord;
use Filament\Context;
use Filament\Panel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class ActionController
{
    public function __invoke(Request $request): JsonResponse
    {
        $panel = Panel::fromRequest($request);
        /** @var string $key */
        $key = $request->route('key');
        /** @var string $slug */
        $slug = $request->route('filamentResource');
        /** @var string $name */
        $name = $request->route('filamentAction');
        $action = $panel->getApiAction($slug, $name);
        $api = $action->getApi() ?? abort(404);
        $recordKey = ResourceController::recordKey($panel->getResource($slug), $key);
        abort_unless(strtolower(trim(explode(';', $request->headers->get('Content-Type') ?? '')[0])) === JsonApi::MEDIA_TYPE, 415);
        $document = json_decode($request->getContent());

        if (! ($document instanceof stdClass) || ! (($document->meta ?? null) instanceof stdClass) || array_diff_key((array) $document, ['meta' => true]) !== [] || $request->getQueryString() !== null) {
            abort(400);
        }

        $meta = $document->meta;

        if (! (($meta->input ?? null) instanceof stdClass) || array_diff_key((array) $meta, ['input' => true, 'readIdentifier' => true]) !== []) {
            abort(400);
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

            $input[$field] = $value;
        }

        $context = app(Context::class, ['request' => $request]);

        try {
            $result = $action->runForApi($context, $recordKey, $input, $identifier);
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
            if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() >= 400 && $exception->getStatusCode() < 500) {
                throw $exception;
            }

            return $this->unknown($exception);
        }

        // Even a validation exception from a result mapper may follow a committed write.
        try {
            return $this->response(['meta' => $action->apiResult($context, $result)]);
        } catch (Throwable $exception) {
            return $this->unknown($exception);
        }
    }

    private function unknown(Throwable $exception): JsonResponse
    {
        report($exception);

        return $this->response(['meta' => ['outcome' => 'unknown'], 'errors' => [['status' => '500', 'title' => 'Check the result before continuing.']]], 500);
    }

    /** @param array<string, mixed> $document */
    private function response(array $document, int $status = 200): JsonResponse
    {
        return response()->json($document, $status, ['Content-Type' => JsonApi::MEDIA_TYPE, 'Cache-Control' => 'private, no-store']);
    }
}
