<?php

namespace Filament\Http;

use Closure;
use Filament\Context;
use Filament\Panel;
use Filament\Persistence\AfterSaveException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use JsonException;
use RuntimeException;
use stdClass;
use Throwable;

class MethodController
{
    public const int MAX_BODY_BYTES = 512 * 1024;

    public function __invoke(Request $request, string $filamentPanel, string $filamentPage): JsonResponse | Response
    {
        /** @var Panel $panel */
        $panel = app('filament.panels.' . $filamentPanel);
        $page = $panel->getPage($filamentPage);
        $context = app(Context::class, ['request' => $request]);

        if (($operation = $request->headers->get('X-Filament-Upload')) !== null) {
            $upload = new UploadRequest($request, $operation);

            return $upload->respond($page->call($context, $upload));
        }

        abort_unless($request->isJson(), 415, 'The request body must be JSON.');
        abort_if($request->headers->has('X-Inertia'), 400, 'Component methods must be called with JSON, not an Inertia visit.');
        abort_if(strlen($request->getContent()) > self::MAX_BODY_BYTES, 413, 'The POST data is too large.');

        // Read the wire body without Laravel's optional trimming/null conversion.
        try {
            $body = json_decode($request->getContent(), depth: 65, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            abort_if($exception->getCode() === JSON_ERROR_DEPTH, 400, 'The request body is nested more than 64 levels deep.');
            abort(400, 'The request body must be valid JSON.');
        }

        if (! $body instanceof stdClass) {
            abort(400);
        }

        /** @var array{component: string, form?: ?string, method: string, arguments?: array<string, mixed>, state?: array<string, mixed>, updated?: list<string>, old?: array<string, mixed>} $decoded */
        $decoded = json_decode($request->getContent(), associative: true, depth: 65, flags: JSON_THROW_ON_ERROR);
        abort_if(count($decoded, COUNT_RECURSIVE) > 1000, 413, 'The POST data is too large.');

        $maxBytes = static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && strlen($value) > 1024) {
                $fail("The {$attribute} field must not be greater than 1024 bytes.");
            }
        };
        $target = $body;
        $depth = 0;

        while (true) {
            $data = get_object_vars($target);
            Validator::make($data, [
                'component' => ['required', 'string', $maxBytes],
                'form' => ['sometimes', 'nullable', 'string', $maxBytes],
                'method' => ['required', 'string', $maxBytes],
                'updated' => ['bail', 'sometimes', 'nullable', 'array', 'list'],
                'updated.*' => ['string'],
            ])->validate();

            foreach (['arguments', 'state', 'old'] as $name) {
                if (isset($data[$name]) && ! $data[$name] instanceof stdClass) {
                    throw ValidationException::withMessages([$name => "The {$name} field must be an object."]);
                }
            }

            $arguments = $data['arguments'] ?? null;

            if (! $arguments instanceof stdClass || ! in_array($data['method'], ['surface', 'readSurface', 'applySurface', 'prepareSurface'], true)) {
                break;
            }

            if (isset($arguments->mount) && ! $arguments->mount instanceof stdClass) {
                throw ValidationException::withMessages(['mount' => 'The mount field must be an object.']);
            }

            if ($data['method'] === 'prepareSurface' || ! ($arguments->request ?? null) instanceof stdClass) {
                break;
            }

            $target = $arguments->request;
            $depth++;
        }

        $decoded['arguments'] ??= [];
        $decoded['state'] ??= [];
        $decoded['old'] ??= [];
        $decoded['updated'] ??= [];

        // Associative decoding loses the distinction between an empty object and an explicit empty list.
        $context->wireRequest = $body;

        // A hook, rendering or JSON encoding can fail after a successful write. Never imply the caller should retry it.
        try {
            return response()->json($page->call($context, $decoded));
        } catch (Throwable $exception) {
            $completed = $request->attributes->get('filament.savedForm') ?? $request->attributes->get('filament.appliedForm');

            if ($target->method === 'submit' && is_string($target->component) && ($exception instanceof AfterSaveException || $completed === $target->component)) {
                report($exception instanceof AfterSaveException ? $exception : new RuntimeException("Form [{$target->component}] was saved but could not reload.", previous: $exception));
                $response = ['result' => null, 'savedWithoutReload' => true];
            } elseif (is_array($feedback = $request->attributes->get('filament.actionFeedback'))) {
                report($exception);
                $response = ['result' => null, ...$feedback];
            } else {
                throw $exception;
            }

            // Return the outcome to the initiating component, not its enclosing drafts.
            while ($depth-- > 0) {
                $response = ['result' => $response];
            }

            return response()->json($response);
        } finally {
            $request->attributes->remove('filament.actionFeedback');
            $request->attributes->remove('filament.savedForm');
            $request->attributes->remove('filament.appliedForm');
        }
    }
}
