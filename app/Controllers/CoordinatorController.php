<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Router;
use App\Core\Logger;
use App\Core\Database;
use App\Services\AuthService;
use App\Models\HelpRequest;
use App\Models\RequestCandidate;
use App\Models\VolunteerProfile;
use App\Models\ElderlyProfile;
use App\Models\FraudAlert;
use App\Models\SosAlert;
use App\Models\Category;
use App\Models\EducationalMaterial;
use App\Models\VolunteerTrainingAssignment;
use App\Models\User;
use App\Services\AddressGeocodingService;
use App\Services\GeoMatchingService;
use App\Services\RegionService;
use App\Services\TaskWatchdogService;
use App\Services\VolunteerAssignmentService;

class CoordinatorController
{
    /**
     * null = administrator (all regions), otherwise the coordinator's region.
     */
    private function scopeRegion(): ?string
    {
        return AuthService::regionScope();
    }

    private function filterByRegion(array $rows, ?string $region, string $key = 'region_code'): array
    {
        if ($region === null) {
            return $rows;
        }
        return array_values(array_filter(
            $rows,
            static fn(array $row): bool => RegionService::normalize($row[$key] ?? null) === $region
        ));
    }

    private function requireVolunteerScope(int $userId, ?string $region): array
    {
        $profile = VolunteerProfile::find($userId);
        if (!$profile) {
            Router::json(['error' => 'Профиль волонтёра не найден'], 404);
        }
        if ($region !== null && RegionService::normalize($profile['region_code'] ?? null) !== $region) {
            Router::json(['error' => 'Волонтёр находится в другом регионе'], 403);
        }
        return $profile;
    }

    private function requireRequestScope(array $request, ?string $region): void
    {
        if ($region !== null && RegionService::normalize($request['region_code'] ?? null) !== $region) {
            Router::json(['error' => 'Заявка находится в другом регионе'], 403);
        }
    }

