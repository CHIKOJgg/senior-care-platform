<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/Core/Database.php';
require_once __DIR__ . '/../app/Core/Model.php';
require_once __DIR__ . '/../app/Models/Role.php';
require_once __DIR__ . '/../app/Models/User.php';
require_once __DIR__ . '/../app/Models/ElderlyProfile.php';
require_once __DIR__ . '/../app/Models/VolunteerProfile.php';
require_once __DIR__ . '/../app/Models/Category.php';
require_once __DIR__ . '/../app/Models/HelpRequest.php';
require_once __DIR__ . '/../app/Models/EducationalMaterial.php';
require_once __DIR__ . '/../app/Models/FraudAlert.php';
require_once __DIR__ . '/../app/Services/CryptoService.php';
require_once __DIR__ . '/../app/Services/SecurityService.php';

use App\Core\Database;
use App\Models\Role;
use App\Models\User;
use App\Models\ElderlyProfile;
use App\Models\VolunteerProfile;
use App\Models\Category;
use App\Models\HelpRequest;
use App\Models\EducationalMaterial;
use App\Models\FraudAlert;
use App\Services\SecurityService;

echo "[SEED] Seeding demo data...\n";

$pdo = Database::getConnection();

$roles = [
    ['code' => 'elderly', 'name' => 'Пожилой человек'],
    ['code' => 'volunteer', 'name' => 'Волонтёр'],
    ['code' => 'coordinator', 'name' => 'Координатор соцслужбы'],
    ['code' => 'admin', 'name' => 'Администратор']
];
foreach ($roles as $r) {
    if (!Role::where('code', $r['code'])) {
        Role::create($r);
    }
}

$categories = [
    ['code' => 'groceries', 'title' => 'Покупка продуктов', 'icon' => 'shopping-bag', 'description' => 'Доставка базового набора продуктов из магазина'],
    ['code' => 'pharmacy', 'title' => 'Лекарства из аптеки', 'icon' => 'pill', 'description' => 'Покупка и доставка лекарств по рецепту или списку'],
    ['code' => 'household', 'title' => 'Бытовая помощь', 'icon' => 'broom', 'description' => 'Вынос мусора, замена лампочки, мелкая помощь по дому'],
    ['code' => 'tech', 'title' => 'Помощь с телефоном', 'icon' => 'phone', 'description' => 'Настройка смартфона, звонки близким, оплата услуг ЖКХ'],
    ['code' => 'escort', 'title' => 'Сопровождение', 'icon' => 'walking', 'description' => 'Сопровождение в поликлинику, банк или на прогулку'],
    ['code' => 'chat', 'title' => 'Душевное общение', 'icon' => 'coffee', 'description' => 'Беседа за чаем, чтение книг, социальная поддержка']
];
foreach ($categories as $c) {
    $existing = Category::where('code', $c['code']);
    if (!$existing) {
        Category::create($c);
    } else {
        Category::update($existing[0]['id'], ['icon' => $c['icon']]);
    }
}

$isProduction = (getenv('APP_ENV') ?: 'local') === 'production';
$seedDemoUsers = !$isProduction || getenv('SEED_DEMO') === 'true';
$password = password_hash('password123', PASSWORD_DEFAULT);
$demoElderlyId = null;

if ($seedDemoUsers && !User::findByPhone('+375291112233')) {
    $uid = User::create([
        'role_id' => 1,
        'phone' => '+375291112233',
        'name' => 'Анна Ивановна Ковалёва',
        'password_hash' => $password
    ]);
    ElderlyProfile::create([
        'user_id' => $uid,
        'address' => 'г. Минск, пр-т Независимости, 45, кв. 12',
        'latitude' => 53.9168,
        'longitude' => 27.5862,
        'region_code' => 'MINSK_CITY',
        'birth_year' => 1948,
        'mobility_notes' => 'Трудно спускаться по лестнице, 4 этаж',
        'emergency_contact' => 'Дочь Ольга (+375293334455)'
    ]);
    $demoElderlyId = (int)$uid;
} else {
    $existingDemoElderly = User::findByPhone('+375291112233');
    $demoElderlyId = $existingDemoElderly ? (int)$existingDemoElderly['id'] : null;
}

