<?php

declare(strict_types=1);

use App\Http\Middleware\McpAuthenticationChallenge;
use App\Mcp\Servers\PennyServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;

Mcp::web('/mcp/penny', PennyServer::class)->withoutMiddleware(AddWwwAuthenticateHeader::class)
    ->middleware([McpAuthenticationChallenge::class, 'throttle:60,1']);

Route::get('/.well-known/oauth-protected-resource/mcp/penny', function (): Illuminate\Http\JsonResponse {
    abort_unless(config('penny-mcp.clerk.issuer'), 404);

    return response()->json([
        'resource' => config('penny-mcp.resource'),
        'authorization_servers' => [config('penny-mcp.clerk.issuer')],
        'scopes_supported' => [config('penny-mcp.clerk.scope')],
        'bearer_methods_supported' => ['header'],
    ]);
});
