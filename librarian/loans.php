<?php
/**
 * librarian/loans.php — Digital Loans & Library Analytics
 * Features:
 * - Top 4 Non-Overlapping Circulation & Engagement KPIs (Total Borrows, Expired Loans, Unique Borrowers, Saved Favorites)
 * - Attendance-Style 8-Card Diagram Gallery (#galleryView) + Clickable Drill-Down Detail View (#detailView)
 * - Cascading Campus -> Program filters (Program disabled until Campus is selected)
 * - 2-Year Master's Curriculum handling for #6 (Programs) and #7 (Year Levels)
 * - Specific Date + General Range support for #2 (Peak Borrowing Hours)
 * - Unified Bottom Leaderboard Panel (A: Top Borrowed E-Books, B: Most Favorited E-Books, C: Top Student Borrowers)
 * - Operational Loans Log Tab
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/loan_helper.php';
require_once __DIR__ . '/../includes/campus_courses.php';
require_once __DIR__ . '/../includes/nas_helper.php';

if (empty($_SESSION['role']) || $_SESSION['role'] !== 'librarian') {
    header('Location: ../index.php');
    exit;
}

expireOverdueLoans($pdo);

$campuses          = getJhcscCampuses();
$campusCoursesMap  = getJhcscCampusCoursesMap();
$allCoursesMap     = getAllJhcscCourses();
$courses           = array_keys($allCoursesMap);
$mastersCodes      = getMastersCourseCodes();

// 1. Handle POST action (`expire_loan`)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'expire_loan') {
    $loanId = (int) ($_POST['loan_id'] ?? 0);
    if ($loanId > 0) {
        $upd = $pdo->prepare("UPDATE ebook_loans SET status = 'expired', expires_at = NOW() WHERE loan_id = ?");
        $upd->execute([$loanId]);
        setFlashToast('success', 'Digital loan #' . $loanId . ' has been marked as expired.');
    }
    $returnUrl = !empty($_POST['return_url']) ? $_POST['return_url'] : 'loans.php?tab=log';
    header('Location: ' . $returnUrl);
    exit;
}

$validRanges = ['7d', '30d', 'year', 'all'];
$rangeLabels = [
    '7d'   => 'Last 7 Days',
    '30d'  => 'Last 30 Days',
    'year' => 'This Year (' . date('Y') . ')',
    'all'  => 'All Time',
];

function buildDateWhere(string $column, string $range): string {
    switch ($range) {
        case '7d':
            return "$column >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)";
        case '30d':
            return "$column >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)";
        case 'year':
            return "$column >= MAKEDATE(YEAR(CURDATE()), 1)";
        case 'all':
        default:
            return '1 = 1';
    }
}

/**
 * Computes the complete analytics payload (KPIs, 8 Diagrams, and 3 Leaderboards)
 * for both initial page load and AJAX detail/filter refreshes (`loans.php?ajax=analytics`).
 */
