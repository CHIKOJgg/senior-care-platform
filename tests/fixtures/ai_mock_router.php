<?php

declare(strict_types=1);

// Minimal OpenRouter-compatible mock used by tests/test_ai_antifraud.php.

header('Content-Type: application/json; charset=utf-8');

$payload = json_decode((string)file_get_contents('php://input'), true);
$userContent = '';
if (is_array($payload)) {
    foreach ($payload['messages'] ?? [] as $message) {
        if (($message['role'] ?? '') === 'user') {
            $userContent = (string)($message['content'] ?? '');
        }
    }
}

if (str_contains($userContent, 'TRUNCATED_TEST')) {
    // Simulate a free model that hit max_tokens in the middle of advice.
    $content = '{"risk_level":"danger","summary":"Модель оборвала JSON, но вердикт распознан.","advice":["Не отправляйте деньги"';
} else {
    $result = str_contains($userContent, 'DOWNGRADE_TEST')
        ? [
            'risk_level' => 'safe',
            'summary' => 'Модель ошибочно посчитала текст безопасным.',
            'advice' => ['Проверьте информацию.'],
            'signals' => [],
            'confidence' => 0.4,
        ]
        : [
            'risk_level' => 'warning',
            'summary' => 'ИИ заметил подозрительные признаки.',
            'advice' => ['Не сообщайте код из СМС.', 'Позвоните в банк по официальному номеру.'],
            'signals' => ['Просят код из СМС'],
            'confidence' => 0.91,
        ];
    $content = json_encode($result, JSON_UNESCAPED_UNICODE);
}

echo json_encode([
    'id' => 'gen-test',
    'object' => 'chat.completion',
    'created' => time(),
    'model' => 'test/mock',
    'choices' => [[
        'index' => 0,
        'message' => [
            'role' => 'assistant',
            'content' => $content,
        ],
        'finish_reason' => 'stop',
    ]],
    'usage' => [
        'prompt_tokens' => 10,
        'completion_tokens' => 10,
        'total_tokens' => 20,
    ],
], JSON_UNESCAPED_UNICODE);
