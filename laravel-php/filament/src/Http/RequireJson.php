<?php

namespace Filament\Http;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class RequireJson
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $mediaType = $mode === 'openapi' ? 'application/json' : JsonApi::MEDIA_TYPE;

        if (($mode !== 'openapi') && ! $this->supportsContentType($request)) {
            $response = response('', 415);
        } elseif (($mode !== 'openapi') && ! $this->acceptsJsonApi($request)) {
            $response = response('', 406);
        } else {
            // Laravel's authentication middleware must return a 401 even without an `Accept` header.
            $request->headers->set('Accept', $mediaType);
            $response = $next($request);
        }

        // Keep Laravel's status and headers, without exposing its debug response.
        if (($response->isClientError() || $response->isServerError()) && ($response->headers->get('Content-Type') !== JsonApi::MEDIA_TYPE)) {
            $status = $response->getStatusCode();
            $exception = $response->exception ?? null;
            $document = self::errorDocument($status, $exception instanceof Throwable ? $exception : null, $request->route('filamentWrite') !== null && ! $request->isMethod('GET'));
            $response = response()->json($document, $status, $response->headers->all());

            foreach (['Content-Length', 'Content-Encoding', 'ETag'] as $header) {
                $response->headers->remove($header);
            }
        }

        $response->headers->set('Content-Type', $mediaType);

        if ($mode === 'openapi') {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        $response->setVary('Accept', false);

        return $response;
    }

    /**
     * The JSON:API document for an error response, without Laravel's debug details.
     *
     * @return array{errors: list<array{status: string, title: string, detail?: string}>, meta?: array{outcome: string}}
     *
     * @internal
     */
    public static function errorDocument(int $status, ?Throwable $exception, bool $write): array
    {
        $error = ['status' => (string) $status, 'title' => Response::$statusTexts[$status] ?? 'Error'];

        if (($status < 500) && ($exception instanceof AuthorizationException)) {
            $detail = $exception->getMessage();

            if (! in_array($detail, ['', 'This action is unauthorized.', $error['title']], true)) {
                $error['detail'] = $detail;
            }
        }

        return [
            'errors' => [$error],
            ...($write ? ['meta' => ['outcome' => $status < 500 ? 'rejected' : 'unknown']] : []),
        ];
    }

    private function supportsContentType(Request $request): bool
    {
        foreach ($request->headers->all('Content-Type') as $header) {
            if ($header === null) {
                continue;
            }

            $type = strtolower(trim(explode(';', $header, 2)[0]));

            if (($type === JsonApi::MEDIA_TYPE) && ! $this->supportsParameters($header)) {
                return false;
            }
        }

        return true;
    }

    private function acceptsJsonApi(Request $request): bool
    {
        if (! $request->headers->has('Accept')) {
            return true;
        }

        // A more specific range overrides a wildcard, including exclusions with `q=0`.
        $accepted = [];
        $header = implode(',', $request->headers->all('Accept'));

        // Preserve the quotes around profile URIs, which can contain commas and semicolons.
        foreach (preg_split('/"[^"]*+"(*SKIP)(*F)|,/', $header) ?: [] as $range) {
            $type = strtolower(trim(explode(';', $range, 2)[0]));
            $accepted[$type] = ($accepted[$type] ?? false) || $this->supportsParameters($range, accept: true);
        }

        return $accepted[JsonApi::MEDIA_TYPE] ?? $accepted['application/*'] ?? $accepted['*/*'] ?? false;
    }

    private function supportsParameters(string $range, bool $accept = false): bool
    {
        $parts = preg_split('/"[^"]*+"(*SKIP)(*F)|;/', $range);

        if ($parts === false) {
            return false;
        }

        $seen = [];

        foreach (array_slice($parts, 1) as $part) {
            [$name, $value] = array_map(trim(...), explode('=', $part, 2) + [1 => '']);
            $name = strtolower($name);

            if (isset($seen[$name])) {
                return false;
            }

            $seen[$name] = true;

            if (($name === 'profile') && preg_match('/\A"[^"]+"\z/', $value)) {
                continue;
            }

            if ($accept && ($name === 'q') && preg_match('/\A(?:0\.[0-9]{1,3}|1(?:\.0{0,3})?)\z/', $value) && ((float) $value > 0)) {
                continue;
            }

            return false;
        }

        return true;
    }
}
