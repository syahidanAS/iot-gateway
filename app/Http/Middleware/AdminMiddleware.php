<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $userId = (int) $request->user_id;
        if ($userId <= 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized.',
            ], 401);
        }

        $isAdmin = User::where('id', $userId)
            ->where('is_admin', true)
            ->exists();

        if (!$isAdmin) {
            return response()->json([
                'status' => 'error',
                'message' => 'Forbidden: admin privileges required.',
            ], 403);
        }

        return $next($request);
    }
}
