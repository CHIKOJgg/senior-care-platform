<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Router;
use App\Core\Logger;
use App\Core\RateLimiter;
use App\Services\AuthService;
use App\Models\HelpRequest;
use App\Models\VolunteerProfile;
use App\Models\ElderlyProfile;
use App\Models\RequestCandidate;
use App\Services\GeoMatchingService;
use App\Services\SecurityService;
use App\Services\DataMaskingService;
use App\Services\AddressGeocodingService;
use App\Services\RegionService;
use App\Services\VolunteerAssignmentService;

class HelpRequestController
{
    public function index(): void
    {
        $requests = HelpRequest::getActiveRequests();
        $volLat = isset($_GET['lat']) ? (float)$_GET['lat'] : null;
        $volLon = isset($_GET['lon']) ? (float)$_GET['lon'] : null;

        // Country-wide feed: optional region filter (?region=BREST).
        $regionFilter = isset($_GET['region']) ? strtoupper(trim((string)$_GET['region'])) : '';
        if ($regionFilter !== '' && RegionService::exists($regionFilter)) {
            $requests = array_values(array_filter(
                $requests,
                fn($req) => RegionService::normalize($req['region_code'] ?? null) === $regionFilter
            ));
        }
        foreach ($requests as &$req) {
            $req['region_name'] = RegionService::name($req['region_code'] ?? null);
        }
        unset($req);

        if ($volLat !== null && $volLon !== null) {
            foreach ($requests as &$req) {
                $dist = GeoMatchingService::calculateDistance(
                    $volLat, $volLon,
                    (float)$req['latitude'], (float)$req['longitude']
                );
                $req['distance_km'] = $dist;
                $req['distance_meters'] = (int)($dist * 1000);
            }
            usort($requests, fn($a, $b) => $a['distance_km'] <=> $b['distance_km']);
        }

        // Law 99-Z Privacy Enforcement:
        // Mask elderly phone and apartment in open feed unless explicitly authenticated coordinator/admin
        $currentUser = AuthService::getCurrentUser();
        $hasExplicitAuth = !empty($_SERVER['HTTP_AUTHORIZATION']) || 
                           !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) ||
                           !empty($_SERVER['HTTP_X_AUTH_TOKEN']) || 
                           !empty($_COOKIE['auth_token']) || 
                           !empty($_SERVER['HTTP_X_DEMO_USER']);
        $effectiveUser = $hasExplicitAuth ? $currentUser : null;

        foreach ($requests as &$req) {
            $req = DataMaskingService::maskRequest($req, $effectiveUser);
        }
        unset($req);

