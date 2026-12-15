<?php

declare(strict_types=1);

// Load .env for direct `php -S ... router.php` runs. Idempotent when index.php
// already loaded it; real environment variables are never overwritten.
require_once __DIR__ . '/../app/Core/Env.php';
\App\Core\Env::load();

spl_autoload_register(function ($class) {
    $prefix = 'App\\';
    $base_dir = __DIR__ . '/../app/';

    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }

    $relative_class = substr($class, $len);
    $file = $base_dir . str_replace('\\', '/', $relative_class) . '.php';

    if (file_exists($file)) {
        require $file;
    }
});

use App\Core\Router;
use App\Controllers\AuthController;
use App\Controllers\HelpRequestController;
use App\Controllers\AntiFraudController;
use App\Controllers\EducationController;
use App\Controllers\RegionController;
use App\Controllers\ChatController;
use App\Controllers\CoordinatorController;
use App\Controllers\VolunteerController;
use App\Controllers\HealthController;
use App\Controllers\MetricsController;
use App\Controllers\PrivacyController;
use App\Controllers\SosController;

$router = new Router();

// Healthcheck & System routes
$router->get('/api/health', [HealthController::class, 'check']);
$router->get('/api/metrics', [MetricsController::class, 'index']);

// Auth routes
$router->post('/api/auth/login', [AuthController::class, 'login']);
$router->post('/api/auth/device', [AuthController::class, 'deviceLogin']);
$router->post('/api/auth/register', [AuthController::class, 'register']);
$router->get('/api/auth/me', [AuthController::class, 'me']);
$router->post('/api/auth/logout', [AuthController::class, 'logout']);
$router->post('/api/auth/logout-all', [AuthController::class, 'logoutAll']);
$router->post('/api/auth/password', [AuthController::class, 'changePassword']);
$router->post('/api/auth/reset-password', [AuthController::class, 'resetPassword']);
$router->post('/api/coordinator/reset-code', [AuthController::class, 'requestPasswordReset']);

// Help Requests routes
$router->get('/api/requests', [HelpRequestController::class, 'index']);
$router->get('/api/requests/my', [HelpRequestController::class, 'myRequests']);
$router->get('/api/requests/volunteer', [HelpRequestController::class, 'volunteerTasks']);
$router->get('/api/requests/overdue', [CoordinatorController::class, 'watchdog']);
$router->get('/api/requests/{id}', [HelpRequestController::class, 'show']);
$router->post('/api/requests', [HelpRequestController::class, 'store']);
$router->post('/api/requests/{id}/accept', [HelpRequestController::class, 'accept']);
$router->post('/api/requests/{id}/decline-assignment', [HelpRequestController::class, 'declineAssignment']);
$router->post('/api/requests/{id}/complete', [HelpRequestController::class, 'complete']);
$router->post('/api/requests/{id}/rate', [HelpRequestController::class, 'rate']);
$router->post('/api/requests/{id}/cancel', [HelpRequestController::class, 'cancel']);

// Anti-fraud routes
$router->post('/api/antifraud/check', [AntiFraudController::class, 'check']);
$router->get('/api/antifraud/alerts', [AntiFraudController::class, 'alerts']);

// Educational materials
$router->get('/api/education', [EducationController::class, 'index']);
$router->get('/api/education/{id}', [EducationController::class, 'show']);
$router->post('/api/education', [EducationController::class, 'create']);
$router->put('/api/education/{id}', [EducationController::class, 'update']);
$router->delete('/api/education/{id}', [EducationController::class, 'delete']);

// Chat routes
$router->get('/api/chat/{id}', [ChatController::class, 'messages']);
$router->post('/api/chat/{id}', [ChatController::class, 'send']);

