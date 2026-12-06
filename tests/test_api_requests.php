<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/Core/Database.php';

function apiCall(string $method, string $path, array $data = null, array $headers = []): array {
    $url = 'http://127.0.0.1:8000' . $path;
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    
    $reqHeaders = ['Content-Type: application/json'];
    foreach ($headers as $h) {
        $reqHeaders[] = $h;
    }

    if ($data !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data, JSON_UNESCAPED_UNICODE));
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $reqHeaders);
    
    $response = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'data' => json_decode($response ?: '', true)];
}

// Clear rate limit cache before running test suite to prevent false negatives from test bursts
array_map('unlink', glob(__DIR__ . '/../storage/cache/rate_limits/*.json') ?: []);

$passed = 0;
$failed = 0;

function assertApi(string $name, bool $condition, string $details = ''): void {
    global $passed, $failed;
    if ($condition) {
        echo "  [PASS] {$name}\n";
        $passed++;
    } else {
        echo "  [FAIL] {$name} - {$details}\n";
        $failed++;
    }
}

echo "========================================================\n";
echo "   COMPREHENSIVE E2E REST API TEST SUITE (PRODUCTION-GRADE)\n";
echo "========================================================\n\n";

// 0. Healthcheck
echo "0. Testing Production Healthcheck Endpoint:\n";
$resHealth = apiCall('GET', '/api/health');
assertApi('Healthcheck returns 200 OK', $resHealth['code'] === 200);
assertApi('Healthcheck reports database connected', ($resHealth['data']['checks']['database']['status'] ?? '') === 'connected');

// 1. Create Help Request
echo "\n1. Testing Help Request Creation (User Function 1):\n";
$res1 = apiCall('POST', '/api/requests', [
    'elderly_id' => 1,
    'category_id' => 1,
    'title' => 'Привезти творог и кефир',
    'description' => 'Купите творог 5% 2 пачки и кефир 1 л',
    'address' => 'Минск, пр-т Независимости 45',
    'latitude' => 53.9168,
    'longitude' => 27.5862
]);
assertApi('Create request returns 201 Created', $res1['code'] === 201);
assertApi('Response contains valid secret code', !empty($res1['data']['secret_code']));
$reqId = $res1['data']['request_id'];
$secretCode = $res1['data']['secret_code'];

// Secret proof-of-presence must never leak through the public feed or detail endpoint.
$resPublicFeed = apiCall('GET', '/api/requests');
$resPublicDetail = apiCall('GET', "/api/requests/{$reqId}");
$feedLeak = false;
foreach (($resPublicFeed['data']['data'] ?? []) as $feedItem) {
    if (isset($feedItem['secret_code'])) {
        $feedLeak = true;
        break;
    }
}
assertApi('Public feed does not expose secret codes', !$feedLeak);
assertApi('Public request detail does not expose secret code', !isset($resPublicDetail['data']['data']['secret_code']));

$pdo = \App\Core\Database::getConnection();
$candidateStmt = $pdo->prepare('SELECT COUNT(*) FROM request_candidates WHERE request_id = :id');
$candidateStmt->execute(['id' => $reqId]);
$candidateCount = (int)$candidateStmt->fetchColumn();
assertApi('Request creation persists ranked candidates in request_candidates', $candidateCount > 0, "Candidates: {$candidateCount}");

$resPurchase = apiCall('POST', '/api/requests', [
    'elderly_id' => 1,
    'category_id' => 1,
    'title' => 'Покупки с чеком',
    'description' => 'Купить продукты по списку',
    'address' => 'Минск, пр-т Независимости 45',
    'latitude' => 53.9168,
    'longitude' => 27.5862,
    'purchase_list' => 'Молоко 1 л, хлеб, творог',
    'purchase_budget' => 25.50,
    'receipt_required' => false
]);
$purchaseId = (int)($resPurchase['data']['request_id'] ?? 0);
$purchaseSecret = (string)($resPurchase['data']['secret_code'] ?? '');
assertApi('Request with purchase list is created', $resPurchase['code'] === 201 && $purchaseId > 0);
$purchaseStmt = $pdo->prepare('SELECT purchase_list, purchase_budget, receipt_required FROM help_requests WHERE id = :id');
$purchaseStmt->execute(['id' => $purchaseId]);
$purchaseRow = $purchaseStmt->fetch(PDO::FETCH_ASSOC) ?: [];
assertApi(
    'Purchase list and budget are stored, receipt is forced for purchases',
    ($purchaseRow['purchase_list'] ?? '') === 'Молоко 1 л, хлеб, творог'
        && abs((float)($purchaseRow['purchase_budget'] ?? 0) - 25.50) < 0.001
        && (int)($purchaseRow['receipt_required'] ?? 0) === 1
);

