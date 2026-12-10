<?php
/**
 * tests/run_load_test.php — Interactive Part B Load Test Runner (Levels 1 to 5, 3 Runs per Level)
 */
if (PHP_SAPI !== 'cli') {
    exit("CLI only.\n");
}

date_default_timezone_set('Asia/Manila');

$phpBin    = 'C:\\xampp\\php\\php.exe';
$jmeterBat = 'C:\\apache-jmeter-5.6.3\\bin\\jmeter.bat';
$rootDir   = 'C:\\xampp\\htdocs\\JHCSC_EBook_NAS';
$jmxFile   = $rootDir . '\\tests\\jmeter\\Pagadian_Load_Test.jmx';
$outDir    = $rootDir . '\\tests\\results\\load';

if (!is_dir($outDir)) {
    mkdir($outDir, 0777, true);
}

function rrmdirLoad(string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($p)) {
            rrmdirLoad($p);
        } else {
            @unlink($p);
        }
    }
    @rmdir($dir);
}

$levelLabels = [
    1 => '5,000 DB records + 776 NAS e-books',
    2 => '25,000 DB records + 900 NAS e-books',
    3 => '100,000 DB records + 1,050 NAS e-books',
    4 => '250,000 DB records + 1,250 NAS e-books',
    5 => '455,723 DB records + 1,424 NAS e-books',
];

echo "====================================================================\n";
echo " PART B - LOAD TEST RUNNER (5 Constant Users, 3 Runs x 5 Levels)\n";
echo " Before starting, make sure:\n";
echo "   1. XAMPP Apache and MySQL are RUNNING\n";
echo "   2. Laptop and Mini PC NAS are connected to your portable router\n";
echo "   3. Public Cloudflare Tunnel is STOPPED\n";
echo "   4. JMeter GUI window is CLOSED\n";
echo "====================================================================\n";
echo "Press ENTER to start Level 1 ... ";
fgets(STDIN);

foreach ([1, 2, 3, 4, 5] as $lv) {
    echo "\n####################################################################\n";
    echo " SEEDING LEVEL {$lv}: {$levelLabels[$lv]}\n";
    echo "####################################################################\n";

    $seedCmd = sprintf('"%s" "%s\\tests\\seed_load_test.php" --level=%d', $phpBin, $rootDir, $lv);
    passthru($seedCmd, $seedCode);
    if ($seedCode !== 0) {
        echo "\n[STOPPED] Seeding Level {$lv} failed (exit code {$seedCode}).\n";
        echo "Check that your laptop and Mini PC NAS are both connected to your portable router,\n";
        echo "then run 3-Run-Load-Test-All-Levels.bat again.\n";
        exit(1);
    }

    echo "====================================================================\n";
    echo " SCREENSHOT CHECKPOINT - LEVEL {$lv} ({$levelLabels[$lv]})\n";
    echo "   1. Go to http://127.0.0.1/phpmyadmin -> database `nas_test`\n";
    echo "   2. Click SQL tab -> paste `tests\\sql_row_count_proof.sql` -> click Go\n";
    echo "   3. Take your screenshot of the Level {$lv} row counts!\n";
    echo "====================================================================\n";
    echo "Press ENTER after taking your Level {$lv} screenshot to start the 3 JMeter runs ... ";
    fgets(STDIN);

    for ($run = 1; $run <= 3; $run++) {
        if ($run > 1) {
            echo "\n[Level {$lv} - Run {$run}/3] Resetting `nas_test` rows back to exact Level {$lv} count ...\n";
            $resetCmd = sprintf('"%s" "%s\\tests\\seed_load_test.php" --level=%d --db-only', $phpBin, $rootDir, $lv);
            exec($resetCmd);
        }

        $jtlPath  = "{$outDir}\\level_{$lv}_run_{$run}.jtl";
        $htmlPath = "{$outDir}\\level_{$lv}_run_{$run}_html";
        if (is_file($jtlPath)) {
            @unlink($jtlPath);
        }
        if (is_dir($htmlPath)) {
            rrmdirLoad($htmlPath);
        }

        echo "\n--- Running Level {$lv} (Run {$run} of 3) — 5 Constant Users for 60 seconds ---\n";
        $jmCmd = sprintf(
            'cmd /c ""%s" -n -t "%s" -Jstudent_users=4 -Jlibrarian_users=1 -Jramp_up=5 -Jduration=60 -Jthink_time=1000 -Jjmeter.save.saveservice.subresults=false -l "%s" -e -o "%s""',
            $jmeterBat,
            $jmxFile,
            $jtlPath,
            $htmlPath
        );
        passthru($jmCmd);

        $chkCmd = sprintf('"%s" "%s\\tests\\summarize_results.php" --check-stats="%s\\statistics.json"', $phpBin, $rootDir, $htmlPath);
        echo "Result -> ";
        passthru($chkCmd);
    }
}

echo "\n====================================================================\n";
echo " ALL 15 LOAD TEST RUNS COMPLETED! Building Summary & Graph ...\n";
echo "====================================================================\n";
passthru(sprintf('"%s" "%s\\tests\\summarize_results.php"', $phpBin, $rootDir));

$graphHtml = $rootDir . '\\tests\\results\\Load_Test_Graph_and_Summary.html';
if (is_file($graphHtml)) {
    pclose(popen('start "" "' . $graphHtml . '"', 'r'));
    echo "\nOpened Load_Test_Graph_and_Summary.html in your browser!\n";
}
echo "\nPart B Load Test is 100% finished! Next, run 4-Run-Stress-Test.bat.\n";
