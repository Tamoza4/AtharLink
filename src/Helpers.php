<?php
declare(strict_types=1);

namespace AtharLink;

/**
 * Global Helper Utilities
 */
class Helpers
{
    /**
     * Get per-request CSP nonce string
     */
    public static function cspNonce(): string
    {
        return defined('CSP_NONCE') ? (string)CSP_NONCE : '';
    }

    /**
     * Escape HTML output against XSS (OWASP compliant)
     */
    public static function e(?string $value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /**
     * Send JSON HTTP response and terminate
     */
    public static function json(mixed $data, int $status = 200): void
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-cache, no-store, must-revalidate');
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * Check if current request was sent via AJAX / Fetch
     */
    public static function isAjax(): bool
    {
        return (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
            || (isset($_SERVER['HTTP_ACCEPT']) && str_contains(strtolower($_SERVER['HTTP_ACCEPT']), 'application/json'));
    }

    /**
     * Validate and normalize an HTTP Host value against strict RFC syntax and optional allowlist
     */
    public static function resolveValidatedHost(): string
    {
        $hostPattern = '/^(\[[a-f0-9:]+\]|[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?)*)(:\d{1,5})?$/i';

        $allowedList = [];
        if (defined('ALLOWED_HOSTS') && ALLOWED_HOSTS !== '') {
            foreach (explode(',', (string)ALLOWED_HOSTS) as $entry) {
                $clean = strtolower(trim($entry));
                if ($clean !== '' && preg_match($hostPattern, $clean)) {
                    $allowedList[] = $clean;
                }
            }
        }

        $candidates = [];
        if (!empty($_SERVER['HTTP_HOST'])) {
            $candidates[] = trim((string)$_SERVER['HTTP_HOST']);
        }
        if (!empty($_SERVER['SERVER_NAME'])) {
            $serverHost = trim((string)$_SERVER['SERVER_NAME']);
            $port = isset($_SERVER['SERVER_PORT']) ? (int)$_SERVER['SERVER_PORT'] : 0;
            if ($port > 0 && $port !== 80 && $port !== 443 && !str_contains($serverHost, ':')) {
                $serverHost .= ':' . $port;
            }
            $candidates[] = $serverHost;
        }

        foreach ($candidates as $candidate) {
            if (!preg_match($hostPattern, $candidate)) {
                continue;
            }

            if (!empty($allowedList)) {
                $candLower = strtolower($candidate);
                $candNoPort = preg_replace('/:\d+$/', '', $candLower);
                if (in_array($candLower, $allowedList, true) || in_array($candNoPort, $allowedList, true)) {
                    return $candidate;
                }
                continue;
            }

            return $candidate;
        }

        if (!empty($allowedList)) {
            return $allowedList[0];
        }

        return 'localhost';
    }

    /**
     * Validate a canonical application URL (http/https with host, no credentials/query/fragment)
     */
    public static function sanitizeCanonicalAppUrl(?string $url): ?string
    {
        $url = trim((string)($url ?? ''));
        if ($url === '' || preg_match('/[\r\n\0]/', $url)) {
            return null;
        }
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        return rtrim($url, '/');
    }

    /**
     * Get configured max streaming download size in bytes (DB setting > env constant > 200 MB)
     */
    public static function getMaxStreamDownloadBytes(): int
    {
        $defaultBytes = defined('MAX_STREAM_DOWNLOAD_BYTES') ? MAX_STREAM_DOWNLOAD_BYTES : (200 * 1024 * 1024);
        if (defined('DB_PATH') && file_exists(DB_PATH)) {
            try {
                $dbMb = Database::getSetting('max_stream_download_mb', '');
                if ($dbMb !== null && $dbMb !== '' && is_numeric($dbMb)) {
                    $mb = max(1, min(2048, (int)$dbMb));
                    return $mb * 1024 * 1024;
                }
            } catch (\Throwable) {}
        }
        return $defaultBytes;
    }

    /**
     * Get configured public counter / badge rate limit per minute per IP (DB setting > env constant > 200)
     */
    public static function getPublicCounterRateLimit(): int
    {
        $defaultLimit = defined('PUBLIC_COUNTER_RATE_LIMIT') ? PUBLIC_COUNTER_RATE_LIMIT : 200;
        if (defined('DB_PATH') && file_exists(DB_PATH)) {
            try {
                $dbLimit = Database::getSetting('public_counter_rate_limit', '');
                if ($dbLimit !== null && $dbLimit !== '' && is_numeric($dbLimit)) {
                    return max(10, min(5000, (int)$dbLimit));
                }
            } catch (\Throwable) {}
        }
        return $defaultLimit;
    }

    /**
     * Get Application Base URL
     */
    public static function baseUrl(string $path = ''): string
    {
        static $cachedBase = null;
        if ($cachedBase === null) {
            // 1. Highest priority: environment variable ATHAR_APP_URL
            if (defined('APP_URL') && APP_URL !== '') {
                $cleanEnvUrl = self::sanitizeCanonicalAppUrl((string)APP_URL);
                if ($cleanEnvUrl !== null) {
                    $cachedBase = $cleanEnvUrl;
                }
            }

            // 2. Second priority: dashboard setting 'app_url' (if configured)
            if ($cachedBase === null && defined('DB_PATH') && file_exists(DB_PATH) && class_exists(Database::class)) {
                try {
                    $dbAppUrl = Database::getSetting('app_url', '');
                    $cleanDbUrl = self::sanitizeCanonicalAppUrl($dbAppUrl);
                    if ($cleanDbUrl !== null) {
                        $cachedBase = $cleanDbUrl;
                    }
                } catch (\Throwable) {}
            }

            // 3. Fallback: auto-detect from validated host
            if ($cachedBase === null) {
                if (php_sapi_name() === 'cli') {
                    $cachedBase = 'http://localhost';
                } else {
                    $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                        || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)
                        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

                    $protocol = $isSecure ? 'https://' : 'http://';
                    $host = self::resolveValidatedHost();

                    // Get root directory script path
                    $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
                    // Remove /api/v1 or subdirectories if called from api
                    $scriptDir = preg_replace('#/(api(/v1)?|c|r)$#i', '', $scriptDir);
                    $scriptDir = rtrim((string)$scriptDir, '/');

                    $cachedBase = $protocol . $host . ($scriptDir !== '' ? $scriptDir : '');
                }
            }
        }

        $trimmedPath = ltrim($path, '/');
        return $trimmedPath === '' ? $cachedBase : $cachedBase . '/' . $trimmedPath;
    }

    /**
     * Generate Tracking URL for a slug
     */
    public static function trackingUrl(string $slug): string
    {
        // Support clean rewrite /c/{slug} or fallback to r.php?slug={slug}
        return self::baseUrl('r.php?slug=' . urlencode($slug));
    }

    /**
     * Get clean relative request path (e.g. 'admin', 'portal', or '')
     */
    public static function getRequestPath(): string
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = (string)(parse_url($uri, PHP_URL_PATH) ?? '/');
        $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
        $scriptDir = rtrim($scriptDir, '/');

        if ($scriptDir !== '' && str_starts_with($path, $scriptDir)) {
            $path = substr($path, strlen($scriptDir));
        }

        $path = trim($path, '/');
        if ($path === 'index.php') {
            return '';
        }
        if (str_starts_with($path, 'index.php/')) {
            $path = trim(substr($path, 10), '/');
        }
        return $path;
    }

