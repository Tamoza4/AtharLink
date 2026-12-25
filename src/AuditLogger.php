<?php
declare(strict_types=1);

namespace AtharLink;

use PDO;
use Throwable;

/**
 * Enterprise Admin Audit & Activity Logger
 * Records administrative authentication, link operations, settings alterations, and security events.
 */
class AuditLogger
{
    private static ?array $actorOverride = null;

    /**
     * Override actor identity and channel for the current request (e.g., API Bearer or CLI)
     */
    public static function setActor(?int $userId, ?string $username, string $channel = 'web'): void
    {
        self::$actorOverride = [
            'user_id'  => $userId,
            'username' => $username,
            'channel'  => $channel,
        ];
    }

    /**
     * Clear any request-scoped actor override
     */
    public static function clearActor(): void
    {
        self::$actorOverride = null;
    }

    /**
     * Classify event severity based on action key
     */
    public static function resolveSeverity(string $action): string
    {
        return match ($action) {
            'restore_backup', 'clear_logs', 'recovery_reset', 'account_locked',
            'cli_password_reset', 'apply_update', 'do_install' => 'critical',

            'login_failed', 'login_locked', 'login_locked_ip', 'recovery_failed',
            'recovery_locked', 'api_auth_failed', 'api_rate_limited', 'delete_link',
            'reset_clicks', 'regen_token', 'prune_logs', 'rebuild_repair' => 'warning',

            default => 'info',
        };
    }