if ($seedDemoUsers && !User::findByPhone('+375292223344')) {
    $vid = User::create([
        'role_id' => 2,
        'phone' => '+375292223344',
        'name' => 'Алексей Смирнов',
        'password_hash' => $password
    ]);
    VolunteerProfile::create([
        'user_id' => $vid,
        'is_verified' => 1,
        'rating' => 4.9,
        'points' => 180,
        'latitude' => 53.9180,
        'longitude' => 27.5900,
        'region_code' => 'MINSK_CITY',
        'radius_km' => 5.0,
        'birth_date' => '1988-01-01',
        'skills' => 'автомобиль, покупка продуктов, мелкий ремонт',
        'completed_tasks_count' => 14
    ]);
}

if ($seedDemoUsers) {
    $demoVolunteer = User::findByPhone('+375292223344');
    if ($demoVolunteer) {
        $demoVolunteerProfile = VolunteerProfile::find((int)$demoVolunteer['id']);
        if ($demoVolunteerProfile && empty($demoVolunteerProfile['birth_date'])) {
            VolunteerProfile::update((int)$demoVolunteer['id'], ['birth_date' => '1988-01-01']);
        }
    }
}

if ($seedDemoUsers && !User::findByPhone('+375295556677')) {
    User::create([
        'role_id' => 3,
        'phone' => '+375295556677',
        'name' => 'Светлана Михайловна (ТЦСОН)',
        'password_hash' => $password,
        'region_code' => 'MINSK_CITY'
    ]);
}

if ($seedDemoUsers && !User::findByPhone('+375299999999')) {
    User::create([
        'role_id' => 4,
        'phone' => '+375299999999',
        'name' => 'Администратор Системы',
        'password_hash' => $password
    ]);
}

// Administrator from environment: created last so demo IDs stay stable (1=elderly, 2=volunteer,
// 3=coordinator, 4=admin). If ADMIN_PHONE matches the demo admin, this block is a no-op.
$adminPhone = getenv('ADMIN_PHONE') ?: '';
$adminPassword = getenv('ADMIN_PASSWORD') ?: '';
if ($adminPhone !== '' && $adminPassword !== '') {
    $existingAdmin = User::findByPhone($adminPhone);
    if (!$existingAdmin) {
        User::create([
            'role_id' => 4,
            'phone' => $adminPhone,
            'name' => 'Администратор ТЦСОН',
            'password_hash' => password_hash($adminPassword, PASSWORD_DEFAULT)
        ]);
        echo "[SEED] Admin created from ADMIN_PHONE\n";
    } elseif ($seedDemoUsers) {
        // Demo/staging only: keep the ADMIN_PHONE credentials authoritative.
        // Production (SEED_DEMO=false) never overwrites a rotated admin password.
        User::update((int)$existingAdmin['id'], [
            'role_id' => 4,
            'password_hash' => password_hash($adminPassword, PASSWORD_DEFAULT)
        ]);
        echo "[SEED] Admin credentials synchronized from ADMIN_PHONE\n";
    }
}

if ($seedDemoUsers && empty(HelpRequest::all()) && $demoElderlyId !== null) {
    HelpRequest::create([
        'elderly_id' => $demoElderlyId,
        'category_id' => 1,
        'title' => 'Доставка молока, хлеба и овсяных хлопьев',
        'description' => 'Пожалуйста, купите 1 л молока 2.5%, батон нарезной и овсяные хлопья. Деньги отдам наличными.',
        'latitude' => 53.9168,
        'longitude' => 27.5862,
        'region_code' => 'MINSK_CITY',
        'address' => 'г. Минск, пр-т Независимости, 45, кв. 12',
        'secret_code' => 'Василёк',
        'status' => 'open'
    ]);
}

