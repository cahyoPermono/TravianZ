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
        echo '<link rel="stylesheet" href="css/veteran_ranks.css?v=20261225c" type="text/css" />';
        echo '<div class="vet-report-box">';
        echo '<div class="vet-report-title">🎖️ Rincian Pasukan &amp; Korban Veteran <span style="font-weight:normal;font-size:10px;color:#64748b;">(Ikut / Mati • Normal mati duluan)</span></div>';

        $roleLabels = [
            'attacker'      => '⚔️ Penyerang',
            'defender_own'  => '🛡️ Bertahan (Desa)',
            'reinforcement' => '🤝 Bantuan (Reinforcement)',
        ];

        foreach ($vetLogs as $log) {
            $roleLabel = $roleLabels[$log['role']] ?? htmlspecialchars($log['role']);
            echo '<div style="font-weight:bold; margin:4px 0 3px; color:#334155;">' . $roleLabel . '</div>';
            echo '<table class="vet-report-table">';
            echo '<thead><tr>'
                . '<th style="text-align:left; width:36%;">Unit</th>'
                . '<th style="width:16%;">Normal</th>'
                . '<th style="width:16%; color:#475569;">★</th>'
                . '<th style="width:16%; color:#b45309;">★★</th>'
                . '<th style="width:16%; color:#0369a1;">★★★</th>'
                . '</tr></thead><tbody>';

            foreach ($log['data'] as $uId => $bd) {
                $uId = (int)$uId;
                $uName = (isset($technology) && is_object($technology)) ? $technology->getUnitName($uId) : ('Unit #' . $uId);
                $sent = $bd['sent'] ?? ['n' => 0, 't1' => 0, 't2' => 0, 't3' => 0];
                $dead = $bd['dead'] ?? ['n' => 0, 't1' => 0, 't2' => 0, 't3' => 0];
                $hiTier = ($sent['t3'] ?? 0) > 0 ? 3 : (($sent['t2'] ?? 0) > 0 ? 2 : (($sent['t1'] ?? 0) > 0 ? 1 : 0));

                echo '<tr>';
                echo '<td style="text-align:left;">'
                    . '<div style="display:flex;align-items:center;gap:5px;">'
                    . VeteranRank::renderUnitIcon($uId, $hiTier, $uName)
                    . '<span style="line-height:1.2;">' . htmlspecialchars($uName) . '</span>'
                    . '</div></td>';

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
