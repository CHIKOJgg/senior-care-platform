<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/Core/Database.php';
require_once __DIR__ . '/../app/Core/Model.php';
require_once __DIR__ . '/../app/Core/Logger.php';
require_once __DIR__ . '/../app/Models/HelpRequest.php';
require_once __DIR__ . '/../app/Models/RequestCandidate.php';
require_once __DIR__ . '/../app/Models/VolunteerProfile.php';
require_once __DIR__ . '/../app/Services/GeoMatchingService.php';
require_once __DIR__ . '/../app/Services/VolunteerAssignmentService.php';

use App\Core\Database;
use App\Models\HelpRequest;
use App\Services\VolunteerAssignmentService;

putenv('APP_ENV=testing');
putenv('AUTO_ASSIGN_ENABLED=true');
putenv('AUTO_ASSIGN_IN_TESTS=true');
putenv('AUTO_ASSIGN_TIMEOUT_SECONDS=300');

$passed = 0;
$failed = 0;

function assertAssignment(string $name, bool $condition, string $details = ''): void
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
echo "   VOLUNTEER AUTO-ASSIGNMENT TEST\n";
echo "========================================================\n\n";

$pdo = Database::getConnection();
$pdo->beginTransaction();

try {
    $makeRequest = static function (string $title): int {
        return (int)HelpRequest::create([
            'elderly_id' => 1,
            'category_id' => 1,
            'title' => $title,
            'description' => 'Временная заявка для теста назначения',
            'latitude' => 53.9025,
            'longitude' => 27.5560,
            'region_code' => 'MINSK_CITY',
            'address' => 'Тестовый адрес',
            'secret_code' => 'Тест',
            'status' => 'open',
        ]);
    };

    echo "[SUITE 1] Automatic assignment and confirmation:\n";
    $id = $makeRequest('ASSIGN_AUTO_TEST');
    $assigned = VolunteerAssignmentService::autoAssign($id);
    $row = HelpRequest::find($id);
    assertAssignment('Auto-assignment selects a volunteer', is_array($assigned) && ($assigned['volunteer_id'] ?? 0) > 0);
    assertAssignment('Request becomes in_progress', ($row['status'] ?? '') === 'in_progress');
    assertAssignment('Confirmation is still required', empty($row['accepted_at']));
    assertAssignment('Assignment has an expiry timestamp', !empty($row['assignment_expires_at']));

    $accepted = VolunteerAssignmentService::accept($id, (int)$assigned['volunteer_id']);
    $row = HelpRequest::find($id);
    assertAssignment('Volunteer can confirm assignment', $accepted === true && !empty($row['accepted_at']));
    assertAssignment('Confirmation clears assignment expiry', empty($row['assignment_expires_at']));

    echo "\n[SUITE 2] Decline passes the request to the next candidate:\n";
    $idDecline = $makeRequest('ASSIGN_DECLINE_TEST');
    $first = VolunteerAssignmentService::autoAssign($idDecline);
    $declined = VolunteerAssignmentService::decline($idDecline, (int)$first['volunteer_id']);
    $rowDecline = HelpRequest::find($idDecline);
    $secondId = (int)($declined['next_assigned']['volunteer_id'] ?? 0);
    $attempted = json_decode((string)($rowDecline['auto_assignment_attempted'] ?? '[]'), true) ?: [];
    assertAssignment('Decline succeeds', ($declined['success'] ?? false) === true);
    assertAssignment('Next candidate is different', $secondId > 0 && $secondId !== (int)$first['volunteer_id']);
    assertAssignment('Attempt history contains both volunteers',
        in_array((int)$first['volunteer_id'], $attempted, true) && in_array($secondId, $attempted, true)
    );

    echo "\n[SUITE 3] Expired assignment is reassigned:\n";
    $idExpire = $makeRequest('ASSIGN_EXPIRE_TEST');
    $expiring = VolunteerAssignmentService::autoAssign($idExpire);
    HelpRequest::update($idExpire, ['assignment_expires_at' => date('Y-m-d H:i:s', time() - 10)]);
    $expireResult = VolunteerAssignmentService::expireAssignments(time());
    $rowExpire = HelpRequest::find($idExpire);
    assertAssignment('Expired assignment is processed', (int)($expireResult['expired_count'] ?? 0) >= 1);
    assertAssignment('Request is assigned to another volunteer',
        ($rowExpire['status'] ?? '') === 'in_progress'
        && (int)($rowExpire['volunteer_id'] ?? 0) > 0
        && (int)$rowExpire['volunteer_id'] !== (int)$expiring['volunteer_id']
    );

    echo "\n[SUITE 4] Coordinator manual assignment:\n";
    $idManual = $makeRequest('ASSIGN_MANUAL_TEST');
    $manual = VolunteerAssignmentService::manualAssign($idManual, 2, 4);
    $rowManual = HelpRequest::find($idManual);
    assertAssignment('Manual assignment succeeds', ($manual['success'] ?? false) === true);
    assertAssignment('Manual assignment is immediate', ($rowManual['status'] ?? '') === 'in_progress' && !empty($rowManual['accepted_at']));
    assertAssignment('Manual assignment has no expiry', empty($rowManual['assignment_expires_at']));

    echo "\n[SUITE 5] Expired assignment cannot be confirmed:\n";
    $idExpiredAccept = $makeRequest('ASSIGN_EXPIRED_ACCEPT_TEST');
    $expiredCandidate = VolunteerAssignmentService::autoAssign($idExpiredAccept);
    HelpRequest::update($idExpiredAccept, ['assignment_expires_at' => date('Y-m-d H:i:s', time() - 10)]);
    $expiredAccept = VolunteerAssignmentService::accept($idExpiredAccept, (int)$expiredCandidate['volunteer_id']);
    assertAssignment('Expired assignment is rejected', $expiredAccept === false);
} finally {
    $pdo->rollBack();
}

echo "\n--------------------------------------------------------\n";
echo "TEST RESULTS: Total: " . ($passed + $failed) . " | Passed: {$passed} | Failed: {$failed}\n";
echo "========================================================\n";

exit($failed === 0 ? 0 : 1);
