<?php

declare(strict_types=1);

return [
    'resource' => env('PENNY_MCP_RESOURCE_URL') ?: mb_rtrim((string) env('APP_URL', 'http://localhost'), '/').'/mcp/penny',
    'clerk' => [
        'issuer' => env('CLERK_ISSUER'),
        'public_key' => env('CLERK_JWT_KEY'),
        'subject' => env('PENNY_MCP_CLERK_SUBJECT'),
        'user_id' => env('PENNY_MCP_USER_ID'),
        'scope' => 'penny:access',
    ],
];
