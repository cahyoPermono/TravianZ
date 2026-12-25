<?php

#################################################################################
##                -= YOU MAY NOT REMOVE OR CHANGE THIS NOTICE =-               ##
## --------------------------------------------------------------------------- ##
##  Filename       : 1.tpl                                                     ##
##  Type           : Battle Report - Attack / Raid                             ##
## --------------------------------------------------------------------------- ##
##  Developed by   : Shadow                                                    ##
## --------------------------------------------------------------------------- ##
##  Contact        : cata7007@gmail.com                                        ##
##  Project        : TravianZ                                                  ##
##  URLs:          : https://travianz.org                                      ##
##  GitHub         : https://github.com/Shadowss/TravianZ                      ##
## --------------------------------------------------------------------------- ##
##  License        : TravianZ Project                                          ##
##  Copyright      : TravianZ (c) 2010-2026. All rights reserved.              ##
## --------------------------------------------------------------------------- ##
#################################################################################

if (!function_exists('tz_expand_report')) {
    function tz_expand_report($s) { return $s; }
}

$dataarray = array_map('tz_expand_report', explode(",", $message->readingNotice['data']));

// Fallback for custom text / system reports (prevents crashes if ntype was 1)
if (count($dataarray) < 15 && !empty($message->readingNotice['data']) && !is_numeric($dataarray[0] ?? '')) {
    include __DIR__ . '/28.tpl';
    return;
}

// ======================== SPY REPORT DETECTION ========================
$spyData = null;
$spyPic = null;
$spyIndex = null;
$noticeTopic = (string)($message->readingNotice['topic'] ?? '');
$noticeType = (int)($message->readingNotice['ntype'] ?? 0);
$isScoutNotice = in_array($noticeType, [18, 19, 20, 21], true)
    || (stripos($noticeTopic, 'scout') !== false && stripos($noticeTopic, 'attack') === false);

if ($isScoutNotice) {
    foreach ($dataarray as $idx => $val) {
        if (is_string($val) && (
            strpos($val, '<div class="res">') !== false ||
            strpos($val, 'class="r1"') !== false ||
            strpos($val, 'RC_CRANNY_CAPACITY') !== false ||
            strpos($val, 'RC_WALL_LEVEL') !== false ||
            strpos($val, 'RC_RESIDENCE_LEVEL') !== false ||
            strpos($val, 'RC_PALACE_LEVEL') !== false ||
            strpos($val, 'RC_NO_INFO') !== false ||
            (defined('RC_CRANNY_CAPACITY') && strpos($val, constant('RC_CRANNY_CAPACITY')) !== false)
        )) {
            $spyData = $val;
            $spyIndex = $idx;
            if (isset($dataarray[$idx - 1]) && is_numeric($dataarray[$idx - 1])) {
                $spyPic = (int)$dataarray[$idx - 1];
            }
            break;
        }
    }
}

// ======================== BASIC SETTINGS ========================
$heroSentAtt = 0;
$heroDeadAtt = 0;
if ($spyIndex !== null) {
    // In scout reports, spyPic is at ($spyIndex - 1) and spyData is at $spyIndex.
    // The attacker hero (t11) is located immediately after spyData:
    if (isset($dataarray[$spyIndex + 1]) && is_numeric($dataarray[$spyIndex + 1]) && (int)$dataarray[$spyIndex + 1] > 0) {
        $heroSentAtt = (int)$dataarray[$spyIndex + 1];
        $heroDeadAtt = (isset($dataarray[$spyIndex + 2]) && is_numeric($dataarray[$spyIndex + 2])) ? (int)$dataarray[$spyIndex + 2] : 0;
    }
} else {
    // 10-tribe layout has attacker hero sent at index 254, dead at 255.
    // Legacy / alternate layouts have it at index 178/179 or 270/271.
    if (isset($dataarray[254]) && is_numeric($dataarray[254]) && (int)$dataarray[254] > 0) {
        $heroSentAtt = (int)$dataarray[254];
        $heroDeadAtt = (isset($dataarray[255]) && is_numeric($dataarray[255])) ? (int)$dataarray[255] : 0;
    } elseif (isset($dataarray[270]) && is_numeric($dataarray[270]) && (int)$dataarray[270] > 0) {
        $heroSentAtt = (int)$dataarray[270];
        $heroDeadAtt = (int)($dataarray[271] ?? 0);
    } elseif (isset($dataarray[272]) && is_numeric($dataarray[272]) && (int)$dataarray[272] > 0) {
        $heroSentAtt = (int)$dataarray[272];
        $heroDeadAtt = (int)($dataarray[273] ?? 0);
    } elseif (isset($dataarray[178]) && is_numeric($dataarray[178]) && (int)$dataarray[178] > 0) {
        $heroSentAtt = (int)$dataarray[178];
        $heroDeadAtt = (int)($dataarray[179] ?? 0);
    }
}
// An army can only contain at most 1 hero (safeguard against legacy desync/offset reading)
$heroSentAtt = min(1, max(0, $heroSentAtt));
$heroDeadAtt = min(1, max(0, $heroDeadAtt));
$hasHero = ($heroSentAtt > 0);
$colspan = $hasHero ? 11 : 10;

// Spy detection
$spy = $isScoutNotice && (($spyData !== null) || (!empty($dataarray[269]) && !empty($dataarray[268]) && empty($dataarray[287])));

// ======================== URL SETUP ========================

// detectare admin REAL (nu variabilă nesigură)
$isAdmin = (isset($session) && isset($session->access) && $session->access >= 8);

if ($isAdmin) {
    $mapUrl = "Admin/admin.php?p=village&did=";
    $playerUrl = "Admin/admin.php?p=player&uid=";
} else {
    $mapUrl = "karte.php?d=";
    $playerUrl = "spieler.php?uid=";
}

// ======================== ATTACKER DATA (CACHED) ========================
$attackerId = $dataarray[0];
$attackerName = $database->getUserField($attackerId, 'username', 0);
$attackerUid  = $database->getUserField($attackerId, 'id', 0);

if ($attackerName != "[?]") {
    $user_url = "<a href=\"".$playerUrl.$attackerUid."\">".$attackerName."</a>";
} else {
    $user_url = "<font color=\"grey\"><b>[?]</b></font>";
}

$fromVillage = $database->getVillageField($dataarray[1], 'name');

if ($fromVillage != "[?]") {
    $from_url = "<a href=\"".$mapUrl.$dataarray[1]."&c=".$generator->getMapCheck($dataarray[1])."\">".$fromVillage."</a>";
} else {
    $from_url = "<font color=\"grey\"><b>[?]</b></font>";
}

// ======================== DEFENDER DATA (CACHED) ========================
$defId = $dataarray[28];
$defName = $database->getUserField($defId, 'username', 0);
$defUid  = $database->getUserField($defId, 'id', 0);

if ($defName != "[?]") {
    $defuser_url = "<a href=\"".$playerUrl.$defUid."\">".$defName."</a>";
} else {
    $defuser_url = "<font color=\"grey\"><b>[?]</b></font>";
}

$defVillageName = $database->getVillageField($dataarray[29], 'name');

if ($database->isVillageOases($dataarray[29])) {
    $deffrom_url = "<a href=\"".$mapUrl.$dataarray[29]."&c=".$generator->getMapCheck($dataarray[29])."\">".$dataarray[30]."</a>";
} elseif ($defVillageName != "[?]") {
    $deffrom_url = "<a href=\"".$mapUrl.$dataarray[29]."&c=".$generator->getMapCheck($dataarray[29])."\">".$defVillageName."</a>";
} elseif (!empty($dataarray[30]) && $dataarray[30] != "[?]") {
    $deffrom_url = "<a href=\"".$mapUrl.$dataarray[29]."&c=".$generator->getMapCheck($dataarray[29])."\">".htmlspecialchars($dataarray[30])."</a>";
} else {
    $deffrom_url = "<font color=\"grey\"><b>[?]</b></font>";
}

