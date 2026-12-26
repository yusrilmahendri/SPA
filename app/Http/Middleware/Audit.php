<?php

namespace App\Http\Middleware;

use App\Models\ActivityLog;
use Illuminate\Support\Facades\Log;

class Audit
{
    public function handle($request, $next)
    {
        $response = $next($request);
        if (! $request->attributes->get('item_audited') && ! $request->isMethodSafe() && $response->getStatusCode() < 400 && ! ($request->is('broadcasts') && $request->input('action') === 'preview')) {
            $operation = $request->is('broadcasts', 'contacts/bulk') ? $request->input('action') : null;
            $action = substr(trim($request->method().' '.$request->path().' '.(is_string($operation) ? $operation : '').' '.($request->integer('id') ?: '')), 0, 250);
            if ($request->is('platform/*')) {
                Log::notice('Platform change', ['actor' => auth()->id(), 'action' => $action, 'status' => $request->has('enabled') ? $request->boolean('enabled') : null]);
            } else {
                ActivityLog::create(['user_id' => auth()->id(), 'action' => $action]);
            }
            if (! $request->expectsJson() && ! session()->has('errors')) {
                session()->flash('notice', 'Perubahan tersimpan');
            }
        }

        return $response;
    }
}