// Country-wide demo coverage: one senior and one open request in every region of Belarus.
if ($seedDemoUsers) {
    $regionalDemo = [
        [
            'phone' => '+375291000001', 'name' => 'Мария Петровна Ковальчук',
            'address' => 'г. Брест, ул. Советская, 12', 'lat' => 52.0976, 'lon' => 23.7341,
            'region' => 'BREST', 'category' => 2,
            'title' => 'Лекарства из аптеки в Бресте',
            'description' => 'Нужны капли для сердца и обезболивающее по рецепту. Аптека у площади Ленина.'
        ],
        [
            'phone' => '+375291000002', 'name' => 'Иван Аркадьевич Петров',
            'address' => 'г. Витебск, пр-т Фрунзе, 20', 'lat' => 55.1904, 'lon' => 30.2049,
            'region' => 'VITEBSK', 'category' => 3,
            'title' => 'Помощь по дому в Витебске',
            'description' => 'Помогите заменить перегоревшую лампочку и вынести мусор.'
        ],
        [
            'phone' => '+375291000003', 'name' => 'Екатерина Семёновна Гомельская',
            'address' => 'г. Гомель, ул. Ленина, 10', 'lat' => 52.4345, 'lon' => 30.9754,
            'region' => 'GOMEL', 'category' => 1,
            'title' => 'Продукты для пожилой жительницы Гомеля',
            'description' => 'Купите, пожалуйста, хлеб, кефир, творог и яйца.'
        ],
        [
            'phone' => '+375291000004', 'name' => 'Софья Михайловна Гродненская',
            'address' => 'г. Гродно, ул. Кирова, 5', 'lat' => 53.6667, 'lon' => 23.8167,
            'region' => 'GRODNO', 'category' => 6,
            'title' => 'Поговорить и помочь по дому в Гродно',
            'description' => 'Хочется общения и помощи с настройкой телевизора.'
        ],
        [
            'phone' => '+375291000005', 'name' => 'Николай Фёдорович Могилёвский',
            'address' => 'г. Могилёв, ул. Первомайская, 15', 'lat' => 53.9006, 'lon' => 30.3319,
            'region' => 'MOGILEV', 'category' => 5,
            'title' => 'Сопровождение в поликлинику, Могилёв',
            'description' => 'Нужно сопроводить к врачу во вторник утром.'
        ],
        [
            'phone' => '+375291000006', 'name' => 'Вера Павловна Борисовская',
            'address' => 'г. Борисов, ул. Чапаева, 8', 'lat' => 54.2279, 'lon' => 28.5050,
            'region' => 'MINSK_OBLAST', 'category' => 4,
            'title' => 'Помочь с оплатой ЖКХ в Борисове',
            'description' => 'Помогите разобраться с квитанцией и оплатить через ЕРИП.'
        ],
    ];

    foreach ($regionalDemo as $demo) {
        if (User::findByPhone($demo['phone'])) {
            continue;
        }
        $regionalUid = User::create([
            'role_id' => 1,
            'phone' => $demo['phone'],
            'name' => $demo['name'],
            'password_hash' => $password
        ]);
        ElderlyProfile::create([
            'user_id' => $regionalUid,
            'address' => $demo['address'],
            'latitude' => $demo['lat'],
            'longitude' => $demo['lon'],
            'region_code' => $demo['region'],
            'birth_year' => 1945,
            'mobility_notes' => 'Требуется помощь по дому',
            'emergency_contact' => 'Родственники'
        ]);
        HelpRequest::create([
            'elderly_id' => $regionalUid,
            'category_id' => $demo['category'],
            'title' => $demo['title'],
            'description' => $demo['description'],
            'latitude' => $demo['lat'],
            'longitude' => $demo['lon'],
            'region_code' => $demo['region'],
            'address' => $demo['address'],
            'secret_code' => SecurityService::generateSecretCode(),
            'status' => 'open'
        ]);
    }
}