$purchasePublic = apiCall('GET', "/api/requests/{$purchaseId}");
assertApi(
    'Public request detail does not expose purchase list or budget',
    !isset($purchasePublic['data']['data']['purchase_list'])
        && !isset($purchasePublic['data']['data']['purchase_budget'])
);

$resBadBudget = apiCall('POST', '/api/requests', [
    'elderly_id' => 1,
    'category_id' => 1,
    'title' => 'Некорректная сумма',
    'description' => 'Проверка отрицательной суммы',
    'purchase_budget' => -5
]);
assertApi('Negative purchase budget is rejected', $resBadBudget['code'] === 400);

// 2. Elderly My Requests Endpoint
echo "\n2. Testing Elderly My Requests List:\n";
$resMy = apiCall('GET', '/api/requests/my?elderly_id=1');
assertApi('GET /api/requests/my returns 200', $resMy['code'] === 200);
assertApi('Contains created request with secret code', !empty($resMy['data']['data'][0]['secret_code']));

// 3. Register a New Volunteer
echo "\n3. Testing Volunteer Registration & Verification Defense:\n";
$randomPhone = '+37529' . rand(1000000, 9999999);
$resReg = apiCall('POST', '/api/auth/register', [
    'role_id' => 2,
    'phone' => $randomPhone,
    'name' => 'Иван Новый Волонтёр',
    'password' => 'secret123',
    'birth_date' => '1990-01-01',
    'skills' => 'автомобиль, доставка'
]);
assertApi('Register new volunteer returns 201', $resReg['code'] === 201);
$newVolId = $resReg['data']['user']['id'];
$volToken = $resReg['data']['token'];

$badPhone = '+37529' . rand(1000000, 9999999);
$resBadCoords = apiCall('POST', '/api/auth/register', [
    'role_id' => 2,
    'phone' => $badPhone,
    'name' => 'Тест Некорректные Координаты',
    'password' => 'secret123',
    'birth_date' => '1990-01-01',
    'latitude' => 95,
    'longitude' => 27.5
]);
assertApi('Volunteer registration rejects out-of-range latitude', $resBadCoords['code'] === 400);

$partialPhone = '+37529' . rand(1000000, 9999999);
$resPartialCoords = apiCall('POST', '/api/auth/register', [
    'role_id' => 2,
    'phone' => $partialPhone,
    'name' => 'Тест Частичные Координаты',
    'password' => 'secret123',
    'birth_date' => '1990-01-01',
    'latitude' => 53.9
]);
assertApi('Volunteer registration rejects a lone coordinate', $resPartialCoords['code'] === 400);

$nonNumericPhone = '+37529' . rand(1000000, 9999999);
$resNonNumeric = apiCall('POST', '/api/auth/register', [
    'role_id' => 2,
    'phone' => $nonNumericPhone,
    'name' => 'Тест Строковые Координаты',
    'password' => 'secret123',
    'birth_date' => '1990-01-01',
    'latitude' => 'abc',
    'longitude' => 27.5
]);
assertApi('Volunteer registration rejects non-numeric coordinates', $resNonNumeric['code'] === 400);

$badUserStmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE phone = :phone');
$badUserStmt->execute(['phone' => $badPhone]);
assertApi('Rejected registration does not create a user row', (int)$badUserStmt->fetchColumn() === 0);

