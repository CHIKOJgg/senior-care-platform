<?php
declare(strict_types=1);

// Load .env for direct `php -S ... router.php` runs. Docker Compose injects the
// same variables itself, so existing environment values always win.
require_once __DIR__ . '/../app/Core/Env.php';
\App\Core\Env::load();

// If request is targeting API, delegate to API router
$requestUri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '/';
$requestUri = rtrim($requestUri, '/');
if ($requestUri === '') {
    $requestUri = '/';
}

// Never serve a stale authenticated/staff page from cache or bfcache.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Vary: Cookie');
if (str_starts_with($requestUri, '/api/')) {
    require __DIR__ . '/api.php';
    exit;
}

// Autoload application classes so the server can resolve the authenticated role
// from the HttpOnly session cookie before rendering any markup.
spl_autoload_register(function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = __DIR__ . '/../app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

$sessionUser = null;
$authToken = $_COOKIE['auth_token'] ?? '';
$hasAuthCookie = is_string($authToken) && $authToken !== '';
if ($hasAuthCookie) {
    try {
        // Cookie-based resolution validates token_version (revocation) as well as signature.
        $sessionUser = \App\Services\AuthService::getCurrentUser();
    } catch (\Throwable $e) {
        $sessionUser = null;
    }
}

// Expired/revoked cookie must not block the senior entrance: clear it and
// let the device re-provision itself on "/".
if ($hasAuthCookie && $sessionUser === null) {
    setcookie('auth_token', '', [
        'expires' => time() - 3600,
        'path' => '/',
        'httponly' => true,
        'secure' => \App\Services\AuthService::cookieSecure(),
        'samesite' => 'Lax',
    ]);
    unset($_COOKIE['auth_token']);
    $hasAuthCookie = false;
}

// Senior kiosk entrance: opening "/" may provision the device session without a
// password, but only when ELDERLY_AUTO_LOGIN=true is set explicitly. There is no
// implicit auto-login: a fresh browser gets the guest screen and must choose.
$autoLoginEnabled = getenv('ELDERLY_AUTO_LOGIN') === 'true';
if ($autoLoginEnabled && $sessionUser === null && !$hasAuthCookie && $requestUri === '/') {
    $elderlyPhone = getenv('ELDERLY_DEMO_PHONE') ?: '+375291112233';
    try {
        $elderly = \App\Models\User::findByPhone($elderlyPhone);
        if ($elderly) {
            $profile = \App\Models\User::getWithProfile((int)$elderly['id']);
            if (($profile['role_code'] ?? '') === 'elderly') {
                $deviceToken = \App\Services\AuthService::createToken($profile, \App\Services\AuthService::TTL_DEVICE);
                setcookie('auth_token', $deviceToken, [
                    'expires' => time() + \App\Services\AuthService::TTL_DEVICE,
                    'path' => '/',
                    'httponly' => true,
                    'secure' => \App\Services\AuthService::cookieSecure(),
                    'samesite' => 'Lax',
                ]);
                $authToken = $deviceToken;
                $sessionUser = $profile;
            }
        }
    } catch (\Throwable $e) {
        $sessionUser = null;
    }
}

$roleCode = (string)($sessionUser['role_code'] ?? '');
$viewRole = match ($roleCode) {
    'elderly' => 'user',
    'volunteer' => 'volunteer',
    'admin', 'coordinator' => 'admin',
    default => null,
};
$isAuthed = $viewRole !== null;
$isAdmin = $roleCode === 'admin';
$isCoordinator = $roleCode === 'coordinator';

$homeByRole = [
    'elderly' => '/',
    'volunteer' => '/volunteer',
    'admin' => '/admin',
    'coordinator' => '/admin',
];
$homeUrl = $homeByRole[$roleCode] ?? '/login';
$regionsList = \App\Services\RegionService::all();
$profileRegion = $isCoordinator
    ? (string)($sessionUser['region_code'] ?? 'MINSK_CITY')
    : (string)($sessionUser['profile']['region_code'] ?? 'MINSK_CITY');
if (!\App\Services\RegionService::exists($profileRegion)) {
    $profileRegion = 'MINSK_CITY';
}
$coordinatorRegionName = \App\Services\RegionService::name($profileRegion);

// One URL per role: staff cannot open another role's workspace. "/login" is always
// available (so staff can sign in from a device that is already senior-signed-in).
if ($isAuthed) {
    $guardedPaths = ['/', '/admin', '/volunteer'];
    if (in_array($requestUri, $guardedPaths, true) && $requestUri !== $homeUrl) {
        header('Location: ' . $homeUrl);
        exit;
    }
} elseif ($requestUri === '/admin' || $requestUri === '/volunteer') {
    header('Location: /login');
    exit;
}

// -------------------------------------------------------------------------
// Welcome landing page: "/" opens an informational welcome screen for guests
// with a single entry point to the account login page. No session is created.
// -------------------------------------------------------------------------
if (!$isAuthed && $requestUri === '/') {
    ?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>ЗаботаРядом — главная</title>
    <link rel="stylesheet" href="/css/accessibility.css?v=<?php echo @filemtime(__DIR__ . '/css/accessibility.css') ?: time(); ?>">
</head>
<body data-initial-role="guest" data-mode="app" class="login-body welcome-body">
<a class="skip-link" href="#mainContent">Перейти к содержимому</a>
<div class="welcome-shell">
    <header class="login-header">
        <a href="/" class="brand" aria-label="ЗаботаРядом — на главную">
            <svg class="ui-icon ui-icon-lg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/>
            </svg>
            ЗаботаРядом
        </a>
        <div class="a11y-controls">
            <span id="a11yModeBadge" class="badge badge-verified" style="display: none;">Режим доступности</span>
            <button id="speakPageBtn" class="btn btn-outline" title="Озвучить страницу">
                <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/><path d="M19.07 4.93a10 10 0 0 1 0 14.14"/></svg>
                Озвучить
            </button>
            <button id="toggleNarrationBtn" class="btn btn-outline" aria-pressed="true" title="Включить или выключить озвучку">
                <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/></svg>
                <span id="toggleNarrationLabel">Озвучка: вкл</span>
            </button>
            <button id="toggleSeniorMode" class="btn btn-outline" title="Переключить крупный режим">
                <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/><line x1="11" y1="8" x2="11" y2="14"/><line x1="8" y1="11" x2="14" y2="11"/></svg>
                Крупный шрифт
            </button>
        </div>
    </header>

    <main class="welcome-main" id="mainContent">
        <section class="welcome-hero" aria-labelledby="welcomeTitle">
            <span class="welcome-eyebrow">Республика Беларусь • ТЦСОН</span>
            <h1 id="welcomeTitle">ЗаботаРядом</h1>
            <p class="welcome-lead">Веб-платформа взаимной помощи пожилым людям и волонтёрской поддержки. Здесь можно узнать, как заказать помощь, стать волонтёром и защититься от мошенников.</p>
            <div class="welcome-actions">
                <a href="/login" class="btn btn-primary welcome-login-btn">
                    <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/></svg>
                    Войти в аккаунт
                </a>
                <a href="#welcome-materials" class="btn btn-outline">Читать приветственные материалы</a>
            </div>
            <p class="welcome-hint">Вход по номеру телефона и паролю — для подопечных, волонтёров, координаторов и администраторов.</p>
        </section>

        <section id="welcome-materials" class="welcome-materials" aria-labelledby="welcomeMaterialsTitle">
            <h2 id="welcomeMaterialsTitle">Приветственные материалы</h2>
            <p class="welcome-section-note">Короткие памятки о том, как работает платформа, и что важно помнить о безопасности.</p>

            <div class="welcome-grid">
                <article class="card welcome-card">
                    <span class="welcome-card-icon" aria-hidden="true">
                        <svg class="ui-icon ui-icon-lg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/></svg>
                    </span>
                    <h3>Как получить помощь</h3>
                    <ol class="welcome-list">
                        <li>Войдите в аккаунт подопечного по телефону и паролю.</li>
                        <li>Выберите вид помощи и опишите просьбу текстом или голосом.</li>
                        <li>Дождитесь волонтёра и проверьте кодовое слово при личной встрече.</li>
                    </ol>
                </article>

                <article class="card welcome-card">
                    <span class="welcome-card-icon" aria-hidden="true">
                        <svg class="ui-icon ui-icon-lg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="m16 11 2 2 4-4"/></svg>
                    </span>
                    <h3>Как стать волонтёром</h3>
                    <ul class="welcome-list">
                        <li>Войдите в кабинет волонтёра и дождитесь проверки координатором ТЦСОН.</li>
                        <li>Берите заявки рядом с вами из живой ленты.</li>
                        <li>Подтверждайте визит кодовым словом подопечного и геолокацией.</li>
                    </ul>
                </article>

                <article class="card welcome-card">
                    <span class="welcome-card-icon" aria-hidden="true">
                        <svg class="ui-icon ui-icon-lg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
                    </span>
                    <h3>Защита от мошенников</h3>
                    <ul class="welcome-list">
                        <li>Никому не сообщайте коды из СМС, ПИН-коды и пароли.</li>
                        <li>Слова «безопасный счёт», «следователь», «замена счётчика» — повод насторожиться.</li>
                        <li>Подозрительную фразу можно проверить в разделе «Проверка на мошенничество».</li>
                    </ul>
                </article>

                <article class="card welcome-card">
                    <span class="welcome-card-icon" aria-hidden="true">
                        <svg class="ui-icon ui-icon-lg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                    </span>
                    <h3>Кодовое слово и безопасность</h3>
                    <p>Для каждой заявки создаётся проверочное слово. Волонтёр должен назвать его у входной двери. Не открывайте дверь, если слово не совпадает.</p>
                </article>

                <article class="card welcome-card">
                    <span class="welcome-card-icon" aria-hidden="true">
                        <svg class="ui-icon ui-icon-lg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/></svg>
                    </span>
                    <h3>Координаторам и администраторам</h3>
                    <p>Координатор ведёт заявки, волонтёров, SOS и оповещения своего региона. Администратор управляет системой по всей стране, доступом, категориями помощи и обучающими материалами.</p>
                </article>

                <article class="card welcome-card">
                    <span class="welcome-card-icon" aria-hidden="true">
                        <svg class="ui-icon ui-icon-lg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z"/></svg>
                    </span>
                    <h3>Полезные телефоны</h3>
                    <ul class="welcome-list welcome-contacts">
                        <li><strong>112</strong> — экстренные службы и МЧС</li>
                        <li><strong>102</strong> — милиция</li>
                        <li><strong>103</strong> — скорая медицинская помощь</li>
                        <li><strong>8-801-100-8-801</strong> — горячая линия ТЦСОН</li>
                    </ul>
                </article>
            </div>
        </section>
    </main>

    <footer class="login-footer">
        Платформа взаимной помощи «ЗаботаРядом» • ТЦСОН Республики Беларусь
    </footer>
</div>
<div id="a11yLiveRegion" class="sr-only" role="status" aria-live="polite" aria-atomic="true"></div>
<script>window.APP_CONFIG = <?php echo json_encode(['mode' => 'app', 'role' => 'guest', 'demoAutologin' => false], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;</script>
<script src="/js/speech.js?v=<?php echo @filemtime(__DIR__ . '/js/speech.js') ?: time(); ?>"></script>
<script src="/js/app.js?v=<?php echo @filemtime(__DIR__ . '/js/app.js') ?: time(); ?>"></script>
</body>
</html>
    <?php
    exit;
}

// -------------------------------------------------------------------------
// Dedicated staff/volunteer login page (not shown to seniors at "/")
// -------------------------------------------------------------------------
if (!$isAuthed || $requestUri === '/login') {
    $loginNotice = isset($_GET['expired'])
        ? 'Сессия истекла. Войдите снова.'
        : 'Вход для подопечных, волонтёров и сотрудников ТЦСОН.';
    ?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Вход — ЗаботаРядом</title>
    <link rel="stylesheet" href="/css/accessibility.css?v=<?php echo @filemtime(__DIR__ . '/css/accessibility.css') ?: time(); ?>">
</head>
<body data-initial-role="guest" data-mode="app" class="login-body">
<div class="login-shell">
    <header class="login-header">
        <a href="/" class="brand" aria-label="ЗаботаРядом — на главную">
            <svg class="ui-icon ui-icon-lg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/>
            </svg>
            ЗаботаРядом
        </a>
        <div class="a11y-controls">
            <span id="a11yModeBadge" class="badge badge-verified" style="display: none;">Режим доступности</span>
            <button id="speakPageBtn" class="btn btn-outline" title="Озвучить страницу">
                <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/><path d="M19.07 4.93a10 10 0 0 1 0 14.14"/></svg>
                Озвучить
            </button>
            <button id="toggleNarrationBtn" class="btn btn-outline" aria-pressed="true" title="Включить или выключить озвучку">
                <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/></svg>
                <span id="toggleNarrationLabel">Озвучка: вкл</span>
            </button>
        </div>
    </header>

    <main class="login-main">
        <section class="login-card" aria-labelledby="loginTitle">
            <h1 id="loginTitle">Вход в аккаунт</h1>
            <p class="login-sub">Для подопечных, волонтёров, координаторов и администраторов</p>
            <p id="gateMessage" class="login-notice"><?php echo htmlspecialchars($loginNotice); ?></p>

            <form id="sessionGateForm" autocomplete="on" novalidate>
                <div class="form-group">
                    <label class="form-label" for="gatePhone">Номер телефона</label>
                    <input type="tel" id="gatePhone" name="phone" class="form-control" placeholder="+375 29 123-45-67" inputmode="tel" autocomplete="username" autofocus required>
                </div>
                <div class="form-group">
                    <label class="form-label" for="gatePassword">Пароль</label>
                    <div class="password-wrap">
                        <input type="password" id="gatePassword" name="password" class="form-control" autocomplete="current-password" required>
                        <button type="button" class="password-toggle" id="togglePassword" aria-label="Показать пароль">Показать</button>
                    </div>
                </div>
                <div id="gateError" class="alert-banner alert-banner-danger" style="display: none; margin-bottom: 14px;" role="alert"></div>
                <button type="submit" class="btn btn-primary" id="loginSubmitBtn" style="width: 100%; min-height: 56px; font-size: 1.1em;">Войти</button>
            </form>

            <button type="button" id="showResetFormBtn" class="btn btn-outline" style="width: 100%; margin-top: 12px;">Забыли пароль?</button>

            <div id="resetPasswordBox" style="display: none; margin-top: 18px; border-top: 1px solid var(--border-color); padding-top: 16px;">
                <p style="font-size: 0.92em; color: var(--text-muted); margin-bottom: 12px;">
                    Позвоните координатору ТЦСОН и попросите одноразовый код. Код действует 30 минут.
                </p>
                <form id="resetPasswordForm" novalidate>
                    <div class="form-group">
                        <label class="form-label" for="resetPhone">Номер телефона</label>
                        <input type="tel" id="resetPhone" class="form-control" placeholder="+375 29 123-45-67" inputmode="tel" autocomplete="username" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="resetCode">Код подтверждения</label>
                        <input type="text" id="resetCode" class="form-control" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" placeholder="6 цифр" autocomplete="one-time-code" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="resetNewPassword">Новый пароль (не менее 8 символов)</label>
                        <input type="password" id="resetNewPassword" class="form-control" minlength="8" autocomplete="new-password" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="resetNewPasswordRepeat">Повторите новый пароль</label>
                        <input type="password" id="resetNewPasswordRepeat" class="form-control" minlength="8" autocomplete="new-password" required>
                    </div>
                    <div id="resetPasswordMessage" class="alert-banner" style="display: none; margin-bottom: 14px;" role="alert"></div>
                    <button type="submit" class="btn btn-primary" style="width: 100%; min-height: 52px;">Сохранить новый пароль</button>
                    <button type="button" id="cancelResetBtn" class="btn btn-outline" style="width: 100%; margin-top: 10px;">Вернуться ко входу</button>
                </form>
            </div>

            <div class="login-note">
                <a href="/">Вернуться на главную</a> к приветственным материалам.
            </div>
        </section>
    </main>

    <footer class="login-footer">
        Платформа взаимной помощи «ЗаботаРядом» • ТЦСОН Республики Беларусь
    </footer>
</div>
<div id="a11yLiveRegion" class="sr-only" role="status" aria-live="polite" aria-atomic="true"></div>
<script>window.APP_CONFIG = <?php echo json_encode(['mode' => 'app', 'role' => 'guest', 'demoAutologin' => false], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;</script>
<script src="/js/speech.js?v=<?php echo @filemtime(__DIR__ . '/js/speech.js') ?: time(); ?>"></script>
<script src="/js/app.js?v=<?php echo @filemtime(__DIR__ . '/js/app.js') ?: time(); ?>"></script>
</body>
</html>
    <?php
    exit;
}

$mode = 'app';
$roleNames = [
    'elderly' => 'Подопечный',
    'volunteer' => 'Волонтёр',
    'coordinator' => 'Координатор',
    'admin' => 'Администратор',
];
$sessionName = $isAuthed ? (string)($sessionUser['name'] ?? '') : '';
$sessionRoleName = $isAuthed ? ($roleNames[$roleCode] ?? $roleCode) : '';
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Платформа взаимной помощи «ЗаботаРядом»</title>
    <link rel="stylesheet" href="/css/accessibility.css?v=<?php echo @filemtime(__DIR__ . '/css/accessibility.css') ?: time(); ?>">
</head>
<body data-initial-role="<?php echo htmlspecialchars($viewRole ?? 'guest'); ?>" data-mode="<?php echo $mode; ?>">

<a class="skip-link" href="#mainContent">Перейти к содержимому</a>

<!-- Top Status Bar -->
<div class="quick-auth-bar">
    <div style="display: flex; align-items: center; gap: 14px; flex-wrap: wrap;">
        <span id="currentUserDisplay" style="font-weight: 700; color: var(--primary-color); display: inline-flex; align-items: center; gap: 6px;">
            <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
            <span><?php echo $isAuthed
                ? htmlspecialchars($sessionName) . ' (' . htmlspecialchars($sessionRoleName) . ')'
                : 'Вход в систему'; ?></span>
        </span>
        <?php if ($isAuthed && $roleCode !== 'elderly'): ?>
        <button type="button" id="btnChangePassword" class="btn btn-outline btn-xs" style="height: 30px;">Сменить пароль</button>
        <button type="button" id="btnLogout" class="btn btn-outline btn-xs" style="height: 30px;">Выйти</button>
        <?php elseif ($isAuthed && $roleCode === 'elderly'): ?>
        <a href="/login" class="btn btn-outline btn-xs" style="height: 30px; text-decoration: none; display: inline-flex; align-items: center;">Вход для волонтёров и ТЦСОН</a>
        <button type="button" id="btnLogout" class="btn btn-outline btn-xs" style="height: 30px;">Выйти</button>
        <?php else: ?>
        <a href="/login" class="btn btn-primary btn-xs" style="height: 30px; text-decoration: none; display: inline-flex; align-items: center;">Войти</a>
        <?php endif; ?>
        <div class="live-indicator">
            <span class="pulse-dot"></span>
            <span id="systemStatusText">СИСТЕМА ОНЛАЙН</span>
        </div>
    </div>
</div>

<header>
    <div class="container header-inner">
        <a href="<?php echo $isAuthed ? htmlspecialchars($homeUrl) : '/login'; ?>" class="brand">
            <svg class="ui-icon ui-icon-lg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/>
            </svg>
            ЗаботаРядом
        </a>

        <div class="a11y-controls">
            <span id="a11yModeBadge" class="badge badge-verified" style="display: none;">Режим доступности</span>
            <button id="speakPageBtn" class="btn btn-outline" title="Озвучить страницу">
                <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/><path d="M19.07 4.93a10 10 0 0 1 0 14.14"/></svg>
                Озвучить
            </button>
            <button id="toggleNarrationBtn" class="btn btn-outline" aria-pressed="true" title="Включить или выключить озвучку">
                <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/></svg>
                <span id="toggleNarrationLabel">Озвучка: вкл</span>
            </button>
            <button id="toggleSeniorMode" class="btn btn-outline" title="Переключить крупный режим">
                <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/><line x1="11" y1="8" x2="11" y2="14"/><line x1="8" y1="11" x2="14" y2="11"/></svg>
                Крупный шрифт
            </button>
        </div>
    </div>
</header>

<main class="container" id="mainContent">
    <h1 class="sr-only">ЗаботаРядом — платформа взаимной помощи пожилым людям</h1>
    <!-- Active Danger Alert Banner for Citizens -->
    <div id="urgentAlertBox" class="alert-banner alert-banner-danger" role="alert" aria-live="assertive" style="display: none;">
        <div>
            <h3 id="alertTitle" style="display: flex; align-items: center; gap: 8px;">
                <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                <span>Внимание!</span>
            </h3>
            <p id="alertDesc" style="margin-top: 6px;"></p>
        </div>
        <button class="btn btn-outline btn-sm" onclick="SpeechHelper.speak(document.getElementById('alertTitle').innerText + '. ' + document.getElementById('alertDesc').innerText)">
            <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/></svg>
            Прослушать
        </button>
    </div>

    <!-- ========================================================================= -->
    <!-- 1. USER SECTION: STRICTLY 2 FUNCTIONS ONLY                               -->
    <!-- ========================================================================= -->
    <?php if ($viewRole === 'user'): ?>
    <div id="view-user" class="role-view" style="display: block;">
        <!-- Active Emergency SOS Banner (Displays EMERCOM-112-BY ticket) -->
        <div id="activeSosBanner" class="alert-banner alert-banner-danger sos-pulse-banner" role="alert" aria-live="assertive" style="display: none; margin-bottom: 20px;">
            <div style="display: flex; justify-content: space-between; align-items: center; width: 100%; flex-wrap: wrap; gap: 12px;">
                <div style="display: flex; align-items: center; gap: 12px;">
                    <div style="width: 44px; height: 44px; border-radius: 50%; background: #ffffff; color: var(--danger-color); display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                        <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                    </div>
                    <div>
                        <div style="font-weight: 800; font-size: 1.15em; color: #ffffff;">СИГНАЛ SOS В ОБРАБОТКЕ (ПРИОРИТЕТ 0)</div>
                        <div style="font-size: 0.95em; color: #ffffff; opacity: 0.95; margin-top: 2px;">
                            Талон МЧС: <span id="sosTicketId" class="badge" style="background: #ffffff; color: #991b1b; font-weight: 800;">EMERCOM-112-BY-2026-XXXX</span>
                            | Координатор ТЦСОН оповещён
                        </div>
                    </div>
                </div>
                <button type="button" class="btn btn-outline btn-sm" id="cancelSosBtn" style="background: rgba(255,255,255,0.2); color: #fff; border-color: #fff;" onclick="document.getElementById('activeSosBanner').style.display='none';">
                    Скрыть оповещение
                </button>
            </div>
        </div>

        <!-- Dedicated High-Contrast Emergency SOS Button (WCAG 2.1 AAA Compliant) -->
        <div class="card card-accent-danger" style="background: #fef2f2; border: 3px solid var(--danger-color); padding: 16px 20px; margin-bottom: 20px;">
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px;">
                <div style="display: flex; align-items: center; gap: 14px;">
                    <div style="width: 52px; height: 52px; border-radius: 50%; background: #fee2e2; color: var(--danger-color); display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                        <svg class="ui-icon ui-icon-lg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                    </div>
                    <div>
                        <h2 style="font-size: 1.35em; color: var(--danger-color); margin-bottom: 4px;">Экстренная помощь подопечному</h2>
                        <p style="font-size: 0.95em; color: #7f1d1d; margin: 0;">Если вам стало плохо или угрожает опасность — нажмите тревожную кнопку. Вызов поступит координатору ТЦСОН; передача в службу 112 выполняется в зависимости от настройки интеграции.</p>
                    </div>
                </div>
                <button type="button" id="sosBtn" class="btn btn-danger btn-sos sos-btn" aria-label="Экстренная помощь SOS — вызов координатора ТЦСОН" style="min-height: 60px; min-width: 200px; font-size: 1.3em; font-weight: 900; letter-spacing: 1px; box-shadow: 0 4px 14px rgba(220, 38, 38, 0.4);" onclick="triggerSos()">
                    <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                    </svg>
                    КНОПКА SOS
                </button>
            </div>
        </div>

        <!-- 2 Function Selector Navigation -->
        <div class="user-functions-nav">
            <button class="function-card-btn active" data-user-func="func-request" id="btnFuncRequest">
                <span class="function-icon">
                    <svg class="ui-icon ui-icon-xl" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/></svg>
                </span>
                <div>
                    <div class="function-title">1. Мне нужна помощь</div>
                    <div class="function-sub">Заказать продукты, лекарства, помощь по дому</div>
                </div>
            </button>
            <button class="function-card-btn" data-user-func="func-safety" id="btnFuncSafety">
                <span class="function-icon">
                    <svg class="ui-icon ui-icon-xl" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
                </span>
                <div>
                    <div class="function-title">2. Проверка на мошенничество</div>
                    <div class="function-sub">Проверить подозрительный звонок, СМС и правила безопасности</div>
                </div>
            </button>
            <button class="function-card-btn" data-user-func="func-education" id="btnFuncEducation">
                <span class="function-icon">
                    <svg class="ui-icon ui-icon-xl" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/></svg>
                </span>
                <div>
                    <div class="function-title">3. Школа безопасности</div>
                    <div class="function-sub">Памятки, уроки и обучающие видео</div>
                </div>
            </button>
        </div>

        <!-- User Function 1: Help Request -->
        <section id="func-request" class="user-func-pane">
            <div class="card">
                <h2 style="margin-bottom: 16px;">Какая помощь вам требуется?</h2>
                
                <input type="hidden" id="selectedCategory" value="1">
                <div class="category-grid" id="categoryGrid">
                    <div class="category-card selected" data-id="1">
                        <span class="category-icon">
                            <svg class="ui-icon ui-icon-xl" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/></svg>
                        </span>
                        <div class="category-title">Продукты</div>
                    </div>
                    <div class="category-card" data-id="2">
                        <span class="category-icon">
                            <svg class="ui-icon ui-icon-xl" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m10.5 20.5 10-10a4.95 4.95 0 1 0-7-7l-10 10a4.95 4.95 0 1 0 7 7Z"/><path d="m8.5 8.5 7 7"/></svg>
                        </span>
                        <div class="category-title">Лекарства</div>
                    </div>
                    <div class="category-card" data-id="3">
                        <span class="category-icon">
                            <svg class="ui-icon ui-icon-xl" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
                        </span>
                        <div class="category-title">Быт и дом</div>
                    </div>
                    <div class="category-card" data-id="4">
                        <span class="category-icon">
                            <svg class="ui-icon ui-icon-xl" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="14" height="20" x="5" y="2" rx="2" ry="2"/><path d="M12 18h.01"/></svg>
                        </span>
                        <div class="category-title">Телефон / ЖКХ</div>
                    </div>
                    <div class="category-card" data-id="5">
                        <span class="category-icon">
                            <svg class="ui-icon ui-icon-xl" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="13" cy="4" r="2"/><path d="M14.5 9a3 3 0 0 0-3 3v5l-3 4"/><path d="M11.5 14 7 11"/><path d="m15.5 14 3.5 3.5"/></svg>
                        </span>
                        <div class="category-title">Прогулка</div>
                    </div>
                    <div class="category-card" data-id="6">
                        <span class="category-icon">
                            <svg class="ui-icon ui-icon-xl" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                        </span>
                        <div class="category-title">Беседа</div>
                    </div>
                </div>

                <!-- Voice Dictation Feature -->
                <div class="card card-accent-primary" style="background: #eff6ff;">
                    <div class="voice-bar">
                        <button type="button" id="micBtn" class="mic-btn" title="Нажмите и говорите" aria-label="Голосовой ввод заявки">
                            <svg class="ui-icon ui-icon-lg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3Z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><line x1="12" y1="19" x2="12" y2="22"/></svg>
                        </button>
                        <div>
                            <strong>Голосовой ввод заявки</strong>
                            <p style="font-size: 0.9em; color: #1e3a8a;">Нажмите на микрофон и скажите вслух, что вам нужно привезти или сделать.</p>
                        </div>
                    </div>
                </div>

                <form id="helpForm">
                    <div class="form-group">
                        <label class="form-label" for="requestDescription">Опишите вашу просьбу:</label>
                        <textarea id="requestDescription" class="form-control" placeholder="Например: купите, пожалуйста, молоко и хлеб..."></textarea>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="requestPurchaseList">Список покупок (если нужны продукты или лекарства):</label>
                        <textarea id="requestPurchaseList" class="form-control" placeholder="Например: молоко 1 л, хлеб, творог 2 упаковки" maxlength="2000"></textarea>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="requestPurchaseBudget">Сумма на покупки, BYN (необязательно):</label>
                        <input type="number" id="requestPurchaseBudget" class="form-control" min="0" max="10000" step="0.01" inputmode="decimal" placeholder="Например: 25.00">
                    </div>
                    <div class="form-group">
                        <label class="checkbox-label" for="requestReceiptRequired" style="display: flex; align-items: center; gap: 10px; cursor: pointer;">
                            <input type="checkbox" id="requestReceiptRequired" style="width: 24px; height: 24px; min-width: 24px;">
                            <span>Нужен чек за покупки</span>
                        </label>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="requestRegion">Регион Республики Беларусь:</label>
                        <select id="requestRegion" class="form-control">
                            <?php foreach ($regionsList as $rg): ?>
                                <option value="<?php echo htmlspecialchars($rg['code']); ?>" data-lat="<?php echo htmlspecialchars((string)$rg['center_lat']); ?>" data-lon="<?php echo htmlspecialchars((string)$rg['center_lon']); ?>" <?php echo $rg['code'] === $profileRegion ? 'selected' : ''; ?>><?php echo htmlspecialchars($rg['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <fieldset class="form-group" style="border: 0; padding: 0; margin-bottom: 18px;">
                        <legend class="form-label" style="padding: 0;">Где нужна помощь?</legend>
                        <div class="address-mode-options">
                            <label class="address-mode-option" for="requestAddressModeResidence">
                                <input type="radio" name="requestAddressMode" id="requestAddressModeResidence" value="residence" checked>
                                <span>По месту проживания</span>
                            </label>
                            <label class="address-mode-option" for="requestAddressModeOther">
                                <input type="radio" name="requestAddressMode" id="requestAddressModeOther" value="other">
                                <span>Другой адрес (поликлиника, магазин, ресторан и т. п.)</span>
                            </label>
                        </div>
                    </fieldset>
                    <div class="form-group">
                        <label class="form-label" for="requestAddress" id="requestAddressLabel">Адрес места проживания:</label>
                        <input type="text" id="requestAddress" class="form-control" placeholder="Город, улица, дом, квартира" readonly aria-readonly="true">
                        <p id="requestAddressHint" style="margin-top: 6px; font-size: 0.86em; color: var(--text-muted);">Волонтёры подбираются по этому адресу. Чтобы помочь в другом месте, выберите «Другой адрес».</p>
                    </div>
                    <div class="form-group consent-group" style="margin: 16px 0;">
                        <label class="checkbox-label" for="requestConsentCheckbox" style="display: flex; align-items: flex-start; gap: 12px; cursor: pointer;">
                            <input type="checkbox" id="requestConsentCheckbox" name="consent" required style="width: 24px; height: 24px; min-width: 24px; margin-top: 2px;">
                            <span style="font-size: 0.9em; line-height: 1.4;">
                                Я даю согласие на обработку моих персональных данных (адрес проживания, номер телефона) уполномоченными сотрудниками ТЦСОН и верифицированными волонтёрами в соответствии с <strong>Законом Республики Беларусь № 99-З «О защите персональных данных»</strong>.
                            </span>
                        </label>
                    </div>
                    <button type="submit" class="btn btn-success" style="width: 100%; font-size: 1.2em;">
                        <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                        Отправить заявку волонтёрам
                    </button>
                </form>

                <!-- Modal / Banner for Secret Code -->
                <div id="secretCodeBanner" class="secret-code-banner" style="display: none;">
                    <h3 style="display: flex; align-items: center; justify-content: center; gap: 8px;">
                        <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                        <span>Заявка отправлена! Ваша безопасность:</span>
                    </h3>
                    <p>Когда придёт волонтёр, сообщите ему кодовое слово только при личной встрече. Он введёт его в приложении:</p>
                    <span id="displaySecretWord" class="secret-word">Василёк</span>
                    <p style="color: var(--danger-color); font-weight: bold; display: flex; align-items: center; justify-content: center; gap: 6px;">
                        <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                        Не открывайте дверь, если человек не знает это слово!
                    </p>
                </div>
            </div>

            <!-- My Active Requests (for Elderly) -->
            <div class="card">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px;">
                    <h3 style="display: flex; align-items: center; gap: 8px;">
                        <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/></svg>
                        <span>Мои активные заявки и кодовые слова</span>
                    </h3>
                    <button class="btn btn-outline btn-sm" onclick="loadElderlyRequests()">
                        <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.19"/></svg>
                        Обновить
                    </button>
                </div>
                <p style="color: var(--text-muted); margin-bottom: 16px;">Здесь отображаются ваши текущие просьбы и проверочные слова к ним:</p>
                <div id="elderlyRequestsList">
                    <p>Загрузка ваших заявок...</p>
                </div>
            </div>
        </section>

        <!-- User Function 2: Safety & Anti-Fraud Scanner -->
        <section id="func-safety" class="user-func-pane" style="display: none;">
            <div class="card card-accent-danger">
                <h2 style="display: flex; align-items: center; gap: 8px;">
                    <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <span>Проверка подозрительного звонка или СМС</span>
                </h2>
                <p style="margin: 8px 0 16px 0;">Вам позвонили из банка, милиции или водоканала? Вставьте текст или перескажите фразу сюда для мгновенной проверки:</p>
                
                <div class="voice-bar">
                    <button type="button" id="micFraudBtn" class="mic-btn" style="width: 50px; height: 50px;" title="Надиктовать голосом" aria-label="Надиктовать текст для проверки">
                        <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3Z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><line x1="12" y1="19" x2="12" y2="22"/></svg>
                    </button>
                    <span style="font-size: 0.9em; color: var(--text-muted);">Нажмите микрофон, чтобы надиктовать фразу</span>
                </div>

                <div class="form-group">
                    <label class="form-label" for="fraudCheckInput">Текст подозрительного звонка или СМС:</label>
                    <textarea id="fraudCheckInput" class="form-control" placeholder="Например: Позвонили в мессенджер, сказали что на меня берут кредит и просят код из смс..."></textarea>
                </div>

                <div style="margin-bottom: 16px;">
                    <span style="font-size: 0.85em; color: var(--text-muted); font-weight: 600; display: block; margin-bottom: 8px;">Быстрая проверка частых ситуаций (нажмите для теста):</span>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap;" id="fraudSampleButtons">
                        <button type="button" class="btn btn-outline btn-xs fraud-sample-btn" data-text="Звонит сотрудник службы безопасности банка, просит срочно продиктовать секретный код из СМС">Код из СМС от «банка»</button>
                        <button type="button" class="btn btn-outline btn-xs fraud-sample-btn" data-text="Звонят из Энергосбыта, говорят срочно заменить счетчик за деньги и назвать данные">Энергосбыт / замена счётчика</button>
                        <button type="button" class="btn btn-outline btn-xs fraud-sample-btn" data-text="Звонит следователь, пугает уголовным делом и требует перевести деньги на безопасный счет">Следователь / «безопасный счёт»</button>
                        <button type="button" class="btn btn-outline btn-xs fraud-sample-btn" data-text="Соседка попросила одолжить соль до вечера">Бытовая просьба (Безопасно)</button>
                    </div>
                </div>
                <button id="runFraudCheckBtn" class="btn btn-danger" style="font-size: 1.1em;">
                    <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    Проверить на мошенничество
                </button>
                
                <div id="fraudResultBox" style="display: none; margin-top: 16px; padding: 16px; border-radius: 12px; border: 2px solid;"></div>
                <p style="margin: 14px 0 0 0; font-size: 0.85em; color: var(--text-muted);">
                    Проверка объединяет ИИ-анализ (OpenRouter) и встроенные правила безопасности. Если ИИ временно недоступен, решение принимают локальные правила, поэтому проверка работает всегда.
                </p>
            </div>

        </section>

        <!-- User Function 3: Education & Safety School -->
        <section id="func-education" class="user-func-pane" style="display: none;">
            <div class="card">
                <h2 style="display: flex; align-items: center; gap: 8px;">
                    <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/><path d="M6 6h10"/><path d="M6 10h10"/></svg>
                    <span>Памятки и уроки безопасности</span>
                </h2>
                <p style="margin-bottom: 16px;">Простые правила, которые защитят вас от телефонных и бытовых мошенников, подскажут как пользоваться телефоном и оказывать первую помощь:</p>
                <div style="margin-bottom: 14px; display: flex; gap: 8px; flex-wrap: wrap;">
                    <input type="text" id="educationSearchInput" class="form-control" aria-label="Поиск по памяткам" placeholder="Поиск по памяткам (например: мошенники, давление, ЕРИП, перелом, лекарства)..." oninput="handleEducationSearch(this.value)" style="flex: 1; min-width: 220px;">
                    <button type="button" class="btn btn-outline btn-sm" onclick="clearEducationSearch()" title="Сбросить поиск">
                        Сброс
                    </button>
                </div>
                <div id="educationCategoryTabs" style="display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 16px;"></div>
                <div id="educationList"></div>
            </div>

            <div class="card">
                <h2 style="display: flex; align-items: center; gap: 8px;">
                    <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m10 9 5 3-5 3Z"/></svg>
                    <span>Обучающие видео</span>
                </h2>
                <p style="margin-bottom: 16px;">Короткие видеоматериалы о безопасности, здоровье и общении. Ссылки открываются в новой вкладке.</p>
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 14px;">
                    <a class="card" href="https://www.youtube.com/results?search_query=как+распознать+телефонных+мошенников+пожилым" target="_blank" rel="noopener noreferrer" style="text-decoration: none; color: inherit; border-left: 4px solid var(--danger-color);">
                        <strong style="display: block; margin-bottom: 6px;">Как распознать телефонного мошенника</strong>
                        <p style="color: var(--text-muted); margin-bottom: 10px;">Подборка роликов о звонках «из банка», кодах из СМС и «безопасных счетах».</p>
                        <span class="btn btn-outline btn-sm">Смотреть видео</span>
                    </a>
                    <a class="card" href="https://www.youtube.com/results?search_query=первая+помощь+пожилым+дома" target="_blank" rel="noopener noreferrer" style="text-decoration: none; color: inherit; border-left: 4px solid var(--accent-color);">
                        <strong style="display: block; margin-bottom: 6px;">Первая помощь дома</strong>
                        <p style="color: var(--text-muted); margin-bottom: 10px;">Что делать при давлении, падении и тревожных симптомах до приезда врача.</p>
                        <span class="btn btn-outline btn-sm">Смотреть видео</span>
                    </a>
                    <a class="card" href="https://www.youtube.com/results?search_query=как+пользоваться+смартфоном+пожилым+людям" target="_blank" rel="noopener noreferrer" style="text-decoration: none; color: inherit; border-left: 4px solid var(--primary-color);">
                        <strong style="display: block; margin-bottom: 6px;">Смартфон без страха</strong>
                        <p style="color: var(--text-muted); margin-bottom: 10px;">Крупный шрифт, громкость, звонки и видеосвязь с родными.</p>
                        <span class="btn btn-outline btn-sm">Смотреть видео</span>
                    </a>
                </div>
            </div>
        </section>

        <!-- Privacy & Right to be Forgotten Card (Law 99-Z) -->
        <div class="card" style="margin-top: 20px; border-top: 2px solid var(--border-color);">
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
                <div>
                    <h3 style="display: flex; align-items: center; gap: 8px; font-size: 1.15em;">
                        <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                        </svg>
                        <span>Защита персональных данных (Закон РБ № 99-З)</span>
                    </h3>
                    <p style="color: var(--text-muted); font-size: 0.9em; margin: 4px 0 0 0;">
                        Вы можете в любой момент отозвать электронное согласие и безвозвратно обезличить профиль (Право на забвение).
                    </p>
                </div>
                <button type="button" id="btnAnonymizeProfile" class="btn btn-outline btn-sm" style="color: var(--danger-color); border-color: var(--danger-color); min-height: 60px; min-width: 60px;" onclick="requestRightToBeForgotten()">
                    <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                        <line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/>
                    </svg>
                    Отозвать согласие и удалить данные
                </button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($viewRole === 'admin'): ?>
    <!-- ========================================================================= -->
    <!-- 2. ADMIN SECTION: MANAGEMENT & ANALYTICS                                  -->
    <!-- ========================================================================= -->
    <div id="view-admin" class="role-view" style="display: block;">
        <!-- Coordinator Priority 0 SOS Incident Console Banner -->
        <div id="coordinatorSosBannerContainer" role="alert" aria-live="assertive" style="display: none;"></div>

        <div class="card" style="border-top: 6px solid var(--text-color);">
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 16px;">
                <div>
                    <h2 style="display: flex; align-items: center; gap: 8px;">
                        <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="2" width="16" height="20" rx="2" ry="2"/><path d="M9 22v-4h6v4"/><path d="M8 6h.01"/><path d="M16 6h.01"/><path d="M8 10h.01"/><path d="M16 10h.01"/><path d="M8 14h.01"/><path d="M16 14h.01"/></svg>
                        <span><?php echo $isCoordinator ? 'Панель координатора ТЦСОН' : 'Панель администратора ТЦСОН'; ?></span>
                    </h2>
                    <p style="color: var(--text-muted);">
                        <?php if ($isCoordinator): ?>
                            Оперативная работа с заявками, волонтёрами и SOS в регионе: <strong><?php echo htmlspecialchars($coordinatorRegionName); ?></strong>.
                        <?php else: ?>
                            Управление заявками по всей Беларуси, верификация волонтёров и аналитика социальной обстановки.
                        <?php endif; ?>
                    </p>
                </div>
                <span class="admin-badge"><?php echo $isCoordinator ? htmlspecialchars($coordinatorRegionName) : 'РЕСПУБЛИКА БЕЛАРУСЬ'; ?></span>
            </div>

            <!-- Admin Sub-Navigation -->
            <div class="admin-subnav" role="group" aria-label="Разделы панели администратора">
                <button class="admin-subnav-btn active" data-admin-tab="admin-analytics" id="btnAdminAnalytics">
                    <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
                    <?php echo $isCoordinator ? 'Аналитика района' : 'Аналитика и отчёты'; ?>
                </button>
                <button class="admin-subnav-btn" data-admin-tab="admin-volunteers" id="btnAdminVolunteers">
                    <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="m16 11 2 2 4-4"/></svg>
                    <?php echo $isCoordinator ? 'Волонтёры района' : 'Верификация волонтёров'; ?> <span id="pendingCountBadge" class="badge badge-warning" style="margin-left: 4px;">0</span>
                </button>
                <button class="admin-subnav-btn" data-admin-tab="admin-requests" id="btnAdminRequests">
                    <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/></svg>
                    <?php echo $isCoordinator ? 'Заявки района' : 'Управление заявками'; ?>
                </button>
                <button class="admin-subnav-btn" data-admin-tab="admin-alerts" id="btnAdminAlerts">
                    <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/></svg>
                    <?php echo $isCoordinator ? 'Оповещения района' : 'Экстренные оповещения'; ?>
                </button>
                <button class="admin-subnav-btn" data-admin-tab="admin-watchdog" id="btnAdminWatchdog">
                    <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    Контроль сроков (Watchdog) <span id="overdueTasksCountBadge" class="badge badge-cancelled" style="margin-left: 4px; display: none;">0</span>
                </button>
                <?php if ($isAdmin): ?>
                <button class="admin-subnav-btn" data-admin-tab="admin-elderly" id="btnAdminElderly">
                    <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    Подопечные и адреса
                </button>
                <button class="admin-subnav-btn" data-admin-tab="admin-access" id="btnAdminAccess">
                    <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                    Доступ и пароли
                </button>
                <button class="admin-subnav-btn" data-admin-tab="admin-content" id="btnAdminContent">
                    <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
                    Виды заявок и обучение
                </button>
                <?php endif; ?>
            </div>

            <!-- Tab 1: Analytics & Reports -->
            <div id="admin-analytics" class="admin-tab-pane">
                <p style="color: var(--text-muted); margin: 0 0 12px 0;">
                    <?php if ($isCoordinator): ?>
                        Показатели региона: <strong><?php echo htmlspecialchars($coordinatorRegionName); ?></strong>.
                    <?php else: ?>
                        Показатели по всей Республике Беларусь.
                    <?php endif; ?>
                </p>
                <div class="stat-grid" id="analyticsKpiGrid">
                    <div class="stat-card">
                        <div class="stat-num" id="statTotalRequests">-</div>
                        <div>Всего заявок</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-num" id="statActiveRequests" style="color: var(--warning-color);">-</div>
                        <div>Требуют помощи сейчас</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-num" id="statCompletedRequests" style="color: var(--accent-color);">-</div>
                        <div>Успешно выполнены</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-num" id="statVerifiedVolunteers" style="color: var(--primary-color);">-</div>
                        <div>Верифицированных волонтёров</div>
                    </div>
                </div>

                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 20px; margin-top: 20px;">
                    <!-- Categories Breakdown -->
                    <div class="card" style="margin-bottom: 0;">
                        <h3>Распределение потребностей по категориям</h3>
                        <div id="categoryAnalyticsBars" style="margin-top: 16px;">
                            <p>Загрузка статистики...</p>
                        </div>
                    </div>

                    <!-- Top Volunteers Leaderboard in Admin -->
                    <div class="card" style="margin-bottom: 0;">
                        <h3 style="display: flex; align-items: center; gap: 8px;">
                            <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"/><path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"/><path d="M4 22h16"/><path d="M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22"/><path d="M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22"/><path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"/></svg>
                            <span>Лидеры волонтёрского движения Беларуси</span>
                        </h3>
                        <p style="color: var(--text-muted); font-size: 0.9em; margin-bottom: 12px;">Рейтинг формируется на основе подтверждённых визитов и отзывов:</p>
                        <div id="adminLeaderboardList"></div>
                    </div>
                </div>
            </div>

            <!-- Tab 2: Volunteer Verification Queue -->
            <div id="admin-volunteers" class="admin-tab-pane" style="display: none;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; flex-wrap: wrap; gap: 10px;">
                    <div>
                        <h3>Верификация и проверка волонтёров</h3>
                        <p style="color: var(--text-muted); font-size: 0.9em;">Только верифицированные волонтёры допускаются к контакту с пожилыми гражданами.</p>
                    </div>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                        <button class="btn btn-outline btn-sm" onclick="loadAllVolunteers('all')">Все</button>
                        <button class="btn btn-outline btn-sm" onclick="loadAllVolunteers('pending')">Ожидают проверки</button>
                        <button class="btn btn-outline btn-sm" onclick="loadAllVolunteers('verified')">Верифицированные</button>
                    </div>
                </div>

                <!-- Rating filter: only show volunteers at or above the chosen rating -->
                <div class="card" style="margin-bottom: 16px; padding: 14px 18px;">
                    <div style="display: flex; align-items: flex-end; gap: 12px; flex-wrap: wrap;">
                        <div class="form-group" style="margin-bottom: 0; min-width: 220px;">
                            <label class="form-label" for="volunteerMinRating">Фильтр по рейтингу (не ниже):</label>
                            <input type="number" id="volunteerMinRating" class="form-control" min="0" max="5" step="0.1" placeholder="например, 4.5">
                        </div>
                        <button type="button" class="btn btn-primary btn-sm" style="min-height: 44px;" onclick="applyRatingFilter()">Применить</button>
                        <button type="button" class="btn btn-outline btn-sm" style="min-height: 44px;" onclick="resetRatingFilter()">Сбросить</button>
                        <span id="ratingFilterHint" style="color: var(--text-muted); font-size: 0.9em;"></span>
                    </div>
                </div>

                <div class="data-table-container">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>ФИО волонтёра</th>
                                <th>Телефон</th>
                                <th>Навыки</th>
                                <th>Рейтинг / Задания</th>
                                <th>Статус верификации</th>
                                <th>Действия</th>
                            </tr>
                        </thead>
                        <tbody id="volunteersTableBody">
                            <tr><td colspan="7" style="text-align: center;">Загрузка волонтёров...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Tab 3: Help Requests Management -->
            <div id="admin-requests" class="admin-tab-pane" style="display: none;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; flex-wrap: wrap; gap: 10px;">
                    <div>
                        <h3><?php echo $isCoordinator ? 'Реестр заявок: ' . htmlspecialchars($coordinatorRegionName) : 'Реестр заявок Республики Беларусь'; ?></h3>
                        <p style="color: var(--text-muted); font-size: 0.9em;">Полный контроль исполнения обращений граждан</p>
                    </div>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
                        <button class="btn btn-outline btn-sm" onclick="loadAdminRequests('all')">Все</button>
                        <button class="btn btn-outline btn-sm" onclick="loadAdminRequests('open')">Открытые</button>
                        <button class="btn btn-outline btn-sm" onclick="loadAdminRequests('in_progress')">В работе</button>
                        <button class="btn btn-outline btn-sm" onclick="loadAdminRequests('completed')">Выполненные</button>
                        <?php if ($isAdmin): ?>
                        <select id="adminRegionFilter" class="form-control" aria-label="Фильтр заявок по региону" style="width: auto; max-width: 240px; min-height: 44px;" onchange="loadAdminRequests('all', this.value)">
                            <option value="">Вся Беларусь</option>
                            <?php foreach ($regionsList as $rg): ?>
                                <option value="<?php echo htmlspecialchars($rg['code']); ?>"><?php echo htmlspecialchars($rg['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php endif; ?>
                    </div>
                </div>

                <div id="adminRequestsTableBody" class="admin-request-list" aria-live="polite">
                    <p style="text-align: center; color: var(--text-muted);">Загрузка заявок...</p>
                </div>
            </div>

            <!-- Tab 4: Safety Alerts -->
            <div id="admin-alerts" class="admin-tab-pane" style="display: none;">
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 20px;">
                    <div>
                        <h3 style="display: flex; align-items: center; gap: 8px;">
                            <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/></svg>
                            <span>Опубликовать экстренное оповещение</span>
                        </h3>
                        <p style="color: var(--text-muted); font-size: 0.9em; margin-bottom: 16px;">Предупреждение мгновенно появится на главной странице подопечных.</p>
                        
                        <form id="alertForm">
                            <div class="form-group">
                                <label class="form-label" for="alertInputTitle">Заголовок предупреждения:</label>
                                <input type="text" id="alertInputTitle" class="form-control" placeholder="Например: Внимание: лже-электрики в микрорайоне" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="alertInputDesc">Подробное описание и совет гражданам:</label>
                                <textarea id="alertInputDesc" class="form-control" placeholder="Не пускайте посторонних без предъявления служебного удостоверения..." required></textarea>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="alertInputSeverity">Уровень угрозы:</label>
                                <select id="alertInputSeverity" class="form-control">
                                    <option value="danger">Высокая опасность (Красный)</option>
                                    <option value="warning" selected>Предупреждение (Жёлтый)</option>
                                    <option value="info">Информация (Синий)</option>
                                </select>
                            </div>
                            <button type="submit" class="btn btn-primary" style="width: 100%;">
                                <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
                                Опубликовать предупреждение
                            </button>
                        </form>
                    </div>

                    <div>
                        <h3>Активные предупреждения по всей стране</h3>
                        <p style="color: var(--text-muted); font-size: 0.9em; margin-bottom: 16px;">Управление действующими оповещениями:</p>
                        <div id="activeAlertsAdminList">
                            <p>Загрузка оповещений...</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tab 5: Coordinator Watchdog View -->
            <div id="admin-watchdog" class="admin-tab-pane" style="display: none;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; flex-wrap: wrap; gap: 10px;">
                    <div>
                        <h3>Мониторинг зависших заявок (Watchdog)</h3>
                        <p style="color: var(--text-muted); font-size: 0.9em;">
                            Автоматический контроль нормативов времени: Лекарства (60 мин), Продукты (120 мин), Быт (180 мин).
                        </p>
                    </div>
                    <div style="display: flex; gap: 8px;">
                        <button type="button" class="btn btn-primary btn-sm" onclick="runWatchdogScan()">
                            <svg class="ui-icon ui-icon-xs" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.19"/>
                            </svg>
                            Запустить сканирование
                        </button>
                        <button type="button" class="btn btn-outline btn-sm" onclick="loadWatchdogTasks()">
                            <svg class="ui-icon ui-icon-xs" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>
                            </svg>
                            Обновить
                        </button>
                    </div>
                </div>
                <div class="data-table-container">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>№</th>
                                <th>Категория</th>
                                <th>Подопечный / Адрес</th>
                                <th>Волонтёр</th>
                                <th>В работе (мин)</th>
                                <th>Статус</th>
                                <th>Действие</th>
                            </tr>
                        </thead>
                        <tbody id="watchdogTableBody">
                            <tr><td colspan="7" style="text-align: center;">Загрузка просроченных заявок...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <?php if ($isAdmin): ?>
            <!-- Tab: Elderly profiles and residence addresses -->
            <div id="admin-elderly" class="admin-tab-pane" style="display: none;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; flex-wrap: wrap; gap: 10px;">
                    <div>
                        <h3>Подопечные и адреса проживания</h3>
                        <p style="color: var(--text-muted); font-size: 0.9em;">
                            Измените адрес проживания подопечного — регион и координаты для подбора волонтёров пересчитаются автоматически.
                        </p>
                    </div>
                    <button type="button" class="btn btn-outline btn-sm" onclick="loadElderlyProfiles()">Обновить</button>
                </div>
                <div class="form-group" style="max-width: 440px; margin-bottom: 16px;">
                    <label class="form-label" for="elderlyProfileSearch">Поиск по ФИО, телефону или адресу:</label>
                    <input type="search" id="elderlyProfileSearch" class="form-control" placeholder="Например, Ковалёва или +375291112233" oninput="filterElderlyProfiles(this.value)">
                </div>
                <div class="data-table-container">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>ФИО</th>
                                <th>Телефон</th>
                                <th>Регион</th>
                                <th>Адрес проживания</th>
                                <th>Активных заявок</th>
                                <th>Действия</th>
                            </tr>
                        </thead>
                        <tbody id="elderlyProfilesTableBody">
                            <tr><td colspan="7" style="text-align: center;">Загрузка подопечных...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Tab 6: Access Recovery (coordinator-issued one-time codes) -->
            <div id="admin-access" class="admin-tab-pane" style="display: none;">
                <div style="max-width: 620px;">
                    <h3 style="display: flex; align-items: center; gap: 8px;">
                        <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                        <span>Восстановление доступа подопечного</span>
                    </h3>
                    <p style="color: var(--text-muted); font-size: 0.95em; margin-bottom: 16px;">
                        Введите телефон подопечного или волонтёра. Код действует 30 минут, используется один раз и после смены пароля завершает все прежние сеансы.
                    </p>
                    <form id="resetCodeForm">
                        <div class="form-group">
                            <label class="form-label" for="resetCodePhone">Телефон пользователя:</label>
                            <input type="tel" id="resetCodePhone" class="form-control" placeholder="+375291112233" required>
                        </div>
                        <button type="submit" class="btn btn-primary" style="width: 100%; min-height: 52px;">Создать одноразовый код</button>
                    </form>
                    <div id="resetCodeError" class="alert-banner alert-banner-danger" role="alert" style="display: none; margin-top: 16px;"></div>
                    <div id="resetCodeResult" class="card card-accent-success" style="display: none; margin-top: 16px;">
                        <p style="font-size: 0.95em;">Передайте код родственнику по телефону. Не отправляйте его в мессенджеры.</p>
                        <div id="resetCodeValue" style="font-size: 2em; font-weight: 900; letter-spacing: 6px; text-align: center; margin: 12px 0; color: var(--accent-color);"></div>
                        <p id="resetCodeUser" style="text-align: center; color: var(--text-muted);"></p>
                        <p id="resetCodeTtl" style="text-align: center; color: var(--text-muted); font-size: 0.9em;"></p>
                    </div>
                </div>

                <div class="card" style="margin-top: 20px;">
                    <h3>Координаторы и регионы</h3>
                    <p style="color: var(--text-muted); font-size: 0.9em;">
                        Назначьте координатору регион. Он будет видеть только заявки, волонтёров, SOS и оповещения этого региона.
                    </p>
                    <div id="coordinatorRegionsList">
                        <p>Загрузка координаторов...</p>
                    </div>
                </div>
            </div>

            <!-- Tab 7: Request types (categories) + educational materials -->
            <div id="admin-content" class="admin-tab-pane" style="display: none;">
                <div class="admin-content-grid">
                    <!-- Request types -->
                    <div class="card" style="margin-bottom: 0;">
                        <h3>Виды заявок (категории помощи)</h3>
                        <p style="color: var(--text-muted); font-size: 0.9em; margin-bottom: 14px;">
                            Добавляйте новые виды помощи и редактируйте существующие. Категорию, по которой уже есть заявки, удалить нельзя.
                        </p>
                        <form id="categoryForm" onsubmit="return submitCategoryForm(event)">
                            <input type="hidden" id="catId" value="">
                            <div class="form-group">
                                <label class="form-label" for="catCode">Код (латиницей, уникальный):</label>
                                <input type="text" id="catCode" class="form-control" placeholder="cleaning" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="catTitle">Название для подопечных:</label>
                                <input type="text" id="catTitle" class="form-control" placeholder="Помощь по дому" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="catIcon">Иконка (служебное имя):</label>
                                <input type="text" id="catIcon" class="form-control" placeholder="broom" value="help-circle">
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="catDescription">Описание:</label>
                                <input type="text" id="catDescription" class="form-control" placeholder="Что входит в этот вид помощи">
                            </div>
                            <div style="display: flex; gap: 8px;">
                                <button type="submit" class="btn btn-primary" id="catSubmitBtn">Добавить вид заявки</button>
                                <button type="button" class="btn btn-outline" onclick="resetCategoryForm()">Очистить</button>
                            </div>
                        </form>
                        <div id="categoryFormMessage" class="alert-banner" role="status" aria-live="polite" style="display: none; margin-top: 14px;"></div>

                        <div class="data-table-container" style="margin-top: 18px;">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>Код</th>
                                        <th>Название</th>
                                        <th>Заявок</th>
                                        <th>Действия</th>
                                    </tr>
                                </thead>
                                <tbody id="categoriesTableBody">
                                    <tr><td colspan="5" style="text-align: center;">Загрузка видов заявок...</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Educational materials -->
                    <div class="card" style="margin-bottom: 0;">
                        <h3>Набор обучающих материалов</h3>
                        <p style="color: var(--text-muted); font-size: 0.9em; margin-bottom: 14px;">
                            Памятки по безопасности, здоровью и волонтёрству. Материалы также используются при реабилитации волонтёров с низким рейтингом.
                        </p>
                        <form id="educationForm" onsubmit="return submitEducationForm(event)">
                            <input type="hidden" id="eduId" value="">
                            <div class="form-group">
                                <label class="form-label" for="eduTitle">Заголовок:</label>
                                <input type="text" id="eduTitle" class="form-control" placeholder="Как распознать телефонных мошенников" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="eduType">Тип материала:</label>
                                <select id="eduType" class="form-control">
                                    <option value="memo">Памятка (текст)</option>
                                    <option value="audio">Аудио</option>
                                    <option value="video">Видео</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="eduCategory">Категория:</label>
                                <input type="text" id="eduCategory" class="form-control" placeholder="Безопасность" value="Безопасность">
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="eduAudioUrl">Ссылка на аудио/видео (необязательно):</label>
                                <input type="url" id="eduAudioUrl" class="form-control" placeholder="https://.../memo.mp3" maxlength="255">
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="eduContent">Текст материала:</label>
                                <textarea id="eduContent" class="form-control" rows="3" placeholder="Короткий и понятный текст памятки" required></textarea>
                            </div>
                            <div style="display: flex; gap: 8px;">
                                <button type="submit" class="btn btn-primary" id="eduSubmitBtn">Добавить материал</button>
                                <button type="button" class="btn btn-outline" onclick="resetEducationForm()">Очистить</button>
                            </div>
                        </form>
                        <div id="educationFormMessage" class="alert-banner" role="status" aria-live="polite" style="display: none; margin-top: 14px;"></div>

                        <p style="color: var(--text-muted); font-size: 0.9em; margin: 14px 0 0 0;">
                            Чтобы изменить материал, нажмите «Изменить» в строке таблицы — данные подставятся в форму, затем нажмите «Сохранить изменения».
                        </p>

                        <div class="data-table-container" style="margin-top: 12px;">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>Заголовок</th>
                                        <th>Тип</th>
                                        <th>Категория</th>
                                        <th>Действия</th>
                                    </tr>
                                </thead>
                                <tbody id="adminEducationTableBody">
                                    <tr><td colspan="5" style="text-align: center;">Загрузка материалов...</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Admin modal: edit elderly residence address -->
            <div id="editElderlyAddressModal" class="modal-backdrop" style="display: none;" role="dialog" aria-modal="true" aria-labelledby="editElderlyAddressTitle" onclick="if (event.target === this) closeElderlyAddressModal()">
                <div class="modal-dialog" style="max-width: 520px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px;">
                        <h3 id="editElderlyAddressTitle" style="display: flex; align-items: center; gap: 8px;">
                            <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
                            <span>Изменить адрес подопечного</span>
                        </h3>
                        <button type="button" class="btn btn-outline btn-xs" onclick="closeElderlyAddressModal()" aria-label="Закрыть">&times;</button>
                    </div>
                    <p id="editElderlyName" style="font-weight: 700; margin-bottom: 12px;"></p>
                    <form id="editElderlyAddressForm" onsubmit="return submitElderlyAddress(event)">
                        <input type="hidden" id="editElderlyId" value="">
                        <div class="form-group">
                            <label class="form-label" for="editElderlyAddress">Новый адрес проживания:</label>
                            <input type="text" id="editElderlyAddress" class="form-control" maxlength="500" required placeholder="Город, улица, дом, квартира">
                            <p style="margin-top: 6px; font-size: 0.86em; color: var(--text-muted);">Регион и координаты определяются автоматически по введённому адресу.</p>
                        </div>
                        <div class="form-group">
                            <label class="checkbox-label" for="editElderlySyncRequests" style="display: flex; align-items: center; gap: 10px; cursor: pointer;">
                                <input type="checkbox" id="editElderlySyncRequests" checked style="width: 20px; height: 20px; min-width: 20px;">
                                <span>Обновить адрес в открытых и активных заявках подопечного</span>
                            </label>
                        </div>
                        <div id="editElderlyAddressMessage" class="alert-banner" role="status" aria-live="polite" style="display: none; margin-top: 12px;"></div>
                        <div style="display: flex; gap: 10px; justify-content: flex-end; flex-wrap: wrap; margin-top: 16px;">
                            <button type="button" class="btn btn-outline" onclick="closeElderlyAddressModal()">Отмена</button>
                            <button type="submit" class="btn btn-primary" id="editElderlyAddressSubmit">Сохранить адрес</button>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($viewRole === 'volunteer'): ?>
    <!-- ========================================================================= -->
    <!-- 3. VOLUNTEER SECTION: TASKS, VERIFICATION, BADGE & EDUCATION             -->
    <!-- ========================================================================= -->
    <div id="view-volunteer" class="role-view" style="display: block;">
        <!-- Volunteer Verification Status Banner -->
        <div id="volunteerVerificationNotice" class="card">
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                <div>
                    <h3 id="volVerifyTitle" style="display: flex; align-items: center; gap: 8px;">
                        <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                        <span>Проверка статуса волонтёра…</span>
                    </h3>
                    <p id="volVerifyDesc" style="color: var(--text-muted); margin-top: 4px;">Загружаем данные вашего профиля.</p>
                </div>
                <div style="display: flex; flex-direction: column; align-items: flex-end; gap: 8px;">
                    <div style="font-size: 0.9em; color: var(--text-muted);">
                        Волонтёр: <strong id="volNameDisplay">—</strong>
                    </div>
                    <button type="button" id="btnOpenVolunteerBadge" class="btn btn-primary btn-sm" style="min-height: 44px; display: inline-flex; align-items: center; gap: 6px;" onclick="showVolunteerBadge()" disabled>
                        <svg class="ui-icon ui-icon-xs" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect width="18" height="18" x="3" y="3" rx="2"/><path d="M7 7h.01"/><path d="M17 7h.01"/><path d="M7 17h.01"/><path d="M17 17h.01"/>
                        </svg>
                        Предъявить цифровой бейдж ТЦСОН
                    </button>
                </div>
            </div>
        </div>

        <!-- Low-rating restriction notice -->
        <div id="volunteerRestrictionNotice" class="alert-banner alert-banner-warning" role="status" aria-live="polite" style="display: none; margin-bottom: 16px;"></div>

        <!-- Assigned retraining materials (volunteer rehabilitation) -->
        <div class="card card-accent-warning" id="volunteerTrainingCard" style="display: none;">
            <h2 style="display: flex; align-items: center; gap: 8px;">
                <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/></svg>
                <span>Назначено для переобучения</span>
            </h2>
            <p style="color: var(--text-muted);">Материалы, назначенные координатором ТЦСОН. Отметьте изученные темы.</p>
            <div id="volunteerTrainingList"></div>
        </div>

        <!-- Volunteer Active Tasks in Progress -->
        <div class="card card-accent-warning" id="volunteerActiveTasksCard">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; flex-wrap: wrap; gap: 10px;">
                <div>
                    <h2 style="display: flex; align-items: center; gap: 8px;">
                        <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                        <span>Мои задания в работе</span>
                    </h2>
                    <p style="color: var(--text-muted);">Заявки, которые вы приняли. По завершении введите проверочное слово подопечного:</p>
                </div>
                <button class="btn btn-outline btn-sm" onclick="loadVolunteerActiveTasks()">
                    <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.19"/></svg>
                    Обновить задания
                </button>
            </div>
            <div id="volunteerActiveTasksList">
                <p>Загрузка принятых заданий...</p>
            </div>
        </div>

        <div class="card">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 10px;">
                <div>
                    <h2 style="display: flex; align-items: center; gap: 8px;">
                        <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
                        <span>Лента открытых заявок поблизости</span>
                    </h2>
                    <p style="color: var(--text-muted);">ИИ автоматически рассчитал расстояние от вашей текущей геоточки:</p>
                    <p id="volunteerFeedUpdatedAt" style="color: var(--text-muted); font-size: 0.85em; margin-top: 4px;">Автообновление каждые 10 секунд</p>
                </div>
                <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                    <select id="volunteerRegionFilter" class="form-control" aria-label="Фильтр заявок по региону" style="max-width: 230px; min-height: 38px;" onchange="loadVolunteerRequests()">
                        <option value="">Все регионы</option>
                        <?php foreach ($regionsList as $rg): ?>
                            <option value="<?php echo htmlspecialchars($rg['code']); ?>"><?php echo htmlspecialchars($rg['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn-outline btn-sm" onclick="loadVolunteerRequests()">
                        <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.19"/></svg>
                        Обновить ленту
                    </button>
                </div>
            </div>
            <div id="volunteerRequestList">
                <p>Загрузка доступных заявок...</p>
            </div>
        </div>

        <div class="card">
            <h2 style="display: flex; align-items: center; gap: 8px;">
                <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"/><path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"/><path d="M4 22h16"/><path d="M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22"/><path d="M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22"/><path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"/></svg>
                <span>Таблица лидеров волонтёров Беларуси</span>
            </h2>
            <p style="margin-bottom: 16px; color: var(--text-muted);">За каждую выполненную заявку начисляется +50 очков опыта и растёт социальный рейтинг:</p>
            <div id="leaderboardList"></div>
        </div>

        <!-- Volunteer Knowledge Base & Standards Card -->
        <div class="card" id="volunteerKnowledgeCard">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; flex-wrap: wrap; gap: 10px;">
                <div>
                    <h2 style="display: flex; align-items: center; gap: 8px;">
                        <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1-2.5-2.5Z"/><path d="M6 6h10"/><path d="M6 10h10"/></svg>
                        <span>База знаний и регламент волонтёра</span>
                    </h2>
                    <p style="color: var(--text-muted);">Стандарты помощи, правила этики, Закон № 99-З и методические материалы для работы с подопечными:</p>
                </div>
                <button class="btn btn-outline btn-sm" onclick="loadVolunteerKnowledge()">
                    <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.19"/></svg>
                    Обновить
                </button>
            </div>
            <div id="volunteerKnowledgeCategoryTabs" style="display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 14px;"></div>
            <div id="volunteerKnowledgeList">
                <p>Загрузка стандартов...</p>
            </div>
        </div>
    </div>
    <?php endif; ?>
</main>

<!-- Volunteer Geolocation Completion Modal (Proof-of-Presence) -->
<div id="geo-complete-modal" class="modal-backdrop" style="display: none;" role="dialog" aria-modal="true" aria-labelledby="geoModalTitle">
    <div class="modal-dialog" style="max-width: 480px;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px;">
            <h3 id="geoModalTitle" style="display: flex; align-items: center; gap: 8px;">
                <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/>
                    <circle cx="12" cy="10" r="3"/>
                </svg>
                <span>Подтверждение визита (GPS + Код)</span>
            </h3>
            <button type="button" class="btn btn-outline btn-xs" id="closeGeoModalBtn" onclick="closeCompleteModal()" aria-label="Закрыть">&times;</button>
        </div>
        <p style="color: var(--text-muted); font-size: 0.9em; margin-bottom: 14px;">
            Попросите подопечного сообщить проверочное слово и введите его. Подтверждайте визит только на месте, в радиусе 150 м.
        </p>
        <form id="geoCompleteForm" onsubmit="event.preventDefault(); submitGeoComplete();">
            <input type="hidden" id="geoCompleteRequestId" value="">
            
            <div class="form-group">
                <label class="form-label" for="geoSecretWordInput">Секретное проверочное слово подопечного:</label>
                <input type="text" id="geoSecretWordInput" class="form-control" placeholder="Например: Василёк" required autocomplete="off" autofocus>
            </div>
            
            <div class="form-group">
                <label class="form-label">Текущие GPS-координаты волонтёра:</label>
                <div id="geoCoordinatesDisplay" style="padding: 10px 14px; background: var(--card-subtle); border: 1px solid var(--border-color); border-radius: 8px; font-family: monospace; font-size: 0.95em;">
                    Определение геолокации...
                </div>
            </div>

            <div id="geoPurchaseFields" style="display: none; margin-bottom: 16px; padding: 12px; background: var(--card-subtle); border-radius: 8px;">
                <div class="form-group" style="margin-bottom: 10px;">
                    <label class="form-label" for="geoPurchaseSpent">Фактически потрачено, BYN:</label>
                    <input type="number" id="geoPurchaseSpent" class="form-control" min="0" max="100000" step="0.01" inputmode="decimal" placeholder="Например: 24.90">
                </div>
                <label class="checkbox-label" for="geoReceiptConfirmed" style="display: flex; align-items: center; gap: 10px; cursor: pointer;">
                    <input type="checkbox" id="geoReceiptConfirmed" style="width: 24px; height: 24px; min-width: 24px;">
                    <span>Чек передан подопечному</span>
                </label>
            </div>
            
            <!-- Дружелюбный блок оповещения о превышении расстояния -->
            <div id="geoDistanceErrorBox" class="alert-banner alert-banner-danger" style="display: none; margin-bottom: 16px;">
                <div id="geoDistanceErrorText"></div>
            </div>
            
            <div style="display: flex; gap: 10px; margin-top: 16px;">
                <button type="submit" class="btn btn-success" id="confirmGeoCompleteBtn" style="flex: 1; min-height: 48px;">
                    <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="20 6 9 17 4 12"/>
                    </svg>
                    Подтвердить выполнение
                </button>
                <button type="button" class="btn btn-outline" id="cancelGeoCompleteBtn" style="flex: 1; min-height: 48px;" onclick="closeCompleteModal()">
                    Отмена
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Request Candidates Modal -->
<div id="request-candidates-modal" class="modal-backdrop" style="display: none;" role="dialog" aria-modal="true" aria-labelledby="candidatesModalTitle">
    <div class="modal-dialog" style="max-width: 720px;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px;">
            <h3 id="candidatesModalTitle" style="display: flex; align-items: center; gap: 8px;">
                <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
                    <circle cx="9" cy="7" r="4"/>
                    <path d="M22 21v-2a4 4 0 0 0-3-3.87"/>
                    <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
                </svg>
                <span>Кандидаты по заявке</span>
            </h3>
            <button type="button" class="btn btn-outline btn-xs" onclick="closeRequestCandidatesModal()" aria-label="Закрыть">&times;</button>
        </div>
        <div id="requestCandidatesBody">
            <p style="color: var(--text-muted);">Загрузка кандидатов...</p>
        </div>
        <div style="margin-top: 16px; text-align: right;">
            <button type="button" class="btn btn-outline" onclick="closeRequestCandidatesModal()">Закрыть</button>
        </div>
    </div>
</div>

<!-- Volunteer Digital Badge Modal -->
<div id="volunteer-badge-modal" class="modal-backdrop" style="display: none;" role="dialog" aria-modal="true" aria-labelledby="badgeModalTitle">
    <div class="modal-dialog" style="max-width: 460px; text-align: center;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px;">
            <h3 id="badgeModalTitle" style="display: flex; align-items: center; gap: 8px;">
                <svg class="ui-icon ui-icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                    <path d="m9 12 2 2 4-4"/>
                </svg>
                <span>Цифровой бейдж волонтёра</span>
            </h3>
            <button type="button" class="btn btn-outline btn-xs" id="closeBadgeModalBtn" onclick="closeVolunteerBadgeModal()" aria-label="Закрыть">&times;</button>
        </div>
        
        <div id="badgeUnverifiedNotice" class="alert-banner alert-banner-warning" style="display: none; text-align: left; margin-bottom: 16px;">
            <p>Ваш профиль ещё не верифицирован координатором ТЦСОН. Цифровой бейдж активируется после проверки документов.</p>
        </div>
        
        <div id="badgeActiveContent">
            <div id="badgeQrCardContainer" style="text-align: center; margin-bottom: 16px;">
                <div style="padding: 20px; color: var(--text-muted);">Загрузка цифрового бейджа...</div>
            </div>
            
            <!-- Dynamic 1h TTL countdown timer -->
            <div style="display: flex; justify-content: space-between; align-items: center; padding: 12px 16px; background: var(--card-subtle); border-radius: 8px; margin-bottom: 14px; border: 1px solid var(--border-color);">
                <div style="display: flex; align-items: center; gap: 8px;">
                    <svg class="ui-icon ui-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>
                    </svg>
                    <span style="font-size: 0.9em; color: var(--text-muted);">Действителен: <strong id="badgeCountdownTimer" style="color: var(--primary-color);">59:59</strong></span>
                </div>
                <button type="button" id="refreshBadgeBtn" class="btn btn-outline btn-xs" onclick="showVolunteerBadge()" title="Обновить динамический токен">
                    <svg class="ui-icon ui-icon-xs" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.19"/>
                    </svg>
                    Обновить QR
                </button>
            </div>
            <p style="font-size: 0.85em; color: var(--text-muted); text-align: center; margin-bottom: 12px;">
                Покажите этот QR-код подопечному или его родственникам для мгновенной проверки официальной аккредитации ТЦСОН.
            </p>
            <div style="display: flex; gap: 8px;">
                <a id="btnBadgePublicUrl" href="#" target="_blank" rel="noopener noreferrer" class="btn btn-primary btn-sm" aria-disabled="true" onclick="return false;" style="flex: 1; text-decoration: none; opacity: 0.6; pointer-events: none;">
                    Открыть статус
                </a>
                <button type="button" class="btn btn-outline btn-sm" style="flex: 1;" onclick="closeVolunteerBadgeModal()">
                    Закрыть
                </button>
            </div>
        </div>
    </div>
</div>

<?php if ($isAuthed): ?>
<!-- Account security: password change & remote logout -->
<div id="passwordModal" class="modal-backdrop" style="display: none;" role="dialog" aria-modal="true" aria-labelledby="passwordModalTitle">
    <div class="modal-dialog" style="max-width: 480px;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px;">
            <h3 id="passwordModalTitle">Безопасность аккаунта</h3>
            <button type="button" class="btn btn-outline btn-xs" id="closePasswordModalBtn" style="padding: 0 8px;" aria-label="Закрыть">&times;</button>
        </div>
        <form id="passwordForm">
            <div class="form-group">
                <label class="form-label" for="currentPassword">Текущий пароль:</label>
                <input type="password" id="currentPassword" class="form-control" required autocomplete="current-password">
            </div>
            <div class="form-group">
                <label class="form-label" for="newPassword">Новый пароль (не менее 8 символов):</label>
                <input type="password" id="newPassword" class="form-control" minlength="8" required autocomplete="new-password">
            </div>
            <div class="form-group">
                <label class="form-label" for="newPasswordRepeat">Повторите новый пароль:</label>
                <input type="password" id="newPasswordRepeat" class="form-control" minlength="8" required autocomplete="new-password">
            </div>
            <div id="passwordMessage" class="alert-banner" role="alert" style="display: none; margin-bottom: 14px;"></div>
            <button type="submit" class="btn btn-primary" style="width: 100%; min-height: 52px;">Сохранить новый пароль</button>
        </form>
        <p style="color: var(--text-muted); font-size: 0.9em; margin: 16px 0 8px;">После смены пароля все остальные устройства выйдут из системы.</p>
        <button type="button" id="btnLogoutAll" class="btn btn-outline" style="width: 100%; color: var(--danger-color); border-color: var(--danger-color);">
            Выйти на всех устройствах (включая телефон подопечного)
        </button>
    </div>
</div>
<?php endif; ?>

<div id="a11yLiveRegion" class="sr-only" role="status" aria-live="polite" aria-atomic="true"></div>
<script>window.APP_CONFIG = <?php echo json_encode(['mode' => 'app', 'role' => $viewRole ?? 'guest', 'roleCode' => $roleCode, 'regionCode' => $profileRegion, 'csrfToken' => $authToken !== '' ? \App\Services\AuthService::csrfTokenFor($authToken) : '', 'demoAutologin' => false], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;</script>
<script src="/js/speech.js?v=<?php echo @filemtime(__DIR__ . '/js/speech.js') ?: time(); ?>"></script>
<script src="/js/app.js?v=<?php echo @filemtime(__DIR__ . '/js/app.js') ?: time(); ?>"></script>
</body>
</html>
