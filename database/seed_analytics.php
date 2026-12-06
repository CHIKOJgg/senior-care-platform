<?php

declare(strict_types=1);

/**
 * Rich, idempotent demo dataset for UI and analytics review.
 *
 * This script intentionally inserts only new rows. It never updates or deletes
 * existing data, so database/seed.php keeps its stable IDs for the test suite.
 * Every entity is guarded by a natural-key existence check and can be run
 * repeatedly without creating duplicates.
 *
 * Usage:
 *   docker compose run --rm -T --entrypoint php app database/seed_analytics.php
 */

require_once __DIR__ . '/../app/Core/Database.php';
require_once __DIR__ . '/../app/Services/CryptoService.php';
require_once __DIR__ . '/../app/Services/GeoMatchingService.php';

use App\Core\Database;
use App\Services\CryptoService;
use App\Services\GeoMatchingService;

/**
 * Fetch one row by an exact set of column values.
 */
function seedAnalyticsFetch(PDO $pdo, string $table, array $where): ?array
{
    if ($where === []) {
        return null;
    }

    $clauses = [];
    $params = [];
    foreach ($where as $column => $value) {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', (string)$column)) {
            throw new InvalidArgumentException("Invalid column name: {$column}");
        }
        $clauses[] = "`{$column}` = :w_{$column}";
        $params["w_{$column}"] = $value;
    }

    $stmt = $pdo->prepare(
        "SELECT * FROM `{$table}` WHERE " . implode(' AND ', $clauses) . ' LIMIT 1'
    );
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

/**
 * Insert one row and return its auto-increment id.
 */
function seedAnalyticsInsert(PDO $pdo, string $table, array $data): int
{
    $columns = [];
    $placeholders = [];
    foreach (array_keys($data) as $column) {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', (string)$column)) {
            throw new InvalidArgumentException("Invalid column name: {$column}");
        }
        $columns[] = "`{$column}`";
        $placeholders[] = ":v_{$column}";
    }

    $params = [];
    foreach ($data as $column => $value) {
        $params["v_{$column}"] = $value;
    }

    $stmt = $pdo->prepare(
        "INSERT INTO `{$table}` (" . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')'
    );
    $stmt->execute($params);

    return (int)$pdo->lastInsertId();
}

echo "[SEED ANALYTICS] Starting rich demo data import...\n";

$pdo = Database::getConnection();
$now = time();
$ago = static fn(int $minutes): string => date('Y-m-d H:i:s', $now - ($minutes * 60));
$passwordHash = password_hash('password123', PASSWORD_DEFAULT);

$stats = [];
foreach ([
    'users',
    'elderly_profiles',
    'volunteer_profiles',
    'help_requests',
    'request_candidates',
    'chat_messages',
    'sos_alerts',
    'fraud_alerts',
    'volunteer_training_assignments',
    'volunteer_achievements',
    'user_consents',
] as $table) {
    $stats[$table] = ['inserted' => 0, 'skipped' => 0];
}

$bump = static function (string $table, string $kind) use (&$stats): void {
    $stats[$table][$kind]++;
};

// ---------------------------------------------------------------------------
// Base reference data (created by database/seed.php).
// ---------------------------------------------------------------------------
$roleIds = [];
foreach (['elderly', 'volunteer', 'coordinator', 'admin'] as $roleCode) {
    $row = seedAnalyticsFetch($pdo, 'roles', ['code' => $roleCode]);
    if ($row === null) {
        fwrite(STDERR, "[SEED ANALYTICS] Missing role '{$roleCode}'. Run database/seed.php first.\n");
        exit(1);
    }
    $roleIds[$roleCode] = (int)$row['id'];
}

$categoryIds = [];
foreach (['groceries', 'pharmacy', 'household', 'tech', 'escort', 'chat'] as $categoryCode) {
    $row = seedAnalyticsFetch($pdo, 'categories', ['code' => $categoryCode]);
    if ($row === null) {
        fwrite(STDERR, "[SEED ANALYTICS] Missing category '{$categoryCode}'. Run database/seed.php first.\n");
        exit(1);
    }
    $categoryIds[$categoryCode] = (int)$row['id'];
}

$materialIdsByTitle = [];
foreach ($pdo->query('SELECT id, title FROM educational_materials')->fetchAll(PDO::FETCH_ASSOC) as $material) {
    $materialIdsByTitle[(string)$material['title']] = (int)$material['id'];
}

$admin = seedAnalyticsFetch($pdo, 'users', ['phone' => '+375299999999']);
$adminId = $admin !== null ? (int)$admin['id'] : null;
$seedCoordinator = seedAnalyticsFetch($pdo, 'users', ['phone' => '+375295556677']);
$seedCoordinatorId = $seedCoordinator !== null ? (int)$seedCoordinator['id'] : null;

// ---------------------------------------------------------------------------
// Elderly citizens across all seven regions.
// ---------------------------------------------------------------------------
$elderlySeed = [
    [
        'phone' => '+375291200101', 'name' => 'Нина Аркадьевна Соловьёва', 'region' => 'MINSK_CITY',
        'address' => 'г. Минск, ул. Немига, 18, кв. 7', 'lat' => 53.9045, 'lon' => 27.5600,
        'birth_year' => 1941, 'mobility' => 'Тяжело подниматься по лестнице, лифт часто отключают',
        'emergency' => 'Сын Андрей, +37529 555-14-22', 'created_at' => '2025-12-04 10:20:00',
    ],
    [
        'phone' => '+375291200102', 'name' => 'Пётр Ильич Макаров', 'region' => 'MINSK_CITY',
        'address' => 'г. Минск, ул. Богдановича, 72, кв. 31', 'lat' => 53.9300, 'lon' => 27.5700,
        'birth_year' => 1939, 'mobility' => 'Передвигается с тростью, нужна помощь с тяжёлыми сумками',
        'emergency' => 'Дочь Елена, +37529 444-18-63', 'created_at' => '2026-01-18 14:05:00',
    ],
    [
        'phone' => '+375291200103', 'name' => 'Галина Степановна Кузьмина', 'region' => 'MINSK_CITY',
        'address' => 'г. Минск, ул. Кальварийская, 9, кв. 15', 'lat' => 53.9100, 'lon' => 27.5300,
        'birth_year' => 1946, 'mobility' => 'Следует избегать длительных прогулок, помогает внук',
        'emergency' => 'Внук Максим, +37529 333-27-91', 'created_at' => '2026-02-11 09:40:00',
    ],
    [
        'phone' => '+375291200201', 'name' => 'Тамара Фёдоровна Волкова', 'region' => 'BREST',
        'address' => 'г. Брест, ул. Гоголя, 34, кв. 12', 'lat' => 52.0930, 'lon' => 23.7100,
        'birth_year' => 1944, 'mobility' => 'После операции на колене, ходит медленно',
        'emergency' => 'Соседка Валентина, +37529 611-02-45', 'created_at' => '2025-11-21 11:15:00',
    ],
    [
        'phone' => '+375291200202', 'name' => 'Василий Никитич Лозовский', 'region' => 'BREST',
        'address' => 'г. Брест, ул. Московская, 68, кв. 5', 'lat' => 52.1020, 'lon' => 23.7500,
        'birth_year' => 1942, 'mobility' => 'Плохо видит, нужна помощь с чтением инструкций',
        'emergency' => 'Сын Сергей, +37529 622-71-08', 'created_at' => '2026-03-02 16:30:00',
    ],
    [
        'phone' => '+375291200301', 'name' => 'Людмила Петровна Орлова', 'region' => 'VITEBSK',
        'address' => 'г. Витебск, ул. Ленина, 42, кв. 8', 'lat' => 55.1900, 'lon' => 30.2000,
        'birth_year' => 1945, 'mobility' => 'Нужна помощь при спуске с этажа без лифта',
        'emergency' => 'Племянница Ольга, +37529 711-36-94', 'created_at' => '2026-04-07 10:10:00',
    ],
    [
        'phone' => '+375291200401', 'name' => 'Елена Алексеевна Дроздова', 'region' => 'GOMEL',
        'address' => 'г. Гомель, ул. Советская, 21, кв. 3', 'lat' => 52.4350, 'lon' => 30.9800,
        'birth_year' => 1940, 'mobility' => 'Ограничена подвижность, пользуется ходунками',
        'emergency' => 'Дочь Наталья, +37529 811-49-27', 'created_at' => '2025-10-29 13:25:00',
    ],
    [
        'phone' => '+375291200402', 'name' => 'Анатолий Сергеевич Кулаков', 'region' => 'GOMEL',
        'address' => 'г. Гомель, ул. Барыкина, 97, кв. 19', 'lat' => 52.4210, 'lon' => 30.9600,
        'birth_year' => 1943, 'mobility' => 'Быстро устаёт, нужен сопровождающий в поликлинику',
        'emergency' => 'Жена Нина, +37529 822-13-56', 'created_at' => '2026-05-19 08:50:00',
    ],
    [
        'phone' => '+375291200501', 'name' => 'Ирина Владимировна Шевцова', 'region' => 'GRODNO',
        'address' => 'г. Гродно, ул. Ожешко, 27, кв. 6', 'lat' => 53.6800, 'lon' => 23.8300,
        'birth_year' => 1947, 'mobility' => 'Слух снижен, лучше общаться через сообщения',
        'emergency' => 'Сын Дмитрий, +37529 911-64-30', 'created_at' => '2026-02-24 15:35:00',
    ],
    [
        'phone' => '+375291200601', 'name' => 'Александр Васильевич Романов', 'region' => 'MOGILEV',
        'address' => 'г. Могилёв, пр-т Мира, 33, кв. 21', 'lat' => 53.9050, 'lon' => 30.3400,
        'birth_year' => 1941, 'mobility' => 'Передвигается по квартире с опорой, на улицу редко выходит',
        'emergency' => 'Дочь Ирина, +37529 511-72-18', 'created_at' => '2025-12-17 12:45:00',
    ],
    [
        'phone' => '+375291200701', 'name' => 'Зоя Ивановна Лебедева', 'region' => 'MINSK_OBLAST',
        'address' => 'г. Борисов, ул. Гагарина, 15, кв. 9', 'lat' => 54.2280, 'lon' => 28.5050,
        'birth_year' => 1944, 'mobility' => 'Нужна помощь с покупкой продуктов и воды в бутылях',
        'emergency' => 'Дочь Светлана, +37529 411-85-02', 'created_at' => '2026-01-30 10:55:00',
    ],
    [
        'phone' => '+375291200702', 'name' => 'Леонид Максимович Тарасов', 'region' => 'MINSK_OBLAST',
        'address' => 'г. Солигорск, ул. Молодёжи, 4, кв. 22', 'lat' => 52.7900, 'lon' => 27.5400,
        'birth_year' => 1938, 'mobility' => 'Использует слуховой аппарат, нужна помощь с телефоном',
        'emergency' => 'Внучка Анна, +37529 422-90-37', 'created_at' => '2026-06-08 09:05:00',
    ],
];

