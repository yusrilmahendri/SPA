<?php

namespace App\Http\Middleware;

use App\Models\ActivityLog;

class Audit
{
    public function handle($request, $next)
    {
        $response = $next($request);
        if (! $request->attributes->get('item_audited') && ! $request->isMethodSafe() && $response->getStatusCode() < 400 && $request->input('action') !== 'preview') {
            ActivityLog::create(['user_id' => auth()->id(), 'action' => substr($request->method().' '.$request->path().' '.(string) $request->input('action'), 0, 250)]);
            if (! $request->expectsJson() && ! session()->has('errors')) {
                session()->flash('notice', 'Perubahan tersimpan');
            }
        }

        return $response;
    }
}