// ======================== HTML START ========================
?>
<style>
img.u91, img.u92, img.u93, img.u94, img.u95, img.u96, img.u97, img.u98, img.u99, img.u100,
.unit.u91, .unit.u92, .unit.u93, .unit.u94, .unit.u95, .unit.u96, .unit.u97, .unit.u98, .unit.u99, .unit.u100 {
    background-image: url('img/un/u/v10_nusantara2.gif?v=20261023c') !important;
}
</style>
<table cellpadding="1" cellspacing="1" id="report_surround">
<thead>
<tr>
    <th><?php echo SUBJECT; ?>:</th>
    <th><?php echo tz_loc_topic($message->readingNotice['topic']); ?></th>
</tr>
<tr>
    <?php $date = $generator->procMtime($message->readingNotice['time']); ?>
    <td class="sent"><?php echo TZ_SENT; ?></td>
    <td><?php echo ON; ?> <span><?php echo $date[0]." ".TZ_AT." ".$date[1]; ?></span> <span><?php echo TZ_HOUR; ?></span></td>
</tr>
</thead>

<tbody>
<tr><td colspan="2" class="empty"></td></tr>
<tr><td colspan="2" class="report_content">

<table cellpadding="1" cellspacing="1" id="attacker">
<thead>
<tr>
    <td class="role"><?php echo ATTACKER; ?></td>
    <td colspan="<?php echo $colspan ?>">
        <?php echo $user_url; ?> <?php echo $from_url ? FROM_THE_VILL.' '.$from_url : ''; ?>
    </td>
</tr>
</thead>

<tbody class="units">
<tr>
<td>&nbsp;</td>

<?php
$tribe = (!empty($dataarray[2]) && is_numeric($dataarray[2])) ? (int)$dataarray[2] : 1;
$start = ($tribe - 1) * 10 + 1;

// UNIT ICONS
for ($i = $start; $i <= ($start + 9); $i++) {
    $unitName = $technology->getUnitName($i);
    echo "<td><img src=\"img/x.gif\" class=\"unit u$i\" title=\"$unitName\" alt=\"$unitName\" /></td>";
}

if ($hasHero) {
    echo "<td><img src=\"img/x.gif\" class=\"unit uhero\" title=\"".RC_HERO."\" alt=\"".RC_HERO."\" /></td>";
}

echo "</tr><tr><th>".TROOPS."</th>";

// TROOPS
for ($i = 3; $i <= 12; $i++) {
    echo ($dataarray[$i] == 0)
        ? "<td class=\"none\">0</td>"
        : "<td>".$dataarray[$i]."</td>";
}

if ($hasHero) {
    echo "<td>".$heroSentAtt."</td>";
}

// CASUALTIES
echo "<tr><th>".CASUALTIES."</th>";

for ($i = 13; $i <= 22; $i++) {
    echo ($dataarray[$i] == 0)
        ? "<td class=\"none\">0</td>"
        : "<td>".$dataarray[$i]."</td>";
}

if ($hasHero) {
    $tdclass = ($heroDeadAtt == 0) ? 'class="none"' : '';
    echo "<td $tdclass>".$heroDeadAtt."</td>";
}

// PRISONERS (dynamic start offset with safe int cast)
if (count($dataarray) >= 270) {
    $trapStart = 276;
} elseif (count($dataarray) >= 240) {
    $trapStart = 258;
} elseif (count($dataarray) >= 200) {
    $trapStart = 274;
} else {
    $trapStart = 182;
}

// Validate prisoners to prevent shifted siege unit IDs (e.g. 57, 58) or text strings from displaying as prisoners
$siegeUnitIds = [7, 8, 9, 17, 18, 19, 27, 28, 29, 37, 38, 39, 47, 48, 49, 57, 58, 59, 67, 68, 69, 77, 78, 79, 87, 88, 89, 97, 98, 99];
$hasRealPrisoners = false;
$validTrapCounts = [];
for ($ti = $trapStart; $ti <= $trapStart + 9; $ti++) {
    $val = $dataarray[$ti] ?? null;
    if ($val === null || !is_numeric($val) || (int)$val < 0) {
        $validTrapCounts[$ti] = 0;
        continue;
    }
    $intVal = (int)$val;
    $nextVal = $dataarray[$ti + 1] ?? null;
    // If intVal is a siege unit ID and next element is text, it is a shifted siege weapon field, not a prisoner count!
    if (in_array($intVal, $siegeUnitIds, true) && is_string($nextVal) && !is_numeric($nextVal) && strlen($nextVal) > 3) {
        $validTrapCounts[$ti] = 0;
        continue;
    }
    $validTrapCounts[$ti] = $intVal;
    if ($intVal > 0) {
        $hasRealPrisoners = true;
    }
}

if (!$spy && $hasRealPrisoners) {
    echo "</tr><tr><th>".PRISONERS."</th>";

    for ($i = $trapStart; $i <= $trapStart + 9; $i++) {
        $tVal = $validTrapCounts[$i] ?? 0;
        echo ($tVal == 0)
            ? "<td class=\"none\">0</td>"
            : "<td>".$tVal."</td>";
    }

    if ($hasHero) {
        $tHeroVal = is_numeric($dataarray[$trapStart + 10] ?? null) ? (int)$dataarray[$trapStart + 10] : 0;
        $tdclass = ($tHeroVal == 0) ? 'class="none"' : '';
        echo "<td $tdclass>".$tHeroVal."</td>";
    }
}
?>
</tr>
</tbody>

<?php
// ======================== SPECIAL ACTIONS ========================
$catpUnits = [8, 18, 28, 38, 48, 58, 68, 78, 88, 98];
$ramUnits  = [7, 17, 27, 37, 47, 57, 67, 77, 87, 97];
$chiefUnits = [9, 19, 29, 39, 49, 59, 69, 79, 89, 99];

// Standard layout index offsets (10 tribes with 10-tribe hero casualties vs intermediate vs legacy 5 tribes)
if (count($dataarray) >= 270) {
    $ramUnitIdx   = 264; $ramInfoIdx   = 265;
    $catpUnitIdx  = 266; $catpInfoIdx  = 267;
    $chiefUnitIdx = 268; $chiefInfoIdx = 269;
    $troopInfoIdx = 288;
} elseif (count($dataarray) >= 240) {
    $ramUnitIdx   = 246; $ramInfoIdx   = 247;
    $catpUnitIdx  = 248; $catpInfoIdx  = 249;
    $chiefUnitIdx = 250; $chiefInfoIdx = 251;
    $troopInfoIdx = 271;
} else {
    $ramUnitIdx   = 170; $ramInfoIdx   = 171;
    $catpUnitIdx  = 172; $catpInfoIdx  = 173;
    $chiefUnitIdx = 174; $chiefInfoIdx = 175;
    $troopInfoIdx = 193;
}

// 1. Ram Info Resolution (index lookup with dynamic token fallback)
$ramData = (!empty($dataarray[$ramInfoIdx]) && $dataarray[$ramInfoIdx] !== '?' && $dataarray[$ramInfoIdx] !== '0') ? $dataarray[$ramInfoIdx] : null;
$ramUnit = (!empty($dataarray[$ramUnitIdx]) && is_numeric($dataarray[$ramUnitIdx])) ? (int)$dataarray[$ramUnitIdx] : null;
if ($ramData === null) {
    foreach ($dataarray as $k => $v) {
        if (!is_string($v) || $v === '' || $v === '?' || $v === '0' || is_numeric($v)) continue;
        $prev = isset($dataarray[$k - 1]) && is_numeric($dataarray[$k - 1]) ? (int)$dataarray[$k - 1] : 0;
        if (in_array($prev, $ramUnits, true) ||
            (strpos($v, 'RC_WALL_') !== false || strpos($v, 'RC_NO_WALL') !== false || strpos($v, 'The ram does not work') !== false || stripos($v, 'berbek') !== false || stripos($v, 'ram does not work') !== false) ||
            ((stripos($v, 'wall') !== false || stripos($v, 'tembok') !== false || stripos($v, 'zidul') !== false || stripos($v, 'muralla') !== false || stripos($v, 'mauer') !== false) &&
             (stripos($v, 'damaged') !== false || stripos($v, 'rusak') !== false || stripos($v, 'destroyed') !== false || stripos($v, 'hancur') !== false || stripos($v, 'not damaged') !== false || stripos($v, 'tidak') !== false || stripos($v, 'avariat') !== false))
        ) {
            $ramData = $v;
            if ($prev > 0) $ramUnit = $prev;
            break;
        }
    }
}
if ($ramUnit === null || $ramUnit <= 0) {
    $ramUnit = ($tribe - 1) * 10 + 7;
}