$elderlyIds = [];
foreach ($elderlySeed as $person) {
    $user = seedAnalyticsFetch($pdo, 'users', ['phone' => $person['phone']]);
    if ($user !== null) {
        if ((string)$user['name'] !== (string)$person['name']) {
            throw new RuntimeException("Phone {$person['phone']} already belongs to another user");
        }
        $userId = (int)$user['id'];
        $bump('users', 'skipped');
    } else {
        $userId = seedAnalyticsInsert($pdo, 'users', [
            'role_id' => $roleIds['elderly'],
            'phone' => $person['phone'],
            'name' => $person['name'],
            'password_hash' => $passwordHash,
            'token_version' => 1,
            'region_code' => $person['region'],
            'created_at' => $person['created_at'],
        ]);
        $bump('users', 'inserted');
    }
    $elderlyIds[$person['phone']] = $userId;

    if (seedAnalyticsFetch($pdo, 'elderly_profiles', ['user_id' => $userId]) !== null) {
        $bump('elderly_profiles', 'skipped');
    } else {
        seedAnalyticsInsert($pdo, 'elderly_profiles', [
            'user_id' => $userId,
            'address' => $person['address'],
            'latitude' => $person['lat'],
            'longitude' => $person['lon'],
            'region_code' => $person['region'],
            'birth_year' => $person['birth_year'],
            'mobility_notes' => CryptoService::encrypt($person['mobility']),
            'emergency_contact' => $person['emergency'],
        ]);
        $bump('elderly_profiles', 'inserted');
    }
}

// ---------------------------------------------------------------------------
// Volunteers with different ratings, points, radii and verification states.
// ---------------------------------------------------------------------------
$volunteerSeed = [
    [
        'phone' => '+375291300101', 'name' => 'Дарья Сергеевна Кузнецова', 'region' => 'MINSK_CITY',
        'lat' => 53.9120, 'lon' => 27.5750, 'radius' => 6.0, 'rating' => 4.9, 'points' => 340,
        'completed' => 24, 'is_verified' => 1, 'verification' => 'VERIFIED',
        'skills' => 'автомобиль, покупка продуктов, сопровождение', 'provider' => 'MSI_RB',
        'passport' => 'MP****3471', 'police' => 'CLEAN', 'created_at' => '2025-11-16 09:30:00',
    ],
    [
        'phone' => '+375291300102', 'name' => 'Игорь Валентинович Савицкий', 'region' => 'MINSK_CITY',
        'lat' => 53.9000, 'lon' => 27.5500, 'radius' => 5.0, 'rating' => 4.6, 'points' => 150,
        'completed' => 9, 'is_verified' => 1, 'verification' => 'VERIFIED',
        'skills' => 'мелкий ремонт, помощь с телефоном', 'provider' => 'MSI_RB',
        'passport' => 'MP****1286', 'police' => 'CLEAN', 'created_at' => '2026-02-03 17:10:00',
    ],
    [
        'phone' => '+375291300201', 'name' => 'Иван Николаевич Мельник', 'region' => 'BREST',
        'lat' => 52.0960, 'lon' => 23.7400, 'radius' => 8.0, 'rating' => 4.7, 'points' => 210,
        'completed' => 15, 'is_verified' => 1, 'verification' => 'VERIFIED',
        'skills' => 'аптека, покупки, сопровождение', 'provider' => 'MSI_RB',
        'passport' => 'MP****5520', 'police' => 'CLEAN', 'created_at' => '2025-12-08 11:25:00',
    ],
    [
        'phone' => '+375291300202', 'name' => 'Оксана Петровна Литвинова', 'region' => 'BREST',
        'lat' => 52.0890, 'lon' => 23.7210, 'radius' => 6.0, 'rating' => 4.9, 'points' => 300,
        'completed' => 21, 'is_verified' => 1, 'verification' => 'VERIFIED',
        'skills' => 'автомобиль, бытовая помощь, аптека', 'provider' => 'MSI_RB',
        'passport' => 'MP****8134', 'police' => 'CLEAN', 'created_at' => '2026-01-12 08:45:00',
    ],
    [
        'phone' => '+375291300203', 'name' => 'Виктория Олеговна Станкевич', 'region' => 'BREST',
        'lat' => 52.1000, 'lon' => 23.7200, 'radius' => 5.0, 'rating' => 3.2, 'points' => 70,
        'completed' => 5, 'is_verified' => 0, 'verification' => 'REHABILITATION',
        'skills' => 'покупки, общение', 'provider' => 'MSI_RB',
        'passport' => 'MP****9072', 'police' => 'PENDING', 'created_at' => '2026-03-19 14:20:00',
        'restricted' => 1, 'restriction_reason' => 'Низкий рейтинг: требуется реабилитация и проверка координатора.',
    ],
    [
        'phone' => '+375291300301', 'name' => 'Ольга Викторовна Крылова', 'region' => 'VITEBSK',
        'lat' => 55.1880, 'lon' => 30.2100, 'radius' => 4.0, 'rating' => 5.0, 'points' => 120,
        'completed' => 8, 'is_verified' => 1, 'verification' => 'VERIFIED',
        'skills' => 'сопровождение, общение, покупки', 'provider' => 'MSI_RB',
        'passport' => 'MP****2249', 'police' => 'CLEAN', 'created_at' => '2026-04-02 10:00:00',
    ],
    [
        'phone' => '+375291300302', 'name' => 'Денис Александрович Прохоров', 'region' => 'VITEBSK',
        'lat' => 55.1950, 'lon' => 30.1950, 'radius' => 12.0, 'rating' => 4.4, 'points' => 85,
        'completed' => 6, 'is_verified' => 1, 'verification' => 'VERIFIED',
        'skills' => 'компьютеры, оплата ЖКХ, ремонт', 'provider' => 'MSI_RB',
        'passport' => 'MP****6198', 'police' => 'CLEAN', 'created_at' => '2026-05-14 16:40:00',
    ],
    [
        'phone' => '+375291300401', 'name' => 'Максим Андреевич Зайцев', 'region' => 'GOMEL',
        'lat' => 52.4300, 'lon' => 30.9700, 'radius' => 10.0, 'rating' => 4.3, 'points' => 95,
        'completed' => 6, 'is_verified' => 1, 'verification' => 'VERIFIED',
        'skills' => 'автомобиль, покупки, бытовая помощь', 'provider' => 'MSI_RB',
        'passport' => 'MP****4715', 'police' => 'CLEAN', 'created_at' => '2026-02-17 12:15:00',
    ],
    [
        'phone' => '+375291300402', 'name' => 'Алина Сергеевна Гончарова', 'region' => 'GOMEL',
        'lat' => 52.4410, 'lon' => 30.9860, 'radius' => 7.0, 'rating' => 4.8, 'points' => 260,
        'completed' => 18, 'is_verified' => 1, 'verification' => 'VERIFIED',
        'skills' => 'общение, покупки, сопровождение', 'provider' => 'MSI_RB',
        'passport' => 'MP****7360', 'police' => 'CLEAN', 'created_at' => '2025-12-22 09:55:00',
    ],
    [
        'phone' => '+375291300501', 'name' => 'Наталья Игоревна Пашкевич', 'region' => 'GRODNO',
        'lat' => 53.6700, 'lon' => 23.8200, 'radius' => 5.0, 'rating' => 4.8, 'points' => 275,
        'completed' => 19, 'is_verified' => 1, 'verification' => 'VERIFIED',
        'skills' => 'сопровождение, банк, общение', 'provider' => 'MSI_RB',
        'passport' => 'MP****1842', 'police' => 'CLEAN', 'created_at' => '2025-11-29 13:05:00',
    ],
    [
        'phone' => '+375291300502', 'name' => 'Артур Мечиславович Ясюкевич', 'region' => 'GRODNO',
        'lat' => 53.6850, 'lon' => 23.8400, 'radius' => 9.0, 'rating' => 4.5, 'points' => 130,
        'completed' => 7, 'is_verified' => 1, 'verification' => 'VERIFIED',
        'skills' => 'автомобиль, ремонт, покупки', 'provider' => 'MSI_RB',
        'passport' => 'MP****2647', 'police' => 'CLEAN', 'created_at' => '2026-03-11 15:30:00',
    ],
    [
        'phone' => '+375291300601', 'name' => 'Артём Игоревич Никитин', 'region' => 'MOGILEV',
        'lat' => 53.9020, 'lon' => 30.3350, 'radius' => 8.0, 'rating' => 4.5, 'points' => 160,
        'completed' => 11, 'is_verified' => 1, 'verification' => 'VERIFIED',
        'skills' => 'телефоны, интернет, бытовая техника', 'provider' => 'MSI_RB',
        'passport' => 'MP****3921', 'police' => 'CLEAN', 'created_at' => '2026-01-26 11:45:00',
    ],
    [
        'phone' => '+375291300602', 'name' => 'Марина Леонидовна Фролова', 'region' => 'MOGILEV',
        'lat' => 53.9100, 'lon' => 30.3450, 'radius' => 6.0, 'rating' => 4.7, 'points' => 190,
        'completed' => 13, 'is_verified' => 1, 'verification' => 'VERIFIED',
        'skills' => 'покупки, аптека, общение', 'provider' => 'MSI_RB',
        'passport' => 'MP****8053', 'police' => 'CLEAN', 'created_at' => '2025-12-30 10:25:00',
    ],
    [
        'phone' => '+375291300603', 'name' => 'Сергей Леонидович Бондарь', 'region' => 'MOGILEV',
        'lat' => 53.8980, 'lon' => 30.3350, 'radius' => 5.0, 'rating' => 5.0, 'points' => 0,
        'completed' => 0, 'is_verified' => 0, 'verification' => 'PENDING',
        'skills' => 'покупки, помощь по дому', 'provider' => null,
        'passport' => null, 'police' => 'NOT_SUBMITTED', 'created_at' => '2026-11-28 18:10:00',
        'birth_date' => '2009-05-20',
    ],
    [
        'phone' => '+375291300701', 'name' => 'Анна Валерьевна Ковалёва', 'region' => 'MINSK_OBLAST',
        'lat' => 54.2250, 'lon' => 28.5100, 'radius' => 15.0, 'rating' => 4.9, 'points' => 230,
        'completed' => 16, 'is_verified' => 1, 'verification' => 'VERIFIED',
        'skills' => 'автомобиль, покупки, сопровождение', 'provider' => 'MSI_RB',
        'passport' => 'MP****5478', 'police' => 'CLEAN', 'created_at' => '2026-02-08 09:20:00',
    ],
    [
        'phone' => '+375291300702', 'name' => 'Дмитрий Сергеевич Русаков', 'region' => 'MINSK_OBLAST',
        'lat' => 52.7920, 'lon' => 27.5350, 'radius' => 10.0, 'rating' => 4.2, 'points' => 75,
        'completed' => 5, 'is_verified' => 1, 'verification' => 'VERIFIED',
        'skills' => 'сопровождение, бытовая помощь', 'provider' => 'MSI_RB',
        'passport' => 'MP****9631', 'police' => 'CLEAN', 'created_at' => '2026-06-15 14:35:00',
    ],
    [
        'phone' => '+375291300703', 'name' => 'Екатерина Павловна Сидорова', 'region' => 'MINSK_OBLAST',
        'lat' => 54.2300, 'lon' => 28.5000, 'radius' => 7.0, 'rating' => 4.6, 'points' => 40,
        'completed' => 2, 'is_verified' => 0, 'verification' => 'PENDING',
        'skills' => 'покупки, общение', 'provider' => null,
        'passport' => null, 'police' => 'NOT_SUBMITTED', 'created_at' => '2026-10-19 16:50:00',
    ],
    [
        'phone' => '+375291300801', 'name' => 'Андрей Викторович Гурский', 'region' => 'MINSK_CITY',
        'lat' => 53.9200, 'lon' => 27.6000, 'radius' => 3.0, 'rating' => 3.8, 'points' => 60,
        'completed' => 4, 'is_verified' => -1, 'verification' => 'REJECTED',
        'skills' => 'покупки', 'provider' => 'MSI_RB',
        'passport' => 'MP****3319', 'police' => 'NOT_SUBMITTED', 'created_at' => '2026-09-03 12:05:00',
    ],
];