$minorPhone = '+37529' . rand(1000000, 9999999);
$resMinor = apiCall('POST', '/api/auth/register', [
    'role_id' => 2,
    'phone' => $minorPhone,
    'name' => 'Тест Несовершеннолетний',
    'password' => 'secret123',
    'birth_date' => '2015-01-01'
]);
assertApi('Volunteer registration rejects applicants under 18', $resMinor['code'] === 400 && ($resMinor['data']['code'] ?? '') === 'AGE_RESTRICTED');

$noBirthPhone = '+37529' . rand(1000000, 9999999);
$resNoBirth = apiCall('POST', '/api/auth/register', [
    'role_id' => 2,
    'phone' => $noBirthPhone,
    'name' => 'Тест Без Даты Рождения',
    'password' => 'secret123'
]);
assertApi('Volunteer registration requires birth_date', $resNoBirth['code'] === 400 && ($resNoBirth['data']['code'] ?? '') === 'BIRTH_DATE_REQUIRED');

// 4. Unverified Volunteer tries to accept request -> MUST BE BLOCKED (403)
echo "\n4. Testing Unverified Volunteer Access Control (Security Guard):\n";
$resBlocked = apiCall('POST', "/api/requests/{$reqId}/accept", ['volunteer_id' => $newVolId]);
assertApi('Unverified volunteer blocked with 403 Forbidden', $resBlocked['code'] === 403);

// 5. Admin Verifies Volunteer -> SUCCEEDS (200)
echo "\n5. Testing Admin Volunteer Verification:\n";
$resVerify = apiCall('POST', "/api/coordinator/verify-volunteer/{$newVolId}");
assertApi('Admin verify volunteer returns 200 OK', $resVerify['code'] === 200 && $resVerify['data']['success'] === true);

// 6. Now Verified Volunteer accepts request -> SUCCEEDS (200)
echo "\n6. Testing Verified Volunteer Accepting Request:\n";
$resAccept = apiCall('POST', "/api/requests/{$reqId}/accept", ['volunteer_id' => $newVolId]);
assertApi('Verified volunteer successfully accepts request', $resAccept['code'] === 200 && $resAccept['data']['success'] === true);
assertApi('Accept response does not disclose the secret code to the volunteer', !isset($resAccept['data']['secret_code']));

// 6b. Volunteer Active Tasks List
echo "\n6b. Testing Volunteer Active Tasks in Progress:\n";
$resVolTasks = apiCall('GET', "/api/requests/volunteer?volunteer_id={$newVolId}&status=in_progress");
assertApi('Volunteer active tasks endpoint returns 200', $resVolTasks['code'] === 200);
assertApi('Contains accepted in_progress task', count($resVolTasks['data']['data'] ?? []) > 0 && (int)$resVolTasks['data']['data'][0]['id'] === (int)$reqId);
assertApi('Volunteer task list does not disclose the secret code', !isset($resVolTasks['data']['data'][0]['secret_code']));

// 7. Complete Request Security Word Validation
echo "\n7. Testing Request Completion & Secret Code Verification:\n";
// 7a. Missing secret code -> 400
$resFailEmpty = apiCall('POST', "/api/requests/{$reqId}/complete", ['secret_code' => '']);
assertApi('Completion without secret code returns 400', $resFailEmpty['code'] === 400);

// 7b. Wrong secret code -> 400
$resFailWrong = apiCall('POST', "/api/requests/{$reqId}/complete", ['secret_code' => 'НеверноеСлово123']);
assertApi('Completion with wrong secret code returns 400', $resFailWrong['code'] === 400);

// 7c. Correct secret code & GPS proof-of-presence -> 200
$resComplete = apiCall('POST', "/api/requests/{$reqId}/complete", [
    'secret_code' => $secretCode,
    'latitude' => 53.9168,
    'longitude' => 27.5862
]);
assertApi('Completion with correct secret code succeeds 200', $resComplete['code'] === 200 && $resComplete['data']['success'] === true);

// 7c2. Purchase requests require a spent amount and a receipt confirmation.
$purchaseAccept = apiCall('POST', "/api/requests/{$purchaseId}/accept", ['volunteer_id' => $newVolId]);
assertApi('Purchase request accepted for completion checks', $purchaseAccept['code'] === 200);

