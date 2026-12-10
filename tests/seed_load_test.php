<?php
/**
 * tests/seed_load_test.php — Isolated Pagadian Campus Load & Stress Test Seeder
 *
 * Usage:
 *   php tests/seed_load_test.php --level=1              (Seeds Level 1: 5,000 DB rows + 776 NAS PDFs on Mini PC NAS)
 *   php tests/seed_load_test.php --level=5              (Seeds Level 5: 455,723 DB rows + 1,424 NAS PDFs on Mini PC NAS)
 *   php tests/seed_load_test.php --level=5 --db-only    (Fast DB-only reset between runs of the same level)
 *   php tests/seed_load_test.php --disable              (Turns off test mode & restores live `nas` DB + live NAS)
 *   php tests/seed_load_test.php --status               (Prints current test mode & `nas_test` row counts)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

ini_set('memory_limit', '512M');
date_default_timezone_set('Asia/Manila');

$projectRoot  = str_replace('\\', '/', dirname(__DIR__));
$cacheDir     = $projectRoot . '/cache';
$testModeFile = $cacheDir . '/.test_mode.json';
$dataDir      = $projectRoot . '/tests/data';

if (!is_dir($cacheDir)) {
    mkdir($cacheDir, 0777, true);
}
if (!is_dir($dataDir)) {
    mkdir($dataDir, 0777, true);
}

$levels = [
    1 => ['total' => 5000,   'books' => 776,  'students' => 400,  'loans' => 2300,   'logs' => 2070,   'favs' => 230],
    2 => ['total' => 25000,  'books' => 900,  'students' => 1000, 'loans' => 12000,  'logs' => 10800,  'favs' => 1200],
    3 => ['total' => 100000, 'books' => 1050, 'students' => 1800, 'loans' => 49000,  'logs' => 44100,  'favs' => 5100],
    4 => ['total' => 250000, 'books' => 1250, 'students' => 2700, 'loans' => 123000, 'logs' => 110700, 'favs' => 13600],
    5 => ['total' => 455723, 'books' => 1424, 'students' => 3639, 'loans' => 224532, 'logs' => 202079, 'favs' => 25473],
];

$opts = getopt('', ['level::', 'disable', 'status', 'db-only', 'local-smoke::']);

if (isset($opts['disable'])) {
    if (is_file($testModeFile)) {
        @unlink($testModeFile);
    }
    echo "\n============================================================\n";
    echo " TEST MODE DISABLED\n";
    echo " Live database (`nas`) and live NAS storage are now active.\n";
    echo "============================================================\n";
    exit(0);
}

function resolveMiniPcHostForSeeder(): ?string {
    $cacheFile = rtrim(sys_get_temp_dir(), '/\\') . '/jhcsc_nas_host_ip.cache';
    $candidates = [];
    if (is_file($cacheFile)) {
        $c = trim((string) @file_get_contents($cacheFile));
        if (filter_var($c, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $candidates[] = $c;
        }
    }
    $resolved = @gethostbyname('jhcsc-elib.local');
    if (filter_var($resolved, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $resolved !== 'jhcsc-elib.local') {
        $candidates[] = $resolved;
    }
    // Fallback 1: Windows mDNS ping (`jhcsc-elib.local`)
    $pingOut = (string) @shell_exec('ping -4 -n 1 -w 600 jhcsc-elib.local 2>&1');
    if (preg_match('/\[(\d{1,3}(?:\.\d{1,3}){3})\]/', $pingOut, $pm)) {
        if (filter_var($pm[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $candidates[] = $pm[1];
        }
    }
    // Fallback 2: Check Windows ARP table for OORTO Mini PC Gigabit MAC (00-f1-f3-b4-2e-21)
    $arpOut = (string) @shell_exec('arp -a 2>&1');
    if (preg_match('/(\d{1,3}(?:\.\d{1,3}){3})\s+00-f1-f3-b4-2e-21/i', $arpOut, $am)) {
        if (filter_var($am[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $candidates[] = $am[1];
        }
    }
    $candidates[] = '192.168.254.112';

    foreach (array_unique($candidates) as $ip) {
        $sock = @fsockopen($ip, 445, $e1, $e2, 0.50);
        if ($sock !== false) {
            fclose($sock);
            @file_put_contents($cacheFile, $ip);
            return $ip;
        }
    }

    // Fallback 3: Fast 0.8s parallel subnet scan on port 445 (works even if Windows Firewall blocks mDNS on Public Wi-Fi)
    $psCmd = 'powershell -NoProfile -Command "'
        . '$self = (Get-NetIPAddress -AddressFamily IPv4 | Where-Object { $_.IPAddress -match \'^(192\.168\.|10\.|172\.(1[6-9]|2[0-9]|3[0-1])\.)\' } | Select-Object -First 1).IPAddress; '
        . 'if ($self) { '
        . '  $prefix = ($self -split \'\.\')[0..2] -join \'.\'; '
        . '  $tasks = @(); '
        . '  1..254 | Where-Object { \"$prefix.$_\" -ne $self } | ForEach-Object { '
        . '    $ip = \"$prefix.$_\"; '
        . '    $tc = New-Object System.Net.Sockets.TcpClient; '
        . '    $tasks += [PSCustomObject]@{ IP = $ip; Client = $tc; Task = $tc.ConnectAsync($ip, 445) } '
        . '  }; '
        . '  Start-Sleep -Milliseconds 700; '
        . '  foreach ($t in $tasks) { if ($t.Task.Status -eq \'RanToCompletion\' -and $t.Client.Connected) { Write-Output $t.IP }; $t.Client.Dispose() } '
        . '}"';
    $scanOut = trim((string) @shell_exec($psCmd));
    if ($scanOut !== '') {
        foreach (preg_split('/\r?\n/', $scanOut) as $foundIp) {
            $foundIp = trim($foundIp);
            if (filter_var($foundIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                @file_put_contents($cacheFile, $foundIp);
                return $foundIp;
            }
        }
    }

    return null;
}

if (isset($opts['status'])) {
    $active = is_file($testModeFile);
    echo "Test Mode Active: " . ($active ? 'YES' : 'NO') . "\n";
    if ($active) {
        echo "Config: " . trim((string) file_get_contents($testModeFile)) . "\n";
    }
    try {
        $pdo = new PDO('mysql:host=127.0.0.1;dbname=nas_test;charset=utf8mb4', 'root', '');
        foreach (['students', 'librarians', 'ebook_loans', 'reading_logs', 'student_favorites'] as $tbl) {
            $cnt = (int) $pdo->query("SELECT COUNT(*) FROM `$tbl`")->fetchColumn();
            echo sprintf("  %-20s : %s\n", $tbl, number_format($cnt));
        }
    } catch (Throwable $e) {
        echo "  nas_test DB not created yet.\n";
    }
    exit(0);
}

$level = isset($opts['level']) ? (int) $opts['level'] : 0;
if (!isset($levels[$level])) {
    fwrite(STDERR, "Usage: php tests/seed_load_test.php --level=[1|2|3|4|5] [--db-only] | --disable | --status\n");
    exit(1);
}

$cfg    = $levels[$level];
$dbOnly = isset($opts['db-only']);
$t0     = microtime(true);

// 1. Resolve target NAS test folder (Physical Mini PC NAS `_load_test` or `--local-smoke`)
$nasOverride = '';
if (array_key_exists('local-smoke', $opts)) {
    $nasOverride = is_string($opts['local-smoke']) && $opts['local-smoke'] !== ''
        ? str_replace('\\', '/', $opts['local-smoke'])
        : $cacheDir . '/_smoke_nas';
    $targetNasDir = $nasOverride;
} else {
    $nasIp = resolveMiniPcHostForSeeder();
    if ($nasIp === null) {
        fwrite(STDERR, "\n[ERROR] Could not reach the Mini PC NAS (`jhcsc-elib.local` on SMB port 445).\n");
        fwrite(STDERR, "Make sure your laptop and the OORTO Mini PC NAS are connected to your portable router first!\n\n");
        exit(2);
    }
    $uncShare = '\\\\' . $nasIp . '\\nas_storage';
    if (!is_dir('//' . $nasIp . '/nas_storage')) {
        @shell_exec(sprintf('net use "%s" "1234" "/user:nas" /persistent:yes 2>&1', $uncShare));
        clearstatcache();
    }
    $targetNasDir = '//' . $nasIp . '/nas_storage/_load_test';
}

if (!is_dir($targetNasDir) && !@mkdir($targetNasDir, 0777, true)) {
    fwrite(STDERR, "[ERROR] Failed creating NAS test folder: {$targetNasDir}\n");
    exit(3);
}
if (!is_dir($targetNasDir . '/_archived')) {
    @mkdir($targetNasDir . '/_archived', 0777, true);
}

// Activate isolated `.test_mode.json`
file_put_contents(
    $testModeFile,
    json_encode([
        'enabled'      => true,
        'level'        => $level,
        'db_name'      => 'nas_test',
        'nas_subdir'   => '_load_test',
        'nas_path'     => $targetNasDir,
        'nas_override' => $nasOverride,
        'updated_at'   => date('c'),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
);

// 2. Subject & Book Catalog Generator (6 Pagadian Programs, 12 Subjects)
$pagadianSubjects = [
    ['code' => 'IT101',  'subject' => 'Data Structures and Algorithms',          'kw' => 'Data',        'tags' => 'Data, Algorithms, Programming, BSIT'],
    ['code' => 'IT105',  'subject' => 'Integrative Programming and Technologies','kw' => 'Programming', 'tags' => 'Programming, Web Systems, APIs, BSIT'],
    ['code' => 'NUR101', 'subject' => 'Fundamentals of Nursing Practice',        'kw' => 'Nursing',     'tags' => 'Nursing, Patient Care, Clinical, BSN'],
    ['code' => 'NUR204', 'subject' => 'Maternal and Child Health Nursing',       'kw' => 'Nursing',     'tags' => 'Nursing, Maternal Health, Pediatrics, BSN'],
    ['code' => 'HM101',  'subject' => 'Hospitality Operations and Management',   'kw' => 'Hospitality', 'tags' => 'Hospitality, Hotel Management, Service, BSHM'],
    ['code' => 'HM202',  'subject' => 'Food Service and Culinary Management',    'kw' => 'Management',  'tags' => 'Management, Culinary, Food Safety, BSHM'],
    ['code' => 'TM101',  'subject' => 'Sustainable Tourism Planning',            'kw' => 'Tourism',     'tags' => 'Tourism, Destination Planning, Eco-Tourism, BSTM'],
    ['code' => 'TM203',  'subject' => 'Travel and Tour Operations Management',   'kw' => 'Tourism',     'tags' => 'Tourism, Travel Operations, Airlines, BSTM'],
    ['code' => 'ENT101', 'subject' => 'Entrepreneurial Finance and Data Analysis','kw' => 'Data',       'tags' => 'Data, Finance, Accounting, BSEntrep'],
    ['code' => 'ENT202', 'subject' => 'Small Business Operations Management',    'kw' => 'Management',  'tags' => 'Management, Entrepreneurship, Marketing, BSEntrep'],
    ['code' => 'JD101',  'subject' => 'Constitutional Law of the Philippines',   'kw' => 'Law',         'tags' => 'Law, Jurisprudence, Constitution, JD'],
    ['code' => 'JD205',  'subject' => 'Civil Law Obligations and Contracts',     'kw' => 'Law',         'tags' => 'Law, Civil Code, Contracts, JD'],
];

$authors = [
    'Maria Lourdes Santos', 'Jose Rizalino Reyes', 'Elena Cruz-Mendoza', 'Carlos Miguel Villanueva',
    'Patricia Anne Navarro', 'Roberto Luis Bautista', 'Angela Mae Soriano', 'Daniel Joseph Aquino',
];
$publishers = [
    'Rex Book Store, Manila', 'C & E Publishing, Quezon City', 'Anvil Publishing, Mandaluyong',
    'UP Press, Diliman', 'Mindshapers Co., Manila', 'JHCSC Academic Press, Pagadian City',
];

function pdfEscapeLiteral(string $s): string {
    return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $s);
}

/**
 * Build a valid ~73 KB ISO 32000-1 PDF with exact byte-offset xref and embedded `/Info` metadata
 * so both `getNasBookByCode()` (live metadata reader) and `stream.php` (64 KB HTTP 206 byte range) succeed cleanly.
 */