    public function coordinators(): void
    {
        AuthService::requireAuth(['admin']);
        $rows = User::query("
            SELECT u.id, u.name, u.phone, u.region_code
            FROM users u
            JOIN roles r ON r.id = u.role_id
            WHERE r.code = 'coordinator'
            ORDER BY u.name ASC
        ");
        Router::json([
            'success' => true,
            'count' => count($rows),
            'data' => $rows
        ]);
    }

    public function updateCoordinatorRegion(string $id): void
    {
        $admin = AuthService::requireAuth(['admin']);
        $uid = (int)$id;
        $user = User::getWithProfile($uid);
        if (!$user || ($user['role_code'] ?? '') !== 'coordinator') {
            Router::json(['error' => 'Координатор не найден'], 404);
        }

        $input = Router::getJsonInput();
        $region = strtoupper(trim((string)($input['region_code'] ?? '')));
        if (!RegionService::exists($region)) {
            Router::json(['error' => 'Некорректный регион'], 400);
        }

        User::update($uid, ['region_code' => $region]);
        Logger::info("Coordinator #{$uid} region changed to {$region} by Admin #{$admin['user_id']}");

        Router::json([
            'success' => true,
            'user_id' => $uid,
            'region_code' => $region,
            'region_name' => RegionService::name($region)
        ]);
    }

    public function stats(): void
    {
        AuthService::requireAuth(['admin', 'coordinator']);
        $region = $this->scopeRegion();

        $allRequests = $this->filterByRegion(HelpRequest::all(), $region);
        $totalRequests = count($allRequests);
        $activeCount = 0;
        $completedCount = 0;
        $cancelledCount = 0;

        foreach ($allRequests as $r) {
            if ($r['status'] === 'open' || $r['status'] === 'in_progress') {
                $activeCount++;
            } elseif ($r['status'] === 'completed') {
                $completedCount++;
            } elseif ($r['status'] === 'cancelled') {
                $cancelledCount++;
            }
        }

        $volunteers = $this->filterByRegion(VolunteerProfile::all(), $region);
        $totalVolunteers = count($volunteers);
        $verifiedCount = 0;
        $pendingCount = 0;
        $rejectedCount = 0;

        foreach ($volunteers as $v) {
            $status = (int)$v['is_verified'];
            if ($status === 1) {
                $verifiedCount++;
            } elseif ($status === 0) {
                $pendingCount++;
            } else {
                $rejectedCount++;
            }
        }

        // Category breakdown: single query to prevent N+1 overhead.
        // Coordinators only see counts for their own region.
        $categorySql = "SELECT c.id, c.code, c.title, c.icon, COUNT(r.id) AS count
             FROM categories c
             LEFT JOIN help_requests r ON r.category_id = c.id";
        $categoryParams = [];
        if ($region !== null) {
            $categorySql .= " AND r.region_code = :region";
            $categoryParams['region'] = $region;
        }
        $categorySql .= " GROUP BY c.id, c.code, c.title, c.icon ORDER BY c.title ASC";
        $categoryStats = Category::query($categorySql, $categoryParams);
        foreach ($categoryStats as &$cs) {
            $cs['id'] = (int)$cs['id'];
            $cs['count'] = (int)$cs['count'];
        }
        unset($cs);

        $activeAlerts = count(FraudAlert::getActiveAlerts($region));

        Router::json([
            'success' => true,
            'region' => $region,
            'region_name' => $region !== null ? RegionService::name($region) : null,
            'stats' => [
                'total_requests' => $totalRequests,
                'active_requests' => $activeCount,
                'completed_requests' => $completedCount,
                'cancelled_requests' => $cancelledCount,
                'total_volunteers' => $totalVolunteers,
                'verified_volunteers' => $verifiedCount,
                'pending_volunteers' => $pendingCount,
                'rejected_volunteers' => $rejectedCount,
                'active_alerts' => $activeAlerts,
                'category_distribution' => $categoryStats
            ]
        ]);
    }

    public function pendingVolunteers(): void
    {
        AuthService::requireAuth(['admin', 'coordinator']);
        $region = $this->scopeRegion();
        $sql = "SELECT vp.*, u.name, u.phone, u.created_at as registered_at
                FROM volunteer_profiles vp
                JOIN users u ON u.id = vp.user_id
                WHERE (vp.is_verified = 0 OR vp.verification_status = 'PENDING')";
        $params = [];
        if ($region !== null) {
            $sql .= " AND vp.region_code = :region";
            $params['region'] = $region;
        }
        $sql .= " ORDER BY u.created_at DESC";
        $list = VolunteerProfile::query($sql, $params);
        foreach ($list as &$item) {
            if (empty($item['police_clearance_status'])) {
                $item['police_clearance_status'] = 'NOT_SUBMITTED';
            }
        }
        unset($item);

        Router::json([
            'success' => true,
            'count' => count($list),
            'data' => $list
        ]);
    }

    public function allVolunteers(): void
    {
        AuthService::requireAuth(['admin', 'coordinator']);
        $region = $this->scopeRegion();
        $minRating = (isset($_GET['min_rating']) && is_numeric($_GET['min_rating'])) ? (float)$_GET['min_rating'] : null;
        $list = $this->filterByRegion(VolunteerProfile::getAllWithDetails(), $region);
        if ($minRating !== null) {
            $list = array_values(array_filter($list, function ($v) use ($minRating) {
                return (float)($v['rating'] ?? 0) >= $minRating;
            }));
        }
        Router::json([
            'success' => true,
            'count' => count($list),
            'data' => $list,
            'filter' => ['min_rating' => $minRating]
        ]);
    }

    // --- Category management (admin adds types of help requests) ---
    /**
     * Public catalogue of help-request types, used by the request form and admin UI.
     */
    public function categories(): void
    {
        $list = Category::query(
            "SELECT c.*, (SELECT COUNT(*) FROM help_requests r WHERE r.category_id = c.id) AS requests_count
             FROM categories c
             ORDER BY c.title ASC"
        );
        Router::json([
            'success' => true,
            'count' => count($list),
            'data' => $list
        ]);
    }

    public function createCategory(): void
    {
        $admin = AuthService::requireAuth(['admin']);
        $input = Router::getJsonInput();
        $code = trim((string)($input['code'] ?? ''));
        $title = trim((string)($input['title'] ?? ''));
        $icon = trim((string)($input['icon'] ?? 'help-circle'));
        $description = trim((string)($input['description'] ?? ''));

        if ($code === '' || $title === '') {
            Router::json(['error' => 'Укажите code и title категории'], 400);
        }
        if (!preg_match('/^[a-z0-9_-]{1,50}$/i', $code)) {
            Router::json(['error' => 'Код категории: только латиница, цифры, _ и - (до 50 символов)'], 400);
        }
        if (mb_strlen($title) > 150 || mb_strlen($icon) > 50 || mb_strlen($description) > 2000) {
            Router::json(['error' => 'Слишком длинное название, иконка или описание категории'], 400);
        }
        if (Category::where('code', $code)) {
            Router::json(['error' => 'Категория с таким кодом уже существует'], 409);
        }

        $id = Category::create([
            'code' => $code,
            'title' => $title,
            'icon' => $icon,
            'description' => $description
        ]);
        Logger::info("Category '{$code}' created by Admin #{$admin['user_id']}");
        Router::json(['success' => true, 'category_id' => $id], 201);
    }

    public function updateCategory(string $id): void
    {
        AuthService::requireAuth(['admin']);
        $catId = (int)$id;
        $cat = Category::find($catId);
        if (!$cat) {
            Router::json(['error' => 'Категория не найдена'], 404);
        }
        $input = Router::getJsonInput();
        $data = [];
        foreach (['code', 'title', 'icon', 'description'] as $f) {
            if (isset($input[$f])) {
                $data[$f] = trim((string)$input[$f]);
            }
        }
        if (empty($data)) {
            Router::json(['error' => 'Нет данных для обновления'], 400);
        }
        if (isset($data['code']) && !preg_match('/^[a-z0-9_-]{1,50}$/i', $data['code'])) {
            Router::json(['error' => 'Код категории: только латиница, цифры, _ и - (до 50 символов)'], 400);
        }
        if (isset($data['code'])) {
            $duplicate = Category::where('code', $data['code']);
            if ($duplicate && (int)$duplicate[0]['id'] !== $catId) {
                Router::json(['error' => 'Категория с таким кодом уже существует'], 409);
            }
        }
        if (isset($data['title']) && ($data['title'] === '' || mb_strlen($data['title']) > 150)) {
            Router::json(['error' => 'Название категории обязательно и не должно превышать 150 символов'], 400);
        }
        if (isset($data['icon']) && mb_strlen($data['icon']) > 50) {
            Router::json(['error' => 'Иконка категории слишком длинная'], 400);
        }
        if (isset($data['description']) && mb_strlen($data['description']) > 2000) {
            Router::json(['error' => 'Описание категории слишком длинное'], 400);
        }
        Category::update($catId, $data);
        Router::json(['success' => true, 'message' => 'Категория обновлена']);
    }

    public function deleteCategory(string $id): void
    {
        AuthService::requireAuth(['admin']);
        $catId = (int)$id;
        $cat = Category::find($catId);
        if (!$cat) {
            Router::json(['error' => 'Категория не найдена'], 404);
        }
        // Prevent deleting categories in use (efficient single-row check)
        $inUse = HelpRequest::query("SELECT 1 FROM help_requests WHERE category_id = :cat_id LIMIT 1", ['cat_id' => $catId]);
        if (!empty($inUse)) {
            Router::json(['error' => 'Нельзя удалить категорию, используемую в заявках'], 409);
        }
        Category::delete($catId);
        Router::json(['success' => true, 'message' => 'Категория удалена']);
    }

    // --- Rehabilitation for low-rated volunteers ---
    public function rehabilitateVolunteer(string $id): void
    {
        $admin = AuthService::requireAuth(['admin', 'coordinator']);
        $uid = (int)$id;
        $vp = $this->requireVolunteerScope($uid, $this->scopeRegion());
        $input = Router::getJsonInput();
        $threshold = 3.5;
        $currentRating = (float)($vp['rating'] ?? 5.0);
        $needsRehab = $currentRating < $threshold;

        // Resolve the requested materials (or a sensible default set) and persist
        // them, so the assignment survives the request and is visible to the
        // volunteer on their own dashboard.
        $materials = EducationalMaterial::all();
        $materialIds = [];
        foreach ($materials as $material) {
            $materialIds[(int)$material['id']] = true;
        }

        $requestedIds = [];
        if (isset($input['material_ids']) && is_array($input['material_ids'])) {
            foreach ($input['material_ids'] as $materialId) {
                $requestedIds[] = (int)$materialId;
            }
        }
        if ($requestedIds === []) {
            $requestedIds = array_slice(array_keys($materialIds), 0, 5);
        }

        $validIds = [];
        foreach (array_unique($requestedIds) as $materialId) {
            if (isset($materialIds[$materialId])) {
                $validIds[] = $materialId;
            }
        }
        if ($validIds === []) {
            $validIds = array_slice(array_keys($materialIds), 0, 5);
        }

        // Reset rating to baseline and mark as pending re-verification if low.
        if ($needsRehab) {
            VolunteerProfile::update($uid, [
                'rating' => 4.0,
                'verification_status' => 'REHABILITATION',
                'is_verified' => 0
            ]);
            VolunteerTrainingAssignment::assign($uid, $validIds, (int)$admin['user_id']);
        } else {
            VolunteerProfile::update($uid, [
                'verification_status' => 'ACTIVE'
            ]);
        }

        $trainingMaterials = $needsRehab
            ? VolunteerTrainingAssignment::getForVolunteer($uid)
            : [];

        $assignedCount = count($trainingMaterials);
        Logger::info("Volunteer #{$uid} rehabilitation initiated by Admin #{$admin['user_id']}. Rating was {$currentRating}. Materials assigned: {$assignedCount}");
        Router::json([
            'success' => true,
            'volunteer_id' => $uid,
            'previous_rating' => $currentRating,
            'needs_rehabilitation' => $needsRehab,
            'new_status' => $needsRehab ? 'REHABILITATION' : 'ACTIVE',
            'training_materials' => $trainingMaterials,
            'assigned_count' => $assignedCount,
            'message' => $needsRehab
                ? 'Волонтёр направлен на переобучение (реабилитация). Назначены обучающие материалы.'
                : 'Рейтинг в норме. Волонтёр остаётся активным.'
        ]);
    }

    public function unrestrictVolunteer(string $id): void
    {
        $admin = AuthService::requireAuth(['admin', 'coordinator']);
        $uid = (int)$id;
        $this->requireVolunteerScope($uid, $this->scopeRegion());

        VolunteerProfile::unrestrict($uid);
        Logger::info("Volunteer #{$uid} restrictions lifted by Admin/Coordinator #{$admin['user_id']}");

        Router::json([
            'success' => true,
            'volunteer_id' => $uid,
            'message' => 'Ограничения на новые задания сняты. Волонтёр снова может брать заявки.'
        ]);
    }

    public function volunteerTraining(string $id): void
    {
        AuthService::requireAuth(['admin', 'coordinator']);
        $uid = (int)$id;
        $this->requireVolunteerScope($uid, $this->scopeRegion());

        $materials = VolunteerTrainingAssignment::getForVolunteer($uid);
        Router::json([
            'success' => true,
            'volunteer_id' => $uid,
            'count' => count($materials),
            'data' => $materials
        ]);
    }

    public function verifyVolunteer(string $id): void
    {
        $admin = AuthService::requireAuth(['admin', 'coordinator']);
        $uid = (int)$id;
        $vp = $this->requireVolunteerScope($uid, $this->scopeRegion());

        $adult = VolunteerProfile::isAdult($vp['birth_date'] ?? null);
        if ($adult !== true) {
            Logger::security("Volunteer #{$uid} verification blocked: age check failed");
            Router::json([
                'error' => $adult === null
                    ? 'Укажите дату рождения волонтёра перед верификацией.'
                    : 'Нельзя верифицировать волонтёра младше 18 лет.',
                'code' => $adult === null ? 'BIRTH_DATE_REQUIRED' : 'AGE_RESTRICTED'
            ], 403);
        }

        VolunteerProfile::update($uid, [
            'is_verified' => 1,
            'verification_status' => 'VERIFIED'
        ]);
        Logger::info("Volunteer #{$uid} verified by Admin #{$admin['user_id']}");

        Router::json([
            'success' => true,
            'message' => 'Волонтёр успешно верифицирован и допущен к заявкам района.',
            'volunteer_id' => $uid,
            'verification_status' => 'VERIFIED'
        ]);
    }

    public function rejectVolunteer(string $id): void
    {
        $admin = AuthService::requireAuth(['admin', 'coordinator']);
        $uid = (int)$id;
        $vp = $this->requireVolunteerScope($uid, $this->scopeRegion());

        $input = Router::getJsonInput();
        $reason = (string)($input['reason'] ?? 'Отклонено координатором по результатам проверки документов');

        VolunteerProfile::update($uid, [
            'is_verified' => -1,
            'verification_status' => 'REJECTED',
            'badge_token' => null,
            'badge_expires_at' => null
        ]);
        Logger::info("Volunteer #{$uid} rejected/revoked by Admin #{$admin['user_id']}");

        Router::json([
            'success' => true,
            'message' => 'Статус волонтёра изменён на «Отклонён». Доступ к заявкам заблокирован.',
            'volunteer_id' => $uid,
            'verification_status' => 'REJECTED',
            'reason' => $reason
        ]);
    }

    public function allRequests(): void
    {
        AuthService::requireAuth(['admin', 'coordinator']);
        $status = $_GET['status'] ?? null;
        $requests = HelpRequest::getAllWithDetails($status);

        // A coordinator is always forced to their own region; an administrator
        // may narrow the list through ?region=... or see all regions.
        $region = $this->scopeRegion();
        if ($region === null) {
            $requestedRegion = isset($_GET['region']) ? strtoupper(trim((string)$_GET['region'])) : '';
            $region = RegionService::exists($requestedRegion) ? $requestedRegion : null;
        }
        $requests = $this->filterByRegion($requests, $region);

        foreach ($requests as &$req) {
            $req['region_name'] = RegionService::name($req['region_code'] ?? null);
        }
        unset($req);

        Router::json([
            'success' => true,
            'region' => $region,
            'region_name' => $region !== null ? RegionService::name($region) : null,
            'count' => count($requests),
            'data' => $requests
        ]);
    }

    public function requestCandidates(string $id): void
    {
        AuthService::requireAuth(['admin', 'coordinator']);
        $reqId = (int)$id;
        $req = HelpRequest::find($reqId);
        if (!$req) {
            Router::json(['error' => 'Заявка не найдена'], 404);
        }
        $this->requireRequestScope($req, $this->scopeRegion());

        $rows = RequestCandidate::getForRequest($reqId);
        Router::json([
            'success' => true,
            'request_id' => $reqId,
            'count' => count($rows),
            'data' => $rows,
        ]);
    }

    public function updateRequestStatus(string $id): void
    {
        $admin = AuthService::requireAuth(['admin', 'coordinator']);
        $reqId = (int)$id;
        $req = HelpRequest::find($reqId);
        if (!$req) {
            Router::json(['error' => 'Заявка не найдена'], 404);
        }
        $this->requireRequestScope($req, $this->scopeRegion());

        $input = Router::getJsonInput();
        $status = $input['status'] ?? '';
        $allowed = ['open', 'in_progress', 'completed', 'cancelled'];
        if (!in_array($status, $allowed, true)) {
            Router::json(['error' => 'Недопустимый статус заявки'], 400);
        }

        if ($status === 'completed' && empty($input['force'])) {
            Router::json([
                'error' => 'Завершение вручную обходит проверку секретного слова и GPS. Подтвердите override полем force: true.'
            ], 403);
        }

        HelpRequest::updateStatus($reqId, $status);
        if ($status === 'completed') {
            Logger::warning("Request #{$reqId} manually completed by Admin #{$admin['user_id']} without proof-of-presence");
        } else {
            Logger::info("Request #{$reqId} status changed to {$status} by Admin #{$admin['user_id']}");
        }

        Router::json([
            'success' => true,
            'message' => "Статус заявки #{$reqId} успешно обновлён на «{$status}»"
        ]);
    }

    public function createAlert(): void
    {
        $admin = AuthService::requireAuth(['admin', 'coordinator']);
        $input = Router::getJsonInput();
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        $description = is_string($input['description'] ?? null) ? trim($input['description']) : '';
        $severity = is_string($input['severity'] ?? null) ? (string)$input['severity'] : 'warning';
        $region = $this->scopeRegion();
        if ($region === null) {
            $requestedRegion = isset($input['region_code']) ? strtoupper(trim((string)$input['region_code'])) : '';
            $region = RegionService::exists($requestedRegion) ? $requestedRegion : null;
        }

        if (!$title || !$description) {
            Router::json(['error' => 'Заполните заголовок и текст предупреждения'], 400);
        }
        if (mb_strlen($title) > 255 || mb_strlen($description) > 5000) {
            Router::json(['error' => 'Заголовок или текст предупреждения слишком длинные'], 400);
        }
        if (!in_array($severity, ['info', 'warning', 'danger'], true)) {
            $severity = 'warning';
        }

        $id = FraudAlert::create([
            'title' => $title,
            'description' => $description,
            'severity' => $severity,
            'region_code' => $region,
            'is_active' => 1
        ]);

        Logger::info("New security alert published: '{$title}' by Admin #{$admin['user_id']}");

        Router::json([
            'success' => true,
            'message' => 'Предупреждение опубликовано на главных экранах подопечных',
            'alert_id' => $id
        ], 201);
    }

    public function deleteAlert(string $id): void
    {
        $admin = AuthService::requireAuth(['admin', 'coordinator']);
        $alertId = (int)$id;
        $alert = FraudAlert::find($alertId);
        if (!$alert) {
            Router::json(['error' => 'Оповещение не найдено'], 404);
        }
        $region = $this->scopeRegion();
        if ($region !== null) {
            $alertRegion = $alert['region_code'] ?? null;
            if ($alertRegion === null || $alertRegion === '' || RegionService::normalize($alertRegion) !== $region) {
                Router::json(['error' => 'Оповещение относится к другому региону или является общим'], 403);
            }
        }

        FraudAlert::deactivate($alertId);
        Logger::info("Security alert #{$alertId} deactivated by Admin #{$admin['user_id']}");

        Router::json([
            'success' => true,
            'message' => 'Предупреждение деактивировано и скрыто с экранов граждан'
        ]);
    }

    public function leaderboard(): void
    {
        $region = $this->scopeRegion();
        $sql = "SELECT vp.user_id, vp.points, vp.rating, vp.completed_tasks_count, u.name
                FROM volunteer_profiles vp
                JOIN users u ON u.id = vp.user_id
                WHERE vp.is_verified = 1";
        $params = [];
        if ($region !== null) {
            $sql .= " AND vp.region_code = :region";
            $params['region'] = $region;
        }
        $sql .= " ORDER BY vp.points DESC LIMIT 10";
        $top = VolunteerProfile::query($sql, $params);

        Router::json([
            'success' => true,
            'data' => $top
        ]);
    }

    /**
     * Active security & SOS alerts for coordinator
     * Route: GET /api/coordinator/alerts
     */
    public function alerts(): void
    {
        AuthService::requireAuth(['admin', 'coordinator']);
        $region = $this->scopeRegion();
        $fraudAlerts = FraudAlert::getActiveAlerts($region);
        $sosAlerts = SosAlert::getActiveAlerts($region);

        Router::json([
            'success' => true,
            'region' => $region,
            'count' => count($fraudAlerts) + count($sosAlerts),
            'fraud_alerts' => $fraudAlerts,
            'sos_alerts' => $sosAlerts,
            'data' => array_merge($sosAlerts, $fraudAlerts)
        ]);
    }

    /**
     * Watchdog overdue tasks feed
     * Routes: GET /api/coordinator/watchdog, GET /api/coordinator/tasks/overdue, GET /api/requests/overdue
     */
    public function watchdog(): void
    {
        AuthService::requireAuth(['admin', 'coordinator']);
        $region = $this->scopeRegion();
        TaskWatchdogService::checkOverdueTasks();
        $overdue = $this->filterByRegion(TaskWatchdogService::getOverdueTasks(), $region);

        Router::json([
            'success' => true,
            'region' => $region,
            'count' => count($overdue),
            'data' => $overdue,
            'overdue_tasks' => $overdue
        ]);
    }

    /**
     * Manually trigger watchdog scan
     * Route: POST /api/tasks/watchdog/run
     */
    public function runWatchdog(): void
    {
        AuthService::requireAuth(['admin', 'coordinator']);
        $region = $this->scopeRegion();
        $result = TaskWatchdogService::checkOverdueTasks();
        if ($region !== null) {
            $result['overdue_tasks'] = $this->filterByRegion($result['overdue_tasks'] ?? [], $region);
        }
        Router::json($result);
    }

    /**
     * Manually assign a verified volunteer to an OPEN request. This is an
     * assignment, not a reassignment: requests already in progress must use
     * the reassign endpoint first.
     * Route: POST /api/coordinator/requests/{id}/assign
     */
    public function assignVolunteer(string $id): void
    {
        $admin = AuthService::requireAuth(['admin', 'coordinator']);
        $requestId = (int)$id;
        $request = HelpRequest::find($requestId);
        if (!$request) {
            Router::json(['error' => 'Заявка не найдена'], 404);
        }
        $this->requireRequestScope($request, $this->scopeRegion());

        $input = Router::getJsonInput();
        $volunteerId = (int)($input['volunteer_id'] ?? 0);
        if ($volunteerId <= 0) {
            Router::json(['error' => 'Укажите volunteer_id'], 400);
        }

        $volunteer = VolunteerProfile::find($volunteerId);
        if (!$volunteer) {
            Router::json(['error' => 'Волонтёр не найден'], 404);
        }
        $this->requireVolunteerScope($volunteerId, $this->scopeRegion());

        if ((int)($volunteer['is_verified'] ?? 0) !== 1) {
            Router::json(['error' => 'Назначать можно только верифицированного волонтёра'], 400);
        }
        $adult = VolunteerProfile::isAdult($volunteer['birth_date'] ?? null);
        if ($adult !== true) {
            Router::json(['error' => 'Волонтёр не прошёл проверку возраста'], 400);
        }
        if ((int)($volunteer['is_restricted'] ?? 0) === 1 || (float)($volunteer['rating'] ?? 5.0) < 3.0) {
            Router::json(['error' => 'У волонтёра действует ограничение по рейтингу'], 400);
        }
        if (($request['status'] ?? '') !== 'open') {
            Router::json([
                'error' => 'Назначить волонтёра можно только на открытую заявку. Для заявки в работе используйте переназначение.'
            ], 400);
        }

        $result = VolunteerAssignmentService::manualAssign($requestId, $volunteerId, (int)$admin['user_id']);
        if (($result['success'] ?? false) !== true) {
            Router::json(['error' => $result['error'] ?? 'Не удалось назначить волонтёра'], 400);
        }

        Router::json($result);
    }

    /**
     * Reassign overdue/stalled request back to neighborhood feed
     * Route: POST /api/coordinator/requests/{id}/reassign
     */
    public function reassignRequest(string $id): void
    {
        $admin = AuthService::requireAuth(['admin', 'coordinator']);
        $reqId = (int)$id;
        $req = HelpRequest::find($reqId);

        if (!$req) {
            Router::json(['error' => 'Заявка не найдена'], 404);
        }
        $this->requireRequestScope($req, $this->scopeRegion());

        $res = TaskWatchdogService::reassignTask($reqId, (int)$admin['user_id']);
        Router::json($res);
    }

    /**
     * List elderly people with their residence addresses for the admin panel.
     * Route: GET /api/admin/elderly
     */
    public function elderlyProfiles(): void
    {
        AuthService::requireAuth(['admin']);
        $rows = User::query("
            SELECT u.id, u.name, u.phone, u.region_code AS user_region_code,
                   ep.address, ep.latitude, ep.longitude, ep.region_code,
                   (SELECT COUNT(*) FROM help_requests hr
                     WHERE hr.elderly_id = u.id
                       AND hr.status IN ('open', 'in_progress')) AS active_requests_count
            FROM users u
            JOIN roles r ON r.id = u.role_id
            JOIN elderly_profiles ep ON ep.user_id = u.id
            WHERE r.code = 'elderly'
            ORDER BY u.name ASC, u.id ASC
        ");
        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['latitude'] = $row['latitude'] !== null ? (float)$row['latitude'] : null;
            $row['longitude'] = $row['longitude'] !== null ? (float)$row['longitude'] : null;
            $row['active_requests_count'] = (int)($row['active_requests_count'] ?? 0);
            $row['region_code'] = RegionService::normalize(
                $row['region_code'] ?? $row['user_region_code'] ?? null,
                $row['latitude'],
                $row['longitude']
            );
            $row['region_name'] = RegionService::name($row['region_code']);
            unset($row['user_region_code']);
        }
        unset($row);

        Router::json([
            'success' => true,
            'count' => count($rows),
            'data' => $rows,
        ]);
    }

    /**
     * Update an elderly person's residence address (and optionally the address
     * of their active requests) from the admin panel.
     * Route: PUT /api/admin/elderly/{id}/address
     */
    public function updateElderlyAddress(string $id): void
    {
        $admin = AuthService::requireAuth(['admin']);
        $uid = (int)$id;
        $user = User::getWithProfile($uid);
        if (!$user || ($user['role_code'] ?? '') !== 'elderly' || empty($user['profile'])) {
            Router::json(['error' => 'Подопечный не найден'], 404);
        }

        $input = Router::getJsonInput();
        $address = is_string($input['address'] ?? null) ? trim($input['address']) : '';
        if ($address === '') {
            Router::json(['error' => 'Укажите новый адрес проживания'], 400);
        }
        $address = mb_substr($address, 0, 500, 'UTF-8');

        $existing = $user['profile'];
        $geo = AddressGeocodingService::resolve($address);
        if ($geo !== null) {
            $regionCode = $geo['region_code'];
            $lat = $geo['latitude'];
            $lon = $geo['longitude'];
        } else {
            $regionInput = strtoupper(trim((string)($input['region_code'] ?? '')));
            $regionCode = RegionService::exists($regionInput)
                ? $regionInput
                : RegionService::normalize($existing['region_code'] ?? null);
            $latInput = $input['latitude'] ?? null;
            $lonInput = $input['longitude'] ?? null;
            if (is_numeric($latInput) && is_numeric($lonInput)
                && (float)$latInput >= -90 && (float)$latInput <= 90
                && (float)$lonInput >= -180 && (float)$lonInput <= 180
            ) {
                $lat = (float)$latInput;
                $lon = (float)$lonInput;
            } else {
                $center = RegionService::center($regionCode);
                $lat = isset($existing['latitude']) && is_numeric($existing['latitude'])
                    ? (float)$existing['latitude']
                    : $center['lat'];
                $lon = isset($existing['longitude']) && is_numeric($existing['longitude'])
                    ? (float)$existing['longitude']
                    : $center['lon'];
            }
        }

        $syncRequests = true;
        if (array_key_exists('sync_requests', $input)) {
            $syncRequests = filter_var($input['sync_requests'], FILTER_VALIDATE_BOOLEAN);
        }

        $db = Database::getConnection();
        $updatedRequestIds = [];
        $recalcRequestIds = [];
        try {
            $db->beginTransaction();
            ElderlyProfile::update($uid, [
                'address' => $address,
                'region_code' => $regionCode,
                'latitude' => $lat,
                'longitude' => $lon,
            ]);

            $updatedRequests = 0;
            if ($syncRequests) {
                $stmt = $db->prepare("
                    SELECT id, status FROM help_requests
                    WHERE elderly_id = :uid AND status IN ('open', 'in_progress')
                ");
                $stmt->execute(['uid' => $uid]);
                $activeRequests = $stmt->fetchAll();
                $upd = $db->prepare("
                    UPDATE help_requests
                    SET address = :address, region_code = :region,
                        latitude = :lat, longitude = :lon
                    WHERE id = :id
                ");
                foreach ($activeRequests as $req) {
                    $reqId = (int)$req['id'];
                    $upd->execute([
                        'address' => $address,
                        'region' => $regionCode,
                        'lat' => $lat,
                        'lon' => $lon,
                        'id' => $reqId,
                    ]);
                    $updatedRequestIds[] = $reqId;
                    if (($req['status'] ?? '') === 'open') {
                        $recalcRequestIds[] = $reqId;
                    }
                    $updatedRequests++;
                }
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            Logger::error('Failed to update elderly address', [
                'user_id' => $uid,
                'error' => $e->getMessage(),
            ]);
            Router::json(['error' => 'Не удалось сохранить адрес'], 500);
        }

        // Rebuild candidate snapshots for open requests after the address move.
        if ($recalcRequestIds) {
            try {
                $verifiedVolunteers = VolunteerProfile::getVerified();
                foreach ($recalcRequestIds as $reqId) {
                    $matched = GeoMatchingService::rankVolunteers(
                        ['latitude' => $lat, 'longitude' => $lon],
                        $verifiedVolunteers,
                        5.0
                    );
                    RequestCandidate::replaceForRequest($reqId, array_slice($matched, 0, 20));
                }
            } catch (\Throwable $e) {
                Logger::warning('Failed to recalculate candidates after address change', [
                    'request_ids' => $recalcRequestIds,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Logger::info("Elderly #{$uid} address changed by Admin #{$admin['user_id']}", [
            'old_address' => (string)($existing['address'] ?? ''),
            'new_address' => $address,
            'region' => $regionCode,
            'updated_requests' => count($updatedRequestIds),
        ]);

        Router::json([
            'success' => true,
            'message' => count($updatedRequestIds) > 0
                ? "Адрес сохранён. Обновлено активных заявок: " . count($updatedRequestIds) . '.'
                : 'Адрес сохранён.',
            'data' => [
                'id' => $uid,
                'address' => $address,
                'region_code' => $regionCode,
                'region_name' => RegionService::name($regionCode),
                'latitude' => $lat,
                'longitude' => $lon,
                'updated_requests' => count($updatedRequestIds),
            ],
        ]);
    }
}