if (!empty($ramData)) {
    $ramName = is_numeric($ramUnit) ? $technology->getUnitName($ramUnit) : (defined('U17') ? U17 : 'Ram');
?>
<tbody class="goods">
<tr>
<th><?php echo INFORMATION; ?></th>
<td colspan="<?php echo $colspan; ?>">
<img class="unit u<?php echo $ramUnit; ?>" src="img/x.gif" alt="<?php echo htmlspecialchars($ramName); ?>" title="<?php echo htmlspecialchars($ramName); ?>" />
<?php echo $ramData; ?>
</td>
</tr>
</tbody>
<?php }

// 2. Catapult Info Resolution (index lookup with dynamic token fallback)
$catpData = (!empty($dataarray[$catpInfoIdx]) && $dataarray[$catpInfoIdx] !== '?' && $dataarray[$catpInfoIdx] !== '0') ? $dataarray[$catpInfoIdx] : null;
$catpUnit = (!empty($dataarray[$catpUnitIdx]) && is_numeric($dataarray[$catpUnitIdx])) ? (int)$dataarray[$catpUnitIdx] : null;
if ($catpData === null) {
    foreach ($dataarray as $k => $v) {
        if (!is_string($v) || $v === '' || $v === '?' || $v === '0' || is_numeric($v)) continue;
        $prev = isset($dataarray[$k - 1]) && is_numeric($dataarray[$k - 1]) ? (int)$dataarray[$k - 1] : 0;
        if (in_array($prev, $catpUnits, true) ||
            (strpos($v, 'RC_DESTROYED') !== false || strpos($v, 'RC_NOT_DAMAGED') !== false || strpos($v, 'RC_DAMAGED_FROM_TO') !== false || strpos($v, 'RC_NO_BUILDINGS') !== false || strpos($v, 'RC_VILLAGE_') !== false) ||
            ((strpos($v, '<b>') !== false || stripos($v, 'level') !== false || stripos($v, 'tingkat') !== false) &&
             (stripos($v, 'destroyed') !== false || stripos($v, 'hancur') !== false || stripos($v, 'damaged') !== false || stripos($v, 'rusak') !== false || stripos($v, 'zerstört') !== false || stripos($v, 'distrus') !== false || stripos($v, 'détruit') !== false || stripos($v, 'destruid') !== false))
        ) {
            if (in_array($prev, $ramUnits, true) || in_array($prev, $chiefUnits, true) || stripos($v, 'wall') !== false || stripos($v, 'tembok') !== false || stripos($v, 'zidul') !== false || stripos($v, 'muralla') !== false || stripos($v, 'loyalty') !== false || stripos($v, 'loyalitas') !== false) {
                continue;
            }
            $catpData = $v;
            if ($prev > 0) $catpUnit = $prev;
            break;
        }
    }
}
if ($catpUnit === null || $catpUnit <= 0) {
    $catpUnit = ($tribe - 1) * 10 + 8;
}

if (!empty($catpData)) {
    $catpName = is_numeric($catpUnit) ? $technology->getUnitName($catpUnit) : (defined('U18') ? U18 : 'Catapult');
?>
<tbody class="goods">
<tr>
<th><?php echo INFORMATION; ?></th>
<td colspan="<?php echo $colspan; ?>">
<img class="unit u<?php echo $catpUnit; ?>" src="img/x.gif" alt="<?php echo htmlspecialchars($catpName); ?>" title="<?php echo htmlspecialchars($catpName); ?>" />
<?php echo $catpData; ?>
</td>
</tr>
</tbody>
<?php }

// 3. Chief / Senator / Loyalty Info Resolution (index lookup with dynamic token fallback)
$chiefData = (!empty($dataarray[$chiefInfoIdx]) && $dataarray[$chiefInfoIdx] !== '?' && $dataarray[$chiefInfoIdx] !== '0') ? $dataarray[$chiefInfoIdx] : null;
$chiefUnit = (!empty($dataarray[$chiefUnitIdx]) && is_numeric($dataarray[$chiefUnitIdx])) ? (int)$dataarray[$chiefUnitIdx] : null;
if ($chiefData === null) {
    foreach ($dataarray as $k => $v) {
        if (!is_string($v) || $v === '' || $v === '?' || $v === '0' || is_numeric($v)) continue;
        $prev = isset($dataarray[$k - 1]) && is_numeric($dataarray[$k - 1]) ? (int)$dataarray[$k - 1] : 0;
        if (in_array($prev, $chiefUnits, true) ||
            (strpos($v, 'RC_LOYALTY_') !== false || strpos($v, 'RC_NOT_ENOUGH_CP') !== false || strpos($v, 'RC_CANT_TAKEOVER') !== false || strpos($v, 'RC_RESIDENCE_') !== false || strpos($v, 'RC_NO_REDUCE_') !== false || strpos($v, 'RC_INHABITANTS_') !== false) ||
            (stripos($v, 'loyalty') !== false || stripos($v, 'loyalitas') !== false || stripos($v, 'loialitatea') !== false || stripos($v, 'lealtad') !== false)
        ) {
            $chiefData = $v;
            if ($prev > 0) $chiefUnit = $prev;
            break;
        }
    }
}
if ($chiefUnit === null || $chiefUnit <= 0) {
    $chiefUnit = ($tribe - 1) * 10 + 9;
}

if (!empty($chiefData)) {
    $chiefName = is_numeric($chiefUnit) ? $technology->getUnitName($chiefUnit) : (defined('U19') ? U19 : 'Chief');
?>
<tbody class="goods">
<tr>
<th><?php echo INFORMATION; ?></th>
<td colspan="<?php echo $colspan; ?>">
<img class="unit u<?php echo $chiefUnit; ?>" src="img/x.gif" alt="<?php echo htmlspecialchars($chiefName); ?>" title="<?php echo htmlspecialchars($chiefName); ?>" />
<?php echo $chiefData; ?>
</td>
</tr>
</tbody>
<?php }

if ($spyData !== null) {
?>
<tbody class="goods">
<tr>
<th><?php echo INFORMATION; ?></th>
<td colspan="<?php echo $colspan; ?>">
<?php if ($spyPic > 0) { ?>
<img class="unit u<?php echo $spyPic; ?>" src="img/x.gif" alt="" />
<?php } ?>
<?php echo $spyData; ?>
</td>
</tr>
</tbody>
<?php } elseif ($spy && !empty($dataarray[269])) {
?>
<tbody class="goods">
<tr>
<th><?php echo INFORMATION; ?></th>
<td colspan="<?php echo $colspan; ?>">
<?php echo $dataarray[269]; ?>
</td>
</tr>
</tbody>
<?php }

// 4. Troop Return Message Resolution
// "None of your soldiers returned" is ONLY relevant when viewing as the ATTACKER.
// If viewing as the defender, this message is suppressed so the defender does not mistakenly think their own troops were lost.
$sessionUid = (isset($session) && isset($session->uid)) ? (int)$session->uid : 0;
$isDefenderViewer = ($sessionUid > 0 && $sessionUid === (int)$defUid && (int)$defUid !== (int)$attackerUid);

if (!$isDefenderViewer) {
    $troopReturnMsg = (!empty($dataarray[$troopInfoIdx]) && $dataarray[$troopInfoIdx] !== '0' && $dataarray[$troopInfoIdx] !== '?') ? $dataarray[$troopInfoIdx] : null;
    if ($troopReturnMsg === null && !empty($dataarray[288]) && $dataarray[288] !== '0') {
        $troopReturnMsg = $dataarray[288];
    } elseif ($troopReturnMsg === null && !empty($dataarray[285]) && $dataarray[285] !== '0' && count($dataarray) < 270) {
        $troopReturnMsg = $dataarray[285];
    }
    if ($troopReturnMsg === null) {
        foreach ($dataarray as $v) {
            if (is_string($v) && (strpos($v, 'RC_NONE_RETURNED') !== false || stripos($v, 'soldiers returned') !== false || stripos($v, 'tidak ada yang kembali') !== false)) {
                $troopReturnMsg = $v;
                break;
            }
        }
    }
    if (!empty($troopReturnMsg)) {
    ?>
    <tbody class="goods">
    <tr>
    <th><?php echo INFORMATION; ?></th>
    <td colspan="<?php echo $colspan; ?>">
    <?php echo $troopReturnMsg; ?>
    </td>
    </tr>
    </tbody>
    <?php }
}

