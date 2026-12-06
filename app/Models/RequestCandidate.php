<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use App\Core\Model;

/**
 * Immutable snapshot of the volunteers that were ranked for a request.
 *
 * The live volunteer profile can change (rating, points, coordinates), so the
 * snapshot is what makes a coordinator's decision auditable after the fact.
 */
class RequestCandidate extends Model
{
    protected static string $table = 'request_candidates';
    protected static string $primaryKey = 'id';

    public static function replaceForRequest(int $requestId, array $candidates): int
    {
        $db = Database::getConnection();
        $db->beginTransaction();

        try {
            $delete = $db->prepare('DELETE FROM request_candidates WHERE request_id = :request_id');
            $delete->execute(['request_id' => $requestId]);

            $insert = $db->prepare("
                INSERT INTO request_candidates
                    (request_id, volunteer_id, distance_km, distance_score,
                     rating_score, karma_score, match_score)
                VALUES
                    (:request_id, :volunteer_id, :distance_km, :distance_score,
                     :rating_score, :karma_score, :match_score)
            ");

            $saved = 0;
            foreach ($candidates as $candidate) {
                if (empty($candidate['user_id'])) {
                    continue;
                }
                $insert->execute([
                    'request_id' => $requestId,
                    'volunteer_id' => (int)$candidate['user_id'],
                    'distance_km' => (float)($candidate['distance_km'] ?? 0),
                    'distance_score' => (float)($candidate['distance_score'] ?? 0),
                    'rating_score' => (float)($candidate['rating_score'] ?? 0),
                    'karma_score' => (float)($candidate['karma_score'] ?? 0),
                    'match_score' => (float)($candidate['match_score'] ?? 0),
                ]);
                $saved++;
            }

            $db->commit();
            return $saved;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function getForRequest(int $requestId): array
    {
        return self::query("
            SELECT rc.*,
                   u.name AS volunteer_name,
                   u.phone AS volunteer_phone,
                   vp.rating AS current_rating,
                   vp.points AS current_points,
                   vp.is_verified,
                   vp.region_code
            FROM request_candidates rc
            JOIN users u ON u.id = rc.volunteer_id
            LEFT JOIN volunteer_profiles vp ON vp.user_id = rc.volunteer_id
            WHERE rc.request_id = :request_id
            ORDER BY rc.match_score DESC, rc.distance_km ASC
        ", ['request_id' => $requestId]);
    }
}
