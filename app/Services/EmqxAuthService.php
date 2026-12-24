<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class EmqxAuthService
{
    private function baseUrl(): string
    {
        $url = rtrim((string) config('iot.emqx.url'), '/');
        if ($url === '') {
            return '';
        }

        return $url . '/api/v5/authentication/password_based:built_in_database/users';
    }

    private function headers(): array
    {
        return [
            'Authorization' => 'Basic ' . (string) config('iot.emqx.api_key_base64'),
            'Content-Type' => 'application/json',
        ];
    }

    /**
     * @return array{synced: bool, warning: string|null}
     */
    public function createUser(string $username, string $password): array
    {
        $base = $this->baseUrl();
        if ($base === '') {
            return ['synced' => false, 'warning' => null];
        }

        try {
            $response = Http::timeout(5)
                ->withHeaders($this->headers())
                ->post($base, [
                    'user_id' => $username,
                    'password' => $password,
                ]);

            if ($response->successful()) {
                return ['synced' => true, 'warning' => null];
            }

            if ($response->status() === 409) {
                return $this->updatePassword($username, $password);
            }

            return [
                'synced' => false,
                'warning' => 'EMQX sync returned HTTP ' . $response->status() . '.',
            ];
        } catch (\Throwable $e) {
            return [
                'synced' => false,
                'warning' => 'EMQX broker was unreachable; database updated only.',
            ];
        }
    }

    /**
     * @return array{synced: bool, warning: string|null}
     */
    public function updatePassword(string $username, string $password): array
    {
        $base = $this->baseUrl();
        if ($base === '') {
            return ['synced' => false, 'warning' => null];
        }

        try {
            $response = Http::timeout(5)
                ->withHeaders($this->headers())
                ->put($base . '/' . rawurlencode($username), [
                    'password' => $password,
                ]);

            if ($response->successful()) {
                return ['synced' => true, 'warning' => null];
            }

            if ($response->status() === 404) {
                return $this->createUser($username, $password);
            }

            return [
                'synced' => false,
                'warning' => 'EMQX password sync returned HTTP ' . $response->status() . '.',
            ];
        } catch (\Throwable $e) {
            return [
                'synced' => false,
                'warning' => 'EMQX broker was unreachable; database updated only.',
            ];
        }
    }

    /**
     * @return array{synced: bool, warning: string|null}
     */
    public function deleteUser(string $username): array
    {
        $base = $this->baseUrl();
        if ($base === '') {
            return ['synced' => false, 'warning' => null];
        }

        try {
            $response = Http::timeout(5)
                ->withHeaders($this->headers())
                ->delete($base . '/' . rawurlencode($username));

            if ($response->successful() || $response->status() === 404) {
                return ['synced' => true, 'warning' => null];
            }

            return [
                'synced' => false,
                'warning' => 'EMQX delete returned HTTP ' . $response->status() . '.',
            ];
        } catch (\Throwable $e) {
            return [
                'synced' => false,
                'warning' => 'EMQX broker was unreachable; database updated only.',
            ];
        }
    }

    /**
     * @return array{synced: bool, warning: string|null}
     */
    public function renameUser(string $oldUsername, string $newUsername, string $password): array
    {
        $created = $this->createUser($newUsername, $password);
        if (!$created['synced']) {
            return $created;
        }

        if ($oldUsername !== $newUsername) {
            $this->deleteUser($oldUsername);
        }

        return ['synced' => true, 'warning' => null];
    }
}