$volunteerIds = [];
foreach ($volunteerSeed as $person) {
    $user = seedAnalyticsFetch($pdo, 'users', ['phone' => $person['phone']]);
    if ($user !== null) {
        if ((string)$user['name'] !== (string)$person['name']) {
            throw new RuntimeException("Phone {$person['phone']} already belongs to another user");
        }
        $userId = (int)$user['id'];
        $bump('users', 'skipped');
    } else {
        $userId = seedAnalyticsInsert($pdo, 'users', [
            'role_id' => $roleIds['volunteer'],
            'phone' => $person['phone'],
            'name' => $person['name'],
            'password_hash' => $passwordHash,
            'token_version' => 1,
            'region_code' => $person['region'],
            'created_at' => $person['created_at'],
        ]);
        $bump('users', 'inserted');
    }
    $volunteerIds[$person['phone']] = $userId;

    $existingVolunteerProfile = seedAnalyticsFetch($pdo, 'volunteer_profiles', ['user_id' => $userId]);
    if ($existingVolunteerProfile !== null) {
        if (empty($existingVolunteerProfile['birth_date'])) {
            $birthStmt = $pdo->prepare('UPDATE volunteer_profiles SET birth_date = :birth_date WHERE user_id = :user_id');
            $birthStmt->execute([
                'birth_date' => $person['birth_date'] ?? '1990-01-01',
                'user_id' => $userId,
            ]);
        }
        $bump('volunteer_profiles', 'skipped');
        continue;
    }

    seedAnalyticsInsert($pdo, 'volunteer_profiles', [
        'user_id' => $userId,
        'is_verified' => (int)$person['is_verified'],
        'rating' => $person['rating'],
        'points' => $person['points'],
        'latitude' => $person['lat'],
        'longitude' => $person['lon'],
        'region_code' => $person['region'],
        'radius_km' => $person['radius'],
        'birth_date' => $person['birth_date'] ?? '1990-01-01',
        'skills' => $person['skills'],
        'completed_tasks_count' => $person['completed'],
        'verification_status' => $person['verification'],
        'id_provider' => $person['provider'],
        'id_provider_user_id' => $person['provider'] !== null ? 'PN-' . substr(hash('sha256', $person['phone']), 0, 12) : null,
        'passport_masked' => $person['passport'],
        'police_clearance_status' => $person['police'],
        'is_restricted' => (int)($person['restricted'] ?? 0),
        'restriction_reason' => $person['restriction_reason'] ?? null,
        'restricted_at' => !empty($person['restricted']) ? '2026-10-22 09:50:00' : null,
    ]);
    $bump('volunteer_profiles', 'inserted');
}

// ---------------------------------------------------------------------------
// Coordinators in different regions.
// ---------------------------------------------------------------------------
$coordinatorSeed = [
    [
        'phone' => '+375291400101', 'name' => 'Ирина Анатольевна Бельская', 'region' => 'BREST',
        'created_at' => '2025-09-12 09:00:00',
    ],
    [
        'phone' => '+375291400201', 'name' => 'Дмитрий Олегович Хомченко', 'region' => 'GOMEL',
        'created_at' => '2025-10-03 11:30:00',
    ],
    [
        'phone' => '+375291400301', 'name' => 'Наталья Владимировна Симонова', 'region' => 'MINSK_OBLAST',
        'created_at' => '2025-11-21 14:10:00',
    ],
];

$coordinatorIds = [];
foreach ($coordinatorSeed as $person) {
    $user = seedAnalyticsFetch($pdo, 'users', ['phone' => $person['phone']]);
    if ($user !== null) {
        if ((string)$user['name'] !== (string)$person['name']) {
            throw new RuntimeException("Phone {$person['phone']} already belongs to another user");
        }
        $userId = (int)$user['id'];
        $bump('users', 'skipped');
    } else {
        $userId = seedAnalyticsInsert($pdo, 'users', [
            'role_id' => $roleIds['coordinator'],
            'phone' => $person['phone'],
            'name' => $person['name'],
            'password_hash' => $passwordHash,
            'token_version' => 1,
            'region_code' => $person['region'],
            'created_at' => $person['created_at'],
        ]);
        $bump('users', 'inserted');
    }
    $coordinatorIds[$person['region']] = $userId;
}

$coordinatorForRegion = static function (string $region) use ($coordinatorIds, $seedCoordinatorId, $adminId): ?int {
    if (isset($coordinatorIds[$region])) {
        return $coordinatorIds[$region];
    }
    if ($region === 'MINSK_CITY' && $seedCoordinatorId !== null) {
        return $seedCoordinatorId;
    }
    return $adminId;
};