$heroInfoPic = null;
$heroInfoMsg = null;
if (!empty($dataarray[272]) && is_string($dataarray[272]) && strlen($dataarray[272]) > 3 && strpos($dataarray[272], ':') === false) {
    $heroInfoPic = 'hero';
    $heroInfoMsg = $dataarray[272];
} elseif (!empty($dataarray[288]) && !empty($dataarray[289])) {
    $heroInfoPic = $dataarray[288];
    $heroInfoMsg = $dataarray[289];
} else {
    // Dynamic fallback scan for hero info in $dataarray
    foreach ($dataarray as $k => $v) {
        if ($v === 'hero' && isset($dataarray[$k + 1]) && is_string($dataarray[$k + 1]) && strlen($dataarray[$k + 1]) > 3) {
            $heroInfoPic = 'hero';
            $heroInfoMsg = $dataarray[$k + 1];
            break;
        }
    }
}

if (!empty($heroInfoPic) && !empty($heroInfoMsg)) {
?>
<tbody class="goods">
<tr>
<th><?php echo INFORMATION; ?></th>
<td colspan="<?php echo $colspan; ?>">
<img class="unit u<?php echo $heroInfoPic; ?>" src="img/x.gif" alt="<?php echo U0; ?>" title="<?php echo U0; ?>" />
<?php echo $heroInfoMsg; ?>
</td>
</tr>
</tbody>
<?php 
}

// Bandage healing notice (T4 hero port)
$healedByBandage = 0;
$healedDefBandage = 0;
foreach ($dataarray as $entry) {
    if (is_string($entry)) {
        if (strpos($entry, 'BANDAGE:') === 0) {
            $healedByBandage = (int) substr($entry, 8);
        } elseif (strpos($entry, 'DEFBANDAGE:') === 0) {
            $healedDefBandage = (int) substr($entry, 11);
        }
    }
}
if ($healedByBandage > 0) {
?>
<tbody class="goods">
<tr>
<th><?php echo INFORMATION; ?></th>
<td colspan="<?php echo $colspan; ?>">
<span style="color:#15803d; font-weight:bold;">🩹 Pembalut (Bandage) Penyerang:</span>
Sebanyak <b><?php echo $healedByBandage; ?></b> prajurit penyerang berhasil disembuhkan dan pulang ke desa bersama Hero.
</td>
</tr>
</tbody>
<?php }
if ($healedDefBandage > 0) {
?>
<tbody class="goods">
<tr>
<th><?php echo INFORMATION; ?></th>
<td colspan="<?php echo $colspan; ?>">
<span style="color:#15803d; font-weight:bold;">🩹 Pembalut (Bandage) Bertahan:</span>
Sebanyak <b><?php echo $healedDefBandage; ?></b> prajurit bertahan berhasil disembuhkan dan tetap hidup di desa oleh Hero.
</td>
</tr>
</tbody>
<?php }

// Cage capture notice (T4 hero port)
$cageCaptureCount = 0;
$cageCapturedUnits = [];
foreach ($dataarray as $entry) {
    if (is_string($entry) && strpos($entry, 'CAGE:') === 0) {
        $cageDataStr = substr($entry, 5);
        $cageParts = explode(';', $cageDataStr);
        $cageCaptureCount = (int)($cageParts[0] ?? 0);
        if (count($cageParts) > 1) {
            for ($ci = 1; $ci <= 10; $ci++) {
                $uNum = 30 + $ci;
                $cnt = (int)($cageParts[$ci] ?? 0);
                if ($cnt > 0) {
                    $cageCapturedUnits[$uNum] = $cnt;
                }
            }
        }
        break;
    }
}
if ($cageCaptureCount > 0) {
?>
<tbody class="goods">
<tr>
<th><?php echo defined('INFORMATION') ? INFORMATION : 'Information'; ?></th>
<td colspan="<?php echo $colspan; ?>">
<div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:4px;">
    <span style="color:#0284c7; font-weight:bold;">🛖 Sangkar (Cage) Hewan Liar:</span>
    <span>Sebanyak <b><?php echo $cageCaptureCount; ?></b> hewan berhasil ditangkap dengan sangkar dan langsung ditempatkan sebagai pasukan pelindung desa tanpa pertempuran.</span>
</div>
<?php if (!empty($cageCapturedUnits)) { ?>
<div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin-top:4px;">
<?php foreach ($cageCapturedUnits as $uId => $uQty) { 
    $uName = (isset($technology) && is_object($technology)) ? $technology->getUnitName($uId) : (defined('U'.$uId) ? constant('U'.$uId) : 'Unit '.$uId);
?>
    <span style="display:inline-flex; align-items:center; gap:5px; background:#f0f9ff; border:1px solid #bae6fd; border-radius:4px; padding:3px 8px; font-size:12px;">
        <img class="unit u<?php echo $uId; ?>" src="img/x.gif" alt="<?php echo htmlspecialchars($uName); ?>" title="<?php echo htmlspecialchars($uName); ?>" />
        <b><?php echo $uQty; ?></b> <?php echo htmlspecialchars($uName); ?>
    </span>
<?php } ?>
</div>
<?php } ?>
</td>
</tr>
</tbody>
<?php }

if (!empty($dataarray[287])) {
?>
<tbody class="goods">
<tr>
<th><?php echo INFORMATION; ?></th>
<td colspan="<?php echo $colspan; ?>">
<?php echo $dataarray[287]; ?>
</td>
</tr>
</tbody>
<?php }

// ======================== OASIS NATURE BOUNTY HUNTER ========================
$oasisBountyData = null;
// 1. Check for tagged token 'OASISBOUNTY:awarded;daily_total;daily_cap;animals_killed;capped'
foreach ($dataarray as $entry) {
    if (is_string($entry) && strpos($entry, 'OASISBOUNTY:') === 0) {
        $bParts = explode(';', substr($entry, 12));
        $oasisBountyData = [
            'awarded'        => (int)($bParts[0] ?? 0),
            'daily_total'    => (int)($bParts[1] ?? 0),
            'daily_cap'      => (int)($bParts[2] ?? 150),
            'animals_killed' => (int)($bParts[3] ?? 0),
            'capped'         => !empty($bParts[4]),
        ];
        break;
    }
}

// 2. Dynamic backward-compatible detection for existing reports:
if ($oasisBountyData === null && file_exists(dirname(__DIR__, 2) . '/GameEngine/OasisBounty.php')) {
    require_once dirname(__DIR__, 2) . '/GameEngine/OasisBounty.php';
    $isOasisDef = ($dataarray[34] == 4 || (isset($database) && $database->isVillageOases($dataarray[29])));
    $heroPresent = (!empty($hasHero) || (!empty($dataarray[284]) && $dataarray[284] > 0));
    
    if ($isOasisDef && $heroPresent) {
        $killedAnimals = [];
        $animalCount = 0;
        for ($ai = 0; $ai < 10; $ai++) {
            $dead = max(0, (int)($dataarray[45 + $ai] ?? 0));
            if ($dead > 0) {
                $killedAnimals[31 + $ai] = $dead;
                $animalCount += $dead;
            }
        }
        if ($animalCount > 0) {
            $potBounty = OasisBounty::calculateBounty($killedAnimals);
            $curDaily = OasisBounty::getDailyEarned((int)$attackerUid);
            $oasisBountyData = [
                'awarded'        => min($potBounty, max(0, 150 - max(0, $curDaily - $potBounty))),
                'daily_total'    => $curDaily,
                'daily_cap'      => OasisBounty::DAILY_CAP,
                'animals_killed' => $animalCount,
                'capped'         => ($curDaily >= 150)
            ];
            if ($oasisBountyData['awarded'] <= 0 && $curDaily > 0) {
                $oasisBountyData['awarded'] = min($potBounty, $curDaily);
            }
        }
    }
}
?>