// Extra elderly people in different Minsk districts. Each gets a profile and
// an open request so volunteer matching and the candidate snapshot can be
// demonstrated with different distances.
$districtElderly = [
    [
        'phone' => '+375291000101', 'name' => 'Тамара Сергеевна Лебедева',
        'address' => 'г. Минск, ул. Немига, 5, кв. 21', 'lat' => 53.9025, 'lon' => 27.5560,
        'region' => 'MINSK_CITY', 'category' => 1,
        'title' => 'Продукты для Тамары Сергеевны',
        'description' => 'Купите хлеб, молоко, творог и яйца. Деньги передам наличными.'
    ],
    [
        'phone' => '+375291000102', 'name' => 'Виктор Павлович Орлов',
        'address' => 'г. Минск, ул. Калиновского, 55, кв. 8', 'lat' => 53.9333, 'lon' => 27.6167,
        'region' => 'MINSK_CITY', 'category' => 3,
        'title' => 'Заменить лампочку в коридоре',
        'description' => 'Нужно заменить перегоревшую лампочку и вынести мусор.'
    ],
    [
        'phone' => '+375291000103', 'name' => 'Людмила Ивановна Соколова',
        'address' => 'г. Минск, ул. Кабушкина, 12, кв. 44', 'lat' => 53.8667, 'lon' => 27.6333,
        'region' => 'MINSK_CITY', 'category' => 2,
        'title' => 'Лекарства по рецепту',
        'description' => 'Нужны капли для сердца и обезболивающее. Рецепт лежит на столе.'
    ],
    [
        'phone' => '+375291000104', 'name' => 'Галина Петровна Морозова',
        'address' => 'г. Минск, ул. Притыцкого, 88, кв. 15', 'lat' => 53.9000, 'lon' => 27.4833,
        'region' => 'MINSK_CITY', 'category' => 6,
        'title' => 'Поговорить и попить чаю',
        'description' => 'Одиноко, хочется немного общения и помощи с телефоном.'
    ],
    [
        'phone' => '+375291000105', 'name' => 'Аркадий Николаевич Волков',
        'address' => 'г. Минск, ул. Дзержинского, 119, кв. 7', 'lat' => 53.8833, 'lon' => 27.5333,
        'region' => 'MINSK_CITY', 'category' => 5,
        'title' => 'Сопровождение в поликлинику',
        'description' => 'Нужно сопроводить к врачу в четверг утром.'
    ],
    [
        'phone' => '+375291000106', 'name' => 'Нина Фёдоровна Кузнецова',
        'address' => 'г. Минск, ул. Чкалова, 10, кв. 3', 'lat' => 53.8667, 'lon' => 27.5667,
        'region' => 'MINSK_CITY', 'category' => 4,
        'title' => 'Помочь настроить телефон',
        'description' => 'Не получается позвонить внукам через мессенджер.'
    ],
    [
        'phone' => '+375291000107', 'name' => 'Пётр Андреевич Соловьёв',
        'address' => 'г. Минск, ул. Есенина, 5, кв. 60', 'lat' => 53.8667, 'lon' => 27.4500,
        'region' => 'MINSK_CITY', 'category' => 1,
        'title' => 'Привезти продукты',
        'description' => 'Нужны картофель, морковь, хлеб и кефир.'
    ],
    [
        'phone' => '+375291000108', 'name' => 'Зоя Васильевна Павлова',
        'address' => 'г. Минск, Партизанский пр-т, 77, кв. 12', 'lat' => 53.8667, 'lon' => 27.6667,
        'region' => 'MINSK_CITY', 'category' => 3,
        'title' => 'Помощь по дому',
        'description' => 'Помогите повесить полку и вынести старые вещи.'
    ],
];

if ($seedDemoUsers) {
    foreach ($districtElderly as $demo) {
        if (User::findByPhone($demo['phone'])) {
            continue;
        }
        $districtUid = (int)User::create([
            'role_id' => 1,
            'phone' => $demo['phone'],
            'name' => $demo['name'],
            'password_hash' => $password
        ]);
        ElderlyProfile::create([
            'user_id' => $districtUid,
            'address' => $demo['address'],
            'latitude' => $demo['lat'],
            'longitude' => $demo['lon'],
            'region_code' => $demo['region'],
            'birth_year' => 1946,
            'mobility_notes' => 'Требуется помощь по дому',
            'emergency_contact' => 'Родственники'
        ]);
        HelpRequest::create([
            'elderly_id' => $districtUid,
            'category_id' => $demo['category'],
            'title' => $demo['title'],
            'description' => $demo['description'],
            'latitude' => $demo['lat'],
            'longitude' => $demo['lon'],
            'region_code' => $demo['region'],
            'address' => $demo['address'],
            'secret_code' => SecurityService::generateSecretCode(),
            'status' => 'open'
        ]);
    }
}

