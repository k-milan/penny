<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use JsonException;

final readonly class AuthenticateClerkMcp
{
    public function handle(string $token): ?User
    {
        $issuer = config('penny-mcp.clerk.issuer');
        $publicKey = config('penny-mcp.clerk.public_key');
        $subject = config('penny-mcp.clerk.subject');
        $userId = config('penny-mcp.clerk.user_id');
        $resource = config('penny-mcp.resource');

        if (! $issuer || ! $publicKey || ! $subject || ! $userId || ! $resource) {
            return null;
        }

        $segments = explode('.', $token);
        if (count($segments) !== 3) {
            return null;
        }

        [$header, $payload, $signature] = array_map($this->decode(...), $segments);
        if ($header === null || $payload === null || $signature === null) {
            return null;
        }

        try {
            $header = json_decode($header, true, flags: JSON_THROW_ON_ERROR);
            $claims = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (($header['alg'] ?? null) !== 'RS256' || ($header['typ'] ?? null) !== 'at+jwt') {
            return null;
        }

        $key = openssl_pkey_get_public(str_replace('\\n', "\n", $publicKey));
        if ($key === false || openssl_verify($segments[0].'.'.$segments[1], $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            return null;
        }

        $now = now()->timestamp;
        $audience = $claims['aud'] ?? null;
        $scope = $claims['scope'] ?? null;

        if (($claims['iss'] ?? null) !== $issuer || ($claims['sub'] ?? null) !== $subject
            || ! is_int($claims['exp'] ?? null) || $claims['exp'] <= $now
            || (isset($claims['nbf']) && (! is_int($claims['nbf']) || $claims['nbf'] > $now))
            || ! in_array($resource, is_array($audience) ? $audience : [$audience], true)
            || ! is_string($scope) || ! in_array(config('penny-mcp.clerk.scope'), explode(' ', $scope), true)) {
            return null;
        }

        return User::query()->find($userId);
    }

    private function decode(string $segment): ?string
    {
        if (! preg_match('/^[A-Za-z0-9_-]+$/D', $segment)) {
            return null;
        }

        $decoded = base64_decode(strtr($segment, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