// Coordinator, Admin & Gamification routes (Canonical RESTful + Legacy Aliases)
$router->get('/api/admin/coordinators', [CoordinatorController::class, 'coordinators']);
$router->put('/api/admin/users/{id}/region', [CoordinatorController::class, 'updateCoordinatorRegion']);
$router->get('/api/admin/elderly', [CoordinatorController::class, 'elderlyProfiles']);
$router->put('/api/admin/elderly/{id}/address', [CoordinatorController::class, 'updateElderlyAddress']);
$router->get('/api/coordinator/stats', [CoordinatorController::class, 'stats']);
$router->get('/api/coordinator/volunteers', [CoordinatorController::class, 'allVolunteers']);
$router->get('/api/coordinator/volunteers/pending', [CoordinatorController::class, 'pendingVolunteers']);
$router->get('/api/coordinator/volunteers/{id}/training', [CoordinatorController::class, 'volunteerTraining']);
$router->get('/api/regions', [RegionController::class, 'index']);
$router->get('/api/categories', [CoordinatorController::class, 'categories']);
$router->get('/api/coordinator/categories', [CoordinatorController::class, 'categories']);
$router->post('/api/coordinator/categories', [CoordinatorController::class, 'createCategory']);
$router->put('/api/coordinator/categories/{id}', [CoordinatorController::class, 'updateCategory']);
$router->delete('/api/coordinator/categories/{id}', [CoordinatorController::class, 'deleteCategory']);
$router->post('/api/coordinator/volunteers/{id}/rehabilitate', [CoordinatorController::class, 'rehabilitateVolunteer']);
$router->post('/api/coordinator/volunteers/{id}/unrestrict', [CoordinatorController::class, 'unrestrictVolunteer']);
$router->post('/api/coordinator/volunteers/{id}/verify', [CoordinatorController::class, 'verifyVolunteer']);
$router->post('/api/coordinator/volunteers/{id}/reject', [CoordinatorController::class, 'rejectVolunteer']);
$router->get('/api/coordinator/pending-volunteers', [CoordinatorController::class, 'pendingVolunteers']);
$router->post('/api/coordinator/verify-volunteer/{id}', [CoordinatorController::class, 'verifyVolunteer']);
$router->post('/api/coordinator/reject-volunteer/{id}', [CoordinatorController::class, 'rejectVolunteer']);
$router->get('/api/coordinator/requests', [CoordinatorController::class, 'allRequests']);
$router->get('/api/coordinator/requests/{id}/candidates', [CoordinatorController::class, 'requestCandidates']);
$router->post('/api/coordinator/requests/{id}/status', [CoordinatorController::class, 'updateRequestStatus']);
$router->post('/api/coordinator/requests/{id}/assign', [CoordinatorController::class, 'assignVolunteer']);
$router->post('/api/coordinator/alerts', [CoordinatorController::class, 'createAlert']);
$router->delete('/api/coordinator/alerts/{id}', [CoordinatorController::class, 'deleteAlert']);
$router->get('/api/volunteers/leaderboard', [CoordinatorController::class, 'leaderboard']);

// Volunteer Dynamic Badge & Verification routes (Milestone 2)
$router->get('/api/volunteers/my-badge', [VolunteerController::class, 'myBadge']);
$router->get('/api/volunteers/training', [VolunteerController::class, 'trainingMaterials']);
$router->post('/api/volunteers/training/{id}/complete', [VolunteerController::class, 'completeTrainingMaterial']);
$router->get('/api/volunteers/badge/{token}', [VolunteerController::class, 'verifyPublicBadge']);
$router->get('/api/volunteers/badge/{token}/svg', [VolunteerController::class, 'renderBadgeSvg']);
$router->post('/api/volunteers/verify-identity', [VolunteerController::class, 'verifyIdentity']);

// Privacy & Consent routes (Law of RB No. 99-Z / GDPR)
$router->post('/api/consent', [PrivacyController::class, 'recordConsent']);
$router->get('/api/consent', [PrivacyController::class, 'getConsents']);
$router->post('/api/consent/revoke', [PrivacyController::class, 'revokeConsent']);
$router->delete('/api/consent', [PrivacyController::class, 'revokeConsent']);
$router->post('/api/privacy/anonymize', [PrivacyController::class, 'anonymize']);
$router->post('/api/elderly/{id}/anonymize', [PrivacyController::class, 'anonymizeElderly']);