// Volunteers with different regions, coordinates, ratings, karma, radiuses,
// verification states and completed-task counts. Ratings below 5 always have
// at least one completed task.
$extraVolunteers = [
    [
        'phone' => '+375292223355', 'name' => 'Ольга Викторовна Макарова',
        'region' => 'MINSK_CITY', 'lat' => 53.9006, 'lon' => 27.5667,
        'birth_date' => '1985-03-12', 'is_verified' => 1, 'verification_status' => 'VERIFIED',
        'rating' => 4.8, 'points' => 320, 'radius_km' => 2.5,
        'skills' => 'продукты, аптека, сопровождение', 'completed' => 6
    ],
    [
        'phone' => '+375292223366', 'name' => 'Дмитрий Сергеевич Козлов',
        'region' => 'MINSK_CITY', 'lat' => 53.9333, 'lon' => 27.6167,
        'birth_date' => '1990-07-21', 'is_verified' => 1, 'verification_status' => 'VERIFIED',
        'rating' => 4.5, 'points' => 120, 'radius_km' => 5.0,
        'skills' => 'мелкий ремонт, быт, техника', 'completed' => 2
    ],
    [
        'phone' => '+375292223377', 'name' => 'Наталья Игоревна Белова',
        'region' => 'MINSK_CITY', 'lat' => 53.8667, 'lon' => 27.6333,
        'birth_date' => '1995-11-05', 'is_verified' => 1, 'verification_status' => 'VERIFIED',
        'rating' => 3.8, 'points' => 80, 'radius_km' => 3.0,
        'skills' => 'аптека, уход, общение', 'completed' => 1
    ],
    [
        'phone' => '+375292223388', 'name' => 'Сергей Александрович Григорьев',
        'region' => 'MINSK_CITY', 'lat' => 53.9000, 'lon' => 27.4833,
        'birth_date' => '1978-02-18', 'is_verified' => 1, 'verification_status' => 'VERIFIED',
        'rating' => 2.9, 'points' => 30, 'radius_km' => 5.0,
        'skills' => 'быт', 'completed' => 1,
        'is_restricted' => 1,
        'restriction_reason' => 'Низкий рейтинг: требуется реабилитация и проверка координатора.',
        'restricted_at' => date('Y-m-d H:i:s')
    ],
    [
        'phone' => '+375292223399', 'name' => 'Ирина Владимировна Титова',
        'region' => 'BREST', 'lat' => 52.0976, 'lon' => 23.7341,
        'birth_date' => '1983-09-09', 'is_verified' => 1, 'verification_status' => 'VERIFIED',
        'rating' => 5.0, 'points' => 600, 'radius_km' => 10.0,
        'skills' => 'автомобиль, продукты', 'completed' => 12
    ],
    [
        'phone' => '+375292223400', 'name' => 'Павел Олегович Ефимов',
        'region' => 'VITEBSK', 'lat' => 55.1904, 'lon' => 30.2049,
        'birth_date' => '1992-04-27', 'is_verified' => 1, 'verification_status' => 'VERIFIED',
        'rating' => 4.2, 'points' => 200, 'radius_km' => 4.0,
        'skills' => 'быт, техника', 'completed' => 4
    ],
    [
        'phone' => '+375292223411', 'name' => 'Елена Анатольевна Романова',
        'region' => 'GOMEL', 'lat' => 52.4345, 'lon' => 30.9754,
        'birth_date' => '1987-12-14', 'is_verified' => 1, 'verification_status' => 'VERIFIED',
        'rating' => 4.7, 'points' => 420, 'radius_km' => 5.0,
        'skills' => 'продукты, общение', 'completed' => 8
    ],
    [
        'phone' => '+375292223422', 'name' => 'Андрей Викторович Лебедев',
        'region' => 'GRODNO', 'lat' => 53.6667, 'lon' => 23.8167,
        'birth_date' => '1991-06-30', 'is_verified' => 1, 'verification_status' => 'VERIFIED',
        'rating' => 4.0, 'points' => 90, 'radius_km' => 2.0,
        'skills' => 'сопровождение, покупки', 'completed' => 1
    ],
    [
        'phone' => '+375292223433', 'name' => 'Максим Игоревич Зайцев',
        'region' => 'MOGILEV', 'lat' => 53.9006, 'lon' => 30.3319,
        'birth_date' => '1994-01-19', 'is_verified' => 1, 'verification_status' => 'VERIFIED',
        'rating' => 3.5, 'points' => 60, 'radius_km' => 5.0,
        'skills' => 'быт', 'completed' => 1
    ],
    [
        'phone' => '+375292223444', 'name' => 'Виктория Павловна Никитина',
        'region' => 'MINSK_OBLAST', 'lat' => 54.2279, 'lon' => 28.5050,
        'birth_date' => '1989-08-08', 'is_verified' => 1, 'verification_status' => 'VERIFIED',
        'rating' => 4.9, 'points' => 350, 'radius_km' => 8.0,
        'skills' => 'автомобиль, продукты', 'completed' => 7
    ],
    [
        'phone' => '+375292223455', 'name' => 'Антон Дмитриевич Фролов',
        'region' => 'MINSK_CITY', 'lat' => 53.9168, 'lon' => 27.5862,
        'birth_date' => '2000-05-05', 'is_verified' => 0, 'verification_status' => 'PENDING',
        'rating' => 5.0, 'points' => 0, 'radius_km' => 5.0,
        'skills' => 'тестирование', 'completed' => 0
    ],
    [
        'phone' => '+375292223466', 'name' => 'Кирилл Олегович Смирнов',
        'region' => 'MINSK_CITY', 'lat' => 53.9168, 'lon' => 27.5862,
        'birth_date' => '1999-10-10', 'is_verified' => -1, 'verification_status' => 'REJECTED',
        'rating' => 5.0, 'points' => 0, 'radius_km' => 5.0,
        'skills' => 'тестирование', 'completed' => 0
    ],
    [
        'phone' => '+375292223477', 'name' => 'Мария Андреевна Киселёва',
        'region' => 'MINSK_CITY', 'lat' => 53.9025, 'lon' => 27.5560,
        'birth_date' => '1993-03-03', 'is_verified' => 1, 'verification_status' => 'VERIFIED',
        'rating' => 4.6, 'points' => 150, 'radius_km' => 1.0,
        'skills' => 'аптека, продукты', 'completed' => 3
    ],
];

