<?php
/**
 * tests/summarize_results.php
 *
 * Modes:
 *   1) php tests/summarize_results.php --check-stats="path/to/statistics.json"
 *      Prints one-line metrics and exits with code 99 if Stress Stop Condition is hit
 *      (errorPct > 10.0 OR meanResTime > 10000.0), else exits 0.
 *
 *   2) php tests/summarize_results.php
 *      Aggregates all Load Test (Levels 1-5, 3 runs each) and Stress Test runs in `tests/results/`,
 *      saves `tests/results/summary.json` + `tests/results/RESULTS_SUMMARY.txt`, and builds 100% offline
 *      visual chart + report pages:
 *        - `tests/results/Load_Test_Graph_and_Summary.html`
 *        - `tests/results/Stress_Test_Graph_and_Summary.html`
 */

date_default_timezone_set('Asia/Manila');
$projectRoot = str_replace('\\', '/', dirname(__DIR__));
$resultsDir  = $projectRoot . '/tests/results';
if (!is_dir($resultsDir)) {
    mkdir($resultsDir, 0777, true);
}

$opts = getopt('', ['check-stats::', 'extract-errors::']);

if (!empty($opts['check-stats'])) {
    $statFile = (string) $opts['check-stats'];
    if (!is_file($statFile)) {
        echo "MISSING statistics.json\n";
        exit(99);
    }
    $json = json_decode((string) file_get_contents($statFile), true);
    $tot  = $json['Total'] ?? null;
    if (!$tot) {
        echo "INVALID statistics.json\n";
        exit(99);
    }
    $samples = (int) ($tot['sampleCount'] ?? 0);
    $avgMs   = (float) ($tot['meanResTime'] ?? 0);
    $pct95   = (float) ($tot['pct2ResTime'] ?? 0);
    $errPct  = (float) ($tot['errorPct'] ?? 0);
    $tput    = (float) ($tot['throughput'] ?? 0);

    echo sprintf(
        "Samples=%d | Avg=%.1f ms | 95th=%.1f ms | Throughput=%.2f req/s | Error=%.2f%%\n",
        $samples, $avgMs, $pct95, $tput, $errPct
    );

    if ($errPct > 10.0 || $avgMs > 10000.0 || $samples === 0) {
        exit(99); // Breaking point reached!
    }
    exit(0);
}

if (!empty($opts['extract-errors'])) {
    $jtlFile = (string) $opts['extract-errors'];
    $outFile = $resultsDir . '/stress/Breaking_Point_Error_Log.txt';
    if (!is_dir(dirname($outFile))) {
        mkdir(dirname($outFile), 0777, true);
    }
    $lines = ["=== BREAKING POINT ERROR LOG (" . basename($jtlFile) . ") ===", ""];
    if (is_file($jtlFile) && ($fh = fopen($jtlFile, 'r')) !== false) {
        $header = fgetcsv($fh);
        $idxMap = is_array($header) ? array_flip($header) : [];
        $count  = 0;
        $byCode = [];
        while (($row = fgetcsv($fh)) !== false) {
            $ok = strtolower(trim((string) ($row[$idxMap['success'] ?? 7] ?? 'true')));
            if ($ok !== 'true') {
                $count++;
                $code = (string) ($row[$idxMap['responseCode'] ?? 3] ?? '');
                $msg  = (string) ($row[$idxMap['responseMessage'] ?? 4] ?? '');
                $lbl  = (string) ($row[$idxMap['label'] ?? 2] ?? '');
                $fail = (string) ($row[$idxMap['failureMessage'] ?? 8] ?? '');
                $elapsed = (string) ($row[$idxMap['elapsed'] ?? 1] ?? '');
                $key  = "{$code} — {$msg}" . ($fail !== '' ? " ({$fail})" : '');
                $byCode[$key] = ($byCode[$key] ?? 0) + 1;
                if ($count <= 25) {
                    $lines[] = sprintf("[%02d] %-36s | Code: %-18s | Time: %6s ms | %s %s", $count, $lbl, $code, $elapsed, $msg, $fail);
                }
            }
        }
        fclose($fh);
        array_splice($lines, 2, 0, [
            "Total Failed Requests: {$count}",
            "Breakdown by Failure Mode:",
        ]);
        $pos = 4;
        foreach ($byCode as $k => $v) {
            array_splice($lines, $pos++, 0, ["  - {$k}: {$v} occurrences"]);
        }
        array_splice($lines, $pos, 0, ["", "Sample Failed Requests (First 25):"]);
    }
    file_put_contents($outFile, implode("\n", $lines) . "\n");
    echo "Saved error log to {$outFile}\n";
    exit(0);
}