// ---------------------------------------------------------------------------
// Help requests in every status, spread across all regions and categories.
// ---------------------------------------------------------------------------
$requests = [
    // Open requests.
    [
        'key' => 'open_minsk_groceries', 'elderly_phone' => '+375291200101', 'category' => 'groceries',
        'region' => 'MINSK_CITY', 'title' => 'Купить продукты к выходным',
        'description' => 'Нужны хлеб, молоко, творог, яблоки и куриное филе. Список оставлю на кухне, деньги отдам наличными.',
        'purchase_list' => 'Хлеб, молоко 1 л, творог, яблоки, куриное филе',
        'purchase_budget' => 35.00, 'receipt_required' => 1,
        'address' => 'г. Минск, ул. Немига, 18, кв. 7', 'lat' => 53.9045, 'lon' => 27.5600,
        'secret' => 'Ромашка', 'status' => 'open', 'created_at' => '2026-12-04 09:10:00',
    ],
    [
        'key' => 'open_brest_pharmacy', 'elderly_phone' => '+375291200201', 'category' => 'pharmacy',
        'region' => 'BREST', 'title' => 'Получить лекарства по рецепту',
        'description' => 'Рецепт на капли от давления и обезболивающее. Аптека находится рядом с площадью Ленина.',
        'address' => 'г. Брест, ул. Гоголя, 34, кв. 12', 'lat' => 52.0930, 'lon' => 23.7100,
        'secret' => 'Берёза', 'status' => 'open', 'created_at' => '2026-12-05 11:25:00',
    ],
    [
        'key' => 'open_vitebsk_household', 'elderly_phone' => '+375291200301', 'category' => 'household',
        'region' => 'VITEBSK', 'title' => 'Заменить лампочку и вынести мусор',
        'description' => 'В коридоре перегорела лампочка, нужна помощь с заменой. Мусор тяжёлый, самой не донести.',
        'address' => 'г. Витебск, ул. Ленина, 42, кв. 8', 'lat' => 55.1900, 'lon' => 30.2000,
        'secret' => 'Сирень', 'status' => 'open', 'created_at' => '2026-12-05 08:40:00',
    ],
    [
        'key' => 'open_gomel_escort', 'elderly_phone' => '+375291200401', 'category' => 'escort',
        'region' => 'GOMEL', 'title' => 'Сопроводить в поликлинику',
        'description' => 'Нужно сопровождение к терапевту в поликлинику №2 во вторник к 10:00.',
        'address' => 'г. Гомель, ул. Советская, 21, кв. 3', 'lat' => 52.4350, 'lon' => 30.9800,
        'secret' => 'Солнце', 'status' => 'open', 'created_at' => '2026-12-02 16:15:00',
    ],
    [
        'key' => 'open_grodno_chat', 'elderly_phone' => '+375291200501', 'category' => 'chat',
        'region' => 'GRODNO', 'title' => 'Навестить и поговорить за чаем',
        'description' => 'Одиноко, хочется пообщаться и вместе посмотреть старые фотографии.',
        'address' => 'г. Гродно, ул. Ожешко, 27, кв. 6', 'lat' => 53.6800, 'lon' => 23.8300,
        'secret' => 'Рябина', 'status' => 'open', 'created_at' => '2026-12-01 18:00:00',
    ],
    [
        'key' => 'open_mogilev_tech', 'elderly_phone' => '+375291200601', 'category' => 'tech',
        'region' => 'MOGILEV', 'title' => 'Настроить смартфон для видеозвонков',
        'description' => 'Дочь установила WhatsApp, не получается позвонить внукам. Нужно показать, как включить камеру.',
        'address' => 'г. Могилёв, пр-т Мира, 33, кв. 21', 'lat' => 53.9050, 'lon' => 30.3400,
        'secret' => 'Клён', 'status' => 'open', 'created_at' => '2026-12-04 13:30:00',
    ],
    [
        'key' => 'open_oblast_groceries', 'elderly_phone' => '+375291200701', 'category' => 'groceries',
        'region' => 'MINSK_OBLAST', 'title' => 'Привезти продукты из магазина',
        'description' => 'Кефир, хлеб, гречка, сахар и бананы. Оплата наличными, чек не нужен.',
        'address' => 'г. Борисов, ул. Гагарина, 15, кв. 9', 'lat' => 54.2280, 'lon' => 28.5050,
        'secret' => 'Поле', 'status' => 'open', 'created_at' => '2026-12-05 09:50:00',
    ],
    [
        'key' => 'open_minsk_pharmacy', 'elderly_phone' => '+375291200103', 'category' => 'pharmacy',
        'region' => 'MINSK_CITY', 'title' => 'Купить лекарства от давления',
        'description' => 'Закончился эналаприл. Нужно забрать рецепт из поликлиники и купить лекарство в аптеке.',
        'address' => 'г. Минск, ул. Кальварийская, 9, кв. 15', 'lat' => 53.9100, 'lon' => 27.5300,
        'secret' => 'Ландыш', 'status' => 'open', 'created_at' => '2026-12-06 08:20:00',
    ],

    // In-progress requests; assigned_at is relative to script start so the
    // watchdog status stays sensible whenever the demo is loaded.
    [
        'key' => 'progress_minsk_cleaning', 'elderly_phone' => '+375291200102', 'category' => 'household',
        'region' => 'MINSK_CITY', 'title' => 'Помочь с уборкой после ремонта',
        'description' => 'Нужно помочь вымыть полы и вынести коробки после ремонта. Всё убрано в коридоре.',
        'address' => 'г. Минск, ул. Богдановича, 72, кв. 31', 'lat' => 53.9300, 'lon' => 27.5700,
        'secret' => 'Ветер', 'status' => 'in_progress', 'volunteer_phone' => '+375291300101',
        'created_at' => $ago(70), 'assigned_at' => $ago(35), 'is_overdue' => 0,
        'chat' => [
            ['sender' => 'elderly', 'text' => 'Добрый день! Подскажите, вы уже выехали?', 'minutes_after' => 5],
            ['sender' => 'volunteer', 'text' => 'Здравствуйте! Да, еду, буду через 15 минут.', 'minutes_after' => 10],
            ['sender' => 'elderly', 'text' => 'Хорошо, спасибо. Домофон 24, квартира 31.', 'minutes_after' => 14],
            ['sender' => 'volunteer', 'text' => 'Поняла, до встречи.', 'minutes_after' => 16],
        ],
    ],
    [
        'key' => 'progress_brest_pharmacy', 'elderly_phone' => '+375291200202', 'category' => 'pharmacy',
        'region' => 'BREST', 'title' => 'Срочно купить лекарства',
        'description' => 'Рецепт на антибиотик и жаропонижающее. Аптека на Московской работает до 21:00.',
        'address' => 'г. Брест, ул. Московская, 68, кв. 5', 'lat' => 52.1020, 'lon' => 23.7500,
        'secret' => 'Дуб', 'status' => 'in_progress', 'volunteer_phone' => '+375291300201',
        'created_at' => $ago(330), 'assigned_at' => $ago(260), 'is_overdue' => 1, 'failed_attempts' => 2,
        'chat' => [
            ['sender' => 'elderly', 'text' => 'Здравствуйте, лекарства очень нужны сегодня.', 'minutes_after' => 3],
            ['sender' => 'volunteer', 'text' => 'Уже в аптеке, уточняю наличие.', 'minutes_after' => 25],
            ['sender' => 'elderly', 'text' => 'Спасибо большое!', 'minutes_after' => 52],
        ],
    ],
    [
        'key' => 'progress_vitebsk_utilities', 'elderly_phone' => '+375291200301', 'category' => 'tech',
        'region' => 'VITEBSK', 'title' => 'Помочь оплатить ЖКХ через ЕРИП',
        'description' => 'Не получается оплатить квитанцию через телефон, нужна помощь с приложением.',
        'address' => 'г. Витебск, ул. Ленина, 42, кв. 8', 'lat' => 55.1900, 'lon' => 30.2000,
        'secret' => 'Ласточка', 'status' => 'in_progress', 'volunteer_phone' => '+375291300302',
        'created_at' => $ago(140), 'assigned_at' => $ago(95), 'is_overdue' => 0,
        'chat' => [
            ['sender' => 'elderly', 'text' => 'Сможете помочь с квитанцией?', 'minutes_after' => 2],
            ['sender' => 'volunteer', 'text' => 'Да, подойду после обеда, возьму телефон с собой.', 'minutes_after' => 9],
        ],
    ],
    [
        'key' => 'progress_gomel_groceries', 'elderly_phone' => '+375291200402', 'category' => 'groceries',
        'region' => 'GOMEL', 'title' => 'Купить продукты на неделю',
        'description' => 'Список на холодильнике: кефир, хлеб, картофель, лук и куриные яйца.',
        'address' => 'г. Гомель, ул. Барыкина, 97, кв. 19', 'lat' => 52.4210, 'lon' => 30.9600,
        'secret' => 'Тополь', 'status' => 'in_progress', 'volunteer_phone' => '+375291300402',
        'created_at' => $ago(470), 'assigned_at' => $ago(400), 'is_overdue' => 1,
        'chat' => [
            ['sender' => 'volunteer', 'text' => 'Купила продукты, иду к вам.', 'minutes_after' => 90],
            ['sender' => 'elderly', 'text' => 'Спасибо, жду.', 'minutes_after' => 95],
        ],
    ],
    [
        'key' => 'progress_oblast_escort', 'elderly_phone' => '+375291200702', 'category' => 'escort',
        'region' => 'MINSK_OBLAST', 'title' => 'Сопроводить на приём к кардиологу',
        'description' => 'Нужно сопровождение в поликлинику в среду, помочь с гардеробом и очередью.',
        'address' => 'г. Солигорск, ул. Молодёжи, 4, кв. 22', 'lat' => 52.7900, 'lon' => 27.5400,
        'secret' => 'Озеро', 'status' => 'in_progress', 'volunteer_phone' => '+375291300702',
        'created_at' => $ago(50), 'assigned_at' => $ago(20), 'is_overdue' => 0,
        'chat' => [
            ['sender' => 'volunteer', 'text' => 'Добрый день! Я рядом, поднимаюсь.', 'minutes_after' => 5],
            ['sender' => 'elderly', 'text' => 'Жду, спасибо.', 'minutes_after' => 8],
        ],
    ],

    // Completed requests with ratings and explicit completion methods.
    [
        'key' => 'done_minsk_groceries', 'elderly_phone' => '+375291200103', 'category' => 'groceries',
        'region' => 'MINSK_CITY', 'title' => 'Продукты и лекарства к празднику',
        'description' => 'Нужно купить продукты по списку и забрать лекарства в аптеке рядом с домом.',
        'purchase_list' => 'Сметана, сыр, яйца, яблоки, лекарства по рецепту',
        'purchase_budget' => 40.00, 'receipt_required' => 1,
        'purchase_spent' => 38.40, 'receipt_confirmed' => 1,
        'address' => 'г. Минск, ул. Кальварийская, 9, кв. 15', 'lat' => 53.9100, 'lon' => 27.5300,
        'secret' => 'Подснежник', 'status' => 'completed', 'volunteer_phone' => '+375291300101',
        'created_at' => '2026-11-10 10:00:00', 'assigned_at' => '2026-11-10 10:15:00',
        'completed_at' => '2026-11-10 11:40:00', 'completion_method' => 'gps',
        'completed_lat' => 53.9104, 'completed_lon' => 27.5292,
        'rating_score' => 5, 'rated_at' => '2026-11-11 09:30:00',
        'feedback' => 'Всё куплено по списку, подопечная очень довольна.',
        'chat' => [
            ['sender' => 'elderly', 'text' => 'Не забудьте, пожалуйста, про сметану.', 'minutes_after' => 2],
            ['sender' => 'volunteer', 'text' => 'Конечно, всё куплю по списку.', 'minutes_after' => 6],
            ['sender' => 'volunteer', 'text' => 'Я у подъезда, поднимаюсь.', 'minutes_after' => 70],
            ['sender' => 'elderly', 'text' => 'Спасибо, открываю.', 'minutes_after' => 73],
        ],
    ],
    [
        'key' => 'done_brest_pharmacy', 'elderly_phone' => '+375291200202', 'category' => 'pharmacy',
        'region' => 'BREST', 'title' => 'Забрать лекарства из аптеки',
        'description' => 'Рецепт лежит на столе. Нужно получить лекарства и принести чек.',
        'address' => 'г. Брест, ул. Московская, 68, кв. 5', 'lat' => 52.1020, 'lon' => 23.7500,
        'secret' => 'Ветерок', 'status' => 'completed', 'volunteer_phone' => '+375291300202',
        'created_at' => '2026-10-07 09:00:00', 'assigned_at' => '2026-10-07 09:10:00',
        'completed_at' => '2026-10-07 10:20:00', 'completion_method' => 'secret_word',
        'rating_score' => 4, 'rated_at' => '2026-10-08 12:10:00',
        'feedback' => 'Рецепт приняли, лекарства переданы лично.',
        'chat' => [
            ['sender' => 'elderly', 'text' => 'Рецепт лежит на столе, аптека у площади.', 'minutes_after' => 1],
            ['sender' => 'volunteer', 'text' => 'Поняла, беру рецепт и иду.', 'minutes_after' => 4],
            ['sender' => 'volunteer', 'text' => 'Всё купила, возвращаюсь.', 'minutes_after' => 55],
        ],
    ],
    [
        'key' => 'done_vitebsk_escort', 'elderly_phone' => '+375291200301', 'category' => 'escort',
        'region' => 'VITEBSK', 'title' => 'Сопровождение в поликлинику',
        'description' => 'Нужно сопроводить к врачу и помочь дойти до кабинета на втором этаже.',
        'address' => 'г. Витебск, ул. Ленина, 42, кв. 8', 'lat' => 55.1900, 'lon' => 30.2000,
        'secret' => 'Сирень', 'status' => 'completed', 'volunteer_phone' => '+375291300301',
        'created_at' => '2026-09-12 08:00:00', 'assigned_at' => '2026-09-12 08:20:00',
        'completed_at' => '2026-09-12 12:30:00', 'completion_method' => 'gps',
        'completed_lat' => 55.1903, 'completed_lon' => 30.2004,
        'rating_score' => 5, 'rated_at' => '2026-09-13 10:00:00',
        'feedback' => 'Довели до кабинета, обратно вернулись на такси.',
        'chat' => [
            ['sender' => 'volunteer', 'text' => 'Здравствуйте, буду у вас в 9:30.', 'minutes_after' => 3],
            ['sender' => 'elderly', 'text' => 'Хорошо, жду. Поликлиника рядом.', 'minutes_after' => 8],
        ],
    ],
    [
        'key' => 'done_gomel_chat', 'elderly_phone' => '+375291200401', 'category' => 'chat',
        'region' => 'GOMEL', 'title' => 'Поговорить и вместе попить чаю',
        'description' => 'Хочется немного общения и помочь разобраться с фотографиями в телефоне.',
        'address' => 'г. Гомель, ул. Советская, 21, кв. 3', 'lat' => 52.4350, 'lon' => 30.9800,
        'secret' => 'Ромашка', 'status' => 'completed', 'volunteer_phone' => '+375291300402',
        'created_at' => '2026-08-21 16:00:00', 'assigned_at' => '2026-08-21 16:10:00',
        'completed_at' => '2026-08-21 18:00:00', 'completion_method' => 'secret_word',
        'rating_score' => 4, 'rated_at' => '2026-08-22 11:20:00',
        'feedback' => 'Душевно пообщались, Елена Алексеевна угостила чаем.',
        'chat' => [
            ['sender' => 'elderly', 'text' => 'Спасибо, что согласились поговорить.', 'minutes_after' => 4],
            ['sender' => 'volunteer', 'text' => 'Мне очень приятно, скоро буду.', 'minutes_after' => 12],
        ],
    ],
    [
        'key' => 'done_grodno_escort', 'elderly_phone' => '+375291200501', 'category' => 'escort',
        'region' => 'GRODNO', 'title' => 'Сопроводить в отделение банка',
        'description' => 'Нужна помощь с талоном и заполнением платёжного поручения.',
        'address' => 'г. Гродно, ул. Ожешко, 27, кв. 6', 'lat' => 53.6800, 'lon' => 23.8300,
        'secret' => 'Рябина', 'status' => 'completed', 'volunteer_phone' => '+375291300501',
        'created_at' => '2026-07-14 10:00:00', 'assigned_at' => '2026-07-14 10:15:00',
        'completed_at' => '2026-07-14 12:10:00', 'completion_method' => 'gps',
        'completed_lat' => 53.6803, 'completed_lon' => 23.8302,
        'rating_score' => 5, 'rated_at' => '2026-07-15 09:10:00',
        'feedback' => 'Помогла с талоном и заполнением платёжного поручения.',
        'chat' => [
            ['sender' => 'elderly', 'text' => 'Вы сможете проводить меня к банку?', 'minutes_after' => 2],
            ['sender' => 'volunteer', 'text' => 'Да, встретимся у подъезда в 11.', 'minutes_after' => 7],
        ],
    ],
    [
        'key' => 'done_mogilev_tech', 'elderly_phone' => '+375291200601', 'category' => 'tech',
        'region' => 'MOGILEV', 'title' => 'Настроить видеозвонки внукам',
        'description' => 'Не получается включить камеру в WhatsApp, нужна помощь с настройками.',
        'address' => 'г. Могилёв, пр-т Мира, 33, кв. 21', 'lat' => 53.9050, 'lon' => 30.3400,
        'secret' => 'Клён', 'status' => 'completed', 'volunteer_phone' => '+375291300601',
        'created_at' => '2026-11-05 14:00:00', 'assigned_at' => '2026-11-05 14:10:00',
        'completed_at' => '2026-11-05 15:05:00', 'completion_method' => 'gps',
        'completed_lat' => 53.9052, 'completed_lon' => 30.3403,
        'rating_score' => 5, 'rated_at' => '2026-11-06 10:15:00',
        'feedback' => 'Установили обновление, проверили камеру и звук.',
        'chat' => [
            ['sender' => 'elderly', 'text' => 'Не получается включить видеозвонок.', 'minutes_after' => 5],
            ['sender' => 'volunteer', 'text' => 'Сейчас подойду и всё настроим.', 'minutes_after' => 11],
        ],
    ],
    [
        'key' => 'done_oblast_groceries', 'elderly_phone' => '+375291200701', 'category' => 'groceries',
        'region' => 'MINSK_OBLAST', 'title' => 'Купить продукты и средства гигиены',
        'description' => 'Нужны продукты по списку и мыло. Помогите, пожалуйста, донести сумки до квартиры.',
        'address' => 'г. Борисов, ул. Гагарина, 15, кв. 9', 'lat' => 54.2280, 'lon' => 28.5050,
        'secret' => 'Поле', 'status' => 'completed', 'volunteer_phone' => '+375291300701',
        'created_at' => '2026-06-18 09:00:00', 'assigned_at' => '2026-06-18 09:20:00',
        'completed_at' => '2026-06-18 11:00:00', 'completion_method' => 'gps',
        'completed_lat' => 54.2284, 'completed_lon' => 28.5053,
        'rating_score' => 4, 'rated_at' => '2026-06-19 08:40:00',
        'feedback' => 'Всё привезла, помогла разложить продукты.',
        'chat' => [
            ['sender' => 'elderly', 'text' => 'Не забудьте про гречку и сахар.', 'minutes_after' => 1],
            ['sender' => 'volunteer', 'text' => 'Записала, уже в магазине.', 'minutes_after' => 15],
            ['sender' => 'elderly', 'text' => 'Спасибо!', 'minutes_after' => 80],
        ],
    ],

    // Cancelled requests, including one cancelled after assignment.
    [
        'key' => 'cancel_brest_tv', 'elderly_phone' => '+375291200201', 'category' => 'tech',
        'region' => 'BREST', 'title' => 'Помочь настроить телевизор',
        'description' => 'Хотела подключить новый телевизор, но вопрос решил сын.',
        'address' => 'г. Брест, ул. Гоголя, 34, кв. 12', 'lat' => 52.0930, 'lon' => 23.7100,
        'secret' => 'Берёза', 'status' => 'cancelled', 'created_at' => '2026-10-18 12:00:00',
    ],
    [
        'key' => 'cancel_gomel_delivery', 'elderly_phone' => '+375291200402', 'category' => 'groceries',
        'region' => 'GOMEL', 'title' => 'Заказать продукты с доставкой',
        'description' => 'Оформляли доставку, но затем отменили: помогли соседи.',
        'address' => 'г. Гомель, ул. Барыкина, 97, кв. 19', 'lat' => 52.4210, 'lon' => 30.9600,
        'secret' => 'Тополь', 'status' => 'cancelled', 'volunteer_phone' => '+375291300401',
        'created_at' => '2026-11-02 09:00:00', 'assigned_at' => '2026-11-02 09:15:00',
    ],
    [
        'key' => 'cancel_oblast_pharmacy', 'elderly_phone' => '+375291200702', 'category' => 'pharmacy',
        'region' => 'MINSK_OBLAST', 'title' => 'Заказать лекарства с доставкой',
        'description' => 'Заказ отменён после консультации с врачом: рецепт изменился.',
        'address' => 'г. Солигорск, ул. Молодёжи, 4, кв. 22', 'lat' => 52.7900, 'lon' => 27.5400,
        'secret' => 'Озеро', 'status' => 'cancelled', 'created_at' => '2026-11-21 11:30:00',
    ],
];

