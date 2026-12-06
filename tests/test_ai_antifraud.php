<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/Core/Env.php';
require_once __DIR__ . '/../app/Core/Logger.php';
require_once __DIR__ . '/../app/Services/AiClient.php';
require_once __DIR__ . '/../app/Services/AntiFraudService.php';

use App\Core\Env;
use App\Services\AiClient;
use App\Services\AntiFraudService;

$passed = 0;
$failed = 0;

function check(string $name, bool $condition, string $details = ''): void
{
    global $passed, $failed;
    if ($condition) {
        echo "  [PASS] {$name}\n";
        $passed++;
        return;
    }
    echo "  [FAIL] {$name}" . ($details !== '' ? " - {$details}" : '') . "\n";
    $failed++;
}

echo "========================================================\n";
echo "   AI ANTI-FRAUD INTEGRATION TEST\n";
echo "========================================================\n\n";

$port = random_int(18000, 19999);
$command = [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/fixtures/ai_mock_router.php'];
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];
$process = proc_open($command, $descriptors, $pipes, dirname(__DIR__));

if (!is_resource($process)) {
    fwrite(STDERR, "Unable to start the mock AI server.\n");
    exit(2);
}

$ready = false;
for ($i = 0; $i < 30; $i++) {
    $socket = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.1);
    if (is_resource($socket)) {
        fclose($socket);
        $ready = true;
        break;
    }
    usleep(100000);
}

if (!$ready) {
    proc_terminate($process);
    proc_close($process);
    fwrite(STDERR, "Mock AI server did not start.\n");
    exit(2);
}

$envDir = sys_get_temp_dir() . '/senior_env_' . bin2hex(random_bytes(4));
mkdir($envDir);
file_put_contents($envDir . '/.env', "ENV_LOAD_TEST=\"hello world\"\n");
putenv('ENV_LOAD_TEST');
Env::load($envDir);
check('Env loader reads quoted values', getenv('ENV_LOAD_TEST') === 'hello world');
putenv('ENV_LOAD_TEST');
@unlink($envDir . '/.env');
@rmdir($envDir);

putenv('APP_ENV=local');
putenv('AI_PROVIDER=heuristic');
putenv('AI_API_KEY=');

echo "[TEST SUITE 1] Heuristic regression checks:\n";
$heuristicDanger = AntiFraudService::analyze('Сообщите код из смс и три цифры на обороте карты');
check('Danger patterns are still detected', ($heuristicDanger['risk_level'] ?? '') === 'danger');
check('Danger matches are still populated', count($heuristicDanger['danger_matches'] ?? []) >= 2);
$heuristicWarning = AntiFraudService::analyze('Вам звонят в вайбер по поводу проверки счетчиков');
check('Warning patterns are still detected', ($heuristicWarning['risk_level'] ?? '') === 'warning');
$heuristicSafe = AntiFraudService::analyze('Купите пожалуйста буханку хлеба и пачку гречки');
check('Benign text stays safe when AI is not involved', ($heuristicSafe['risk_level'] ?? '') === 'safe');

$baseEnv = [
    'APP_ENV' => 'local',
    'AI_PROVIDER' => 'openrouter',
    'AI_API_KEY' => 'test-key',
    'AI_MODEL' => 'test/mock:free',
    'AI_BASE_URL' => "http://127.0.0.1:{$port}/v1",
    'AI_TIMEOUT_SECONDS' => '3',
    'AI_ENABLE_IN_TESTS' => 'true',
];
foreach ($baseEnv as $key => $value) {
    putenv("{$key}={$value}");
}

echo "\n[TEST SUITE 2] AI result is merged with heuristics:\n";
$raised = AntiFraudService::analyze('Купите, пожалуйста, хлеб и молоко');
check('AI request succeeded', ($raised['ai']['used'] ?? false) === true);
check('AI can raise a safe heuristic verdict to warning', ($raised['risk_level'] ?? '') === 'warning');
check('AI advice is merged', in_array('Позвоните в банк по официальному номеру.', $raised['advice'] ?? [], true));
check('AI signals are returned', ($raised['ai_signals'][0] ?? '') === 'Просят код из СМС');
check('Engine is marked as heuristic+ai', ($raised['engine'] ?? '') === 'heuristic+ai');