    /**
     * Log an administrative or security event
     */
    public static function log(
        string $action,
        string $description,
        ?array $details = null,
        ?string $username = null,
        ?int $userId = null
    ): void {
        try {
            $pdo = Database::getConnection();

            if ($username === null) {
                $username = self::$actorOverride['username'] ?? ($_SESSION['athar_username'] ?? 'system');
            }
            if ($userId === null) {
                $userId = self::$actorOverride['user_id'] ?? (isset($_SESSION['athar_user_id']) ? (int)$_SESSION['athar_user_id'] : null);
            }

            $channel = self::$actorOverride['channel'] ?? (php_sapi_name() === 'cli' ? 'cli' : 'web');
            $severity = self::resolveSeverity($action);

            $ip = ($channel === 'cli') ? 'CLI' : Helpers::getClientIp();
            $ua = isset($_SERVER['HTTP_USER_AGENT']) ? substr((string)$_SERVER['HTTP_USER_AGENT'], 0, 500) : null;
            $detailsJson = ($details !== null && !empty($details))
                ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : null;

            $prevHash = $pdo->query("SELECT entry_hash FROM audit_logs ORDER BY id DESC LIMIT 1")->fetchColumn();
            $payload = implode('|', [
                $prevHash ?: 'GENESIS',
                (string)($userId ?? ''),
                $username,
                $channel,
                $severity,
                $action,
                $description,
                $detailsJson ?? '',
            ]);
            $entryHash = hash_hmac('sha256', $payload, get_app_secret());

            $stmt = $pdo->prepare("
                INSERT INTO audit_logs (user_id, username, action, description, details, ip_address, user_agent, channel, severity, entry_hash, created_at)
                VALUES (:uid, :uname, :action, :desc, :details, :ip, :ua, :channel, :severity, :ehash, CURRENT_TIMESTAMP)
            ");

            $stmt->execute([
                ':uid'      => $userId,
                ':uname'    => $username,
                ':action'   => $action,
                ':desc'     => $description,
                ':details'  => $detailsJson,
                ':ip'       => $ip,
                ':ua'       => $ua,
                ':channel'  => $channel,
                ':severity' => $severity,
                ':ehash'    => $entryHash,
            ]);
        } catch (Throwable $e) {
            error_log('AtharLink AuditLog Error: ' . $e->getMessage());
        }
    }

    /**
     * Build shared WHERE clause and bindings for audit log queries
     */
    private static function buildFilterWhere(?string $action, ?string $search, ?string $fromDate, ?string $toDate): array
    {
        $where = [];
        $params = [];

        if (!empty($action) && $action !== 'all') {
            $where[] = 'action = :action';
            $params[':action'] = $action;
        }

        if (!empty($search)) {
            $where[] = '(description LIKE :search OR username LIKE :search OR ip_address LIKE :search OR details LIKE :search)';
            $params[':search'] = '%' . $search . '%';
        }

        if (!empty($fromDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($fromDate))) {
            $where[] = 'created_at >= :from_dt';
            $params[':from_dt'] = trim($fromDate) . ' 00:00:00';
        }

        if (!empty($toDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($toDate))) {
            $where[] = 'created_at <= :to_dt';
            $params[':to_dt'] = trim($toDate) . ' 23:59:59';
        }

        $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';
        return [$whereClause, $params];
    }

    /**
     * Retrieve paginated audit logs with optional filters
     */
    public static function getLogs(
        int $limit = 50,
        int $offset = 0,
        ?string $action = null,
        ?string $search = null,
        ?string $fromDate = null,
        ?string $toDate = null
    ): array {
        $pdo = Database::getConnection();
        [$whereClause, $params] = self::buildFilterWhere($action, $search, $fromDate, $toDate);

        $sql = "
            SELECT * FROM audit_logs
            {$whereClause}
            ORDER BY id DESC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Count total audit logs matching criteria
     */
    public static function countLogs(
        ?string $action = null,
        ?string $search = null,
        ?string $fromDate = null,
        ?string $toDate = null
    ): int {
        $pdo = Database::getConnection();
        [$whereClause, $params] = self::buildFilterWhere($action, $search, $fromDate, $toDate);

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs {$whereClause}");
        $stmt->execute($params);

        return (int)$stmt->fetchColumn();
    }

    /**
     * Get distinct action types in the log for filtering dropdown
     */
    public static function getDistinctActions(): array
    {
        $pdo = Database::getConnection();
        return $pdo->query("SELECT DISTINCT action FROM audit_logs ORDER BY action ASC")->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Export audit logs to CSV or JSON (respecting active filters, bounded & cursor-streamed)
     */
    public static function export(
        string $format = 'csv',
        ?string $action = null,
        ?string $search = null,
        ?string $fromDate = null,
        ?string $toDate = null
    ): string {
        $pdo = Database::getConnection();
        [$whereClause, $params] = self::buildFilterWhere($action, $search, $fromDate, $toDate);

        $sql = "
            SELECT id, created_at, username, channel, severity, action, description, details, ip_address, user_agent, entry_hash
            FROM audit_logs
            {$whereClause}
            ORDER BY id DESC
            LIMIT 10000
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        if ($format === 'json') {
            $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
            return (string)json_encode($logs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $output = fopen('php://temp', 'r+');
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, ['ID', 'Timestamp', 'Username', 'Channel', 'Severity', 'Action', 'Description', 'Details', 'IP Address', 'User Agent', 'Entry Hash']);

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($output, [
                $row['id'],
                $row['created_at'],
                Helpers::sanitizeForCsv((string)$row['username']),
                Helpers::sanitizeForCsv((string)($row['channel'] ?? 'web')),
                Helpers::sanitizeForCsv((string)($row['severity'] ?? 'info')),
                Helpers::sanitizeForCsv((string)$row['action']),
                Helpers::sanitizeForCsv((string)$row['description']),
                Helpers::sanitizeForCsv((string)($row['details'] ?? '')),
                Helpers::sanitizeForCsv((string)($row['ip_address'] ?? '')),
                Helpers::sanitizeForCsv((string)($row['user_agent'] ?? '')),
                Helpers::sanitizeForCsv((string)($row['entry_hash'] ?? ''))
            ]);
        }

        rewind($output);
        $csv = stream_get_contents($output);
        fclose($output);

        return (string)$csv;
    }
}
