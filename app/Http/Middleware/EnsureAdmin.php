<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdmin
{
    public function handle(
        Request $request,
        Closure $next
    ): Response
    {
        if (!$request->user()) {
            return response()->json([
                'message' => 'Bejelentkezés szükséges.'
            ], 401);
        }

        if ($request->user()->is_admin !== true) {
            return response()->json([
                'message' => 'Adminisztrátori jogosultság szükséges.'
            ], 403);
        }

        return $next($request);
    }
}