$purchaseNoAmount = apiCall('POST', "/api/requests/{$purchaseId}/complete", [
    'secret_code' => $purchaseSecret,
    'latitude' => 53.9168,
    'longitude' => 27.5862
]);
assertApi('Purchase completion requires spent amount', $purchaseNoAmount['code'] === 400 && ($purchaseNoAmount['data']['code'] ?? '') === 'PURCHASE_SPENT_REQUIRED');

$purchaseNoReceipt = apiCall('POST', "/api/requests/{$purchaseId}/complete", [
    'secret_code' => $purchaseSecret,
    'latitude' => 53.9168,
    'longitude' => 27.5862,
    'purchase_spent' => 24.90
]);
assertApi('Purchase completion requires receipt confirmation', $purchaseNoReceipt['code'] === 400 && ($purchaseNoReceipt['data']['code'] ?? '') === 'RECEIPT_REQUIRED');

$purchaseComplete = apiCall('POST', "/api/requests/{$purchaseId}/complete", [
    'secret_code' => $purchaseSecret,
    'latitude' => 53.9168,
    'longitude' => 27.5862,
    'purchase_spent' => 24.90,
    'receipt_confirmed' => true
]);
assertApi('Purchase completion with amount and receipt succeeds', $purchaseComplete['code'] === 200);

$purchaseDoneStmt = $pdo->prepare('SELECT purchase_spent, receipt_confirmed FROM help_requests WHERE id = :id');
$purchaseDoneStmt->execute(['id' => $purchaseId]);
$purchaseDone = $purchaseDoneStmt->fetch(PDO::FETCH_ASSOC) ?: [];
assertApi(
    'Receipt and spent amount are persisted',
    abs((float)($purchaseDone['purchase_spent'] ?? 0) - 24.90) < 0.001
        && (int)($purchaseDone['receipt_confirmed'] ?? 0) === 1
);

// 7d. Explicit code-only completion (GPS unavailable) is auditable and does not fake coordinates.
$res2 = apiCall('POST', '/api/requests', [
    'elderly_id' => 1,
    'category_id' => 1,
    'title' => 'Подтверждение визита по кодовому слову',
    'description' => 'Проверка fallback-сценария без GPS',
    'address' => 'Минск, пр-т Независимости 45',
    'latitude' => 53.9168,
    'longitude' => 27.5862
]);
$req2Id = (int)($res2['data']['request_id'] ?? 0);
$secret2 = (string)($res2['data']['secret_code'] ?? '');
$res2Accept = apiCall('POST', "/api/requests/{$req2Id}/accept", ['volunteer_id' => $newVolId]);
assertApi('Second request accepted for code-only completion test', $res2Accept['code'] === 200);

$resOldOverride = apiCall('POST', "/api/requests/{$req2Id}/complete", [
    'secret_code' => $secret2,
    'latitude' => 0,
    'longitude' => 0,
    'no_gps_override' => true
]);
assertApi('Legacy no_gps_override flag cannot bypass the geofence', $resOldOverride['code'] === 400);

$resNoCoords = apiCall('POST', "/api/requests/{$req2Id}/complete", ['secret_code' => $secret2]);
assertApi('Completion without GPS requires the explicit secret_word_only flag', $resNoCoords['code'] === 400);

$resCodeOnly = apiCall('POST', "/api/requests/{$req2Id}/complete", [
    'secret_code' => $secret2,
    'secret_word_only' => true
]);
assertApi('Code-only completion succeeds without fake GPS coordinates', $resCodeOnly['code'] === 200 && ($resCodeOnly['data']['completion_method'] ?? '') === 'secret_word');

$codeOnlyDb = $pdo->prepare('SELECT completion_method, completed_lat, completed_lon, distance_to_target FROM help_requests WHERE id = :id');
$codeOnlyDb->execute(['id' => $req2Id]);
$codeOnlyRow = $codeOnlyDb->fetch(PDO::FETCH_ASSOC) ?: [];
assertApi(
    'Code-only completion records method and stores no fake coordinates',
    ($codeOnlyRow['completion_method'] ?? '') === 'secret_word'
        && $codeOnlyRow['completed_lat'] === null
        && $codeOnlyRow['completed_lon'] === null
        && $codeOnlyRow['distance_to_target'] === null
);

