<?php

namespace Filament\Http;

use Closure;
use Filament\Auth\Pages\AuthPage;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Localization;
use Filament\Notifications\FilamentBroadcastChannel;
use Filament\Notifications\Notification;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\AfterSaveException;
use Filament\Resources\InvalidSelection;
use Filament\Schemas\Tree;
use Illuminate\Container\Attributes\RouteParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Support\Header;
use JsonException;
use RuntimeException;
use stdClass;
use Throwable;

class MethodController
{
    public const int MAX_BODY_BYTES = 512 * 1024;

    private const int MAX_LOADED_SCHEMAS = 500;

    public function __invoke(Request $request, #[RouteParameter] string $filamentPage): JsonResponse | Response | RedirectResponse
    {
        $panel = Panel::fromRequest($request);
        $page = $panel->getPage($filamentPage);

        return $this->handle($request, $page) ?? redirect($panel->pageUrl($request, $page));
    }

    /** @internal */
    public function handle(Request $request, Page $page, ?string $defaultForm = null, bool $readOnly = false): JsonResponse | Response | RedirectResponse | null
    {
        abort_if($readOnly && ($request->hasHeader('X-Filament-Upload') || $request->hasHeader('X-Filament-Form')), 403);
        $context = app(Context::class, ['request' => $request]);

        if (($operation = $request->headers->get('X-Filament-Upload')) !== null) {
            $upload = new UploadRequest($request, $operation);

            return $upload->respond($page->call($context, $upload));
        }

        $form = $request->headers->get('X-Filament-Form');
        $bytes = strlen($request->getContent());
        $method = $form === null && $defaultForm === null && $request->isJson();
        abort_if($bytes > self::MAX_BODY_BYTES * ($method ? 2 : 1), 413, Localization::get('filament-forms::uploads.errors.too_large'));

        if ($form !== null) {
            return $this->submitDirectly($context, $page, rawurldecode($form));
        }

        if ($defaultForm !== null && (! $request->isJson() || ! $request->json()->has('component') || ! $request->json()->has('method'))) {
            return $this->submitDirectly($context, $page, $defaultForm);
        }

        abort_unless($request->isJson(), 415, Localization::get('filament-panels::requests.errors.json_required'));
        abort_if($request->headers->has('X-Inertia'), 400, Localization::get('filament-panels::requests.errors.inertia_method'));

        // A browser running older assets reloads the page, as Inertia has it do after a stale visit.
        $version = Inertia::getVersion();

        if ($request->headers->has(Header::VERSION) && $request->headers->get(Header::VERSION) !== $version) {
            if ($request->hasSession()) {
                Session::reflash();
            }

            return response('', 409, [Header::LOCATION => $request->fullUrl(), Header::VERSION => $version]);
        }

        // Laravel flashes nested credentials as old input on an HTML validation redirect.
        abort_if($page instanceof AuthPage && ! $request->expectsJson(), 406);

        // Read the wire body without Laravel's optional trimming/null conversion.
        try {
            $body = json_decode($request->getContent(), depth: 65, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            abort_if($exception->getCode() === JSON_ERROR_DEPTH, 400, Localization::get('filament-panels::requests.errors.depth', ['max' => 64]));
            abort(400, Localization::get('filament-panels::requests.errors.invalid_json'));
        }

        if (! $body instanceof stdClass) {
            abort(400);
        }

        /** @var array{component: string, form?: ?string, method: string, arguments?: array<string, mixed>, state?: array<string, mixed>, updated?: list<string>, old?: array<string, mixed>} $decoded */
        $decoded = json_decode($request->getContent(), associative: true, depth: 65, flags: JSON_THROW_ON_ERROR);
        abort_if(count($decoded, COUNT_RECURSIVE) > 1000, 413, Localization::get('filament-forms::uploads.errors.too_large'));

        $maxBytes = static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && strlen($value) > 1024) {
                $fail(Localization::get('filament-forms::validation.max_bytes', ['attribute' => $attribute, 'max' => 1024]));
            }
        };
        $targets = [];
        $target = $body;

        while ($target instanceof stdClass) {
            $targets[] = $target;

            if (is_string($target->editBaseline ?? null)) {
                $bytes -= strlen($target->editBaseline);

                foreach ((array) ($target->resolutions ?? []) as $resolution) {
                    if ($resolution instanceof stdClass && is_string($resolution->token ?? null)) {
                        $bytes -= strlen($resolution->token);
                    }
                }
            }

            $arguments = $target->arguments ?? null;

            if (! $arguments instanceof stdClass || ! in_array($target->method ?? null, ['surface', 'readSurface', 'applySurface'], true)) {
                break;
            }

            $target = $arguments->request ?? null;
        }

        abort_if($bytes > self::MAX_BODY_BYTES, 413, Localization::get('filament-forms::uploads.errors.too_large'));

        foreach ($targets as $depth => $target) {
            $data = get_object_vars($target);
            Validator::make($data, [
                'component' => ['required', 'string', $maxBytes],
                'form' => ['sometimes', 'nullable', 'string', $maxBytes],
                'method' => ['required', 'string', $maxBytes],
                'updated' => ['bail', 'sometimes', 'nullable', 'array', 'list'],
                'updated.*' => ['string'],
            ])->validate();

            // Laravel skips non-implicit rules for whitespace-only strings.
            $loadedSchemas = $data['loadedSchemas'] ?? [];

            if (! is_array($loadedSchemas) || count($loadedSchemas) > self::MAX_LOADED_SCHEMAS) {
                throw ValidationException::withMessages(['loadedSchemas' => Localization::get('filament-forms::validation.loaded_schemas', ['max' => self::MAX_LOADED_SCHEMAS])]);
            }

            foreach ($loadedSchemas as $index => $key) {
                if (! is_string($key) || strlen($key) > 1024) {
                    throw ValidationException::withMessages(["loadedSchemas.{$index}" => Localization::get('filament-forms::validation.schema_key')]);
                }
            }

            foreach (['arguments', 'state', 'old'] as $name) {
                if (isset($data[$name]) && ! $data[$name] instanceof stdClass) {
                    throw ValidationException::withMessages([$name => Localization::get('filament-forms::validation.object', ['attribute' => $name])]);
                }
            }

            $arguments = $data['arguments'] ?? null;

            if (! $arguments instanceof stdClass || ! in_array($data['method'], ['surface', 'readSurface', 'applySurface', 'prepareSurface'], true)) {
                break;
            }

            if (isset($arguments->mount) && ! $arguments->mount instanceof stdClass) {
                throw ValidationException::withMessages(['mount' => Localization::get('filament-forms::validation.object', ['attribute' => 'mount'])]);
            }
        }

        $decoded['arguments'] ??= [];
        $decoded['state'] ??= [];
        $decoded['old'] ??= [];
        $decoded['updated'] ??= [];

        // Associative decoding loses the distinction between an empty object and an explicit empty list.
        $context->wireRequest = $body;
        // Nested surface requests replace `wireRequest`, but page state stays on the outermost body.
        $request->attributes->set('filament.wireRequest', $body);

        if ($decoded['component'] === 'filament:globalSearch') {
            $panel = Panel::fromRequest($request);
            abort_unless($decoded['method'] === 'getResults' && $request->route('filamentPage') && ! $page->isSimple() && $panel->isGlobalSearchEnabled(), 404);
            $search = $decoded['arguments']['search'] ?? null;

            if (! is_string($search)) {
                abort(422);
            }

            try {
                return response()->json(['result' => $panel->getGlobalSearchResults($search)]);
            } catch (InvalidSelection) {
                abort(422);
            }
        }

        if ($decoded['component'] === 'filament:agent') {
            abort_if($readOnly, 403);
            $conversations = Panel::fromRequest($request)->getAgentConversations($context, $page) ?? abort(404);

            return response()->json(['result' => $conversations->handle($decoded['method'], $decoded['arguments'])]);
        }

        if ($decoded['component'] === 'filament:broadcastNotifications') {
            abort_if($page->isSimple(), 404);
            $subscription = Panel::fromRequest($request)->getBroadcastNotifications($context) ?? abort(404);

            return response()->json(['result' => FilamentBroadcastChannel::handle($subscription, $decoded['method'], $decoded['arguments'])]);
        }

        if ($decoded['component'] === 'filament:navigation') {
            abort_if($page->isSimple() || ! $request->route('filamentPage'), 404);

            return response()->json(['result' => Panel::fromRequest($request)->handleRealtimeNavigation($context, $page, $decoded['method'], $decoded['arguments'])]);
        }

        if ($decoded['component'] === 'filament:databaseNotifications') {
            $notifications = Panel::fromRequest($request)->getDatabaseNotifications($context) ?? abort(404);

            return response()->json(['result' => $notifications->handle($decoded['method'], $decoded['arguments'])]);
        }

        // A hook, rendering or JSON encoding can fail after a successful write. Never imply the caller should retry it.
        try {
            $response = $page->call($context, $decoded, $readOnly);

            if ($notifications = Notification::pull($request)) {
                $response['notifications'] = $notifications;
            }

            return response()->json($response, headers: $page instanceof AuthPage ? ['Cache-Control' => 'no-store, private'] : []);
        } catch (Throwable $exception) {
            $completed = $request->attributes->get('filament.savedForm') ?? $request->attributes->get('filament.appliedForm');

            if (is_string($target->component) && (
                ($target->method === 'submit' && ($exception instanceof AfterSaveException || $completed === $target->component))
                || ($target->method === 'action' && is_string($completed) && str_starts_with($target->component, $completed . '.'))
            )) {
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

            $notifications ??= Notification::pull($request);

            if ($notifications !== []) {
                $response['notifications'] = $notifications;
            }

            return response()->json($response);
        } finally {
            $request->attributes->remove('filament.actionFeedback');
            $request->attributes->remove('filament.savedForm');
            $request->attributes->remove('filament.appliedForm');
        }
    }

    protected function submitDirectly(Context $context, Page $page, string $key): ?RedirectResponse
    {
        $request = $context->request;
        abort_if($key === '' || strlen($key) > 1024, 404);

        try {
            $tree = new Tree($page->getPageSchema(), $context, $context->state);
            $entry = $tree->find($key);

            if (! $entry?->component instanceof Form || ! $entry->component->shouldSubmitDirectly() || $entry->isHidden($context, $context->state)) {
                abort(404);
            }

            abort_if($entry->isDisabled($context, $context->state), 403);

            // Preserve JSON field values before Laravel's trimming and null conversion.
            $input = $request->isJson() ? json_decode($request->getContent(), associative: true, depth: 65) : $request->request->all();

            if (! is_array($input)) {
                abort(400);
            }

            abort_if(count($input, COUNT_RECURSIVE) > 1000, 413, Localization::get('filament-forms::uploads.errors.too_large'));

            $entry->component->submitOnce($context, $key, array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY));
        } catch (ValidationException $exception) {
            if ($request->expectsJson() || $exception->getResponse() !== null) {
                throw $exception;
            }

            // Never flash credentials, including secrets under custom field names.
            return back()->withErrors($exception->errors(), $exception->errorBag);
        }

        return null;
    }
}
