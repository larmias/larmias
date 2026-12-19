<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Protocol;

/**
 * MCP / JSON-RPC 错误码。
 */
final class ErrorCode
{
    public const PARSE_ERROR = -32700;

    public const INVALID_REQUEST = -32600;

    public const METHOD_NOT_FOUND = -32601;

    public const INVALID_PARAMS = -32602;

    public const INTERNAL_ERROR = -32603;

    public const SESSION_NOT_FOUND = -32001;

    public const RESOURCE_NOT_FOUND = -32002;

    public const RATE_LIMITED = -32003;

    public const RESPONSE_TOO_LARGE = -32004;

    public const SESSION_LIMIT = -32005;
}
