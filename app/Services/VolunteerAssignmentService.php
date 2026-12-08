<?php

declare(strict_types=1);

namespace App\Services;

require_once __DIR__ . '/../Core/Database.php';
require_once __DIR__ . '/../Core/Logger.php';
require_once __DIR__ . '/../Core/Model.php';
require_once __DIR__ . '/../Models/HelpRequest.php';
require_once __DIR__ . '/../Models/RequestCandidate.php';
require_once __DIR__ . '/../Models/VolunteerProfile.php';
require_once __DIR__ . '/GeoMatchingService.php';

use App\Core\Logger;
use App\Models\HelpRequest;
use App\Models\RequestCandidate;
use App\Models\VolunteerProfile;

/**
 * Automatic and coordinator-driven volunteer assignment.
 *
 * Automatic assignment sets status=in_progress but leaves accepted_at NULL:
 * the volunteer must confirm. If confirmation does not arrive before
 * assignment_expires_at, the watchdog releases the request and offers it to the
 * next ranked candidate.
 */
final class VolunteerAssignmentService
{
    public const DEFAULT_TIMEOUT_SECONDS = 300;
    private const MAX_TIMEOUT_SECONDS = 3600;

    public static function isEnabled(): bool
    {
        if ((getenv('APP_ENV') ?: 'local') === 'testing'
            && getenv('AUTO_ASSIGN_IN_TESTS') !== 'true'
        ) {
            return false;
        }

        $flag = strtolower(trim((string)(getenv('AUTO_ASSIGN_ENABLED') ?: 'true')));
        return !in_array($flag, ['0', 'false', 'off', 'no'], true);
    }

    public static function timeoutSeconds(): int
    {
        $value = (int)(getenv('AUTO_ASSIGN_TIMEOUT_SECONDS') ?: self::DEFAULT_TIMEOUT_SECONDS);
        return max(60, min(self::MAX_TIMEOUT_SECONDS, $value));
    }

    /**
     * @return array{volunteer_id:int, volunteer_name:string, distance_km:mixed, match_score:mixed, assignment_expires_at:string}|null
     */
    public static function autoAssign(int $requestId): ?array
    {
        $request = HelpRequest::find($requestId);
        if (!$request || $request['status'] !== 'open') {
            return null;
        }

        $attempted = self::decodeAttempted($request['auto_assignment_attempted'] ?? null);
        $candidate = null;

        foreach (self::candidatesForRequest($request) as $row) {
            $volunteerId = (int)($row['user_id'] ?? 0);
            if ($volunteerId > 0 && !in_array($volunteerId, $attempted, true)) {
                $candidate = $row;
                break;
            }
        }

        if ($candidate === null) {
            Logger::info("Auto-assignment: no eligible volunteers for request #{$requestId}");
            return null;
        }

        $volunteerId = (int)$candidate['user_id'];
        $expiresAt = date('Y-m-d H:i:s', time() + self::timeoutSeconds());

        if (!HelpRequest::assignVolunteer($requestId, $volunteerId, $expiresAt, true)) {
            return null;
        }

        $attempted[] = $volunteerId;
        HelpRequest::setAutoAssignmentAttempted($requestId, $attempted);

        Logger::info("Auto-assignment: request #{$requestId} assigned to volunteer #{$volunteerId} until {$expiresAt}");

        return [
            'volunteer_id' => $volunteerId,
            'volunteer_name' => (string)($candidate['name'] ?? ''),
            'distance_km' => $candidate['distance_km'] ?? null,
            'match_score' => $candidate['match_score'] ?? null,
            'assignment_expires_at' => $expiresAt,
        ];
    }

    public static function accept(int $requestId, int $volunteerId): bool
    {
        $accepted = HelpRequest::markAccepted($requestId, $volunteerId);
        if ($accepted) {
            Logger::info("Auto-assignment accepted: request #{$requestId} by volunteer #{$volunteerId}");
        }
        return $accepted;
    }

    /**
     * @return array{success:bool, error?:string, message?:string, next_assigned?:array|null}
     */
    public static function decline(int $requestId, int $volunteerId): array
    {
        $request = HelpRequest::find($requestId);
        if (!$request) {
            return ['success' => false, 'error' => 'Заявка не найдена'];
        }

        if ($request['status'] !== 'in_progress'
            || (int)($request['volunteer_id'] ?? 0) !== $volunteerId
            || !empty($request['accepted_at'])
        ) {
            return ['success' => false, 'error' => 'Эта заявка не ожидает подтверждения от вас'];
        }

        $attempted = self::decodeAttempted($request['auto_assignment_attempted'] ?? null);
        $attempted[] = $volunteerId;
        HelpRequest::setAutoAssignmentAttempted($requestId, $attempted);

        if (!HelpRequest::releaseAssignment($requestId, $volunteerId)) {
            return ['success' => false, 'error' => 'Не удалось освободить назначение'];
        }

        $next = self::autoAssign($requestId);
        Logger::info(
            "Auto-assignment declined: request #{$requestId} by volunteer #{$volunteerId}"
            . ($next ? ", next volunteer #{$next['volunteer_id']}" : ', no next candidate')
        );

        return [
            'success' => true,
            'message' => $next
                ? 'Назначение отклонено. Заявка передана следующему кандидату.'
                : 'Назначение отклонено. Заявка возвращена в общую ленту.',
            'next_assigned' => $next,
        ];
    }