    /**
     * Get configured application timezone
     */
    public static function getTimezone(bool $force = false): string
    {
        static $cachedTz = null;
        if ($cachedTz === null || $force) {
            try {
                $tz = Database::getSetting('app_timezone', 'UTC');
                $cachedTz = in_array($tz, timezone_identifiers_list(), true) ? $tz : 'UTC';
            } catch (\Throwable) {
                $cachedTz = 'UTC';
            }
        }
        return $cachedTz;
    }

    /**
     * Apply configured application timezone to PHP runtime
     */
    public static function applyTimezone(bool $force = false): void
    {
        static $applied = false;
        if (!$applied || $force) {
            $applied = true;
            $tz = self::getTimezone($force);
            date_default_timezone_set($tz);
        }
    }

    /**
     * Get SQLite datetime modifier for current application timezone (e.g. '+180 minutes')
     */
    public static function getTimezoneModifier(bool $force = false): string
    {
        static $cachedModifier = null;
        if ($cachedModifier === null || $force) {
            $tzName = self::getTimezone($force);
            try {
                $tz = new \DateTimeZone($tzName);
                $offsetSeconds = $tz->getOffset(new \DateTime('now', new \DateTimeZone('UTC')));
                $offsetMinutes = (int)round($offsetSeconds / 60);
                $cachedModifier = ($offsetMinutes >= 0 ? '+' : '') . $offsetMinutes . ' minutes';
            } catch (\Throwable) {
                $cachedModifier = '+0 minutes';
            }
        }
        return $cachedModifier;
    }

