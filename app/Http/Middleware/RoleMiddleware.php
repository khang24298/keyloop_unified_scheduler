<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user || ! in_array($user->role, $roles)) {
            return response()->json([
                'type'   => 'https://api.keyloop.com/errors/forbidden',
                'title'  => 'Forbidden',
                'status' => 403,
                'detail' => 'You do not have permission to access this resource.',
            ], 403);
        }

        return $next($request);
    }
}
