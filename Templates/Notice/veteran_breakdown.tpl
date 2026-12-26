<?php
/**
 * Veteran Ranks battle report breakdown partial.
 * Expected variables: $dataarray, $session, $technology
 */
if (!empty($dataarray) && is_array($dataarray) && file_exists(dirname(__DIR__, 2) . '/GameEngine/VeteranRank.php')) {
    require_once dirname(__DIR__, 2) . '/GameEngine/VeteranRank.php';
    $vetToWref   = (int)($message->readingNotice['toWref'] ?? ($dataarray[29] ?? 0));
    $vetFromWref = (int)($dataarray[0] ?? 0);
    $vetTime     = (int)($message->readingNotice['time'] ?? ($_GET['t'] ?? 0));
    if ($vetTime <= 0 && isset($GLOBALS['vetNoticeTime'])) {
        $vetTime = (int)$GLOBALS['vetNoticeTime'];
    }
    $vetLogs = ($vetToWref > 0 && $vetTime > 0)
        ? VeteranRank::getReportLogs($vetToWref, $vetFromWref, $vetTime)
        : [];
    if (!empty($vetLogs)) {
        echo '<link rel="stylesheet" href="css/veteran_ranks.css?v=20261225b" type="text/css" />';
        echo '<div class="vet-report-box">';
        echo '<div class="vet-report-title">🎖️ Rincian Pasukan &amp; Korban Veteran (Normal mati duluan)</div>';

        $roleLabels = [
            'attacker'      => '⚔️ Penyerang',
            'defender_own'  => '🛡️ Bertahan (Desa)',
            'reinforcement' => '🤝 Bantuan (Reinforcement)',
        ];

        foreach ($vetLogs as $log) {
            $roleLabel = $roleLabels[$log['role']] ?? htmlspecialchars($log['role']);
            echo '<div style="font-weight:bold; margin:4px 0 2px; color:#334155;">' . $roleLabel . '</div>';
            echo '<table class="vet-report-table">';
            echo '<thead><tr>'
                . '<th style="text-align:left;">Unit</th>'
                . '<th>Normal (Ikut / Mati)</th>'
                . '<th>★ Veteran (Ikut / Mati)</th>'
                . '<th>★★ Elite (Ikut / Mati)</th>'
                . '<th>★★★ Champion (Ikut / Mati)</th>'
                . '</tr></thead><tbody>';

            foreach ($log['data'] as $uId => $bd) {
                $uId = (int)$uId;
                $uName = (isset($technology) && is_object($technology)) ? $technology->getUnitName($uId) : ('Unit #' . $uId);
                $sent = $bd['sent'] ?? ['n' => 0, 't1' => 0, 't2' => 0, 't3' => 0];
                $dead = $bd['dead'] ?? ['n' => 0, 't1' => 0, 't2' => 0, 't3' => 0];
                $hiTier = ($sent['t3'] ?? 0) > 0 ? 3 : (($sent['t2'] ?? 0) > 0 ? 2 : (($sent['t1'] ?? 0) > 0 ? 1 : 0));

                echo '<tr>';
                echo '<td style="text-align:left; white-space:nowrap;">'
                    . VeteranRank::renderUnitIcon($uId, $hiTier, $uName) . ' ' . htmlspecialchars($uName)
                    . '</td>';

                foreach (['n', 't1', 't2', 't3'] as $k) {
                    $s = (int)($sent[$k] ?? 0);
                    $d = (int)($dead[$k] ?? 0);
                    if ($s === 0 && $d === 0) {
                        echo '<td class="vet-zero">0 / 0</td>';
                    } else {
                        $dHtml = $d > 0 ? '<span class="vet-dead-num">' . number_format($d) . '</span>' : '0';
                        echo '<td>' . number_format($s) . ' / ' . $dHtml . '</td>';
                    }
                }
                echo '</tr>';
            }
            echo '</tbody></table>';
        }
        echo '</div>';
    }
}
?>
