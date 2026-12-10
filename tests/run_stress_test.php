<?php
/**
 * tests/run_stress_test.php — Interactive Part C Stress & Recovery Test Runner
 */
if (PHP_SAPI !== 'cli') {
    exit("CLI only.\n");
}

date_default_timezone_set('Asia/Manila');

$phpBin    = 'C:\\xampp\\php\\php.exe';
$jmeterBat = 'C:\\apache-jmeter-5.6.3\\bin\\jmeter.bat';
$rootDir   = 'C:\\xampp\\htdocs\\JHCSC_EBook_NAS';
$jmxFile   = $rootDir . '\\tests\\jmeter\\Pagadian_Stress_Test.jmx';
$outDir    = $rootDir . '\\tests\\results\\stress';

if (!is_dir($outDir)) {
    mkdir($outDir, 0777, true);
}

function rrmdirStress(string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($p)) {
            rrmdirStress($p);
        } else {
            @unlink($p);
        }
    }
    @rmdir($dir);
}

echo "====================================================================\n";
echo " PART C - STRESS TEST RUNNER\n";
echo " Fixed Dataset : Level 5 (455,723 DB records + 1,424 NAS e-books)\n";
echo " User Steps    : 10 -> 25 -> 50 -> 100 -> 200 -> 300 -> 400 -> 500 -> 600\n";
echo " Stop Criteria : Error Rate > 10% OR Avg Response > 10,000 ms (10s)\n";
echo " Recovery Plan : Wait 30s after breaking point, then run 10 users for 60s\n";
echo "====================================================================\n";
echo "Press ENTER to start the Stress Test ... ";
fgets(STDIN);

echo "\n[Setup] Ensuring Level 5 dataset (455,723 DB records + 1,424 NAS e-books) is loaded ...\n";
$seedCmd = sprintf('"%s" "%s\\tests\\seed_load_test.php" --level=5', $phpBin, $rootDir);
passthru($seedCmd, $seedCode);
if ($seedCode !== 0) {
    echo "\n[STOPPED] Seeding Level 5 failed. Check Mini PC NAS connection!\n";
    exit(1);
}

// Clear old stress run files so stage numbering is clean
foreach (glob($outDir . '\\stage_*') ?: [] as $oldItem) {
    if (is_dir($oldItem)) {
        rrmdirStress($oldItem);
    } else {
        @unlink($oldItem);
    }
}

$userSteps = [10, 25, 50, 100, 200, 300, 400, 500, 600];
$stageNum  = 0;
$brokeAt   = null;

foreach ($userSteps as $users) {
    $stageNum++;
    $numPad = sprintf('%02d', $stageNum);
    $libU   = max(1, intdiv($users, 10));
    $stuU   = $users - $libU;
    $tag    = ($users === 10) ? 'baseline' : 'step';

    if ($stageNum > 1) {
        echo "\n[Reset] Refreshing Level 5 DB rows before {$users}-user stage ...\n";
        exec(sprintf('"%s" "%s\\tests\\seed_load_test.php" --level=5 --db-only', $phpBin, $rootDir));
    }

    $jtlPath  = "{$outDir}\\stage_{$numPad}_{$tag}_users_{$users}.jtl";
    $htmlPath = "{$outDir}\\stage_{$numPad}_{$tag}_users_{$users}_html";

    echo "\n====================================================================\n";
    echo " STRESS STAGE {$stageNum}: {$users} Concurrent Users ({$stuU} Students + {$libU} Librarians)\n";
    echo " Ramp-up: 15s | Sustained Hold: 60s (75s total)\n";
    echo "====================================================================\n";

    $jmCmd = sprintf(
        'cmd /c ""%s" -n -t "%s" -Jstudent_users=%d -Jlibrarian_users=%d -Jramp_up=15 -Jduration=75 -Jthink_time=1000 -Jjmeter.save.saveservice.subresults=false -l "%s" -e -o "%s""',
        $jmeterBat,
        $jmxFile,
        $stuU,
        $libU,
        $jtlPath,
        $htmlPath
    );
    passthru($jmCmd);

    $chkCmd = sprintf('"%s" "%s\\tests\\summarize_results.php" --check-stats="%s\\statistics.json"', $phpBin, $rootDir, $htmlPath);
    echo "Stage {$stageNum} Result -> ";
    passthru($chkCmd, $chkExit);

    if ($chkExit === 99) {
        $brokeAt = $users;
        echo "\n********************************************************************\n";
        echo " BREAKING POINT DETECTED AT {$users} CONCURRENT USERS!\n";
        echo " Extracting error log from {$jtlPath} ...\n";
        echo "********************************************************************\n";
        passthru(sprintf('"%s" "%s\\tests\\summarize_results.php" --extract-errors="%s"', $phpBin, $rootDir, $jtlPath));
        break;
    }
}

if ($brokeAt === null) {
    echo "\n[Note] Reached 600 concurrent users without crossing 10% errors / 10s response time.\n";
    $lastJtl = isset($jtlPath) ? $jtlPath : '';
    if ($lastJtl !== '' && is_file($lastJtl)) {
        passthru(sprintf('"%s" "%s\\tests\\summarize_results.php" --extract-errors="%s"', $phpBin, $rootDir, $lastJtl));
    }
}

echo "\n====================================================================\n";
echo " COOL-DOWN PERIOD: Waiting 30 seconds before Recovery Test ...\n";
echo "====================================================================\n";
for ($sec = 30; $sec >= 1; $sec--) {
    echo "\r  Resuming Recovery Test in {$sec}s ...   ";
    sleep(1);
}
echo "\n";

$stageNum++;
$numPad  = sprintf('%02d', $stageNum);
$recJtl  = "{$outDir}\\stage_{$numPad}_recovery_users_10.jtl";
$recHtml = "{$outDir}\\stage_{$numPad}_recovery_users_10_html";

echo "\n====================================================================\n";
echo " RECOVERY TEST: Returning to 10 Concurrent Users (9 Students + 1 Librarian) for 60s\n";
echo "====================================================================\n";
$recCmd = sprintf(
    'cmd /c ""%s" -n -t "%s" -Jstudent_users=9 -Jlibrarian_users=1 -Jramp_up=5 -Jduration=60 -Jthink_time=1000 -Jjmeter.save.saveservice.subresults=false -l "%s" -e -o "%s""',
    $jmeterBat,
    $jmxFile,
    $recJtl,
    $recHtml
);
passthru($recCmd);

echo "Recovery Result -> ";
passthru(sprintf('"%s" "%s\\tests\\summarize_results.php" --check-stats="%s\\statistics.json"', $phpBin, $rootDir, $recHtml));

echo "\n====================================================================\n";
echo " STRESS & RECOVERY TESTS COMPLETED! Building Summary & Graph ...\n";
echo "====================================================================\n";
passthru(sprintf('"%s" "%s\\tests\\summarize_results.php"', $phpBin, $rootDir));

$stressGraph = $rootDir . '\\tests\\results\\Stress_Test_Graph_and_Summary.html';
if (is_file($stressGraph)) {
    pclose(popen('start "" "' . $stressGraph . '"', 'r'));
    echo "\nOpened Stress_Test_Graph_and_Summary.html in your browser!\n";
}
echo "\nAll tests complete! Run 5-Restore-Live-System.bat next, then reconnect to internet Wi-Fi.\n";
