<?php

declare(strict_types=1);

/**
 * 测试用的 HTTP 服务，实现 OpenAI 兼容的对话与流式响应。
 * 启动：php -S 127.0.0.1:8899 tests/Ai/fixtures/server.php.
 */
function emit_sse(): void
{
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    header('Connection: keep-alive');

    $chunks = ['你', '好', '，世界'];

    foreach ($chunks as $chunk) {
        echo 'data: ' . json_encode([
            'id' => 'chatcmpl-test',
            'object' => 'chat.completion.chunk',
            'model' => 'test',
            'choices' => [[
                'index' => 0,
                'delta' => ['content' => $chunk],
                'finish_reason' => null,
            ]],
        ], JSON_UNESCAPED_UNICODE) . "\n\n";
        flush();
        usleep(150000);
    }

    echo 'data: ' . json_encode([
        'id' => 'chatcmpl-test',
        'object' => 'chat.completion.chunk',
        'model' => 'test',
        'choices' => [[
            'index' => 0,
            'delta' => [],
            'finish_reason' => 'stop',
        ]],
        'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 3],
    ], JSON_UNESCAPED_UNICODE) . "\n\n";
    flush();

    echo "data: [DONE]\n\n";
    flush();
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($path === '/json') {
    header('Content-Type: application/json');
    echo json_encode(['object' => 'chat.completion', 'ok' => true]);

    return;
}

if ($path === '/error') {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['message' => 'invalid api key']]);

    return;
}

if ($path === '/sse') {
    emit_sse();

    return;
}

if ($path === '/chat/completions') {
    $payload = json_decode((string) file_get_contents('php://input'), true) ?: [];

    // 审批场景：首轮请求需要审批的工具，拿到工具结果后返回最终文本
    if (($payload['model'] ?? '') === 'approval-model') {
        $hasToolResult = false;

        foreach ($payload['messages'] ?? [] as $message) {
            if (($message['role'] ?? '') === 'tool') {
                $hasToolResult = true;
            }
        }

        header('Content-Type: application/json');
        echo json_encode([
            'id' => 'chatcmpl-approval',
            'object' => 'chat.completion',
            'model' => 'approval-model',
            'choices' => [[
                'index' => 0,
                'message' => $hasToolResult
                    ? ['role' => 'assistant', 'content' => '审批流程已完成']
                    : [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_approve',
                            'type' => 'function',
                            'function' => ['name' => 'danger_action', 'arguments' => '{}'],
                        ]],
                    ],
                'finish_reason' => $hasToolResult ? 'stop' : 'tool_calls',
            ]],
            'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 5, 'total_tokens' => 10],
        ], JSON_UNESCAPED_UNICODE);

        return;
    }

    // 工具调用场景：首轮返回 tool_calls，拿到工具结果后返回最终文本
    if (($payload['model'] ?? '') === 'tool-model') {
        $hasToolResult = false;

        foreach ($payload['messages'] ?? [] as $message) {
            if (($message['role'] ?? '') === 'tool') {
                $hasToolResult = true;
            }
        }

        header('Content-Type: application/json');
        echo json_encode([
            'id' => 'chatcmpl-tool',
            'object' => 'chat.completion',
            'model' => 'tool-model',
            'choices' => [[
                'index' => 0,
                'message' => $hasToolResult
                    ? ['role' => 'assistant', 'content' => '工具结果：from-container']
                    : [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_1',
                            'type' => 'function',
                            'function' => ['name' => 'sample_lookup', 'arguments' => '{}'],
                        ]],
                    ],
                'finish_reason' => $hasToolResult ? 'stop' : 'tool_calls',
            ]],
            'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 5, 'total_tokens' => 10],
        ], JSON_UNESCAPED_UNICODE);

        return;
    }

    if (! empty($payload['stream'])) {
        emit_sse();

        return;
    }

    header('Content-Type: application/json');
    echo json_encode([
        'id' => 'chatcmpl-test',
        'object' => 'chat.completion',
        'model' => $payload['model'] ?? 'test',
        'choices' => [[
            'index' => 0,
            'message' => ['role' => 'assistant', 'content' => '你好，世界'],
            'finish_reason' => 'stop',
        ]],
        'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 3, 'total_tokens' => 6],
    ], JSON_UNESCAPED_UNICODE);

    return;
}

http_response_code(404);
header('Content-Type: application/json');
echo json_encode(['error' => 'not found']);
