<?php
declare(strict_types=1);

namespace AtharLink;

use PDO;

require_once __DIR__ . '/AuditLogger.php';
require_once __DIR__ . '/RateLimiter.php';

/**
 * Authentication, Brute-Force Rate Limiting, and Session Manager
 */
class Auth
{
    /**
     * Check if current session is authenticated with inactivity timeout
     */
    public static function check(): bool
    {
        if (empty($_SESSION['athar_user_id'])) {
            return false;
        }

        // Enforce session idle timeout (default: 2 hours / 7200s)
        $timeout = defined('SESSION_IDLE_TIMEOUT') ? SESSION_IDLE_TIMEOUT : 7200;
        if (!empty($_SESSION['athar_last_activity']) && (time() - (int)$_SESSION['athar_last_activity']) > $timeout) {
            self::logout();
            return false;
        }

        // Enforce server-side session invalidation after password resets
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("SELECT session_version FROM users WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => (int)$_SESSION['athar_user_id']]);
            $dbVersion = $stmt->fetchColumn();
            if ($dbVersion === false) {
                self::logout();
                return false;
            }
            $currentVersion = max(1, (int)$dbVersion);
            if (!isset($_SESSION['athar_session_version'])) {
                if ($currentVersion === 1) {
                    $_SESSION['athar_session_version'] = 1;
                } else {
                    self::logout();
                    return false;
                }
            } elseif ((int)$_SESSION['athar_session_version'] !== $currentVersion) {
                self::logout();
                return false;
            }
        } catch (\Throwable) {}

        $_SESSION['athar_last_activity'] = time();
        return true;
    }

