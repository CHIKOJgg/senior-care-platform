<?php

declare(strict_types=1);

/**
 * Regression suite for cookie-auth CSRF protection.
 *
 * Bearer clients must remain unaffected; browser cookie mutations must present
 * the derived X-CSRF-Token header.
 */

$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://127.0.0.1:8000', '/');
$passed = 0;
$failed = 0;

function assertCsrf(string $name, bool $condition, string $details = ''): void
{
    global $passed, $failed;
    if ($condition) {
        echo "  [PASS] {$name}\n";
        $passed++;
        return;
    }
    $failed++;
    echo "  [FAIL] {$name}" . ($details !== '' ? " - {$details}" : '') . "\n";
}

/**
 * @return array{code:int, body:string, json:mixed}
 */
function csrfRequest(
    string $method,
    string $path,
    ?array $data = null,
    array $headers = [],
    ?string $cookieJar = null
): array {
    global $baseUrl;
    $ch = curl_init($baseUrl . $path);
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'Accept: application/json'], $headers),
    ];
    if ($cookieJar !== null) {
        $options[CURLOPT_COOKIEJAR] = $cookieJar;
        $options[CURLOPT_COOKIEFILE] = $cookieJar;
    }
    curl_setopt_array($ch, $options);
    if ($data !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data, JSON_UNESCAPED_UNICODE));
    }
    $body = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['code' => $code, 'body' => $body, 'json' => json_decode($body, true)];
}

function authTokenFromJar(string $jar): string
{
    if (!is_file($jar)) {
        return '';
    }
    foreach (file($jar, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if ($line === '' || ($line[0] === '#' && !str_starts_with($line, '#HttpOnly_'))) {
            continue;
        }
        $line = (string)preg_replace('/^#HttpOnly_/', '', $line);
        $parts = preg_split('/\t+/', $line);
        if (is_array($parts) && count($parts) >= 7 && $parts[5] === 'auth_token') {
            return trim((string)$parts[6]);
        }
    }
    return '';
}

echo "========================================================\n";
echo "   COOKIE-AUTH CSRF PROTECTION TESTS\n";
echo "========================================================\n\n";

$jar = tempnam(sys_get_temp_dir(), 'csrf_jar_');
$login = csrfRequest('POST', '/api/auth/login', [
    'phone' => '+375291112233',
    'password' => 'password123',
], [], $jar);
assertCsrf('Demo senior login succeeds and sets a cookie', $login['code'] === 200 && !empty($login['json']['token']));

$cookieToken = authTokenFromJar($jar);
assertCsrf('Auth token cookie is present in the jar', $cookieToken !== '');

$page = csrfRequest('GET', '/', null, [], $jar);
$csrfToken = '';
if (preg_match('/window\.APP_CONFIG\s*=\s*(\{.*?\});/s', $page['body'], $matches)) {
    $config = json_decode($matches[1], true);
    $csrfToken = is_array($config) ? (string)($config['csrfToken'] ?? '') : '';
}
assertCsrf('Authenticated page exposes a CSRF token', strlen($csrfToken) === 64);

$blocked = csrfRequest('POST', '/api/consent', [
    'consent_type' => 'GEOLOCATION_TRACKING',
], [], $jar);
assertCsrf('Cookie-authenticated POST without CSRF token is rejected with 403', $blocked['code'] === 403);

$allowed = csrfRequest('POST', '/api/consent', [
    'consent_type' => 'GEOLOCATION_TRACKING',
], ['X-CSRF-Token: ' . $csrfToken], $jar);
assertCsrf(
    'Cookie-authenticated POST with a valid CSRF token succeeds',
    in_array($allowed['code'], [200, 201], true),
    "HTTP {$allowed['code']} {$allowed['body']}"
);

$bearer = csrfRequest('POST', '/api/consent', [
    'consent_type' => 'GEOLOCATION_TRACKING',
], ['Authorization: Bearer ' . (string)$login['json']['token']]);
assertCsrf(
    'Bearer-authenticated POST does not require a CSRF token',
    in_array($bearer['code'], [200, 201], true),
    "HTTP {$bearer['code']} {$bearer['body']}"
);

if (is_file($jar)) {
    @unlink($jar);
}

echo "\n--------------------------------------------------------\n";
echo "CSRF RESULTS: Total: " . ($passed + $failed) . " | Passed: {$passed} | Failed: {$failed}\n";
echo "========================================================\n";

exit($failed === 0 ? 0 : 1);