    /**
     * @return array{success:bool, error?:string, message?:string, request_id?:int, volunteer_id?:int, status?:string}
     */
    public static function manualAssign(int $requestId, int $volunteerId, int $coordinatorId): array
    {
        $request = HelpRequest::find($requestId);
        if (!$request) {
            return ['success' => false, 'error' => 'Заявка не найдена'];
        }

        if ($request['status'] !== 'open') {
            return [
                'success' => false,
                'error' => 'Назначить волонтёра можно только на открытую заявку. Для заявки в работе используйте переназначение.',
            ];
        }

        if (!HelpRequest::assignVolunteer($requestId, $volunteerId, null, false)) {
            return ['success' => false, 'error' => 'Не удалось назначить волонтёра: заявка уже изменилась'];
        }

        HelpRequest::setAutoAssignmentAttempted($requestId, []);
        Logger::info("Manual assignment: request #{$requestId} assigned to volunteer #{$volunteerId} by coordinator #{$coordinatorId}");

        return [
            'success' => true,
            'message' => "Волонтёр #{$volunteerId} назначен на заявку #{$requestId}",
            'request_id' => $requestId,
            'volunteer_id' => $volunteerId,
            'status' => 'in_progress',
        ];
    }

    /**
     * @return array{expired_count:int, reassigned_count:int}
     */
    public static function expireAssignments(?int $now = null): array
    {
        $now = $now ?? time();
        $db = \App\Core\Database::getConnection();
        $stmt = $db->prepare("
            SELECT *
            FROM help_requests
            WHERE status = 'in_progress'
              AND accepted_at IS NULL
              AND assignment_expires_at IS NOT NULL
              AND assignment_expires_at <= :now
        ");
        $stmt->execute(['now' => date('Y-m-d H:i:s', $now)]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $expired = 0;
        $reassigned = 0;

        foreach ($rows as $row) {
            $requestId = (int)$row['id'];
            $volunteerId = (int)($row['volunteer_id'] ?? 0);
            if ($volunteerId <= 0) {
                continue;
            }

            $attempted = self::decodeAttempted($row['auto_assignment_attempted'] ?? null);
            $attempted[] = $volunteerId;
            HelpRequest::setAutoAssignmentAttempted($requestId, $attempted);

            if (!HelpRequest::releaseAssignment($requestId, $volunteerId)) {
                continue;
            }

            $expired++;
            Logger::info("Auto-assignment expired: request #{$requestId} volunteer #{$volunteerId} did not confirm in time");

            if (self::autoAssign($requestId) !== null) {
                $reassigned++;
            }
        }

        return ['expired_count' => $expired, 'reassigned_count' => $reassigned];
    }

    /**
     * Prefer the auditable candidate snapshot created with the request. Fall
     * back to a live ranking for legacy rows that have no saved candidates.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function candidatesForRequest(array $request): array
    {
        $requestId = (int)($request['id'] ?? 0);
        $snapshot = $requestId > 0 ? RequestCandidate::getForRequest($requestId) : [];
        $candidates = [];

        foreach ($snapshot as $row) {
            $profile = VolunteerProfile::find((int)$row['volunteer_id']);
            if (!self::isEligible($profile)) {
                continue;
            }
            $distanceKm = (float)($row['distance_km'] ?? 0);
            $volunteerRadius = (float)($profile['radius_km'] ?? 5.0);
            if ($volunteerRadius <= 0.0) {
                $volunteerRadius = 5.0;
            }
            if ($distanceKm > min(5.0, $volunteerRadius)) {
                continue;
            }
            $candidates[] = [
                'user_id' => (int)$row['volunteer_id'],
                'name' => (string)($row['volunteer_name'] ?? ''),
                'distance_km' => (float)($row['distance_km'] ?? 0),
                'match_score' => (float)($row['match_score'] ?? 0),
            ];
        }

        if ($candidates !== []) {
            return $candidates;
        }

        $ranked = GeoMatchingService::rankVolunteers($request, VolunteerProfile::getVerified(), 5.0);
        foreach ($ranked as $row) {
            $profile = VolunteerProfile::find((int)($row['user_id'] ?? 0));
            if (!self::isEligible($profile)) {
                continue;
            }
            $candidates[] = [
                'user_id' => (int)$row['user_id'],
                'name' => (string)($row['name'] ?? ''),
                'distance_km' => $row['distance_km'] ?? null,
                'match_score' => $row['match_score'] ?? null,
            ];
        }

        return $candidates;
    }

    private static function isEligible(?array $profile): bool
    {
        if (!$profile) {
            return false;
        }
        if ((int)($profile['is_verified'] ?? 0) !== 1) {
            return false;
        }
        if ((int)($profile['is_restricted'] ?? 0) === 1) {
            return false;
        }
        if ((float)($profile['rating'] ?? 5.0) < 3.0) {
            return false;
        }
        return VolunteerProfile::isAdult($profile['birth_date'] ?? null) === true;
    }

    /**
     * @return array<int, int>
     */
    private static function decodeAttempted(mixed $raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map('intval', $decoded),
            static fn(int $id): bool => $id > 0
        )));
    }
}
