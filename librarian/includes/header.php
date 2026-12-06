<?php
/**
 * librarian/includes/header.php — Shared Topbar Navigation for Librarian Pages
 * Expects $activeNav ('dashboard', 'subjects', 'ebooks', 'loans', 'users') and $pageTitle.
 */
$activeNav   = $activeNav ?? 'dashboard';
$pageTitle   = $pageTitle ?? 'Librarian Administration — JHCSC E-Books';
$flashToasts = function_exists('consumeFlashToasts') ? consumeFlashToasts() : [];

if (!empty($_SESSION['librarian_id']) && isset($pdo) && $pdo instanceof PDO) {
    try {
        $libAcctStmt = $pdo->prepare('SELECT first_name, middle_name, last_name, school_id, status FROM librarians WHERE librarian_id = ? LIMIT 1');
        $libAcctStmt->execute([(int) $_SESSION['librarian_id']]);
        $libAcctRow = $libAcctStmt->fetch();
        if (!$libAcctRow || ($libAcctRow['status'] ?? '') !== 'active') {
            $_SESSION = [];
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_destroy();
            }
            header('Location: ../index.php');
            exit;
        }
        $libMid = trim((string) ($libAcctRow['middle_name'] ?? ''));
        $_SESSION['first_name']  = $libAcctRow['first_name'];
        $_SESSION['middle_name'] = $libMid;
        $_SESSION['last_name']   = $libAcctRow['last_name'];
        $_SESSION['full_name']   = trim($libAcctRow['first_name'] . ($libMid !== '' ? ' ' . $libMid : '') . ' ' . $libAcctRow['last_name']);
        $_SESSION['school_id']   = $libAcctRow['school_id'];
    } catch (Throwable $e) {
        // Fallback silently to existing session values
    }
}

$libFirst    = trim((string) ($_SESSION['first_name'] ?? ''));
$libLast     = trim((string) ($_SESSION['last_name'] ?? ''));
$libFullName = trim((string) ($_SESSION['full_name'] ?? 'Librarian'));
$libInitials = mb_strtoupper(
    mb_substr($libFirst !== '' ? $libFirst : $libFullName, 0, 1, 'UTF-8') .
    ($libLast !== '' ? mb_substr($libLast, 0, 1, 'UTF-8') : ''),
    'UTF-8'
);
$libSchoolId = trim((string) ($_SESSION['school_id'] ?? ''));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <link rel="icon" type="image/png" sizes="32x32" href="../assets/icons/favicon-32.png">
    <link rel="stylesheet" href="../assets/css/style.css?v=58">
    <link rel="stylesheet" href="../assets/css/toast.css?v=4">
    <script>
        window.__FLASH_TOASTS = <?= json_encode($flashToasts) ?>;
    </script>
    <script src="../assets/js/toast.js?v=2" defer></script>
    <script src="../assets/js/live-search.js?v=7" defer></script>
    <script src="../assets/js/live-cover-renderer.js?v=1" defer></script>
</head>
<body>
    <header class="topbar">
        <div class="topbar-left">
            <a href="dashboard.php" class="topbar-brand">
                <img src="../assets/images/logo.png" alt="JHCSC Logo">
                <div>
                    <div class="topbar-brand-title">JHCSC E-BOOKS</div>
                    <div class="topbar-brand-sub">Librarian Administration</div>
                </div>
            </a>

            <nav class="topbar-nav">
                <a href="dashboard.php" class="topbar-link <?= $activeNav === 'dashboard' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="3" y="3" width="7" height="9"></rect>
                        <rect x="14" y="3" width="7" height="5"></rect>
                        <rect x="14" y="12" width="7" height="9"></rect>
                        <rect x="3" y="16" width="7" height="5"></rect>
                    </svg>
                    <span>Overview</span>
                </a>
                <a href="subjects.php" class="topbar-link <?= $activeNav === 'subjects' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"></path>
                        <line x1="7" y1="7" x2="7.01" y2="7"></line>
                    </svg>
                    <span>Subjects</span>
                </a>
                <a href="ebooks.php" class="topbar-link <?= $activeNav === 'ebooks' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
                        <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
                    </svg>
                    <span>E-Books</span>
                </a>
                <a href="loans.php" class="topbar-link <?= $activeNav === 'loans' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="18" y1="20" x2="18" y2="10"></line>
                        <line x1="12" y1="20" x2="12" y2="4"></line>
                        <line x1="6" y1="20" x2="6" y2="14"></line>
                    </svg>
                    <span>Loans &amp; Analytics</span>
                </a>
                <a href="users.php" class="topbar-link <?= $activeNav === 'users' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                        <circle cx="9" cy="7" r="4"></circle>
                        <path d="M23 21v-2a4 4 0 0 0-3-3.87"></path>
                        <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                    </svg>
                    <span>Accounts</span>
                </a>
            </nav>
        </div>

        <div class="topbar-right">
            <div class="user-menu-dropdown">
                <button type="button" class="user-avatar-btn" aria-expanded="false" aria-haspopup="true" aria-label="Account details">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                        <circle cx="12" cy="7" r="4"></circle>
                    </svg>
                </button>

                <div class="user-dropdown-panel">
                    <div class="user-dropdown-header">
                        <div class="user-dropdown-avatar" aria-hidden="true"><?= htmlspecialchars($libInitials !== '' ? $libInitials : 'L') ?></div>
                        <div class="user-dropdown-meta">
                            <div class="user-dropdown-name"><?= htmlspecialchars($libFullName) ?></div>
                            <div class="user-dropdown-badge-wrap">
                                <span class="role-badge">Librarian</span>
                            </div>
                        </div>
                    </div>
                    <?php if ($libSchoolId !== ''): ?>
                        <div class="user-account-details">
                            <div class="user-account-row">
                                <span class="user-account-label">School ID</span>
                                <span class="user-account-value"><?= htmlspecialchars($libSchoolId) ?></span>
                            </div>
                        </div>
                    <?php endif; ?>
                    <div class="user-dropdown-footer">
                        <a href="../logout.php" class="user-dropdown-signout">
                            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
                                <polyline points="16 17 21 12 16 7"></polyline>
                                <line x1="21" y1="12" x2="9" y2="12"></line>
                            </svg>
                            Sign Out
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </header>
