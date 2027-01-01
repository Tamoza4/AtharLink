<?php
declare(strict_types=1);

/**
 * AtharLink Application Front Controller & Dashboard Router
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/src/Helpers.php';
require_once __DIR__ . '/src/Database.php';
require_once __DIR__ . '/src/Auth.php';
require_once __DIR__ . '/src/LinkManager.php';
require_once __DIR__ . '/src/I18n.php';
require_once __DIR__ . '/src/Icon.php';
require_once __DIR__ . '/src/Updater.php';
require_once __DIR__ . '/src/AuditLogger.php';

use AtharLink\Helpers;
use AtharLink\Database;
use AtharLink\Auth;
use AtharLink\LinkManager;
use AtharLink\I18n;
use AtharLink\Icon;
use AtharLink\Updater;
use AtharLink\AuditLogger;
use AtharLink\RateLimiter;

$action = $_GET['action'] ?? '';
$page   = $_GET['page'] ?? 'overview';

// Health Check Probe (Liveness & Readiness for Load Balancers and Monitoring)
if ($action === 'health') {
    require __DIR__ . '/health.php';
    exit;
}

// Language Toggle (Dual-Language AR / EN) - Available everywhere including installer
if ($action === 'toggle_lang') {
    $current = I18n::getLang();
    $newLang = $current === 'en' ? 'ar' : 'en';

    $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

    setcookie('athar_lang', $newLang, [
        'expires'  => time() + 31536000,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isSecure,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    $redirect = Helpers::baseUrl();
    if (!empty($_SERVER['HTTP_REFERER'])) {
        $rawRef = (string)$_SERVER['HTTP_REFERER'];
        if (!preg_match('/[\r\n]/', $rawRef)) {
            $refScheme = strtolower((string)parse_url($rawRef, PHP_URL_SCHEME));
            $refHost = parse_url($rawRef, PHP_URL_HOST);
            $canonicalHost = parse_url($redirect, PHP_URL_HOST);
            if (in_array($refScheme, ['http', 'https'], true) && $refHost && $canonicalHost && strtolower($refHost) === strtolower($canonicalHost)) {
                $redirect = $rawRef;
            }
        }
    }

    header('Location: ' . $redirect);
    exit;
}

// ----------------------------------------------------
// 1. SELF-INSTALLATION & FIRST-RUN SETUP
// ----------------------------------------------------
if (!Auth::isInstalled()) {
    if ($action === 'do_install' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $username = trim((string)($_POST['admin_username'] ?? ''));
        $pass1    = (string)($_POST['admin_password'] ?? '');
        $pass2    = (string)($_POST['admin_password_confirm'] ?? '');

        if ($pass1 !== $pass2) {
            $errorMessage = I18n::t('passwords_dont_match');
            require __DIR__ . '/views/install/index.php';
            exit;
        }

        try {
            // 1. Initialize schema & WAL mode
            Database::initSchema();

            // 2. Create primary admin
            $userRes = Auth::createUser($username, $pass1);
            if (!$userRes['success']) {
                $errorMessage = $userRes['message'];
                require __DIR__ . '/views/install/index.php';
                exit;
            }

            // 3. Create installed.lock file & Emergency Recovery Key
            @file_put_contents(LOCK_FILE, json_encode([
                'installed_at' => date('c'),
                'version'      => APP_VERSION
            ]));
            Auth::getRecoveryKey();

            AuditLogger::setActor((int)($userRes['user_id'] ?? 1), $username, 'web');
            AuditLogger::log('do_install', 'Completed initial AtharLink installation for admin: ' . $username, ['username' => $username, 'version' => APP_VERSION]);

            $_SESSION['flash_success'] = I18n::t('install_success');
            header('Location: ' . Helpers::baseUrl('index.php'));
            exit;

        } catch (\Throwable $e) {
            $errorMessage = I18n::t('install_error_prefix') . $e->getMessage();
            require __DIR__ . '/views/install/index.php';
            exit;
        }
    }

    // Show installer screen
    require __DIR__ . '/views/install/index.php';
    exit;
}

// Block installer if already installed
if ($action === 'do_install') {
    die(I18n::t('install_already_done'));
}

// ----------------------------------------------------
// 2. PUBLIC ACTIONS (No login required)
// ----------------------------------------------------

// Public Link Count Endpoint (CORS enabled, Zero token required, flexible anti-abuse rate limit)
if ($action === 'get_count' || $action === 'public_counter') {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        exit;
    }

    $counterLimit = Helpers::getPublicCounterRateLimit();
    if (RateLimiter::isLocked('public_counter', $counterLimit, 1)) {
        header('Retry-After: 60');
        Helpers::json([
            'success' => false,
            'error'   => 'Too Many Requests: Please retry shortly.'
        ], 429);
    }
    RateLimiter::recordAttempt('public_counter');

    $slug = trim((string)($_GET['slug'] ?? ''));
    $type = ($_GET['type'] ?? 'unique') === 'all' ? 'all' : 'unique';
    $link = LinkManager::findBySlug($slug);
    if (!$link) {
        Helpers::json(['success' => false, 'error' => 'Link not found'], 404);
    }
    $pdo = Database::getConnection();
    $stmt = $pdo->prepare("
        SELECT 
            COUNT(id) AS total_clicks,
            COALESCE(SUM(CASE WHEN is_unique = 1 THEN 1 ELSE 0 END), 0) AS unique_clicks
        FROM clicks 
        WHERE link_id = :lid
    ");
    $stmt->execute([':lid' => $link['id']]);
    $stats = $stmt->fetch();
    $total = (int)($stats['total_clicks'] ?? 0) + (int)($link['initial_clicks'] ?? 0);
    $unique = (int)($stats['unique_clicks'] ?? 0) + (int)($link['initial_unique_clicks'] ?? 0);

    Helpers::json([
        'success'       => true,
        'slug'          => $slug,
        'clicks'        => $type === 'all' ? $total : $unique,
        'total_clicks'  => $total,
        'unique_clicks' => $unique
    ]);
}

// Resolve custom admin entrance slug and guest redirection settings
$requestPath = Helpers::getRequestPath();
$adminSlug = Database::getSetting('admin_login_slug', 'admin');
if (empty($adminSlug)) {
    $adminSlug = 'admin';
}
$redirectEnabled = Database::getSetting('guest_redirect_enabled', '0') === '1';
$guestRedirect = Database::getSetting('guest_redirect_url', '');
$isAdminEntrance = ($requestPath === $adminSlug);

$bounceGuestIfConfigured = static function () use ($redirectEnabled, $guestRedirect): void {
    if ($redirectEnabled && !empty($guestRedirect)) {
        $targetHost = parse_url($guestRedirect, PHP_URL_HOST);
        $canonicalHost = parse_url(Helpers::baseUrl(), PHP_URL_HOST);
        // Prevent redirect loop if target host matches current host
        if ($targetHost && $canonicalHost && strtolower($targetHost) !== strtolower($canonicalHost)) {
            header('Location: ' . $guestRedirect, true, 302);
            exit;
        }
    }
};

// Login Handling (enforces custom admin_login_slug when guest redirection is enabled)
if ($action === 'login') {
    if (Auth::check()) {
        header('Location: ' . Helpers::baseUrl());
        exit;
    }

    if ($redirectEnabled && !$isAdminEntrance) {
        $bounceGuestIfConfigured();
        http_response_code(404);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = $_POST['csrf_token'] ?? '';
        if (!Helpers::verifyCsrf($token)) {
            $errorMessage = I18n::t('session_expired');
            require __DIR__ . '/views/auth/login.php';
            exit;
        }

        $res = Auth::login((string)$_POST['username'], (string)$_POST['password']);
        if ($res['success']) {
            $_SESSION['flash_success'] = I18n::t('welcome_back');
            header('Location: ' . Helpers::baseUrl());
            exit;
        } else {
            $errorMessage = $res['message'];
            require __DIR__ . '/views/auth/login.php';
            exit;
        }
    }

    require __DIR__ . '/views/auth/login.php';
    exit;
}

// Emergency Password Recovery Handling (enforces custom admin_login_slug when guest redirection is enabled)
if ($action === 'recover_password') {
    if ($redirectEnabled && !$isAdminEntrance && !Auth::check()) {
        $bounceGuestIfConfigured();
        http_response_code(404);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = $_POST['csrf_token'] ?? '';
        if (!Helpers::verifyCsrf($token)) {
            $errorMessage = I18n::t('session_expired');
            require __DIR__ . '/views/auth/login.php';
            exit;
        }

        $key = trim((string)($_POST['recovery_key'] ?? ''));
        $newPass = (string)($_POST['new_password'] ?? '');

        $res = Auth::resetPasswordWithRecoveryKey($key, $newPass);
        if ($res['success']) {
            $_SESSION['flash_success'] = $res['message'];
            header('Location: ' . Helpers::baseUrl($adminSlug));
            exit;
        } else {
            $errorMessage = $res['message'];
            require __DIR__ . '/views/auth/login.php';
            exit;
        }
    }

    require __DIR__ . '/views/auth/login.php';
    exit;
}

// Logout Handling (POST + valid CSRF token required to prevent Logout CSRF)
if ($action === 'logout') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && Helpers::verifyCsrf($_POST['csrf_token'] ?? '')) {
        Auth::logout();
        $_SESSION['flash_success'] = I18n::t('logout_success');
        header('Location: ' . Helpers::baseUrl($adminSlug));
        exit;
    }

    header('Location: ' . Helpers::baseUrl());
    exit;
}

// ----------------------------------------------------
// 3. AUTHENTICATION ENFORCEMENT
// ----------------------------------------------------
if (!Auth::check()) {
    // 1. If visitor requested the custom admin entrance slug (or standard login when guest redirect is disabled)
    if ($isAdminEntrance || (!$redirectEnabled && ($action === 'login' || $page === 'login'))) {
        require __DIR__ . '/views/auth/login.php';
        exit;
    }

    // 2. If an unauthenticated AJAX request was made, return 401 JSON instead of HTML login page
    if (Helpers::isAjax()) {
        Helpers::json(['success' => false, 'message' => I18n::t('session_expired')], 401);
    }

    // 3. Check if guest homepage / unauthenticated redirection is enabled and configured
    $bounceGuestIfConfigured();

    // 4. Default fallback: show login page
    require __DIR__ . '/views/auth/login.php';
    exit;
}

// ----------------------------------------------------
// 4. PROTECTED ACTIONS (Admin Only)
// ----------------------------------------------------

// AJAX Live Slug Availability Check (Admin Only)
if ($action === 'check_slug') {
    $slug = (string)($_GET['slug'] ?? '');
    $isAvailable = Helpers::isValidSlug($slug) && LinkManager::isSlugAvailable($slug);
    Helpers::json(['available' => $isAvailable]);
}

// Create Link
if ($action === 'create_link' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_error'] = I18n::t('csrf_invalid');
    } else {
        $res = LinkManager::create($_POST);
        if ($res['success']) {
            $_SESSION['flash_success'] = $res['message'];
        } else {
            $_SESSION['flash_error'] = $res['message'];
        }
    }
    header('Location: ' . Helpers::baseUrl('index.php?page=links'));
    exit;
}

// Update Link
if ($action === 'update_link' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_error'] = I18n::t('csrf_invalid');
    } else {
        $id = (int)($_POST['link_id'] ?? 0);
        $res = LinkManager::update($id, $_POST);
        if ($res['success']) {
            $_SESSION['flash_success'] = $res['message'];
        } else {
            $_SESSION['flash_error'] = $res['message'];
        }
    }
    header('Location: ' . Helpers::baseUrl('index.php?page=links'));
    exit;
}

// Delete Link
if ($action === 'delete_link' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_error'] = I18n::t('csrf_invalid');
    } else {
        $id = (int)($_POST['link_id'] ?? 0);
        LinkManager::delete($id);
        $_SESSION['flash_success'] = I18n::t('link_deleted_success');
    }
    header('Location: ' . Helpers::baseUrl('index.php?page=links'));
    exit;
}

// Toggle Link State (Pause / Resume)
if ($action === 'toggle_link' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    $id    = (int)($_POST['id'] ?? 0);

    if (!Helpers::verifyCsrf($token)) {
        $_SESSION['flash_error'] = I18n::t('security_check_failed');
    } else {
        LinkManager::toggleActive($id);
        $_SESSION['flash_success'] = I18n::t('link_status_updated');
    }
    header('Location: ' . Helpers::baseUrl('index.php?page=links'));
    exit;
}

// Reset Link Clicks
if ($action === 'reset_clicks' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_error'] = I18n::t('csrf_invalid');
    } else {
        $id = (int)($_POST['link_id'] ?? 0);
        LinkManager::resetClicks($id);
        $_SESSION['flash_success'] = I18n::t('clicks_reset_success');
    }
    header('Location: ' . Helpers::baseUrl('index.php?page=links'));
    exit;
}

// Export Links to CSV / JSON
if ($action === 'export_links') {
    $format = $_GET['format'] ?? 'csv';
    $content = LinkManager::exportLinks($format);
    AuditLogger::log('export_links', 'Exported links in format: ' . strtoupper((string)$format), ['format' => $format]);

    if ($format === 'json') {
        header('Content-Type: application/json; charset=UTF-8');
        header('Content-Disposition: attachment; filename="athar_links_' . date('Y-m-d') . '.json"');
    } else {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="athar_links_' . date('Y-m-d') . '.csv"');
    }

    echo $content;
    exit;
}

// Export Clicks to CSV / JSON
if ($action === 'export_clicks') {
    $format = $_GET['format'] ?? 'csv';
    $linkId = isset($_GET['link_id']) ? (int)$_GET['link_id'] : null;
    $period = isset($_GET['period']) ? (string)$_GET['period'] : null;
    $fromDate = isset($_GET['from']) ? (string)$_GET['from'] : null;
    $toDate = isset($_GET['to']) ? (string)$_GET['to'] : null;
    $content = LinkManager::exportClicks($linkId, $format, $period, $fromDate, $toDate);
    AuditLogger::log('export_clicks', 'Exported click logs in format: ' . strtoupper((string)$format), ['format' => $format, 'link_id' => $linkId, 'period' => $period ?? 'all']);

    $slugSuffix = '';
    if ($linkId !== null) {
        $singleLink = LinkManager::findById($linkId);
        if ($singleLink && !empty($singleLink['slug'])) {
            $slugClean = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$singleLink['slug']);
            if ($slugClean !== '') {
                $slugSuffix = '_' . $slugClean;
            }
        }
    }

    if ($format === 'json') {
        header('Content-Type: application/json; charset=UTF-8');
        header('Content-Disposition: attachment; filename="athar_clicks' . $slugSuffix . '_' . date('Y-m-d') . '.json"');
    } else {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="athar_clicks' . $slugSuffix . '_' . date('Y-m-d') . '.csv"');
    }

    echo $content;
    exit;
}

// Fetch Single Link Stats for Report Card Preview
if ($action === 'get_link_report_data') {
    $linkId = (int)($_GET['id'] ?? 0);
    $stats = LinkManager::getLinkStats($linkId, 'all');
    if (!$stats) {
        Helpers::json(['success' => false, 'error' => 'Link not found'], 404);
    }
    Helpers::json([
        'success'         => true,
        'slug'            => $stats['link']['slug'],
        'title'           => $stats['link']['title'] ?? '',
        'target_url'      => $stats['link']['target_url'],
        'is_active'       => (int)$stats['link']['is_active'],
        'total_clicks'    => $stats['total_clicks'],
        'unique_clicks'   => $stats['unique_clicks'],
        'conversion_rate' => $stats['conversion_rate'],
        'countries'       => $stats['countries'] ?? [],
        'devices'         => $stats['devices'] ?? [],
        'referrers'       => $stats['referrers'] ?? []
    ]);
}

// Fetch Global Overview Stats for Report Card Preview
if ($action === 'get_overview_report_data') {
    $period = $_GET['period'] ?? '30d';
    $fromDate = isset($_GET['from']) ? (string)$_GET['from'] : null;
    $toDate = isset($_GET['to']) ? (string)$_GET['to'] : null;
    $stats = LinkManager::getOverviewStats($period, $fromDate, $toDate);
    Helpers::json([
        'success'         => true,
        'period'          => $stats['period'],
        'total_links'     => $stats['total_links'],
        'active_links'    => $stats['active_links'],
        'total_clicks'    => $stats['total_clicks'],
        'all_time_clicks' => $stats['all_time_clicks'],
        'unique_clicks'   => $stats['unique_clicks'],
        'avg_unique_rate' => $stats['avg_unique_rate'],
        'peak_hour'       => $stats['peak_hour'],
        'top_links'       => $stats['top_links'] ?? [],
        'countries'       => $stats['countries'] ?? [],
        'devices'         => $stats['devices'] ?? []
    ]);
}

// Regenerate API Token
if ($action === 'regen_token' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_error'] = I18n::t('csrf_invalid');
    } else {
        Auth::regenerateApiToken((int)Auth::id());
        AuditLogger::log('regen_token', 'Regenerated admin API Bearer Token');
        $_SESSION['flash_success'] = I18n::t('token_regen_success');
    }
    header('Location: ' . Helpers::baseUrl('index.php?page=settings'));
    exit;
}

// Save Settings (supports modular card groups: engine, security, limits, or all)
if ($action === 'save_settings' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_error'] = I18n::t('csrf_invalid');
    } else {
        $group = (string)($_POST['settings_group'] ?? 'all');
        $saveEngine   = ($group === 'all' || $group === 'engine');
        $saveSecurity = ($group === 'all' || $group === 'security');
        $saveLimits   = ($group === 'all' || $group === 'limits');

        $oldSettings = [];
        $newSettings = [];

        if ($saveEngine) {
            $hours = max(1.0, (float)($_POST['uniqueness_hours'] ?? 24));
            $seconds = (int)round($hours * 3600);

            $appTimezone = trim((string)($_POST['app_timezone'] ?? 'UTC'));
            if (!in_array($appTimezone, timezone_identifiers_list(), true)) {
                $appTimezone = 'UTC';
            }

            $anonymizeVisitorIp = !empty($_POST['anonymize_visitor_ip']) ? '1' : '0';

            $oldSettings['uniqueness_hours']     = round(((int)Database::getSetting('uniqueness_window', (string)DEFAULT_UNIQUENESS_WINDOW)) / 3600, 2);
            $oldSettings['app_timezone']         = Database::getSetting('app_timezone', 'UTC');
            $oldSettings['anonymize_visitor_ip'] = Database::getSetting('anonymize_visitor_ip', '0');

            Database::setSetting('uniqueness_window', (string)$seconds);
            Database::setSetting('app_timezone', $appTimezone);
            Database::setSetting('anonymize_visitor_ip', $anonymizeVisitorIp);
            Helpers::applyTimezone(true);
            Helpers::getTimezoneModifier(true);

            $newSettings['uniqueness_hours']     = $hours;
            $newSettings['app_timezone']         = $appTimezone;
            $newSettings['anonymize_visitor_ip'] = $anonymizeVisitorIp;
        }

        if ($saveSecurity) {
            $redirectEnabled = !empty($_POST['guest_redirect_enabled']) ? '1' : '0';
            $guestRedirect = isset($_POST['guest_redirect_url'])
                ? trim((string)$_POST['guest_redirect_url'])
                : Database::getSetting('guest_redirect_url', '');

            if ($redirectEnabled === '1' && !empty($guestRedirect)) {
                if (!filter_var($guestRedirect, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $guestRedirect)) {
                    $_SESSION['flash_error'] = I18n::t('guest_redirect_invalid');
                    header('Location: ' . Helpers::baseUrl('index.php?page=settings'));
                    exit;
                }
            }

            $adminSlug = isset($_POST['admin_login_slug'])
                ? trim((string)$_POST['admin_login_slug'], " /\t\n\r\0\x0B")
                : (string)(Database::getSetting('admin_login_slug', 'admin') ?? 'admin');
            if (empty($adminSlug)) {
                $adminSlug = 'admin';
            }
            $reservedSlugs = ['api', 'c', 'r', 'assets', 'storage', 'bin', 'config', 'index.php', 'r.php', 'embed.js', 'badge.php'];
            if (!preg_match('/^[a-zA-Z0-9_-]{2,40}$/', $adminSlug) || in_array(strtolower($adminSlug), $reservedSlugs, true)) {
                $_SESSION['flash_error'] = I18n::t('admin_slug_invalid');
                header('Location: ' . Helpers::baseUrl('index.php?page=settings'));
                exit;
            }

            $rawAppUrl = trim((string)($_POST['app_url'] ?? ''));
            $appUrlSetting = '';
            if ($rawAppUrl !== '') {
                $sanitizedAppUrl = Helpers::sanitizeCanonicalAppUrl($rawAppUrl);
                if ($sanitizedAppUrl === null) {
                    $_SESSION['flash_error'] = I18n::t('app_url_invalid');
                    header('Location: ' . Helpers::baseUrl('index.php?page=settings'));
                    exit;
                }
                $appUrlSetting = $sanitizedAppUrl;
            }

            $oldSettings['guest_redirect_enabled'] = Database::getSetting('guest_redirect_enabled', '0');
            $oldSettings['guest_redirect_url']     = Database::getSetting('guest_redirect_url', '');
            $oldSettings['admin_login_slug']       = Database::getSetting('admin_login_slug', 'admin');
            $oldSettings['app_url']                = Database::getSetting('app_url', '');

            Database::setSetting('guest_redirect_enabled', $redirectEnabled);
            Database::setSetting('guest_redirect_url', $guestRedirect);
            Database::setSetting('admin_login_slug', $adminSlug);
            Database::setSetting('app_url', $appUrlSetting);

            $newSettings['guest_redirect_enabled'] = $redirectEnabled;
            $newSettings['guest_redirect_url']     = $guestRedirect;
            $newSettings['admin_login_slug']       = $adminSlug;
            $newSettings['app_url']                = $appUrlSetting;
        }

        if ($saveLimits) {
            $maxStreamMb = max(1, min(2048, (int)($_POST['max_stream_download_mb'] ?? 200)));
            $publicRateLimit = max(10, min(5000, (int)($_POST['public_counter_rate_limit'] ?? 200)));

            $oldSettings['max_stream_download_mb']    = Database::getSetting('max_stream_download_mb', '200');
            $oldSettings['public_counter_rate_limit'] = Database::getSetting('public_counter_rate_limit', '200');

            Database::setSetting('max_stream_download_mb', (string)$maxStreamMb);
            Database::setSetting('public_counter_rate_limit', (string)$publicRateLimit);

            $newSettings['max_stream_download_mb']    = (string)$maxStreamMb;
            $newSettings['public_counter_rate_limit'] = (string)$publicRateLimit;
        }

        $settingsChanges = [];
        foreach ($newSettings as $k => $v) {
            if ((string)($oldSettings[$k] ?? '') !== (string)$v) {
                $settingsChanges[$k] = ['field' => $k, 'old' => $oldSettings[$k] ?? '', 'new' => $v];
            }
        }

        AuditLogger::log('save_settings', 'Updated system settings', [
            'group'   => $group,
            'changes' => $settingsChanges,
            'new'     => $newSettings,
        ]);

        $_SESSION['flash_success'] = I18n::t('settings_saved_success');
    }
    header('Location: ' . Helpers::baseUrl('index.php?page=settings'));
    exit;
}

// Download SQLite Database Backup
if ($action === 'download_backup' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_error'] = I18n::t('csrf_invalid');
        header('Location: ' . Helpers::baseUrl('index.php?page=settings'));
        exit;
    }

    if (!file_exists(DB_PATH)) {
        $_SESSION['flash_error'] = I18n::t('db_file_not_found');
        header('Location: ' . Helpers::baseUrl('index.php?page=settings'));
        exit;
    }

    $filename = 'athar_backup_' . date('Y-m-d_H-i') . '.sqlite';
    AuditLogger::log('download_backup', 'Downloaded database backup: ' . $filename);

    header('Content-Description: File Transfer');
    header('Content-Type: application/vnd.sqlite3');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Expires: 0');
    header('Cache-Control: must-revalidate');
    header('Pragma: public');
    header('Content-Length: ' . filesize(DB_PATH));

    readfile(DB_PATH);
    exit;
}

// Restore SQLite Database Backup
if ($action === 'restore_backup' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_error'] = I18n::t('csrf_invalid');
    } else {
        if (!isset($_FILES['backup_file']) || $_FILES['backup_file']['error'] !== UPLOAD_ERR_OK) {
            $_SESSION['flash_error'] = I18n::t('backup_upload_error');
        } else {
            $tmpPath = $_FILES['backup_file']['tmp_name'];
            $fileSize = (int)($_FILES['backup_file']['size'] ?? 0);
            $maxBackupBytes = 50 * 1024 * 1024; // 50 MB limit

            // 1. Verify file size and SQLite Header (SQLite format 3\000)
            $handle = @fopen($tmpPath, 'rb');
            $header = $handle ? fread($handle, 16) : '';
            if ($handle) fclose($handle);

            if ($fileSize <= 0 || $fileSize > $maxBackupBytes || $header !== "SQLite format 3\000") {
                $_SESSION['flash_error'] = I18n::t('backup_invalid_format');
            } else {
                // 2. Reject any file containing PHP executable tags
                $contentSample = file_get_contents($tmpPath, false, null, 0, 8192);
                if (preg_match('/<\?php|<\?=/i', (string)$contentSample)) {
                    $_SESSION['flash_error'] = I18n::t('backup_security_rejected');
                } else {
                    // 3. Validate uploaded SQLite file integrity & required tables in staging before replacing live DB
                    $stagingPath = STORAGE_DIR . DIRECTORY_SEPARATOR . 'restore_staging_' . bin2hex(random_bytes(8)) . '.sqlite';
                    $isValidSqlite = false;
                    if (@copy($tmpPath, $stagingPath)) {
                        try {
                            $testPdo = new \PDO('sqlite:' . $stagingPath, null, null, [
                                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC
                            ]);
                            $integrity = $testPdo->query('PRAGMA integrity_check;')->fetchColumn();
                            $tables = $testPdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(\PDO::FETCH_COLUMN);
                            $isValidSqlite = ($integrity === 'ok' && in_array('links', $tables, true));
                            // Neutralize any untrusted github_repo override inside restored settings
                            if ($isValidSqlite && in_array('settings', $tables, true)) {
                                $testPdo->exec("DELETE FROM settings WHERE setting_key = 'github_repo';");
                            }
                            $testPdo = null;
                        } catch (\Throwable) {
                            $isValidSqlite = false;
                        }
                    }

                    if (!$isValidSqlite) {
                        @unlink($stagingPath);
                        @unlink($stagingPath . '-wal');
                        @unlink($stagingPath . '-shm');
                        $_SESSION['flash_error'] = I18n::t('backup_invalid_format');
                    } else {
                        // 4. Capture current admin credentials & Access/Redirection Security settings so they never get overwritten
                        $currentUsers = [];
                        $preservedSecuritySettings = [
                            'guest_redirect_enabled' => '0',
                            'guest_redirect_url'     => '',
                            'admin_login_slug'       => 'admin',
                            'app_url'                => '',
                        ];
                        try {
                            $oldPdo = Database::getConnection();
                            $currentUsers = $oldPdo->query("SELECT * FROM users")->fetchAll(\PDO::FETCH_ASSOC);
                            $curRedirectUrl = (string)(Database::getSetting('guest_redirect_url', '') ?? '');
                            $preservedSecuritySettings = [
                                'guest_redirect_enabled' => (string)(Database::getSetting('guest_redirect_enabled', $curRedirectUrl !== '' ? '1' : '0') ?? '0'),
                                'guest_redirect_url'     => $curRedirectUrl,
                                'admin_login_slug'       => (string)(Database::getSetting('admin_login_slug', 'admin') ?? 'admin'),
                                'app_url'                => (string)(Database::getSetting('app_url', '') ?? ''),
                            ];
                            $oldPdo->exec("PRAGMA wal_checkpoint(TRUNCATE);");
                            $oldPdo = null;
                            Database::closeConnection();
                        } catch (\Throwable) {
                            Database::closeConnection();
                        }

                        // Safe Pre-Restore Database Snapshot (Protects against accidental corruption or data loss)
                        if (file_exists(DB_PATH)) {
                            $preRestoreName = 'backup_pre_restore_' . date('Ymd_His') . '.sqlite';
                            @copy(DB_PATH, STORAGE_DIR . DIRECTORY_SEPARATOR . $preRestoreName);
                        }

                        // Remove stale WAL/SHM sidecar files before replacing DB_PATH
                        @unlink(DB_PATH . '-wal');
                        @unlink(DB_PATH . '-shm');

                        // 5. Safe restore copy from validated staging file
                        @copy($stagingPath, DB_PATH);
                        @unlink($stagingPath);
                        @unlink($stagingPath . '-wal');
                        @unlink($stagingPath . '-shm');

                        // 6. Re-open fresh connection & apply schema migrations on restored DB before re-inserting preserved records
                        try {
                            Database::initSchema();
                        } catch (\Throwable $e) {
                            error_log('AtharLink Post-Restore Schema Notice: ' . $e->getMessage());
                        }

                        // 7. Automatically preserve current admin users (password, API token, and active session_version)
                        if (!empty($currentUsers)) {
                            try {
                                $newPdo = Database::getConnection();
                                $newPdo->exec("DELETE FROM users;");
                                $insertUserStmt = $newPdo->prepare("
                                    INSERT INTO users (id, username, password_hash, api_token, failed_login_attempts, locked_until, session_version, created_at)
                                    VALUES (:id, :username, :password_hash, :api_token, :failed_login_attempts, :locked_until, :session_version, :created_at)
                                ");
                                foreach ($currentUsers as $u) {
                                    $insertUserStmt->execute([
                                        ':id'                    => $u['id'],
                                        ':username'              => $u['username'],
                                        ':password_hash'         => $u['password_hash'],
                                        ':api_token'             => $u['api_token'] ?? null,
                                        ':failed_login_attempts' => $u['failed_login_attempts'] ?? 0,
                                        ':locked_until'          => $u['locked_until'] ?? null,
                                        ':session_version'       => max(1, (int)($u['session_version'] ?? 1)),
                                        ':created_at'            => $u['created_at'] ?? date('Y-m-d H:i:s')
                                    ]);
                                }
                            } catch (\Throwable $e) {
                                error_log('AtharLink Admin Auto-Preserve Notice: ' . $e->getMessage());
                            }
                        }

                        // 8. Preserve current environment's Access & Redirection Security settings
                        try {
                            foreach ($preservedSecuritySettings as $settingKey => $settingVal) {
                                Database::setSetting($settingKey, $settingVal);
                            }
                        } catch (\Throwable $e) {
                            error_log('AtharLink Security Settings Preserve Notice: ' . $e->getMessage());
                        }

                        AuditLogger::log('restore_backup', 'Restored database from uploaded backup file (kept active credentials and access/redirection settings)', [
                            'filename'           => $_FILES['backup_file']['name'] ?? 'backup.sqlite',
                            'preserved_settings' => array_keys($preservedSecuritySettings),
                        ]);

                        $_SESSION['flash_success'] = I18n::t('backup_restored_success');
                    }
                }
            }
        }
    }
    header('Location: ' . Helpers::baseUrl('index.php?page=settings'));
    exit;
}

// Check for System Updates (Force Refresh)
if ($action === 'check_updates') {
    $result = Updater::check(true);
    if (Helpers::isAjax()) {
        Helpers::json($result);
    }
    if (!empty($result['error'])) {
        $_SESSION['flash_error'] = I18n::t('update_failed_flash', ['error' => $result['error']]);
    } elseif (!empty($result['has_update'])) {
        $_SESSION['flash_success'] = I18n::t('update_available_badge', ['version' => 'v' . $result['latest']]);
    } else {
        $_SESSION['flash_success'] = I18n::t('system_up_to_date');
    }
    header('Location: ' . Helpers::baseUrl('index.php?page=settings'));
    exit;
}

// Apply 1-Click Update
if ($action === 'apply_update' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? '')) {
        if (Helpers::isAjax()) {
            Helpers::json(['success' => false, 'message' => I18n::t('csrf_invalid')], 403);
        }
        $_SESSION['flash_error'] = I18n::t('csrf_invalid');
    } else {
        $res = Updater::applyUpdate();
        if (Helpers::isAjax()) {
            Helpers::json($res);
        }
        if ($res['success']) {
            AuditLogger::log('apply_update', 'Applied system update successfully', ['version' => $res['latest'] ?? '']);
            $_SESSION['flash_success'] = $res['message'];
        } elseif (!empty($res['already_latest'])) {
            $_SESSION['flash_info'] = $res['message'];
        } else {
            $_SESSION['flash_error'] = I18n::t('update_failed_flash', ['error' => $res['message']]);
        }
    }
    header('Location: ' . Helpers::baseUrl('index.php?page=settings'));
    exit;
}

// Pre-Repair Diagnostic Scan for System Files and Integrity
if ($action === 'diagnose_system' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? '')) {
        Helpers::json(['success' => false, 'message' => I18n::t('csrf_invalid')], 403);
    }
    $res = Updater::diagnoseSystem();
    AuditLogger::log('diagnose_system', 'Ran system integrity diagnostic scan');
    Helpers::json($res);
}

// Rebuild & Repair System Files and Integrity
if ($action === 'rebuild_repair' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? '')) {
        if (Helpers::isAjax()) {
            Helpers::json(['success' => false, 'message' => I18n::t('csrf_invalid')], 403);
        }
        $_SESSION['flash_error'] = I18n::t('csrf_invalid');
    } else {
        $options = [
            'restore_missing'  => !empty($_POST['restore_missing']),
            'restore_modified' => !empty($_POST['restore_modified']),
            'backup_mods'      => !isset($_POST['backup_mods']) || !empty($_POST['backup_mods']),
            'optimize_db'      => !empty($_POST['optimize_db'])
        ];
        $res = Updater::rebuildSystem($options);
        if (Helpers::isAjax()) {
            Helpers::json($res);
        }
        if ($res['success']) {
            AuditLogger::log('rebuild_repair', 'Rebuilt and repaired system files and database integrity');
            $_SESSION['flash_success'] = $res['message'];
        } else {
            $_SESSION['flash_error'] = $res['message'] ?? 'Rebuild error';
        }
    }
    header('Location: ' . Helpers::baseUrl('index.php?page=settings'));
    exit;
}


// Export Audit Logs to CSV / JSON
if ($action === 'export_logs') {
    $format = ($_GET['format'] ?? 'csv') === 'json' ? 'json' : 'csv';
    $filterAction = !empty($_GET['filter_action']) ? (string)$_GET['filter_action'] : null;
    $search = trim((string)($_GET['q'] ?? ''));
    $fromDate = !empty($_GET['from']) ? (string)$_GET['from'] : null;
    $toDate = !empty($_GET['to']) ? (string)$_GET['to'] : null;

    $content = AuditLogger::export($format, $filterAction, $search, $fromDate, $toDate);
    AuditLogger::log('export_logs', 'Exported audit logs in format: ' . strtoupper($format), [
        'format'        => $format,
        'filter_action' => $filterAction,
        'q'             => $search !== '' ? $search : null,
        'from'          => $fromDate,
        'to'            => $toDate,
    ]);

    if ($format === 'json') {
        header('Content-Type: application/json; charset=UTF-8');
        header('Content-Disposition: attachment; filename="athar_audit_logs_' . date('Y-m-d') . '.json"');
    } else {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="athar_audit_logs_' . date('Y-m-d') . '.csv"');
    }
    echo $content;
    exit;
}

// ----------------------------------------------------
// 5. VIEW RENDERING & ROUTING
// ----------------------------------------------------

switch ($page) {
    case 'links':
        $activePage = 'links';
        $pageTitle = I18n::t('links_title');
        $links = LinkManager::getAll();
        require __DIR__ . '/views/layout/header.php';
        require __DIR__ . '/views/dashboard/links.php';
        require __DIR__ . '/views/layout/footer.php';
        break;

    case 'stats':
        $activePage = 'links';
        $pageTitle = I18n::t('stats_page_title');
        $linkId = (int)($_GET['id'] ?? 0);
        $stats = LinkManager::getLinkStats($linkId, $_GET['period'] ?? '30d', $_GET['from'] ?? null, $_GET['to'] ?? null);

        if (!$stats) {
            $_SESSION['flash_error'] = I18n::t('link_not_found');
            header('Location: ' . Helpers::baseUrl('index.php?page=links'));
            exit;
        }

        require __DIR__ . '/views/layout/header.php';
        require __DIR__ . '/views/dashboard/stats.php';
        require __DIR__ . '/views/layout/footer.php';
        break;

    case 'logs':
        $activePage = 'logs';
        $pageTitle = I18n::t('nav_logs');
        $filterAction = !empty($_GET['filter_action']) ? (string)$_GET['filter_action'] : null;
        $search = trim((string)($_GET['q'] ?? ''));
        $fromDate = !empty($_GET['from']) ? (string)$_GET['from'] : null;
        $toDate = !empty($_GET['to']) ? (string)$_GET['to'] : null;
        $pageNum = max(1, (int)($_GET['p'] ?? 1));
        $perPage = 50;
        $totalLogs = AuditLogger::countLogs($filterAction, $search, $fromDate, $toDate);
        $totalPages = max(1, (int)ceil($totalLogs / $perPage));
        $offset = ($pageNum - 1) * $perPage;
        $logs = AuditLogger::getLogs($perPage, $offset, $filterAction, $search, $fromDate, $toDate);
        $distinctActions = AuditLogger::getDistinctActions();

        require __DIR__ . '/views/layout/header.php';
        require __DIR__ . '/views/dashboard/logs.php';
        require __DIR__ . '/views/layout/footer.php';
        break;

    case 'settings':
        $activePage = 'settings';
        $pageTitle = I18n::t('settings_title');
        require __DIR__ . '/views/layout/header.php';
        require __DIR__ . '/views/dashboard/settings.php';
        require __DIR__ . '/views/layout/footer.php';
        break;

    case 'overview':
    default:
        $activePage = 'overview';
        $pageTitle = I18n::t('nav_overview');
        $stats = LinkManager::getOverviewStats($_GET['period'] ?? '30d', $_GET['from'] ?? null, $_GET['to'] ?? null);
        require __DIR__ . '/views/layout/header.php';
        require __DIR__ . '/views/dashboard/index.php';
        require __DIR__ . '/views/layout/footer.php';
        break;
}
