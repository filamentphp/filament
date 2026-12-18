<?php

namespace Filament\Http;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/** @internal */
class PageContinuation
{
    public static function url(Request $request, ?Model $tenant = null): string
    {
        $user = $request->user();

        if (! $user instanceof Authenticatable) {
            abort(401);
        }

        // Preserve aliases, repeated parameters and empty flags for live updates and edit baselines.
        $path = $request->getBaseUrl() . $request->getPathInfo();
        $query = $request->server->getString('QUERY_STRING');
        $submitted = null;
        $denied = $tenant === null ? 403 : 404;

        if ($request->isMethod('POST')) {
            $parameters = explode('&', $query);
            $submitted = array_pop($parameters);
            $query = implode('&', $parameters);
        } else {
            abort_if($request->query->has('_filament'), $denied);
        }

        $scope = '_filament=' . hash_hmac('sha256', serialize([
            $request->route('filamentPanel'), $path, $query, $user::class, $user->getAuthIdentifier(),
            $tenant === null ? null : [$tenant::class, $tenant->getKey()],
        ]), Crypt::getKey());

        if ($submitted === null) {
            return $path . '?' . ($query === '' ? '' : $query . '&') . $scope;
        }

        abort_unless(hash_equals($scope, $submitted), $denied);
        $request->query->remove('_filament');
        $request->server->set('QUERY_STRING', $query);

        return $path . ($query === '' ? '' : '?' . $query);
    }
}