<?php if (!empty($oasisBountyData) && ($oasisBountyData['animals_killed'] > 0 || $oasisBountyData['awarded'] > 0)): ?>
<tbody class="goods">
<tr>
<th style="vertical-align: middle; background: #ecfdf5; color: #065f46; border-right: 1.5px solid #a7f3d0;"><?php echo defined('BOUNTY') ? BOUNTY : 'Bounty'; ?></th>
<td colspan="<?php echo $colspan; ?>" style="background: #f0fdf4; padding: 10px 14px; border: 1.5px solid #86efac; border-radius: 6px;">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
        <div style="display: flex; align-items: center; gap: 10px;">
            <span style="font-size: 26px;">🏹</span>
            <div>
                <div style="font-weight: 800; font-size: 13px; color: #166534; display: flex; align-items: center; gap: 6px;">
                    <span>Pemburu Hewan Liar (Oasis Nature Bounty)</span>
                    <span style="background: #15803d; color: #fff; font-size: 10px; padding: 2px 7px; border-radius: 10px; font-weight: bold;">
                        +<?php echo number_format($oasisBountyData['awarded']); ?> Silver
                    </span>
                    <?php if (!empty($oasisBountyData['capped'])): ?>
                        <span style="background: #f59e0b; color: #fff; font-size: 10px; padding: 2px 6px; border-radius: 10px;">Max Cap</span>
                    <?php endif; ?>
                </div>
                <div style="font-size: 11px; color: #15803d; margin-top: 2px;">
                    Hero memimpin perburuan: <b><?php echo number_format($oasisBountyData['animals_killed']); ?></b> hewan buas ditumpas. Koin perak langsung masuk ke kantong Hero!
                </div>
            </div>
        </div>
        <div style="text-align: right; background: #ffffff; border: 1px solid #bbf7d0; border-radius: 8px; padding: 6px 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
            <div style="font-size: 9.5px; color: #64748b; font-weight: bold; text-transform: uppercase;">Perolehan Hari Ini</div>
            <div style="font-size: 13px; font-weight: 800; color: #047857;">
                🪙 <?php echo number_format($oasisBountyData['daily_total']); ?> / <?php echo number_format($oasisBountyData['daily_cap']); ?>
            </div>
            <div style="font-size: 9.5px; color: #16a34a;">
                <?php 
                $sisa = max(0, $oasisBountyData['daily_cap'] - $oasisBountyData['daily_total']);
                echo "Sisa kuota: <b>" . number_format($sisa) . " Silver</b>";
                ?>
            </div>
        </div>
    </div>
</td>
</tr>
</tbody>
<?php endif; ?>

<?php
// Bounty / Plunder is shown for all non-scout combat attacks, including when sending Chiefs / Rams / Catapults.
// In legacy 5-tribe reports, indices 176/177 held spy info. In 10-tribe reports, index 268/269 held Chief data,
// which previously caused bounty to be hidden whenever a Chief was present in the attack.
if (!$spy && !$isScoutNotice && isset($dataarray[23])) { ?>
<tbody class="goods">
<tr>
<th><?php echo BOUNTY; ?></th>
<td colspan="<?php echo $colspan; ?>">
<div class="res">
<img class="r1" src="img/x.gif" /><?php echo $dataarray[23]; ?> |
<img class="r2" src="img/x.gif" /><?php echo $dataarray[24]; ?> |
<img class="r3" src="img/x.gif" /><?php echo $dataarray[25]; ?> |
<img class="r4" src="img/x.gif" /><?php echo $dataarray[26]; ?>
</div>
<div class="carry">
<?php echo ($dataarray[23]+$dataarray[24]+$dataarray[25]+$dataarray[26])."/".$dataarray[27]; ?>
</div>
</td>
</tr>
</tbody>
<?php } ?>
</table>

<?php
// ======================== DEFENDER LOOP ========================
$defArray = [1, $dataarray[55], $dataarray[76], $dataarray[97], $dataarray[118], $dataarray[139], $dataarray[160], $dataarray[181], $dataarray[202], $dataarray[223]];
$targetTribe = $dataarray[34];

foreach ($defArray as $index => $value) {

    if ($value == 0) continue;

    $heroIndex = ($index == 0 ? 274 : 244 + ($index - 1));
    $heroDeadIndex = ($index == 0 ? 1 : 10);

    $target = ($index == 0 ? $targetTribe : $index) - 1;
    $start = $target * 10 + 1;
    $troopsStart = $index * 21 + 35;

    // Safety guard: if reinforcement row has 0 troops and 0 heroes, skip to prevent phantom empty reinforcement
    if ($index > 0) {
        $reinfTroopSum = 0;
        for ($k = $troopsStart; $k <= $troopsStart + 9; $k++) {
            $reinfTroopSum += (int)($dataarray[$k] ?? 0);
        }
        $reinfHeroCount = (int)($dataarray[$heroIndex] ?? 0);
        if ($reinfTroopSum === 0 && $reinfHeroCount === 0) {
            continue;
        }
    }
?>
<table cellpadding="1" cellspacing="1" class="defender">
<thead>
<tr>
<td class="role"><?php echo DEFENDER; ?></td>
<td colspan="<?php echo (!empty($dataarray[$heroIndex])) ? 11 : 10; ?>">
<?php echo ($index == 0) ? $defuser_url." ".FROM_THE_VILL." ".$deffrom_url : REINFORCEMENT; ?>
</td>
</tr>
</thead>

<tbody class="units">
<tr>
<td>&nbsp;</td>

<?php
for ($i = $start; $i <= ($start + 9); $i++) {
    $unitName = $technology->getUnitName($i);
    echo "<td><img src=\"img/x.gif\" class=\"unit u$i\" title=\"$unitName\" alt=\"$unitName\" /></td>";
}

if (!empty($dataarray[$heroIndex])) {
    echo "<td><img src=\"img/x.gif\" class=\"unit uhero\" /></td>";
}

echo "</tr><tr><th>".TROOPS."</th>";

for ($i = $troopsStart; $i <= $troopsStart + 9; $i++) {
    echo ($dataarray[$i] == 0)
        ? "<td class=\"none\">0</td>"
        : "<td>".$dataarray[$i]."</td>";
}

if (!empty($dataarray[$heroIndex])) {
    echo "<td>".$dataarray[$heroIndex]."</td>";
}

echo "<tr><th>".CASUALTIES."</th>";

for ($i = $troopsStart + 10; $i <= $troopsStart + 19; $i++) {
    echo ($dataarray[$i] == 0)
        ? "<td class=\"none\">0</td>"
        : "<td>".$dataarray[$i]."</td>";
}

// SAFE FIX: avoid undefined variable warning
$tdclass1 = '';

if (!empty($dataarray[$heroIndex])) {
    $tdclass1 = ($dataarray[$heroIndex + $heroDeadIndex] == 0) ? 'class="none"' : '';
    echo "<td $tdclass1>".$dataarray[$heroIndex + $heroDeadIndex]."</td>";
}
?>
</tr>
</tbody>
</table>
<?php } ?>

<?php
// ======================== NUSANTARA REINFORCEMENT ========================
$nusReinfData = null;
foreach ($dataarray as $item) {
    if (is_string($item) && strpos($item, 'NUSREINF:') === 0) {
        $parts = explode(';', substr($item, 9));
        if (count($parts) >= 20) {
            $nusReinfData = [
                'send' => array_slice($parts, 0, 10),
                'dead' => array_slice($parts, 10, 10),
                'hero_send' => (int)($parts[20] ?? 0),
                'hero_dead' => (int)($parts[21] ?? 0)
            ];
        }
        break;
    }
}

if (!empty($nusReinfData)):
?>
<table cellpadding="1" cellspacing="1" class="defender">
<thead>
<tr>
<td class="role"><?php echo DEFENDER; ?></td>
<td colspan="<?php echo (!empty($nusReinfData['hero_send'])) ? 11 : 10; ?>">
<?php echo REINFORCEMENT; ?>
</td>
</tr>
</thead>

<tbody class="units">
<tr>
<td>&nbsp;</td>