// ═══════════════════════════════════════════════════════════════════════════
// Full Summary & Offline SVG Graph Generation
// ═══════════════════════════════════════════════════════════════════════════
$levelMeta = [
    1 => ['records' => 5000,   'books' => 776],
    2 => ['records' => 25000,  'books' => 900],
    3 => ['records' => 100000, 'books' => 1050],
    4 => ['records' => 250000, 'books' => 1250],
    5 => ['records' => 455723, 'books' => 1424],
];

$coreTransactions = [
    '1. Student Sign In',
    '2. Browse and Search Catalog',
    '3. View Book Details',
    '4. Toggle Favorite E-Book',
    '5. Borrow E-Book and Save Bookmark',
    '6. Librarian Analytics Refresh',
];

$loadLevelsOut = [];
$level5TxOut   = [];

foreach ($levelMeta as $lv => $meta) {
    $runs = [];
    for ($r = 1; $r <= 3; $r++) {
        $statPath = "{$resultsDir}/load/level_{$lv}_run_{$r}_html/statistics.json";
        if (is_file($statPath)) {
            $j = json_decode((string) file_get_contents($statPath), true);
            if (!empty($j['Total'])) {
                $runs[$r] = $j;
            }
        }
    }
    if (empty($runs)) {
        continue;
    }
    $n       = count($runs);
    $sumAvg  = 0.0;
    $sumP95  = 0.0;
    $sumTput = 0.0;
    $sumErr  = 0.0;

    foreach ($runs as $j) {
        $t = $j['Total'];
        $sumAvg  += (float) $t['meanResTime'];
        $sumP95  += (float) $t['pct2ResTime'];
        $sumTput += (float) $t['throughput'];
        $sumErr  += (float) $t['errorPct'];
    }

    $avgMs  = round($sumAvg / $n, 1);
    $p95Ms  = round($sumP95 / $n, 1);
    $tput   = round($sumTput / $n, 2);
    $errPct = round($sumErr / $n, 2);
    $pass   = ($avgMs <= 2000.0 && $p95Ms <= 3000.0 && $errPct < 1.0) ? 'Pass' : 'Fail';

    $loadLevelsOut[$lv] = [
        'level'       => $lv,
        'records'     => $meta['records'],
        'books'       => $meta['books'],
        'runs_found'  => $n,
        'users'       => 5,
        'avg_ms'      => $avgMs,
        'p95_ms'      => $p95Ms,
        'throughput'  => $tput,
        'error_pct'   => $errPct,
        'pass_fail'   => $pass,
    ];

    if ($lv === 5) {
        foreach ($coreTransactions as $txName) {
            $tAvg = 0.0;
            $tP95 = 0.0;
            $tErr = 0.0;
            $cnt  = 0;
            foreach ($runs as $j) {
                if (isset($j[$txName])) {
                    $cnt++;
                    $tAvg += (float) $j[$txName]['meanResTime'];
                    $tP95 += (float) $j[$txName]['pct2ResTime'];
                    $tErr += (float) $j[$txName]['errorPct'];
                }
            }
            if ($cnt > 0) {
                $level5TxOut[] = [
                    'transaction' => $txName,
                    'avg_ms'      => round($tAvg / $cnt, 1),
                    'p95_ms'      => round($tP95 / $cnt, 1),
                    'error_pct'   => round($tErr / $cnt, 2),
                ];
            }
        }
    }
}

// Gather Stress Test Stages
$stressStagesOut = [];
$stressDir = $resultsDir . '/stress';
if (is_dir($stressDir)) {
    $stageOrder = glob($stressDir . '/stage_*_html/statistics.json') ?: [];
    natsort($stageOrder);
    foreach ($stageOrder as $statPath) {
        if (preg_match('/stage_(\d+)_([a-z0-9_]+)_users_(\d+)_html/i', $statPath, $m)) {
            $j = json_decode((string) file_get_contents($statPath), true);
            if (!empty($j['Total'])) {
                $t = $j['Total'];
                $stressStagesOut[] = [
                    'order'      => (int) $m[1],
                    'tag'        => $m[2],
                    'users'      => (int) $m[3],
                    'avg_ms'     => round((float) $t['meanResTime'], 1),
                    'p95_ms'     => round((float) $t['pct2ResTime'], 1),
                    'throughput' => round((float) $t['throughput'], 2),
                    'error_pct'  => round((float) $t['errorPct'], 2),
                    'samples'    => (int) $t['sampleCount'],
                ];
            }
        }
    }
}