$requestIds = [];
foreach ($requests as $request) {
    $elderlyId = $elderlyIds[$request['elderly_phone']] ?? null;
    if ($elderlyId === null) {
        throw new RuntimeException("Unknown elderly phone {$request['elderly_phone']}");
    }

    $existing = seedAnalyticsFetch($pdo, 'help_requests', [
        'elderly_id' => $elderlyId,
        'title' => $request['title'],
    ]);
    if ($existing !== null) {
        if (($request['purchase_list'] ?? null) !== null && empty($existing['purchase_list'])) {
            $purchaseStmt = $pdo->prepare('
                UPDATE help_requests
                SET purchase_list = :purchase_list,
                    purchase_budget = :purchase_budget,
                    receipt_required = :receipt_required,
                    purchase_spent = :purchase_spent,
                    receipt_confirmed = :receipt_confirmed
                WHERE id = :id
            ');
            $purchaseStmt->execute([
                'purchase_list' => $request['purchase_list'],
                'purchase_budget' => $request['purchase_budget'] ?? null,
                'receipt_required' => (int)($request['receipt_required'] ?? 0),
                'purchase_spent' => $request['purchase_spent'] ?? null,
                'receipt_confirmed' => (int)($request['receipt_confirmed'] ?? 0),
                'id' => $existing['id'],
            ]);
        }
        $requestIds[$request['key']] = (int)$existing['id'];
        $bump('help_requests', 'skipped');
        continue;
    }

    $volunteerId = null;
    if (!empty($request['volunteer_phone'])) {
        $volunteerId = $volunteerIds[$request['volunteer_phone']] ?? null;
        if ($volunteerId === null) {
            throw new RuntimeException("Unknown volunteer phone {$request['volunteer_phone']}");
        }
    }

    $completedLat = $request['completed_lat'] ?? null;
    $completedLon = $request['completed_lon'] ?? null;
    $distanceToTarget = null;
    if ($completedLat !== null && $completedLon !== null) {
        $distanceToTarget = round(GeoMatchingService::calculateDistanceMeters(
            (float)$request['lat'],
            (float)$request['lon'],
            (float)$completedLat,
            (float)$completedLon
        ), 1);
    }

    $requestId = seedAnalyticsInsert($pdo, 'help_requests', [
        'elderly_id' => $elderlyId,
        'volunteer_id' => $volunteerId,
        'category_id' => $categoryIds[$request['category']],
        'title' => $request['title'],
        'description' => $request['description'],
        'purchase_list' => $request['purchase_list'] ?? null,
        'purchase_budget' => $request['purchase_budget'] ?? null,
        'receipt_required' => (int)($request['receipt_required'] ?? 0),
        'purchase_spent' => $request['purchase_spent'] ?? null,
        'receipt_confirmed' => (int)($request['receipt_confirmed'] ?? 0),
        'latitude' => $request['lat'],
        'longitude' => $request['lon'],
        'region_code' => $request['region'],
        'address' => $request['address'],
        'secret_code' => $request['secret'],
        'status' => $request['status'],
        'volunteer_feedback' => $request['feedback'] ?? null,
        'rating_score' => $request['rating_score'] ?? null,
        'rated_at' => $request['rated_at'] ?? null,
        'completed_lat' => $completedLat,
        'completed_lon' => $completedLon,
        'distance_to_target' => $distanceToTarget,
        'completion_method' => $request['completion_method'] ?? null,
        'is_overdue' => (int)($request['is_overdue'] ?? 0),
        'assigned_at' => $request['assigned_at'] ?? null,
        'failed_attempts' => (int)($request['failed_attempts'] ?? 0),
        'created_at' => $request['created_at'],
        'completed_at' => $request['completed_at'] ?? null,
    ]);

    $requestIds[$request['key']] = $requestId;
    $bump('help_requests', 'inserted');
}

// ---------------------------------------------------------------------------
// Candidate snapshots (calculated with the production matching service).
// ---------------------------------------------------------------------------
$candidatePool = $pdo->query(
    'SELECT u.id AS user_id, u.name, vp.latitude, vp.longitude, vp.radius_km, vp.rating, vp.points
     FROM volunteer_profiles vp
     JOIN users u ON u.id = vp.user_id
     WHERE vp.is_verified = 1'
)->fetchAll(PDO::FETCH_ASSOC);

foreach ($requests as $request) {
    $requestId = $requestIds[$request['key']] ?? null;
    if ($requestId === null) {
        continue;
    }

    $ranked = GeoMatchingService::rankVolunteers(
        ['latitude' => (float)$request['lat'], 'longitude' => (float)$request['lon']],
        $candidatePool,
        5.0
    );

    foreach (array_slice($ranked, 0, 3) as $candidate) {
        $candidateId = (int)$candidate['user_id'];
        if (seedAnalyticsFetch($pdo, 'request_candidates', [
            'request_id' => $requestId,
            'volunteer_id' => $candidateId,
        ]) !== null) {
            $bump('request_candidates', 'skipped');
            continue;
        }

        seedAnalyticsInsert($pdo, 'request_candidates', [
            'request_id' => $requestId,
            'volunteer_id' => $candidateId,
            'distance_km' => (float)$candidate['distance_km'],
            'distance_score' => (float)$candidate['distance_score'],
            'rating_score' => (float)$candidate['rating_score'],
            'karma_score' => (float)$candidate['karma_score'],
            'match_score' => (float)$candidate['match_score'],
            'created_at' => $request['created_at'],
        ]);
        $bump('request_candidates', 'inserted');
    }
}

// ---------------------------------------------------------------------------
// Chat messages for in-progress and completed requests.
// ---------------------------------------------------------------------------
foreach ($requests as $request) {
    if (empty($request['chat'])) {
        continue;
    }
    $requestId = $requestIds[$request['key']] ?? null;
    $elderlyId = $elderlyIds[$request['elderly_phone']] ?? null;
    $volunteerId = !empty($request['volunteer_phone']) ? ($volunteerIds[$request['volunteer_phone']] ?? null) : null;
    $baseTime = $request['assigned_at'] ?? null;

    if ($requestId === null || $elderlyId === null || $volunteerId === null || $baseTime === null) {
        continue;
    }

    $baseTimestamp = strtotime((string)$baseTime);
    if ($baseTimestamp === false) {
        continue;
    }

    foreach ($request['chat'] as $message) {
        $senderId = $message['sender'] === 'elderly' ? $elderlyId : $volunteerId;
        $text = (string)$message['text'];

        if (seedAnalyticsFetch($pdo, 'chat_messages', [
            'request_id' => $requestId,
            'sender_id' => $senderId,
            'message_text' => $text,
        ]) !== null) {
            $bump('chat_messages', 'skipped');
            continue;
        }

        seedAnalyticsInsert($pdo, 'chat_messages', [
            'request_id' => $requestId,
            'sender_id' => $senderId,
            'message_text' => $text,
            'is_read' => 1,
            'created_at' => date('Y-m-d H:i:s', $baseTimestamp + ((int)$message['minutes_after'] * 60)),
        ]);
        $bump('chat_messages', 'inserted');
    }
}

// ---------------------------------------------------------------------------
// SOS alerts: active, acknowledged and resolved.
// ---------------------------------------------------------------------------
$sosAlerts = [
    [
        'elderly_phone' => '+375291200101', 'lat' => 53.9045, 'lon' => 27.5600,
        'address' => 'г. Минск, ул. Немига, 18, кв. 7',
        'reason' => 'Срочно: давящая боль в груди, трудно дышать',
        'status' => 'ACTIVE', 'priority' => 0, 'emercom_ticket_id' => '112-2026-1206-001',
        'created_at' => $ago(12), 'resolved_at' => null,
    ],
    [
        'elderly_phone' => '+375291200601', 'lat' => 53.9050, 'lon' => 30.3400,
        'address' => 'г. Могилёв, пр-т Мира, 33, кв. 21',
        'reason' => 'Упал в ванной, не может самостоятельно встать',
        'status' => 'ACTIVE', 'priority' => 1, 'emercom_ticket_id' => '112-2026-1206-002',
        'created_at' => $ago(65), 'resolved_at' => null,
    ],
    [
        'elderly_phone' => '+375291200701', 'lat' => 54.2280, 'lon' => 28.5050,
        'address' => 'г. Борисов, ул. Гагарина, 15, кв. 9',
        'reason' => 'Соседка не может дозвониться, просит проверить самочувствие',
        'status' => 'ACKNOWLEDGED', 'priority' => 2, 'emercom_ticket_id' => null,
        'created_at' => $ago(35), 'resolved_at' => null,
    ],
    [
        'elderly_phone' => '+375291200401', 'lat' => 52.4350, 'lon' => 30.9800,
        'address' => 'г. Гомель, ул. Советская, 21, кв. 3',
        'reason' => 'Высокое давление, вызвала скорую помощь',
        'status' => 'RESOLVED', 'priority' => 0, 'emercom_ticket_id' => '112-2026-1120-014',
        'created_at' => '2026-11-20 03:15:00', 'resolved_at' => '2026-11-20 03:42:00',
    ],
    [
        'elderly_phone' => '+375291200201', 'lat' => 52.0930, 'lon' => 23.7100,
        'address' => 'г. Брест, ул. Гоголя, 34, кв. 12',
        'reason' => 'Упала на лестнице, потребовалась помощь соседей',
        'status' => 'RESOLVED', 'priority' => 1, 'emercom_ticket_id' => '112-2026-1005-009',
        'created_at' => '2026-10-05 17:40:00', 'resolved_at' => '2026-10-05 18:05:00',
    ],
    [
        'elderly_phone' => '+375291200301', 'lat' => 55.1900, 'lon' => 30.2000,
        'address' => 'г. Витебск, ул. Ленина, 42, кв. 8',
        'reason' => 'Стало плохо с давлением, приехала скорая',
        'status' => 'RESOLVED', 'priority' => 2, 'emercom_ticket_id' => '112-2026-0928-031',
        'created_at' => '2026-09-28 21:10:00', 'resolved_at' => '2026-09-28 21:35:00',
    ],
];

foreach ($sosAlerts as $alert) {
    $elderlyId = $elderlyIds[$alert['elderly_phone']] ?? null;
    if ($elderlyId === null) {
        continue;
    }
    if (seedAnalyticsFetch($pdo, 'sos_alerts', [
        'elderly_id' => $elderlyId,
        'reason' => $alert['reason'],
    ]) !== null) {
        $bump('sos_alerts', 'skipped');
        continue;
    }

    seedAnalyticsInsert($pdo, 'sos_alerts', [
        'elderly_id' => $elderlyId,
        'latitude' => $alert['lat'],
        'longitude' => $alert['lon'],
        'address' => $alert['address'],
        'reason' => $alert['reason'],
        'status' => $alert['status'],
        'priority' => $alert['priority'],
        'emercom_ticket_id' => $alert['emercom_ticket_id'],
        'created_at' => $alert['created_at'],
        'resolved_at' => $alert['resolved_at'],
    ]);
    $bump('sos_alerts', 'inserted');
}

// ---------------------------------------------------------------------------
// Fraud alerts, active and archived.
// ---------------------------------------------------------------------------
$fraudAlerts = [
    [
        'title' => 'Лже-сантехники в Бресте: платная проверка вентиляции',
        'description' => 'Неизвестные представляются работниками ЖЭСа и требуют оплату за проверку вентиляции на месте. Не открывайте дверь без удостоверения и звонка в ЖЭС.',
        'severity' => 'danger', 'region_code' => 'BREST', 'is_active' => 1,
        'created_at' => '2026-11-28 10:15:00',
    ],
    [
        'title' => 'Фальшивые квитанции за газ в Гомеле',
        'description' => 'В почтовые ящики раскладывают поддельные квитанции с QR-кодом на оплату. Проверяйте реквизиты только в личном кабинете или отделении банка.',
        'severity' => 'warning', 'region_code' => 'GOMEL', 'is_active' => 1,
        'created_at' => '2026-11-15 14:40:00',
    ],
    [
        'title' => 'Телефонные мошенники представляются врачами',
        'description' => 'Звонящие сообщают о «срочной госпитализации родственника» и просят перевести деньги. Положите трубку и перезвоните близкому человеку.',
        'severity' => 'danger', 'region_code' => null, 'is_active' => 1,
        'created_at' => '2026-12-01 08:30:00',
    ],
    [
        'title' => 'Подозрительные объявления о «бесплатной» замене счётчиков',
        'description' => 'Расклейка объявлений с просьбой срочно согласовать замену счётчиков по телефону. Официальные службы не действуют через объявления на подъездах.',
        'severity' => 'info', 'region_code' => 'MINSK_CITY', 'is_active' => 1,
        'created_at' => '2026-10-22 16:05:00',
    ],
    [
        'title' => 'Поддельные БАДы на ярмарке в Витебске',
        'description' => 'На ярмарке продавали препараты с недостоверными медицинскими обещаниями. Проверка завершена, торговые точки закрыты.',
        'severity' => 'warning', 'region_code' => 'VITEBSK', 'is_active' => 0,
        'created_at' => '2026-09-10 11:20:00',
    ],
];

foreach ($fraudAlerts as $alert) {
    if (seedAnalyticsFetch($pdo, 'fraud_alerts', ['title' => $alert['title']]) !== null) {
        $bump('fraud_alerts', 'skipped');
        continue;
    }
    seedAnalyticsInsert($pdo, 'fraud_alerts', $alert);
    $bump('fraud_alerts', 'inserted');
}

// ---------------------------------------------------------------------------
// Volunteer training assignments.
// ---------------------------------------------------------------------------
$trainingSeed = [
    ['volunteer_phone' => '+375291300101', 'region' => 'MINSK_CITY', 'materials' => [
        ['title' => 'Как распознать звонок лже-банковского работника', 'assigned' => '2026-01-10 10:00:00', 'completed' => '2026-01-12 18:00:00'],
        ['title' => 'Чек-лист идеального выполнения заявки', 'assigned' => '2026-02-02 09:00:00', 'completed' => '2026-02-03 19:00:00'],
        ['title' => 'Видео: первая помощь дома', 'assigned' => '2026-03-05 11:00:00', 'completed' => '2026-03-07 17:00:00'],
        ['title' => 'Активное слушание и проявление эмпатии к подопечным', 'assigned' => '2026-11-20 10:00:00', 'completed' => null],
    ]],
    ['volunteer_phone' => '+375291300102', 'region' => 'MINSK_CITY', 'materials' => [
        ['title' => 'Опасные визиты: проверка газа, вентиляции и окон', 'assigned' => '2026-04-01 10:00:00', 'completed' => '2026-04-02 16:00:00'],
        ['title' => 'Правила безопасной эксплуатации газовой плиты и колонки', 'assigned' => '2026-11-25 09:30:00', 'completed' => null],
    ]],
    ['volunteer_phone' => '+375291300201', 'region' => 'BREST', 'materials' => [
        ['title' => 'Как распознать звонок лже-банковского работника', 'assigned' => '2026-01-18 10:00:00', 'completed' => '2026-01-20 15:00:00'],
        ['title' => 'Чек-лист идеального выполнения заявки', 'assigned' => '2026-03-12 09:00:00', 'completed' => '2026-03-14 19:00:00'],
    ]],
    ['volunteer_phone' => '+375291300202', 'region' => 'BREST', 'materials' => [
        ['title' => 'Защита учетных записей в мессенджерах: двухфакторная аутентификация', 'assigned' => '2026-02-20 12:00:00', 'completed' => '2026-02-22 18:00:00'],
        ['title' => 'Активное слушание и проявление эмпатии к подопечным', 'assigned' => '2026-10-30 10:00:00', 'completed' => null],
    ]],
    ['volunteer_phone' => '+375291300203', 'region' => 'BREST', 'materials' => [
        ['title' => 'Чек-лист идеального выполнения заявки', 'assigned' => '2026-10-25 10:00:00', 'completed' => '2026-10-27 17:00:00'],
        ['title' => 'Видео: первая помощь дома', 'assigned' => '2026-10-25 10:00:00', 'completed' => null],
        ['title' => 'Активное слушание и проявление эмпатии к подопечным', 'assigned' => '2026-10-25 10:00:00', 'completed' => null],
    ]],
    ['volunteer_phone' => '+375291300301', 'region' => 'VITEBSK', 'materials' => [
        ['title' => 'Чек-лист идеального выполнения заявки', 'assigned' => '2026-05-01 10:00:00', 'completed' => '2026-05-03 18:00:00'],
        ['title' => 'Видео: первая помощь дома', 'assigned' => '2026-11-10 09:00:00', 'completed' => null],
    ]],
    ['volunteer_phone' => '+375291300302', 'region' => 'VITEBSK', 'materials' => [
        ['title' => 'Опасные визиты: проверка газа, вентиляции и окон', 'assigned' => '2026-06-04 10:00:00', 'completed' => '2026-06-05 16:00:00'],
    ]],
    ['volunteer_phone' => '+375291300401', 'region' => 'GOMEL', 'materials' => [
        ['title' => 'Видео: первая помощь дома', 'assigned' => '2026-11-01 10:00:00', 'completed' => null],
    ]],
    ['volunteer_phone' => '+375291300402', 'region' => 'GOMEL', 'materials' => [
        ['title' => 'Как распознать звонок лже-банковского работника', 'assigned' => '2026-01-25 10:00:00', 'completed' => '2026-01-27 18:00:00'],
        ['title' => 'Активное слушание и проявление эмпатии к подопечным', 'assigned' => '2026-04-15 10:00:00', 'completed' => '2026-04-17 17:00:00'],
    ]],
    ['volunteer_phone' => '+375291300501', 'region' => 'GRODNO', 'materials' => [
        ['title' => 'Чек-лист идеального выполнения заявки', 'assigned' => '2025-12-10 10:00:00', 'completed' => '2025-12-12 18:00:00'],
        ['title' => 'Правила безопасной эксплуатации газовой плиты и колонки', 'assigned' => '2026-02-14 10:00:00', 'completed' => '2026-02-16 16:00:00'],
    ]],
    ['volunteer_phone' => '+375291300502', 'region' => 'GRODNO', 'materials' => [
        ['title' => 'Как заказать социальное такси через приложение или телефон', 'assigned' => '2026-11-18 10:00:00', 'completed' => null],
    ]],
    ['volunteer_phone' => '+375291300601', 'region' => 'MOGILEV', 'materials' => [
        ['title' => 'Видео: первая помощь дома', 'assigned' => '2026-03-22 10:00:00', 'completed' => '2026-03-24 18:00:00'],
    ]],
    ['volunteer_phone' => '+375291300602', 'region' => 'MOGILEV', 'materials' => [
        ['title' => 'Чек-лист идеального выполнения заявки', 'assigned' => '2026-11-12 10:00:00', 'completed' => null],
    ]],
    ['volunteer_phone' => '+375291300603', 'region' => 'MOGILEV', 'materials' => [
        ['title' => 'Как распознать звонок лже-банковского работника', 'assigned' => '2026-11-29 10:00:00', 'completed' => null],
        ['title' => 'Как заказать социальное такси через приложение или телефон', 'assigned' => '2026-11-29 10:00:00', 'completed' => null],
    ]],
    ['volunteer_phone' => '+375291300701', 'region' => 'MINSK_OBLAST', 'materials' => [
        ['title' => 'Как заказать социальное такси через приложение или телефон', 'assigned' => '2026-03-01 10:00:00', 'completed' => '2026-03-03 17:00:00'],
        ['title' => 'Правила безопасной эксплуатации газовой плиты и колонки', 'assigned' => '2026-10-12 10:00:00', 'completed' => null],
    ]],
    ['volunteer_phone' => '+375291300702', 'region' => 'MINSK_OBLAST', 'materials' => [
        ['title' => 'Видео: первая помощь дома', 'assigned' => '2026-10-20 10:00:00', 'completed' => null],
    ]],
    ['volunteer_phone' => '+375291300703', 'region' => 'MINSK_OBLAST', 'materials' => [
        ['title' => 'Опасные визиты: проверка газа, вентиляции и окон', 'assigned' => '2026-10-21 10:00:00', 'completed' => null],
    ]],
];

foreach ($trainingSeed as $assignment) {
    $volunteerId = $volunteerIds[$assignment['volunteer_phone']] ?? null;
    if ($volunteerId === null) {
        continue;
    }
    $assignedBy = $coordinatorForRegion($assignment['region']);

    foreach ($assignment['materials'] as $material) {
        $materialId = $materialIdsByTitle[$material['title']] ?? null;
        if ($materialId === null) {
            continue;
        }
        if (seedAnalyticsFetch($pdo, 'volunteer_training_assignments', [
            'volunteer_id' => $volunteerId,
            'material_id' => $materialId,
        ]) !== null) {
            $bump('volunteer_training_assignments', 'skipped');
            continue;
        }

        seedAnalyticsInsert($pdo, 'volunteer_training_assignments', [
            'volunteer_id' => $volunteerId,
            'material_id' => $materialId,
            'assigned_by' => $assignedBy,
            'assigned_at' => $material['assigned'],
            'completed_at' => $material['completed'],
        ]);
        $bump('volunteer_training_assignments', 'inserted');
    }
}

// ---------------------------------------------------------------------------
// Volunteer achievements.
// ---------------------------------------------------------------------------
$achievementSeed = [
    ['volunteer_phone' => '+375291300101', 'code' => 'first_help', 'name' => 'Первый шаг', 'earned_at' => '2025-12-02 12:00:00'],
    ['volunteer_phone' => '+375291300101', 'code' => 'ten_tasks', 'name' => '10 добрых дел', 'earned_at' => '2026-02-18 18:30:00'],
    ['volunteer_phone' => '+375291300101', 'code' => 'twenty_tasks', 'name' => '20 добрых дел', 'earned_at' => '2026-06-05 15:10:00'],
    ['volunteer_phone' => '+375291300101', 'code' => 'five_star', 'name' => 'Пять звёзд', 'earned_at' => '2026-09-12 09:45:00'],
    ['volunteer_phone' => '+375291300102', 'code' => 'first_help', 'name' => 'Первый шаг', 'earned_at' => '2026-02-20 14:00:00'],
    ['volunteer_phone' => '+375291300201', 'code' => 'first_help', 'name' => 'Первый шаг', 'earned_at' => '2025-12-18 11:30:00'],
    ['volunteer_phone' => '+375291300201', 'code' => 'ten_tasks', 'name' => '10 добрых дел', 'earned_at' => '2026-04-22 17:20:00'],
    ['volunteer_phone' => '+375291300202', 'code' => 'first_help', 'name' => 'Первый шаг', 'earned_at' => '2026-01-20 10:15:00'],
    ['volunteer_phone' => '+375291300202', 'code' => 'ten_tasks', 'name' => '10 добрых дел', 'earned_at' => '2026-05-03 16:40:00'],
    ['volunteer_phone' => '+375291300202', 'code' => 'twenty_tasks', 'name' => '20 добрых дел', 'earned_at' => '2026-10-11 12:00:00'],
    ['volunteer_phone' => '+375291300203', 'code' => 'first_help', 'name' => 'Первый шаг', 'earned_at' => '2026-04-02 18:00:00'],
    ['volunteer_phone' => '+375291300301', 'code' => 'first_help', 'name' => 'Первый шаг', 'earned_at' => '2026-04-20 10:30:00'],
    ['volunteer_phone' => '+375291300301', 'code' => 'five_star', 'name' => 'Пять звёзд', 'earned_at' => '2026-09-14 09:00:00'],
    ['volunteer_phone' => '+375291300302', 'code' => 'first_help', 'name' => 'Первый шаг', 'earned_at' => '2026-05-28 16:20:00'],
    ['volunteer_phone' => '+375291300401', 'code' => 'first_help', 'name' => 'Первый шаг', 'earned_at' => '2026-03-01 13:10:00'],
    ['volunteer_phone' => '+375291300402', 'code' => 'first_help', 'name' => 'Первый шаг', 'earned_at' => '2026-01-05 11:00:00'],
    ['volunteer_phone' => '+375291300402', 'code' => 'ten_tasks', 'name' => '10 добрых дел', 'earned_at' => '2026-05-16 15:45:00'],
    ['volunteer_phone' => '+375291300501', 'code' => 'first_help', 'name' => 'Первый шаг', 'earned_at' => '2025-12-04 09:30:00'],
    ['volunteer_phone' => '+375291300501', 'code' => 'ten_tasks', 'name' => '10 добрых дел', 'earned_at' => '2026-03-18 18:00:00'],
    ['volunteer_phone' => '+375291300501', 'code' => 'twenty_tasks', 'name' => '20 добрых дел', 'earned_at' => '2026-08-09 10:20:00'],
    ['volunteer_phone' => '+375291300502', 'code' => 'first_help', 'name' => 'Первый шаг', 'earned_at' => '2026-04-14 12:40:00'],
    ['volunteer_phone' => '+375291300601', 'code' => 'first_help', 'name' => 'Первый шаг', 'earned_at' => '2026-02-10 15:00:00'],
    ['volunteer_phone' => '+375291300601', 'code' => 'ten_tasks', 'name' => '10 добрых дел', 'earned_at' => '2026-07-19 11:15:00'],
    ['volunteer_phone' => '+375291300602', 'code' => 'first_help', 'name' => 'Первый шаг', 'earned_at' => '2026-01-15 10:00:00'],
    ['volunteer_phone' => '+375291300701', 'code' => 'first_help', 'name' => 'Первый шаг', 'earned_at' => '2026-02-25 09:10:00'],
    ['volunteer_phone' => '+375291300701', 'code' => 'ten_tasks', 'name' => '10 добрых дел', 'earned_at' => '2026-07-01 16:00:00'],
    ['volunteer_phone' => '+375291300702', 'code' => 'first_help', 'name' => 'Первый шаг', 'earned_at' => '2026-07-08 17:30:00'],
];

foreach ($achievementSeed as $achievement) {
    $volunteerId = $volunteerIds[$achievement['volunteer_phone']] ?? null;
    if ($volunteerId === null) {
        continue;
    }
    if (seedAnalyticsFetch($pdo, 'volunteer_achievements', [
        'volunteer_id' => $volunteerId,
        'badge_code' => $achievement['code'],
    ]) !== null) {
        $bump('volunteer_achievements', 'skipped');
        continue;
    }

    seedAnalyticsInsert($pdo, 'volunteer_achievements', [
        'volunteer_id' => $volunteerId,
        'badge_code' => $achievement['code'],
        'badge_name' => $achievement['name'],
        'earned_at' => $achievement['earned_at'],
    ]);
    $bump('volunteer_achievements', 'inserted');
}

// ---------------------------------------------------------------------------
// Consent ledger (active consents plus one revoked geolocation consent).
// ---------------------------------------------------------------------------
$consentRows = [];
$consentIp = '178.120.45.12';
$consentAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36';

foreach ($elderlySeed as $person) {
    $userId = $elderlyIds[$person['phone']] ?? null;
    if ($userId === null) {
        continue;
    }
    $consentRows[] = [$userId, 'DATA_PROCESSING_99Z', $person['created_at'], null];
    $consentRows[] = [$userId, 'SENSITIVE_HEALTH_DATA', $person['created_at'], null];

    // Keep one senior with no active geolocation consent and one revoked row.
    if ($person['phone'] !== '+375291200201' && $person['phone'] !== '+375291200103') {
        $consentRows[] = [$userId, 'GEOLOCATION_TRACKING', $person['created_at'], null];
    }
}

foreach ($volunteerSeed as $person) {
    $userId = $volunteerIds[$person['phone']] ?? null;
    if ($userId === null) {
        continue;
    }
    $consentRows[] = [$userId, 'DATA_PROCESSING_99Z', $person['created_at'], null];
    $consentRows[] = [$userId, 'GEOLOCATION_TRACKING', $person['created_at'], null];
}

foreach ($coordinatorSeed as $person) {
    $userId = $coordinatorIds[$person['region']] ?? null;
    if ($userId === null) {
        continue;
    }
    $consentRows[] = [$userId, 'DATA_PROCESSING_99Z', $person['created_at'], null];
}

// Galina revoked geolocation tracking earlier this year.
$galinaId = $elderlyIds['+375291200103'] ?? null;
if ($galinaId !== null) {
    $consentRows[] = [$galinaId, 'GEOLOCATION_TRACKING', '2026-03-10 12:00:00', '2026-09-01 09:30:00'];
}

foreach ($consentRows as [$userId, $consentType, $createdAt, $revokedAt]) {
    if (seedAnalyticsFetch($pdo, 'user_consents', [
        'user_id' => $userId,
        'consent_type' => $consentType,
    ]) !== null) {
        $bump('user_consents', 'skipped');
        continue;
    }

    seedAnalyticsInsert($pdo, 'user_consents', [
        'user_id' => $userId,
        'consent_type' => $consentType,
        'policy_version' => '1.0.0',
        'ip_address' => $consentIp,
        'user_agent' => $consentAgent,
        'created_at' => $createdAt,
        'revoked_at' => $revokedAt,
    ]);
    $bump('user_consents', 'inserted');
}

// ---------------------------------------------------------------------------
// Summary.
// ---------------------------------------------------------------------------
$totalInserted = 0;
$totalSkipped = 0;
foreach ($stats as $table => $counts) {
    $totalInserted += $counts['inserted'];
    $totalSkipped += $counts['skipped'];
    printf(
        "[SEED ANALYTICS] %-32s inserted=%d skipped=%d\n",
        $table,
        $counts['inserted'],
        $counts['skipped']
    );
}

printf(
    "[SEED ANALYTICS] %-32s inserted=%d skipped=%d\n",
    'TOTAL',
    $totalInserted,
    $totalSkipped
);
echo "[SEED ANALYTICS] New demo users can sign in with password: password123\n";
echo "[SEED ANALYTICS] Done.\n";