<?php
for ($i = 91; $i <= 100; $i++) {
    $unitName = $technology->getUnitName($i);
    echo "<td><img src=\"img/x.gif\" class=\"unit u$i\" title=\"$unitName\" alt=\"$unitName\" /></td>";
}

if (!empty($nusReinfData['hero_send'])) {
    echo "<td><img src=\"img/x.gif\" class=\"unit uhero\" /></td>";
}

echo "</tr><tr><th>".TROOPS."</th>";

for ($i = 0; $i < 10; $i++) {
    $val = $nusReinfData['send'][$i] ?? '0';
    echo ($val === '0' || $val === 0 || $val === '?')
        ? ($val === '?' ? "<td class=\"none\">?</td>" : "<td class=\"none\">0</td>")
        : "<td>".$val."</td>";
}

if (!empty($nusReinfData['hero_send'])) {
    echo "<td>".$nusReinfData['hero_send']."</td>";
}

echo "</tr><tr><th>".CASUALTIES."</th>";

for ($i = 0; $i < 10; $i++) {
    $val = $nusReinfData['dead'][$i] ?? '0';
    echo ($val === '0' || $val === 0 || $val === '?')
        ? ($val === '?' ? "<td class=\"none\">?</td>" : "<td class=\"none\">0</td>")
        : "<td>".$val."</td>";
}

if (!empty($nusReinfData['hero_send'])) {
    $tdclass1 = ($nusReinfData['hero_dead'] == 0) ? 'class="none"' : '';
    echo "<td $tdclass1>".$nusReinfData['hero_dead']."</td>";
}
?>
</tr>
</tbody>
</table>
<?php endif; ?>

<?php
// ======================== DEFENDER HERO CARD ========================
$defHeroData = null;
foreach ($dataarray as $item) {
    if (is_string($item) && strpos($item, 'DEFHERO:') === 0) {
        $parts = explode(';', substr($item, 8));
        if (count($parts) >= 9) {
            $defHeroData = [
                'present'   => (int)$parts[0],
                'name'      => $parts[1],
                'level'     => (int)$parts[2],
                'unit'      => (int)$parts[3],
                'lost_hp'   => (int)$parts[4],
                'rem_hp'    => (int)$parts[5],
                'xp_gained' => (int)$parts[6],
                'is_dead'   => (int)$parts[7],
                'reason'    => $parts[8]
            ];
        }
        break;
    }
}

// Fallback for older reports without DEFHERO: token in CSV payload
if ($defHeroData === null && !empty($defUid) && !empty($database->dblink)) {
    $hQ = mysqli_query($database->dblink, "SELECT heroid, name, level, unit, health, dead, wref FROM " . TB_PREFIX . "hero WHERE uid = " . (int)$defUid . " LIMIT 1");
    if ($hQ && $hRow = mysqli_fetch_assoc($hQ)) {
        $wasDefending = !empty($dataarray[272]);
        $wasDead = !empty($dataarray[273]);
        if ($wasDefending) {
            $defHeroData = [
                'present'   => 1,
                'name'      => $hRow['name'],
                'level'     => (int)$hRow['level'],
                'unit'      => (int)$hRow['unit'],
                'lost_hp'   => $wasDead ? 100 : 0,
                'rem_hp'    => (int)$hRow['health'],
                'xp_gained' => 0,
                'is_dead'   => $wasDead ? 1 : 0,
                'reason'    => 'fought'
            ];
        } else {
            $defHeroData = [
                'present'   => 0,
                'name'      => $hRow['name'],
                'level'     => (int)$hRow['level'],
                'unit'      => (int)$hRow['unit'],
                'lost_hp'   => 0,
                'rem_hp'    => (int)$hRow['health'],
                'xp_gained' => 0,
                'is_dead'   => (int)$hRow['dead'],
                'reason'    => ((int)$hRow['dead'] == 1) ? 'dead' : 'away'
            ];
        }
    }
}

if (!empty($defHeroData) && ($defHeroData['reason'] ?? '') !== 'none' && $targetTribe != 4):
?>
<table cellpadding="1" cellspacing="1" class="defender" style="margin-top: 10px; border: 1.5px solid <?= ($defHeroData['present'] ? '#10b981' : '#cbd5e1') ?>;">
<thead>
<tr>
<td class="role" style="font-weight: bold; background: <?= ($defHeroData['present'] ? '#d1fae5; color: #065f46; border-color: #a7f3d0;' : '#f1f5f9; color: #475569; border-color: #e2e8f0;') ?>">
    👑 Pahlawan
</td>
<td colspan="<?php echo $colspan; ?>" style="background: <?= ($defHeroData['present'] ? 'linear-gradient(135deg, #ecfdf5 0%, #d1fae5 100%); color: #065f46; border-color: #a7f3d0;' : '#f8fafc; color: #475569; border-color: #e2e8f0;') ?>; font-weight: bold; padding: 5px 8px;">
    <?php if ($defHeroData['present']): ?>
        ⚔️ Pahlawan Bertahan: <b><?= htmlspecialchars($defHeroData['name']) ?></b> (Level <?= $defHeroData['level'] ?>) <?= FROM_THE_VILL . ' ' . $deffrom_url ?>
    <?php else: ?>
        🛡️ Pahlawan Bertahan <?= FROM_THE_VILL . ' ' . $deffrom_url ?>
    <?php endif; ?>
</td>
</tr>
</thead>
<tbody>
<tr>
<td colspan="<?php echo $colspan + 1; ?>" style="padding: 8px 12px; background: #fff;">
    <?php if ($defHeroData['present']): ?>
        <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px;">
            <div style="display: flex; align-items: center; gap: 8px;">
                <img class="unit uhero" src="img/x.gif" title="Hero" alt="Hero" style="vertical-align: middle;" />
                <span style="font-size: 13px; font-weight: bold; color: #1e293b;"><?= htmlspecialchars($defHeroData['name']) ?></span>
                <span style="font-size: 11px; color: #64748b;">(Level <?= $defHeroData['level'] ?>)</span>
            </div>
            <div style="display: flex; gap: 10px; font-size: 11.5px; align-items: center; flex-wrap: wrap;">
                <span style="background: #fee2e2; color: #991b1b; padding: 2px 7px; border-radius: 4px; font-weight: bold;">
                    💔 Hilang HP: -<?= $defHeroData['lost_hp'] ?>%
                </span>
                <span style="background: <?= ($defHeroData['rem_hp'] > 25 ? '#dcfce7; color: #166534;' : '#fef3c7; color: #92400e;') ?>; padding: 2px 7px; border-radius: 4px; font-weight: bold;">
                    ❤️ Sisa HP: <?= $defHeroData['rem_hp'] ?>%
                </span>
                <span style="background: #e0e7ff; color: #3730a3; padding: 2px 7px; border-radius: 4px; font-weight: bold;">
                    ⭐ +<?= $defHeroData['xp_gained'] ?> EXP
                </span>
                <?php if ($defHeroData['is_dead']): ?>
                    <span style="background: #ef4444; color: #fff; padding: 2px 7px; border-radius: 4px; font-weight: bold;">
                        ☠️ Gugur
                    </span>
                <?php else: ?>
                    <span style="background: #10b981; color: #fff; padding: 2px 7px; border-radius: 4px; font-weight: bold;">
                        🛡️ Selamat
                    </span>
                <?php endif; ?>
            </div>
        </div>
    <?php else: ?>
        <div style="font-size: 11.5px; color: #475569;">
            <?php if ($defHeroData['reason'] === 'dead'): ?>
                ⚠️ <b>Pahlawan tidak ikut bertahan</b>: Pahlawan <b><?= htmlspecialchars($defHeroData['name'] ?? '') ?></b> (Level <?= $defHeroData['level'] ?? 0 ?>) sedang <b>gugur (HP 0%)</b> saat serangan tiba dan belum dibangkitkan kembali di Rumah Pahlawan.
            <?php elseif ($defHeroData['reason'] === 'away'): ?>
                ℹ️ <b>Pahlawan tidak ikut bertahan</b>: Pahlawan <b><?= htmlspecialchars($defHeroData['name'] ?? '') ?></b> (Level <?= $defHeroData['level'] ?? 0 ?>) sedang berada di luar desa / tidak ditempatkan di desa ini saat serangan terjadi.
            <?php else: ?>
                ℹ️ <b>Pahlawan tidak ikut bertahan</b>: Pemain belum memiliki pahlawan aktif.
            <?php endif; ?>
        </div>
    <?php endif; ?>