$summaryData = [
    'generated_at' => date('Y-m-d H:i:s'),
    'load_levels'  => array_values($loadLevelsOut),
    'level5_tx'    => $level5TxOut,
    'stress_runs'  => $stressStagesOut,
];

file_put_contents($resultsDir . '/summary.json', json_encode($summaryData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

// Build human-readable TXT summary
$txt = [];
$txt[] = "==========================================================================";
$txt[] = " JHCSC PAGADIAN E-BOOKS — JMETER LOAD & STRESS TEST SUMMARY";
$txt[] = " Generated: " . $summaryData['generated_at'];
$txt[] = "==========================================================================";
$txt[] = "";
$txt[] = "PART B.3 — LOAD TEST RESULTS (3-Run Averages, 5 Constant Users)";
$txt[] = str_repeat('-', 74);
$txt[] = sprintf("%-12s | %-6s | %-12s | %-12s | %-11s | %-8s | %s", "DB Records", "Users", "Avg (ms)", "95th (ms)", "Req/s", "Err (%)", "Result");
$txt[] = str_repeat('-', 74);
foreach ($loadLevelsOut as $row) {
    $txt[] = sprintf(
        "%-12s | %-6d | %-12s | %-12s | %-11s | %-8s | %s",
        number_format($row['records']),
        $row['users'],
        number_format($row['avg_ms'], 1) . ' ms',
        number_format($row['p95_ms'], 1) . ' ms',
        number_format($row['throughput'], 2),
        number_format($row['error_pct'], 2) . '%',
        $row['pass_fail']
    );
}
$txt[] = "";
$txt[] = "PART B.4 — RESPONSE TIME PER TRANSACTION (Level 5: 455,723 DB Records)";
$txt[] = str_repeat('-', 74);
foreach ($level5TxOut as $tx) {
    $txt[] = sprintf(
        "%-38s | Avg: %7.1f ms | 95th: %7.1f ms | Err: %5.2f%%",
        $tx['transaction'], $tx['avg_ms'], $tx['p95_ms'], $tx['error_pct']
    );
}
$txt[] = "";
$txt[] = "PART C.2 — STRESS TEST RESULTS (Fixed at 455,723 DB Records + 1,424 NAS E-Books)";
$txt[] = str_repeat('-', 74);
foreach ($stressStagesOut as $st) {
    $txt[] = sprintf(
        "Stage %02d (%-10s) | Users: %4d | Avg: %8.1f ms | 95th: %8.1f ms | Err: %6.2f%%",
        $st['order'], $st['tag'], $st['users'], $st['avg_ms'], $st['p95_ms'], $st['error_pct']
    );
}
file_put_contents($resultsDir . '/RESULTS_SUMMARY.txt', implode("\n", $txt) . "\n");

// Also export a clean CSV (`Load_Test_Chart_Data.csv`) in case user wants to open directly in Excel
if (!empty($loadLevelsOut)) {
    $csvLines = ["DB Records,Average Response Time (ms),95th Percentile (ms)"];
    foreach ($loadLevelsOut as $p) {
        $csvLines[] = sprintf('"%s",%.1f,%.1f', number_format($p['records']), $p['avg_ms'], $p['p95_ms']);
    }
    file_put_contents($resultsDir . '/Load_Test_Chart_Data.csv', implode("\n", $csvLines) . "\n");
}

// Build Clean Classic Excel-Style Chart HTML for Load Test (`Load_Test_Graph_and_Summary.html`)
if (!empty($loadLevelsOut)) {
    $pts  = array_values($loadLevelsOut);
    $maxY = 1000.0;
    foreach ($pts as $p) {
        $maxY = max($maxY, $p['avg_ms'], $p['p95_ms']);
    }
    $step = $maxY <= 2000 ? 500 : 1000;
    $maxY = ceil(($maxY * 1.12) / $step) * $step;
    $ticks = (int) round($maxY / $step);

    $svgW = 720; $svgH = 400;
    $padL = 78;  $padR = 36; $padT = 56; $padB = 82;
    $plotW = $svgW - $padL - $padR;
    $plotH = $svgH - $padT - $padB;

    $gridLines = '';
    for ($g = 0; $g <= $ticks; $g++) {
        $val = $g * $step;
        $y   = $padT + $plotH - (($val / $maxY) * $plotH);
        $stroke = ($g === 0) ? '#595959' : '#d9d9d9';
        $gridLines .= "<line x1='{$padL}' y1='{$y}' x2='" . ($svgW - $padR) . "' y2='{$y}' stroke='{$stroke}' stroke-width='1'/>";
        $gridLines .= "<text x='" . ($padL - 8) . "' y='" . ($y + 4) . "' text-anchor='end' font-family='Calibri, Arial, sans-serif' font-size='12' fill='#333333'>" . number_format($val) . "</text>";
    }

    $avgPoly = [];
    $p95Poly = [];
    $dots    = '';
    $cntPts  = count($pts);
    foreach ($pts as $idx => $p) {
        $x    = $padL + (($idx + 0.5) * ($plotW / $cntPts));
        $yAvg = $padT + $plotH - (($p['avg_ms'] / $maxY) * $plotH);
        $yP95 = $padT + $plotH - (($p['p95_ms'] / $maxY) * $plotH);
        $avgPoly[] = "{$x},{$yAvg}";
        $p95Poly[] = "{$x},{$yP95}";

        $lbl = number_format($p['records']);
        $dots .= "<text x='{$x}' y='" . ($padT + $plotH + 22) . "' text-anchor='middle' font-family='Calibri, Arial, sans-serif' font-size='12' fill='#333333'>{$lbl}</text>";
        $dots .= "<circle cx='{$x}' cy='{$yAvg}' r='4' fill='#4472C4'/>";
        $dots .= "<text x='{$x}' y='" . ($yAvg - 9) . "' text-anchor='middle' font-family='Calibri, Arial, sans-serif' font-size='11' fill='#222222'>{$p['avg_ms']}</text>";
        $dots .= "<circle cx='{$x}' cy='{$yP95}' r='4' fill='#ED7D31'/>";
        $dots .= "<text x='{$x}' y='" . ($yP95 - 9) . "' text-anchor='middle' font-family='Calibri, Arial, sans-serif' font-size='11' fill='#222222'>{$p['p95_ms']}</text>";
    }

    $rowsHtml = '';
    foreach ($pts as $p) {
        $rowsHtml .= "<tr>
            <td>" . number_format($p['records']) . "</td>
            <td>{$p['users']}</td>
            <td>{$p['avg_ms']} ms</td>
            <td>{$p['p95_ms']} ms</td>
            <td>{$p['throughput']} req/s</td>
            <td>{$p['error_pct']}%</td>
            <td>{$p['pass_fail']}</td>
        </tr>";
    }

    $txHtml = '';
    foreach ($level5TxOut as $tx) {
        $txHtml .= "<tr>
            <td>" . htmlspecialchars($tx['transaction']) . "</td>
            <td>{$tx['avg_ms']} ms</td>
            <td>{$tx['p95_ms']} ms</td>
            <td>{$tx['error_pct']}%</td>
        </tr>";
    }

    $yMid = $padT + ($plotH / 2);
    $legY = $svgH - 16;

    $loadHtml = "<!DOCTYPE html><html><head><meta charset='UTF-8'><title>Load Test Chart</title>
    <style>
      body{font-family:Calibri,Arial,sans-serif;background:#ffffff;color:#000000;margin:32px;}
      .chart-wrap{display:inline-block;border:1px solid #d9d9d9;background:#ffffff;padding:10px 14px;margin-bottom:28px;}
      h2{font-size:16px;font-weight:700;margin:24px 0 8px;}
      table{border-collapse:collapse;font-size:13px;margin-bottom:24px;min-width:680px;}
      th,td{border:1px solid #a6a6a6;padding:6px 10px;text-align:left;}
      th{background:#f2f2f2;font-weight:700;}
    </style></head><body>
    <div class='chart-wrap'>
      <svg width='{$svgW}' height='{$svgH}' viewBox='0 0 {$svgW} {$svgH}'>
        <text x='" . ($svgW / 2) . "' y='28' text-anchor='middle' font-family='Calibri, Arial, sans-serif' font-size='16' font-weight='700' fill='#222222'>Response Time vs. Number of Database Records</text>
        {$gridLines}
        <polyline fill='none' stroke='#4472C4' stroke-width='2.2' points='" . implode(' ', $avgPoly) . "'/>
        <polyline fill='none' stroke='#ED7D31' stroke-width='2.2' points='" . implode(' ', $p95Poly) . "'/>
        {$dots}
        <text x='18' y='{$yMid}' transform='rotate(-90 18 {$yMid})' text-anchor='middle' font-family='Calibri, Arial, sans-serif' font-size='12' fill='#333333'>Response Time (ms)</text>
        <text x='" . ($padL + ($plotW / 2)) . "' y='" . ($padT + $plotH + 44) . "' text-anchor='middle' font-family='Calibri, Arial, sans-serif' font-size='12' fill='#333333'>Number of Database Records</text>
        <line x1='205' y1='" . ($legY - 4) . "' x2='230' y2='" . ($legY - 4) . "' stroke='#4472C4' stroke-width='2.2'/>
        <circle cx='217.5' cy='" . ($legY - 4) . "' r='3.5' fill='#4472C4'/>
        <text x='236' y='{$legY}' font-family='Calibri, Arial, sans-serif' font-size='12' fill='#333333'>Average Response Time (ms)</text>
        <line x1='415' y1='" . ($legY - 4) . "' x2='440' y2='" . ($legY - 4) . "' stroke='#ED7D31' stroke-width='2.2'/>
        <circle cx='427.5' cy='" . ($legY - 4) . "' r='3.5' fill='#ED7D31'/>
        <text x='446' y='{$legY}' font-family='Calibri, Arial, sans-serif' font-size='12' fill='#333333'>95th Percentile (ms)</text>
      </svg>
    </div>
    <h2>B.3 Load Test Results (3-Run Averages)</h2>
    <table><thead><tr><th>DB Records</th><th>Users</th><th>Avg. Response (ms)</th><th>95th Pct. (ms)</th><th>Throughput (req/s)</th><th>Error Rate (%)</th><th>Pass / Fail</th></tr></thead>
    <tbody>{$rowsHtml}</tbody></table>
    <h2>B.4 Response Time per Transaction (455,723 Records)</h2>
    <table><thead><tr><th>Transaction</th><th>Avg. Response (ms)</th><th>95th Pct. (ms)</th><th>Error Rate (%)</th></tr></thead>
    <tbody>{$txHtml}</tbody></table>
    </body></html>";

    file_put_contents($resultsDir . '/Load_Test_Graph_and_Summary.html', $loadHtml);
}

// Build Clean Classic Excel-Style Chart HTML for Stress Test (`Stress_Test_Graph_and_Summary.html`)
if (!empty($stressStagesOut)) {
    $pts  = $stressStagesOut;
    $maxY = 1000.0;
    foreach ($pts as $p) {
        $maxY = max($maxY, $p['avg_ms']);
    }
    $step  = $maxY <= 2000 ? 500 : ($maxY <= 6000 ? 1000 : 2000);
    $maxY  = ceil(($maxY * 1.15) / $step) * $step;
    $ticks = (int) round($maxY / $step);

    $svgW = 720; $svgH = 400;
    $padL = 78;  $padR = 36; $padT = 56; $padB = 82;
    $plotW = $svgW - $padL - $padR;
    $plotH = $svgH - $padT - $padB;

    $gridLines = '';
    for ($g = 0; $g <= $ticks; $g++) {
        $val    = $g * $step;
        $y      = $padT + $plotH - (($val / $maxY) * $plotH);
        $stroke = ($g === 0) ? '#595959' : '#d9d9d9';
        $gridLines .= "<line x1='{$padL}' y1='{$y}' x2='" . ($svgW - $padR) . "' y2='{$y}' stroke='{$stroke}' stroke-width='1'/>";
        $gridLines .= "<text x='" . ($padL - 8) . "' y='" . ($y + 4) . "' text-anchor='end' font-family='Calibri, Arial, sans-serif' font-size='12' fill='#333333'>" . number_format($val) . "</text>";
    }

    $avgPoly = [];
    $dots    = '';
    $cntPts  = count($pts);
    foreach ($pts as $idx => $p) {
        $x    = $padL + (($idx + 0.5) * ($plotW / $cntPts));
        $yAvg = $padT + $plotH - (($p['avg_ms'] / $maxY) * $plotH);
        $avgPoly[] = "{$x},{$yAvg}";
        $lbl = ($p['tag'] === 'recovery') ? "Recovery ({$p['users']})" : "{$p['users']}";

        $dots .= "<text x='{$x}' y='" . ($padT + $plotH + 22) . "' text-anchor='middle' font-family='Calibri, Arial, sans-serif' font-size='12' fill='#333333'>{$lbl}</text>";
        $dots .= "<circle cx='{$x}' cy='{$yAvg}' r='4' fill='#4472C4'/>";
        $dots .= "<text x='{$x}' y='" . ($yAvg - 9) . "' text-anchor='middle' font-family='Calibri, Arial, sans-serif' font-size='11' fill='#222222'>{$p['avg_ms']}</text>";
    }

    $sRows = '';
    foreach ($pts as $p) {
        $sRows .= "<tr>
            <td>Stage {$p['order']} (" . htmlspecialchars(ucfirst($p['tag'])) . ")</td>
            <td>455,723</td>
            <td>{$p['users']}</td>
            <td>{$p['avg_ms']} ms</td>
            <td>{$p['p95_ms']} ms</td>
            <td>{$p['error_pct']}%</td>
        </tr>";
    }

    $errFile  = $resultsDir . '/stress/Breaking_Point_Error_Log.txt';
    $errBlock = is_file($errFile) ? htmlspecialchars((string) file_get_contents($errFile)) : 'No breaking-point errors logged yet.';
    $yMid     = $padT + ($plotH / 2);
    $legY     = $svgH - 16;

    $stressHtml = "<!DOCTYPE html><html><head><meta charset='UTF-8'><title>Stress Test Chart</title>
    <style>
      body{font-family:Calibri,Arial,sans-serif;background:#ffffff;color:#000000;margin:32px;}
      .chart-wrap{display:inline-block;border:1px solid #d9d9d9;background:#ffffff;padding:10px 14px;margin-bottom:28px;}
      h2{font-size:16px;font-weight:700;margin:24px 0 8px;}
      table{border-collapse:collapse;font-size:13px;margin-bottom:24px;min-width:680px;}
      th,td{border:1px solid #a6a6a6;padding:6px 10px;text-align:left;}
      th{background:#f2f2f2;font-weight:700;}
      pre{border:1px solid #a6a6a6;background:#fafafa;color:#111111;padding:12px;font-family:Consolas,monospace;font-size:12px;overflow-x:auto;max-width:740px;}
    </style></head><body>
    <div class='chart-wrap'>
      <svg width='{$svgW}' height='{$svgH}' viewBox='0 0 {$svgW} {$svgH}'>
        <text x='" . ($svgW / 2) . "' y='28' text-anchor='middle' font-family='Calibri, Arial, sans-serif' font-size='16' font-weight='700' fill='#222222'>Average Response Time vs. Concurrent Users</text>
        {$gridLines}
        <polyline fill='none' stroke='#4472C4' stroke-width='2.2' points='" . implode(' ', $avgPoly) . "'/>
        {$dots}
        <text x='18' y='{$yMid}' transform='rotate(-90 18 {$yMid})' text-anchor='middle' font-family='Calibri, Arial, sans-serif' font-size='12' fill='#333333'>Average Response Time (ms)</text>
        <text x='" . ($padL + ($plotW / 2)) . "' y='" . ($padT + $plotH + 44) . "' text-anchor='middle' font-family='Calibri, Arial, sans-serif' font-size='12' fill='#333333'>Concurrent Virtual Users</text>
        <line x1='285' y1='" . ($legY - 4) . "' x2='310' y2='" . ($legY - 4) . "' stroke='#4472C4' stroke-width='2.2'/>
        <circle cx='297.5' cy='" . ($legY - 4) . "' r='3.5' fill='#4472C4'/>
        <text x='316' y='{$legY}' font-family='Calibri, Arial, sans-serif' font-size='12' fill='#333333'>Average Response Time (ms)</text>
      </svg>
    </div>
    <h2>C.2 Stress Test Results</h2>
    <table><thead><tr><th>Stage</th><th>DB Records</th><th>Concurrent Users</th><th>Avg. Response (ms)</th><th>95th Pct. (ms)</th><th>Error Rate (%)</th></tr></thead>
    <tbody>{$sRows}</tbody></table>
    <h2>Breaking Point Error Log</h2>
    <pre>{$errBlock}</pre>
    </body></html>";

    file_put_contents($resultsDir . '/Stress_Test_Graph_and_Summary.html', $stressHtml);
}

echo "\nUpdated {$resultsDir}/RESULTS_SUMMARY.txt and HTML charts!\n";