if ($seedDemoUsers) {
    foreach ($extraVolunteers as $demo) {
        if (User::findByPhone($demo['phone'])) {
            continue;
        }
        $volunteerUid = (int)User::create([
            'role_id' => 2,
            'phone' => $demo['phone'],
            'name' => $demo['name'],
            'password_hash' => $password
        ]);
        VolunteerProfile::create([
            'user_id' => $volunteerUid,
            'is_verified' => $demo['is_verified'],
            'verification_status' => $demo['verification_status'],
            'rating' => $demo['rating'],
            'points' => $demo['points'],
            'latitude' => $demo['lat'],
            'longitude' => $demo['lon'],
            'region_code' => $demo['region'],
            'radius_km' => $demo['radius_km'],
            'birth_date' => $demo['birth_date'],
            'skills' => $demo['skills'],
            'completed_tasks_count' => $demo['completed'],
            'is_restricted' => $demo['is_restricted'] ?? 0,
            'restriction_reason' => $demo['restriction_reason'] ?? null,
            'restricted_at' => $demo['restricted_at'] ?? null,
        ]);
    }

    // Legacy demo profiles created before the age gate may have no birth_date
    // and therefore disappear from matching. Synchronize only known demo rows.
    foreach ($extraVolunteers as $demo) {
        $existing = User::findByPhone($demo['phone']);
        if (!$existing) {
            continue;
        }
        $profile = VolunteerProfile::find((int)$existing['id']);
        if (!$profile) {
            continue;
        }
        $patch = [];
        if (empty($profile['birth_date'])) {
            $patch['birth_date'] = $demo['birth_date'];
        }
        if (empty($profile['verification_status'])) {
            $patch['verification_status'] = $demo['verification_status'];
        }
        if ((int)($profile['completed_tasks_count'] ?? 0) === 0 && (float)$demo['rating'] < 5.0) {
            $patch['completed_tasks_count'] = $demo['completed'];
        }
        if ($patch !== []) {
            VolunteerProfile::update((int)$existing['id'], $patch);
        }
    }
}

$materials = require __DIR__ . '/materials_catalog.php';

foreach ($materials as $m) {
    if (!EducationalMaterial::where('title', $m['title'])) {
        EducationalMaterial::create($m);
    }
}

if ($seedDemoUsers && empty(FraudAlert::all())) {
    FraudAlert::create([
        'title' => 'Внимание: активизировались лже-сантехники!',
        'description' => 'В регионах Беларуси неизвестные предлагают платную проверку вентиляции и фильтров по завышенным ценам.',
        'severity' => 'danger',
        'is_active' => 1
    ]);
}

echo "[SEED] Success!\n";