    /**
     * Get all official IANA timezones formatted uniformly with current UTC offset
     * e.g. ['Asia/Riyadh' => '(UTC+03:00) Asia/Riyadh', ...]
     *
     * @return array<string, string>
     */
    public static function getTimezoneList(): array
    {
        static $list = null;
        if ($list !== null) {
            return $list;
        }

        $now = new \DateTime('now', new \DateTimeZone('UTC'));
        $identifiers = \DateTimeZone::listIdentifiers();
        $entries = [];

        foreach ($identifiers as $id) {
            try {
                $tz = new \DateTimeZone($id);
                $offset = $tz->getOffset($now);
                $hours = intdiv($offset, 3600);
                $minutes = abs(intdiv($offset % 3600, 60));
                $sign = $hours >= 0 ? '+' : '-';
                $offsetLabel = sprintf('UTC%s%02d:%02d', $sign, abs($hours), $minutes);

                $entries[] = [
                    'id'     => $id,
                    'offset' => $offset,
                    'label'  => '(' . $offsetLabel . ') ' . $id
                ];
            } catch (\Throwable) {
                continue;
            }
        }

        // Sort by offset ascending, then alphabetically by IANA identifier
        usort($entries, function (array $a, array $b): int {
            if ($a['offset'] === $b['offset']) {
                return strcmp($a['id'], $b['id']);
            }
            return $a['offset'] <=> $b['offset'];
        });

        $list = [];
        foreach ($entries as $e) {
            $list[$e['id']] = $e['label'];
        }

        return $list;
    }

    /**
     * Format a UTC database timestamp into application timezone
     */
    public static function formatDate(?string $utcDate, string $format = 'Y-m-d H:i'): string
    {
        if (empty($utcDate)) {
            return '';
        }
        self::applyTimezone();
        $ts = strtotime($utcDate . (str_contains($utcDate, 'Z') || str_contains($utcDate, '+') ? '' : ' UTC'));
        if ($ts === false) {
            return $utcDate;
        }
        return date($format, $ts);
    }

