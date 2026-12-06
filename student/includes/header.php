<?php
/**
 * student/includes/header.php — Shared Topbar Navigation for Digital Library Users
 * Expects $activeNav ('browse', 'loans', 'favorites') and $pageTitle.
 */
$activeNav   = $activeNav ?? 'browse';
$pageTitle   = $pageTitle ?? 'Digital Library — JHCSC E-Books';
$flashToasts = function_exists('consumeFlashToasts') ? consumeFlashToasts() : [];

if (!empty($_SESSION['student_id']) && isset($pdo) && $pdo instanceof PDO) {
    try {
        $acctStmt = $pdo->prepare('
            SELECT school_id, first_name, middle_name, last_name, gender, campus, course, year_level
            FROM students
            WHERE student_id = ?
            LIMIT 1
        ');
        $acctStmt->execute([(int) $_SESSION['student_id']]);
        if ($acctRow = $acctStmt->fetch()) {
            $midVal = trim((string) ($acctRow['middle_name'] ?? ''));
            $_SESSION['school_id']   = $acctRow['school_id'];
            $_SESSION['first_name']  = $acctRow['first_name'];
            $_SESSION['middle_name'] = $midVal;
            $_SESSION['last_name']   = $acctRow['last_name'];
            $_SESSION['full_name']   = trim($acctRow['first_name'] . ($midVal !== '' ? ' ' . $midVal : '') . ' ' . $acctRow['last_name']);
            $_SESSION['gender']      = $acctRow['gender'] ?? '';
            $_SESSION['campus']      = $acctRow['campus'] ?? '';
            $_SESSION['course']      = $acctRow['course'] ?? '';
            $_SESSION['year_level']  = (int) ($acctRow['year_level'] ?? 1);
        }
    } catch (Throwable $e) {
        // Fallback silently to existing session values
    }
}

$acctFirst    = trim((string) ($_SESSION['first_name'] ?? ''));
$acctLast     = trim((string) ($_SESSION['last_name'] ?? ''));
$acctFullName = trim((string) ($_SESSION['full_name'] ?? 'User'));
$acctInitials = mb_strtoupper(
    mb_substr($acctFirst !== '' ? $acctFirst : $acctFullName, 0, 1, 'UTF-8') .
    ($acctLast !== '' ? mb_substr($acctLast, 0, 1, 'UTF-8') : ''),
    'UTF-8'
);
$acctSchoolId = trim((string) ($_SESSION['school_id'] ?? ''));
$acctGender   = trim((string) ($_SESSION['gender'] ?? ''));
$acctCampus   = trim((string) ($_SESSION['campus'] ?? ''));
$acctCourse   = trim((string) ($_SESSION['course'] ?? ''));
$acctYearNum  = (int) ($_SESSION['year_level'] ?? 0);
$yearOrdinals = [1 => '1st Year', 2 => '2nd Year', 3 => '3rd Year', 4 => '4th Year'];
$acctYearText = $yearOrdinals[$acctYearNum] ?? ($acctYearNum > 0 ? ('Year ' . $acctYearNum) : '');

$acctCourseName = '';
if ($acctCourse !== '') {
    require_once __DIR__ . '/../../includes/campus_courses.php';
    $campusCourseMap = getJhcscCampusCoursesMap();
    $rawCourseLabel  = $campusCourseMap[$acctCampus][$acctCourse] ?? (getAllJhcscCourses()[$acctCourse] ?? '');
    if ($rawCourseLabel !== '') {
        $acctCourseName = trim((string) preg_replace('/^[A-Za-z0-9]+\s+\x{2014}\s+/u', '', $rawCourseLabel));
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <link rel="icon" type="image/png" sizes="32x32" href="../assets/icons/favicon-32.png">
    <link rel="stylesheet" href="../assets/css/style.css?v=52">
    <link rel="stylesheet" href="../assets/css/toast.css?v=2">
    <script>
        window.__FLASH_TOASTS = <?= json_encode($flashToasts) ?>;
    </script>
    <script src="../assets/js/toast.js?v=1" defer></script>
    <script src="../assets/js/live-search.js?v=7" defer></script>
    <script src="../assets/js/live-cover-renderer.js?v=1" defer></script>
</head>
<body>
    <header class="topbar">
        <div class="topbar-left">
            <a href="browse.php" class="topbar-brand">
                <img src="../assets/images/logo.png" alt="JHCSC Logo">
                <div>
                    <div class="topbar-brand-title">JHCSC E-BOOKS</div>
                    <div class="topbar-brand-sub">Digital Library</div>
                </div>
            </a>

            <nav class="topbar-nav">
                <a href="browse.php" class="topbar-link <?= $activeNav === 'browse' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="3" y="3" width="7" height="7"></rect>
                        <rect x="14" y="3" width="7" height="7"></rect>
                        <rect x="14" y="14" width="7" height="7"></rect>
                        <rect x="3" y="14" width="7" height="7"></rect>
                    </svg>
                    <span>Catalog</span>
                </a>
                <a href="loans.php" class="topbar-link <?= $activeNav === 'loans' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
                        <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
                    </svg>
                    <span>My Borrowed Books</span>
                </a>
                <a href="favorites.php" class="topbar-link <?= $activeNav === 'favorites' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" width="15" height="15" fill="currentColor" stroke="none">
                        <path d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"></path>
                    </svg>
                    <span>Favorites</span>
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
                        <div class="user-dropdown-avatar" aria-hidden="true"><?= htmlspecialchars($acctInitials !== '' ? $acctInitials : 'U') ?></div>
                        <div class="user-dropdown-meta">
                            <div class="user-dropdown-name"><?= htmlspecialchars($acctFullName) ?></div>
                            <?php if ($acctSchoolId !== ''): ?>
                                <div class="user-dropdown-sub">Student ID &middot; <?= htmlspecialchars($acctSchoolId) ?></div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="user-account-details">
                        <?php if ($acctGender !== ''): ?>
                            <div class="user-account-row">
                                <span class="user-account-label">Gender</span>
                                <span class="user-account-value">
                                    <span class="user-gender-pill"><?= htmlspecialchars($acctGender) ?></span>
                                </span>
                            </div>
                        <?php endif; ?>
                        <?php if ($acctCampus !== ''): ?>
                            <div class="user-account-row">
                                <span class="user-account-label">Campus</span>
                                <span class="user-account-value"><?= htmlspecialchars($acctCampus) ?></span>
                            </div>
                        <?php endif; ?>
                        <?php if ($acctCourse !== ''): ?>
                            <div class="user-account-row">
                                <span class="user-account-label">Program</span>
                                <span class="user-account-value user-account-program">
                                    <span class="user-course-code"><?= htmlspecialchars($acctCourse) ?></span>
                                    <?php if ($acctCourseName !== ''): ?>
                                        <span class="user-course-desc"><?= htmlspecialchars($acctCourseName) ?></span>
                                    <?php endif; ?>
                                </span>
                            </div>
                        <?php endif; ?>
                        <?php if ($acctYearText !== ''): ?>
                            <div class="user-account-row">
                                <span class="user-account-label">Year Level</span>
                                <span class="user-account-value"><?= htmlspecialchars($acctYearText) ?></span>
                            </div>
                        <?php endif; ?>
                    </div>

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
