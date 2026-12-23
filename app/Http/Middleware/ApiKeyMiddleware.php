<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApiKeyMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $apiKey = $request->header('X-API-Key')
            ?? $request->query('api_key')
            ?? $request->input('api_key');

        $validKey = config('iot.keys.light_api_key');

        if (!$validKey) {
            return response()->json([
                'status'  => 'error',
                'message' => 'API key not configured on server',
            ], 500);
        }

        if (!$apiKey || $apiKey !== $validKey) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Invalid or missing API key',
            ], 401);
        }

        return $next($request);
    }
}