</td>
</tr>
</tbody>
</table>
<?php endif; ?>

<?php
// ======================== MERCENARY GARRISON ========================
$mercData = null;
foreach ($dataarray as $item) {
    if (is_string($item) && strpos($item, 'MERC:') === 0) {
        $parts = explode(';', substr($item, 5));
        if (count($parts) >= 8) {
            $mTroops = [
                1 => (int)$parts[0],
                2 => (int)$parts[1],
                3 => (int)$parts[2],
                4 => (int)$parts[3]
            ];
            $mDead = [
                1 => (int)$parts[4],
                2 => (int)$parts[5],
                3 => (int)$parts[6],
                4 => (int)$parts[7]
            ];
            $totT = array_sum($mTroops);
            if ($totT > 0) {
                $mercData = [
                    'troops' => $mTroops,
                    'dead'   => $mDead,
                    'total_troops' => $totT,
                    'total_dead'   => array_sum($mDead)
                ];
            }
        }
        break;
    }
}

// Fallback for older reports without MERC: tag in CSV payload
if ($mercData === null && !empty($dataarray[29])) {
    $defWid = (int)$dataarray[29];
    if (file_exists(dirname(__DIR__, 2) . '/GameEngine/Mercenary.php')) {
        require_once dirname(__DIR__, 2) . '/GameEngine/Mercenary.php';
        $curGarrison = Mercenary::getGarrison($defWid);
        if (!empty($curGarrison['total_troops']) && $curGarrison['total_troops'] > 0) {
            // Estimate casualties based on defender regular losses ratio
            $defSendTot = 0;
            $defDeadTot = 0;
            for ($k = 35; $k <= 44; $k++) {
                $defSendTot += (int)($dataarray[$k] ?? 0);
            }
            for ($k = 45; $k <= 54; $k++) {
                $defDeadTot += (int)($dataarray[$k] ?? 0);
            }
            $ratio = ($defSendTot > 0) ? min(1.0, max(0.0, $defDeadTot / $defSendTot)) : 0.0;

            $d1 = (int)round($curGarrison['m1'] * $ratio);
            $d2 = (int)round($curGarrison['m2'] * $ratio);
            $d3 = (int)round($curGarrison['m3'] * $ratio);
            $d4 = (int)round($curGarrison['m4'] * $ratio);

            $mTroops = [
                1 => $curGarrison['m1'] + $d1,
                2 => $curGarrison['m2'] + $d2,
                3 => $curGarrison['m3'] + $d3,
                4 => $curGarrison['m4'] + $d4
            ];
            $mDead = [
                1 => $d1,
                2 => $d2,
                3 => $d3,
                4 => $d4
            ];
            $mercData = [
                'troops' => $mTroops,
                'dead'   => $mDead,
                'total_troops' => array_sum($mTroops),
                'total_dead'   => array_sum($mDead)
            ];
        }
    }
}

if (!empty($mercData) && $mercData['total_troops'] > 0):
?>
<table cellpadding="1" cellspacing="1" class="defender" style="margin-top: 10px; border: 1.5px solid #38bdf8;">
<thead>
<tr>
<td class="role" style="font-weight: bold; background: #e0f2fe; color: #0369a1; border-color: #bae6fd;">
    🛡️ <?php echo defined('MERCENARY') ? MERCENARY : 'Mercenary'; ?>
</td>
<td colspan="<?php echo $colspan; ?>" style="background: linear-gradient(135deg, #f0f9ff 0%, #e0f2fe 100%); color: #0369a1; font-weight: bold; padding: 5px 8px; border-color: #bae6fd;">
    ⚔️ Tentara Bayaran (Mercenary Garrison) <?php echo FROM_THE_VILL . ' ' . $deffrom_url; ?>
</td>
</tr>
</thead>

<tbody class="units">
<tr>
<td>&nbsp;</td>
<td style="text-align:center; padding: 4px 2px;"><span style="font-size:16px;">🛡️</span><br/><span style="font-size:9.5px; font-weight:bold; color:#1e293b;">Garda Zirah</span></td>
<td style="text-align:center; padding: 4px 2px;"><span style="font-size:16px;">🏹</span><br/><span style="font-size:9.5px; font-weight:bold; color:#1e293b;">Pemanah Aegis</span></td>
<td style="text-align:center; padding: 4px 2px;"><span style="font-size:16px;">🐎</span><br/><span style="font-size:9.5px; font-weight:bold; color:#1e293b;">Ksatria Templar</span></td>
<td style="text-align:center; padding: 4px 2px;"><span style="font-size:16px;">🏛️</span><br/><span style="font-size:9.5px; font-weight:bold; color:#1e293b;">Praetorian Elit</span></td>
<?php for ($e = 5; $e <= ($colspan - 1); $e++): ?>
<td class="none" style="opacity: 0.25;">?</td>
<?php endfor; ?>
</tr>
<tr>
<th><?php echo TROOPS; ?></th>
<?php for ($m = 1; $m <= 4; $m++): ?>
    <?php echo ($mercData['troops'][$m] == 0) ? '<td class="none">0</td>' : '<td><b>'.$mercData['troops'][$m].'</b></td>'; ?>
<?php endfor; ?>
<?php for ($e = 5; $e <= ($colspan - 1); $e++): ?>
<td class="none">0</td>
<?php endfor; ?>
</tr>
<tr>
<th><?php echo CASUALTIES; ?></th>
<?php for ($m = 1; $m <= 4; $m++): ?>
    <?php echo ($mercData['dead'][$m] == 0) ? '<td class="none">0</td>' : '<td style="color:#dc2626; font-weight:bold;">'.$mercData['dead'][$m].'</td>'; ?>
<?php endfor; ?>
<?php for ($e = 5; $e <= ($colspan - 1); $e++): ?>
<td class="none">0</td>
<?php endfor; ?>
</tr>
</tbody>
</table>
<?php endif; ?>

<?php
// Paranormal Guardian display in battle report
$paranormalData = null;
if (!empty($dataarray[29])) {
    $defWid = (int)$dataarray[29];
    if (file_exists(dirname(__DIR__, 2) . '/GameEngine/Paranormal.php')) {
        require_once dirname(__DIR__, 2) . '/GameEngine/Paranormal.php';
        $pSpirits = Paranormal::getVillageSpirits($defWid);
        $pTotal = (int)$pSpirits['pocong'] + (int)$pSpirits['kuntilanak'] + (int)$pSpirits['genderuwo'];
        if ($pTotal > 0) {
            $defSendTot = 0;
            $defDeadTot = 0;
            for ($k = 35; $k <= 44; $k++) {
                $defSendTot += (int)($dataarray[$k] ?? 0);
            }
            for ($k = 45; $k <= 54; $k++) {
                $defDeadTot += (int)($dataarray[$k] ?? 0);
            }
            $pRatio = ($defSendTot > 0) ? min(1.0, max(0.0, $defDeadTot / $defSendTot)) : 0.0;
            $dP = (int)round((int)$pSpirits['pocong'] * $pRatio);
            $dK = (int)round((int)$pSpirits['kuntilanak'] * $pRatio);
            $dG = (int)round((int)$pSpirits['genderuwo'] * $pRatio);

            $paranormalData = [
                'troops' => [
                    1 => (int)$pSpirits['pocong'] + $dP,
                    2 => (int)$pSpirits['kuntilanak'] + $dK,
                    3 => (int)$pSpirits['genderuwo'] + $dG
                ],
                'dead' => [
                    1 => $dP,
                    2 => $dK,
                    3 => $dG
                ],
                'total_troops' => $pTotal + $dP + $dK + $dG
            ];
        }
    }
}

if (!empty($paranormalData) && $paranormalData['total_troops'] > 0):
?>
<table cellpadding="1" cellspacing="1" class="defender" style="margin-top: 10px; border: 1.5px solid #a855f7;">
<thead>
<tr>
<td class="role" style="font-weight: bold; background: #f3e8ff; color: #7e22ce; border-color: #d8b4fe;">
    👻 Makhluk Gaib