function buildValidTestPdf(array $meta, string $paddingBlock): string {
    $titleEsc = pdfEscapeLiteral($meta['title']);
    $authEsc  = pdfEscapeLiteral($meta['author']);
    $subjEsc  = pdfEscapeLiteral($meta['subject']);

    $streamBody = "BT\n/F1 16 Tf\n54 720 Td\n({$titleEsc}) Tj\n0 -24 Td\n/F1 12 Tf\n(Author: {$authEsc}) Tj\n0 -18 Td\n(Subject: {$subjEsc}) Tj\nET\n"
        . $paddingBlock;
    $streamLen = strlen($streamBody);

    $infoDict = '<<'
        . '/Title(' . pdfEscapeLiteral($meta['title']) . ')'
        . '/Author(' . pdfEscapeLiteral($meta['author']) . ')'
        . '/Subject(' . pdfEscapeLiteral($meta['description']) . ')'
        . '/Keywords(' . pdfEscapeLiteral($meta['tags']) . ')'
        . '/JHCSCSubject(' . pdfEscapeLiteral($meta['subject']) . ')'
        . '/Publisher(' . pdfEscapeLiteral($meta['publisher']) . ')'
        . '/YearPublishedEdition(' . pdfEscapeLiteral($meta['year_published_edition']) . ')'
        . '/Language(' . pdfEscapeLiteral($meta['language']) . ')'
        . '/ISBN(' . pdfEscapeLiteral($meta['isbn']) . ')'
        . '/Producer(JHCSC E-Books Pagadian Test Seeder)'
        . '>>';

    $objs = [
        1 => "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
        2 => "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
        3 => "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>\nendobj\n",
        4 => "4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n",
        5 => "5 0 obj\n<< /Length {$streamLen} >>\nstream\n{$streamBody}\nendstream\nendobj\n",
        6 => "6 0 obj\n{$infoDict}\nendobj\n",
    ];

    $pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [];
    foreach ($objs as $num => $body) {
        $offsets[$num] = strlen($pdf);
        $pdf .= $body;
    }

    $xrefOffset = strlen($pdf);
    $pdf .= "xref\n0 7\n0000000000 65535 f \n";
    for ($i = 1; $i <= 6; $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<< /Size 7 /Root 1 0 R /Info 6 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";
    return $pdf;
}

$targetBooks = $cfg['books'];
$bookCodes   = [];
$bookCsvRows = ["book_code,search_term"];

// Pre-build 71 KB PDF comment padding block once so every PDF is ~73 KB (>= 64 KB for Range: bytes=0-65535)
$padLine      = "% JHCSC Pagadian Library E-Book Load and Stress Test Content Stream Padding Line 0123456789ABCDEF\n";
$paddingBlock = str_repeat($padLine, 740);

$existingFiles = [];
$scanItems = @scandir($targetNasDir);
if (is_array($scanItems)) {
    foreach ($scanItems as $it) {
        if ($it === '.' || $it === '..' || $it === '_archived' || $it[0] === '.') {
            continue;
        }
        $existingFiles[$it] = true;
    }
}

$desiredFileMap = [];
$indexEntries   = [];
$createdPdfs    = 0;
$deletedPdfs    = 0;

echo sprintf("\n[Level %d] Preparing %s NAS e-books in %s ...\n", $level, number_format($targetBooks), $targetNasDir);

for ($i = 1; $i <= $targetBooks; $i++) {
    $subjDef  = $pagadianSubjects[($i - 1) % count($pagadianSubjects)];
    $seqStr   = sprintf('%04d', $i);
    $code     = $subjDef['code'] . '-' . $seqStr;
    $filename = $code . '.pdf';
    $fullPath = $targetNasDir . '/' . $filename;

    $year   = 2019 + ($i % 7);
    $ed     = (($i % 3) + 1) . (($i % 3) === 0 ? 'st' : (($i % 3) === 1 ? 'nd' : 'rd')) . ' ed.';
    $yearEd = $year . ' / ' . $ed;
    $isbn   = sprintf('978-971-%02d-%04d-%d', ($i % 89) + 10, $i, $i % 10);
    $title  = $subjDef['subject'] . ' — Volume ' . $i;
    $author = $authors[$i % count($authors)];
    $pub    = $publishers[$i % count($publishers)];
    $desc   = "Comprehensive Pagadian Campus reference text for {$subjDef['subject']} covering core concepts, case studies, and laboratory exercises.";

    $meta = [
        'title'                  => $title,
        'subject'                => $subjDef['subject'],
        'author'                 => $author,
        'publisher'              => $pub,
        'year_published_edition' => $yearEd,
        'language'               => 'English',
        'isbn'                   => $isbn,
        'tags'                   => $subjDef['tags'],
        'description'            => $desc,
    ];

    $desiredFileMap[$filename] = true;
    if (!$dbOnly && !isset($existingFiles[$filename])) {
        file_put_contents($fullPath, buildValidTestPdf($meta, $paddingBlock));
        $createdPdfs++;
    } elseif (!isset($existingFiles[$filename])) {
        file_put_contents($fullPath, buildValidTestPdf($meta, $paddingBlock));
        $createdPdfs++;
    }

    $st = @stat($fullPath);
    $indexEntries[$code] = [
        'filename'               => $filename,
        'status'                 => 'active',
        'mtime'                  => $st ? (int) $st['mtime'] : time(),
        'filesize'               => $st ? (int) $st['size'] : 73000,
        'title'                  => $title,
        'subject'                => $subjDef['subject'],
        'author'                 => $author,
        'year_published_edition' => $yearEd,
        'isbn'                   => $isbn,
        'tags'                   => $subjDef['tags'],
    ];

    $bookCodes[]   = $code;
    $bookCsvRows[] = $code . ',' . $subjDef['kw'];
}

// Remove excess PDFs if scaling down from a larger level
if (!$dbOnly) {
    foreach ($existingFiles as $fname => $_) {
        if (!isset($desiredFileMap[$fname]) && strtolower(pathinfo($fname, PATHINFO_EXTENSION)) === 'pdf') {
            @unlink($targetNasDir . '/' . $fname);
            $deletedPdfs++;
        }
    }
}

// Write `cache/metadata_index_test.json` (schema_version: 3)
$cacheIndexFile = $cacheDir . '/metadata_index_test.json';
file_put_contents(
    $cacheIndexFile,
    json_encode([
        'schema_version' => 3,
        'updated_at'     => date('c'),
        'entries'        => $indexEntries,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
);
file_put_contents($dataDir . '/books.csv', implode("\n", $bookCsvRows) . "\n");

// 3. Create / Reset `nas_test` Database & 5 Tables
echo sprintf("[Level %d] Seeding MariaDB `nas_test` to %s total records ...\n", $level, number_format($cfg['total']));

$pdoRoot = new PDO('mysql:host=127.0.0.1;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$pdoRoot->exec("CREATE DATABASE IF NOT EXISTS `nas_test` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
$pdoRoot->exec("USE `nas_test`");

$pdoRoot->exec("SET FOREIGN_KEY_CHECKS = 0");
$pdoRoot->exec("SET UNIQUE_CHECKS = 0");

$pdoRoot->exec("
CREATE TABLE IF NOT EXISTS `students` (
  `student_id` int(11) NOT NULL AUTO_INCREMENT,
  `school_id` varchar(30) NOT NULL,
  `first_name` varchar(100) NOT NULL,
  `middle_name` varchar(100) DEFAULT NULL,
  `last_name` varchar(100) NOT NULL,
  `gender` enum('Male','Female') NOT NULL,
  `campus` varchar(100) NOT NULL,
  `course` varchar(50) NOT NULL,
  `year_level` int(11) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`student_id`),
  UNIQUE KEY `school_id` (`school_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
");

$pdoRoot->exec("
CREATE TABLE IF NOT EXISTS `librarians` (
  `librarian_id` int(11) NOT NULL AUTO_INCREMENT,
  `first_name` varchar(100) NOT NULL,
  `middle_name` varchar(100) DEFAULT NULL,
  `last_name` varchar(100) NOT NULL,
  `school_id` varchar(30) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`librarian_id`),
  UNIQUE KEY `school_id` (`school_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
");

$pdoRoot->exec("
CREATE TABLE IF NOT EXISTS `ebook_loans` (
  `loan_id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `book_code` varchar(50) NOT NULL DEFAULT '',
  `borrowed_at` datetime NOT NULL DEFAULT current_timestamp(),
  `expires_at` datetime NOT NULL,
  `status` enum('active','expired') NOT NULL DEFAULT 'active',
  PRIMARY KEY (`loan_id`),
  KEY `fk_loans_student` (`student_id`),
  KEY `idx_loans_book_code` (`book_code`),
  CONSTRAINT `fk_loans_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
");

$pdoRoot->exec("
CREATE TABLE IF NOT EXISTS `reading_logs` (
  `log_id` int(11) NOT NULL AUTO_INCREMENT,
  `loan_id` int(11) NOT NULL,
  `last_page` int(11) NOT NULL DEFAULT 1,
  `last_read_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`log_id`),
  KEY `fk_logs_loan` (`loan_id`),
  CONSTRAINT `fk_logs_loan` FOREIGN KEY (`loan_id`) REFERENCES `ebook_loans` (`loan_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
");

$pdoRoot->exec("
CREATE TABLE IF NOT EXISTS `student_favorites` (
  `favorite_id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `book_code` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`favorite_id`),
  UNIQUE KEY `uq_student_book_code` (`student_id`,`book_code`),
  KEY `idx_fav_book_code` (`book_code`),
  CONSTRAINT `fk_fav_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
");

$pdoRoot->exec("TRUNCATE TABLE `reading_logs`");
$pdoRoot->exec("TRUNCATE TABLE `student_favorites`");
$pdoRoot->exec("TRUNCATE TABLE `ebook_loans`");
$pdoRoot->exec("TRUNCATE TABLE `students`");
$pdoRoot->exec("TRUNCATE TABLE `librarians`");

$sharedHash = password_hash('Test1234', PASSWORD_BCRYPT);

// Fixed 2 librarians (not scaled)
$stmtLib = $pdoRoot->prepare("
    INSERT INTO `librarians` (`first_name`, `middle_name`, `last_name`, `school_id`, `password_hash`, `status`)
    VALUES (?, ?, ?, ?, ?, 'active')
");
$stmtLib->execute(['Pagadian', 'A.', 'Librarian', 'LIB-TEST-01', $sharedHash]);
$stmtLib->execute(['Pagadian', 'B.', 'Assistant', 'LIB-TEST-02', $sharedHash]);

// Weighted Pagadian Campus courses matching official Pagadian program distribution
$coursePool = [
    'BSHM', 'BSHM', 'BSHM', 'BSTM', 'BSTM', 'BSEntrep', 'BSEntrep', // SBM
    'BSN', 'BSN', 'BSN', 'BSN', 'BSN',                              // SON
    'BSIT', 'BSIT', 'BSIT', 'BSIT',                                 // SET
    'JD', 'JD',                                                     // SOL
];
$firstNames = ['Juan', 'Maria', 'Jose', 'Ana', 'Mark', 'Grace', 'Joshua', 'princess', 'Christian', 'Mae', 'John', 'aireen', 'Angelo', 'Kyla', 'Ryan', 'Jessa'];
$lastNames  = ['Dela Cruz', 'Santos', 'Reyes', 'Bautista', 'Ocampo', 'Garcia', 'Mendoza', 'Torres', 'Flores', 'Castillo', 'Rivera', 'Ramos', 'Gonzales', 'Aquino'];

$totalStudents  = $cfg['students'];
$activeCap      = 2079; // Active Pagadian students per school year
$studentCsvRows = ["school_id"];

$pdoRoot->beginTransaction();
$batch = [];
for ($s = 1; $s <= $totalStudents; $s++) {
    $schoolId = sprintf('PAG-%04d', $s);
    $fn       = ucfirst($firstNames[$s % count($firstNames)]);
    $ln       = $lastNames[($s * 3) % count($lastNames)];
    $gender   = ($s % 2 === 0) ? 'Female' : 'Male';
    $course   = $coursePool[$s % count($coursePool)];
    $yr       = (($s - 1) % 4) + 1;
    $status   = ($s <= $activeCap) ? 'active' : 'inactive';

    if ($status === 'active') {
        $studentCsvRows[] = $schoolId;
    }

    $batch[] = sprintf(
        "(%d, %s, %s, 'M.', %s, %s, 'Pagadian Campus', %s, %d, %s, %s, '2024-08-15 08:00:00')",
        $s,
        $pdoRoot->quote($schoolId),
        $pdoRoot->quote($fn),
        $pdoRoot->quote($ln),
        $pdoRoot->quote($gender),
        $pdoRoot->quote($course),
        $yr,
        $pdoRoot->quote($sharedHash),
        $pdoRoot->quote($status)
    );

    if (count($batch) >= 1500) {
        $pdoRoot->exec("INSERT INTO `students` (`student_id`,`school_id`,`first_name`,`middle_name`,`last_name`,`gender`,`campus`,`course`,`year_level`,`password_hash`,`status`,`created_at`) VALUES " . implode(',', $batch));
        $batch = [];
    }
}
if (!empty($batch)) {
    $pdoRoot->exec("INSERT INTO `students` (`student_id`,`school_id`,`first_name`,`middle_name`,`last_name`,`gender`,`campus`,`course`,`year_level`,`password_hash`,`status`,`created_at`) VALUES " . implode(',', $batch));
}
$pdoRoot->commit();
file_put_contents($dataDir . '/students.csv', implode("\n", $studentCsvRows) . "\n");

// Seed `ebook_loans` across 36 months (recent ~1% active with future expires_at, older 99% expired)
$totalLoans   = $cfg['loans'];
$activeWindow = min(1200, max(50, (int) round($totalLoans * 0.01)));
$activeCut    = $totalLoans - $activeWindow;
$nowTs        = time();
$spanSecs     = 36 * 30 * 86400; // 36 months
$numBooks     = count($bookCodes);
$activeStuMax = min($totalStudents, $activeCap);

$pdoRoot->beginTransaction();
$batch = [];
for ($l = 1; $l <= $totalLoans; $l++) {
    $stuId = (($l - 1) % $activeStuMax) + 1;
    $bCode = $bookCodes[(($l * 7) + $stuId) % $numBooks];

    if ($l > $activeCut) {
        // Active loan borrowed within the last 5 days, expiring in +2..+7 days
        $bTs    = $nowTs - (($totalLoans - $l) % (5 * 86400));
        $eTs    = $bTs + (7 * 86400);
        $status = 'active';
    } else {
        // Historical expired loan spread across the preceding 36 months
        $age    = (int) (($totalLoans - $l) * ($spanSecs / max(1, $activeCut))) + (8 * 86400);
        $bTs    = $nowTs - $age;
        $eTs    = $bTs + (7 * 86400);
        $status = 'expired';
    }

    $batch[] = sprintf(
        "(%d, %d, %s, '%s', '%s', '%s')",
        $l,
        $stuId,
        $pdoRoot->quote($bCode),
        date('Y-m-d H:i:s', $bTs),
        date('Y-m-d H:i:s', $eTs),
        $status
    );

    if (count($batch) >= 1000) {
        $pdoRoot->exec("INSERT INTO `ebook_loans` (`loan_id`,`student_id`,`book_code`,`borrowed_at`,`expires_at`,`status`) VALUES " . implode(',', $batch));
        $batch = [];
        if ($l % 5000 === 0) {
            $pdoRoot->commit();
            $pdoRoot->beginTransaction();
        }
    }
}
if (!empty($batch)) {
    $pdoRoot->exec("INSERT INTO `ebook_loans` (`loan_id`,`student_id`,`book_code`,`borrowed_at`,`expires_at`,`status`) VALUES " . implode(',', $batch));
}
$pdoRoot->commit();

// Seed `reading_logs` (90% of loans read)
$totalLogs = $cfg['logs'];
$pdoRoot->beginTransaction();
$batch = [];
for ($r = 1; $r <= $totalLogs; $r++) {
    // Map cleanly across loans 1..$totalLoans, making sure recent active loans also have bookmarks
    $loanId   = $r <= $activeWindow ? ($activeCut + $r) : ($r - $activeWindow);
    $lastPage = ($r % 140) + 2;
    $readTs   = $nowTs - (($totalLogs - $r) * 300);

    $batch[] = sprintf(
        "(%d, %d, %d, '%s')",
        $r,
        $loanId,
        $lastPage,
        date('Y-m-d H:i:s', $readTs)
    );

    if (count($batch) >= 1000) {
        $pdoRoot->exec("INSERT INTO `reading_logs` (`log_id`,`loan_id`,`last_page`,`last_read_at`) VALUES " . implode(',', $batch));
        $batch = [];
        if ($r % 5000 === 0) {
            $pdoRoot->commit();
            $pdoRoot->beginTransaction();
        }
    }
}
if (!empty($batch)) {
    $pdoRoot->exec("INSERT INTO `reading_logs` (`log_id`,`loan_id`,`last_page`,`last_read_at`) VALUES " . implode(',', $batch));
}
$pdoRoot->commit();

// Seed `student_favorites` (guaranteed unique (student_id, book_code) pairs!)
$totalFavs = $cfg['favs'];
$pdoRoot->beginTransaction();
$batch   = [];
$favSeq  = 0;
for ($s = 1; $s <= $totalStudents && $favSeq < $totalFavs; $s++) {
    // Each student gets up to ceil($totalFavs / $totalStudents) unique books (7 at Level 5!)
    $perStu = (int) ceil(($totalFavs - $favSeq) / max(1, ($totalStudents - $s + 1)));
    for ($k = 0; $k < $perStu && $favSeq < $totalFavs; $k++) {
        $favSeq++;
        $bIdx  = (($s * 13) + $k) % $numBooks;
        $bCode = $bookCodes[$bIdx];
        $batch[] = sprintf(
            "(%d, %d, %s, '2025-02-10 10:00:00')",
            $favSeq,
            $s,
            $pdoRoot->quote($bCode)
        );
        if (count($batch) >= 1000) {
            $pdoRoot->exec("INSERT INTO `student_favorites` (`favorite_id`,`student_id`,`book_code`,`created_at`) VALUES " . implode(',', $batch));
            $batch = [];
            if ($favSeq % 5000 === 0) {
                $pdoRoot->commit();
                $pdoRoot->beginTransaction();
            }
        }
    }
}
if (!empty($batch)) {
    $pdoRoot->exec("INSERT INTO `student_favorites` (`favorite_id`,`student_id`,`book_code`,`created_at`) VALUES " . implode(',', $batch));
}
$pdoRoot->commit();

$pdoRoot->exec("SET UNIQUE_CHECKS = 1");
$pdoRoot->exec("SET FOREIGN_KEY_CHECKS = 1");

// Verify exact counts
$cStudents = (int) $pdoRoot->query("SELECT COUNT(*) FROM `students`")->fetchColumn();
$cLoans    = (int) $pdoRoot->query("SELECT COUNT(*) FROM `ebook_loans`")->fetchColumn();
$cLogs     = (int) $pdoRoot->query("SELECT COUNT(*) FROM `reading_logs`")->fetchColumn();
$cFavs     = (int) $pdoRoot->query("SELECT COUNT(*) FROM `student_favorites`")->fetchColumn();
$cTotal    = $cStudents + $cLoans + $cLogs + $cFavs;
$elapsed   = round(microtime(true) - $t0, 2);

echo "\n====================================================================\n";
echo sprintf(" LEVEL %d SEEDED SUCCESSFULLY in %.2fs\n", $level, $elapsed);
echo "====================================================================\n";
echo sprintf("  NAS Test Folder     : %s\n", $targetNasDir);
echo sprintf("  NAS E-Books         : %s PDFs (+%d new, -%d trimmed)\n", number_format($targetBooks), $createdPdfs, $deletedPdfs);
echo "--------------------------------------------------------------------\n";
echo sprintf("  students            : %s\n", number_format($cStudents));
echo sprintf("  ebook_loans         : %s\n", number_format($cLoans));
echo sprintf("  reading_logs        : %s\n", number_format($cLogs));
echo sprintf("  student_favorites   : %s\n", number_format($cFavs));
echo "--------------------------------------------------------------------\n";
echo sprintf("  TOTAL DB RECORDS    : %s (Target: %s)\n", number_format($cTotal), number_format($cfg['total']));
echo "====================================================================\n\n";