function computeAnalyticsPayload(PDO $pdo, array $rawFilters): array {
    $campuses         = getJhcscCampuses();
    $campusCoursesMap = getJhcscCampusCoursesMap();
    $allCoursesMap    = getAllJhcscCourses();
    $mastersCodes     = getMastersCourseCodes();

    $validRanges = ['7d', '30d', 'year', 'all'];
    $rawRange    = (string) ($rawFilters['range'] ?? '30d');
    $range       = in_array($rawRange, $validRanges, true) ? $rawRange : '30d';

    $section = trim((string) ($rawFilters['section'] ?? ''));
    $diagram = trim((string) ($rawFilters['diagram'] ?? ''));
    $validDiagrams = [
        'usage_trend',
        'peak_hours',
        'campus_distribution',
        'gender_distribution',
        'borrowed_subjects',
        'student_programs',
        'student_years',
        'favorited_subjects',
    ];
    if ($diagram !== '' && !in_array($diagram, $validDiagrams, true)) {
        $diagram = '';
    }
    $wantAll          = ($section === '' && $diagram === '');
    $wantKpis         = $wantAll || ($section === 'kpis');
    $wantLeaderboards = $wantAll || ($section === 'leaderboards');
    $wantDiagram      = static function (string $key) use ($wantAll, $diagram): bool {
        return $wantAll || ($diagram === $key);
    };

    $campus = trim((string) ($rawFilters['campus'] ?? ''));
    if ($campus !== '' && !in_array($campus, $campuses, true)) {
        $campus = '';
    }

    // Program filter is only active when a valid Campus is selected
    $program = trim((string) ($rawFilters['program'] ?? ''));
    if ($campus === '' || !isset($campusCoursesMap[$campus][$program])) {
        $program = '';
    }

    // Year level filter (for #6 Borrower Academic Programs)
    $yearLevel = trim((string) ($rawFilters['year_level'] ?? ''));
    if (!in_array($yearLevel, ['1', '2', '3', '4'], true)) {
        $yearLevel = '';
    }

    // Specific date filter (for #2 Peak Borrowing Hours when Specific Date mode is chosen)
    $specificDate = trim((string) ($rawFilters['specific_date'] ?? ''));
    if ($specificDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $specificDate)) {
        $specificDate = '';
    }

    $loanDateWhere = buildDateWhere('el.borrowed_at', $range);
    $favDateWhere  = buildDateWhere('sf.created_at', $range);

    $demoWhere  = '';
    $demoParams = [];
    if ($campus !== '') {
        $demoWhere   .= ' AND s.campus = ?';
        $demoParams[] = $campus;
    }
    if ($program !== '') {
        $demoWhere   .= ' AND s.course = ?';
        $demoParams[] = $program;
    }

    $loanScopeWhere = $loanDateWhere . $demoWhere;
    $favScopeWhere  = $favDateWhere . $demoWhere;

    // ── A. TOP 4 HEADLINE KPI CARDS (Fast SQL Aggregation + Pure NAS format lookup) ──
    $needBookMeta = $wantKpis || $wantLeaderboards || $wantDiagram('borrowed_subjects') || $wantDiagram('favorited_subjects');
    $subjectsMap  = ($wantDiagram('borrowed_subjects') || $wantDiagram('favorited_subjects'))
        ? getEstablishedSubjectsMap()
        : [];
    $nasEntriesByCode = [];
    if ($wantKpis) {
        foreach (listNasEbookEntries('all') as $ne) {
            $nasEntriesByCode[strtoupper($ne['book_code'])] = $ne;
        }
    }
    $bookMetaCache = [];
    $getBookMeta   = static function (string $code) use (&$bookMetaCache): ?array {
        $norm = strtoupper(trim($code));
        if ($norm === '') {
            return null;
        }
        if (!array_key_exists($norm, $bookMetaCache)) {
            $bookMetaCache[$norm] = getCachedNasBookByCode($norm);
        }
        return $bookMetaCache[$norm];
    };

    $kpis = [
        'totalBorrows'    => 0,
        'pdfBorrows'      => 0,
        'epubBorrows'     => 0,
        'expiredLoans'    => 0,
        'uniqueBorrowers' => 0,
        'savedFavorites'  => 0,
    ];

    if ($wantKpis) {
        if ($demoWhere === '') {
            $stmtKpi = $pdo->prepare("
                SELECT COUNT(el.loan_id) AS total_borrows,
                       SUM(CASE WHEN el.status = 'expired' THEN 1 ELSE 0 END) AS expired_loans,
                       COUNT(DISTINCT el.student_id) AS unique_borrowers
                FROM ebook_loans el
                WHERE $loanDateWhere
            ");
            $stmtKpi->execute();
        } else {
            $stmtKpi = $pdo->prepare("
                SELECT COUNT(el.loan_id) AS total_borrows,
                       SUM(CASE WHEN el.status = 'expired' THEN 1 ELSE 0 END) AS expired_loans,
                       COUNT(DISTINCT el.student_id) AS unique_borrowers
                FROM ebook_loans el
                INNER JOIN students s ON s.student_id = el.student_id
                WHERE $loanScopeWhere
            ");
            $stmtKpi->execute($demoParams);
        }
        $kpiRow = $stmtKpi->fetch() ?: [];

        $totalLoansCount     = (int) ($kpiRow['total_borrows'] ?? 0);
        $expiredLoansCount   = (int) ($kpiRow['expired_loans'] ?? 0);
        $uniqueBorrowersCnt  = (int) ($kpiRow['unique_borrowers'] ?? 0);
        $epubLoansCount      = 0;
        $pdfLoansCount       = 0;

        if ($totalLoansCount > 0) {
            if ($demoWhere === '') {
                $stmtFmt = $pdo->prepare("
                    SELECT el.book_code, COUNT(el.loan_id) AS cnt
                    FROM ebook_loans el
                    WHERE $loanDateWhere
                    GROUP BY el.book_code
                ");
                $stmtFmt->execute();
            } else {
                $stmtFmt = $pdo->prepare("
                    SELECT el.book_code, COUNT(el.loan_id) AS cnt
                    FROM ebook_loans el
                    INNER JOIN students s ON s.student_id = el.student_id
                    WHERE $loanScopeWhere
                    GROUP BY el.book_code
                ");
                $stmtFmt->execute($demoParams);
            }
            foreach ($stmtFmt->fetchAll() as $fmtRow) {
                $c = (int) ($fmtRow['cnt'] ?? 0);
                $bEntry = $nasEntriesByCode[strtoupper((string) ($fmtRow['book_code'] ?? ''))] ?? null;
                if ($bEntry && ($bEntry['ext'] ?? '') === 'epub') {
                    $epubLoansCount += $c;
                } else {
                    $pdfLoansCount += $c;
                }
            }
        }

        if ($demoWhere === '') {
            $stmtFavKpi = $pdo->prepare("
                SELECT COUNT(sf.favorite_id)
                FROM student_favorites sf
                WHERE $favDateWhere
            ");
            $stmtFavKpi->execute();
        } else {
            $stmtFavKpi = $pdo->prepare("
                SELECT COUNT(sf.favorite_id)
                FROM student_favorites sf
                INNER JOIN students s ON s.student_id = sf.student_id
                WHERE $favScopeWhere
            ");
            $stmtFavKpi->execute($demoParams);
        }
        $savedFavoritesCount = (int) $stmtFavKpi->fetchColumn();

        $kpis = [
            'totalBorrows'    => $totalLoansCount,
            'pdfBorrows'      => $pdfLoansCount,
            'epubBorrows'     => $epubLoansCount,
            'expiredLoans'    => $expiredLoansCount,
            'uniqueBorrowers' => $uniqueBorrowersCnt,
            'savedFavorites'  => $savedFavoritesCount,
        ];
    }

    // ── DIAGRAM #1: BORROWING USAGE TREND ────────────────────────────────────
    $trendLabels = [];
    $trendData   = [];
    $trendUnique = [];

    if ($wantDiagram('usage_trend')) {
    if ($range === '7d' || $range === '30d') {
        $daysCount = ($range === '7d') ? 7 : 30;
        $dayMap    = [];
        for ($i = $daysCount - 1; $i >= 0; $i--) {
            $dtKey          = date('Y-m-d', strtotime("-$i days"));
            $dayMap[$dtKey] = ['cnt' => 0, 'uniq' => 0];
        }

        $stmtTrend = $pdo->prepare("
            SELECT DATE(el.borrowed_at) AS dt,
                   COUNT(el.loan_id) AS cnt,
                   COUNT(DISTINCT el.student_id) AS uniq
            FROM ebook_loans el
            INNER JOIN students s ON s.student_id = el.student_id
            WHERE $loanScopeWhere
            GROUP BY DATE(el.borrowed_at)
        ");
        $stmtTrend->execute($demoParams);
        foreach ($stmtTrend->fetchAll() as $r) {
            if (isset($dayMap[$r['dt']])) {
                $dayMap[$r['dt']] = [
                    'cnt'  => (int) $r['cnt'],
                    'uniq' => (int) $r['uniq'],
                ];
            }
        }

        foreach ($dayMap as $dt => $vals) {
            $trendLabels[] = date('M j', strtotime($dt));
            $trendData[]   = $vals['cnt'];
            $trendUnique[] = $vals['uniq'];
        }
    } else {
        $monthMap = [];
        if ($range === 'year') {
            for ($m = 1; $m <= 12; $m++) {
                $ym            = date('Y') . '-' . sprintf('%02d', $m);
                $monthMap[$ym] = ['cnt' => 0, 'uniq' => 0];
            }
        } else {
            $stmtMin = $pdo->prepare("
                SELECT DATE_FORMAT(MIN(el.borrowed_at), '%Y-%m')
                FROM ebook_loans el
                INNER JOIN students s ON s.student_id = el.student_id
                WHERE $loanScopeWhere
            ");
            $stmtMin->execute($demoParams);
            $earliestYm = $stmtMin->fetchColumn();
            $sixMoAgoYm = date('Y-m', strtotime('-5 months'));

            if ($earliestYm && $earliestYm < $sixMoAgoYm) {
                $twelveMoAgo = date('Y-m', strtotime('-11 months'));
                $startYm     = max($earliestYm, $twelveMoAgo);
            } else {
                $startYm = $sixMoAgoYm;
            }

            $cursor = new DateTime($startYm . '-01');
            $endDt  = new DateTime(date('Y-m') . '-01');
            while ($cursor <= $endDt) {
                $ym            = $cursor->format('Y-m');
                $monthMap[$ym] = ['cnt' => 0, 'uniq' => 0];
                $cursor->modify('+1 month');
            }
        }

        $stmtTrend = $pdo->prepare("
            SELECT DATE_FORMAT(el.borrowed_at, '%Y-%m') AS ym,
                   COUNT(el.loan_id) AS cnt,
                   COUNT(DISTINCT el.student_id) AS uniq
            FROM ebook_loans el
            INNER JOIN students s ON s.student_id = el.student_id
            WHERE $loanScopeWhere
            GROUP BY DATE_FORMAT(el.borrowed_at, '%Y-%m')
        ");
        $stmtTrend->execute($demoParams);
        foreach ($stmtTrend->fetchAll() as $r) {
            if (isset($monthMap[$r['ym']])) {
                $monthMap[$r['ym']] = [
                    'cnt'  => (int) $r['cnt'],
                    'uniq' => (int) $r['uniq'],
                ];
            }
        }

        foreach ($monthMap as $ym => $vals) {
            $trendLabels[] = ($range === 'year')
                ? date('M', strtotime($ym . '-01'))
                : date('M Y', strtotime($ym . '-01'));
            $trendData[]   = $vals['cnt'];
            $trendUnique[] = $vals['uniq'];
        }
    }
    }

    // ── DIAGRAM #2: PEAK BORROWING HOURS (General Range OR Specific Date) ────
    $hourLabels = [];
    $hourData   = [];
    $hourUnique = [];

    if ($wantDiagram('peak_hours')) {
    $hourBuckets = [];
    for ($h = 6; $h <= 21; $h++) {
        $hourBuckets[$h] = ['cnt' => 0, 'uniq' => 0];
    }

    if ($specificDate !== '') {
        $peakWhere  = "DATE(el.borrowed_at) = ?" . $demoWhere;
        $peakParams = array_merge([$specificDate], $demoParams);
    } else {
        $peakWhere  = $loanScopeWhere;
        $peakParams = $demoParams;
    }

    $stmtPeak = $pdo->prepare("
        SELECT HOUR(el.borrowed_at) AS hr,
               COUNT(el.loan_id) AS cnt,
               COUNT(DISTINCT el.student_id) AS uniq
        FROM ebook_loans el
        INNER JOIN students s ON s.student_id = el.student_id
        WHERE $peakWhere
        GROUP BY HOUR(el.borrowed_at)
    ");
    $stmtPeak->execute($peakParams);
    foreach ($stmtPeak->fetchAll() as $r) {
        $hr = (int) $r['hr'];
        if (!isset($hourBuckets[$hr])) {
            $hourBuckets[$hr] = ['cnt' => 0, 'uniq' => 0];
        }
        $hourBuckets[$hr]['cnt']  += (int) $r['cnt'];
        $hourBuckets[$hr]['uniq'] += (int) $r['uniq'];
    }
    ksort($hourBuckets);

    foreach ($hourBuckets as $h => $vals) {
        $hourLabels[] = date('g A', mktime($h, 0, 0));
        $hourData[]   = $vals['cnt'];
        $hourUnique[] = $vals['uniq'];
    }
    }

    // ── DIAGRAM #3: CAMPUS BORROWING DISTRIBUTION (All 4 Campuses) ───────────
    $campusLabels      = [];
    $campusShortLabels = [];
    $campusData        = [];
    $campusUnique      = [];

    if ($wantDiagram('campus_distribution')) {
    $campusMap = [];
    foreach ($campuses as $cName) {
        $campusMap[$cName] = ['cnt' => 0, 'uniq' => 0];
    }

    $stmtCamp = $pdo->query("
        SELECT s.campus,
               COUNT(el.loan_id) AS cnt,
               COUNT(DISTINCT el.student_id) AS uniq
        FROM ebook_loans el
        INNER JOIN students s ON s.student_id = el.student_id
        WHERE $loanDateWhere
        GROUP BY s.campus
    ");
    foreach ($stmtCamp->fetchAll() as $r) {
        if (isset($campusMap[$r['campus']])) {
            $campusMap[$r['campus']] = [
                'cnt'  => (int) $r['cnt'],
                'uniq' => (int) $r['uniq'],
            ];
        }
    }

    foreach ($campusMap as $cName => $vals) {
        $campusLabels[]      = $cName;
        $campusShortLabels[] = ($cName === 'Canuto MS Enerio Campus') ? 'CMSE Campus' : $cName;
        $campusData[]        = $vals['cnt'];
        $campusUnique[]      = $vals['uniq'];
    }
    }

    // ── DIAGRAM #4: SEX DISTRIBUTION (GAD) ───────────────────────────────────
    $genderLabels = ['Male', 'Female'];
    $genderData   = [0, 0];
    $genderUnique = [0, 0];

    if ($wantDiagram('gender_distribution')) {
    $genderMap = [
        'Male'   => ['cnt' => 0, 'uniq' => 0],
        'Female' => ['cnt' => 0, 'uniq' => 0],
    ];
    $stmtGad = $pdo->prepare("
        SELECT s.gender,
               COUNT(el.loan_id) AS cnt,
               COUNT(DISTINCT el.student_id) AS uniq
        FROM ebook_loans el
        INNER JOIN students s ON s.student_id = el.student_id
        WHERE $loanScopeWhere
        GROUP BY s.gender
    ");
    $stmtGad->execute($demoParams);
    foreach ($stmtGad->fetchAll() as $r) {
        if (isset($genderMap[$r['gender']])) {
            $genderMap[$r['gender']] = [
                'cnt'  => (int) $r['cnt'],
                'uniq' => (int) $r['uniq'],
            ];
        }
    }

    $genderLabels = ['Male', 'Female'];
    $genderData   = [$genderMap['Male']['cnt'], $genderMap['Female']['cnt']];
    $genderUnique = [$genderMap['Male']['uniq'], $genderMap['Female']['uniq']];
    }

    // ── DIAGRAM #5: MOST BORROWED SUBJECTS (Resolved via single-source metadata cache) ───
    $allSubjects = ($wantDiagram('borrowed_subjects') || $wantDiagram('favorited_subjects'))
        ? getDistinctBookSubjects($pdo, true)
        : [];

    $borrowedSubjectLabels    = [];
    $borrowedSubjectData      = [];
    $borrowedSubjectTableRows = [];

    if ($wantDiagram('borrowed_subjects')) {
    $subjectLoanMap = [];
    foreach ($allSubjects as $subjName) {
        $subjKey = mb_strtolower(trim((string) $subjName), 'UTF-8');
        $subjectLoanMap[$subjKey] = [
            'name' => $subjName,
            'cnt'  => 0,
            'uniq' => 0,
            '_set' => [],
        ];
    }

    $stmtSubjectBorrows = $pdo->prepare("
        SELECT el.book_code, el.student_id
        FROM ebook_loans el
        INNER JOIN students s ON s.student_id = el.student_id
        WHERE $loanScopeWhere
    ");
    $stmtSubjectBorrows->execute($demoParams);
    foreach ($stmtSubjectBorrows->fetchAll() as $r) {
        $cachedBook = $getBookMeta((string) $r['book_code']);
        if ($cachedBook !== null && trim((string) ($cachedBook['subject'] ?? '')) !== '') {
            $subjName = trim((string) $cachedBook['subject']);
        } else {
            $parsed   = parseBookCodeParts((string) $r['book_code']);
            $subjName = trim((string) ($subjectsMap[$parsed['subject_key']]['subject_name'] ?? $parsed['subject_code'] ?? 'General'));
        }
        if ($subjName === '') {
            $subjName = 'General';
        }
        $subjKey = mb_strtolower($subjName, 'UTF-8');
        if (!isset($subjectLoanMap[$subjKey])) {
            $subjectLoanMap[$subjKey] = [
                'name' => $subjName,
                'cnt'  => 0,
                'uniq' => 0,
                '_set' => [],
            ];
        }
        $subjectLoanMap[$subjKey]['cnt']++;
        $subjectLoanMap[$subjKey]['_set'][(int) $r['student_id']] = true;
    }
    foreach ($subjectLoanMap as &$sItem) {
        $sItem['uniq'] = count($sItem['_set']);
        unset($sItem['_set']);
    }
    unset($sItem);

    $subjectLoanList = array_values($subjectLoanMap);
    usort($subjectLoanList, function ($a, $b) {
        if ($b['cnt'] !== $a['cnt']) {
            return $b['cnt'] <=> $a['cnt'];
        }
        return strcasecmp($a['name'], $b['name']);
    });

    $subjectChartSlice        = array_slice($subjectLoanList, 0, 8);
    $borrowedSubjectLabels    = array_column($subjectChartSlice, 'name');
    $borrowedSubjectData      = array_column($subjectChartSlice, 'cnt');
    $borrowedSubjectTableRows = $subjectLoanList;
    }

    // ── DIAGRAM #6: BORROWER ACADEMIC PROGRAMS (With 2-Year Master's Rule) ───
    $courseLabels = [];
    $courseData   = [];
    $courseRows   = [];

    if ($wantDiagram('student_programs')) {
    $scopedCoursesMap = ($campus !== '' && isset($campusCoursesMap[$campus]))
        ? $campusCoursesMap[$campus]
        : $allCoursesMap;

    $progWhere  = $loanDateWhere;
    $progParams = [];
    if ($campus !== '') {
        $progWhere   .= ' AND s.campus = ?';
        $progParams[] = $campus;
    }
    if ($yearLevel !== '') {
        $progWhere   .= ' AND s.year_level = ?';
        $progParams[] = (int) $yearLevel;
    }

    $stmtProg = $pdo->prepare("
        SELECT s.course,
               COUNT(el.loan_id) AS cnt,
               COUNT(DISTINCT el.student_id) AS uniq
        FROM ebook_loans el
        INNER JOIN students s ON s.student_id = el.student_id
        WHERE $progWhere
        GROUP BY s.course
    ");
    $stmtProg->execute($progParams);
    $progCounts = [];
    foreach ($stmtProg->fetchAll() as $r) {
        $progCounts[$r['course']] = [
            'cnt'  => (int) $r['cnt'],
            'uniq' => (int) $r['uniq'],
        ];
    }

    $progRegularRows = [];
    $progNaRows      = [];
    $isYr3Or4        = ($yearLevel === '3' || $yearLevel === '4');

    foreach ($scopedCoursesMap as $code => $fullLabel) {
        $cleanName = preg_replace('/^' . preg_quote($code, '/') . '\s+—\s+/', '', $fullLabel);
        $isMasters = in_array($code, $mastersCodes, true);
        $naForYear = ($isMasters && $isYr3Or4);
        $cnt       = $naForYear ? 0 : ($progCounts[$code]['cnt'] ?? 0);
        $uniq      = $naForYear ? 0 : ($progCounts[$code]['uniq'] ?? 0);

        $rowObj = [
            'code'              => $code,
            'name'              => $cleanName,
            'isMasters'         => $isMasters,
            'maxYear'           => $isMasters ? 2 : 4,
            'cnt'               => $cnt,
            'uniq'              => $uniq,
            'naForSelectedYear' => $naForYear,
        ];

        if ($naForYear) {
            $progNaRows[] = $rowObj;
        } else {
            $progRegularRows[] = $rowObj;
        }
    }

    usort($progRegularRows, function ($a, $b) {
        if ($b['cnt'] !== $a['cnt']) {
            return $b['cnt'] <=> $a['cnt'];
        }
        return strcmp($a['code'], $b['code']);
    });

    // For chart bars: show up to 10 non-N/A programs (excludes 2-year Master's when Year 3 or 4 is selected)
    $progChartSlice = array_slice($progRegularRows, 0, 10);
    $courseLabels   = array_column($progChartSlice, 'code');
    $courseData     = array_column($progChartSlice, 'cnt');
    $courseRows     = array_merge($progRegularRows, $progNaRows);
    }

    // ── DIAGRAM #7: BORROWER YEAR LEVEL DISTRIBUTION (With 2-Year Rule) ──────
    $isMastersSelected = ($program !== '' && in_array($program, $mastersCodes, true));
    $yearLabels        = [];
    $yearData          = [];
    $yearRows          = [];

    if ($wantDiagram('student_years')) {
    $yearMap = [
        1 => ['label' => '1st Year', 'cnt' => 0, 'uniq' => 0],
        2 => ['label' => '2nd Year', 'cnt' => 0, 'uniq' => 0],
        3 => ['label' => '3rd Year', 'cnt' => 0, 'uniq' => 0],
        4 => ['label' => '4th Year', 'cnt' => 0, 'uniq' => 0],
    ];

    $stmtYears = $pdo->prepare("
        SELECT s.year_level,
               COUNT(el.loan_id) AS cnt,
               COUNT(DISTINCT el.student_id) AS uniq
        FROM ebook_loans el
        INNER JOIN students s ON s.student_id = el.student_id
        WHERE $loanScopeWhere
        GROUP BY s.year_level
    ");
    $stmtYears->execute($demoParams);
    foreach ($stmtYears->fetchAll() as $r) {
        $yr = (int) $r['year_level'];
        if (isset($yearMap[$yr])) {
            $yearMap[$yr]['cnt']  = (int) $r['cnt'];
            $yearMap[$yr]['uniq'] = (int) $r['uniq'];
        }
    }

    foreach ($yearMap as $yrNum => $yInfo) {
        $naForMasters = ($isMastersSelected && $yrNum > 2);
        $yearRows[]   = [
            'year'         => $yrNum,
            'label'        => $yInfo['label'],
            'cnt'          => $naForMasters ? 0 : $yInfo['cnt'],
            'uniq'         => $naForMasters ? 0 : $yInfo['uniq'],
            'naForMasters' => $naForMasters,
        ];
        if (!$naForMasters) {
            $yearLabels[] = $yInfo['label'];
            $yearData[]   = $yInfo['cnt'];
        }
    }
    }

    // ── DIAGRAM #8: MOST FAVORITED SUBJECTS (Resolved via single-source metadata cache) ──
    $favoritedSubjectLabels    = [];
    $favoritedSubjectData      = [];
    $favoritedSubjectTableRows = [];

    if ($wantDiagram('favorited_subjects')) {
    $subjectFavMap = [];
    foreach ($allSubjects as $subjName) {
        $subjKey = mb_strtolower(trim((string) $subjName), 'UTF-8');
        $subjectFavMap[$subjKey] = [
            'name' => $subjName,
            'cnt'  => 0,
            'uniq' => 0,
            '_set' => [],
        ];
    }

    $stmtSubjectFavs = $pdo->prepare("
        SELECT sf.book_code, sf.student_id
        FROM student_favorites sf
        INNER JOIN students s ON s.student_id = sf.student_id
        WHERE $favScopeWhere
    ");
    $stmtSubjectFavs->execute($demoParams);
    foreach ($stmtSubjectFavs->fetchAll() as $r) {
        $cachedBook = $getBookMeta((string) $r['book_code']);
        if ($cachedBook !== null && trim((string) ($cachedBook['subject'] ?? '')) !== '') {
            $subjName = trim((string) $cachedBook['subject']);
        } else {
            $parsed   = parseBookCodeParts((string) $r['book_code']);
            $subjName = trim((string) ($subjectsMap[$parsed['subject_key']]['subject_name'] ?? $parsed['subject_code'] ?? 'General'));
        }
        if ($subjName === '') {
            $subjName = 'General';
        }
        $subjKey = mb_strtolower($subjName, 'UTF-8');
        if (!isset($subjectFavMap[$subjKey])) {
            $subjectFavMap[$subjKey] = [
                'name' => $subjName,
                'cnt'  => 0,
                'uniq' => 0,
                '_set' => [],
            ];
        }
        $subjectFavMap[$subjKey]['cnt']++;
        $subjectFavMap[$subjKey]['_set'][(int) $r['student_id']] = true;
    }
    foreach ($subjectFavMap as &$fItem) {
        $fItem['uniq'] = count($fItem['_set']);
        unset($fItem['_set']);
    }
    unset($fItem);

    $subjectFavList = array_values($subjectFavMap);
    usort($subjectFavList, function ($a, $b) {
        if ($b['cnt'] !== $a['cnt']) {
            return $b['cnt'] <=> $a['cnt'];
        }
        return strcasecmp($a['name'], $b['name']);
    });

    $favChartSlice             = array_slice($subjectFavList, 0, 8);
    $favoritedSubjectLabels    = array_column($favChartSlice, 'name');
    $favoritedSubjectData      = array_column($favChartSlice, 'cnt');
    $favoritedSubjectTableRows = $subjectFavList;
    }

    // ── LEADERBOARDS (A: Top Borrowed, B: Most Favorited, C: Top Readers) ────
    $topBorrowed   = [];
    $mostFavorited = [];
    $topReaders    = [];

    if ($wantLeaderboards) {
    $stmtTopBorrowed = $pdo->prepare("
        SELECT el.book_code,
               COUNT(el.loan_id) AS borrow_count,
               COUNT(DISTINCT el.student_id) AS unique_readers
        FROM ebook_loans el
        INNER JOIN students s ON s.student_id = el.student_id
        WHERE $loanScopeWhere
        GROUP BY el.book_code
        ORDER BY borrow_count DESC, el.book_code ASC
        LIMIT 10
    ");
    $stmtTopBorrowed->execute($demoParams);
    $topBorrowed = [];
    foreach ($stmtTopBorrowed->fetchAll() as $tbRow) {
        $bMeta = $getBookMeta((string) $tbRow['book_code']);
        $topBorrowed[] = [
            'book_code'      => (string) $tbRow['book_code'],
            'title'          => $bMeta['title'] ?? (string) $tbRow['book_code'],
            'author'         => $bMeta['author'] ?? null,
            'subject'        => $bMeta['subject'] ?? 'General',
            'format_type'    => strtoupper((string) ($bMeta['ext'] ?? 'PDF')),
            'borrow_count'   => (int) $tbRow['borrow_count'],
            'unique_readers' => (int) $tbRow['unique_readers'],
        ];
    }

    $stmtTopFavs = $pdo->prepare("
        SELECT sf.book_code,
               COUNT(sf.favorite_id) AS fav_count,
               COUNT(DISTINCT sf.student_id) AS unique_students
        FROM student_favorites sf
        INNER JOIN students s ON s.student_id = sf.student_id
        WHERE $favScopeWhere
        GROUP BY sf.book_code
        ORDER BY fav_count DESC, sf.book_code ASC
        LIMIT 10
    ");
    $stmtTopFavs->execute($demoParams);
    $mostFavorited = [];
    foreach ($stmtTopFavs->fetchAll() as $tfRow) {
        $bMeta = $getBookMeta((string) $tfRow['book_code']);
        $mostFavorited[] = [
            'book_code'       => (string) $tfRow['book_code'],
            'title'           => $bMeta['title'] ?? (string) $tfRow['book_code'],
            'author'          => $bMeta['author'] ?? null,
            'subject'         => $bMeta['subject'] ?? 'General',
            'format_type'     => strtoupper((string) ($bMeta['ext'] ?? 'PDF')),
            'fav_count'       => (int) $tfRow['fav_count'],
            'unique_students' => (int) $tfRow['unique_students'],
        ];
    }

    $stmtTopReaders = $pdo->prepare("
        SELECT s.student_id,
               s.school_id,
               s.first_name,
               s.middle_name,
               s.last_name,
               s.gender,
               s.campus,
               s.course,
               s.year_level,
               COUNT(el.loan_id) AS borrow_count,
               (
                   SELECT el2.book_code
                   FROM ebook_loans el2
                   WHERE el2.student_id = s.student_id
                   ORDER BY el2.loan_id DESC
                   LIMIT 1
               ) AS latest_book_code
        FROM ebook_loans el
        INNER JOIN students s ON s.student_id = el.student_id
        WHERE $loanScopeWhere
        GROUP BY s.student_id, s.school_id, s.first_name, s.middle_name, s.last_name, s.gender, s.campus, s.course, s.year_level
        ORDER BY borrow_count DESC, MAX(el.borrowed_at) DESC
        LIMIT 10
    ");
    $stmtTopReaders->execute($demoParams);
    $topReaders = [];
    foreach ($stmtTopReaders->fetchAll() as $r) {
        $fullName    = trim($r['first_name'] . ' ' . ($r['middle_name'] ? $r['middle_name'] . ' ' : '') . $r['last_name']);
        $latestMeta  = !empty($r['latest_book_code']) ? $getBookMeta((string) $r['latest_book_code']) : null;
        $latestTitle = $latestMeta['title'] ?? ($r['latest_book_code'] ?: '—');
        $topReaders[] = [
            'student_id'   => (int) $r['student_id'],
            'school_id'    => $r['school_id'],
            'name'         => $fullName,
            'gender'       => $r['gender'],
            'campus'       => $r['campus'],
            'course'       => $r['course'],
            'year_level'   => (int) $r['year_level'],
            'borrow_count' => (int) $r['borrow_count'],
            'latest_title' => $latestTitle,
        ];
    }
    }

    return [
        'status'              => 'success',
        'filters'             => [
            'range'        => $range,
            'campus'       => $campus,
            'program'      => $program,
            'year_level'   => $yearLevel,
            'specificDate' => $specificDate,
        ],
        'kpis'                => $kpis,
        'trendLabels'         => $trendLabels,
        'trendData'           => $trendData,
        'trendUnique'         => $trendUnique,
        'hourLabels'          => $hourLabels,
        'hourData'            => $hourData,
        'hourUnique'          => $hourUnique,
        'campusLabels'        => $campusLabels,
        'campusShortLabels'   => $campusShortLabels,
        'campusData'          => $campusData,
        'campusUnique'        => $campusUnique,
        'genderLabels'        => $genderLabels,
        'genderData'          => $genderData,
        'genderUnique'           => $genderUnique,
        'borrowedSubjectLabels'  => $borrowedSubjectLabels,
        'borrowedSubjectData'    => $borrowedSubjectData,
        'borrowedSubjectRows'    => $borrowedSubjectTableRows,
        'courseLabels'           => $courseLabels,
        'courseData'             => $courseData,
        'courseRows'             => $courseRows,
        'yearLabels'             => $yearLabels,
        'yearData'               => $yearData,
        'yearRows'               => $yearRows,
        'isMastersSelected'      => $isMastersSelected,
        'selectedProgramName'    => $program !== '' ? ($allCoursesMap[$program] ?? $program) : '',
        'favoritedSubjectLabels' => $favoritedSubjectLabels,
        'favoritedSubjectData'   => $favoritedSubjectData,
        'favoritedSubjectRows'   => $favoritedSubjectTableRows,
        'leaderboards'        => [
            'topBorrowed'   => $topBorrowed,
            'mostFavorited' => $mostFavorited,
            'topReaders'    => $topReaders,
        ],
    ];
}

// 2. Handle JSON AJAX Endpoint (`loans.php?ajax=analytics`)
if (($_GET['ajax'] ?? '') === 'analytics') {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        echo json_encode(computeAnalyticsPayload($pdo, $_GET));
    } catch (Throwable $e) {
        http_response_code(503);
        echo json_encode([
            'status'  => 'error',
            'message' => 'The server is currently busy. Please try again in a moment.',
        ]);
    }
    exit;
}

// 3. Initial Filters & Context-Aware CSV Export
$rawTab  = (string) ($_GET['tab'] ?? 'analytics');
$mainTab = in_array($rawTab, ['analytics', 'leaderboards', 'log'], true) ? $rawTab : 'analytics';
$range   = in_array($_GET['range'] ?? '30d', $validRanges, true) ? ($_GET['range'] ?? '30d') : '30d';
$campusFilter  = trim($_GET['campus_filter'] ?? ($_GET['campus'] ?? ''));
if ($campusFilter !== '' && !in_array($campusFilter, $campuses, true)) {
    $campusFilter = '';
}
$programFilter = trim($_GET['program_filter'] ?? ($_GET['program'] ?? ''));
if ($campusFilter === '' || !isset($campusCoursesMap[$campusFilter][$programFilter])) {
    $programFilter = '';
}

/**
 * Helper: Write a single diagram's complete breakdown table into a CSV stream.
 */
function writeDiagramCsvSection($out, string $diagramKey, array $data): void {
    if ($diagramKey === 'usage_trend') {
        fputcsv($out, ['Date / Period', 'Total Borrows', 'Unique Borrowers', 'Share (%)']);
        $labels = $data['trendLabels'] ?? [];
        $totals = $data['trendData'] ?? [];
        $uniqs  = $data['trendUnique'] ?? [];
        $grand  = array_sum($totals);
        foreach ($labels as $i => $lbl) {
            $cnt = (int) ($totals[$i] ?? 0);
            $u   = (int) ($uniqs[$i] ?? 0);
            $pct = $grand > 0 ? number_format(($cnt * 100) / $grand, 1) . '%' : '0.0%';
            fputcsv($out, [$lbl, $cnt, $u, $pct]);
        }
        fputcsv($out, ['Total Period Volume', $grand, '—', '100.0%']);

    } elseif ($diagramKey === 'peak_hours') {
        fputcsv($out, ['Operating Hour Slot', 'Total Borrows', 'Unique Borrowers', 'Hourly Load (%)', 'Activity Intensity']);
        $labels = $data['hourLabels'] ?? [];
        $hours  = $data['hourData'] ?? [];
        $uniqs  = $data['hourUnique'] ?? [];
        $grand  = array_sum($hours);
        $maxVal = !empty($hours) ? max($hours) : 0;
        foreach ($labels as $i => $lbl) {
            $cnt = (int) ($hours[$i] ?? 0);
            $u   = (int) ($uniqs[$i] ?? 0);
            $pct = $grand > 0 ? number_format(($cnt * 100) / $grand, 1) . '%' : '0.0%';
            $intensity = 'Light';
            if ($cnt > 0 && $cnt === $maxVal) {
                $intensity = 'Peak Hour';
            } elseif ($cnt > 0 && $cnt >= $maxVal * 0.6) {
                $intensity = 'Moderate';
            }
            fputcsv($out, [$lbl, $cnt, $u, $pct, $intensity]);
        }
        fputcsv($out, ['Total Hourly Volume', $grand, '—', '100.0%', '—']);

    } elseif ($diagramKey === 'campus_distribution') {
        fputcsv($out, ['JHCSC Campus', 'Total Borrows', 'Unique Borrowers', 'Percentage Share (%)']);
        $labels = $data['campusLabels'] ?? [];
        $counts = $data['campusData'] ?? [];
        $uniqs  = $data['campusUnique'] ?? [];
        $grand  = array_sum($counts);
        foreach ($labels as $i => $lbl) {
            $cnt = (int) ($counts[$i] ?? 0);
            $u   = (int) ($uniqs[$i] ?? 0);
            $pct = $grand > 0 ? number_format(($cnt * 100) / $grand, 1) . '%' : '0.0%';
            fputcsv($out, [$lbl, $cnt, $u, $pct]);
        }
        fputcsv($out, ['System-Wide Total', $grand, '—', '100.0%']);

    } elseif ($diagramKey === 'gender_distribution') {
        fputcsv($out, ['Gender', 'Total Borrows', 'Unique Borrowers', 'Percentage Share (%)']);
        $labels = $data['genderLabels'] ?? [];
        $counts = $data['genderData'] ?? [];
        $uniqs  = $data['genderUnique'] ?? [];
        $grand  = array_sum($counts);
        foreach ($labels as $i => $lbl) {
            $cnt = (int) ($counts[$i] ?? 0);
            $u   = (int) ($uniqs[$i] ?? 0);
            $pct = $grand > 0 ? number_format(($cnt * 100) / $grand, 1) . '%' : '0.0%';
            fputcsv($out, [$lbl, $cnt, $u, $pct]);
        }
        fputcsv($out, ['Total GAD Recorded Borrows', $grand, '—', '100.0%']);

    } elseif ($diagramKey === 'borrowed_subjects') {
        fputcsv($out, ['Subject Name', 'Total Borrows', 'Unique Borrowers', 'Percentage Share (%)']);
        $rows  = $data['borrowedSubjectRows'] ?? [];
        $grand = 0;
        foreach ($rows as $r) {
            $grand += (int) ($r['cnt'] ?? 0);
        }
        foreach ($rows as $r) {
            $cnt = (int) ($r['cnt'] ?? 0);
            $u   = (int) ($r['uniq'] ?? 0);
            $pct = $grand > 0 ? number_format(($cnt * 100) / $grand, 1) . '%' : '0.0%';
            fputcsv($out, [$r['name'], $cnt, $u, $pct]);
        }
        fputcsv($out, ['Total Subject Borrows', $grand, '—', '100.0%']);

    } elseif ($diagramKey === 'student_programs') {
        fputcsv($out, ['Program Code', 'Program Full Name', 'Total Borrows', 'Unique Borrowers', 'Percentage Share (%)']);
        $rows  = $data['courseRows'] ?? [];
        $grand = 0;
        foreach ($rows as $r) {
            if (empty($r['naForSelectedYear'])) {
                $grand += (int) ($r['cnt'] ?? 0);
            }
        }
        foreach ($rows as $r) {
            if (!empty($r['naForSelectedYear'])) {
                fputcsv($out, [
                    $r['code'],
                    $r['name'],
                    "N/A — 2-Year Master's Program (1st-2nd Yr only)",
                    '—',
                    '—',
                ]);
                continue;
            }
            $cnt = (int) ($r['cnt'] ?? 0);
            $u   = (int) ($r['uniq'] ?? 0);
            $pct = $grand > 0 ? number_format(($cnt * 100) / $grand, 1) . '%' : '0.0%';
            fputcsv($out, [$r['code'], $r['name'], $cnt, $u, $pct]);
        }
        fputcsv($out, ['Total Program Borrows', '', $grand, '—', '100.0%']);

    } elseif ($diagramKey === 'student_years') {
        fputcsv($out, ['Year Level', 'Total Borrows', 'Unique Borrowers', 'Percentage Share (%)']);
        $rows  = $data['yearRows'] ?? [];
        $grand = 0;
        foreach ($rows as $r) {
            if (empty($r['naForMasters'])) {
                $grand += (int) ($r['cnt'] ?? 0);
            }
        }
        foreach ($rows as $r) {
            if (!empty($r['naForMasters'])) {
                fputcsv($out, [
                    $r['label'],
                    "N/A — 2-Year Master's Program (1st & 2nd Year Only)",
                    '—',
                    '—',
                ]);
                continue;
            }
            $cnt = (int) ($r['cnt'] ?? 0);
            $u   = (int) ($r['uniq'] ?? 0);
            $pct = $grand > 0 ? number_format(($cnt * 100) / $grand, 1) . '%' : '0.0%';
            fputcsv($out, [$r['label'], $cnt, $u, $pct]);
        }
        fputcsv($out, ['Total Year-Level Borrows', $grand, '—', '100.0%']);

    } elseif ($diagramKey === 'favorited_subjects') {
        fputcsv($out, ['Subject Name', 'Saved Favorites', 'Unique Students', 'Percentage Share (%)']);
        $rows  = $data['favoritedSubjectRows'] ?? [];
        $grand = 0;
        foreach ($rows as $r) {
            $grand += (int) ($r['cnt'] ?? 0);
        }
        foreach ($rows as $r) {
            $cnt = (int) ($r['cnt'] ?? 0);
            $u   = (int) ($r['uniq'] ?? 0);
            $pct = $grand > 0 ? number_format(($cnt * 100) / $grand, 1) . '%' : '0.0%';
            fputcsv($out, [$r['name'], $cnt, $u, $pct]);
        }
        fputcsv($out, ['Total Saved Favorites', $grand, '—', '100.0%']);
    }
}

$exportMode = $_GET['export'] ?? '';
if (in_array($exportMode, ['csv', 'diagram_csv', 'leaderboards_csv', 'loans_csv'], true)) {
    $diagramTitles = [
        'usage_trend'          => '#1 Borrowing Usage Trend',
        'peak_hours'           => '#2 Peak Borrowing Hours',
        'campus_distribution'  => '#3 Campus Borrowing Distribution',
        'gender_distribution'  => '#4 Sex Distribution (GAD)',
        'borrowed_subjects'    => '#5 Most Borrowed Subjects',
        'student_programs'     => '#6 Borrower Academic Programs',
        'student_years'        => '#7 Borrower Year Level Distribution',
        'favorited_subjects'   => '#8 Student Favorites by Subject',
    ];

    // PART 1: Single Diagram Breakdown CSV (`?export=diagram_csv&diagram=...`)
    if ($exportMode === 'diagram_csv') {
        $diagramKey = $_GET['diagram'] ?? 'usage_trend';
        if (!isset($diagramTitles[$diagramKey])) {
            $diagramKey = 'usage_trend';
        }
        $payload  = computeAnalyticsPayload($pdo, array_merge($_GET, ['diagram' => $diagramKey]));
        $fl       = $payload['filters'];
        $filename = 'jhcsc_ebooks_' . $diagramKey . '_' . date('Y-m-d') . '.csv';

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        echo "\xEF\xBB\xBF";

        $out = fopen('php://output', 'w');
        fputcsv($out, ['JHCSC E-BOOKS — Diagram Breakdown Report']);
        fputcsv($out, ['Diagram', $diagramTitles[$diagramKey]]);
        fputcsv($out, [
            'Date Filter',
            $fl['specificDate'] !== ''
                ? ('Specific Date (' . $fl['specificDate'] . ')')
                : ($rangeLabels[$fl['range']] ?? 'All Time'),
        ]);
        if ($diagramKey !== 'campus_distribution') {
            fputcsv($out, ['Campus Filter', $fl['campus'] !== '' ? $fl['campus'] : 'All Campuses']);
        }
        if (!in_array($diagramKey, ['campus_distribution', 'student_programs'], true)) {
            fputcsv($out, [
                'Program Filter',
                $fl['program'] !== '' ? ($allCoursesMap[$fl['program']] ?? $fl['program']) : 'All Programs',
            ]);
        }
        if ($diagramKey === 'student_programs') {
            fputcsv($out, [
                'Year Level Filter',
                $fl['year_level'] > 0 ? ('Year ' . $fl['year_level']) : 'All Year Levels',
            ]);
        }
        fputcsv($out, ['Generated At', date('F j, Y g:i A')]);
        fputcsv($out, []);

        writeDiagramCsvSection($out, $diagramKey, $payload);
        fclose($out);
        exit;
    }

    // PART 2: Complete Analytics Overview Summary CSV (`?export=csv&range=...`)
    if ($exportMode === 'csv') {
        $payload  = computeAnalyticsPayload($pdo, ['range' => $range]);
        $k        = $payload['kpis'];
        $lbs      = $payload['leaderboards'];
        $filename = 'jhcsc_ebooks_analytics_summary_' . $range . '_' . date('Y-m-d') . '.csv';

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        echo "\xEF\xBB\xBF";

        $out = fopen('php://output', 'w');
        fputcsv($out, ['JHCSC E-BOOKS — Complete Analytics Summary Report']);
        fputcsv($out, ['Date Filter', $rangeLabels[$range] ?? 'All Time']);
        fputcsv($out, ['Scope', 'All 4 Official JHCSC Campuses']);
        fputcsv($out, ['Generated At', date('F j, Y g:i A')]);
        fputcsv($out, []);

        // Section A: Top 4 Headline KPIs
        fputcsv($out, ['=== HEADLINE KPI SUMMARY ===']);
        fputcsv($out, ['KPI Metric', 'Count', 'Details']);
        fputcsv($out, ['Total Borrows', $k['totalBorrows'], $k['pdfBorrows'] . ' PDF / ' . $k['epubBorrows'] . ' EPUB']);
        fputcsv($out, ['Expired Loans', $k['expiredLoans'], 'Completed loan windows']);
        fputcsv($out, ['Unique Borrowers', $k['uniqueBorrowers'], 'Distinct student borrowers']);
        fputcsv($out, ['Saved Favorites', $k['savedFavorites'], 'Student wishlist saves']);
        fputcsv($out, []);

        // Section B: All 8 Diagram Breakdown Tables
        foreach ($diagramTitles as $dKey => $dTitle) {
            fputcsv($out, ['=== ' . strtoupper($dTitle) . ' ===']);
            writeDiagramCsvSection($out, $dKey, $payload);
            fputcsv($out, []);
        }

        // Section C: All 3 Bottom Leaderboards
        fputcsv($out, ['=== LEADERBOARD A: TOP BORROWED E-BOOKS ===']);
        fputcsv($out, ['Rank', 'E-Book Title', 'Author', 'Subject', 'Format', 'Unique Readers', 'Total Borrows']);
        if (empty($lbs['topBorrowed'])) {
            fputcsv($out, ['—', 'No borrowing records for this period', '', '', '', 0, 0]);
        } else {
            foreach ($lbs['topBorrowed'] as $idx => $r) {
                fputcsv($out, [
                    $idx + 1,
                    $r['title'],
                    $r['author'] ?? '—',
                    $r['subject'],
                    $r['format_type'],
                    (int) $r['unique_readers'],
                    (int) $r['borrow_count'],
                ]);
            }
        }
        fputcsv($out, []);

        fputcsv($out, ['=== LEADERBOARD B: MOST FAVORITED E-BOOKS ===']);
        fputcsv($out, ['Rank', 'E-Book Title', 'Author', 'Subject', 'Format', 'Unique Students', 'Saved Favorites']);
        if (empty($lbs['mostFavorited'])) {
            fputcsv($out, ['—', 'No favorited e-books for this period', '', '', '', 0, 0]);
        } else {
            foreach ($lbs['mostFavorited'] as $idx => $r) {
                fputcsv($out, [
                    $idx + 1,
                    $r['title'],
                    $r['author'] ?? '—',
                    $r['subject'],
                    $r['format_type'],
                    (int) $r['unique_students'],
                    (int) $r['fav_count'],
                ]);
            }
        }
        fputcsv($out, []);

        fputcsv($out, ['=== LEADERBOARD C: TOP STUDENT BORROWERS ===']);
        fputcsv($out, ['Rank', 'Student ID', 'Student Name', 'Gender', 'Campus', 'Program', 'Year Level', 'Total Borrows', 'Latest Borrowed E-Book']);
        if (empty($lbs['topReaders'])) {
            fputcsv($out, ['—', '—', 'No student borrowing activity for this period', '', '', '', '', 0, '—']);
        } else {
            foreach ($lbs['topReaders'] as $idx => $r) {
                fputcsv($out, [
                    $idx + 1,
                    $r['school_id'],
                    $r['name'],
                    $r['gender'],
                    $r['campus'],
                    $r['course'],
                    'Year ' . (int) $r['year_level'],
                    (int) $r['borrow_count'],
                    $r['latest_title'],
                ]);
            }
        }

        fclose($out);
        exit;
    }

    // PART 2B: Leaderboards Only CSV (`?export=leaderboards_csv&range=...`)
    if ($exportMode === 'leaderboards_csv') {
        $payload  = computeAnalyticsPayload($pdo, ['range' => $range, 'section' => 'leaderboards']);
        $lbs      = $payload['leaderboards'];
        $filename = 'jhcsc_ebooks_leaderboards_' . $range . '_' . date('Y-m-d') . '.csv';

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        echo "\xEF\xBB\xBF";

        $out = fopen('php://output', 'w');
        fputcsv($out, ['JHCSC E-BOOKS — Library Leaderboards Report']);
        fputcsv($out, ['Date Filter', $rangeLabels[$range] ?? 'Last 30 Days']);
        fputcsv($out, ['Scope', 'All 4 Official JHCSC Campuses']);
        fputcsv($out, ['Generated At', date('F j, Y g:i A')]);
        fputcsv($out, []);

        fputcsv($out, ['=== LEADERBOARD A: TOP BORROWED E-BOOKS ===']);
        fputcsv($out, ['Rank', 'E-Book Title', 'Author', 'Subject', 'Format', 'Unique Readers', 'Total Borrows']);
        if (empty($lbs['topBorrowed'])) {
            fputcsv($out, ['—', 'No borrowing records for this period', '', '', '', 0, 0]);
        } else {
            foreach ($lbs['topBorrowed'] as $idx => $r) {
                fputcsv($out, [
                    $idx + 1,
                    $r['title'],
                    $r['author'] ?? '—',
                    $r['subject'],
                    $r['format_type'],
                    (int) $r['unique_readers'],
                    (int) $r['borrow_count'],
                ]);
            }
        }
        fputcsv($out, []);

        fputcsv($out, ['=== LEADERBOARD B: MOST FAVORITED E-BOOKS ===']);
        fputcsv($out, ['Rank', 'E-Book Title', 'Author', 'Subject', 'Format', 'Unique Students', 'Saved Favorites']);
        if (empty($lbs['mostFavorited'])) {
            fputcsv($out, ['—', 'No favorited e-books for this period', '', '', '', 0, 0]);
        } else {
            foreach ($lbs['mostFavorited'] as $idx => $r) {
                fputcsv($out, [
                    $idx + 1,
                    $r['title'],
                    $r['author'] ?? '—',
                    $r['subject'],
                    $r['format_type'],
                    (int) $r['unique_students'],
                    (int) $r['fav_count'],
                ]);
            }
        }
        fputcsv($out, []);

        fputcsv($out, ['=== LEADERBOARD C: TOP STUDENT BORROWERS ===']);
        fputcsv($out, ['Rank', 'Student ID', 'Student Name', 'Gender', 'Campus', 'Program', 'Year Level', 'Total Borrows', 'Latest Borrowed E-Book']);
        if (empty($lbs['topReaders'])) {
            fputcsv($out, ['—', '—', 'No student borrowing activity for this period', '', '', '', '', 0, '—']);
        } else {
            foreach ($lbs['topReaders'] as $idx => $r) {
                fputcsv($out, [
                    $idx + 1,
                    $r['school_id'],
                    $r['name'],
                    $r['gender'],
                    $r['campus'],
                    $r['course'],
                    'Year ' . (int) $r['year_level'],
                    (int) $r['borrow_count'],
                    $r['latest_title'],
                ]);
            }
        }

        fclose($out);
        exit;
    }

    // PART 3: Raw Operational Loans Log CSV (`?export=loans_csv`)
    $csvDateWhere = buildDateWhere('el.borrowed_at', $range);
    $csvWhere     = $csvDateWhere;
    $csvParams    = [];
    if ($campusFilter !== '') {
        $csvWhere   .= ' AND s.campus = ?';
        $csvParams[] = $campusFilter;
    }
    if ($programFilter !== '') {
        $csvWhere   .= ' AND s.course = ?';
        $csvParams[] = $programFilter;
    }

    $csvBookCache = [];
    $getCsvBook   = static function (string $code) use (&$csvBookCache): ?array {
        $norm = strtoupper(trim($code));
        if (!array_key_exists($norm, $csvBookCache)) {
            $csvBookCache[$norm] = getCachedNasBookByCode($norm);
        }
        return $csvBookCache[$norm];
    };

    $stmtCsv = $pdo->prepare("
        SELECT el.loan_id,
               el.book_code,
               s.school_id,
               s.first_name,
               s.middle_name,
               s.last_name,
               s.gender,
               s.campus,
               s.course,
               s.year_level,
               el.borrowed_at,
               el.expires_at,
               el.status,
               COALESCE(rl.last_page, 1) AS last_page,
               rl.last_read_at
        FROM ebook_loans el
        INNER JOIN students s ON s.student_id = el.student_id
        LEFT JOIN reading_logs rl ON rl.loan_id = el.loan_id
        WHERE $csvWhere
        ORDER BY el.loan_id DESC
    ");
    $stmtCsv->execute($csvParams);

    $filename = 'jhcsc_ebooks_loans_log_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF";

    $out = fopen('php://output', 'w');
    fputcsv($out, [
        'Loan ID',
        'Student ID',
        'Student Name',
        'Gender',
        'Campus',
        'Course',
        'Year Level',
        'Book Code',
        'E-Book Title',
        'Format',
        'Subject',
        'Borrowed At',
        'Expires At',
        'Loan Status',
        'Last Page Read',
        'Last Read At',
    ]);

    while ($row = $stmtCsv->fetch()) {
        $fullName = trim($row['first_name'] . ' ' . ($row['middle_name'] ? $row['middle_name'] . ' ' : '') . $row['last_name']);
        $bMeta    = $getCsvBook((string) $row['book_code']);
        fputcsv($out, [
            $row['loan_id'],
            $row['school_id'],
            $fullName,
            $row['gender'],
            $row['campus'],
            $row['course'],
            $row['year_level'],
            $row['book_code'],
            $bMeta['title'] ?? $row['book_code'],
            strtoupper((string) ($bMeta['ext'] ?? 'PDF')),
            $bMeta['subject'] ?? 'General',
            $row['borrowed_at'],
            $row['expires_at'],
            ucfirst($row['status']),
            $row['last_page'],
            $row['last_read_at'] ?: 'Not started',
        ]);
    }
    fclose($out);
    exit;
}

// 4. On-Demand Initial Payload (Zero heavy analytics queries on default Analytics icon-card tab!)
$initialLeaderboards = null;
$kpis                = null;
if ($mainTab === 'leaderboards') {
    $lbInit              = computeAnalyticsPayload($pdo, ['range' => $range, 'section' => 'leaderboards']);
    $initialLeaderboards = $lbInit['leaderboards'];
} elseif ($mainTab === 'log') {
    $kpiInit = computeAnalyticsPayload($pdo, ['range' => 'all', 'section' => 'kpis']);
    $kpis    = $kpiInit['kpis'];
}

// 5. Operational Loans Log Query (Tab 3 — indexed fast reverse scan LIMIT 1000)
$searchQuery  = trim($_GET['q'] ?? '');
$filterCampus = trim($_GET['campus'] ?? '');
$filterCourse = trim($_GET['course'] ?? '');
$filterStatus = trim($_GET['status'] ?? '');

$logBookCache = [];
$rawLoans = $pdo->query("
    SELECT el.loan_id,
           el.book_code,
           el.borrowed_at,
           el.expires_at,
           el.status,
           s.school_id,
           s.first_name,
           s.middle_name,
           s.last_name,
           s.gender,
           s.campus,
           s.course,
           s.year_level,
           rl.log_id,
           COALESCE(rl.last_page, 1) AS last_page,
           rl.last_read_at
    FROM ebook_loans el
    INNER JOIN students s ON s.student_id = el.student_id
    LEFT JOIN reading_logs rl ON rl.loan_id = el.loan_id
    ORDER BY el.loan_id DESC
    LIMIT 1000
")->fetchAll();

$loans = [];
foreach ($rawLoans as $rlRow) {
    $bCode = strtoupper(trim((string) $rlRow['book_code']));
    if (!array_key_exists($bCode, $logBookCache)) {
        $logBookCache[$bCode] = getCachedNasBookByCode($bCode);
    }
    $bInfo = $logBookCache[$bCode];
    $rlRow['ebook_title'] = $bInfo['title'] ?? $bCode;
    $rlRow['file_path']   = $bInfo['file_path'] ?? ($bCode . '.pdf');
    $rlRow['subject']     = $bInfo['subject'] ?? 'General';
    $loans[] = $rlRow;
}

$totalLoansLogCount  = count($loans);
$activeLoansLogCount = (int) $pdo->query("SELECT COUNT(*) FROM ebook_loans WHERE status = 'active'")->fetchColumn();

$activeNav = 'loans';
$pageTitle = 'Loans & Analytics — JHCSC E-Books';
require_once __DIR__ . '/includes/header.php';
?>

<main class="container">
    <!-- Clean Institutional Header for Print Reports -->
    <div class="print-only-header">
        <div style="font-size: 1.25rem; font-weight: 800; color: #0F172A;">
            JHCSC E-BOOKS — Circulation &amp; Analytics Report
        </div>
        <div style="font-size: 0.85rem; color: #475569; margin-top: 0.25rem;" id="printScopeSummary">
            Period: <strong><?= htmlspecialchars($rangeLabels[$range]) ?></strong>
            &bull; Generated: <?= date('F j, Y g:i A') ?>
        </div>
    </div>

    <div class="page-header no-print">
        <div>
            <h1 class="page-title">Loans &amp; Analytics</h1>
        </div>
    </div>

    <!-- Top-Level 3-Tab Navigation: Analytics & Reports, Leaderboards, Loans Log -->
    <div class="tab-nav no-print" id="mainTabNav" style="margin-bottom: 1.25rem;">
        <button
            type="button"
            class="tab-nav-btn <?= $mainTab === 'analytics' ? 'active' : '' ?>"
            id="tabBtnAnalytics"
            onclick="switchMainTab('analytics')"
        >
            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <line x1="18" y1="20" x2="18" y2="10"></line>
                <line x1="12" y1="20" x2="12" y2="4"></line>
                <line x1="6" y1="20" x2="6" y2="14"></line>
            </svg>
            <span>Analytics &amp; Reports</span>
        </button>

        <button
            type="button"
            class="tab-nav-btn <?= $mainTab === 'leaderboards' ? 'active' : '' ?>"
            id="tabBtnLeaderboards"
            onclick="switchMainTab('leaderboards')"
        >
            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"></path>
                <path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"></path>
                <path d="M4 22h16"></path>
                <path d="M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22"></path>
                <path d="M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22"></path>
                <path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"></path>
            </svg>
            <span>Leaderboards</span>
        </button>

        <button
            type="button"
            class="tab-nav-btn <?= $mainTab === 'log' ? 'active' : '' ?>"
            id="tabBtnLog"
            onclick="switchMainTab('log')"
        >
            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                <polyline points="14 2 14 8 20 8"></polyline>
                <line x1="16" y1="13" x2="8" y2="13"></line>
                <line x1="16" y1="17" x2="8" y2="17"></line>
            </svg>
            <span>Loans Log</span>
            <span class="tab-pill-count"><?= $activeLoansLogCount > 0 ? $activeLoansLogCount . ' active' : $totalLoansLogCount ?></span>
        </button>
    </div>

    <!-- ═══════════════════════════════════════════════════════════════════════
         TAB 1: ANALYTICS & REPORTS (ON-DEMAND ICON CARDS + DEDICATED DETAIL VIEW)
         ═══════════════════════════════════════════════════════════════════════ -->
    <section id="panelAnalytics" style="<?= $mainTab === 'analytics' ? '' : 'display: none;' ?>">

        <!-- ── ON-DEMAND REPORT ICON NAVIGATION GALLERY (#galleryView) ──────── -->
        <div id="galleryView">
            <div class="diagram-gallery diagram-icon-gallery">
                <!-- Card #1: Borrowing Usage Trend -->
                <div class="diagram-card diagram-icon-card" data-diagram="usage_trend" role="button" tabindex="0">
                    <div class="diagram-icon-box diagram-icon-green" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="22 7 13.5 15.5 8.5 10.5 2 17"></polyline>
                            <polyline points="16 7 22 7 22 13"></polyline>
                        </svg>
                    </div>
                    <div class="diagram-icon-body">
                        <div class="diagram-icon-head">
                            <h3>Borrowing Usage Trend</h3>
                            <span class="diagram-card-hint">View Data &rarr;</span>
                        </div>
                        <p>Daily and monthly digital e-book borrowing activity over time.</p>
                    </div>
                </div>

                <!-- Card #2: Peak Borrowing Hours -->
                <div class="diagram-card diagram-icon-card" data-diagram="peak_hours" role="button" tabindex="0">
                    <div class="diagram-icon-box diagram-icon-amber" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="10"></circle>
                            <polyline points="12 6 12 12 16 14"></polyline>
                        </svg>
                    </div>
                    <div class="diagram-icon-body">
                        <div class="diagram-icon-head">
                            <h3>Peak Borrowing Hours</h3>
                            <span class="diagram-card-hint">View Data &rarr;</span>
                        </div>
                        <p>Hourly borrowing load across operating hours or a specific date.</p>
                    </div>
                </div>

                <!-- Card #3: Campus Borrowing Distribution -->
                <div class="diagram-card diagram-icon-card" data-diagram="campus_distribution" role="button" tabindex="0">
                    <div class="diagram-icon-box diagram-icon-blue" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M3 21h18"></path>
                            <path d="M5 21V7l7-4 7 4v14"></path>
                            <path d="M9 21v-4h6v4"></path>
                            <path d="M9 10h.01"></path>
                            <path d="M15 10h.01"></path>
                            <path d="M9 14h.01"></path>
                            <path d="M15 14h.01"></path>
                        </svg>
                    </div>
                    <div class="diagram-icon-body">
                        <div class="diagram-icon-head">
                            <h3>Campus Borrowing Distribution</h3>
                            <span class="diagram-card-hint">View Data &rarr;</span>
                        </div>
                        <p>Side-by-side circulation comparison across all 4 JHCSC campuses.</p>
                    </div>
                </div>

                <!-- Card #4: Sex Distribution (GAD) -->
                <div class="diagram-card diagram-icon-card" data-diagram="gender_distribution" role="button" tabindex="0">
                    <div class="diagram-icon-box diagram-icon-purple" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                            <circle cx="9" cy="7" r="4"></circle>
                            <path d="M23 21v-2a4 4 0 0 0-3-3.87"></path>
                            <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                        </svg>
                    </div>
                    <div class="diagram-icon-body">
                        <div class="diagram-icon-head">
                            <h3>Sex Distribution (GAD)</h3>
                            <span class="diagram-card-hint">View Data &rarr;</span>
                        </div>
                        <p>Gender and Development breakdown of student e-book borrowers.</p>
                    </div>
                </div>

                <!-- Card #5: Most Borrowed Subjects -->
                <div class="diagram-card diagram-icon-card" data-diagram="borrowed_subjects" role="button" tabindex="0">
                    <div class="diagram-icon-box diagram-icon-teal" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
                            <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
                        </svg>
                    </div>
                    <div class="diagram-icon-body">
                        <div class="diagram-icon-head">
                            <h3>Most Borrowed Subjects</h3>
                            <span class="diagram-card-hint">View Data &rarr;</span>
                        </div>
                        <p>Subject categories ranked by total digital borrowing volume.</p>
                    </div>
                </div>

                <!-- Card #6: Borrower Academic Programs -->
                <div class="diagram-card diagram-icon-card" data-diagram="student_programs" role="button" tabindex="0">
                    <div class="diagram-icon-box diagram-icon-indigo" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M22 10v6M2 10l10-5 10 5-10 5z"></path>
                            <path d="M6 12v5c0 2 3 3 6 3s6-1 6-3v-5"></path>
                        </svg>
                    </div>
                    <div class="diagram-icon-body">
                        <div class="diagram-icon-head">
                            <h3>Borrower Academic Programs</h3>
                            <span class="diagram-card-hint">View Data &rarr;</span>
                        </div>
                        <p>Borrowing activity across official JHCSC bachelor's and master's programs.</p>
                    </div>
                </div>

                <!-- Card #7: Borrower Year Level Distribution -->
                <div class="diagram-card diagram-icon-card" data-diagram="student_years" role="button" tabindex="0">
                    <div class="diagram-icon-box diagram-icon-orange" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <line x1="18" y1="20" x2="18" y2="10"></line>
                            <line x1="12" y1="20" x2="12" y2="4"></line>
                            <line x1="6" y1="20" x2="6" y2="14"></line>
                        </svg>
                    </div>
                    <div class="diagram-icon-body">
                        <div class="diagram-icon-head">
                            <h3>Borrower Year Level Distribution</h3>
                            <span class="diagram-card-hint">View Data &rarr;</span>
                        </div>
                        <p>Student borrowing distribution from 1st Year through 4th Year.</p>
                    </div>
                </div>

                <!-- Card #8: Student Favorites by Subject -->
                <div class="diagram-card diagram-icon-card" data-diagram="favorited_subjects" role="button" tabindex="0">
                    <div class="diagram-icon-box diagram-icon-rose" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"></path>
                        </svg>
                    </div>
                    <div class="diagram-icon-body">
                        <div class="diagram-icon-head">
                            <h3>Student Favorites by Subject</h3>
                            <span class="diagram-card-hint">View Data &rarr;</span>
                        </div>
                        <p>Book subjects most frequently bookmarked in student wishlists.</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- ── DEDICATED FULL DIAGRAM & TABLED DATA VIEW (#detailView) ─────── -->
        <div id="detailView" style="display: none;">
            <div class="detail-header">
                <div class="detail-header-left">
                    <button type="button" class="btn-back-gallery" onclick="closeDiagramDetail()">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                            <line x1="19" y1="12" x2="5" y2="12"></line>
                            <polyline points="12 19 5 12 12 5"></polyline>
                        </svg>
                        Back to All Diagrams
                    </button>
                    <div>
                        <h2 id="detailTitle" class="detail-title">Diagram Detail</h2>
                        <p id="detailSubtitle" class="detail-subtitle">Complete data breakdown and analytical view</p>
                    </div>
                </div>

                <div class="analytics-actions-group no-print">
                    <button type="button" class="btn btn-sm btn-green" onclick="triggerPrintReport()">
                        <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="6 9 6 2 18 2 18 9"></polyline>
                            <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path>
                            <rect x="6" y="14" width="12" height="8"></rect>
                        </svg>
                        Print Diagram Report
                    </button>
                </div>
            </div>

            <!-- Contextual Filter Bar (Tailored dynamically per diagram) -->
            <div class="detail-filter-bar no-print" id="detailFilterBar"></div>

            <!-- Optional 2-Year Master's Curriculum Notice Banner -->
            <div id="detailMastersBanner" class="masters-curriculum-banner" style="display: none;"></div>

            <!-- Full Interactive Chart Canvas -->
            <div class="detail-chart-panel">
                <div class="detail-chart-topbar no-print" id="detailChartTopbar"></div>
                <div class="detail-chart-body" id="detailChartBody">
                    <div class="detail-chart-wrap">
                        <canvas id="detailChartCanvas"></canvas>
                    </div>
                    <!-- Right-side data list (shown only for Doughnut / Pie) -->
                    <div class="detail-chart-side-data" id="detailChartSideData"></div>
                </div>
                <!-- Clean Print-Only Legend (shown only on print for Doughnut / Pie) -->
                <div class="detail-print-legend" id="detailPrintLegend"></div>
            </div>

            <!-- Complete Data Presentation Table -->
            <div class="detail-table-panel">
                <div class="dash-panel-head">
                    <div>
                        <h3 id="detailTableTitle">Data Breakdown</h3>
                        <p id="detailTableSubtitle" style="margin: 3px 0 0; font-size: 0.8rem; color: #64748B;">
                            Comprehensive metrics and percentage share breakdown
                        </p>
                    </div>
                    <div class="analytics-actions-group no-print">
                        <a
                            id="exportDetailCsvBtn"
                            href="loans.php?export=diagram_csv&amp;diagram=usage_trend&amp;range=<?= urlencode($range) ?>"
                            class="btn btn-sm btn-secondary"
                            title="Download this diagram's breakdown table as Excel-ready CSV"
                        >
                            <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                                <polyline points="7 10 12 15 17 10"></polyline>
                                <line x1="12" y1="15" x2="12" y2="3"></line>
                            </svg>
                            Export CSV
                        </a>
                    </div>
                </div>
                <div class="table-wrap">
                    <table class="data-table" id="detailDataTable">
                        <thead id="detailTableHead"></thead>
                        <tbody id="detailTableBody"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </section>

    <!-- ═══════════════════════════════════════════════════════════════════════
         TAB 2: DEDICATED LEADERBOARDS (ON-DEMAND, DEFAULT LAST 30 DAYS)
         ═══════════════════════════════════════════════════════════════════════ -->
    <section id="panelLeaderboards" style="<?= $mainTab === 'leaderboards' ? '' : 'display: none;' ?>">
        <div class="analytics-toolbar no-print">
            <div class="analytics-filters-group">
                <div class="range-pills" role="group" aria-label="Leaderboard timeframe filter">
                    <?php foreach ($rangeLabels as $rKey => $rLabel): ?>
                        <?php $shortLbl = ($rKey === 'year') ? 'This Year' : $rLabel; ?>
                        <button
                            type="button"
                            class="range-pill <?= $range === $rKey ? 'active' : '' ?>"
                            data-lb-range-pill="<?= htmlspecialchars($rKey) ?>"
                            onclick="onLeaderboardRangeSelect('<?= htmlspecialchars($rKey) ?>')"
                        >
                            <?= htmlspecialchars($shortLbl) ?>
                        </button>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="analytics-actions-group">
                <a
                    id="exportLeaderboardCsvBtn"
                    href="loans.php?export=leaderboards_csv&amp;range=<?= urlencode($range) ?>"
                    class="btn btn-sm btn-secondary"
                    title="Download all leaderboards for the selected period as Excel-ready CSV"
                >
                    <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                        <polyline points="7 10 12 15 17 10"></polyline>
                        <line x1="12" y1="15" x2="12" y2="3"></line>
                    </svg>
                    Export CSV
                </a>

                <button type="button" class="btn btn-sm btn-green" onclick="triggerPrintReport()">
                    <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="6 9 6 2 18 2 18 9"></polyline>
                        <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path>
                        <rect x="6" y="14" width="12" height="8"></rect>
                    </svg>
                    Print Report
                </button>
            </div>
        </div>

        <div class="analytics-leaderboard-panel">
            <div class="dash-panel-head">
                <div>
                    <h3 id="leaderboardPanelTitle">🏆 Top Borrowed E-Books Leaderboard</h3>
                    <p id="leaderboardPanelSub" style="margin: 3px 0 0; font-size: 0.8rem; color: #64748B;">
                        Highest-circulating digital titles in the selected period
                    </p>
                </div>

                <div class="leaderboard-tabs no-print" role="tablist" aria-label="Leaderboard switcher">
                    <button
                        type="button"
                        class="leaderboard-tab-btn active"
                        id="lbTabBtnBorrowed"
                        onclick="switchLeaderboardTab('borrowed')"
                    >
                        🏆 Top Borrowed E-Books
                    </button>
                    <button
                        type="button"
                        class="leaderboard-tab-btn"
                        id="lbTabBtnFavorited"
                        onclick="switchLeaderboardTab('favorited')"
                    >
                        ❤️ Most Favorited E-Books
                    </button>
                    <button
                        type="button"
                        class="leaderboard-tab-btn"
                        id="lbTabBtnReaders"
                        onclick="switchLeaderboardTab('readers')"
                    >
                        🎓 Top Student Borrowers
                    </button>
                </div>
            </div>

            <div class="table-wrap">
                <table class="data-table">
                    <thead id="leaderboardTableHead"></thead>
                    <tbody id="leaderboardTableBody"></tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- ═══════════════════════════════════════════════════════════════════════
         TAB 3: OPERATIONAL LOANS LOG (WITH ALL-TIME KPI SUMMARY CARDS ON TOP)
         ═══════════════════════════════════════════════════════════════════════ -->
    <section id="panelLog" style="<?= $mainTab === 'log' ? '' : 'display: none;' ?>">
        <!-- All-Time Headline KPI Cards -->
        <div class="stats-grid" style="margin-top: 0; margin-bottom: 1.25rem;">
            <div class="stat-card stat-card-green">
                <div class="stat-card-inner">
                    <div>
                        <div class="stat-label">Total Borrows</div>
                        <div class="stat-value" id="kpiTotalBorrowsVal"><?= $kpis !== null ? (int) $kpis['totalBorrows'] : '—' ?></div>
                        <div class="stat-sub" id="kpiTotalBorrowsSub"><?= $kpis !== null ? ((int) $kpis['pdfBorrows'] . ' PDF &bull; ' . (int) $kpis['epubBorrows'] . ' EPUB') : 'Loading all-time totals...' ?></div>
                    </div>
                    <div class="stat-icon-box stat-icon-green" title="Total Digital Borrows (All Time)">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
                            <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
                        </svg>
                    </div>
                </div>
            </div>

            <div class="stat-card stat-card-amber">
                <div class="stat-card-inner">
                    <div>
                        <div class="stat-label">Expired Loans</div>
                        <div class="stat-value" id="kpiExpiredLoansVal"><?= $kpis !== null ? (int) $kpis['expiredLoans'] : '—' ?></div>
                        <div class="stat-sub" id="kpiExpiredLoansSub"><?= $kpis !== null ? ('Completed loan window' . ((int) $kpis['expiredLoans'] === 1 ? '' : 's')) : 'All-time completed loans' ?></div>
                    </div>
                    <div class="stat-icon-box stat-icon-amber" title="Expired Digital Loans (All Time)">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="10"></circle>
                            <polyline points="12 6 12 12 16 14"></polyline>
                        </svg>
                    </div>
                </div>
            </div>

            <div class="stat-card stat-card-blue">
                <div class="stat-card-inner">
                    <div>
                        <div class="stat-label">Unique Borrowers</div>
                        <div class="stat-value" id="kpiUniqueBorrowersVal"><?= $kpis !== null ? (int) $kpis['uniqueBorrowers'] : '—' ?></div>
                        <div class="stat-sub" id="kpiUniqueBorrowersSub"><?= $kpis !== null ? ('Distinct student' . ((int) $kpis['uniqueBorrowers'] === 1 ? '' : 's')) : 'All-time distinct readers' ?></div>
                    </div>
                    <div class="stat-icon-box stat-icon-blue" title="Unique Student Borrowers (All Time)">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                            <circle cx="9" cy="7" r="4"></circle>
                            <path d="M23 21v-2a4 4 0 0 0-3-3.87"></path>
                            <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                        </svg>
                    </div>
                </div>
            </div>

            <div class="stat-card stat-card-purple">
                <div class="stat-card-inner">
                    <div>
                        <div class="stat-label">Saved Favorites</div>
                        <div class="stat-value" id="kpiSavedFavoritesVal"><?= $kpis !== null ? (int) $kpis['savedFavorites'] : '—' ?></div>
                        <div class="stat-sub" id="kpiSavedFavoritesSub"><?= $kpis !== null ? ('Wishlist save' . ((int) $kpis['savedFavorites'] === 1 ? '' : 's')) : 'All-time wishlist saves' ?></div>
                    </div>
                    <div class="stat-icon-box stat-icon-purple" title="Saved Student Favorites (All Time)">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"></path>
                        </svg>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <form method="GET" action="loans.php" class="filter-bar" data-live-filter-form="#loans-tbody" data-page-size="10">
                <input
                    type="text"
                    name="q"
                    placeholder="Type to search by Student ID, student name, campus, course, or book title..."
                    value="<?= htmlspecialchars($searchQuery) ?>"
                    autocomplete="off"
                >

                <select name="campus" style="min-width: 175px;">
                    <option value="">All Campuses</option>
                    <?php foreach ($campuses as $camp): ?>
                        <option value="<?= htmlspecialchars($camp) ?>" <?= $filterCampus === $camp ? 'selected' : '' ?>>
                            <?= htmlspecialchars($camp) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="course" style="min-width: 145px;">
                    <option value="">All Courses</option>
                    <?php foreach ($courses as $c): ?>
                        <option value="<?= htmlspecialchars($c) ?>" <?= $filterCourse === $c ? 'selected' : '' ?>>
                            <?= htmlspecialchars($c) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="status" style="min-width: 135px;">
                    <option value="">All Status</option>
                    <option value="active" <?= $filterStatus === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="expired" <?= $filterStatus === 'expired' ? 'selected' : '' ?>>Expired</option>
                </select>
            </form>

            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.85rem; gap: 0.75rem; flex-wrap: wrap;">
                <div style="font-size: 0.82rem; color: var(--text-muted);">
                    Showing <strong data-search-count><?= $totalLoansLogCount ?></strong> loan record(s)
                </div>
                <a
                    href="loans.php?export=loans_csv&amp;range=all"
                    class="btn btn-sm btn-secondary no-print"
                >
                    Export All Loans CSV
                </a>
            </div>

            <?php if (empty($loans)): ?>
                <div style="padding: 2.5rem 1rem; text-align: center; color: var(--text-muted); font-size: 0.9rem;">
                    No digital loan records found yet.
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Student</th>
                                <th>Campus / Course</th>
                                <th>Borrowed E-Book</th>
                                <th>Reading Progress</th>
                                <th>Loan Window</th>
                                <th>Status</th>
                                <th style="text-align: right;">Action</th>
                            </tr>
                        </thead>
                        <tbody id="loans-tbody">
                            <tr data-search-empty style="display: none;">
                                <td colspan="7" style="padding: 2.75rem 1rem; text-align: center; color: var(--text-muted); font-size: 0.9rem;">
                                    <span data-empty-msg data-item-type="digital loans">No digital loan records match your search or filter.</span>
                                </td>
                            </tr>
                            <?php foreach ($loans as $ln): ?>
                                <?php
                                $lnCampus   = $ln['campus'] ?? 'Pagadian Campus';
                                $ext        = strtoupper(pathinfo($ln['file_path'], PATHINFO_EXTENSION));
                                $fullName   = trim($ln['first_name'] . ' ' . ($ln['middle_name'] ? $ln['middle_name'] . ' ' : '') . $ln['last_name']);
                                $searchBlob = $fullName . ' ' . $ln['school_id'] . ' ' . $lnCampus . ' ' . $ln['book_code'] . ' ' . $ln['ebook_title'] . ' ' . $ln['subject'] . ' ' . $ln['course'];
                                ?>
                                <tr
                                    data-search-item
                                    data-search-text="<?= htmlspecialchars($searchBlob) ?>"
                                    data-campus="<?= htmlspecialchars($lnCampus) ?>"
                                    data-course="<?= htmlspecialchars($ln['course']) ?>"
                                    data-status="<?= htmlspecialchars($ln['status']) ?>"
                                >
                                    <td>
                                        <div style="font-weight: 600;"><?= htmlspecialchars($fullName) ?></div>
                                        <div style="font-size: 0.78rem; color: var(--text-muted);">
                                            <?= htmlspecialchars($ln['school_id']) ?> &bull; <?= htmlspecialchars($ln['gender']) ?>
                                        </div>
                                    </td>
                                    <td>
                                        <div style="margin-bottom: 0.25rem;">
                                            <span class="badge badge-green"><?= htmlspecialchars($lnCampus) ?></span>
                                        </div>
                                        <span class="badge badge-blue"><?= htmlspecialchars($ln['course']) ?> &bull; Y<?= (int) $ln['year_level'] ?></span>
                                    </td>
                                    <td>
                                        <div style="font-weight: 600;">
                                            <a href="reader.php?code=<?= urlencode((string) $ln['book_code']) ?>" class="ebook-title-link" title="Open in Librarian Reader">
                                                <?= htmlspecialchars($ln['ebook_title']) ?>
                                            </a>
                                        </div>
                                        <div style="font-size: 0.76rem; color: var(--text-muted); display: flex; align-items: center; gap: 0.35rem; flex-wrap: wrap; margin-top: 0.12rem;">
                                            <span class="code-pill" style="font-size: 0.65rem; padding: 0.05rem 0.35rem;"><?= htmlspecialchars((string) $ln['book_code']) ?></span>
                                            <span><?= htmlspecialchars($ln['subject']) ?> &bull; <?= htmlspecialchars($ext ?: 'PDF') ?></span>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if (!empty($ln['log_id'])): ?>
                                            <div style="font-weight: 600;">Page <?= (int) $ln['last_page'] ?></div>
                                            <?php if (!empty($ln['last_read_at'])): ?>
                                                <div style="font-size: 0.75rem; color: var(--text-muted);">
                                                    <?= date('M j, g:i A', strtotime($ln['last_read_at'])) ?>
                                                </div>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="badge badge-gray">Not opened</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="font-size: 0.8rem; color: var(--text-muted);">
                                        <div>Borrowed: <?= date('M j, Y', strtotime($ln['borrowed_at'])) ?></div>
                                        <div>Expires: <?= date('M j, Y g:i A', strtotime($ln['expires_at'])) ?></div>
                                    </td>
                                    <td>
                                        <?php if ($ln['status'] === 'active'): ?>
                                            <span class="badge badge-green"><?= htmlspecialchars(formatRemainingTime($ln['expires_at'])) ?></span>
                                        <?php else: ?>
                                            <span class="badge badge-gray">Expired</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align: right;">
                                        <?php if ($ln['status'] === 'active'): ?>
                                            <form method="POST" action="loans.php" style="display:inline;" onsubmit="return confirmEndLoan(this, <?= htmlspecialchars(json_encode($ln['ebook_title']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($fullName), ENT_QUOTES) ?>);">
                                                <input type="hidden" name="action" value="expire_loan">
                                                <input type="hidden" name="loan_id" value="<?= (int) $ln['loan_id'] ?>">
                                                <input type="hidden" name="return_url" value="loans.php?tab=log">
                                                <button type="submit" class="btn btn-sm btn-danger-outline">End Loan</button>
                                            </form>
                                        <?php else: ?>
                                            <span style="font-size: 0.78rem; color: var(--text-muted);">&mdash;</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="pagination-bar" data-pagination style="display: none;"></div>
            <?php endif; ?>
        </div>
    </section>
</main>

<script src="../assets/js/vendor/chart.umd.js"></script>
<script>
    // ── Embedded Configuration & On-Demand Initial Payloads ─────────────────
    const CAMPUS_COURSES_MAP   = <?= json_encode($campusCoursesMap) ?>;
    const ALL_COURSES_MAP      = <?= json_encode($allCoursesMap) ?>;
    const MASTERS_CODES        = <?= json_encode($mastersCodes) ?>;
    const RANGE_LABELS         = <?= json_encode($rangeLabels) ?>;
    const INITIAL_MAIN_TAB     = <?= json_encode($mainTab) ?>;
    const INITIAL_RANGE        = <?= json_encode($range) ?>;
    let leaderboardData        = <?= json_encode($initialLeaderboards) ?>;
    let kpiData                = <?= json_encode($kpis) ?>;

    // ── Offline Canvas Plugins (White Background + Value/Percentage Labels) ──
    const whiteBackgroundPlugin = {
        id: 'customCanvasBackgroundColor',
        beforeDraw(chart) {
            const { ctx } = chart;
            ctx.save();
            ctx.globalCompositeOperation = 'destination-over';
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, chart.width, chart.height);
            ctx.restore();
        }
    };

    const inlineValueLabelsPlugin = {
        id: 'inlineValueLabels',
        afterDatasetsDraw(chart, args, pluginOptions) {
            if (!pluginOptions || !pluginOptions.display) return;
            const { ctx } = chart;
            const isCircular   = (chart.config.type === 'doughnut' || chart.config.type === 'pie');
            const isHorizontal = (chart.options.indexAxis === 'y');

            chart.data.datasets.forEach((dataset, dsIdx) => {
                const meta = chart.getDatasetMeta(dsIdx);
                if (!meta || meta.hidden) return;

                let total = 0;
                if (isCircular) {
                    (dataset.data || []).forEach(v => { total += (parseFloat(v) || 0); });
                }

                meta.data.forEach((element, idx) => {
                    const val = parseFloat(dataset.data[idx]) || 0;
                    if (val <= 0) return;

                    ctx.save();
                    ctx.font = "700 11px 'Inter', -apple-system, sans-serif";
                    ctx.textBaseline = 'middle';

                    if (isCircular) {
                        const pos = element.tooltipPosition();
                        const pct = total > 0 ? ((val * 100) / total).toFixed(1) + '%' : '';
                        const shareRatio = total > 0 ? (val / total) : 0;
                        const rawLabel = (chart.data.labels && chart.data.labels[idx]) ? chart.data.labels[idx] : '';
                        const cleanLabel = Array.isArray(rawLabel) ? rawLabel.join(' ') : String(rawLabel);

                        ctx.fillStyle = '#ffffff';
                        ctx.textAlign = 'center';
                        ctx.shadowColor = 'rgba(0, 0, 0, 0.45)';
                        ctx.shadowBlur = 3;

                        // When slice has enough room (>= 8% share), show label name + percentage
                        if (shareRatio >= 0.08 && cleanLabel && !cleanLabel.includes('No items') && !cleanLabel.includes('0 records')) {
                            const shortLabel = cleanLabel.length > 15 ? cleanLabel.substring(0, 14) + '…' : cleanLabel;
                            ctx.font = "700 10.5px 'Inter', -apple-system, sans-serif";
                            ctx.fillText(shortLabel, pos.x, pos.y - 7);
                            ctx.font = "600 9.5px 'Inter', -apple-system, sans-serif";
                            ctx.fillText(pct, pos.x, pos.y + 7);
                        } else {
                            ctx.font = "700 11px 'Inter', -apple-system, sans-serif";
                            ctx.fillText(pct, pos.x, pos.y);
                        }
                    } else if (isHorizontal) {
                        ctx.fillStyle = '#1e293b';
                        ctx.textAlign = 'left';
                        ctx.fillText(String(val), element.x + 6, element.y);
                    } else {
                        ctx.fillStyle = '#1e293b';
                        ctx.textAlign = 'center';
                        ctx.fillText(String(val), element.x, Math.max(12, element.y - 9));
                    }
                    ctx.restore();
                });
            });
        }
    };

    if (typeof Chart !== 'undefined') {
        Chart.register(whiteBackgroundPlugin, inlineValueLabelsPlugin);
        Chart.defaults.font.family = "'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif";
        Chart.defaults.color = '#64748B';
    }

    // ── Color Palettes (Attendance Analytics Parity) ────────────────────────
    const vibrantPalette = [
        '#0284c7', '#108A43', '#d97706', '#dc2626', '#7c3aed',
        '#db2777', '#047857', '#4f46e5', '#f97316', '#06b6d4'
    ];
    const extendedPalette = [
        '#0284c7', '#108A43', '#d97706', '#dc2626', '#7c3aed',
        '#db2777', '#047857', '#4f46e5', '#f97316', '#06b6d4',
        '#84cc16', '#e11d48', '#8b5cf6', '#14b8a6', '#f59e0b',
        '#6366f1', '#ec4899', '#10b981', '#3b82f6', '#a855f7',
        '#059669', '#d946ef', '#0891b2', '#eab308', '#64748b',
        '#475569', '#be123c', '#4338ca', '#15803d', '#b45309'
    ];
    const sexColorMap = {
        'Male':   '#3b82f6',
        'Female': '#ec4899'
    };
    const campusColors = ['#108A43', '#0284c7', '#d97706', '#7c3aed'];

    // ── Diagram Registry (8 Locked Diagrams) ────────────────────────────────
    const DIAGRAM_REGISTRY = {
        usage_trend: {
            title: 'Borrowing Usage Trend',
            subtitle: 'Digital loan volume and unique student borrowers recorded over time',
            defaultType: 'line',
            allowedTypes: ['line', 'bar', 'horizontalBar', 'doughnut', 'pie'],
            hasCampusProgram: true,
            hasYearLevel: false,
            hasSpecificDateOption: false
        },
        peak_hours: {
            title: 'Peak Borrowing Hours',
            subtitle: 'Hourly digital borrowing distribution (6:00 AM – 9:00 PM) by period or specific date',
            defaultType: 'line',
            allowedTypes: ['line', 'bar', 'horizontalBar', 'doughnut', 'pie'],
            hasCampusProgram: true,
            hasYearLevel: false,
            hasSpecificDateOption: true
        },
        campus_distribution: {
            title: 'Campus Borrowing Distribution',
            subtitle: 'Comparison of digital e-book borrowing across all 4 official JHCSC campuses',
            defaultType: 'bar',
            allowedTypes: ['bar', 'horizontalBar', 'doughnut', 'pie', 'line'],
            hasCampusProgram: false,
            hasYearLevel: false,
            hasSpecificDateOption: false
        },
        gender_distribution: {
            title: 'Sex Distribution (GAD)',
            subtitle: 'Gender and Development (Male vs. Female) breakdown of student borrowers',
            defaultType: 'doughnut',
            allowedTypes: ['doughnut', 'pie', 'bar', 'horizontalBar', 'line'],
            hasCampusProgram: true,
            hasYearLevel: false,
            hasSpecificDateOption: false
        },
        borrowed_subjects: {
            title: 'Most Borrowed Subjects',
            subtitle: 'Top book subjects ranked strictly by digital e-book borrows',
            defaultType: 'doughnut',
            allowedTypes: ['doughnut', 'pie', 'bar', 'horizontalBar', 'line'],
            hasCampusProgram: true,
            hasYearLevel: false,
            hasSpecificDateOption: false
        },
        student_programs: {
            title: 'Borrower Academic Programs',
            subtitle: 'Borrowing volume across official JHCSC degree programs',
            defaultType: 'bar',
            allowedTypes: ['bar', 'horizontalBar', 'line', 'doughnut', 'pie'],
            hasCampusOnly: true,
            hasYearLevel: true,
            hasSpecificDateOption: false
        },
        student_years: {
            title: 'Borrower Year Level Distribution',
            subtitle: 'Borrowing distribution from 1st Year to 4th Year (with 2-year Master\'s curriculum support)',
            defaultType: 'bar',
            allowedTypes: ['bar', 'horizontalBar', 'line', 'doughnut', 'pie'],
            hasCampusProgram: true,
            hasYearLevel: false,
            hasSpecificDateOption: false
        },
        favorited_subjects: {
            title: 'Student Favorites by Subject',
            subtitle: 'Book subjects most saved/bookmarked by students in their wishlist',
            defaultType: 'doughnut',
            allowedTypes: ['doughnut', 'pie', 'bar', 'horizontalBar', 'line'],
            hasCampusProgram: true,
            hasYearLevel: false,
            hasSpecificDateOption: false
        }
    };

    // ── State Variables ─────────────────────────────────────────────────────
    let detailChart          = null;
    let activeMainTab        = INITIAL_MAIN_TAB || 'analytics';
    let activeDiagramKey     = null;
    let activeChartType      = null;
    let activeLeaderboard    = 'borrowed';
    let latestDetailData     = null;
    let customItemColors     = {}; // itemKey -> hexColor
    let excludedItemKeys     = new Set(); // Set of excluded itemKeys
    let currentCircularItems = []; // Array of active circular items
    let detailRequestToken   = 0;

    let leaderboardState = {
        range:   INITIAL_RANGE || '30d',
        loaded:  leaderboardData !== null,
        loading: false
    };

    let kpiState = {
        loaded:  kpiData !== null,
        loading: false
    };

    function escapeHtml(s) {
        if (s == null) return '';
        return String(s).replace(/[&<>"']/g, c => (
            { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
        ));
    }

    function formatSubjectLabels(labels) {
        return (labels || []).map(label => {
            if (Array.isArray(label)) return label;
            if (typeof label !== 'string') return label;
            const trimmed = label.trim();
            if (trimmed.length <= 10) return trimmed;
            if (trimmed.includes(' ')) {
                const words = trimmed.split(/\s+/);
                if (words.length === 2) return words;
                if (words.length > 2) {
                    const mid = Math.ceil(words.length / 2);
                    return [words.slice(0, mid).join(' '), words.slice(mid).join(' ')];
                }
            }
            return trimmed;
        });
    }

    function formatHourLabels(labels) {
        return (labels || []).map(label => {
            if (Array.isArray(label)) return label;
            if (typeof label !== 'string') return label;
            const m = label.trim().match(/^(\d{1,2})\s*(AM|PM)$/i);
            return m ? [m[1], m[2].toUpperCase()] : label;
        });
    }

    // ── Tab Switching (Analytics & Reports, Leaderboards, Loans Log) ────────
    function switchMainTab(tab) {
        const nextTab         = (tab === 'leaderboards' || tab === 'log') ? tab : 'analytics';
        activeMainTab         = nextTab;

        const btnAnalytics    = document.getElementById('tabBtnAnalytics');
        const btnLeaderboards = document.getElementById('tabBtnLeaderboards');
        const btnLog          = document.getElementById('tabBtnLog');
        const panelAnalytics  = document.getElementById('panelAnalytics');
        const panelLb         = document.getElementById('panelLeaderboards');
        const panelLog        = document.getElementById('panelLog');

        btnAnalytics?.classList.toggle('active', nextTab === 'analytics');
        btnLeaderboards?.classList.toggle('active', nextTab === 'leaderboards');
        btnLog?.classList.toggle('active', nextTab === 'log');

        if (panelAnalytics) panelAnalytics.style.display = (nextTab === 'analytics') ? '' : 'none';
        if (panelLb)        panelLb.style.display        = (nextTab === 'leaderboards') ? '' : 'none';
        if (panelLog)       panelLog.style.display       = (nextTab === 'log') ? '' : 'none';

        if (nextTab === 'analytics' && detailChart) {
            try { detailChart.resize(); } catch (e) {}
        } else if (nextTab === 'leaderboards' && !leaderboardState.loaded && !leaderboardState.loading) {
            loadLeaderboardsData(leaderboardState.range);
        } else if (nextTab === 'log' && !kpiState.loaded && !kpiState.loading) {
            loadLoansLogKpis();
        }

        try {
            const url = new URL(window.location);
            if (nextTab === 'analytics') {
                url.searchParams.delete('tab');
            } else {
                url.searchParams.set('tab', nextTab);
            }
            window.history.replaceState({}, '', url);
        } catch (e) {}
    }

    function confirmEndLoan(formEl, bookTitle, studentName) {
        if (typeof Toast !== 'undefined' && Toast.confirm) {
            Toast.confirm({
                title: 'End Digital Loan Early?',
                message: studentName + ' will immediately lose reader access to "' + bookTitle + '" until they borrow it again.',
                confirmText: 'End Loan',
                cancelText: 'Keep Active',
                danger: true
            }).then(function (ok) {
                if (ok) {
                    formEl.onsubmit = null;
                    formEl.submit();
                }
            });
            return false;
        }
        return confirm('End this digital loan early?');
    }

    // ── Cascading Campus -> Program Dropdown Helper ─────────────────────────
    function populateProgramDropdown(campusSelectEl, programSelectEl, selectedProgram = '') {
        if (!campusSelectEl || !programSelectEl) return;
        const campus = campusSelectEl.value || '';

        if (campus === '' || !CAMPUS_COURSES_MAP[campus]) {
            programSelectEl.innerHTML = '<option value="">All Programs (Select campus first)</option>';
            programSelectEl.value = '';
            programSelectEl.disabled = true;
            return;
        }

        const shortCampus = campus.replace(' Campus', '');
        const coursesObj  = CAMPUS_COURSES_MAP[campus];
        let html = `<option value="">All Programs (${escapeHtml(shortCampus)})</option>`;
        Object.keys(coursesObj).forEach(code => {
            const fullLabel = coursesObj[code];
            const isSel     = (code === selectedProgram) ? 'selected' : '';
            html += `<option value="${escapeHtml(code)}" ${isSel}>${escapeHtml(fullLabel)}</option>`;
        });
        programSelectEl.innerHTML = html;
        programSelectEl.disabled = false;
    }

    // ── On-Demand Leaderboards Date Filter & Fetch ──────────────────────────
    function onLeaderboardRangeSelect(newRange) {
        leaderboardState.range = newRange;
        document.querySelectorAll('[data-lb-range-pill]').forEach(btn => {
            btn.classList.toggle('active', btn.getAttribute('data-lb-range-pill') === newRange);
        });
        const csvBtn = document.getElementById('exportLeaderboardCsvBtn');
        if (csvBtn) {
            csvBtn.href = 'loans.php?export=leaderboards_csv&range=' + encodeURIComponent(newRange);
        }
        try {
            const url = new URL(window.location);
            if (newRange !== '30d') url.searchParams.set('range', newRange);
            else url.searchParams.delete('range');
            window.history.replaceState({}, '', url);
        } catch (e) {}
        loadLeaderboardsData(newRange);
    }

    async function fetchJsonWithTimeout(url, timeoutMs = 15000) {
        const controller = (typeof AbortController !== 'undefined') ? new AbortController() : null;
        const timer = controller ? setTimeout(() => controller.abort(), timeoutMs) : null;
        try {
            const opts = controller ? { signal: controller.signal } : {};
            const res  = await fetch(url, opts);
            let data   = null;
            try { data = await res.json(); } catch (e) { data = null; }
            if (!res.ok) {
                const msg = (data && data.message) ? data.message : 'The server is currently busy. Please try again in a moment.';
                throw new Error(msg);
            }
            return data;
        } finally {
            if (timer) clearTimeout(timer);
        }
    }

    async function loadLeaderboardsData(rangeVal) {
        const tbody = document.getElementById('leaderboardTableBody');
        leaderboardState.loading = true;
        if (tbody) {
            tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; color:#64748b; padding:2rem;">Loading leaderboard data...</td></tr>';
        }
        try {
            const params = new URLSearchParams({
                ajax:    'analytics',
                section: 'leaderboards',
                range:   rangeVal || '30d'
            });
            const data = await fetchJsonWithTimeout('loans.php?' + params.toString(), 15000);
            if (data && data.status === 'success' && data.leaderboards) {
                leaderboardData         = data.leaderboards;
                leaderboardState.loaded = true;
                renderLeaderboardPanel(leaderboardData);
            } else {
                throw new Error('The server is currently busy. Please try again in a moment.');
            }
        } catch (err) {
            console.error('Error loading leaderboards:', err);
            const msg = (err && err.name === 'AbortError')
                ? 'The request took too long because the server is busy. Please try again in a moment.'
                : 'The server is currently busy. Please try again in a moment.';
            if (tbody) {
                tbody.innerHTML = `<tr><td colspan="6" style="text-align:center; color:#b91c1c; padding:2rem;">${escapeHtml(msg)} <button type="button" class="btn btn-sm btn-secondary" style="margin-left:0.5rem;" onclick="loadLeaderboardsData(leaderboardState.range)">Try Again</button></td></tr>`;
            }
            if (typeof Toast !== 'undefined' && Toast.warning) {
                Toast.warning(msg);
            }
        } finally {
            leaderboardState.loading = false;
        }
    }

    // ── On-Demand All-Time KPI Cards for Loans Log Tab ──────────────────────
    async function loadLoansLogKpis() {
        kpiState.loading = true;
        try {
            const params = new URLSearchParams({
                ajax:    'analytics',
                section: 'kpis',
                range:   'all'
            });
            const data = await fetchJsonWithTimeout('loans.php?' + params.toString(), 15000);
            if (data && data.status === 'success' && data.kpis) {
                kpiData         = data.kpis;
                kpiState.loaded = true;
                renderKpiCards(kpiData);
            } else {
                throw new Error('The server is currently busy. Please try again in a moment.');
            }
        } catch (err) {
            console.error('Error loading KPI totals:', err);
            const tbSub = document.getElementById('kpiTotalBorrowsSub');
            if (tbSub) {
                tbSub.innerHTML = 'Server busy &bull; <a href="#" onclick="event.preventDefault(); loadLoansLogKpis();" style="color:var(--primary); font-weight:600;">Try Again</a>';
            }
            if (typeof Toast !== 'undefined' && Toast.warning) {
                Toast.warning('The server is currently busy. Please try again in a moment.');
            }
        } finally {
            kpiState.loading = false;
        }
    }

    // ── Render Top 4 KPI Cards (Inside Loans Log Tab) ───────────────────────
    function renderKpiCards(kpis) {
        if (!kpis) return;
        const tbVal = document.getElementById('kpiTotalBorrowsVal');
        const tbSub = document.getElementById('kpiTotalBorrowsSub');
        const exVal = document.getElementById('kpiExpiredLoansVal');
        const exSub = document.getElementById('kpiExpiredLoansSub');
        const ubVal = document.getElementById('kpiUniqueBorrowersVal');
        const ubSub = document.getElementById('kpiUniqueBorrowersSub');
        const sfVal = document.getElementById('kpiSavedFavoritesVal');
        const sfSub = document.getElementById('kpiSavedFavoritesSub');

        if (tbVal) tbVal.textContent = kpis.totalBorrows;
        if (tbSub) tbSub.innerHTML   = `${kpis.pdfBorrows} PDF &bull; ${kpis.epubBorrows} EPUB`;
        if (exVal) exVal.textContent = kpis.expiredLoans;
        if (exSub) exSub.textContent = `Completed loan window${kpis.expiredLoans === 1 ? '' : 's'}`;
        if (ubVal) ubVal.textContent = kpis.uniqueBorrowers;
        if (ubSub) ubSub.textContent = `Distinct student${kpis.uniqueBorrowers === 1 ? '' : 's'}`;
        if (sfVal) sfVal.textContent = kpis.savedFavorites;
        if (sfSub) sfSub.textContent = `Wishlist save${kpis.savedFavorites === 1 ? '' : 's'}`;
    }

    // ── Leaderboards Panel (A: Borrowed, B: Favorited, C: Readers) ──────────
    function switchLeaderboardTab(tabKey) {
        activeLeaderboard = tabKey;
        document.getElementById('lbTabBtnBorrowed')?.classList.toggle('active', tabKey === 'borrowed');
        document.getElementById('lbTabBtnFavorited')?.classList.toggle('active', tabKey === 'favorited');
        document.getElementById('lbTabBtnReaders')?.classList.toggle('active', tabKey === 'readers');
        if (leaderboardData) {
            renderLeaderboardPanel(leaderboardData);
        } else if (!leaderboardState.loading) {
            loadLeaderboardsData(leaderboardState.range);
        }
    }

    function makeRankBadge(rank) {
        if (rank === 1) return '<span class="rank-badge rank-1">🥇 1</span>';
        if (rank === 2) return '<span class="rank-badge rank-2">🥈 2</span>';
        if (rank === 3) return '<span class="rank-badge rank-3">🥉 3</span>';
        return `<span class="rank-badge rank-other">${rank}</span>`;
    }

    function renderLeaderboardPanel(lbs) {
        const thead   = document.getElementById('leaderboardTableHead');
        const tbody   = document.getElementById('leaderboardTableBody');
        const titleEl = document.getElementById('leaderboardPanelTitle');
        const subEl   = document.getElementById('leaderboardPanelSub');
        if (!thead || !tbody || !lbs) return;

        if (activeLeaderboard === 'borrowed') {
            titleEl.textContent = '🏆 Top Borrowed E-Books Leaderboard';
            subEl.textContent   = 'Highest-circulating digital titles in the selected period';
            thead.innerHTML = `
                <tr>
                    <th style="width: 75px;">Rank</th>
                    <th>E-Book Title</th>
                    <th>Subject</th>
                    <th>Format</th>
                    <th>Unique Readers</th>
                    <th>Total Borrows</th>
                </tr>
            `;
            const rows = lbs.topBorrowed || [];
            if (!rows.length) {
                tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; color:#94a3b8; padding:1.75rem;">No e-book borrowing records found for this filter.</td></tr>';
                return;
            }
            tbody.innerHTML = rows.map((r, i) => `
                <tr>
                    <td>${makeRankBadge(i + 1)}</td>
                    <td>
                        <a href="reader.php?code=${encodeURIComponent(r.book_code || '')}" class="ebook-title-link" style="font-weight:700;">
                            ${escapeHtml(r.title)}
                        </a>
                        ${r.author ? `<div style="font-size:0.76rem; color:#64748b;">${escapeHtml(r.author)}</div>` : ''}
                    </td>
                    <td><span class="badge badge-green">${escapeHtml(r.subject)}</span></td>
                    <td><span class="badge badge-blue">${escapeHtml(r.format_type)}</span></td>
                    <td style="font-weight:600; color:#475569;">${Number(r.unique_readers)}</td>
                    <td style="font-weight:800; color:#108A43;">${Number(r.borrow_count)} borrow${Number(r.borrow_count) === 1 ? '' : 's'}</td>
                </tr>
            `).join('');

        } else if (activeLeaderboard === 'favorited') {
            titleEl.textContent = '❤️ Most Favorited E-Books Leaderboard';
            subEl.textContent   = 'Top e-books bookmarked by students in their wishlist';
            thead.innerHTML = `
                <tr>
                    <th style="width: 75px;">Rank</th>
                    <th>E-Book Title</th>
                    <th>Subject</th>
                    <th>Format</th>
                    <th>Unique Students</th>
                    <th>Saved Favorites</th>
                </tr>
            `;
            const rows = lbs.mostFavorited || [];
            if (!rows.length) {
                tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; color:#94a3b8; padding:1.75rem;">No favorited e-books recorded for this filter yet.</td></tr>';
                return;
            }
            tbody.innerHTML = rows.map((r, i) => `
                <tr>
                    <td>${makeRankBadge(i + 1)}</td>
                    <td>
                        <a href="reader.php?code=${encodeURIComponent(r.book_code || '')}" class="ebook-title-link" style="font-weight:700;">
                            ${escapeHtml(r.title)}
                        </a>
                        ${r.author ? `<div style="font-size:0.76rem; color:#64748b;">${escapeHtml(r.author)}</div>` : ''}
                    </td>
                    <td><span class="badge badge-green">${escapeHtml(r.subject)}</span></td>
                    <td><span class="badge badge-blue">${escapeHtml(r.format_type)}</span></td>
                    <td style="font-weight:600; color:#475569;">${Number(r.unique_students)}</td>
                    <td style="font-weight:800; color:#db2777;">&hearts; ${Number(r.fav_count)}</td>
                </tr>
            `).join('');

        } else {
            titleEl.textContent = '🎓 Top Student Borrowers Leaderboard';
            subEl.textContent   = 'Most active student readers ranked by total digital borrows';
            thead.innerHTML = `
                <tr>
                    <th style="width: 75px;">Rank</th>
                    <th>Student</th>
                    <th>Campus &amp; Program</th>
                    <th>Total Borrows</th>
                    <th>Latest Borrowed E-Book</th>
                </tr>
            `;
            const rows = lbs.topReaders || [];
            if (!rows.length) {
                tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:#94a3b8; padding:1.75rem;">No student borrowing activity recorded for this filter yet.</td></tr>';
                return;
            }
            tbody.innerHTML = rows.map((r, i) => `
                <tr>
                    <td>${makeRankBadge(i + 1)}</td>
                    <td>
                        <div style="font-weight:700; color:#1e293b;">${escapeHtml(r.name)}</div>
                        <div style="font-size:0.76rem; color:#64748b;">${escapeHtml(r.school_id)} &bull; ${escapeHtml(r.gender)}</div>
                    </td>
                    <td>
                        <span class="badge badge-green">${escapeHtml(r.campus)}</span>
                        <span class="badge badge-blue" style="margin-left:4px;">${escapeHtml(r.course)} &bull; Y${Number(r.year_level)}</span>
                    </td>
                    <td style="font-weight:800; color:#108A43;">${Number(r.borrow_count)} borrow${Number(r.borrow_count) === 1 ? '' : 's'}</td>
                    <td style="font-weight:600; color:#334155;">${escapeHtml(r.latest_title)}</td>
                </tr>
            `).join('');
        }
    }

    // ── Open & Close Dedicated Diagram Detail View (#detailView) ────────────
    function openDiagramDetail(diagramKey) {
        const meta = DIAGRAM_REGISTRY[diagramKey];
        if (!meta) return;

        activeDiagramKey     = diagramKey;
        activeChartType      = meta.defaultType;
        latestDetailData     = null;
        customItemColors     = {};
        excludedItemKeys.clear();
        currentCircularItems = [];

        try {
            const url = new URL(window.location);
            url.searchParams.set('diagram', diagramKey);
            window.history.replaceState({}, '', url);
        } catch (e) {}

        const tabNavEl = document.getElementById('mainTabNav');
        if (tabNavEl) tabNavEl.style.display = 'none';
        document.getElementById('galleryView').style.display = 'none';
        document.getElementById('detailView').style.display  = 'block';
        window.scrollTo({ top: 0, behavior: 'smooth' });

        document.getElementById('detailTitle').textContent    = meta.title;
        document.getElementById('detailSubtitle').textContent = meta.subtitle;

        buildDetailFilterBar(diagramKey, meta);
        buildChartTypeSwitcher(meta);
        refreshDetailData();
    }

    function closeDiagramDetail() {
        if (detailChart) {
            detailChart.destroy();
            detailChart = null;
        }
        activeDiagramKey     = null;
        latestDetailData     = null;
        customItemColors     = {};
        excludedItemKeys.clear();
        currentCircularItems = [];
        renderDetailSideControls(null, 0);
        renderDetailPrintLegend(null, 0, false, false);

        try {
            const url = new URL(window.location);
            url.searchParams.delete('diagram');
            window.history.replaceState({}, '', url);
        } catch (e) {}

        const tabNavEl = document.getElementById('mainTabNav');
        if (tabNavEl) tabNavEl.style.display = '';
        document.getElementById('detailView').style.display  = 'none';
        document.getElementById('galleryView').style.display = 'block';
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    // ── Build Chart Type Switcher at the Top of the Graph ───────────────────
    function buildChartTypeSwitcher(meta) {
        const topbar = document.getElementById('detailChartTopbar');
        if (!topbar) return;

        topbar.innerHTML = `
            <select id="detailChartTypeSelect" class="detail-chart-type-select" onchange="onDetailChartTypeChange(this.value)" aria-label="Visual graph type">
                ${meta.allowedTypes.map(t => {
                    const lbl = t === 'bar' ? '📊 Bar'
                        : (t === 'horizontalBar' ? '📊 H-Bar'
                        : (t === 'line' ? '📈 Line'
                        : (t === 'doughnut' ? '🍩 Doughnut' : '🥧 Pie')));
                    return `<option value="${t}" ${t === activeChartType ? 'selected' : ''}>${lbl}</option>`;
                }).join('')}
            </select>
            <button type="button" class="btn btn-sm btn-secondary btn-export-png" onclick="exportDetailChartPng()" title="Export this chart as a high-resolution PNG image for presentations and reports">
                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect>
                    <circle cx="8.5" cy="8.5" r="1.5"></circle>
                    <polyline points="21 15 16 10 5 21"></polyline>
                </svg>
                Export PNG
            </button>
        `;
    }

    // ── Export Chart as Clean PNG (with Print-Style Legend for Doughnut/Pie) ─
    function exportDetailChartPng() {
        if (!detailChart || !detailChart.canvas) {
            if (typeof Toast !== 'undefined' && Toast.error) {
                Toast.error('No active chart available to export.');
            }
            return;
        }

        const srcCanvas  = detailChart.canvas;
        const isCircular = (detailChart.config.type === 'doughnut' || detailChart.config.type === 'pie');
        const meta       = (activeDiagramKey && DIAGRAM_REGISTRY[activeDiagramKey])
            ? DIAGRAM_REGISTRY[activeDiagramKey]
            : { title: 'Analytics Chart' };

        const offCanvas = document.createElement('canvas');

        if (isCircular) {
            // Include clean values/legend below the chart identical to print report
            const activeItems = (currentCircularItems || []).filter(it => it.included);
            const activeSum   = activeItems.reduce((acc, it) => acc + (it.value || 0), 0);

            const padX     = 32;
            const padY     = 20;
            const exportW  = Math.max(900, srcCanvas.width);
            const contentW = exportW - (padX * 2);

            // Compute grid columns (up to 5 columns matching print report layout)
            const maxItemW = 160;
            const numCols  = Math.min(5, Math.max(1, Math.floor(contentW / maxItemW)));
            const colW     = Math.floor(contentW / numCols);
            const totalRows = Math.ceil(activeItems.length / numCols);
            const legendH   = activeItems.length > 0 ? ((totalRows * 22) + 16) : 0;

            const dividerSpace = activeItems.length > 0 ? 30 : 0;
            const totalH       = srcCanvas.height + dividerSpace + legendH + padY;

            offCanvas.width  = exportW;
            offCanvas.height = totalH;
            const ctx = offCanvas.getContext('2d');

            // Solid clean white background
            ctx.fillStyle = '#FFFFFF';
            ctx.fillRect(0, 0, exportW, totalH);

            // Draw doughnut/pie chart centered horizontally
            const chartX = Math.round((exportW - srcCanvas.width) / 2);
            ctx.drawImage(srcCanvas, chartX, 0);

            if (activeItems.length > 0) {
                // Dashed divider line matching print report (#CBD5E1)
                const dividerY = srcCanvas.height + 12;
                ctx.save();
                ctx.strokeStyle = '#CBD5E1';
                ctx.lineWidth = 1;
                ctx.setLineDash([4, 4]);
                ctx.beginPath();
                ctx.moveTo(padX, dividerY);
                ctx.lineTo(exportW - padX, dividerY);
                ctx.stroke();
                ctx.restore();

                // Draw legend grid items
                const effectiveCols = Math.min(numCols, activeItems.length);
                const totalGridW    = effectiveCols * colW;
                const startX        = padX + Math.round((contentW - totalGridW) / 2);
                const legendStartY  = dividerY + 16;

                activeItems.forEach((it, idx) => {
                    const c = idx % numCols;
                    const r = Math.floor(idx / numCols);
                    const cellX = startX + (c * colW);
                    const cellY = legendStartY + (r * 22);

                    // Color swatch (12x12 with subtle border)
                    ctx.fillStyle = it.color || '#108A43';
                    ctx.fillRect(cellX, cellY + 2, 12, 12);
                    ctx.strokeStyle = 'rgba(0, 0, 0, 0.22)';
                    ctx.lineWidth = 1;
                    ctx.strokeRect(cellX, cellY + 2, 12, 12);

                    const pct = activeSum > 0 ? ((it.value * 100) / activeSum).toFixed(1) + '%' : '0.0%';
                    ctx.textBaseline = 'middle';
                    ctx.textAlign = 'left';

                    // Label (bold)
                    ctx.font = "700 11.5px 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif";
                    ctx.fillStyle = '#1E293B';
                    ctx.fillText(it.label, cellX + 17, cellY + 8);

                    const labelW = ctx.measureText(it.label).width;

                    // Value and percentage (regular)
                    ctx.font = "500 11.5px 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif";
                    ctx.fillStyle = '#475569';
                    ctx.fillText(`: ${it.value} (${pct})`, cellX + 17 + labelW, cellY + 8);
                });
            }
        } else {
            // For Bar / Line charts: export clean chart canvas directly on white
            offCanvas.width  = srcCanvas.width;
            offCanvas.height = srcCanvas.height;
            const ctx = offCanvas.getContext('2d');

            ctx.fillStyle = '#FFFFFF';
            ctx.fillRect(0, 0, offCanvas.width, offCanvas.height);
            ctx.drawImage(srcCanvas, 0, 0);
        }

        const safeTitle = (meta.title || 'Analytics')
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/(^-|-$)/g, '');
        const todayIso = new Date().toISOString().split('T')[0];
        const fileName = `JHCSC-${safeTitle}-${todayIso}.png`;

        if (offCanvas.toBlob) {
            offCanvas.toBlob(function(blob) {
                if (!blob) {
                    fallbackDownload();
                    return;
                }
                const blobUrl = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.download = fileName;
                a.href = blobUrl;
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                setTimeout(() => URL.revokeObjectURL(blobUrl), 1500);
            }, 'image/png', 1.0);
        } else {
            fallbackDownload();
        }

        function fallbackDownload() {
            const dataUrl = offCanvas.toDataURL('image/png');
            const a = document.createElement('a');
            a.download = fileName;
            a.href = dataUrl;
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
        }
    }

    // ── Right-Side Interactive Control Grid (Doughnut / Pie only) ───────────
    // Multi-column layout matching Canva design: text  [color]  [checkbox]
    function renderDetailSideControls(items, activeTotal) {
        const body  = document.getElementById('detailChartBody');
        const panel = document.getElementById('detailChartSideData');
        if (!body || !panel) return;

        if (!items || !items.length) {
            body.classList.remove('has-side-data');
            panel.innerHTML = '';
            currentCircularItems = [];
            return;
        }

        currentCircularItems = items;
        body.classList.add('has-side-data');

        const total   = items.length;
        const maxRows = 12;

        // Exactly 12 rows per column chunk
        const cols = [];
        for (let i = 0; i < total; i += maxRows) {
            const chunk = items.slice(i, i + maxRows).map((it, offset) => ({
                item: it,
                originalIndex: i + offset
            }));
            cols.push(chunk);
        }

        // Count starts from the RIGHT: Column 0 (items 1..12) is on the far right,
        // and subsequent columns (13..24, 25..36) flow to the left.
        const orderedCols = cols.slice().reverse();

        const colsHtml = orderedCols.map((colItems) => {
            const itemsHtml = colItems.map(({ item: it, originalIndex: idx }) => {
                const isInc = it.included;
                return `
                    <div class="ctrl-grid-item ${isInc ? '' : 'is-excluded'}" id="ctrlItem_${idx}" title="${escapeHtml(it.label)} (${it.value} borrow${it.value === 1 ? '' : 's'})">
                        <span class="ctrl-item-label" title="${escapeHtml(it.label)} (${it.value} borrow${it.value === 1 ? '' : 's'})">${escapeHtml(it.label)}</span>
                        <label class="ctrl-color-label" title="Change color for ${escapeHtml(it.label)}">
                            <span class="ctrl-color-swatch" id="ctrlSwatch_${idx}" style="background-color: ${it.color};"></span>
                            <input type="color"
                                   value="${it.color}"
                                   class="ctrl-color-input"
                                   onchange="onItemColorChange(${idx}, this.value)"
                                   oninput="onItemColorInput(${idx}, this.value)">
                        </label>
                        <input type="checkbox"
                               class="ctrl-checkbox"
                               ${isInc ? 'checked' : ''}
                               onchange="onItemToggleInclude(${idx}, this.checked)"
                               title="Include / exclude ${escapeHtml(it.label)}">
                    </div>
                `;
            }).join('');

            return `<div class="ctrl-grid-col">${itemsHtml}</div>`;
        }).join('');

        panel.innerHTML = `
            <div class="chart-controls-wrapper">
                ${colsHtml}
            </div>
        `;
    }

    // ── Clean Print-Only Legend (No checkboxes/inputs, shows color + name + share) ─
    function renderDetailPrintLegend(items, activeSum, isCircular, isEmptyCircular) {
        const legendEl = document.getElementById('detailPrintLegend');
        if (!legendEl) return;

        if (!isCircular || !items || items.length === 0 || isEmptyCircular) {
            legendEl.innerHTML = '';
            return;
        }

        const activeItems = items.filter(it => it.included);
        if (activeItems.length === 0) {
            legendEl.innerHTML = '';
            return;
        }

        const itemsHtml = activeItems.map(it => {
            const pct = activeSum > 0 ? ((it.value * 100) / activeSum).toFixed(1) + '%' : '0.0%';
            return `
                <div class="print-legend-item">
                    <span class="print-legend-swatch" style="background-color: ${it.color};"></span>
                    <span class="print-legend-label"><strong>${escapeHtml(it.label)}</strong>: ${it.value} (${pct})</span>
                </div>
            `;
        }).join('');

        legendEl.innerHTML = `
            <div class="print-legend-grid">
                ${itemsHtml}
            </div>
        `;
    }

    function onItemColorInput(idx, newColor) {
        const it = currentCircularItems[idx];
        if (!it) return;
        it.color = newColor;

        const swatch = document.getElementById('ctrlSwatch_' + idx);
        if (swatch) swatch.style.backgroundColor = newColor;

        // Live update chart slice color without redrawing
        if (detailChart && detailChart.data && detailChart.data.datasets && detailChart.data.datasets[0]) {
            const ds = detailChart.data.datasets[0];
            const activeIdx = (detailChart.data.labels || []).indexOf(it.label);
            if (activeIdx !== -1 && Array.isArray(ds.backgroundColor)) {
                ds.backgroundColor[activeIdx] = newColor;
                detailChart.update('none');
            }
        }
    }

    function onItemColorChange(idx, newColor) {
        const it = currentCircularItems[idx];
        if (!it) return;
        customItemColors[it.id] = newColor;
        it.color = newColor;
        if (latestDetailData) {
            renderDetailChart(latestDetailData);
        }
    }

    function onItemToggleInclude(idx, isChecked) {
        const it = currentCircularItems[idx];
        if (!it) return;
        if (isChecked) {
            excludedItemKeys.delete(it.id);
        } else {
            excludedItemKeys.add(it.id);
        }
        if (latestDetailData) {
            renderDetailChart(latestDetailData);
        }
    }

    function toggleSelectAllItems(selectAll) {
        if (selectAll) {
            excludedItemKeys.clear();
        } else {
            currentCircularItems.forEach(it => excludedItemKeys.add(it.id));
        }
        if (latestDetailData) {
            renderDetailChart(latestDetailData);
        }
    }

    function resetCustomColors() {
        customItemColors = {};
        if (latestDetailData) {
            renderDetailChart(latestDetailData);
        }
    }

    // ── Build Contextual Filter Bar for Active Diagram ──────────────────────
    function buildDetailFilterBar(key, meta) {
        const bar = document.getElementById('detailFilterBar');
        if (!bar) return;

        const curRange = '30d';
        const todayIso = new Date().toISOString().split('T')[0];

        let html = '';

        // 1. Date Range Filter (+ Specific Date option on #2 Peak Borrowing Hours)
        html += `
            <div class="detail-filter-group">
                <label for="detailRangeSelect">Date Filter:</label>
                <select id="detailRangeSelect" onchange="onDetailRangeChange()">
                    <option value="7d" ${curRange === '7d' ? 'selected' : ''}>Last 7 Days</option>
                    <option value="30d" ${curRange === '30d' ? 'selected' : ''}>Last 30 Days</option>
                    <option value="year" ${curRange === 'year' ? 'selected' : ''}>This Year</option>
                    <option value="all" ${curRange === 'all' ? 'selected' : ''}>All Time</option>
                    ${meta.hasSpecificDateOption ? '<option value="specific_date">📅 Specific Date...</option>' : ''}
                </select>
            </div>
        `;

        if (meta.hasSpecificDateOption) {
            html += `
                <div class="detail-filter-group" id="detailSpecificDateGroup" style="display: none;">
                    <label for="detailSpecificDateInput">Date:</label>
                    <input type="date" id="detailSpecificDateInput" value="${todayIso}" onchange="refreshDetailData()">
                </div>
            `;
        }

        // 2. Campus & Cascading Program Filters (Program grayed out until Campus is selected)
        if (meta.hasCampusProgram || meta.hasCampusOnly) {
            const campusOptions = Object.keys(CAMPUS_COURSES_MAP).map(c =>
                `<option value="${escapeHtml(c)}">${escapeHtml(c)}</option>`
            ).join('');

            html += `
                <div class="detail-filter-group">
                    <label for="detailCampusSelect">Campus:</label>
                    <select id="detailCampusSelect" onchange="onDetailCampusChange()">
                        <option value="">All Campuses</option>
                        ${campusOptions}
                    </select>
                </div>
            `;

            if (meta.hasCampusProgram) {
                html += `
                    <div class="detail-filter-group">
                        <label for="detailProgramSelect">Program:</label>
                        <select id="detailProgramSelect" onchange="refreshDetailData()" disabled>
                            <option value="">All Programs (Select campus first)</option>
                        </select>
                    </div>
                `;
            }
        }

        // 3. Year Level Filter (for #6 Borrower Academic Programs)
        if (meta.hasYearLevel) {
            html += `
                <div class="detail-filter-group">
                    <label for="detailYearLevelSelect">Year Level:</label>
                    <select id="detailYearLevelSelect" onchange="refreshDetailData()">
                        <option value="">All Year Levels</option>
                        <option value="1">1st Year</option>
                        <option value="2">2nd Year</option>
                        <option value="3">3rd Year</option>
                        <option value="4">4th Year</option>
                    </select>
                </div>
            `;
        }

        bar.innerHTML = html;
    }

    function onDetailRangeChange() {
        const rangeEl = document.getElementById('detailRangeSelect');
        const specGrp = document.getElementById('detailSpecificDateGroup');
        if (specGrp && rangeEl) {
            specGrp.style.display = (rangeEl.value === 'specific_date') ? 'inline-flex' : 'none';
        }
        refreshDetailData();
    }

    function onDetailCampusChange() {
        const cEl = document.getElementById('detailCampusSelect');
        const pEl = document.getElementById('detailProgramSelect');
        if (pEl) {
            populateProgramDropdown(cEl, pEl, '');
        }
        refreshDetailData();
    }

    function onDetailChartTypeChange(newType) {
        activeChartType = newType;
        if (latestDetailData) {
            renderDetailChart(latestDetailData);
        } else {
            refreshDetailData();
        }
    }

    async function refreshDetailData() {
        if (!activeDiagramKey) return;

        const reqToken = ++detailRequestToken;
        const rangeEl  = document.getElementById('detailRangeSelect');
        const dateEl   = document.getElementById('detailSpecificDateInput');
        const campEl   = document.getElementById('detailCampusSelect');
        const progEl   = document.getElementById('detailProgramSelect');
        const ylEl     = document.getElementById('detailYearLevelSelect');

        const params = new URLSearchParams({
            ajax:    'analytics',
            diagram: activeDiagramKey
        });
        if (rangeEl) {
            if (rangeEl.value === 'specific_date') {
                params.set('range', 'all');
                if (dateEl && dateEl.value) {
                    params.set('specific_date', dateEl.value);
                }
            } else {
                params.set('range', rangeEl.value);
            }
        }
        if (campEl && campEl.value) params.set('campus', campEl.value);
        if (progEl && !progEl.disabled && progEl.value) params.set('program', progEl.value);
        if (ylEl && ylEl.value) params.set('year_level', ylEl.value);

        // Keep Detail View CSV Export link synchronized with active diagram + filters
        const detailCsvBtn = document.getElementById('exportDetailCsvBtn');
        if (detailCsvBtn) {
            const csvParams = new URLSearchParams(params.toString());
            csvParams.delete('ajax');
            csvParams.set('export', 'diagram_csv');
            csvParams.set('diagram', activeDiagramKey);
            detailCsvBtn.href = 'loans.php?' + csvParams.toString();
        }

        const tbody = document.getElementById('detailTableBody');
        if (tbody) {
            tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:#64748b; padding:1.75rem;">Loading report data...</td></tr>';
        }

        try {
            const data = await fetchJsonWithTimeout('loans.php?' + params.toString(), 15000);
            if (reqToken !== detailRequestToken) return;
            if (data && data.status === 'success') {
                latestDetailData = data;
                renderDetailViewBanner(data);
                renderDetailChart(data);
                renderDetailTable(data);
            } else {
                throw new Error('The server is currently busy. Please try again in a moment.');
            }
        } catch (err) {
            if (reqToken !== detailRequestToken) return;
            console.error('Error fetching detail view data:', err);
            const msg = (err && err.name === 'AbortError')
                ? 'The request took too long because the server is busy. Please try again in a moment.'
                : 'The server is currently busy. Please try again in a moment.';
            if (tbody) {
                tbody.innerHTML = `<tr><td colspan="5" style="text-align:center; color:#b91c1c; padding:1.75rem;">${escapeHtml(msg)} <button type="button" class="btn btn-sm btn-secondary" style="margin-left:0.5rem;" onclick="refreshDetailData()">Try Again</button></td></tr>`;
            }
            if (typeof Toast !== 'undefined' && Toast.warning) {
                Toast.warning(msg);
            }
        }
    }

    // ── Render 2-Year Master's Curriculum Notice Banner (When Relevant) ─────
    function renderDetailViewBanner(data) {
        const banner = document.getElementById('detailMastersBanner');
        if (!banner) return;

        const ylEl = document.getElementById('detailYearLevelSelect');
        const yl   = ylEl ? ylEl.value : '';

        if (activeDiagramKey === 'student_years' && data.isMastersSelected) {
            banner.style.display = 'flex';
            banner.innerHTML = `🎓 <span><strong>2-Year Master's Program Selected (${escapeHtml(data.selectedProgramName)})</strong> — Graduate programs only have <strong>1st Year</strong> and <strong>2nd Year</strong> levels.</span>`;
        } else if (activeDiagramKey === 'student_programs' && (yl === '3' || yl === '4')) {
            banner.style.display = 'flex';
            banner.innerHTML = `🎓 <span><strong>Year ${escapeHtml(yl)} Filter Active</strong> — 2-year Master's programs (<code>MAgDev</code>, <code>MAED</code>, <code>MSERM</code>) only run from 1st to 2nd Year and are marked as <strong>N/A</strong> in the breakdown table below.</span>`;
        } else {
            banner.style.display = 'none';
            banner.innerHTML = '';
        }
    }

    // ── Render Full Interactive Detail Chart (#detailChartCanvas) ───────────
    function renderDetailChart(data) {
        if (detailChart) {
            detailChart.destroy();
            detailChart = null;
        }

        const canvas = document.getElementById('detailChartCanvas');
        if (!canvas || typeof Chart === 'undefined') return;

        const key          = activeDiagramKey;
        const type         = activeChartType || 'bar';
        const isCircular   = (type === 'doughnut' || type === 'pie');
        const isLine       = (type === 'line');
        const isHorizontal = (type === 'horizontalBar');
        const isHourly     = (key === 'peak_hours');

        let rawLabels   = [];
        let rawData     = [];
        let seriesTitle = DIAGRAM_REGISTRY[key]?.title || 'Analytics';

        if (key === 'usage_trend') {
            rawLabels = data.trendLabels || [];
            rawData   = data.trendData || [];
        } else if (key === 'peak_hours') {
            rawLabels = data.hourLabels || [];
            rawData   = data.hourData || [];
        } else if (key === 'campus_distribution') {
            rawLabels = data.campusLabels || [];
            rawData   = data.campusData || [];
        } else if (key === 'gender_distribution') {
            rawLabels = data.genderLabels || [];
            rawData   = data.genderData || [];
        } else if (key === 'borrowed_subjects') {
            // Doughnut/Pie list every subject in the side panel; bar/line keep the top-8 view
            if (isCircular && Array.isArray(data.borrowedSubjectRows) && data.borrowedSubjectRows.length > 0) {
                rawLabels = data.borrowedSubjectRows.map(r => r.name);
                rawData   = data.borrowedSubjectRows.map(r => r.cnt);
            } else {
                rawLabels = data.borrowedSubjectLabels || [];
                rawData   = data.borrowedSubjectData || [];
            }
        } else if (key === 'student_programs') {
            if (isCircular && Array.isArray(data.courseRows) && data.courseRows.length > 0) {
                const validRows = data.courseRows.filter(r => !r.naForSelectedYear);
                rawLabels = validRows.map(r => r.code);
                rawData   = validRows.map(r => r.cnt);
            } else {
                rawLabels = data.courseLabels || [];
                rawData   = data.courseData || [];
            }
        } else if (key === 'student_years') {
            if (isCircular && Array.isArray(data.yearRows) && data.yearRows.length > 0) {
                const validRows = data.yearRows.filter(r => !r.naForMasters);
                rawLabels = validRows.map(r => r.label);
                rawData   = validRows.map(r => r.cnt);
            } else {
                rawLabels = data.yearLabels || [];
                rawData   = data.yearData || [];
            }
        } else if (key === 'favorited_subjects') {
            if (isCircular && Array.isArray(data.favoritedSubjectRows) && data.favoritedSubjectRows.length > 0) {
                rawLabels = data.favoritedSubjectRows.map(r => r.name);
                rawData   = data.favoritedSubjectRows.map(r => r.cnt);
            } else {
                rawLabels = data.favoritedSubjectLabels || [];
                rawData   = data.favoritedSubjectData || [];
            }
        }

        const numData = (rawData || []).map(v => parseFloat(v) || 0);
        const sumData = numData.reduce((a, b) => a + b, 0);
        const maxVal  = Math.max(0, ...numData);
        const yMax    = maxVal <= 3 ? maxVal + 1 : Math.ceil(maxVal * 1.18);

        const campusColorMap = {
            'Main Campus': '#108A43',
            'Pagadian Campus': '#0284c7',
            'Dumingag Campus': '#d97706',
            'Canuto MS Enerio Campus': '#7c3aed',
            'CMSE Campus': '#7c3aed'
        };

        let plotLabels      = rawLabels;
        let plotData        = numData;
        let plotColors      = null;
        let sideItems       = null;
        let activeSum       = sumData;
        let isEmptyCircular = (isCircular && sumData === 0);

        if (isCircular) {
            // Determine default color for every item
            let defaultColors;
            if (key === 'gender_distribution') {
                defaultColors = rawLabels.map(g => sexColorMap[g] || '#94a3b8');
            } else if (key === 'campus_distribution') {
                defaultColors = rawLabels.map((c, i) => campusColorMap[c] || campusColors[i % campusColors.length]);
            } else {
                defaultColors = rawLabels.map((_, i) => extendedPalette[i % extendedPalette.length]);
            }

            // Build sideItems list for every item (including 0s)
            sideItems = rawLabels.map((lbl, i) => {
                const cleanLabel = Array.isArray(lbl) ? lbl.join(' ') : String(lbl);
                const itemId     = cleanLabel;
                const isIncluded = !excludedItemKeys.has(itemId);
                const itemColor  = customItemColors[itemId] || defaultColors[i];
                return {
                    id:       itemId,
                    label:    cleanLabel,
                    value:    numData[i] || 0,
                    color:    itemColor,
                    included: isIncluded
                };
            });

            // Filter active items included by librarian via checkboxes
            const activeItems = sideItems.filter(it => it.included);
            activeSum         = activeItems.reduce((acc, it) => acc + it.value, 0);

            if (activeItems.length === 0) {
                isEmptyCircular = true;
                plotLabels      = ['No items selected'];
                plotData        = [1];
                plotColors      = ['#E2E8F0'];
            } else if (activeSum === 0) {
                isEmptyCircular = true;
                plotLabels      = ['0 records for selected items'];
                plotData        = [1];
                plotColors      = ['#E2E8F0'];
            } else {
                isEmptyCircular = false;
                plotLabels      = activeItems.map(it => it.label);
                plotData        = activeItems.map(it => it.value);
                plotColors      = activeItems.map(it => it.color);
            }
        } else {
            // Non-circular charts (bar, h-bar, line)
            if (key === 'gender_distribution') {
                plotColors = plotLabels.map(g => sexColorMap[g] || '#94a3b8');
            } else if (key === 'campus_distribution') {
                plotColors = plotLabels.map((c, i) => campusColorMap[c] || campusColors[i % campusColors.length]);
            } else if (key === 'borrowed_subjects' || key === 'favorited_subjects' || key === 'student_programs') {
                plotColors = plotLabels.map((_, i) => extendedPalette[i % extendedPalette.length]);
            } else {
                plotColors = '#108A43';
            }
        }

        const isDenseTrend = (key === 'usage_trend' && plotLabels.length > 12 && !isCircular && !isHorizontal);

        const formattedLabels = (isCircular || isHorizontal)
            ? plotLabels
            : (isHourly
                ? formatHourLabels(plotLabels)
                : (isDenseTrend
                    ? plotLabels.map(lbl => (typeof lbl === 'string' && lbl.includes(' ')) ? lbl.trim().split(/\s+/) : lbl)
                    : formatSubjectLabels(plotLabels)));

        const dataset = {
            label: seriesTitle,
            data: plotData
        };

        if (isCircular) {
            dataset.backgroundColor = plotColors;
            dataset.borderWidth     = 2;
            dataset.borderColor     = '#ffffff';
            dataset.hoverOffset     = 6;
        } else if (isLine) {
            const stroke = Array.isArray(plotColors) ? plotColors[0] : (plotColors || '#108A43');
            dataset.borderColor          = stroke;
            dataset.backgroundColor      = stroke + '20';
            dataset.fill                 = true;
            dataset.tension              = 0.35;
            dataset.pointBackgroundColor = stroke;
            dataset.pointRadius          = (ctx) => {
                const val = parseFloat(ctx.dataset.data[ctx.dataIndex]) || 0;
                return val > 0 ? 5 : 2;
            };
        } else {
            dataset.backgroundColor = plotColors;
            dataset.borderRadius    = 5;
            dataset.maxBarThickness = 46;
        }

        // Show / hide the right-side interactive controls BEFORE creating the chart
        renderDetailSideControls(sideItems, activeSum);
        renderDetailPrintLegend(sideItems, activeSum, isCircular, isEmptyCircular);

        detailChart = new Chart(canvas, {
            type: isHorizontal ? 'bar' : type,
            data: {
                labels: formattedLabels,
                datasets: [dataset]
            },
            options: {
                indexAxis: isHorizontal ? 'y' : 'x',
                responsive: true,
                maintainAspectRatio: false,
                cutout: type === 'doughnut' ? '54%' : undefined,
                radius: isCircular ? '88%' : undefined,
                plugins: {
                    legend: { display: false },
                    inlineValueLabels: {
                        display: !isEmptyCircular
                    },
                    tooltip: {
                        enabled: !isEmptyCircular,
                        callbacks: {
                            title(items) {
                                if (!items || !items.length) return '';
                                const idx = items[0].dataIndex;
                                return plotLabels[idx] || items[0].label;
                            },
                            label(context) {
                                const val = parseFloat(context.raw) || 0;
                                if (isCircular) {
                                    const pct = activeSum > 0 ? ((val * 100) / activeSum).toFixed(1) + '%' : '0.0%';
                                    return ` Total: ${val} (${pct})`;
                                }
                                return ` Total: ${val}`;
                            }
                        }
                    }
                },
                scales: isCircular ? {
                    x: { display: false },
                    y: { display: false }
                } : (isHorizontal ? {
                    x: {
                        beginAtZero: true,
                        max: yMax,
                        grid: { color: '#f1f5f9', drawBorder: false },
                        ticks: { font: { size: 11 }, color: '#64748b', precision: 0 }
                    },
                    y: {
                        grid: { display: false },
                        ticks: {
                            font: { size: plotLabels.length > 16 ? 9.5 : 11, weight: '600' },
                            color: '#475569',
                            autoSkip: false
                        }
                    }
                } : {
                    x: {
                        grid: { display: false },
                        ticks: {
                            font: { size: isDenseTrend ? 9.5 : (isHourly ? 10 : 11), weight: '600' },
                            color: '#475569',
                            maxRotation: 0,
                            minRotation: 0,
                            autoSkip: false,
                            padding: 6
                        }
                    },
                    y: {
                        beginAtZero: true,
                        max: yMax,
                        grid: { color: '#f1f5f9', drawBorder: false },
                        ticks: { font: { size: 11 }, color: '#64748b', precision: 0 }
                    }
                })
            }
        });
    }

    // ── Render Complete Data Breakdown Table (#detailDataTable) ─────────────
    function renderShareBar(pctStr, color = '#108A43') {
        return `
            <span class="share-bar-wrap">
                <span class="share-bar-track">
                    <span class="share-bar-fill" style="width:${pctStr}; background:${color};"></span>
                </span>
                <span style="font-weight:600; font-size:0.82rem; color:#334155;">${pctStr}</span>
            </span>
        `;
    }

    function renderDetailTable(data) {
        const thead   = document.getElementById('detailTableHead');
        const tbody   = document.getElementById('detailTableBody');
        const titleEl = document.getElementById('detailTableTitle');
        const subEl   = document.getElementById('detailTableSubtitle');
        if (!thead || !tbody) return;

        function getItemColorBadge(label) {
            if (!detailChart || !detailChart.config) return '';
            const isCircular = (detailChart.config.type === 'doughnut' || detailChart.config.type === 'pie');
            if (!isCircular) return '';
            const item = (currentCircularItems || []).find(it => it.label === label);
            if (!item || !item.color) return '';
            return `<span style="display:inline-block; width:10px; height:10px; border-radius:3px; background-color:${item.color}; margin-right:6px; vertical-align:middle; border:1px solid rgba(0,0,0,0.2); -webkit-print-color-adjust:exact; print-color-adjust:exact;"></span>`;
        }

        const key = activeDiagramKey;

        if (key === 'usage_trend') {
            titleEl.textContent = 'Borrowing Usage Trend Breakdown';
            subEl.textContent   = 'Period-by-period total digital borrows, unique student borrowers, and share percentage';
            thead.innerHTML = `
                <tr>
                    <th>Date / Period</th>
                    <th>Total Borrows</th>
                    <th>Unique Borrowers</th>
                    <th>Share (%)</th>
                </tr>
            `;
            const labels = data.trendLabels || [];
            const totals = data.trendData || [];
            const uniqs  = data.trendUnique || [];
            const grand  = totals.reduce((a, b) => a + b, 0);

            tbody.innerHTML = labels.map((lbl, i) => {
                const cnt = totals[i] || 0;
                const u   = uniqs[i] || 0;
                const pct = grand > 0 ? ((cnt * 100) / grand).toFixed(1) + '%' : '0.0%';
                return `
                    <tr>
                        <td style="font-weight:700; color:#1e293b;">${getItemColorBadge(lbl)}${escapeHtml(lbl)}</td>
                        <td style="font-weight:700; color:#108A43;">${cnt}</td>
                        <td style="color:#475569; font-weight:600;">${u}</td>
                        <td>${renderShareBar(pct, '#108A43')}</td>
                    </tr>
                `;
            }).join('') + `
                <tr style="background:#f8fafc; font-weight:800; border-top:2px solid #e2e8f0;">
                    <td>Total Period Volume</td>
                    <td style="color:#108A43;">${grand}</td>
                    <td>—</td>
                    <td>100.0%</td>
                </tr>
            `;

        } else if (key === 'peak_hours') {
            const specDate = data.filters?.specificDate || '';
            titleEl.textContent = specDate
                ? `Hourly Borrowing Breakdown (${specDate})`
                : 'Peak Borrowing Hours Breakdown (6:00 AM – 9:00 PM)';
            subEl.textContent = 'Hourly digital loan distribution, load percentages, and peak activity status';
            thead.innerHTML = `
                <tr>
                    <th>Operating Hour Slot</th>
                    <th>Total Borrows</th>
                    <th>Unique Borrowers</th>
                    <th>Hourly Load (%)</th>
                    <th>Activity Intensity</th>
                </tr>
            `;
            const labels = data.hourLabels || [];
            const hours  = data.hourData || [];
            const uniqs  = data.hourUnique || [];
            const grand  = hours.reduce((a, b) => a + b, 0);
            const maxVal = Math.max(0, ...hours);

            tbody.innerHTML = labels.map((lbl, i) => {
                const cnt = hours[i] || 0;
                const u   = uniqs[i] || 0;
                const pct = grand > 0 ? ((cnt * 100) / grand).toFixed(1) + '%' : '0.0%';

                let badge = '<span style="display:inline-flex; padding:2px 8px; border-radius:6px; font-size:0.75rem; font-weight:600; background:#f1f5f9; color:#64748b;">Light</span>';
                if (cnt > 0 && cnt === maxVal) {
                    badge = '<span style="display:inline-flex; padding:2px 8px; border-radius:6px; font-size:0.75rem; font-weight:700; background:#fee2e2; color:#dc2626; border:1px solid #fca5a5;">🔥 Peak Hour</span>';
                } else if (cnt >= maxVal * 0.6 && cnt > 0) {
                    badge = '<span style="display:inline-flex; padding:2px 8px; border-radius:6px; font-size:0.75rem; font-weight:600; background:#fef3c7; color:#d97706; border:1px solid #fde68a;">Moderate</span>';
                }

                return `
                    <tr>
                        <td style="font-weight:700; color:#1e293b;">${getItemColorBadge(lbl)}${escapeHtml(lbl)}</td>
                        <td style="font-weight:700; color:#108A43;">${cnt}</td>
                        <td style="font-weight:600; color:#475569;">${u}</td>
                        <td>${renderShareBar(pct, '#108A43')}</td>
                        <td>${badge}</td>
                    </tr>
                `;
            }).join('') + `
                <tr style="background:#f8fafc; font-weight:800; border-top:2px solid #e2e8f0;">
                    <td>Total Hourly Volume</td>
                    <td style="color:#108A43;">${grand}</td>
                    <td>—</td>
                    <td>100.0%</td>
                    <td>—</td>
                </tr>
            `;

        } else if (key === 'campus_distribution') {
            titleEl.textContent = 'Campus Borrowing Distribution Breakdown';
            subEl.textContent   = 'Comparison across all 4 official JHCSC campuses';
            thead.innerHTML = `
                <tr>
                    <th>JHCSC Campus</th>
                    <th>Total Borrows</th>
                    <th>Unique Borrowers</th>
                    <th>Percentage Share (%)</th>
                </tr>
            `;
            const labels = data.campusLabels || [];
            const counts = data.campusData || [];
            const uniqs  = data.campusUnique || [];
            const grand  = counts.reduce((a, b) => a + b, 0);

            tbody.innerHTML = labels.map((lbl, i) => {
                const cnt = counts[i] || 0;
                const u   = uniqs[i] || 0;
                const pct = grand > 0 ? ((cnt * 100) / grand).toFixed(1) + '%' : '0.0%';
                return `
                    <tr>
                        <td style="font-weight:700; color:#1e293b;">${getItemColorBadge(lbl)}${escapeHtml(lbl)}</td>
                        <td style="font-weight:700; color:#108A43;">${cnt}</td>
                        <td style="font-weight:600; color:#475569;">${u}</td>
                        <td>${renderShareBar(pct, campusColors[i % campusColors.length])}</td>
                    </tr>
                `;
            }).join('') + `
                <tr style="background:#f8fafc; font-weight:800; border-top:2px solid #e2e8f0;">
                    <td>System-Wide Total</td>
                    <td style="color:#108A43;">${grand}</td>
                    <td>—</td>
                    <td>100.0%</td>
                </tr>
            `;

        } else if (key === 'gender_distribution') {
            titleEl.textContent = 'Sex Distribution (GAD) Breakdown';
            subEl.textContent   = 'Gender and Development (Male vs. Female) borrowing metrics';
            thead.innerHTML = `
                <tr>
                    <th>Gender</th>
                    <th>Total Borrows</th>
                    <th>Unique Borrowers</th>
                    <th>Percentage Share (%)</th>
                </tr>
            `;
            const labels = data.genderLabels || [];
            const counts = data.genderData || [];
            const uniqs  = data.genderUnique || [];
            const grand  = counts.reduce((a, b) => a + b, 0);

            tbody.innerHTML = labels.map((lbl, i) => {
                const cnt   = counts[i] || 0;
                const u     = uniqs[i] || 0;
                const pct   = grand > 0 ? ((cnt * 100) / grand).toFixed(1) + '%' : '0.0%';
                const color = sexColorMap[lbl] || '#94a3b8';
                return `
                    <tr>
                        <td style="font-weight:700; color:#1e293b;">
                            ${getItemColorBadge(lbl) || `<span style="display:inline-block; width:9px; height:9px; border-radius:50%; background:${color}; margin-right:8px; -webkit-print-color-adjust:exact; print-color-adjust:exact;"></span>`}
                            ${escapeHtml(lbl)}
                        </td>
                        <td style="font-weight:700; color:#108A43;">${cnt}</td>
                        <td style="font-weight:600; color:#475569;">${u}</td>
                        <td>${renderShareBar(pct, color)}</td>
                    </tr>
                `;
            }).join('') + `
                <tr style="background:#f8fafc; font-weight:800; border-top:2px solid #e2e8f0;">
                    <td>Total GAD Recorded Borrows</td>
                    <td style="color:#108A43;">${grand}</td>
                    <td>—</td>
                    <td>100.0%</td>
                </tr>
            `;

        } else if (key === 'borrowed_subjects') {
            titleEl.textContent = 'Most Borrowed Subjects Breakdown';
            subEl.textContent   = 'Book subjects ranked strictly by digital borrowing volume';
            thead.innerHTML = `
                <tr>
                    <th>Subject Name</th>
                    <th>Total Borrows</th>
                    <th>Unique Borrowers</th>
                    <th>Percentage Share (%)</th>
                </tr>
            `;
            const rows  = data.borrowedSubjectRows || [];
            const grand = rows.reduce((a, r) => a + (Number(r.cnt) || 0), 0);

            tbody.innerHTML = rows.map((r, i) => {
                const cnt = Number(r.cnt) || 0;
                const u   = Number(r.uniq) || 0;
                const pct = grand > 0 ? ((cnt * 100) / grand).toFixed(1) + '%' : '0.0%';
                return `
                    <tr>
                        <td style="font-weight:700; color:#1e293b;">${getItemColorBadge(r.name)}${escapeHtml(r.name)}</td>
                        <td style="font-weight:700; color:#108A43;">${cnt}</td>
                        <td style="font-weight:600; color:#475569;">${u}</td>
                        <td>${renderShareBar(pct, vibrantPalette[i % vibrantPalette.length])}</td>
                    </tr>
                `;
            }).join('') + `
                <tr style="background:#f8fafc; font-weight:800; border-top:2px solid #e2e8f0;">
                    <td>Total Subject Borrows</td>
                    <td style="color:#108A43;">${grand}</td>
                    <td>—</td>
                    <td>100.0%</td>
                </tr>
            `;

        } else if (key === 'student_programs') {
            titleEl.textContent = 'Borrower Academic Programs Breakdown';
            subEl.textContent   = 'Borrowing distribution across official JHCSC degree programs';
            thead.innerHTML = `
                <tr>
                    <th>Program Code</th>
                    <th>Program Full Name</th>
                    <th>Total Borrows</th>
                    <th>Unique Borrowers</th>
                    <th>Percentage Share (%)</th>
                </tr>
            `;
            const rows  = data.courseRows || [];
            const grand = rows.reduce((a, r) => a + (r.naForSelectedYear ? 0 : (Number(r.cnt) || 0)), 0);

            tbody.innerHTML = rows.map((r, i) => {
                if (r.naForSelectedYear) {
                    return `
                        <tr style="background:#f8fafc;">
                            <td style="font-weight:800; color:#64748b;">${escapeHtml(r.code)}</td>
                            <td style="font-weight:600; color:#64748b;">${escapeHtml(r.name)}</td>
                            <td colspan="3">
                                <span class="na-program-badge">🎓 N/A — 2-Year Master's Program (1st–2nd Yr only)</span>
                            </td>
                        </tr>
                    `;
                }
                const cnt   = Number(r.cnt) || 0;
                const u     = Number(r.uniq) || 0;
                const pct   = grand > 0 ? ((cnt * 100) / grand).toFixed(1) + '%' : '0.0%';
                const color = vibrantPalette[i % vibrantPalette.length];
                return `
                    <tr>
                        <td style="font-weight:800; color:${color};">${getItemColorBadge(r.course || r.code)}${escapeHtml(r.code)}</td>
                        <td style="font-weight:600; color:#1e293b;">
                            ${escapeHtml(r.name)}
                            ${r.isMasters ? '<span class="badge badge-blue" style="margin-left:6px; font-size:0.7rem;">2-Yr Master\'s</span>' : ''}
                        </td>
                        <td style="font-weight:700; color:#108A43;">${cnt}</td>
                        <td style="font-weight:600; color:#475569;">${u}</td>
                        <td>${renderShareBar(pct, color)}</td>
                    </tr>
                `;
            }).join('') + `
                <tr style="background:#f8fafc; font-weight:800; border-top:2px solid #e2e8f0;">
                    <td colspan="2">Total Program Borrows</td>
                    <td style="color:#108A43;">${grand}</td>
                    <td>—</td>
                    <td>100.0%</td>
                </tr>
            `;

        } else if (key === 'student_years') {
            titleEl.textContent = 'Borrower Year Level Distribution Breakdown';
            subEl.textContent   = 'Borrowing distribution across student year levels (1st Year – 4th Year)';
            thead.innerHTML = `
                <tr>
                    <th>Year Level</th>
                    <th>Total Borrows</th>
                    <th>Unique Borrowers</th>
                    <th>Percentage Share (%)</th>
                </tr>
            `;
            const rows  = data.yearRows || [];
            const grand = rows.reduce((a, r) => a + (r.naForMasters ? 0 : (Number(r.cnt) || 0)), 0);

            tbody.innerHTML = rows.map(r => {
                if (r.naForMasters) {
                    return `
                        <tr style="background:#f8fafc;">
                            <td style="font-weight:700; color:#64748b;">${escapeHtml(r.label)}</td>
                            <td colspan="3">
                                <span class="na-program-badge">🎓 N/A — 2-Year Master's Program (1st &amp; 2nd Year Only)</span>
                            </td>
                        </tr>
                    `;
                }
                const cnt = Number(r.cnt) || 0;
                const u   = Number(r.uniq) || 0;
                const pct = grand > 0 ? ((cnt * 100) / grand).toFixed(1) + '%' : '0.0%';
                return `
                    <tr>
                        <td style="font-weight:700; color:#1e293b;">${getItemColorBadge(r.label)}${escapeHtml(r.label)}</td>
                        <td style="font-weight:700; color:#108A43;">${cnt}</td>
                        <td style="font-weight:600; color:#475569;">${u}</td>
                        <td>${renderShareBar(pct, '#108A43')}</td>
                    </tr>
                `;
            }).join('') + `
                <tr style="background:#f8fafc; font-weight:800; border-top:2px solid #e2e8f0;">
                    <td>Total Year-Level Borrows</td>
                    <td style="color:#108A43;">${grand}</td>
                    <td>—</td>
                    <td>100.0%</td>
                </tr>
            `;

        } else if (key === 'favorited_subjects') {
            titleEl.textContent = 'Student Favorites by Subject Breakdown';
            subEl.textContent   = 'Book subjects ranked strictly by student wishlist saves';
            thead.innerHTML = `
                <tr>
                    <th>Subject Name</th>
                    <th>Saved Favorites</th>
                    <th>Unique Students</th>
                    <th>Percentage Share (%)</th>
                </tr>
            `;
            const rows  = data.favoritedSubjectRows || [];
            const grand = rows.reduce((a, r) => a + (Number(r.cnt) || 0), 0);

            tbody.innerHTML = rows.map((r, i) => {
                const cnt = Number(r.cnt) || 0;
                const u   = Number(r.uniq) || 0;
                const pct = grand > 0 ? ((cnt * 100) / grand).toFixed(1) + '%' : '0.0%';
                return `
                    <tr>
                        <td style="font-weight:700; color:#1e293b;">${getItemColorBadge(r.name)}${escapeHtml(r.name)}</td>
                        <td style="font-weight:700; color:#db2777;">&hearts; ${cnt}</td>
                        <td style="font-weight:600; color:#475569;">${u}</td>
                        <td>${renderShareBar(pct, vibrantPalette[i % vibrantPalette.length])}</td>
                    </tr>
                `;
            }).join('') + `
                <tr style="background:#f8fafc; font-weight:800; border-top:2px solid #e2e8f0;">
                    <td>Total Saved Favorites</td>
                    <td style="color:#db2777;">&hearts; ${grand}</td>
                    <td>—</td>
                    <td>100.0%</td>
                </tr>
            `;
        }
    }

    // ── Print Layout Preparation & Restoration (Prevents Canvas Overflow) ───
    function updatePrintScopeBanner() {
        const banner = document.getElementById('printScopeSummary');
        if (!banner) return;

        const nowLabel = new Date().toLocaleString('en-US', {
            month: 'long',
            day: 'numeric',
            year: 'numeric',
            hour: 'numeric',
            minute: '2-digit'
        });

        if (activeDiagramKey && DIAGRAM_REGISTRY[activeDiagramKey]) {
            const rangeEl = document.getElementById('detailRangeSelect');
            const dateEl  = document.getElementById('detailSpecificDateInput');
            const campEl  = document.getElementById('detailCampusSelect');
            const progEl  = document.getElementById('detailProgramSelect');
            const ylEl    = document.getElementById('detailYearLevelSelect');

            let periodLabel = RANGE_LABELS['30d'] || 'Last 30 Days';
            if (rangeEl) {
                if (rangeEl.value === 'specific_date' && dateEl && dateEl.value) {
                    periodLabel = `Specific Date (${dateEl.value})`;
                } else {
                    periodLabel = RANGE_LABELS[rangeEl.value] || 'Last 30 Days';
                }
            }

            const parts = [
                `Diagram: <strong>${escapeHtml(DIAGRAM_REGISTRY[activeDiagramKey].title)}</strong>`,
                `Period: <strong>${escapeHtml(periodLabel)}</strong>`
            ];
            if (campEl && campEl.value) {
                parts.push(`Campus: <strong>${escapeHtml(campEl.value)}</strong>`);
            }
            if (progEl && !progEl.disabled && progEl.value) {
                parts.push(`Program: <strong>${escapeHtml(progEl.value)}</strong>`);
            }
            if (ylEl && ylEl.value) {
                parts.push(`Year Level: <strong>Year ${escapeHtml(ylEl.value)}</strong>`);
            }
            parts.push(`Generated: ${escapeHtml(nowLabel)}`);
            banner.innerHTML = parts.join(' &bull; ');
        } else if (activeMainTab === 'leaderboards') {
            const periodLabel = RANGE_LABELS[leaderboardState.range] || 'Last 30 Days';
            const lbTitle     = document.getElementById('leaderboardPanelTitle')?.textContent || 'Library Leaderboards';
            banner.innerHTML  = `Report: <strong>${escapeHtml(lbTitle)}</strong> &bull; Period: <strong>${escapeHtml(periodLabel)}</strong> &bull; Generated: ${escapeHtml(nowLabel)}`;
        } else {
            banner.innerHTML = `Generated: ${escapeHtml(nowLabel)}`;
        }
    }

    function prepareChartsForPrint() {
        updatePrintScopeBanner();

        // Resize the active detail view chart to fit full-width A4/Letter print panel
        if (detailChart) {
            try {
                detailChart.resize(640, 280);
                detailChart.update('none');
            } catch (e) {}
        }
    }

    function restoreChartsAfterPrint() {
        if (detailChart) {
            try {
                detailChart.resize();
                detailChart.update('none');
            } catch (e) {}
        }
    }

    function triggerPrintReport() {
        prepareChartsForPrint();
        setTimeout(() => {
            window.print();
        }, 60);
    }

    window.addEventListener('beforeprint', prepareChartsForPrint);
    window.addEventListener('afterprint', restoreChartsAfterPrint);

    // ── Boot On-Demand Cards & Deep-Link Handlers on DOM Ready ──────────────
    document.addEventListener('DOMContentLoaded', function () {
        if (leaderboardData) {
            renderLeaderboardPanel(leaderboardData);
        }

        document.querySelectorAll('.diagram-card').forEach(card => {
            const openCard = () => {
                const key = card.getAttribute('data-diagram');
                if (key) openDiagramDetail(key);
            };
            card.addEventListener('click', openCard);
            card.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    openCard();
                }
            });
        });

        const urlParams  = new URLSearchParams(window.location.search);
        const reqDiagram = urlParams.get('diagram');
        if (reqDiagram && DIAGRAM_REGISTRY[reqDiagram]) {
            switchMainTab('analytics');
            openDiagramDetail(reqDiagram);
        }
    });
</script>
</body>
</html>
