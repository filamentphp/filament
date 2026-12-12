<?php

namespace Filament\Http;

use Closure;
use Filament\Context;
use Filament\Panel;
use Filament\Persistence\AfterSaveException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use JsonException;
use RuntimeException;
use stdClass;
use Throwable;

class MethodController
{
    public function __invoke(Request $request, string $filamentPanel, string $filamentPage): JsonResponse
    {
        abort_unless($request->isJson(), 415, 'The request body must be JSON.');
        abort_if($request->headers->has('X-Inertia'), 400, 'Component methods must be called with JSON, not an Inertia visit.');
        abort_if(strlen($request->getContent()) > 512 * 1024, 413, 'The POST data is too large.');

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

        /** @var array{component: string, method: string, arguments?: array<string, mixed>, state?: array<string, mixed>, updated?: list<string>, old?: array<string, mixed>} $decoded */
        $decoded = json_decode($request->getContent(), associative: true, depth: 65, flags: JSON_THROW_ON_ERROR);
        abort_if(count($decoded, COUNT_RECURSIVE) > 1000, 413, 'The POST data is too large.');

        $data = get_object_vars($body);
        $maxBytes = static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && strlen($value) > 1024) {
                $fail("The {$attribute} field must not be greater than 1024 bytes.");
            }
        };
        Validator::make($data, [
            'component' => ['required', 'string', $maxBytes],
            'method' => ['required', 'string', $maxBytes],
            'updated' => ['bail', 'sometimes', 'nullable', 'array', 'list'],
            'updated.*' => ['string'],
        ])->validate();

        foreach (['arguments', 'state', 'old'] as $name) {
            if (isset($data[$name]) && ! $data[$name] instanceof stdClass) {
                throw ValidationException::withMessages([$name => "The {$name} field must be an object."]);
            }
        }

        $decoded['arguments'] ??= [];
        $decoded['state'] ??= [];
        $decoded['old'] ??= [];
        $decoded['updated'] ??= [];

        // Associative decoding loses the distinction between an empty object and an explicit empty list.
        $decoded['wireState'] = (array) ($body->state ?? []);

        /** @var Panel $panel */
        $panel = app('filament.panels.' . $filamentPanel);

        // A hook, rendering or JSON encoding can fail after a successful write. Never imply the caller should retry it.
        try {
            return response()->json($panel->getPage($filamentPage)->call(app(Context::class, ['request' => $request]), $decoded));
        } catch (Throwable $exception) {
            if ($decoded['method'] !== 'submit' || (! $exception instanceof AfterSaveException && $request->attributes->get('filament.savedForm') !== $decoded['component'])) {
                throw $exception;
            }

            report($exception instanceof AfterSaveException ? $exception : new RuntimeException("Form [{$decoded['component']}] was saved but could not reload.", previous: $exception));

            return response()->json(['result' => null, 'savedWithoutReload' => true]);
        } finally {
            $request->attributes->remove('filament.savedForm');
        }
    }
}