    /**
     * Sanitize cell value for CSV / Excel to prevent Formula Injection (CWE-1236)
     */
    public static function sanitizeForCsv(mixed $value): string
    {
        $str = (string)($value ?? '');
        $trimmed = ltrim($str);
        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r", '%'], true)) {
            return "'" . $str;
        }
        return $str;
    }

    /**
     * Check if an IP address belongs to a CIDR subnet (IPv4 & IPv6)
     */
    public static function ipInCidr(string $ip, string $range): bool
    {
        if (!str_contains($range, '/')) {
            return $ip === $range;
        }

        [$subnet, $bitsStr] = explode('/', $range, 2);
        $bits = (int)$bitsStr;

        // IPv4 CIDR matching
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            if ($bits < 0 || $bits > 32) {
                return false;
            }
            $ipLong = ip2long($ip);
            $subnetLong = ip2long($subnet);
            $mask = $bits === 0 ? 0 : (-1 << (32 - $bits));
            return ($ipLong & $mask) === ($subnetLong & $mask);
        }

        // IPv6 CIDR matching
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) && filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            if ($bits < 0 || $bits > 128) {
                return false;
            }
            $ipBin = inet_pton($ip);
            $subnetBin = inet_pton($subnet);
            if ($ipBin === false || $subnetBin === false) {
                return false;
            }

            $bytes = (int)($bits / 8);
            $remainingBits = $bits % 8;

            if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
                return false;
            }
            if ($remainingBits > 0) {
                $mask = 0xFF << (8 - $remainingBits);
                if ((ord($ipBin[$bytes]) & $mask) !== (ord($subnetBin[$bytes]) & $mask)) {
                    return false;
                }
            }
            return true;
        }

        return false;
    }

    /**
     * Check if a remote address belongs to Cloudflare official edge IP ranges
     */
    public static function isCloudflareProxy(string $remoteAddr): bool
    {
        $cfRanges = [
            // IPv4
            '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
            '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
            '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
            '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
            // IPv6
            '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
            '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32'
        ];

        foreach ($cfRanges as $cidr) {
            if (self::ipInCidr($remoteAddr, $cidr)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if a remote address is a trusted proxy, local loopback, or Cloudflare node
     */
    public static function isTrustedProxy(string $remoteAddr): bool
    {
        if ($remoteAddr === '127.0.0.1' || $remoteAddr === '::1' || str_starts_with($remoteAddr, '127.')) {
            return true;
        }

        // Private / internal network ranges (RFC 1918 & RFC 4193)
        if (filter_var($remoteAddr, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }

        // Custom trusted proxies defined in config
        if (defined('TRUSTED_PROXIES') && is_array(TRUSTED_PROXIES)) {
            foreach (TRUSTED_PROXIES as $trusted) {
                if (self::ipInCidr($remoteAddr, (string)$trusted)) {
                    return true;
                }
            }
        }

        return self::isCloudflareProxy($remoteAddr);
    }

    /**
     * Get Client IP Address with hardened proxy validation (anti-spoofing)
     */
    public static function getClientIp(): string
    {
        $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        // 1. Only trust CF-Connecting-IP when the direct peer is an authentic Cloudflare edge IP
        if (self::isCloudflareProxy($remoteAddr) && !empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            $cfIp = trim((string)$_SERVER['HTTP_CF_CONNECTING_IP']);
            if (filter_var($cfIp, FILTER_VALIDATE_IP)) {
                return $cfIp;
            }
        }

        // 2. For trusted local/reverse proxies, walk X-Forwarded-For right-to-left
        //    to pick the first untrusted client IP appended by our proxy (prevents client-side spoofing)
        if (self::isTrustedProxy($remoteAddr) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ips = array_reverse(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']));
            $fallbackIp = null;
            foreach ($ips as $rawIp) {
                $ip = trim($rawIp);
                if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                    continue;
                }
                if ($fallbackIp === null) {
                    $fallbackIp = $ip;
                }
                if (!self::isTrustedProxy($ip)) {
                    return $ip;
                }
            }
            if ($fallbackIp !== null) {
                return $fallbackIp;
            }
        }

        // 3. Direct connection or untrusted proxy - REMOTE_ADDR cannot be spoofed by client
        if (filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
            return $remoteAddr;
        }

        return '127.0.0.1';
    }

    /**
     * Anonymize IP hash (GDPR compliant)
     */
    public static function hashIp(string $ip): string
    {
        // Anonymize the last octet / portion of IP before hashing
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ip);
            $parts[3] = '0';
            $anonymized = implode('.', $parts);
        } elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $parts = explode(':', $ip);
            $anonymized = implode(':', array_slice($parts, 0, 3)) . '::';
        } else {
            $anonymized = '0.0.0.0';
        }

        $secret = get_app_secret();
        return hash_hmac('sha256', $anonymized, $secret);
    }

    /**
     * Detect Country ISO code from Cloudflare / Proxy headers
     */
    public static function getCountryCode(): string
    {
        $headers = [
            'HTTP_CF_IPCOUNTRY',
            'HTTP_X_COUNTRY_CODE',
            'HTTP_GEOIP_COUNTRY_CODE'
        ];

        foreach ($headers as $header) {
            if (!empty($_SERVER[$header])) {
                $code = strtoupper(trim((string)$_SERVER[$header]));
                if (preg_match('/^[A-Z]{2}$/', $code)) {
                    return $code;
                }
            }
        }

        return 'XX';
    }

    /**
     * Convert 2-letter ISO Country Code to full official English country name
     */
    public static function getCountryName(?string $code): string
    {
        $code = strtoupper(trim((string)($code ?? '')));
        if ($code === '' || $code === 'XX') {
            return I18n::t('unknown_country');
        }

        static $countries = [
            'AF' => 'Afghanistan',
            'AL' => 'Albania',
            'DZ' => 'Algeria',
            'AS' => 'American Samoa',
            'AD' => 'Andorra',
            'AO' => 'Angola',
            'AI' => 'Anguilla',
            'AQ' => 'Antarctica',
            'AG' => 'Antigua and Barbuda',
            'AR' => 'Argentina',
            'AM' => 'Armenia',
            'AW' => 'Aruba',
            'AU' => 'Australia',
            'AT' => 'Austria',
            'AZ' => 'Azerbaijan',
            'BS' => 'Bahamas',
            'BH' => 'Bahrain',
            'BD' => 'Bangladesh',
            'BB' => 'Barbados',
            'BY' => 'Belarus',
            'BE' => 'Belgium',
            'BZ' => 'Belize',
            'BJ' => 'Benin',
            'BM' => 'Bermuda',
            'BT' => 'Bhutan',
            'BO' => 'Bolivia',
            'BA' => 'Bosnia and Herzegovina',
            'BW' => 'Botswana',
            'BR' => 'Brazil',
            'IO' => 'British Indian Ocean Territory',
            'BN' => 'Brunei',
            'BG' => 'Bulgaria',
            'BF' => 'Burkina Faso',
            'BI' => 'Burundi',
            'CV' => 'Cabo Verde',
            'KH' => 'Cambodia',
            'CM' => 'Cameroon',
            'CA' => 'Canada',
            'KY' => 'Cayman Islands',
            'CF' => 'Central African Republic',
            'TD' => 'Chad',
            'CL' => 'Chile',
            'CN' => 'China',
            'CX' => 'Christmas Island',
            'CC' => 'Cocos (Keeling) Islands',
            'CO' => 'Colombia',
            'KM' => 'Comoros',
            'CG' => 'Congo',
            'CD' => 'Congo (DRC)',
            'CK' => 'Cook Islands',
            'CR' => 'Costa Rica',
            'CI' => "Côte d'Ivoire",
            'HR' => 'Croatia',
            'CU' => 'Cuba',
            'CW' => 'Curaçao',
            'CY' => 'Cyprus',
            'CZ' => 'Czech Republic',
            'DK' => 'Denmark',
            'DJ' => 'Djibouti',
            'DM' => 'Dominica',
            'DO' => 'Dominican Republic',
            'EC' => 'Ecuador',
            'EG' => 'Egypt',
            'SV' => 'El Salvador',
            'GQ' => 'Equatorial Guinea',
            'ER' => 'Eritrea',
            'EE' => 'Estonia',
            'SZ' => 'Eswatini',
            'ET' => 'Ethiopia',
            'FK' => 'Falkland Islands',
            'FO' => 'Faroe Islands',
            'FJ' => 'Fiji',
            'FI' => 'Finland',
            'FR' => 'France',
            'GF' => 'French Guiana',
            'PF' => 'French Polynesia',
            'GA' => 'Gabon',
            'GM' => 'Gambia',
            'GE' => 'Georgia',
            'DE' => 'Germany',
            'GH' => 'Ghana',
            'GI' => 'Gibraltar',
            'GR' => 'Greece',
            'GL' => 'Greenland',
            'GD' => 'Grenada',
            'GP' => 'Guadeloupe',
            'GU' => 'Guam',
            'GT' => 'Guatemala',
            'GG' => 'Guernsey',
            'GN' => 'Guinea',
            'GW' => 'Guinea-Bissau',
            'GY' => 'Guyana',
            'HT' => 'Haiti',
            'HN' => 'Honduras',
            'HK' => 'Hong Kong',
            'HU' => 'Hungary',
            'IS' => 'Iceland',
            'IN' => 'India',
            'ID' => 'Indonesia',
            'IR' => 'Iran',
            'IQ' => 'Iraq',
            'IE' => 'Ireland',
            'IM' => 'Isle of Man',
            'IL' => 'Palestine',
            'IT' => 'Italy',
            'JM' => 'Jamaica',
            'JP' => 'Japan',
            'JE' => 'Jersey',
            'JO' => 'Jordan',
            'KZ' => 'Kazakhstan',
            'KE' => 'Kenya',
            'KI' => 'Kiribati',
            'KP' => 'North Korea',
            'KR' => 'South Korea',
            'KW' => 'Kuwait',
            'KG' => 'Kyrgyzstan',
            'LA' => 'Laos',
            'LV' => 'Latvia',
            'LB' => 'Lebanon',
            'LS' => 'Lesotho',
            'LR' => 'Liberia',
            'LY' => 'Libya',
            'LI' => 'Liechtenstein',
            'LT' => 'Lithuania',
            'LU' => 'Luxembourg',
            'MO' => 'Macao',
            'MG' => 'Madagascar',
            'MW' => 'Malawi',
            'MY' => 'Malaysia',
            'MV' => 'Maldives',
            'ML' => 'Mali',
            'MT' => 'Malta',
            'MH' => 'Marshall Islands',
            'MQ' => 'Martinique',
            'MR' => 'Mauritania',
            'MU' => 'Mauritius',
            'YT' => 'Mayotte',
            'MX' => 'Mexico',
            'FM' => 'Micronesia',
            'MD' => 'Moldova',
            'MC' => 'Monaco',
            'MN' => 'Mongolia',
            'ME' => 'Montenegro',
            'MS' => 'Montserrat',
            'MA' => 'Morocco',
            'MZ' => 'Mozambique',
            'MM' => 'Myanmar',
            'NA' => 'Namibia',
            'NR' => 'Nauru',
            'NP' => 'Nepal',
            'NL' => 'Netherlands',
            'NC' => 'New Caledonia',
            'NZ' => 'New Zealand',
            'NI' => 'Nicaragua',
            'NE' => 'Niger',
            'NG' => 'Nigeria',
            'NU' => 'Niue',
            'MK' => 'North Macedonia',
            'MP' => 'Northern Mariana Islands',
            'NO' => 'Norway',
            'OM' => 'Oman',
            'PK' => 'Pakistan',
            'PW' => 'Palau',
            'PS' => 'Palestine',
            'PA' => 'Panama',
            'PG' => 'Papua New Guinea',
            'PY' => 'Paraguay',
            'PE' => 'Peru',
            'PH' => 'Philippines',
            'PL' => 'Poland',
            'PT' => 'Portugal',
            'PR' => 'Puerto Rico',
            'QA' => 'Qatar',
            'RE' => 'Réunion',
            'RO' => 'Romania',
            'RU' => 'Russia',
            'RW' => 'Rwanda',
            'BL' => 'Saint Barthélemy',
            'SH' => 'Saint Helena',
            'KN' => 'Saint Kitts and Nevis',
            'LC' => 'Saint Lucia',
            'MF' => 'Saint Martin',
            'PM' => 'Saint Pierre and Miquelon',
            'VC' => 'Saint Vincent and the Grenadines',
            'WS' => 'Samoa',
            'SM' => 'San Marino',
            'ST' => 'Sao Tome and Principe',
            'SA' => 'Saudi Arabia',
            'SN' => 'Senegal',
            'RS' => 'Serbia',
            'SC' => 'Seychelles',
            'SL' => 'Sierra Leone',
            'SG' => 'Singapore',
            'SX' => 'Sint Maarten',
            'SK' => 'Slovakia',
            'SI' => 'Slovenia',
            'SB' => 'Solomon Islands',
            'SO' => 'Somalia',
            'ZA' => 'South Africa',
            'SS' => 'South Sudan',
            'ES' => 'Spain',
            'LK' => 'Sri Lanka',
            'SD' => 'Sudan',
            'SR' => 'Suriname',
            'SE' => 'Sweden',
            'CH' => 'Switzerland',
            'SY' => 'Syria',
            'TW' => 'Taiwan',
            'TJ' => 'Tajikistan',
            'TZ' => 'Tanzania',
            'TH' => 'Thailand',
            'TL' => 'Timor-Leste',
            'TG' => 'Togo',
            'TK' => 'Tokelau',
            'TO' => 'Tonga',
            'TT' => 'Trinidad and Tobago',
            'TN' => 'Tunisia',
            'TR' => 'Turkey',
            'TM' => 'Turkmenistan',
            'TC' => 'Turks and Caicos Islands',
            'TV' => 'Tuvalu',
            'UG' => 'Uganda',
            'UA' => 'Ukraine',
            'AE' => 'United Arab Emirates',
            'GB' => 'United Kingdom',
            'US' => 'United States',
            'UY' => 'Uruguay',
            'UZ' => 'Uzbekistan',
            'VU' => 'Vanuatu',
            'VA' => 'Vatican City',
            'VE' => 'Venezuela',
            'VN' => 'Vietnam',
            'VG' => 'Virgin Islands (British)',
            'VI' => 'Virgin Islands (U.S.)',
            'WF' => 'Wallis and Futuna',
            'EH' => 'Western Sahara',
            'YE' => 'Yemen',
            'ZM' => 'Zambia',
            'ZW' => 'Zimbabwe'
        ];

        return $countries[$code] ?? $code;
    }

    /**
     * Parse User-Agent string for Device Type, Browser, and Operating System
     */
    public static function parseUserAgent(?string $ua): array
    {
        $ua = trim((string)($ua ?? ''));
        $result = [
            'device_type' => 'desktop',
            'browser'     => 'Other',
            'platform'    => 'Other'
        ];

        if ($ua === '') {
            return $result;
        }

        // 1. Bot / Crawler detection
        if (preg_match('/(bot|crawl|spider|slurp|facebookexternalhit|whatsapp|telegram|curl|wget|python|postman)/i', $ua)) {
            $result['device_type'] = 'bot';
            $result['browser'] = 'Bot';
            return $result;
        }

        // 2. Device Type detection
        if (preg_match('/(tablet|ipad|playbook|silk)|(android(?!.*mobi))/i', $ua)) {
            $result['device_type'] = 'tablet';
        } elseif (preg_match('/(mobile|ipod|iphone|android|blackberry|iemobile|opera mini)/i', $ua)) {
            $result['device_type'] = 'mobile';
        } else {
            $result['device_type'] = 'desktop';
        }

        // 3. Platform / OS detection
        if (preg_match('/windows nt/i', $ua)) {
            $result['platform'] = 'Windows';
        } elseif (preg_match('/macintosh|mac os x/i', $ua)) {
            $result['platform'] = 'macOS';
        } elseif (preg_match('/android/i', $ua)) {
            $result['platform'] = 'Android';
        } elseif (preg_match('/iphone|ipad|ipod/i', $ua)) {
            $result['platform'] = 'iOS';
        } elseif (preg_match('/linux/i', $ua)) {
            $result['platform'] = 'Linux';
        }

        // 4. Browser detection
        if (preg_match('/edg\/|edge\//i', $ua)) {
            $result['browser'] = 'Edge';
        } elseif (preg_match('/opr\/|opera\//i', $ua)) {
            $result['browser'] = 'Opera';
        } elseif (preg_match('/chrome\/|crios\//i', $ua)) {
            $result['browser'] = 'Chrome';
        } elseif (preg_match('/firefox\/|fxios\//i', $ua)) {
            $result['browser'] = 'Firefox';
        } elseif (preg_match('/safari\//i', $ua) && !preg_match('/chrome\/|crios\//i', $ua)) {
            $result['browser'] = 'Safari';
        }

        return $result;
    }

    /**
     * Generate secure random alphanumeric slug
     */
    public static function generateSlug(int $length = 6): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $max = strlen($chars) - 1;
        $slug = '';
        for ($i = 0; $i < $length; $i++) {
            $slug .= $chars[random_int(0, $max)];
        }
        return $slug;
    }

    /**
     * Validate slug characters and length
     */
    public static function isValidSlug(string $slug): bool
    {
        return (bool)preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $slug);
    }

    /**
     * Merge inbound UTM parameters to destination URL
     */
    public static function mergeUtmParameters(string $targetUrl, array $incomingParams): string
    {
        $utmKeys = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];
        $utmToForward = [];

        foreach ($utmKeys as $key) {
            if (isset($incomingParams[$key]) && is_string($incomingParams[$key]) && trim($incomingParams[$key]) !== '') {
                $utmToForward[$key] = trim($incomingParams[$key]);
            }
        }

        if (empty($utmToForward)) {
            return $targetUrl;
        }

        $parts = parse_url($targetUrl);
        if ($parts === false) {
            return $targetUrl;
        }

        $targetQuery = [];
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $targetQuery);
        }

        // Merge: inbound UTM will supplement if not already present
        $mergedQuery = array_merge($utmToForward, $targetQuery);

        $rebuilt = ($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? '');
        if (!empty($parts['port'])) {
            $rebuilt .= ':' . $parts['port'];
        }
        if (!empty($parts['path'])) {
            $rebuilt .= $parts['path'];
        }
        if (!empty($mergedQuery)) {
            $rebuilt .= '?' . http_build_query($mergedQuery);
        }
        if (!empty($parts['fragment'])) {
            $rebuilt .= '#' . $parts['fragment'];
        }

        return $rebuilt;
    }

    /**
     * Check whether a single IPv4 or IPv6 address is strictly public and routable
     */
    public static function isPublicRoutableIp(string $ip): bool
    {
        $ip = trim($ip, " \t\n\r\0\x0B[]");
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        // Reject private and reserved IP ranges (RFC 1918, RFC 5735, RFC 3927, RFC 4193, etc.)
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        // Explicit extra guards: loopback, link-local, CGNAT (100.64.0.0/10), IPv6 ULA/link-local/IPv4-mapped
        $blockedCidrs = [
            '127.0.0.0/8',
            '169.254.0.0/16',
            '100.64.0.0/10',
            '0.0.0.0/8',
            '::1/128',
            'fc00::/7',
            'fe80::/10',
            '::ffff:0:0/96',
        ];
        foreach ($blockedCidrs as $cidr) {
            if (self::ipInCidr($ip, $cidr)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Strict SSRF validation across IPv4 (A) and IPv6 (AAAA) returning a pinned IP for DNS-rebinding prevention
     *
     * @return array{host:string,port:int,ip:string,scheme:string}|null
     */
    public static function resolveSafeDestination(string $url): ?array
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $rawHost = (string)($parts['host'] ?? '');
        $host = trim($rawHost, '[]');
        if ($host === '') {
            return null;
        }

        $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            return null;
        }

        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            // Query both IPv4 (A) and IPv6 (AAAA) DNS records to prevent dual-stack IPv6 SSRF bypass
            $ipv4s = [];
            $ipv6s = [];
            if (function_exists('dns_get_record')) {
                $records = @dns_get_record($host, DNS_A | DNS_AAAA);
                if (is_array($records)) {
                    foreach ($records as $rec) {
                        if (!empty($rec['ip']) && is_string($rec['ip'])) {
                            $ipv4s[] = $rec['ip'];
                        }
                        if (!empty($rec['ipv6']) && is_string($rec['ipv6'])) {
                            $ipv6s[] = $rec['ipv6'];
                        }
                    }
                }
            }
            if (empty($ipv4s) && empty($ipv6s)) {
                $fallback = @gethostbynamel($host);
                if (is_array($fallback)) {
                    $ipv4s = $fallback;
                }
            }
            $ips = array_values(array_unique(array_merge($ipv4s, $ipv6s)));
        }

        if (empty($ips)) {
            return null;
        }

        // Every resolved IP (both A and AAAA) must be strictly public
        foreach ($ips as $ip) {
            if (!self::isPublicRoutableIp($ip)) {
                return null;
            }
        }

        // Pin the first validated IP (preferring IPv4 since $ipv4s was merged first)
        return [
            'host'   => $host,
            'port'   => $port,
            'ip'     => $ips[0],
            'scheme' => $scheme,
        ];
    }

    /**
     * Strict SSRF validation to block local and private network addresses (IPv4 & IPv6)
     */
    public static function isSafeDestinationUrl(string $url): bool
    {
        return self::resolveSafeDestination($url) !== null;
    }

    /**
     * CSRF Token Generator
     */
    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /**
     * Render CSRF Hidden Input Field
     */
    public static function csrfInput(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . self::e(self::csrfToken()) . '">';
    }

    /**
     * Verify CSRF Token
     */
    public static function verifyCsrf(?string $token): bool
    {
        if (empty($token) || empty($_SESSION['csrf_token'])) {
            return false;
        }
        return hash_equals($_SESSION['csrf_token'], $token);
    }

    /**
     * Sign Tracking Cookie
     */
    public static function signTrackingValue(string $value): string
    {
        $secret = get_app_secret();
        $signature = hash_hmac('sha256', $value, $secret);
        return base64_encode($value . '|' . $signature);
    }

    /**
     * Verify Signed Tracking Cookie
     */
    public static function verifyTrackingValue(?string $signed): ?string
    {
        if (empty($signed)) {
            return null;
        }

        $decoded = base64_decode($signed, true);
        if ($decoded === false || !str_contains($decoded, '|')) {
            return null;
        }

        [$value, $signature] = explode('|', $decoded, 2);
        $secret = get_app_secret();
        $expected = hash_hmac('sha256', $value, $secret);

        if (hash_equals($expected, $signature)) {
            return $value;
        }

        return null;
    }

    /**
     * Clean Referrer Domain parser
     */
    public static function extractDomain(?string $url): ?string
    {
        if (empty($url)) {
            return null;
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (empty($host)) {
            return null;
        }
        return strtolower(preg_replace('/^www\./i', '', $host));
    }

    /**
     * Encrypt sensitive string at rest (AES-256-GCM authenticated encryption)
     */
    public static function encryptSensitive(?string $plain): ?string
    {
        if ($plain === null || $plain === '') {
            return null;
        }

        $key = hash('sha256', get_app_secret(), true);
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);

        if ($ciphertext === false) {
            return null;
        }

        return 'enc:v1:' . base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Decrypt sensitive string at rest (AES-256-GCM)
     */
    public static function decryptSensitive(?string $cipher): ?string
    {
        if ($cipher === null || $cipher === '') {
            return null;
        }

        if (!str_starts_with($cipher, 'enc:v1:')) {
            // Backward-compatibility: if existing DB record contains unencrypted legacy plaintext, return as is
            return $cipher;
        }

        $payload = base64_decode(substr($cipher, 7), true);
        if ($payload === false || strlen($payload) < 28) {
            return null;
        }

        $iv = substr($payload, 0, 12);
        $tag = substr($payload, 12, 16);
        $ciphertext = substr($payload, 28);

        $key = hash('sha256', get_app_secret(), true);
        $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

        return $plain !== false ? $plain : null;
    }

    /**
     * Format a timestamp into a human-readable relative time string (dual-language localized)
     */
    public static function timeAgo(string|int $datetime): string
    {
        if (is_numeric($datetime)) {
            $timestamp = (int)$datetime;
        } else {
            $str = (string)$datetime;
            if (!str_contains($str, 'Z') && !str_contains($str, '+') && !str_contains($str, 'UTC')) {
                $str .= ' UTC';
            }
            $timestamp = strtotime($str);
        }

        if (!$timestamp) {
            return I18n::t('not_available');
        }

        $diff = time() - $timestamp;
        if ($diff < 0) {
            $diff = 0;
        }

        if ($diff < 45) {
            return I18n::t('time_just_now');
        }

        $minutes = (int)round($diff / 60);
        if ($minutes < 60) {
            return $minutes <= 1 
                ? I18n::t('time_minute_ago') 
                : I18n::t('time_minutes_ago', ['n' => $minutes]);
        }

        $hours = (int)round($diff / 3600);
        if ($hours < 24) {
            return $hours <= 1 
                ? I18n::t('time_hour_ago') 
                : I18n::t('time_hours_ago', ['n' => $hours]);
        }

        $days = (int)round($diff / 86400);
        if ($days < 30) {
            return $days <= 1 
                ? I18n::t('time_day_ago') 
                : I18n::t('time_days_ago', ['n' => $days]);
        }

        $months = (int)round($diff / 2592000);
        if ($months < 12) {
            return $months <= 1 
                ? I18n::t('time_month_ago') 
                : I18n::t('time_months_ago', ['n' => $months]);
        }

        $years = (int)round($diff / 31536000);
        return $years <= 1 
            ? I18n::t('time_year_ago') 
            : I18n::t('time_years_ago', ['n' => $years]);
    }

    /**
     * Format byte count into human-readable representation (e.g. 1.2 MB)
     */
    public static function formatBytes(int $bytes, int $precision = 1): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = min((int)floor(log($bytes, 1024)), count($units) - 1);
        return round($bytes / pow(1024, $power), $precision) . ' ' . $units[$power];
    }
}

