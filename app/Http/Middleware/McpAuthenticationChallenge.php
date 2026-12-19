<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final readonly class McpAuthenticationChallenge
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::guard('mcp')->check()) {
            Auth::shouldUse('mcp');

            return $next($request);
        }

        $challenge = 'Bearer realm="mcp", error="invalid_token"';
        if (config('penny-mcp.clerk.issuer')) {
            $resource = config('penny-mcp.resource');
            $metadata = str_replace('/mcp/penny', '/.well-known/oauth-protected-resource/mcp/penny', $resource);
            $challenge = 'Bearer resource_metadata="'.$metadata.'", scope="'.config('penny-mcp.clerk.scope').'"';
        }

        return response()->json(['message' => 'Unauthenticated.'], 401, ['WWW-Authenticate' => $challenge]);
    }
}