// 8. Admin Rejects / Revokes Volunteer
echo "\n8. Testing Admin Volunteer Rejection / Revocation:\n";
$resReject = apiCall('POST', "/api/coordinator/reject-volunteer/{$newVolId}");
assertApi('Admin rejection returns 200', $resReject['code'] === 200);

// 9. Anti-Fraud Scanner (User Function 2)
echo "\n9. Testing Anti-Fraud Scanner (User Function 2):\n";
$resFraud = apiCall('POST', '/api/antifraud/check', ['text' => 'Срочно переведите деньги на безопасный счёт и назовите код из смс']);
assertApi('Danger fraud text identified as danger', $resFraud['data']['result']['risk_level'] === 'danger');

$resSafe = apiCall('POST', '/api/antifraud/check', ['text' => 'Здравствуйте, внук приедет на выходных']);
assertApi('Safe text identified as safe', $resSafe['data']['result']['risk_level'] === 'safe');

$resObfuscated = apiCall('POST', '/api/antifraud/check', ['text' => "код\u{200B} из смс, сvv"]);
assertApi('Anti-fraud normalization catches zero-width and homoglyph obfuscation', $resObfuscated['data']['result']['risk_level'] === 'danger');

// 10. Admin Analytics & Requests Management
echo "\n10. Testing Admin Analytics & Management Endpoints:\n";
$resStats = apiCall('GET', '/api/coordinator/stats');
assertApi('Admin stats contains total_requests', isset($resStats['data']['stats']['total_requests']));
assertApi('Admin stats contains category_distribution', is_array($resStats['data']['stats']['category_distribution']));

$resAdminReqs = apiCall('GET', '/api/coordinator/requests');
assertApi('Admin requests list returns all requests', is_array($resAdminReqs['data']['data']));

// 11. Admin Alerts Management (Create, List, Delete)
echo "\n11. Testing Admin Alerts Management:\n";
$resAlertCreate = apiCall('POST', '/api/coordinator/alerts', [
    'title' => 'Тестовое оповещение района',
    'description' => 'Проверка оповещения в ТЦСОН',
    'severity' => 'danger'
]);
assertApi('Create alert returns 201', $resAlertCreate['code'] === 201);
$alertId = $resAlertCreate['data']['alert_id'];

$resAlertDelete = apiCall('DELETE', "/api/coordinator/alerts/{$alertId}");
assertApi('Delete alert returns 200', $resAlertDelete['code'] === 200);

// 12. Authentication, Token verification and RBAC
echo "\n12. Testing Authentication & RBAC Access Control:\n";
$resLogin = apiCall('POST', '/api/auth/login', [
    'phone' => '+375299999999',
    'password' => 'password123'
]);
assertApi('Admin login returns 200 and token', $resLogin['code'] === 200 && !empty($resLogin['data']['token']));
$adminToken = $resLogin['data']['token'];

$resMe = apiCall('GET', '/api/auth/me', null, ["Authorization: Bearer {$adminToken}"]);
assertApi('GET /api/auth/me with Bearer token identifies Admin user', $resMe['code'] === 200 && ($resMe['data']['user']['role_code'] ?? '') === 'admin');

// Volunteer tries to create alert -> MUST BE 403 Forbidden
$resForbidden = apiCall('POST', '/api/coordinator/alerts', [
    'title' => 'Попытка взлома',
    'description' => 'Несанкционированное оповещение'
], ["Authorization: Bearer {$volToken}"]);
assertApi('Volunteer token blocked from admin alerts with 403 Forbidden', $resForbidden['code'] === 403);

echo "\n--------------------------------------------------------\n";
echo "E2E API RESULTS: Total: " . ($passed + $failed) . " | Passed: {$passed} | Failed: {$failed}\n";
echo "========================================================\n";

if ($failed > 0) {
    exit(1);
}