// Emergency SOS routes (Priority 0 & EMERCOM 112 Adapter - Milestone 3)
$router->post('/api/sos', [SosController::class, 'trigger']);
$router->get('/api/sos/my-active', [SosController::class, 'myActive']);
$router->get('/api/sos/active', [SosController::class, 'activeAlerts']);
$router->get('/api/sos/{id}', [SosController::class, 'show']);
$router->post('/api/sos/{id}/resolve', [SosController::class, 'resolveAlert']);
$router->post('/api/sos/elderly/{id}/resolve-all', [SosController::class, 'resolveAllForElderly']);

// Coordinator SOS & Alerts Aliases
$router->get('/api/coordinator/sos-alerts', [SosController::class, 'activeAlerts']);
$router->post('/api/coordinator/sos-alerts/{id}/resolve', [SosController::class, 'resolveAlert']);
$router->post('/api/coordinator/sos-alerts/elderly/{id}/resolve-all', [SosController::class, 'resolveAllForElderly']);
$router->get('/api/coordinator/alerts', [CoordinatorController::class, 'alerts']);

// Task Watchdog & Stale Monitor routes (Milestone 3)
$router->get('/api/coordinator/watchdog', [CoordinatorController::class, 'watchdog']);
$router->get('/api/coordinator/tasks/overdue', [CoordinatorController::class, 'watchdog']);
$router->post('/api/tasks/watchdog/run', [CoordinatorController::class, 'runWatchdog']);
$router->post('/api/coordinator/requests/{id}/reassign', [CoordinatorController::class, 'reassignRequest']);

// Dispatch
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_SERVER['REQUEST_URI'] ?? '/';

if ($method === 'OPTIONS') {
    $corsOrigin = getenv('APP_CORS_ORIGIN') ?: (getenv('APP_ENV') === 'production' ? '' : '*');
    if ($corsOrigin !== '') {
        header('Access-Control-Allow-Origin: ' . $corsOrigin);
    }
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    $allowedHeaders = 'Content-Type, Authorization, X-Auth-Token, X-CSRF-Token';
    if (\App\Services\AuthService::isDemoAuthAllowed()) {
        $allowedHeaders .= ', X-Demo-User';
    }
    header('Access-Control-Allow-Headers: ' . $allowedHeaders);
    exit(0);
}

// CSRF guard for cookie-authenticated mutations. Bearer/header clients are not
// vulnerable to browser CSRF and keep working unchanged.
$method = strtoupper((string)$method);
$cookieToken = $_COOKIE['auth_token'] ?? '';
$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$hasHeaderAuth = preg_match('/Bearer\s+\S+/i', (string)$authHeader) === 1
    || !empty($_SERVER['HTTP_X_AUTH_TOKEN']);
if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)
    && !$hasHeaderAuth
    && is_string($cookieToken)
    && $cookieToken !== ''
) {
    $path = (string)(parse_url($uri, PHP_URL_PATH) ?: '/');
    $exempt = ['/api/auth/login', '/api/auth/register', '/api/auth/device', '/api/auth/reset-password'];
    if (!in_array(rtrim($path, '/'), $exempt, true)) {
        $presented = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!\App\Services\AuthService::verifyCsrfToken($cookieToken, is_string($presented) ? $presented : null)) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            echo json_encode(['error' => 'CSRF token missing or invalid', 'code' => 'CSRF_INVALID'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
}

// Dispatch. Any unhandled exception must produce a clean JSON 500 (no stack trace / path leakage).
try {
    $router->dispatch($method, $uri);
} catch (\Throwable $e) {
    \App\Core\Logger::error('Unhandled API exception', [
        'method' => $method,
        'uri' => $uri,
        'exception' => get_class($e),
        'message' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
    }
    echo json_encode(['error' => 'Внутренняя ошибка сервера', 'code' => 'INTERNAL_ERROR'], JSON_UNESCAPED_UNICODE);
    exit;
}

