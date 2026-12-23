<?php

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

if (!function_exists('generate_jwt')) {
    function generate_jwt($user)
    {
        $payload = [
            'iss' => config('app.url'),
            'sub' => $user->id,
            'email' => $user->email,
            'iat' => time(),
            'exp' => time() + 60 * 60 * 24 // 1 hari
        ];

        return JWT::encode($payload, config('iot.jwt.secret'), config('iot.jwt.algo', 'HS256'));
    }
}

if (!function_exists('verify_jwt')) {
    function verify_jwt($token)
    {
        try {
            return JWT::decode($token, new Key(config('iot.jwt.secret'), config('iot.jwt.algo', 'HS256')));
        } catch (\Exception $e) {
            return null;
        }
    }
}
