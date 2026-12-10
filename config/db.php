<?php
/**
 * config/db.php
 * Single source of truth for:
 * 1. PHP Session & Timezone (Asia/Manila)
 * 2. Physical NAS Storage Vault Path (Layer 2)
 * 3. MySQL `nas` Database Connection via PDO (Layer 1)
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Manila');

// ── Layer 2: Physical NAS Folder Vault Path ─────────────────────────
// Points to the physical NAS vault directory for PDF & EPUB files.
// Automatically tracks the Mini PC NAS (`jhcsc-elib.local`) across any router IP via a fast local IPv4 cache.
define('NAS_HOSTNAME', 'jhcsc-elib.local');
define('NAS_DEFAULT_IP', '192.168.254.112');

function resolvePhysicalNasHost(): string {
    $cacheFile = rtrim(sys_get_temp_dir(), '/\\') . '/jhcsc_nas_host_ip.cache';
    $cachedIp  = is_file($cacheFile) ? trim((string) @file_get_contents($cacheFile)) : '';
    if (!filter_var($cachedIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $cachedIp = NAS_DEFAULT_IP;
    }

    // Fast 350ms probe to cached IP first (< 15ms on LAN)
    $sock = @fsockopen($cachedIp, 445, $errno, $errstr, 0.35);
    if ($sock !== false) {
        fclose($sock);
        return $cachedIp;
    }

    // Cached IP unreachable (e.g., Mini PC moved to a new router) — resolve jhcsc-elib.local via IPv4 mDNS
    $resolvedIp = @gethostbyname(NAS_HOSTNAME);
    if (
        filter_var($resolvedIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) &&
        $resolvedIp !== $cachedIp
    ) {
        $sock2 = @fsockopen($resolvedIp, 445, $errno2, $errstr2, 0.35);
        if ($sock2 !== false) {
            fclose($sock2);
            @file_put_contents($cacheFile, $resolvedIp);
            return $resolvedIp;
        }
    }

    return $cachedIp;
}

$testModeFile = __DIR__ . '/../cache/.test_mode.json';
$testModeCfg  = is_file($testModeFile)
    ? (json_decode((string) @file_get_contents($testModeFile), true) ?: null)
    : null;
$isTestMode   = is_array($testModeCfg) && !empty($testModeCfg['enabled']);

$envNasPath = getenv('JHCSC_NAS_STORAGE_PATH');
if ($envNasPath !== false && trim($envNasPath) !== '') {
    define('NAS_STORAGE_PATH', trim($envNasPath));
} elseif ($isTestMode && !empty($testModeCfg['nas_override'])) {
    define('NAS_STORAGE_PATH', trim((string) $testModeCfg['nas_override']));
} elseif ($isTestMode && !empty($testModeCfg['nas_path'])) {
    define('NAS_STORAGE_PATH', trim((string) $testModeCfg['nas_path']));
} elseif ($isTestMode) {
    $subDir = trim((string) ($testModeCfg['nas_subdir'] ?? '_load_test'), '/\\');
    define('NAS_STORAGE_PATH', '//' . resolvePhysicalNasHost() . '/nas_storage' . ($subDir !== '' ? '/' . $subDir : ''));
} else {
    define('NAS_STORAGE_PATH', '//' . resolvePhysicalNasHost() . '/nas_storage');
}

// Optional SMB credentials used when NAS_STORAGE_PATH is a remote Windows share (`//<IP>/<share>/...`)
define('NAS_SMB_USER', 'nas');
define('NAS_SMB_PASS', '1234');

/**
 * Verify that the configured NAS storage vault is online and reachable.
 * - For remote UNC paths (`//<host>/<share>/...`), performs a fast 0.35s TCP port 445 probe
 *   so an offline NAS fails immediately instead of triggering Windows' 42-second SMB timeout.
 * - For local/mounted paths, checks directory existence directly (< 0.1ms).
 */
function checkNasStorageOnline(): bool {
    if (!defined('NAS_STORAGE_PATH')) {
        return false;
    }

    $normalized = rtrim(str_replace('\\', '/', trim((string) NAS_STORAGE_PATH)), '/');
    if ($normalized === '') {
        return false;
    }

    // Remote UNC share (`//<host>/<share>/...`)
    if (strpos($normalized, '//') === 0) {
        $parts = explode('/', ltrim($normalized, '/'));
        $host  = $parts[0] ?? '';
        $share = $parts[1] ?? '';

        if ($host === '' || $share === '') {
            return false;
        }

        // Fast non-blocking socket probe to SMB port 445 (350ms timeout)
        $sock = @fsockopen($host, 445, $errno, $errstr, 0.35);
        if ($sock === false) {
            return false;
        }
        fclose($sock);

        if (is_dir($normalized)) {
            return true;
        }

        // Host SMB port is alive; authenticate Apache's SMB session if needed
        if (defined('NAS_SMB_USER') && NAS_SMB_USER !== '') {
            $uncShare = '\\\\' . $host . '\\' . $share;
            $cmd = sprintf(
                'net use "%s" "%s" "/user:%s" /persistent:yes 2>&1',
                $uncShare,
                defined('NAS_SMB_PASS') ? NAS_SMB_PASS : '',
                NAS_SMB_USER
            );
            @shell_exec($cmd);
            clearstatcache();
        }

        return is_dir($normalized);
    }

    // Local or mounted drive directory
    return is_dir($normalized);
}

// Enforce full-system availability: if the NAS vault is disconnected, take the web app offline cleanly
if (PHP_SAPI !== 'cli' && !checkNasStorageOnline()) {
    require __DIR__ . '/../includes/storage_unavailable.php';
}

// ── Layer 1: MySQL `nas` Database Credentials ───────────────────────
$envDbHost = getenv('JHCSC_DB_HOST');
$envDbName = getenv('JHCSC_DB_NAME');
$envDbUser = getenv('JHCSC_DB_USER');
$envDbPass = getenv('JHCSC_DB_PASS');

define('DB_HOST', ($envDbHost !== false && $envDbHost !== '') ? $envDbHost : '127.0.0.1');
define(
    'DB_NAME',
    ($envDbName !== false && $envDbName !== '')
        ? $envDbName
        : ($isTestMode && !empty($testModeCfg['db_name']) ? trim((string) $testModeCfg['db_name']) : 'nas')
);
define('DB_USER', ($envDbUser !== false && $envDbUser !== '') ? $envDbUser : 'root');
define('DB_PASS', ($envDbPass !== false) ? $envDbPass : '');

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    http_response_code(500);
    die('Database connection failed: ' . htmlspecialchars($e->getMessage()));
}

/**
 * Queue a bottom-right toast notification for the next page load (Post-Redirect-Get).
 */
function setFlashToast(string $type, string $message): void {
    if (!isset($_SESSION['flash_toasts']) || !is_array($_SESSION['flash_toasts'])) {
        $_SESSION['flash_toasts'] = [];
    }
    $_SESSION['flash_toasts'][] = [
        'type'    => $type,
        'message' => $message,
    ];
}

/**
 * Retrieve and clear queued flash toasts.
 */
function consumeFlashToasts(): array {
    $toasts = $_SESSION['flash_toasts'] ?? [];
    unset($_SESSION['flash_toasts']);
    return is_array($toasts) ? $toasts : [];
}