echo "\n[TEST SUITE 3] Truncated JSON is recovered:\n";
$partial = AntiFraudService::analyze('TRUNCATED_TEST: переведите деньги');
check('Truncated JSON still counts as AI result', ($partial['ai']['used'] ?? false) === true);
check('Risk level is recovered from partial JSON', ($partial['risk_level'] ?? '') === 'danger');
check('Summary is recovered from partial JSON', ($partial['ai']['summary'] ?? '') !== '');

echo "\n[TEST SUITE 4] AI cannot downgrade a heuristic danger:\n";
$danger = AntiFraudService::analyze('DOWNGRADE_TEST: сообщите код из смс');
check('Heuristic danger keeps priority', ($danger['risk_level'] ?? '') === 'danger');
check('AI metadata still records its lower verdict', ($danger['ai']['risk_level'] ?? '') === 'safe');

echo "\n[TEST SUITE 5] Provider failure falls back to local rules:\n";
putenv('AI_BASE_URL=http://127.0.0.1:1/v1');
$fallback = AntiFraudService::analyze('Сообщите код из смс и CVV карты');
check('Fallback keeps heuristic danger', ($fallback['risk_level'] ?? '') === 'danger');
check('Fallback marks AI as unused', ($fallback['ai']['used'] ?? true) === false);
check('Fallback exposes a safe error marker', ($fallback['ai']['error'] ?? '') === 'unavailable');

echo "\n[TEST SUITE 6] Daily AI budget guard:\n";
$limited = AntiFraudService::analyze('Купите хлеб и молоко', false);
check('Rate-limited call still returns a heuristic verdict', ($limited['risk_level'] ?? '') === 'safe');
check('Rate-limited call is marked', ($limited['ai']['error'] ?? '') === 'rate_limited');

echo "\n[TEST SUITE 7] Missing key never calls an external provider:\n";
putenv('AI_API_KEY=');
putenv('AI_BASE_URL=https://openrouter.ai/api/v1');
$noKey = AntiFraudService::analyze('Купите хлеб и молоко');
check('Heuristic verdict is used', ($noKey['risk_level'] ?? '') === 'safe');
check('AI is not used', ($noKey['ai']['used'] ?? true) === false);
check('AI is reported as not configured', ($noKey['ai']['configured'] ?? true) === false);

echo "\n[TEST SUITE 8] Model output parsing:\n";
$parsed = AiClient::extractJson("```json\n{\"risk_level\":\"danger\",\"summary\":\"test\"}\n```");
check('Fenced JSON is parsed', is_array($parsed) && ($parsed['risk_level'] ?? '') === 'danger');

$wrapped = AiClient::extractJson('Пояснение: {"risk_level":"warning"} конец');
check('JSON inside prose is parsed', is_array($wrapped) && ($wrapped['risk_level'] ?? '') === 'warning');

echo "\n[TEST SUITE 9] Free-model enforcement:\n";
putenv('AI_MODEL=openai/gpt-4o-mini');
check('Paid model is replaced by openrouter/free', AiClient::model() === 'openrouter/free');
putenv('AI_MODEL=google/gemma-4-31b-it:free');
check('Concrete :free model is accepted', AiClient::model() === 'google/gemma-4-31b-it:free');
putenv('AI_MODEL=openrouter/free');
check('Free router is accepted', AiClient::model() === 'openrouter/free');

proc_terminate($process);
proc_close($process);

echo "\n========================================================\n";
echo "RESULT: {$passed} passed, {$failed} failed\n";
echo "========================================================\n";

exit($failed === 0 ? 0 : 1);
