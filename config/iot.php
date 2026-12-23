<?php

return [
    'jwt' => [
        'secret' => env('JWT_SECRET'),
        'algo' => env('JWT_ALGO', 'HS256'),
    ],

    'mqtt' => [
        'host' => env('MQTT_HOST'),
        'port' => (int) env('MQTT_PORT', 1883),
        'username' => env('MQTT_USERNAME'),
        'password' => env('MQTT_PASSWORD'),
    ],

    'emqx' => [
        'url' => env('EMQX_URL'),
        'api_key_base64' => env('EMQX_API_KEY_BASE64'),
    ],

    'keys' => [
        'mutate_api_key' => env('MUTATE_API_KEY'),
        'light_api_key' => env('LIGHT_API_KEY'),
    ],
];