    /**
     * Get currently logged-in user details
     */
    public static function user(): ?array
    {
        if (!self::check()) {
            return null;
        }

        $userId = (int)$_SESSION['athar_user_id'];
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT id, username, api_token, created_at FROM users WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $userId]);
        $user = $stmt->fetch();

        if (!$user) {
            return null;
        }

        if (!empty($user['api_token'])) {
            $user['api_token'] = Helpers::decryptSensitive((string)$user['api_token']) ?? '';
        }

        return $user;
    }

    /**
     * Get current user ID
     */
    public static function id(): ?int
    {
        return isset($_SESSION['athar_user_id']) ? (int)$_SESSION['athar_user_id'] : null;
    }

    /**
     * Authenticate user credentials with Brute-Force Rate Limiting
     */
    public static function login(string $username, string $password): array
    {
        $pdo = Database::getConnection();
        $username = trim($username);
        $clientIp = Helpers::getClientIp();

        // 1. IP-level brute-force shield (protects against non-existent user guessing and dictionary attacks)
        if (RateLimiter::isLocked('login', MAX_LOGIN_ATTEMPTS, LOGIN_LOCKOUT_MINUTES, $clientIp)) {
            $remainingMinutes = RateLimiter::getRemainingLockoutMinutes('login', LOGIN_LOCKOUT_MINUTES, $clientIp);
            AuditLogger::log('login_locked_ip', 'Login blocked: IP rate limit exceeded', [
                'ip'                => $clientIp,
                'username'          => $username,
                'remaining_minutes' => $remainingMinutes
            ], $username, null);

            return [
                'success' => false,
                'message' => I18n::t('account_locked_temp', ['minutes' => $remainingMinutes])
            ];
        }

        // Fetch user record
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = :u LIMIT 1");
        $stmt->execute([':u' => $username]);
        $user = $stmt->fetch();

        $currentTime = date('Y-m-d H:i:s');

        // Check if user account is locked
        if ($user && !empty($user['locked_until']) && $user['locked_until'] > $currentTime) {
            $lockExpires = strtotime($user['locked_until']);
            $remainingMinutes = max(1, (int)ceil(($lockExpires - time()) / 60));
            AuditLogger::log('login_locked', 'Login attempt while account is locked: ' . $username, ['username' => $username, 'remaining_minutes' => $remainingMinutes], $username, (int)$user['id']);
            return [
                'success' => false,
                'message' => I18n::t('account_locked_temp', ['minutes' => $remainingMinutes])
            ];
        }

        // Verify password
        if (!$user || !password_verify($password, $user['password_hash'])) {
            // Record failure on client IP
            RateLimiter::recordAttempt('login', $clientIp);

            if ($user) {
                $failedAttempts = (int)$user['failed_login_attempts'] + 1;
                $lockedUntil = null;

                if ($failedAttempts >= MAX_LOGIN_ATTEMPTS) {
                    $lockedUntil = date('Y-m-d H:i:s', strtotime('+' . LOGIN_LOCKOUT_MINUTES . ' minutes'));
                }

                $updateStmt = $pdo->prepare("
                    UPDATE users 
                    SET failed_login_attempts = :attempts, locked_until = :locked
                    WHERE id = :id
                ");
                $updateStmt->execute([
                    ':attempts' => $failedAttempts,
                    ':locked'   => $lockedUntil,
                    ':id'       => $user['id']
                ]);

                AuditLogger::log('login_failed', 'Failed login attempt for user: ' . $username, ['username' => $username, 'attempt' => $failedAttempts], $username, (int)$user['id']);

                if ($failedAttempts >= MAX_LOGIN_ATTEMPTS) {
                    AuditLogger::log('account_locked', 'Account locked due to excessive failed attempts: ' . $username, ['username' => $username, 'lockout_minutes' => LOGIN_LOCKOUT_MINUTES], $username, (int)$user['id']);
                    return [
                        'success' => false,
                        'message' => I18n::t('account_locked_max', ['minutes' => LOGIN_LOCKOUT_MINUTES])
                    ];
                }
            } else {
                AuditLogger::log('login_failed', 'Failed login attempt for non-existent user: ' . $username, ['username' => $username], $username, null);
            }

            return [
                'success' => false,
                'message' => I18n::t('invalid_credentials')
            ];
        }

        // Success: Reset failed attempts on IP & User account
        RateLimiter::clearAttempts('login', $clientIp);

        $resetStmt = $pdo->prepare("
            UPDATE users 
            SET failed_login_attempts = 0, locked_until = NULL 
            WHERE id = :id
        ");
        $resetStmt->execute([':id' => $user['id']]);

        // Prevent Session Fixation attacks
        if (!headers_sent()) {
            session_regenerate_id(true);
        }
        $_SESSION['athar_user_id'] = (int)$user['id'];
        $_SESSION['athar_username'] = $user['username'];
        $_SESSION['athar_session_version'] = max(1, (int)($user['session_version'] ?? 1));
        $_SESSION['athar_logged_in_at'] = time();
        $_SESSION['athar_last_activity'] = time();

        AuditLogger::log('login', 'User logged in: ' . $user['username'], ['username' => $user['username']], $user['username'], (int)$user['id']);

        return [
            'success' => true,
            'message' => I18n::t('login_success')
        ];
    }

    /**
     * Terminate user session
     */
    public static function logout(): void
    {
        $uname = $_SESSION['athar_username'] ?? 'admin';
        $uid = isset($_SESSION['athar_user_id']) ? (int)$_SESSION['athar_user_id'] : null;
        AuditLogger::log('logout', 'User logged out: ' . $uname, ['username' => $uname], $uname, $uid);

        $_SESSION = [];
        if (ini_get('session.use_cookies') && !headers_sent()) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }
        @session_destroy();
    }

    /**
     * Register a new user
     */
    public static function createUser(string $username, string $password): array
    {
        $username = trim($username);
        if (strlen($username) < 3 || !preg_match('/^[a-zA-Z0-9_\-\.]+$/', $username)) {
            return [
                'success' => false,
                'message' => I18n::t('username_requirements')
            ];
        }

        if (strlen($password) < 8) {
            return [
                'success' => false,
                'message' => I18n::t('password_requirements')
            ];
        }

        $pdo = Database::getConnection();

        // Check if username exists
        $checkStmt = $pdo->prepare("SELECT id FROM users WHERE username = :u LIMIT 1");
        $checkStmt->execute([':u' => $username]);
        if ($checkStmt->fetch()) {
            return [
                'success' => false,
                'message' => I18n::t('username_taken')
            ];
        }

        $hash = password_hash($password, PASSWORD_BCRYPT);
        $apiToken = bin2hex(random_bytes(32));
        $storedToken = Helpers::encryptSensitive($apiToken) ?? $apiToken;

        $insertStmt = $pdo->prepare("
            INSERT INTO users (username, password_hash, api_token) 
            VALUES (:u, :p, :t)
        ");
        $insertStmt->execute([
            ':u' => $username,
            ':p' => $hash,
            ':t' => $storedToken
        ]);

        return [
            'success'   => true,
            'user_id'   => (int)$pdo->lastInsertId(),
            'api_token' => $apiToken,
            'message'   => I18n::t('user_created_success')
        ];
    }

    /**
     * Verify API Bearer Token (constant-time comparison against AES-256-GCM encrypted token at rest)
     */
    public static function verifyApiToken(string $token): ?array
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->query("SELECT id, username, api_token, created_at FROM users WHERE api_token IS NOT NULL AND api_token != ''");
        while ($user = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $decrypted = Helpers::decryptSensitive((string)$user['api_token']);
            if ($decrypted !== null && $decrypted !== '' && hash_equals($decrypted, $token)) {
                unset($user['api_token']);
                return $user;
            }
        }

        return null;
    }

    /**
     * Regenerate user API Token (stored encrypted at rest with AES-256-GCM)
     */
    public static function regenerateApiToken(int $userId): string
    {
        $pdo = Database::getConnection();
        $newToken = bin2hex(random_bytes(32));
        $storedToken = Helpers::encryptSensitive($newToken) ?? $newToken;
        $stmt = $pdo->prepare("UPDATE users SET api_token = :t WHERE id = :id");
        $stmt->execute([':t' => $storedToken, ':id' => $userId]);
        return $newToken;
    }

    /**
     * Check if AtharLink is installed
     */
    public static function isInstalled(): bool
    {
        if (file_exists(LOCK_FILE)) {
            return true;
        }

        // Additional safeguard: check if users exist in database
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->query("SELECT COUNT(*) FROM users");
            $count = (int)$stmt->fetchColumn();
            if ($count > 0) {
                // Self-healing: restore lock file immediately
                @file_put_contents(LOCK_FILE, json_encode([
                    'installed_at' => date('c'),
                    'version'      => APP_VERSION
                ]));
                return true;
            }
        } catch (\Throwable) {}

        return false;
    }

    /**
     * Get or generate Emergency Recovery Key for admin password reset
     */
    public static function getRecoveryKey(): string
    {
        if (file_exists(RECOVERY_FILE)) {
            $key = trim((string)file_get_contents(RECOVERY_FILE));
            if (!empty($key)) {
                return $key;
            }
        }

        // Generate formatted key: ATHAR-XXXX-XXXX-XXXX
        $raw = strtoupper(bin2hex(random_bytes(6)));
        $formatted = 'ATHAR-' . substr($raw, 0, 4) . '-' . substr($raw, 4, 4) . '-' . substr($raw, 8, 4);

        if (is_dir(STORAGE_DIR) && is_writable(STORAGE_DIR)) {
            @file_put_contents(RECOVERY_FILE, $formatted, LOCK_EX);
            @chmod(RECOVERY_FILE, 0600);
        }

        return $formatted;
    }

    /**
     * Verify Emergency Recovery Key
     */
    public static function verifyRecoveryKey(string $inputKey): bool
    {
        $current = self::getRecoveryKey();
        $cleanInput = strtoupper((string)preg_replace('/[^A-Z0-9]/', '', $inputKey));
        $cleanCurrent = strtoupper((string)preg_replace('/[^A-Z0-9]/', '', $current));

        return !empty($cleanInput) && hash_equals($cleanCurrent, $cleanInput);
    }

    /**
     * Reset Admin Password using Emergency Recovery Key
     */
    public static function resetPasswordWithRecoveryKey(string $recoveryKey, string $newPassword): array
    {
        $clientIp = Helpers::getClientIp();

        // 1. IP and global rate limiting on emergency recovery attempts
        if (RateLimiter::isLocked('recovery', 5, 15, $clientIp) || RateLimiter::isLocked('recovery_global', 15, 15, 'global')) {
            $remainingMinutes = max(
                RateLimiter::getRemainingLockoutMinutes('recovery', 15, $clientIp),
                RateLimiter::getRemainingLockoutMinutes('recovery_global', 15, 'global')
            );
            AuditLogger::log('recovery_locked', 'Emergency recovery blocked: rate limit exceeded', [
                'ip'                => $clientIp,
                'remaining_minutes' => $remainingMinutes
            ]);

            return [
                'success' => false,
                'message' => I18n::t('account_locked_temp', ['minutes' => $remainingMinutes])
            ];
        }

        if (!self::verifyRecoveryKey($recoveryKey)) {
            RateLimiter::recordAttempt('recovery', $clientIp);
            RateLimiter::recordAttempt('recovery_global', 'global');
            AuditLogger::log('recovery_failed', 'Failed emergency recovery key attempt', [
                'ip' => $clientIp
            ]);

            return [
                'success' => false,
                'message' => I18n::t('recovery_key_invalid')
            ];
        }

        // Key is valid - clear attempts
        RateLimiter::clearAttempts('recovery', $clientIp);
        RateLimiter::clearAttempts('recovery_global', 'global');

        if (strlen($newPassword) < 8) {
            return [
                'success' => false,
                'message' => I18n::t('password_requirements')
            ];
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->query("SELECT id, username FROM users ORDER BY id ASC LIMIT 1");
        $user = $stmt->fetch();

        if (!$user) {
            return [
                'success' => false,
                'message' => I18n::t('user_not_found')
            ];
        }

        $hash = password_hash($newPassword, PASSWORD_BCRYPT);
        $updateStmt = $pdo->prepare("
            UPDATE users 
            SET password_hash = :p,
                failed_login_attempts = 0,
                locked_until = NULL,
                session_version = COALESCE(session_version, 1) + 1
            WHERE id = :id
        ");
        $updateStmt->execute([':p' => $hash, ':id' => $user['id']]);

        // One-time rotation: regenerate recovery key
        @unlink(RECOVERY_FILE);
        $newKey = self::getRecoveryKey();

        AuditLogger::log('recovery_reset', 'Admin password reset using Emergency Recovery Key', [
            'username' => $user['username'],
            'user_id'  => $user['id']
        ], $user['username'], (int)$user['id']);

        return [
            'success'          => true,
            'message'          => I18n::t('password_reset_success'),
            'new_recovery_key' => $newKey
        ];
    }
}