        Router::json([
            'success' => true,
            'count' => count($requests),
            'data' => $requests
        ]);
    }

    public function myRequests(): void
    {
        $currentUser = AuthService::getCurrentUser();
        $elderlyId = null;
        if ($currentUser && $currentUser['role_code'] === 'elderly') {
            $elderlyId = (int)$currentUser['user_id'];
        } elseif (AuthService::isDemoAuthAllowed() && isset($_GET['elderly_id'])) {
            $elderlyId = (int)$_GET['elderly_id'];
        }
        if ($elderlyId === null) {
            AuthService::requireAuth(['elderly']);
            return;
        }

        $requests = HelpRequest::getByElderly($elderlyId);

        Router::json([
            'success' => true,
            'count' => count($requests),
            'data' => $requests
        ]);
    }

    public function volunteerTasks(): void
    {
        $currentUser = AuthService::getCurrentUser();
        $volunteerId = null;
        if ($currentUser && $currentUser['role_code'] === 'volunteer') {
            $volunteerId = (int)$currentUser['user_id'];
        } elseif (AuthService::isDemoAuthAllowed() && isset($_GET['volunteer_id'])) {
            $volunteerId = (int)$_GET['volunteer_id'];
        }
        if ($volunteerId === null) {
            AuthService::requireAuth(['volunteer']);
            return;
        }

        $status = $_GET['status'] ?? 'in_progress';
        $requests = HelpRequest::getByVolunteer($volunteerId, $status);

        // The volunteer must obtain the word from the senior at the visit;
        // exposing it through the task list would defeat proof-of-presence.
        foreach ($requests as &$request) {
            unset($request['secret_code']);
        }
        unset($request);

        Router::json([
            'success' => true,
            'count' => count($requests),
            'data' => $requests
        ]);
    }

    public function show(string $id): void
    {
        $req = HelpRequest::getWithDetails((int)$id);
        if (!$req) {
            Router::json(['error' => 'Заявка не найдена'], 404);
        }

        $currentUser = AuthService::getCurrentUser();
        $hasExplicitAuth = !empty($_SERVER['HTTP_AUTHORIZATION']) || 
                           !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) ||
                           !empty($_SERVER['HTTP_X_AUTH_TOKEN']) || 
                           !empty($_COOKIE['auth_token']) || 
                           !empty($_SERVER['HTTP_X_DEMO_USER']);
        $effectiveUser = $hasExplicitAuth ? $currentUser : null;

        $req = DataMaskingService::maskRequest($req, $effectiveUser);

        Router::json(['success' => true, 'data' => $req]);
    }

    public function store(): void
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        if (!RateLimiter::check("create_request:{$ip}", 60, 60)) {
            Router::json(['error' => 'Слишком много запросов на создание заявок. Пожалуйста, подождите минуту.'], 429);
        }

        $input = Router::getJsonInput();
        $currentUser = AuthService::getCurrentUser();
        $elderlyId = null;
        if ($currentUser && $currentUser['role_code'] === 'elderly') {
            $elderlyId = (int)$currentUser['user_id'];
        } elseif (AuthService::isDemoAuthAllowed()) {
            $elderlyId = (int)($input['elderly_id'] ?? 1);
        }
        if ($elderlyId === null) {
            AuthService::requireAuth(['elderly']);
            return;
        }

        $categoryId = (int)($input['category_id'] ?? 1);
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        $description = is_string($input['description'] ?? null) ? trim($input['description']) : '';
        $address = is_string($input['address'] ?? null) ? trim($input['address']) : '';
        $purchaseList = is_string($input['purchase_list'] ?? null) ? trim((string)$input['purchase_list']) : '';
        $purchaseBudget = null;
        $purchaseBudgetRaw = $input['purchase_budget'] ?? null;
        if ($purchaseBudgetRaw !== null && $purchaseBudgetRaw !== '') {
            if (!is_numeric($purchaseBudgetRaw)) {
                Router::json(['error' => 'Сумма на покупки должна быть числом'], 400);
            }
            $purchaseBudget = round((float)$purchaseBudgetRaw, 2);
            if ($purchaseBudget < 0 || $purchaseBudget > 10000) {
                Router::json(['error' => 'Сумма на покупки должна быть от 0 до 10000 BYN'], 400);
            }
        }
        $receiptRequired = !empty($input['receipt_required']) ? 1 : 0;
        if ($purchaseList !== '' || ($purchaseBudget !== null && $purchaseBudget > 0)) {
            // Purchases need a receipt by default; this is a policy guard, not
            // a payment integration.
            $receiptRequired = 1;
        }
        $purchaseList = mb_substr($purchaseList, 0, 2000, 'UTF-8');

        if (!\App\Models\Category::find($categoryId)) {
            Router::json(['error' => 'Выбранная категория помощи не найдена'], 400);
        }

        $latProvided = array_key_exists('latitude', $input) && $input['latitude'] !== null && $input['latitude'] !== '';
        $lonProvided = array_key_exists('longitude', $input) && $input['longitude'] !== null && $input['longitude'] !== '';
        if ($latProvided !== $lonProvided) {
            Router::json(['error' => 'Укажите обе GPS-координаты (latitude и longitude) или ни одной'], 400);
        }

        $hasCoords = $latProvided && $lonProvided;
        $latInput = $hasCoords ? (float)$input['latitude'] : null;
        $lonInput = $hasCoords ? (float)$input['longitude'] : null;

        if ($hasCoords && (!is_numeric($input['latitude']) || !is_numeric($input['longitude']))) {
            Router::json(['error' => 'GPS-координаты (latitude/longitude) должны быть числами'], 400);
        }
        if ($hasCoords && ($latInput < -90 || $latInput > 90 || $lonInput < -180 || $lonInput > 180)) {
            Router::json(['error' => 'GPS-координаты вне допустимого диапазона (latitude: -90..90, longitude: -180..180)'], 400);
        }

        // The address entered in the request form is authoritative for
        // volunteer matching. Never let the elderly profile's stored address
        // or the browser's current geolocation override a different address
        // typed by the user.
        $addressGeo = AddressGeocodingService::resolve($address);
        if ($addressGeo !== null) {
            $regionCode = $addressGeo['region_code'];
            $lat = $addressGeo['latitude'];
            $lon = $addressGeo['longitude'];
            // Keep precise API-supplied coordinates only when they belong to
            // the same settlement and are within 1 km of the resolved address.
            if ($hasCoords
                && RegionService::nearest($latInput, $lonInput) === $regionCode
                && GeoMatchingService::calculateDistanceMeters(
                    $latInput,
                    $lonInput,
                    $addressGeo['latitude'],
                    $addressGeo['longitude']
                ) <= 1000.0
            ) {
                $lat = $latInput;
                $lon = $lonInput;
            }
        } else {
            $regionCode = RegionService::normalize(
                isset($input['region_code']) ? (string)$input['region_code'] : null,
                $latInput,
                $lonInput
            );
            $regionCenter = RegionService::center($regionCode);
            $lat = $latInput ?? $regionCenter['lat'];
            $lon = $lonInput ?? $regionCenter['lon'];
        }
        if ($address === '') {
            $address = 'Республика Беларусь, ' . RegionService::name($regionCode);
        }
        $address = mb_substr($address, 0, 500, 'UTF-8');

        if (!$title && !$description) {
            Router::json(['error' => 'Укажите или надиктуйте, какая помощь требуется'], 400);
        }

        if (!$title) {
            $title = mb_substr($description, 0, 60);
        }

        // MySQL columns are VARCHAR(255); never let an over-long dictated title become a 500.
        if (mb_strlen($title, 'UTF-8') > 255) {
            $title = mb_substr($title, 0, 255, 'UTF-8');
        }
        if (mb_strlen($description, 'UTF-8') > 5000) {
            $description = mb_substr($description, 0, 5000, 'UTF-8');
        }

        // Generate friendly secret safety code
        $secretCode = SecurityService::generateSecretCode();

        $requestId = HelpRequest::create([
            'elderly_id' => $elderlyId,
            'category_id' => $categoryId,
            'title' => $title,
            'description' => $description,
            'purchase_list' => $purchaseList !== '' ? $purchaseList : null,
            'purchase_budget' => $purchaseBudget,
            'receipt_required' => $receiptRequired,
            'latitude' => $lat,
            'longitude' => $lon,
            'region_code' => $regionCode,
            'address' => $address,
            'secret_code' => $secretCode,
            'status' => 'open'
        ]);

        Logger::info("New help request #{$requestId} created by elderly user #{$elderlyId}");

        // Find matching nearby volunteers and store an auditable snapshot. A
        // candidate-persistence failure must not prevent the senior from
        // creating a request.
        $verifiedVolunteers = VolunteerProfile::getVerified();
        $reqData = ['latitude' => $lat, 'longitude' => $lon];
        $matchedVolunteers = GeoMatchingService::rankVolunteers($reqData, $verifiedVolunteers, 5.0);
        $candidatesSaved = 0;
        try {
            $candidatesSaved = RequestCandidate::replaceForRequest(
                (int)$requestId,
                array_slice($matchedVolunteers, 0, 20)
            );
        } catch (\Throwable $e) {
            Logger::warning('Failed to persist request candidates', [
                'request_id' => $requestId,
                'error' => $e->getMessage(),
            ]);
        }

        $autoAssignment = null;
        if (VolunteerAssignmentService::isEnabled()) {
            $autoAssignment = VolunteerAssignmentService::autoAssign((int)$requestId);
        }

        $message = $autoAssignment
            ? 'Заявка создана. Назначен волонтёр: ' . ($autoAssignment['volunteer_name'] ?: ('#' . $autoAssignment['volunteer_id'])) . '. Ожидается подтверждение.'
            : 'Заявка создана и добавлена в ленту волонтёров.';

        Router::json([
            'success' => true,
            'message' => $message,
            'request_id' => $requestId,
            'secret_code' => $secretCode,
            'nearby_volunteers_found' => count($matchedVolunteers),
            'candidates_saved' => $candidatesSaved,
            'auto_assigned' => $autoAssignment !== null,
            'assigned_volunteer' => $autoAssignment ? [
                'volunteer_id' => $autoAssignment['volunteer_id'],
                'name' => $autoAssignment['volunteer_name'],
                'assignment_expires_at' => $autoAssignment['assignment_expires_at'],
            ] : null,
        ], 201);
    }

    public function accept(string $id): void
    {
        $input = Router::getJsonInput();
        $currentUser = AuthService::getCurrentUser();
        $volunteerId = null;
        if ($currentUser && $currentUser['role_code'] === 'volunteer') {
            $volunteerId = (int)$currentUser['user_id'];
        } elseif (AuthService::isDemoAuthAllowed()) {
            $volunteerId = (int)($input['volunteer_id'] ?? 2);
        }
        if ($volunteerId === null) {
            AuthService::requireAuth(['volunteer']);
            return;
        }

        $req = HelpRequest::find((int)$id);
        if (!$req) {
            Router::json(['error' => 'Заявка не найдена'], 404);
        }

        // Verification check: only verified, adult, non-restricted volunteers
        $volunteer = VolunteerProfile::find($volunteerId);
        if (!$volunteer || (int)$volunteer['is_verified'] !== 1) {
            Logger::security("Unverified volunteer #{$volunteerId} tried to accept request #{$id}");
            Router::json([
                'error' => 'Вы не можете брать заявки: ваш профиль волонтёра ещё не прошёл верификацию администратором/координатором.'
            ], 403);
        }

        $adult = VolunteerProfile::isAdult($volunteer['birth_date'] ?? null);
        if ($adult !== true) {
            Logger::security("Volunteer #{$volunteerId} blocked from accepting request #{$id}: age check failed");
            Router::json([
                'error' => $adult === null
                    ? 'Дата рождения не указана. Обратитесь к координатору для проверки возраста.'
                    : 'Домашние визиты доступны волонтёрам с 18 лет.',
                'code' => $adult === null ? 'BIRTH_DATE_REQUIRED' : 'AGE_RESTRICTED'
            ], 403);
        }

        if ((int)($volunteer['is_restricted'] ?? 0) === 1 || (float)($volunteer['rating'] ?? 5.0) < 3.0) {
            Logger::security("Restricted volunteer #{$volunteerId} tried to accept request #{$id}");
            Router::json([
                'error' => 'Новые задания временно ограничены: рейтинг ниже 3.0. '
                    . 'Пройдите назначенные материалы и обратитесь к координатору ТЦСОН для снятия ограничения.',
                'code' => 'VOLUNTEER_RESTRICTED',
                'restriction_reason' => $volunteer['restriction_reason'] ?? null
            ], 403);
        }

        // Automatic assignment: the volunteer confirms a request already
        // reserved for them. A normal in-progress request (accepted_at set)
        // must fall through to the standard "already taken" conflict instead
        // of being mistaken for an unconfirmed auto-assignment.
        $isPendingAutoAssignment = $req['status'] === 'in_progress'
            && empty($req['accepted_at'])
            && !empty($req['assignment_expires_at']);

        if ($isPendingAutoAssignment) {
            if ((int)($req['volunteer_id'] ?? 0) !== (int)$volunteerId) {
                Router::json(['error' => 'Эта заявка назначена другому волонтёру'], 403);
            }
            if (!VolunteerAssignmentService::accept((int)$id, (int)$volunteerId)) {
                Router::json(['error' => 'Не удалось подтвердить назначение. Возможно, оно уже истекло.'], 409);
            }

            Logger::info("Auto-assignment confirmed: request #{$id} by volunteer #{$volunteerId}");

            Router::json([
                'success' => true,
                'message' => 'Назначение принято. При визите попросите подопечного назвать проверочное кодовое слово.'
            ]);
        }

        if ($req['status'] !== 'open') {
            Router::json(['error' => 'Заявка уже взята другим волонтёром или завершена'], 400);
        }

        // Atomic claim: two simultaneous accepts must not overwrite each other.
        if (!HelpRequest::tryAccept((int)$id, (int)$volunteerId)) {
            Router::json(['error' => 'Заявка уже взята другим волонтёром или завершена'], 409);
        }

        Logger::info("Request #{$id} accepted by verified volunteer #{$volunteerId}");

        Router::json([
            'success' => true,
            'message' => 'Заявка переведена в статус «В работе». При визите попросите подопечного назвать проверочное кодовое слово.'
        ]);
    }

    /**
     * Decline an automatic assignment that has not been confirmed yet. The
     * request is immediately offered to the next ranked candidate.
     */
    public function declineAssignment(string $id): void
    {
        $input = Router::getJsonInput();
        $currentUser = AuthService::getCurrentUser();
        $volunteerId = null;
        if ($currentUser && $currentUser['role_code'] === 'volunteer') {
            $volunteerId = (int)$currentUser['user_id'];
        } elseif (AuthService::isDemoAuthAllowed()) {
            $volunteerId = (int)($input['volunteer_id'] ?? 2);
        }
        if ($volunteerId === null) {
            AuthService::requireAuth(['volunteer']);
            return;
        }

        $result = VolunteerAssignmentService::decline((int)$id, (int)$volunteerId);
        if (!$result['success']) {
            Router::json(['error' => $result['error'] ?? 'Не удалось отклонить назначение'], 400);
        }

        Router::json($result);
    }

    public function complete(string $id): void
    {
        $input = Router::getJsonInput();
        $secretWord = is_string($input['secret_code'] ?? null) ? trim($input['secret_code']) : '';

        $req = HelpRequest::find((int)$id);
        if (!$req) {
            Router::json(['error' => 'Заявка не найдена'], 404);
        }

        $currentUser = AuthService::getCurrentUser();
        $completingVolunteerId = null;
        if ($currentUser) {
            $role = $currentUser['role_code'] ?? '';
            $uid = (int)$currentUser['user_id'];
            if ($role === 'volunteer') {
                if ((int)($req['volunteer_id'] ?? 0) !== $uid) {
                    Router::json(['error' => 'Доступ запрещён: завершить можно только свою заявку'], 403);
                }
                $completingVolunteerId = $uid;
            } elseif (!in_array($role, ['admin', 'coordinator'], true)) {
                Router::json(['error' => 'Доступ запрещён: завершать заявки могут волонтёры и координаторы'], 403);
            }
        } elseif (!AuthService::isDemoAuthAllowed()) {
            AuthService::requireAuth();
        }

        if ($req['status'] !== 'in_progress') {
            Router::json(['error' => 'Завершить можно только заявку, находящуюся в работе'], 400);
        }

        $failedAttempts = (int)($req['failed_attempts'] ?? 0);
        if ($failedAttempts >= 5) {
            Logger::security("Attempt to complete locked request #{$id} with >= 5 failed attempts");
            Router::json([
                'error' => 'Превышено максимальное количество попыток ввода секретного слова (5 попыток). Заявка заблокирована для проверки координатором.'
            ], 400);
        }

        if ($secretWord === '') {
            Router::json(['error' => 'Для завершения заявки необходимо ввести проверочное кодовое слово от подопечного'], 400);
        }

        if (!SecurityService::verifyCode($secretWord, (string)$req['secret_code'])) {
            $failedAttempts = HelpRequest::registerFailedAttempt((int)$id);
            Logger::security("Invalid secret code entered for request #{$id}. Attempt {$failedAttempts}/5");

            if ($failedAttempts >= 5) {
                Router::json([
                    'error' => 'Превышено максимальное количество попыток ввода секретного слова (5 попыток). Заявка заблокирована для проверки координатором.'
                ], 400);
            }

            $remaining = max(0, 5 - $failedAttempts);
            Router::json([
                'error' => "Неверный проверочный код безопасности! Кодовое слово не совпадает. Осталось попыток: {$remaining}"
            ], 400);
        }

        // Purchases need an explicit amount and a receipt confirmation before
        // the visit can be closed. The money itself stays offline.
        $purchaseSpent = null;
        $receiptConfirmed = filter_var($input['receipt_confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (array_key_exists('purchase_spent', $input) && $input['purchase_spent'] !== null && $input['purchase_spent'] !== '') {
            if (!is_numeric($input['purchase_spent'])) {
                Router::json(['error' => 'Фактическая сумма расходов должна быть числом'], 400);
            }
            $purchaseSpent = round((float)$input['purchase_spent'], 2);
            if ($purchaseSpent < 0 || $purchaseSpent > 100000) {
                Router::json(['error' => 'Некорректная фактическая сумма расходов'], 400);
            }
        }
        if ((int)($req['receipt_required'] ?? 0) === 1) {
            if ($purchaseSpent === null) {
                Router::json([
                    'error' => 'Укажите фактически потраченную сумму по чеку',
                    'code' => 'PURCHASE_SPENT_REQUIRED'
                ], 400);
            }
            if (!$receiptConfirmed) {
                Router::json([
                    'error' => 'Подтвердите, что чек передан подопечному',
                    'code' => 'RECEIPT_REQUIRED'
                ], 400);
            }
        }

        // A volunteer may explicitly confirm by the senior's secret word when
        // GPS is unavailable. This is an auditable fallback, not fake GPS:
        // no coordinates or distance are stored, and completion_method records
        // how the visit was confirmed.
        $secretWordOnly = (($input['secret_word_only'] ?? false) === true);
        $completedLat = null;
        $completedLon = null;
        $distanceToTarget = null;
        $completionMethod = $secretWordOnly ? 'secret_word' : 'gps';

        if (!$secretWordOnly) {
            // Proof-of-Presence Geofencing Check: Valid GPS coordinates strictly required
            $coordsMissing = !isset($input['latitude']) || !isset($input['longitude']);
            $hasNullCoords = (array_key_exists('latitude', $input) && $input['latitude'] === null)
                || (array_key_exists('longitude', $input) && $input['longitude'] === null);
            $hasInvalidCoords = (isset($input['latitude']) && !is_numeric($input['latitude']))
                || (isset($input['longitude']) && !is_numeric($input['longitude']));

            if ($coordsMissing || $hasNullCoords || $hasInvalidCoords) {
                Router::json(['error' => 'GPS-координаты волонтёра обязательны для подтверждения выполнения заявки'], 400);
            }

            $vLat = (float)$input['latitude'];
            $vLon = (float)$input['longitude'];

            if ($vLat < -90.0 || $vLat > 90.0 || $vLon < -180.0 || $vLon > 180.0) {
                Router::json(['error' => 'Некорректные GPS-координаты волонтёра'], 400);
            }

            // Resolve target coordinates. The request coordinates are the
            // actual visit location captured when the request was created.
            // The elderly profile is only a fallback for legacy rows without
            // usable coordinates; it must not override a request made for a
            // different address (clinic, relative, etc.).
            $targetLat = isset($req['latitude']) && is_numeric($req['latitude'])
                ? (float)$req['latitude']
                : null;
            $targetLon = isset($req['longitude']) && is_numeric($req['longitude'])
                ? (float)$req['longitude']
                : null;

            if (($targetLat === null || $targetLon === null || ($targetLat === 0.0 && $targetLon === 0.0))
                && !empty($req['elderly_id'])
            ) {
                $elderly = ElderlyProfile::find((int)$req['elderly_id']);
                if ($elderly && isset($elderly['latitude'], $elderly['longitude'])) {
                    $targetLat = (float)$elderly['latitude'];
                    $targetLon = (float)$elderly['longitude'];
                }
            }

            if ($targetLat === null || $targetLon === null) {
                Router::json(['error' => 'Не удалось определить координаты адреса заявки для проверки геозоны'], 400);
            }

            $distMeters = GeoMatchingService::calculateDistanceMeters($vLat, $vLon, $targetLat, $targetLon);

            if ($distMeters > 150.0) {
                $distFormatted = (int)round($distMeters);
                Logger::warning("Geofence breach for request #{$id}: volunteer is {$distFormatted}m away from target (>150m)");
                Router::json([
                    'error' => "Волонтёр находится вне допустимой зоны (расстояние: {$distFormatted} м > 150 м)",
                    'actual_distance_meters' => $distMeters,
                    'max_allowed_meters' => 150.0,
                    'can_override_with_secret' => true,
                    'override_endpoint' => '/api/requests/{id}/complete',
                    'override_flag' => 'secret_word_only'
                ], 400);
            }

            $completedLat = $vLat;
            $completedLon = $vLon;
            $distanceToTarget = round($distMeters, 1);
        } else {
            Logger::warning("Request #{$id} completed by secret word only without GPS coordinates");
        }

        // Conditional update is the concurrency guard: only the first completion
        // of an in-progress request can transition it to completed.
        $completed = HelpRequest::completeIfInProgress(
            (int)$id,
            $completingVolunteerId,
            $completedLat,
            $completedLon,
            $distanceToTarget,
            $completionMethod,
            $purchaseSpent,
            $receiptConfirmed
        );
        if (!$completed) {
            Router::json(['error' => 'Заявка уже завершена или более не находится в работе'], 400);
        }

        // Add karma points to volunteer (atomic increment prevents lost updates)
        if ($req['volunteer_id']) {
            VolunteerProfile::addCompletion((int)$req['volunteer_id'], 50);
        }

        Logger::info("Request #{$id} successfully completed via {$completionMethod}. Secret code confirmed" . ($distanceToTarget !== null ? " at {$distanceToTarget}m." : "."));

        $response = [
            'success' => true,
            'message' => $secretWordOnly
                ? 'Заявка выполнена и подтверждена кодовым словом подопечного (без GPS).'
                : 'Заявка успешно выполнена и подтверждена',
            'completion_method' => $completionMethod
        ];
        if ($distanceToTarget !== null) {
            $response['distance_meters'] = $distanceToTarget;
        }
        if ($purchaseSpent !== null) {
            $response['purchase_spent'] = $purchaseSpent;
        }
        if ($receiptConfirmed) {
            $response['receipt_confirmed'] = true;
        }
        if ($secretWordOnly) {
            $response['verified_by'] = 'secret_word';
        }

        Router::json($response);
    }

    /**
     * Rate the volunteer after a completed visit. Only the senior who owns the
     * request may rate, and only once.
     * Route: POST /api/requests/{id}/rate
     */
    public function rate(string $id): void
    {
        $currentUser = AuthService::requireAuth(['elderly']);
        $userId = (int)$currentUser['user_id'];
        $reqId = (int)$id;

        $req = HelpRequest::find($reqId);
        if (!$req) {
            Router::json(['error' => 'Заявка не найдена'], 404);
        }
        if ((int)($req['elderly_id'] ?? 0) !== $userId) {
            Router::json(['error' => 'Оценить волонтёра может только автор заявки'], 403);
        }
        if (($req['status'] ?? '') !== 'completed') {
            Router::json(['error' => 'Оценить волонтёра можно только после выполнения заявки'], 409);
        }
        if (!empty($req['rating_score'])) {
            Router::json(['error' => 'Эта заявка уже оценена'], 409);
        }

        $input = Router::getJsonInput();
        $rating = (int)($input['rating'] ?? 0);
        if ($rating < 1 || $rating > 5) {
            Router::json(['error' => 'Оценка должна быть от 1 до 5'], 400);
        }

        $volunteerId = (int)($req['volunteer_id'] ?? 0);
        if ($volunteerId <= 0) {
            Router::json(['error' => 'У заявки нет волонтёра для оценки'], 409);
        }

        if (!HelpRequest::rate($reqId, $rating)) {
            Router::json(['error' => 'Эта заявка уже оценена'], 409);
        }

        $ratingResult = VolunteerProfile::recalculateRating($volunteerId);
        Logger::info("Request #{$reqId} rated {$rating}/5 by Elderly #{$userId}; volunteer #{$volunteerId} average is {$ratingResult['rating']}");

        Router::json([
            'success' => true,
            'request_id' => $reqId,
            'rating' => $rating,
            'volunteer_rating' => $ratingResult['rating'],
            'volunteer_is_restricted' => $ratingResult['is_restricted'],
            'message' => $ratingResult['is_restricted']
                ? 'Спасибо за оценку. Рейтинг волонтёра ниже 3.0 — новые задания временно ограничены до проверки координатором.'
                : 'Спасибо за оценку!'
        ]);
    }

    public function cancel(string $id): void
    {
        $reqId = (int)$id;
        $req = HelpRequest::find($reqId);
        if (!$req) {
            Router::json(['error' => 'Заявка не найдена'], 404);
        }

        $currentUser = AuthService::getCurrentUser();
        if ($currentUser) {
            $role = $currentUser['role_code'] ?? '';
            $uid = (int)$currentUser['user_id'];
            $allowed = in_array($role, ['admin', 'coordinator'], true)
                || ($role === 'elderly' && (int)$req['elderly_id'] === $uid)
                || ($role === 'volunteer' && (int)($req['volunteer_id'] ?? 0) === $uid);
            if (!$allowed) {
                Router::json(['error' => 'Доступ запрещён: нельзя отменить чужую заявку'], 403);
            }
        } elseif (!AuthService::isDemoAuthAllowed()) {
            AuthService::requireAuth();
        }

        if (!in_array($req['status'], ['open', 'in_progress'], true)) {
            Router::json(['error' => 'Отменить можно только открытую или выполняющуюся заявку'], 409);
        }

        HelpRequest::updateStatus($reqId, 'cancelled');
        Logger::info("Request #{$reqId} cancelled");

        Router::json([
            'success' => true,
            'message' => 'Заявка отменена'
        ]);
    }
}
