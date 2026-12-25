<?php

#################################################################################
##              -= YOU MAY NOT REMOVE OR CHANGE THIS NOTICE =-                 ##
## --------------------------------------------------------------------------- ##
##  Filename       : veteran.php                                               ##
##  Type           : In-Game Veteran Ranks Promotion Hub (Tier 1-3, Full Mode) ##
##  Purpose        : Promote combat infantry & cavalry in batches of 10 into   ##
##                   Veteran (★), Elite (★★), and Champion (★★★).              ##
## --------------------------------------------------------------------------- ##
##  Project        : TravianZ                                                  ##
##  License        : TravianZ Project                                          ##
##  Copyright      : TravianZ (c) 2010-2026. All rights reserved.              ##
#################################################################################

use App\Utils\AccessLogger;

ob_start();
include_once("GameEngine/Village.php");
require_once("GameEngine/VeteranRank.php");
AccessLogger::logRequest();

$start_timer = $generator->pageLoadTimeStart();

if (isset($_GET['newdid'])) {
    $_SESSION['wid'] = (int)$_GET['newdid'];
    $t = isset($_GET['tier']) ? (int)$_GET['tier'] : 1;
    header("Location: veteran.php?tier=" . max(1, min(3, $t)));
    exit;
}

if (!$session->logged_in) {
    header("Location: login.php");
    exit;
}

VeteranRank::ensureTables();
VeteranRank::processQueue();

$tier = isset($_GET['tier']) ? max(1, min(3, (int)$_GET['tier'])) : 1;
$flash = null;

// Handle promotion POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'promote_veteran') {
    $postUnit = (int)($_POST['unit_id'] ?? 0);
    $postTier = (int)($_POST['to_tier'] ?? 1);
    $postAmt  = (int)($_POST['amt'] ?? 0);
    $tier = max(1, min(3, $postTier));

    $result = VeteranRank::queuePromotion((int)$session->uid, (int)$village->wid, $postUnit, $postTier, $postAmt);
    $_SESSION['vet_flash'] = $result;
    header("Location: veteran.php?tier=" . $tier);
    exit;
}

if (!empty($_SESSION['vet_flash'])) {
    $flash = $_SESSION['vet_flash'];
    unset($_SESSION['vet_flash']);
}

$tiersDef      = VeteranRank::getTiers();
$activeTier    = $tiersDef[$tier];
$vref          = (int)$village->wid;
$uid           = (int)$session->uid;
$tribe         = (int)($village->tribe ?? $session->tribe ?? 1);
$eligibleUnits = VeteranRank::getEligibleUnitsForTribe($tribe);
$unitRow       = $database->getUnit($vref, false);
$ownVet        = VeteranRank::getOwnerVeterans('village', $vref);
$essenceCount  = VeteranRank::getEssenceCount($uid);
$queueList     = VeteranRank::getVillageQueue($vref);
$reqInf        = VeteranRank::checkBuildingRequirements($vref, $tier, 'infantry');
$reqCav        = VeteranRank::checkBuildingRequirements($vref, $tier, 'cavalry');
$savedCropHour = VeteranRank::getVillageUpkeepDiscount($vref, is_array($unitRow) ? $unitRow : []);
$batchSize     = VeteranRank::BATCH_SIZE;
?>
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html>
<head>
    <title><?php echo SERVER_NAME; ?> &raquo; &raquo; Pelatihan Pasukan Veteran</title>
    <link rel="shortcut icon" href="favicon.ico" />
    <meta http-equiv="cache-control" content="max-age=0" />
    <meta http-equiv="pragma" content="no-cache" />
    <meta http-equiv="expires" content="0" />
    <meta http-equiv="imagetoolbar" content="no" />
    <meta http-equiv="content-type" content="text/html; charset=UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />

    <script src="mt-full.js?ebe79" type="text/javascript"></script>
    <script src="unx.js?f4b7h" type="text/javascript"></script>
    <script src="new.js?ebe79" type="text/javascript"></script>
    <link href="<?php echo GP_LOCATE; ?>lang/en/lang.css?f4b7d" rel="stylesheet" type="text/css" />
    <link href="<?php echo GP_LOCATE; ?>lang/en/compact.css?v=20261023c" rel="stylesheet" type="text/css" />
    <link href="<?php echo GP_LOCATE; ?>travian.css?v=20261023c" rel="stylesheet" type="text/css" />
    <link href="<?php echo GP_LOCATE; ?>lang/en/lang.css?e21d2" rel="stylesheet" type="text/css" />
    <link href="css/mobile_engine.css?v=20261023c" rel="stylesheet" type="text/css" />
    <link href="css/veteran_ranks.css?v=20261225b" rel="stylesheet" type="text/css" />
    <script type="text/javascript">
        window.addEvent('domready', start);
    </script>
