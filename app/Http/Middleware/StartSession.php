<?php

namespace App\Http\Middleware;

use Illuminate\Session\Middleware\StartSession as Base;

/**
 * Background reads do not write the session. The whole session is saved at once, so a poll that overlaps
 * a click would put the old copy back, and the message about that click would never be shown.
 */
class StartSession extends Base
{
    protected function saveSession($request)
    {
        $background = $request->isMethod('GET') && $request->user() // signing someone out must still be saved
            && ($request->hasHeader('X-Inertia-Partial-Data') || $request->hasHeader('X-Inertia-Partial-Except') || $request->wantsJson() && ! $request->hasHeader('X-Inertia'));

        if (! $background) {
            parent::saveSession($request);
        }
    }
}