</td>
<td colspan="<?php echo $colspan; ?>" style="background: linear-gradient(135deg, #faf5ff 0%, #f3e8ff 100%); color: #7e22ce; font-weight: bold; padding: 5px 8px; border-color: #d8b4fe;">
    🔮 Penjaga Mistis (Paranormal Guardians) <?php echo FROM_THE_VILL . ' ' . $deffrom_url; ?>
</td>
</tr>
</thead>

<tbody class="units">
<tr>
<td>&nbsp;</td>
<td style="text-align:center; padding: 4px 2px;"><span style="font-size:16px;">👻</span><br/><span style="font-size:9.5px; font-weight:bold; color:#581c87;">Pocong</span></td>
<td style="text-align:center; padding: 4px 2px;"><span style="font-size:16px;">👰</span><br/><span style="font-size:9.5px; font-weight:bold; color:#581c87;">Kuntilanak</span></td>
<td style="text-align:center; padding: 4px 2px;"><span style="font-size:16px;">👹</span><br/><span style="font-size:9.5px; font-weight:bold; color:#581c87;">Genderuwo</span></td>
<?php for ($e = 4; $e <= ($colspan - 1); $e++): ?>
<td class="none" style="opacity: 0.25;">?</td>
<?php endfor; ?>
</tr>
<tr>
<th><?php echo TROOPS; ?></th>
<?php for ($m = 1; $m <= 3; $m++): ?>
    <?php echo ($paranormalData['troops'][$m] == 0) ? '<td class="none">0</td>' : '<td><b>'.$paranormalData['troops'][$m].'</b></td>'; ?>
<?php endfor; ?>
<?php for ($e = 4; $e <= ($colspan - 1); $e++): ?>
<td class="none">0</td>
<?php endfor; ?>
</tr>
<tr>
<th><?php echo CASUALTIES; ?></th>
<?php for ($m = 1; $m <= 3; $m++): ?>
    <?php echo ($paranormalData['dead'][$m] == 0) ? '<td class="none">0</td>' : '<td style="color:#dc2626; font-weight:bold;">'.$paranormalData['dead'][$m].'</td>'; ?>
<?php endfor; ?>
<?php for ($e = 4; $e <= ($colspan - 1); $e++): ?>
<td class="none">0</td>
<?php endfor; ?>
</tr>
</tbody>
</table>
<?php endif; ?>

<?php
// ======================== COMBAT SIMULATOR BUTTON (SCOUT / SURVIVING DEFENDERS) ========================
if (!$isDefenderViewer) {
    $simTargets = [];
    $simUnits = [];

    foreach ($defArray as $index => $value) {
        if ($value == 0) continue;
        $tribeId = (int)($index == 0 ? $targetTribe : $index);
        if ($tribeId < 1 || $tribeId > 10) continue;
        $startUid = ($tribeId - 1) * 10 + 1;
        $troopsStart = $index * 21 + 35;

        for ($k = 0; $k < 10; $k++) {
            $sent = (int)($dataarray[$troopsStart + $k] ?? 0);
            $dead = (int)($dataarray[$troopsStart + 10 + $k] ?? 0);
            $alive = max(0, $sent - $dead);
            if ($alive > 0) {
                if (!in_array($tribeId, $simTargets, true)) {
                    $simTargets[] = $tribeId;
                }
                $uKey = 'u' . ($startUid + $k);
                $simUnits[$uKey] = ($simUnits[$uKey] ?? 0) + $alive;
            }
        }
    }

    if (!empty($nusReinfData)) {
        for ($k = 0; $k < 10; $k++) {
            $sentRaw = $nusReinfData['send'][$k] ?? '0';
            $deadRaw = $nusReinfData['dead'][$k] ?? '0';
            if (is_numeric($sentRaw)) {
                $alive = max(0, (int)$sentRaw - (is_numeric($deadRaw) ? (int)$deadRaw : 0));
                if ($alive > 0) {
                    if (!in_array(10, $simTargets, true)) {
                        $simTargets[] = 10;
                    }
                    $uKey = 'u' . (91 + $k);
                    $simUnits[$uKey] = ($simUnits[$uKey] ?? 0) + $alive;
                }
            }
        }
    }

    // For scout reports with 0 defender troops, still preselect the defender's tribe
    $tTribeInt = (int)$targetTribe;
    if (empty($simTargets) && ($isScoutNotice || $spy) && $tTribeInt >= 1 && $tTribeInt <= 10) {
        $simTargets[] = $tTribeInt;
    }

    if (!empty($simTargets) && (($isScoutNotice || $spy) || !empty($simUnits))) {
        $simParams = [
            'from' => 'report',
            'target' => implode(',', $simTargets),
        ];

        foreach ($simUnits as $uKey => $uAmt) {
            $simParams[$uKey] = $uAmt;
        }

        // Parse wall & residence/palace level from scout report if available
        $scoutText = is_string($spyData) ? $spyData : (string)($dataarray[269] ?? '');
        if ($scoutText !== '') {
            $wallTokens = ['RC_WALL_LEVEL'];
            if (defined('RC_WALL_LEVEL')) {
                $wallTokens[] = preg_quote((string)constant('RC_WALL_LEVEL'), '/');
            }
            if (preg_match('/(?:' . implode('|', $wallTokens) . ')[^0-9]*<b>(\d+)<\/b>/i', $scoutText, $wm)) {
                $wLvl = (int)$wm[1];
                if ($wLvl > 0) {
                    $simParams['wall'] = $wLvl;
                }
            }

            $palTokens = ['RC_RESIDENCE_LEVEL', 'RC_PALACE_LEVEL'];
            if (defined('RC_RESIDENCE_LEVEL')) {
                $palTokens[] = preg_quote((string)constant('RC_RESIDENCE_LEVEL'), '/');
            }
            if (defined('RC_PALACE_LEVEL')) {
                $palTokens[] = preg_quote((string)constant('RC_PALACE_LEVEL'), '/');
            }
            if (preg_match('/(?:' . implode('|', $palTokens) . ')[^0-9]*<b>(\d+)<\/b>/i', $scoutText, $pm)) {
                $pLvl = (int)$pm[1];
                if ($pLvl > 0) {
                    $simParams['palast'] = $pLvl;
                }
            }
        }

        // Include defender village population if it is a village (not oasis)
        $defWref = (int)($dataarray[29] ?? 0);
        if ($defWref > 0 && !$database->isVillageOases($defWref)) {
            $defPop = (int)$database->getVillageField($defWref, 'pop');
            if ($defPop > 0) {
                $simParams['ew2'] = $defPop;
            }
        }

        $simUrl = 'warsim.php?' . http_build_query($simParams, '', '&amp;');
        ?>
        <div style="margin: 10px 0 6px 0; text-align: right;">
            <a href="<?php echo $simUrl; ?>" style="display: inline-block; padding: 6px 12px; background: linear-gradient(180deg, #83b81a 0%, #64950d 100%); border: 1px solid #4d7309; border-radius: 4px; color: #ffffff; font-weight: bold; font-size: 11px; text-decoration: none; box-shadow: 0 1px 2px rgba(0,0,0,0.15);">
                🧮 Simulasi di Kalkulator Tempur
            </a>
        </div>
        <?php
    }
}
?>

<?php
// ======================== VETERAN RANKS BREAKDOWN ========================
if (file_exists(__DIR__ . '/veteran_breakdown.tpl')) {
    include __DIR__ . '/veteran_breakdown.tpl';
}
// ======================== ECONOMIC BATTLE ANALYSIS ========================
if (file_exists(dirname(__DIR__, 2) . '/GameEngine/BattleReportEconomy.php')) {
    require_once dirname(__DIR__, 2) . '/GameEngine/BattleReportEconomy.php';
    $viewerUid = (int)($session->uid ?? 0);
    $econAnalysis = BattleReportEconomy::calculate($dataarray, $viewerUid, false);
    echo BattleReportEconomy::renderHtml($econAnalysis);
}
?>

</td></tr></tbody></table>