</head>
<body class="v35 ie ie8">
<div class="wrapper">
    <img style="filter:chroma();" src="img/x.gif" id="msfilter" alt="" />
    <div id="dynamic_header"></div>
    <?php include("Templates/header.tpl"); ?>
    <div id="mid">
        <?php include("Templates/menu.tpl"); ?>
        <div id="content" class="build">
            <div id="build" class="gid19 vet-page">
                <h1>Pelatihan Pasukan Veteran <span class="level">Mode Penuh</span></h1>
                <p class="build_desc">
                    Promosikan infanteri &amp; kavaleri tempur per <b><?php echo $batchSize; ?> unit</b> (maksimal <b>50%</b> dari jumlah prajurit per jenis unit).
                    Status bintang <b>ikut berpindah</b> saat menyerang maupun <i>reinforcement</i>, dan saat perang <b>unit Normal mati terlebih dahulu</b> sebelum ★ → ★★ → ★★★.
                </p>

                <div class="vet-hero-strip">
                    <div class="vet-stat-pill">
                        🏘️ <b><?php echo htmlspecialchars($village->vname ?? ('Village #' . $vref)); ?></b>
                    </div>
                    <div class="vet-stat-pill">
                        🌾 Hemat Gandum: <b style="color:#15803d;">-<?php echo number_format($savedCropHour, 1); ?>/jam</b>
                    </div>
                    <div class="vet-stat-pill">
                        ✨ World Essence: <b style="color:#6d28d9;"><?php echo number_format($essenceCount); ?></b>
                    </div>
                </div>

                <?php if ($flash): ?>
                    <?php if (!empty($flash['ok'])): ?>
                        <div class="vet-alert-success">✅ <?php echo htmlspecialchars($flash['message'] ?? 'Berhasil!'); ?></div>
                    <?php else: ?>
                        <div class="vet-alert-error">❌ <?php echo htmlspecialchars($flash['error'] ?? 'Terjadi kesalahan.'); ?></div>
                    <?php endif; ?>
                <?php endif; ?>

                <!-- 3-Column Tier Selector Tabs -->
                <div class="vet-tabs">
                    <?php foreach ($tiersDef as $tNum => $tData):
                        $isActive = ($tNum === $tier);
                        $cls = 'vet-tab' . ($isActive ? ' active-t' . $tNum : '');
                        $statShort = $tData['stat_bonus'] > 0
                            ? ('+' . (int)round($tData['stat_bonus'] * 100) . '% Stat')
                            : 'Hemat Gandum';
                        $essShort = $tData['essence_per_batch'] > 0
                            ? (' • ' . $tData['essence_per_batch'] . ' Ess/10')
                            : '';
                    ?>
                        <a href="veteran.php?tier=<?php echo $tNum; ?>" class="<?php echo $cls; ?>">
                            <span class="vet-tab-title"><?php echo $tData['stars']; ?> Tier <?php echo $tNum; ?>: <?php echo $tData['name']; ?></span>
                            <span class="vet-tab-sub">-<?php echo (int)round($tData['upkeep_discount'] * 100); ?>% Crop • <?php echo $statShort . $essShort; ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>

                <!-- Building Requirements Card -->
                <div class="vet-card">
                    <div><b>Syarat Bangunan Tier <?php echo $tier; ?> (<?php echo $activeTier['name']; ?> <?php echo $activeTier['stars']; ?>):</b></div>
                    <div class="vet-req-group">
                        <span class="vet-req-label">Infanteri:</span>
                        <?php foreach ($reqInf['requirements'] as $r): ?>
                            <span class="vet-req-item <?php echo $r['met'] ? 'vet-req-ok' : 'vet-req-miss'; ?>">
                                <?php echo $r['met'] ? '✓' : '✗'; ?>
                                <?php echo htmlspecialchars($r['name']); ?> Lv <?php echo $r['required']; ?> (Lv <?php echo $r['current']; ?>)
                            </span>
                        <?php endforeach; ?>
                    </div>
                    <div class="vet-req-group">
                        <span class="vet-req-label">Kavaleri:</span>
                        <?php foreach ($reqCav['requirements'] as $r): ?>
                            <span class="vet-req-item <?php echo $r['met'] ? 'vet-req-ok' : 'vet-req-miss'; ?>">
                                <?php echo $r['met'] ? '✓' : '✗'; ?>
                                <?php echo htmlspecialchars($r['name']); ?> Lv <?php echo $r['required']; ?> (Lv <?php echo $r['current']; ?>)
                            </span>
                        <?php endforeach; ?>
                    </div>
                    <?php if (!$reqInf['met'] && !$reqCav['met']): ?>
                        <div class="vet-alert-error" style="margin-top:8px; margin-bottom:0;">
                            ⚠️ Bangunan syarat belum cukup atau dirobohkan. Tombol promosi dinonaktifkan hingga syarat terpenuhi kembali.
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Native 2-Column Unit Promotion Table -->
                <table cellpadding="1" cellspacing="1" class="vet-unit-table">
                    <thead>
                        <tr>
                            <td>Unit, Jumlah &amp; Biaya (per <?php echo $batchSize; ?> Unit)</td>
                            <td>Promosi ke <?php echo $activeTier['stars']; ?></td>
                        </tr>
                    </thead>
                    <tbody>
                    <?php
                    $fromTier = $tier - 1;
                    foreach ($eligibleUnits as $uId):
                        $uName = $technology->getUnitName($uId);
                        $uClass = VeteranRank::getUnitClass($uId);
                        $reqCheck = ($uClass === 'cavalry') ? $reqCav : $reqInf;
                        $totalInVil = (int)($unitRow['u' . $uId] ?? 0);
                        $clamped = VeteranRank::clampCounts($totalInVil, $ownVet[$uId] ?? []);
                        $normalCnt = max(0, $totalInVil - ($clamped[1] + $clamped[2] + $clamped[3]));
                        $capInfo = VeteranRank::getCapInfo($vref, $uId);
                        $availSrc = VeteranRank::getAvailableSourceUnits($vref, $uId, $fromTier);
                        $maxBatches = (int)floor($availSrc / $batchSize);
                        $maxPromoteUnits = $maxBatches * $batchSize;
                        $cost10 = VeteranRank::getPromotionCostAndTime($vref, $uId, $tier, $batchSize);

                        // Resource-limited max batches
                        $resMaxBatches = $maxBatches;
                        if ($cost10['wood'] > 0) $resMaxBatches = min($resMaxBatches, (int)floor($village->awood / $cost10['wood']));
                        if ($cost10['clay'] > 0) $resMaxBatches = min($resMaxBatches, (int)floor($village->aclay / $cost10['clay']));
                        if ($cost10['iron'] > 0) $resMaxBatches = min($resMaxBatches, (int)floor($village->airon / $cost10['iron']));
                        if ($cost10['crop'] > 0) $resMaxBatches = min($resMaxBatches, (int)floor($village->acrop / $cost10['crop']));
                        if ($cost10['essence'] > 0) $resMaxBatches = min($resMaxBatches, (int)floor($essenceCount / $cost10['essence']));
                        $affordableMax = max($batchSize, $resMaxBatches * $batchSize);

                        $hasRes10 = (
                            $village->awood >= $cost10['wood'] &&
                            $village->aclay >= $cost10['clay'] &&
                            $village->airon >= $cost10['iron'] &&
                            $village->acrop >= $cost10['crop'] &&
                            ($cost10['essence'] <= 0 || $essenceCount >= $cost10['essence'])
                        );
                        $canPromote = $reqCheck['met'] && $maxBatches >= 1 && $hasRes10;
                        $disableReason = '';
                        if (!$reqCheck['met']) {
                            $disableReason = 'Syarat bangunan belum cukup';
                        } elseif ($fromTier === 0 && $capInfo['max_veterans'] < $batchSize) {
                            $disableReason = "Butuh min. " . ($batchSize * 2) . " unit agar kuota 50% ≥ {$batchSize}";
                        } elseif ($fromTier === 0 && $capInfo['remaining_cap'] < $batchSize) {
                            $disableReason = "Kuota 50% penuh ({$capInfo['used_slots']}/{$capInfo['max_veterans']})";
                        } elseif ($maxBatches < 1) {
                            $srcLabel = ($fromTier === 0) ? 'Normal' : $tiersDef[$fromTier]['stars'];
                            $disableReason = "Butuh {$batchSize} unit {$srcLabel} (ada {$availSrc})";
                        } elseif (!$hasRes10) {
                            $disableReason = ($cost10['essence'] > 0 && $essenceCount < $cost10['essence'])
                                ? "Kurang World Essence ({$essenceCount}/{$cost10['essence']})"
                                : 'Sumber daya belum cukup';
                        }
                        $highestDisplayTier = $clamped[3] > 0 ? 3 : ($clamped[2] > 0 ? 2 : ($clamped[1] > 0 ? 1 : 0));
                        $quotaFull = ($capInfo['max_veterans'] > 0 && $capInfo['remaining_cap'] < $batchSize);
                        $inputId = 'vet_amt_' . $uId;
                    ?>
                        <tr>
                            <td class="vet-col-info">
                                <div class="vet-unit-head">
                                    <?php echo VeteranRank::renderUnitIcon($uId, $highestDisplayTier, $uName); ?>
                                    <span class="vet-unit-name"><?php echo htmlspecialchars($uName); ?></span>
                                    <span class="vet-unit-type"><?php echo ($uClass === 'cavalry') ? 'Kavaleri' : 'Infanteri'; ?></span>
                                </div>

                                <div class="vet-counts-strip">
                                    <span class="vet-count-chip">Normal: <b><?php echo number_format($normalCnt); ?></b></span>
                                    <span class="vet-count-chip">★ <b><?php echo number_format($clamped[1]); ?></b></span>
                                    <span class="vet-count-chip" style="color:#b45309;">★★ <b><?php echo number_format($clamped[2]); ?></b></span>
                                    <span class="vet-count-chip" style="color:#0369a1;">★★★ <b><?php echo number_format($clamped[3]); ?></b></span>
                                    <span class="vet-count-chip <?php echo $quotaFull ? 'quota-full' : 'quota-ok'; ?>">
                                        Kuota 50%: <b><?php echo number_format($capInfo['used_slots']); ?>/<?php echo number_format($capInfo['max_veterans']); ?></b>
                                    </span>
                                </div>

                                <div class="vet-cost-strip">
                                    <span class="vet-cost-item"><img class="r1" src="img/x.gif" alt="Kayu" /> <?php echo number_format($cost10['wood']); ?></span>
                                    <span class="vet-cost-item"><img class="r2" src="img/x.gif" alt="Liat" /> <?php echo number_format($cost10['clay']); ?></span>
                                    <span class="vet-cost-item"><img class="r3" src="img/x.gif" alt="Besi" /> <?php echo number_format($cost10['iron']); ?></span>
                                    <span class="vet-cost-item"><img class="r4" src="img/x.gif" alt="Gandum" /> <?php echo number_format($cost10['crop']); ?></span>
                                    <?php if ($cost10['essence'] > 0): ?>
                                        <span class="vet-cost-item" style="color:#6d28d9; font-weight:bold;">✨ <?php echo $cost10['essence']; ?> Essence</span>
                                    <?php endif; ?>
                                    <span class="vet-cost-item" style="color:#475569;"><img class="clock" src="img/x.gif" alt="Durasi" /> <?php echo $generator->getTimeFormat($cost10['total_time']); ?></span>
                                </div>
                            </td>

                            <td class="vet-col-action">
                                <form method="POST" action="veteran.php?tier=<?php echo $tier; ?>" class="vet-action-box">
                                    <input type="hidden" name="action" value="promote_veteran" />
                                    <input type="hidden" name="unit_id" value="<?php echo $uId; ?>" />
                                    <input type="hidden" name="to_tier" value="<?php echo $tier; ?>" />
                                    <div class="vet-input-row">
                                        <input type="number" id="<?php echo $inputId; ?>" name="amt" class="vet-amt-input" value="<?php echo $batchSize; ?>" min="<?php echo $batchSize; ?>" step="<?php echo $batchSize; ?>" max="<?php echo max($batchSize, $maxPromoteUnits); ?>" <?php echo $canPromote ? '' : 'disabled="disabled"'; ?> />
                                        <button type="submit" class="vet-btn-promote" <?php echo $canPromote ? '' : 'disabled="disabled" title="' . htmlspecialchars($disableReason) . '"'; ?>>
                                            Promosi
                                        </button>
                                    </div>
                                    <?php if ($canPromote && $resMaxBatches > 1): ?>
                                        <button type="button" class="vet-quick-max" onclick="document.getElementById('<?php echo $inputId; ?>').value='<?php echo $affordableMax; ?>';">
                                            Maks (<?php echo number_format($affordableMax); ?>)
                                        </button>
                                    <?php elseif (!$canPromote && $disableReason !== ''): ?>
                                        <span class="vet-disable-note"><?php echo htmlspecialchars($disableReason); ?></span>
                                    <?php endif; ?>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>

                <!-- Active Promotion Queue -->
                <?php if (!empty($queueList)): ?>
                    <table cellpadding="1" cellspacing="1" class="under_progress" style="margin-top:14px;">
                        <thead>
                            <tr>
                                <td>Antrean Pelatihan Veteran</td>
                                <td>Durasi</td>
                                <td>Selesai</td>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $qIdx = 0; foreach ($queueList as $qRow):
                                $qIdx++;
                                $qUnitId = (int)$qRow['unit_id'];
                                $qToTier = (int)$qRow['to_tier'];
                                $qAmt    = (int)$qRow['amt'];
                                $qName   = $technology->getUnitName($qUnitId);
                                $qStar   = $tiersDef[$qToTier]['stars'] ?? '★';
                                $qLeft   = max(0, (int)$qRow['timestamp'] - time());
                                $qFin    = $generator->procMTime((int)$qRow['timestamp']);
                            ?>
                                <tr>
                                    <td class="desc">
                                        <?php echo VeteranRank::renderUnitIcon($qUnitId, $qToTier, $qName); ?>
                                        &nbsp;<b><?php echo $qAmt; ?>×</b> <?php echo htmlspecialchars($qName); ?> → <b><?php echo $tiersDef[$qToTier]['name'] . ' ' . $qStar; ?></b>
                                    </td>
                                    <td class="dur">
                                        <?php if ($qIdx === 1): ?>
                                            <span id="timer<?php echo ++$session->timer; ?>"><?php echo $generator->getTimeFormat($qLeft); ?></span>
                                        <?php else: ?>
                                            <?php echo $generator->getTimeFormat((int)ceil((float)$qRow['eachtime'] * $qAmt)); ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="fin">
                                        <?php echo ($qFin[0] !== 'today' ? 'on ' . $qFin[0] . ' at ' : '') . $qFin[1]; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>

        <br /><br /><br /><br />
        <div id="side_info">
            <?php
            include("Templates/multivillage.tpl");
            include("Templates/quest.tpl");
            include("Templates/news.tpl");
            if (!NEW_FUNCTIONS_DISPLAY_LINKS) {
                echo "<br><br><br><br>";
                include("Templates/links.tpl");
            }
            ?>
        </div>
        <div class="clear"></div>
    </div>

    <div class="footer-stopper"></div>
    <div class="clear"></div>

    <?php
    include("Templates/footer.tpl");
    include("Templates/res.tpl");
    ?>
    <div id="stime">
        <div id="ltime">
            <div id="ltimeWrap">
                <?php echo CALCULATED_IN; ?> <b><?php echo round(($generator->pageLoadTimeEnd() - $start_timer) * 1000); ?></b> ms
                <br />Server time: <span id="tp1" class="b"><?php echo date('H:i:s'); ?></span>
            </div>
        </div>
    </div>
    <div id="ce"></div>
</div>
</body>
</html>
