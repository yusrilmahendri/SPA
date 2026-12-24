<?php

namespace App\Http\Middleware;

class ActiveUser
{
    public function handle($request, $next)
    {
        if ($request->user() && $request->user()->enabled === false) {
            auth()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/login');
        }

        return $next($request);
    }
}
