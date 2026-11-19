<?php

namespace Ua0leg\Yii2Mcp\components;

/**
 * File-backed store for OAuth clients, auth codes and access/refresh tokens.
 */
final class OAuthStore
{
    private string $dir;

    public function __construct(string $dir)
    {
        $this->dir = $dir;
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0775, true);
        }
    }

    public function saveClient(array $client): void
    {
        $this->write('client_' . $client['client_id'], $client);
    }

    public function getClient(string $clientId): ?array
    {
        return $this->read('client_' . $clientId);
    }

    public function saveCode(string $code, array $payload, int $ttl = 300): void
    {
        $payload['expires_at'] = time() + $ttl;
        $this->write('code_' . $code, $payload);
    }

    public function takeCode(string $code): ?array
    {
        $payload = $this->read('code_' . $code);
        $this->delete('code_' . $code);
        if (!$payload || ($payload['expires_at'] ?? 0) < time()) {
            return null;
        }

        return $payload;
    }

    public function saveToken(string $token, array $payload, int $ttl): void
    {
        $payload['expires_at'] = time() + $ttl;
        $this->write('token_' . hash('sha256', $token), $payload);
    }

    public function getToken(string $token): ?array
    {
        $payload = $this->read('token_' . hash('sha256', $token));
        if (!$payload || ($payload['expires_at'] ?? 0) < time()) {
            return null;
        }

        return $payload;
    }

    public function revokeToken(string $token): void
    {
        $this->delete('token_' . hash('sha256', $token));
    }

    private function path(string $key): string
    {
        return $this->dir . '/' . preg_replace('/[^a-zA-Z0-9_\-]/', '_', $key) . '.json';
    }

    private function write(string $key, array $data): void
    {
        file_put_contents($this->path($key), json_encode($data, JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    private function read(string $key): ?array
    {
        $path = $this->path($key);
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }

    private function delete(string $key): void
    {
        $path = $this->path($key);
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
