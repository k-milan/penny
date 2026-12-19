<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    config([
        'penny-mcp.resource' => 'https://penny.example.test/mcp/penny',
        'penny-mcp.clerk.issuer' => 'https://clerk.example.test',
        'penny-mcp.clerk.public_key' => openssl_pkey_get_details($this->key)['key'],
        'penny-mcp.clerk.subject' => 'user_owner',
        'penny-mcp.clerk.user_id' => $this->user->id,
    ]);
    $this->payload = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_accounts', 'arguments' => []]];
});

function clerkOAuthToken(OpenSSLAsymmetricKey $key, array $overrides = [], array $header = []): string
{
    $encode = fn (string $value): string => mb_rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $claims = array_replace([
        'sub' => 'user_owner',
        'iss' => 'https://clerk.example.test',
        'aud' => ['https://penny.example.test/mcp/penny'],
        'scope' => 'penny:access offline_access',
        'exp' => now()->addHour()->timestamp,
    ], $overrides);
    $unsigned = $encode(json_encode(array_replace(['alg' => 'RS256', 'typ' => 'at+jwt'], $header))).'.'.$encode(json_encode($claims));
    openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256);

    return $unsigned.'.'.$encode($signature);
}

it('advertises Clerk and the exact resource and challenges unauthenticated clients', function (): void {
    $this->getJson('/.well-known/oauth-protected-resource/mcp/penny')->assertOk()->assertExactJson([
        'resource' => 'https://penny.example.test/mcp/penny',
        'authorization_servers' => ['https://clerk.example.test'],
        'scopes_supported' => ['penny:access'],
        'bearer_methods_supported' => ['header'],
    ]);
    $this->post('/mcp/penny', $this->payload)->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="https://penny.example.test/.well-known/oauth-protected-resource/mcp/penny", scope="penny:access"');
});

it('authenticates the configured Penny owner and isolates other users', function (): void {
    Account::query()->create(['user_id' => $this->user->id, 'name' => 'Owner account', 'type' => 'bank', 'balance' => '100.00']);
    Account::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Other account', 'type' => 'bank', 'balance' => '100.00']);
    $this->withToken(clerkOAuthToken($this->key))->postJson('/mcp/penny', $this->payload)->assertOk()->assertSee('Owner account')->assertDontSee('Other account');
});

it('rejects invalid claims', function (array $claims): void {
    $this->withToken(clerkOAuthToken($this->key, $claims))->postJson('/mcp/penny', $this->payload)->assertUnauthorized();
})->with([
    'wrong issuer' => [['iss' => 'https://other.example.test']],
    'wrong owner' => [['sub' => 'user_other']],
    'wrong audience' => [['aud' => ['https://other.example.test']]],
    'missing audience' => [['aud' => null]],
    'expired' => [['exp' => 1]],
    'not active' => [['nbf' => PHP_INT_MAX]],
    'wrong scope' => [['scope' => 'profile']],
]);

it('rejects session tokens and signatures from other keys', function (): void {
    $this->withToken(clerkOAuthToken($this->key, [], ['typ' => 'JWT']))->postJson('/mcp/penny', $this->payload)->assertUnauthorized();
    Auth::forgetGuards();
    $otherKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $this->withToken(clerkOAuthToken($otherKey))->postJson('/mcp/penny', $this->payload)->assertUnauthorized();
});

it('keeps existing bearer authentication working alongside OAuth', function (): void {
    $token = Str::random(64);
    $this->user->forceFill(['mcp_token_hash' => hash('sha256', $token), 'mcp_token_expires_at' => now()->addDay()])->save();
    $this->withToken($token)->postJson('/mcp/penny', $this->payload)->assertOk();
    $this->user->forceFill(['mcp_token_expires_at' => now()->subSecond()])->save();
    Auth::forgetGuards();
    $this->withToken($token)->postJson('/mcp/penny', $this->payload)->assertUnauthorized();
});
