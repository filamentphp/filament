<?php

namespace Filament\Http;

use Filament\Localization;
use Filament\Panel;
use Filament\Resources\DataRequest;
use Filament\Resources\DataSource;
use Filament\Resources\InvalidSelection;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** @internal */
class DataController
{
    public function __invoke(Request $request): JsonResponse
    {
        $slug = $request->route('filamentResourceData');

        if (is_string($slug)) {
            abort_unless($request->user() instanceof Authenticatable, 401);
        }

        try {
            $data = DataRequest::fromRequest($request);

            if (is_string($slug)) {
                $panel = Panel::fromRequest($request);
                $result = $panel->getResource($slug)->readData($panel->getResourceDataSource($slug), $data);
            } else {
                $name = $request->route('filamentDataSource');
                $source = is_string($name) ? app('filament.data-sources.' . $name) : null;

                if (! $source instanceof DataSource) {
                    abort(404);
                }

                $result = $source->read($data);
            }
        } catch (InvalidSelection $exception) {
            return response()->json(['message' => Localization::get('filament-panels::resources/validation.invalid_data_request'), 'parameter' => $exception->field], 422);
        }

        return response()->json($result, headers: ['Cache-Control' => 'private, no-store']);
    }
}
