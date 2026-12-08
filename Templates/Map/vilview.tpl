<?php

#################################################################################
##              -= YOU MAY NOT REMOVE OR CHANGE THIS NOTICE =-                 ##
## --------------------------------------------------------------------------- ##
##  Filename       : vilview.tpl                         	                   ##
##  Type           : In-Game Village View Backend                              ##
## --------------------------------------------------------------------------- ##
##  Developed by   : Dzoki & Advocaite & Donnchadh                             ##
##  Refactored by  : Shadow & Ferywir									       ##
##  Redesign by    : Shadow                                                    ##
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

?>

<div id="content" class="map">
<?php
// ---------- 0. SETUP ----------
$d = isset($_GET['d'])? (int)$_GET['d'] : 0;
$basearray = $database->getMInfo($d);
$baseId = isset($basearray['id'])? $basearray['id'] : 0;
$uinfo = $database->getVillage($baseId);
$isOasis = ($basearray['fieldtype'] == 0);

$oasis = array('conqured'=>0,'owner'=>0);
if ($isOasis) {
    $q = $database->dblink->query('SELECT conqured, owner FROM `'.TB_PREFIX.'odata` WHERE wref='.(int)$d);
    if($q) $oasis = $q->fetch_assoc();
}
$access = $session->access;
$oasislink = '';
$coords = "(".$basearray['x']."|".$basearray['y'].")";
$otext = $isOasis? ($oasis['conqured']? OCCUOASIS : UNOCCUOASIS) : '';

// Assassin Syndicate Sanctuary tile intercept
if (class_exists('Assassin') || file_exists(__DIR__ . '/../../GameEngine/Assassin.php')) {
    require_once __DIR__ . '/../../GameEngine/Assassin.php';
    if (Assassin::isSanctuary((int)$d)) {
        include __DIR__ . '/assassin_sanctuary.tpl';
        return;
    }
}

$isBanditCamp = false;
$banditData = null;
if (!$isOasis && !empty($basearray['occupied'])) {
    if (class_exists('BanditCamp') || file_exists(__DIR__ . '/../../GameEngine/BanditCamp.php')) {
        require_once __DIR__ . '/../../GameEngine/BanditCamp.php';
        $bcCheck = $database->query_return("SELECT * FROM " . TB_PREFIX . "bandit_camps WHERE wref = " . (int)$d . " AND status = 1 LIMIT 1");
        if (!empty($bcCheck[0])) {
            $isBanditCamp = true;
            $banditData = $bcCheck[0];
        }
    }
}

$isBastion = false;
$bastionEvent = null;
if (!$isOasis && ((int)$d === 20201 || ($basearray['x'] == 0 && $basearray['y'] == 0))) {
    if (class_exists('Bastion') || file_exists(__DIR__ . '/../../GameEngine/Bastion.php')) {
        require_once __DIR__ . '/../../GameEngine/Bastion.php';
        if (Bastion::isBastionVillage((int)$d)) {
            $isBastion = true;
            $bastionEvent = Bastion::getEvent();
        }
    }
}

// ---------- 1. FIELD ----------
$fieldMap = array(
    1=>'3-3-3-9', 2=>'3-4-5-6', 3=>'4-4-4-6', 4=>'4-5-3-6',
    5=>'5-3-4-6', 6=>'1-1-1-15', 7=>'4-4-3-7', 8=>'3-4-4-7',
    9=>'4-3-4-7', 10=>'3-5-4-6', 11=>'4-3-5-6', 12=>'5-4-3-6'
);
$tt = $isOasis? '' : (isset($fieldMap[$basearray['fieldtype']])? $fieldMap[$basearray['fieldtype']] : '');
$landd = $isOasis? array() : explode('-', $tt);

// ---------- 2. OASIS BONUS ----------
$oasisBonus = array(
    1=>array(array('r1',LUMBER,25)), 2=>array(array('r1',LUMBER,25)),
    3=>array(array('r1',LUMBER,25),array('r4',CROP,25)),
    4=>array(array('r2',CLAY,25)), 5=>array(array('r2',CLAY,25)),
    6=>array(array('r2',CLAY,25),array('r4',CROP,25)),
    7=>array(array('r3',IRON,25)), 8=>array(array('r3',IRON,25)),
    9=>array(array('r3',IRON,25),array('r4',CROP,25)),
    10=>array(array('r4',CROP,25)), 11=>array(array('r4',CROP,25)),
    12=>array(array('r4',CROP,50))
);
$bonusData = $isOasis? (isset($oasisBonus[$basearray['oasistype']])? $oasisBonus[$basearray['oasistype']] : array()) : array();
if ($isOasis) {
    $parts = array_map(function($b){ return "+".$b[2]."% ".$b[1]; }, $bonusData);
    $tt = implode(' and ', $parts).' '.PERHOUR;
}

// ---------- 3. HELPERE ----------
function tribeName($t){
    $m = array(1=>TRIBE1,2=>TRIBE2,3=>TRIBE3,4=>TRIBE4,5=>TRIBE5,6=>TRIBE6,7=>TRIBE7,8=>TRIBE8,9=>TRIBE9,10=>TRIBE10);
    return isset($m[$t])? $m[$t] : '';
}
function renderBonus($bonusData){
    foreach($bonusData as $b){
        $cls=$b[0]; $res=$b[1]; $pct=$b[2];
        echo '<tr><td class="ico"><img class="'.$cls.'" src="img/x.gif" title="'.$res.'"> '.$pct.'% '.$res.'</td></tr>';
    }
}
function renderReports($database,$generator,$session,$d,$limit,$typeMap=null){
    $where = $session->alliance? 'ally = '.(int)$session->alliance : 'uid = '.(int)$session->uid;
    $sql = 'SELECT ntype,id,topic,time FROM '.TB_PREFIX.'ndata WHERE ('.$limit.') AND '.$where.' AND toWref = '.(int)$d.' ORDER BY time DESC LIMIT 5';
    $res = $database->dblink->query($sql);
    if(!$res ||!$res->num_rows){ echo '<tr><td>'.THERENOINFO.'</td></tr>'; return; }
    while($row=$res->fetch_assoc()){
        $type = $row['ntype'];
        if($typeMap && isset($typeMap[$type])) $type = $typeMap[$type];
        if($type>=18 && $type<=22){
            $icon = '<img src="gpack/travian_default/img/scouts/'.$type.'.gif" alt="'.$row['topic'].'" title="'.$row['topic'].'">';
        } else {
            $icon = '<img src="img/x.gif" class="iReport iReport'.$row['ntype'].'" title="'.$row['topic'].'">';
        }
        $date = $generator->procMtime($row['time']);
        // Reports here are selected by `ally = session alliance` (shared alliance
        // reports) whenever the viewer is in an alliance, so they may be owned by
        // an ally rather than the viewer. berichte.php only renders such a report
        // when the `aid` param is present (its uid-owner branch fails for allies),
        // hence the blank page. Append &aid= like Alliance/attacks.tpl does.
        $link = 'berichte.php?id='.$row['id'].($session->alliance? '&amp;aid='.(int)$session->alliance : '');
        echo '<tr><td>'.$icon.' <a href="'.$link.'">'.$date[0].' '.substr($date[1],0,5).'</a></td></tr>';
    }
}
?>

<h1><?php
if ($isBanditCamp) {
    echo htmlspecialchars($banditData['name']);
} elseif ($isBastion) {
    echo '🏰 ' . htmlspecialchars($basearray['name']);
} elseif (!$isOasis) {
    echo !$basearray['occupied']? ABANDVALLEY : $basearray['name'];
} else {
    echo $oasis['conqured']? OCCUOASIS : UNOCCUOASIS;
}
echo ' '.$coords;
?></h1>

<?php if ($isBastion) { 
    $bStatus = (int)($bastionEvent['status'] ?? 0);
    $latestWinner = class_exists('Bastion') ? Bastion::getLatestWinner() : null;
    $statusText = '🕊️ Masa Damai / Cooldown';
    $statusBg = '#e2e8f0';
    $statusColor = '#334155';
    if ($bStatus === 1) {
        $bEnd = (int)($bastionEvent['event_end_time'] ?? 0);
        if ($bEnd <= 0 && (int)($bastionEvent['event_start_time'] ?? 0) > 0) {
            $bEnd = (int)$bastionEvent['event_start_time'] + (int)($bastionEvent['hold_duration'] ?? 43200);
        }
        $timeStr = $bEnd > 0 ? ' (Selesai ' . date('H:i', $bEnd) . ' WIB)' : '';
        $statusText = '⚔️ EVENT PEREBUTAN AKTIF' . $timeStr;
        $statusBg = '#fee2e2';
        $statusColor = '#991b1b';
    } elseif ($bStatus === 2) {
        $winName = $latestWinner ? $latestWinner['alliance_name'] . ' [' . $latestWinner['alliance_tag'] . ']' : 'Aliansi Pemenang';
        $statusText = '🏆 KEMENANGAN: ' . $winName . ' (Buff Aliansi Aktif)';
        $statusBg = '#fef3c7';
        $statusColor = '#92400e';
    } elseif ($bStatus === 3) {
        $nextSt = Bastion::getNextScheduledStartTime($bastionEvent, true);
        $timeStr = $nextSt ? ' (' . date('d M H:i', $nextSt) . ' WIB)' : '';
        $statusText = '⏳ EVENT TERJADWAL' . $timeStr;
        $statusBg = '#e0f2fe';
        $statusColor = '#075985';
    }
?>
<div style="margin: 6px 0 10px 0; padding: 7px 12px; background: <?php echo $statusBg; ?>; border: 1px solid rgba(0,0,0,0.12); border-radius: 6px; font-weight: bold; color: <?php echo $statusColor; ?>; font-size: 11px; display: flex; justify-content: space-between; align-items: center;">
    <span>🏰 <b>Benteng Kuno (0|0)</b> &nbsp;|&nbsp; <?php echo $statusText; ?></span>
    <a href="bastion.php" style="color: <?php echo $statusColor; ?>; text-decoration: underline; font-weight: bold; font-size: 11px;">Buka Balai Benteng &raquo;</a>
</div>
<?php } ?>

<?php if ($isBanditCamp) { ?>
<div style="margin: 6px 0 10px 0; padding: 6px 10px; background: #fff3cd; border: 1px solid #ffeeba; border-radius: 4px; font-weight: bold; color: #856404; font-size: 11px;">
    ⚔️ <?php echo BanditCamp::getTierLabel((int)$banditData['tier']); ?> &nbsp;|&nbsp; <?php echo BanditCamp::getTierStars((int)$banditData['tier']); ?>
</div>
<?php } ?>

<?php if($basearray['occupied'] && $basearray['capital']) echo '<div id="dmain">(capital)</div>';?>

<?php if ($isBanditCamp) { 
    $bTier = max(1, min(4, (int)$banditData['tier']));
    $campImg = file_exists(__DIR__ . "/../../img/bandit/camp_tier_{$bTier}.png")
        ? "img/bandit/camp_tier_{$bTier}.png"
        : "img/bandit/camp_tier_{$bTier}.jpg";
    $glowColor = ($bTier === 4) ? 'rgba(192, 57, 43, 0.55)' : (($bTier === 3) ? 'rgba(142, 68, 173, 0.55)' : (($bTier === 2) ? 'rgba(41, 128, 185, 0.55)' : 'rgba(39, 174, 96, 0.55)'));
?>
<img src="<?php echo $campImg; ?>" id="detailed_map" alt="<?php echo htmlspecialchars($banditData['name']); ?>" title="<?php echo htmlspecialchars($banditData['name']); ?>" style="width: 300px; height: 264px; object-fit: contain; background: transparent; border: none; filter: drop-shadow(0 6px 14px <?php echo $glowColor; ?>);" />
<?php } elseif ($isBastion) { 
    $bastionImg = "img/bastion/ancient_bastion.jpg";
?>
<div style="position: relative; display: inline-block;">
    <img src="<?php echo $bastionImg; ?>" id="detailed_map" alt="Benteng Kuno (0|0)" title="Benteng Kuno (0|0)" style="width: 300px; height: 264px; object-fit: cover; border-radius: 8px; border: 2px solid #78350f; box-shadow: 0 4px 14px rgba(0,0,0,0.35);" />
    <div style="position: absolute; bottom: 8px; left: 8px; right: 8px; background: rgba(0,0,0,0.85); color: #fef08a; padding: 4px 8px; border-radius: 5px; font-size: 10px; font-weight: bold; border: 1px solid rgba(254, 240, 138, 0.4); text-shadow: 0 1px 2px #000; display: flex; justify-content: space-between; align-items: center;">
        <span>🏰 BENTENG KUNO (0|0)</span>
        <?php if (!empty($latestWinner)): ?>
            <span style="color:#fde047; font-weight:normal; font-size:9.5px;">🏆 Juara: <b style="color:#fff;"><?php echo htmlspecialchars($latestWinner['alliance_tag']); ?></b> (<?php echo htmlspecialchars($latestWinner['leader_username']); ?>)</span>
        <?php endif; ?>
    </div>
</div>
<?php } elseif($uinfo && $uinfo['owner']==3 && $uinfo['name']==PLANVILLAGE){?>
<img src="img/x.gif" id="detailed_map" class="f99" alt="<?php echo PLANVILLAGE;?>">
<?php } else {
    $mapClass = $isOasis? 'w'.$basearray['oasistype'] : 'f'.$basearray['fieldtype'];
?>
<img src="img/x.gif" id="detailed_map" class="<?php echo $mapClass;?>" alt="<?php echo htmlspecialchars($tt);?>" title="<?php echo htmlspecialchars($tt);?>">
<?php }?>

<div id="map_details">
<?php if ($isBanditCamp) { ?>
    <table id="village_info" class="tableNone"><tbody>
        <tr><th>Kategori</th><td><b style="color: #c0392b;"><?php echo ((int)$banditData['tier'] === 4) ? 'WORLD BOSS (Epic Raid)' : 'Sarang Bandit PvE'; ?></b></td></tr>
        <tr><th>Penjaga</th><td><?php echo number_format((int)$banditData['cur_hp']); ?> Total Pasukan</td></tr>
        <tr><th>Bounty Sumber Daya</th><td>
            <img class="r1" src="img/x.gif" title="Kayu"> <?php echo number_format((int)$banditData['bounty_wood']); ?> &nbsp;
            <img class="r2" src="img/x.gif" title="Tanah Liat"> <?php echo number_format((int)$banditData['bounty_clay']); ?> &nbsp;
            <img class="r3" src="img/x.gif" title="Besi"> <?php echo number_format((int)$banditData['bounty_iron']); ?> &nbsp;
            <img class="r4" src="img/x.gif" title="Gandum"> <?php echo number_format((int)$banditData['bounty_crop']); ?>
        </td></tr>
        <tr><th>Hadiah Kemenangan</th><td>
            <span style="color: #2980b9; font-weight: bold;">+<?php echo number_format((int)$banditData['reward_exp']); ?> Hero EXP</span> &nbsp;|&nbsp;
            <span style="color: #27ae60; font-weight: bold;">+<?php echo number_format((int)$banditData['reward_cp']); ?> CP</span> &nbsp;|&nbsp;
            <span style="color: #f39c12; font-weight: bold;">+<?php echo number_format((int)$banditData['reward_silver']); ?> Silver</span>
        </td></tr>
        <?php if ((int)$banditData['tier'] === 4): ?>
        <tr><th>Sistem Bagi Hasil</th><td>
            <span style="color: #c0392b; font-weight: bold;">🤝 Bagi Hasil Proporsional (Bounty Pool)</span>
            <div style="font-size: 10px; color: #64748b; margin-top: 2px;">
                Semua hadiah (Silver, CP, Hero EXP &amp; Sumber Daya) dibagikan adil ke setiap penyerang sesuai % kontribusi damage!
            </div>
        </td></tr>
        <?php endif; ?>
    </tbody></table>

    <table id="troop_info" class="tableNone"><thead><tr><th colspan="3">Pasukan Penjaga Sarang:</th></tr></thead><tbody>
    <?php
    $unit = $database->getUnit($d, false);
    $hasGuards = false;
    for ($i = 1; $i <= 50; $i++) {
        if (!empty($unit['u' . $i]) && $unit['u' . $i] > 0) {
            $hasGuards = true;
            $uName = defined('U' . $i) ? constant('U' . $i) : "Pasukan $i";
            echo '<tr><td class="ico"><img class="unit u' . $i . '" src="img/x.gif" alt="' . htmlspecialchars($uName) . '"></td>'
               . '<td class="val">' . number_format($unit['u' . $i]) . '</td>'
               . '<td class="desc">' . htmlspecialchars($uName) . '</td></tr>';
        }
    }
    if (!$hasGuards) {
        echo '<tr><td colspan="3" style="color: #27ae60; font-weight: bold;">Seluruh penjaga telah ditumpas!</td></tr>';
    }
    ?>
    </tbody></table>

    <?php if ((int)$banditData['tier'] === 4): 
        $bossRaid = BanditCamp::getCampContributors((int)$banditData['id']);
        $myUid = (int)($session->uid ?? 0);
        $myContrib = null;
        if (!empty($bossRaid['contributors'])) {
            foreach ($bossRaid['contributors'] as $c) {
                if ($c['uid'] === $myUid) {
                    $myContrib = $c;
                    break;
                }
            }
        }
    ?>
    <!-- KONTRIBUSI PRIBADI & ESTIMASI HADIAH -->
    <?php if ($myContrib !== null): ?>
    <div style="margin: 10px 0 12px 0; padding: 10px 14px; background: linear-gradient(135deg, #1e293b, #0f172a); border: 2px solid #f59e0b; border-radius: 8px; color: #f8fafc; box-shadow: 0 4px 12px rgba(0,0,0,0.25);">
        <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid rgba(255,255,255,0.15); padding-bottom: 6px; margin-bottom: 8px;">
            <span style="font-weight: bold; color: #fbbf24; font-size: 12px;">👑 Status Kontribusi Anda (Rank #<?php echo $myContrib['rank']; ?>)</span>
            <span style="background: #f59e0b; color: #000; font-size: 11px; font-weight: 800; padding: 2px 8px; border-radius: 12px;">
                <?php echo $myContrib['percentage']; ?>% KONTRIBUSI
            </span>
        </div>
        <div style="font-size: 11px; line-height: 1.5; color: #cbd5e1;">
            Total Damage Pasukan Anda: <b style="color: #f87171;"><?php echo number_format($myContrib['damage']); ?> unit</b> 
            (dari total <?php echo number_format($bossRaid['total_damage']); ?> damage aliansi).
        </div>
        <div style="margin-top: 8px; padding-top: 8px; border-top: 1px dashed rgba(255,255,255,0.15);">
            <div style="font-weight: bold; color: #38bdf8; font-size: 11px; margin-bottom: 5px;">🎁 Estimasi Bagian Hadiah Anda Saat Boss Tumbang:</div>
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 6px; font-size: 11px;">
                <div>🪙 Silver: <b style="color: #fbbf24;">+<?php echo number_format($myContrib['est_silver']); ?></b></div>
                <div>🏛️ Culture Points: <b style="color: #4ade80;">+<?php echo number_format($myContrib['est_cp']); ?></b></div>
                <div>⭐ Hero EXP: <b style="color: #60a5fa;">+<?php echo number_format($myContrib['est_exp']); ?></b></div>
                <div>📦 Sumber Daya: <b style="color: #fed7aa;">+<?php echo number_format($myContrib['est_total_res']); ?></b> 
                    <div style="font-size: 9.5px; color: #94a3b8; margin-top: 1px;">
                        (🌲 <?php echo number_format($myContrib['est_wood']); ?> | 🧱 <?php echo number_format($myContrib['est_clay']); ?> | ⛏️ <?php echo number_format($myContrib['est_iron']); ?> | 🌾 <?php echo number_format($myContrib['est_crop']); ?>)
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php else: ?>
    <div style="margin: 10px 0 12px 0; padding: 10px 12px; background: #fffbeb; border: 1px solid #fde68a; border-radius: 8px; color: #92400e;">
        <div style="font-weight: bold; font-size: 11.5px; margin-bottom: 3px;">⚔️ Anda Belum Berpartisipasi dalam Raid World Boss Ini!</div>
        <div style="font-size: 10.5px; line-height: 1.4; color: #78350f;">
            Kirim serangan pasukan sekarang untuk berkontribusi damage dan memperebutkan bagian dari total 
            <b><?php echo number_format($banditData['reward_silver']); ?> Silver</b>, 
            <b><?php echo number_format($banditData['reward_cp']); ?> CP</b>, 
            <b><?php echo number_format($banditData['reward_exp']); ?> Hero EXP</b>, dan 
            <b><?php echo number_format((int)$banditData['bounty_wood'] * 4); ?> Sumber Daya</b> sesuai % kontribusi Anda!
        </div>
    </div>
    <?php endif; ?>

    <!-- PAPAN KONTRIBUSI RAID LEADERBOARD -->
    <div style="margin: 12px 0 6px 0; font-weight: bold; font-size: 11.5px; color: #334155; display: flex; justify-content: space-between; align-items: center;">
        <span>⚔️ Papan Kontribusi Serangan Raid (World Boss Leaderboard)</span>
        <span style="font-size: 10px; color: #64748b; font-weight: normal;">Total Damage: <b><?php echo number_format($bossRaid['total_damage']); ?></b></span>
    </div>
    <table id="boss_leaderboard" class="tableNone" style="margin-bottom: 12px; width: 100%; border-collapse: collapse; font-size: 10.5px;">
        <thead>
            <tr style="background: #334155; color: #f8fafc;">
                <th style="padding: 4px 6px; text-align: center; width: 24px;">#</th>
                <th style="padding: 4px 6px; text-align: left;">Pemain</th>
                <th style="padding: 4px 6px; text-align: right;">Damage</th>
                <th style="padding: 4px 6px; text-align: center;">Kontribusi</th>
                <th style="padding: 4px 6px; text-align: right;">Estimasi Hadiah</th>
            </tr>
        </thead>
        <tbody>
        <?php if (empty($bossRaid['contributors'])): ?>
            <tr><td colspan="5" style="text-align: center; color: #64748b; padding: 10px; font-style: italic;">
                Belum ada pemain yang menyerang World Boss ini. Jadilah penyerang pertama!
            </td></tr>
        <?php else: ?>
            <?php foreach ($bossRaid['contributors'] as $c): 
                $isMe = ($c['uid'] === $myUid);
                $rowBg = $isMe ? '#fef3c7' : (($c['rank'] % 2 === 0) ? '#f8fafc' : '#ffffff');
                $boldStyle = $isMe ? 'font-weight: bold;' : '';
            ?>
            <tr style="background: <?php echo $rowBg; ?>; border-bottom: 1px solid #e2e8f0; <?php echo $boldStyle; ?>">
                <td style="padding: 4px 6px; text-align: center; color: #475569;"><?php echo $c['rank']; ?></td>
                <td style="padding: 4px 6px;">
                    <a href="spieler.php?uid=<?php echo $c['uid']; ?>"><?php echo htmlspecialchars($c['username']); ?></a>
                    <?php if ($isMe) echo ' <span style="font-size: 9px; color: #d97706;">(Anda)</span>'; ?>
                </td>
                <td style="padding: 4px 6px; text-align: right; color: #dc2626;"><?php echo number_format($c['damage']); ?></td>
                <td style="padding: 4px 6px; text-align: center;">
                    <span style="display: inline-block; padding: 1px 6px; background: #e0f2fe; color: #0369a1; border-radius: 10px; font-weight: bold; font-size: 10px;">
                        <?php echo $c['percentage']; ?>%
                    </span>
                </td>
                <td style="padding: 4px 6px; text-align: right; font-size: 10px;">
                    <span style="color: #d97706;" title="Silver">🪙<?php echo number_format($c['est_silver']); ?></span> &bull; 
                    <span style="color: #16a34a;" title="Culture Points">🏛️<?php echo number_format($c['est_cp']); ?></span> &bull; 
                    <span style="color: #2563eb;" title="Hero EXP">⭐<?php echo number_format($c['est_exp']); ?></span> &bull; 
                    <span style="color: #b45309;" title="Total Sumber Daya">📦<?php echo number_format($c['est_total_res']); ?></span>
                </td>
            </tr>
            <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>
    <?php endif; ?>

    <table class="tableNone rep"><thead><tr><th><?php echo REPORT;?>:</th></tr></thead><tbody>
    <?php
    $limit = 'ntype < 8 OR ntype > 17';
    renderReports($database, $generator, $session, $d, $limit);
    ?>
    </tbody></table>

<?php } elseif ($isBastion) { 
    $holderAllyId = (int)($bastionEvent['holder_alliance'] ?? 0);
    $holderUid = (int)($bastionEvent['holder_uid'] ?? 0);
    $holdStart = (int)($bastionEvent['hold_start_time'] ?? 0);
    $holdDur = (int)($bastionEvent['hold_duration'] ?? Bastion::DEFAULT_HOLD_DURATION);
    
    $holderName = 'Penjaga Kuno (Natars)';
    $holderAllyName = '-';
    if ($holderUid > 0) {
        $uRow = $database->dblink->query("SELECT username FROM " . TB_PREFIX . "users WHERE id = $holderUid LIMIT 1");
        if ($uRow && $ur = $uRow->fetch_assoc()) $holderName = $ur['username'];
    }
    if ($holderAllyId > 0) {
        $aRow = $database->dblink->query("SELECT name, tag FROM " . TB_PREFIX . "alidata WHERE id = $holderAllyId LIMIT 1");
        if ($aRow && $ar = $aRow->fetch_assoc()) $holderAllyName = '<a href="allianz.php?aid=' . $holderAllyId . '">' . htmlspecialchars($ar['name']) . ' [' . htmlspecialchars($ar['tag']) . ']</a>';
    }

    $holdProgress = '-';
    if ($bastionEvent['status'] == Bastion::STATUS_ACTIVE && $holderAllyId > 0 && $holdStart > 0) {
        $elapsed = time() - $holdStart;
        $remaining = max(0, $holdDur - $elapsed);
        $holdProgress = '<span style="color:#b91c1c; font-weight:bold;">' . gmdate('H:i:s', $elapsed) . '</span> / ' . round($holdDur / 3600) . ' Jam (Sisa: ' . gmdate('H:i:s', $remaining) . ')';
    }
    
    $garrison = Bastion::getAllStationedTroops();
?>
    <table id="village_info" class="tableNone"><tbody>
        <tr><th>Kategori</th><td><b style="color: #b91c1c;">Benteng Kuno (King of the Hill)</b></td></tr>
        <tr><th>Penguasa Saat Ini</th><td><?php echo ($holderUid > 0 ? '<a href="spieler.php?uid='.$holderUid.'">'.htmlspecialchars($holderName).'</a>' : htmlspecialchars($holderName)); ?></td></tr>
        <tr><th>Aliansi Penguasa</th><td><?php echo $holderAllyName; ?></td></tr>
        <?php if ($bastionEvent['status'] == Bastion::STATUS_ACTIVE && $holderAllyId > 0): ?>
        <tr><th>Waktu Bertahan</th><td><?php echo $holdProgress; ?></td></tr>
        <?php endif; ?>
        <?php if (!empty($latestWinner)): ?>
        <tr><th>🏆 Juara Bertahan</th><td>
            <a href="allianz.php?aid=<?php echo (int)$latestWinner['alliance_id']; ?>"><b><?php echo htmlspecialchars($latestWinner['alliance_name']); ?> [<?php echo htmlspecialchars($latestWinner['alliance_tag']); ?>]</b></a>
            <div style="font-size:10px; color:#64748b; margin-top:2px;">
                Panglima: <a href="spieler.php?uid=<?php echo (int)$latestWinner['leader_uid']; ?>"><?php echo htmlspecialchars($latestWinner['leader_username']); ?></a> 
                &bull; Season #<?php echo (int)$latestWinner['season']; ?>
            </div>
        </td></tr>
        <tr><th>Waktu Kemenangan</th><td><?php echo date('d M Y H:i', (int)$latestWinner['win_time']); ?> WIB</td></tr>
        <?php if ((int)$latestWinner['buff_until'] > time()): ?>
        <tr><th>Berkah Kedaulatan</th><td><span style="color:#16a34a; font-weight:bold;">Aktif (+10% Res, +15% Speed)</span> hingga <?php echo date('d M H:i', (int)$latestWinner['buff_until']); ?> WIB</td></tr>
        <?php endif; ?>
        <?php endif; ?>
        <tr><th>Total Pasukan</th><td><b><?php echo number_format($garrison['total'] + $garrison['hero']); ?> Unit</b></td></tr>
    </tbody></table>

    <table id="troop_info" class="tableNone"><thead><tr><th colspan="3">Pasukan Penjaga Benteng (Garrison):</th></tr></thead><tbody>
    <?php
    $hasBastionGuards = false;
    $bastionWarsimLink = rtrim(HOMEPAGE, '/') . '/warsim.php?target=5';
    if (!empty($garrison['breakdown'])) {
        foreach ($garrison['breakdown'] as $unitId => $count) {
            if ($count > 0) {
                $hasBastionGuards = true;
                $uName = defined('U' . $unitId) ? constant('U' . $unitId) : "Unit $unitId";
                $bastionWarsimLink .= '&amp;u' . $unitId . '=' . (int)$count;
                echo '<tr><td class="ico"><img class="unit u' . $unitId . '" src="img/x.gif" alt="' . htmlspecialchars($uName) . '"></td>'
                   . '<td class="val">' . number_format($count) . '</td>'
                   . '<td class="desc">' . htmlspecialchars($uName) . '</td></tr>';
            }
        }
    }
    if ($garrison['hero'] > 0) {
        $hasBastionGuards = true;
        echo '<tr><td class="ico"><img class="unit uhero" src="img/x.gif" alt="Hero"></td>'
           . '<td class="val">' . number_format($garrison['hero']) . '</td>'
           . '<td class="desc">Hero / Pahlawan</td></tr>';
    }
    if (!$hasBastionGuards) {
        echo '<tr><td colspan="3" style="color: #16a34a; font-weight: bold; text-align: center; padding: 8px;">Benteng sedang kosong tanpa pasukan bertahan!</td></tr>';
    }
    ?>
    </tbody></table>

    <table class="tableNone rep"><thead><tr><th><?php echo REPORT;?>:</th></tr></thead><tbody>
    <?php
    $limit = 'ntype < 8 OR ntype > 17';
    renderReports($database, $generator, $session, $d, $limit);
    ?>
    </tbody></table>

<?php } elseif($isOasis){?>
    <?php if($oasis['owner']==2){?>
        <table id="bonus" class="tableNone bonus"><thead><tr><th><?php echo BONUS;?></th></tr></thead><tbody>
            <?php renderBonus($bonusData);?>
        </tbody></table>

        <table id="troop_info" class="tableNone"><thead><tr><th colspan="3"><?php echo TROOPS;?>:</th></tr></thead><tbody>
        <?php
        $unit = $database->getUnit($d);
        $unames = array(31=>U31,32=>U32,33=>U33,34=>U34,35=>U35,36=>U36,37=>U37,38=>U38,39=>U39,40=>U40);
        $has=false;
        for($i=31;$i<=40;$i++) if($unit['u'.$i]>0){
            $has=true;
            if(!$oasislink) $oasislink = rtrim(HOMEPAGE,'/').'/warsim.php?target=4';
            $oasislink.= '&amp;u'.$i.'='.$unit['u'.$i];
            echo '<tr><td class="ico"><img class="unit u'.$i.'" src="img/x.gif" alt="'.$unames[$i].'"></td><td class="val">'.$unit['u'.$i].'</td><td class="desc">'.$unames[$i].'</td></tr>';
        }
        if(!$has) echo '<tr><td>'.NOTROOP.'</td></tr>';
       ?>
        </tbody></table>

        <table class="tableNone rep"><thead><tr><th><?php echo REPORT;?>:</th></tr></thead><tbody>
        <?php
        $tmp = $database->getVillage($d);
        $isOwner = $session->uid == (isset($tmp['owner'])? $tmp['owner'] : 0);
        $limit = $isOwner? 'ntype > 3 AND ntype < 8' : 'ntype < 8 OR ntype > 17';
        renderReports($database,$generator,$session,$d,$limit);
       ?>
        </tbody></table>

    <?php } else { $u = $database->getUserArray($oasis['owner'],1);?>
        <table id="village_info" class="tableNone"><tbody>
            <tr><th><?php echo TRIBE;?></th><td><?php echo tribeName($u['tribe']);?></td></tr>
            <tr><th><?php echo ALLIANCE;?></th><td><?php echo $u['alliance']? '<a href="allianz.php?aid='.$u['alliance'].'">'.$database->getUserAlliance($oasis['owner']).'</a>' : '-';?></td></tr>
            <tr><th><?php echo OWNER;?></th><td><a href="spieler.php?uid=<?php echo $oasis['owner'];?>"><?php echo $database->getUserField($oasis['owner'],'username',0);?></a></td></tr>
            <tr><th><?php echo VILLAGE;?></th><td><a href="karte.php?d=<?php echo $oasis['conqured'];?>&c=<?php echo $generator->getMapCheck($oasis['conqured']);?>"><?php echo $database->getVillageField($oasis['conqured'],'name');?></a></td></tr>
        </tbody></table>
        <table id="bonus" class="tableNone bonus"><thead><tr><th><?php echo BONUS;?></th></tr></thead><tbody><?php renderBonus($bonusData);?></tbody></table>
        <table class="tableNone rep"><thead><tr><th><?php echo REPORT;?></th></tr></thead><tbody>
        <?php
        $tmp = $database->getVillage($d);
        $isOwner = $session->uid == (isset($tmp['owner'])? $tmp['owner'] : 0);
        $limit = $isOwner? '(ntype > 3 AND ntype < 8) OR ntype = 20 OR ntype = 21' : 'ntype < 8 OR ntype > 17';
        renderReports($database,$generator,$session,$d,$limit);
       ?>
        </tbody></table>
    <?php }?>

<?php } elseif(!$basearray['occupied']){?>
    <table id="distribution" class="tableNone"><thead><tr><th colspan="3"><?php echo LANDDIST;?></th></tr></thead><tbody>
        <tr><td class="ico"><img class="r1" src="img/x.gif"></td><td class="val"><?php echo $landd[0];?></td><td class="desc"><?php echo WOODCUTTER;?></td></tr>
        <tr><td class="ico"><img class="r2" src="img/x.gif"></td><td class="val"><?php echo $landd[1];?></td><td class="desc"><?php echo CLAYPIT;?></td></tr>
        <tr><td class="ico"><img class="r3" src="img/x.gif"></td><td class="val"><?php echo $landd[2];?></td><td class="desc"><?php echo IRONMINE;?></td></tr>
        <tr><td class="ico"><img class="r4" src="img/x.gif"></td><td class="val"><?php echo $landd[3];?></td><td class="desc"><?php echo CROPLAND;?></td></tr>
    </tbody></table>

<?php } else { $u = $database->getUserArray($basearray['owner'],1);?>
    <table id="village_info" class="tableNone"><tbody>
        <tr><th><?php echo TRIBE;?></th><td><?php echo tribeName($u['tribe']);?></td></tr>
        <tr><th><?php echo ALLIANCE;?></th><td><?php echo $u['alliance']? '<a href="allianz.php?aid='.$u['alliance'].'">'.$database->getUserAlliance($basearray['owner']).'</a>' : '-';?></td></tr>
        <tr><th><?php echo OWNER;?></th><td><a href="spieler.php?uid=<?php echo $basearray['owner'];?>"><?php echo $database->getUserField($basearray['owner'],'username',0);?></a></td></tr>
        <tr><th><?php echo POP;?></th><td><?php echo $basearray['pop'];?></td></tr>
    </tbody></table>
    <table class="tableNone rep"><thead><tr><th><?php echo REPORT;?>:</th></tr></thead><tbody>
    <?php
    $isOwner = $session->uid == $basearray['owner'];
    $limit = $isOwner? '(ntype > 3 AND ntype < 8) OR ntype = 23' : '(ntype < 8 OR (ntype > 17 AND ntype < 22)) OR ntype = 22';
    renderReports($database,$generator,$session,$d,$limit,array(23=>22));
   ?>
    </tbody></table>
<?php }?>
</div>

<table id="options" class="tableNone"><thead><tr><th><?php echo OPTION;?></th></tr></thead><tbody>
<tr><td><a href="karte.php?z=<?php echo $d;?>">&raquo; <?php echo CENTREMAP;?>.</a></td></tr>
<?php if ($isBastion) { 
    $isBActive = ((int)($bastionEvent['status'] ?? 0) === Bastion::STATUS_ACTIVE);
?>
<tr><td>
    <a href="bastion.php" style="color: #b91c1c; font-weight: bold;">&raquo; 🏰 Masuk ke Balai Benteng Kuno (Status &amp; Buff Aliansi)</a>
</td></tr>
<tr><td>
    <a href="manual.php?typ=7&amp;s=1" target="_blank" style="color: #4f46e5; font-weight: bold;">&raquo; 📖 Panduan Lengkap Event Benteng Kuno (Buku Manual)</a>
</td></tr>
<tr><td class="none">
    <?php if ($isBActive) { ?>
        <?php if (!empty($village->resarray['f39'])) { ?>
            <a href="a2b.php?s=2&z=<?php echo $d; ?>" style="color: #c0392b; font-weight: bold;">&raquo; ⚔️ Serang / Rebut Benteng Kuno (Attack)</a>
            <?php if (!Bastion::isFriendlyWithHolder((int)($session->uid ?? 0), (int)($session->alliance ?? 0)) && !empty($session->alliance)) { ?>
                <br><a href="expedition.php?bastion=1" style="color: #4f46e5; font-weight: bold;">&raquo; 🛡️⚔️ Buka / Gabung Alliance Expedition (Co-op Serang Benteng Kuno)</a>
            <?php } ?>
        <?php } else { ?>
            &raquo; ⚔️ Serang Benteng Kuno (<?php echo BUILDRALLY; ?>)
        <?php } ?>
    <?php } else { ?>
        <span style="color: #94a3b8; font-weight: bold;">&raquo; ⚔️ Serang / Rebut Benteng Kuno (Gerbang Terkunci - Event Belum Aktif)</span>
    <?php } ?>
</td></tr>
<tr><td class="none">
    <?php 
    $canReinforceBastion = ($isBActive && Bastion::canReinforce((int)($session->uid ?? 0), (int)($session->alliance ?? 0)));
    if ($canReinforceBastion) { ?>
        <?php if (!empty($village->resarray['f39'])) { ?>
            <a href="a2b.php?s=2&z=<?php echo $d; ?>&c=2" style="color: #0284c7; font-weight: bold;">&raquo; 🛡️ Kirim Bala Bantuan ke Benteng (Reinforce)</a>
        <?php } else { ?>
            &raquo; 🛡️ Kirim Bala Bantuan (<?php echo BUILDRALLY; ?>)
        <?php } ?>
    <?php } elseif ($isBActive) { ?>
        <span style="color: #94a3b8; font-weight: bold;" title="Bala bantuan hanya dapat dikirim jika aliansi Anda sedang menduduki Benteng Kuno">&raquo; 🛡️ Kirim Bala Bantuan (Hanya Aliansi Penguasa Benteng)</span>
    <?php } else { ?>
        <span style="color: #94a3b8; font-weight: bold;">&raquo; 🛡️ Kirim Bala Bantuan ke Benteng (Gerbang Terkunci - Event Belum Aktif)</span>
    <?php } ?>
</td></tr>
<?php if (!empty($hasBastionGuards) && !empty($bastionWarsimLink)): ?>
<tr><td><a href="<?php echo $bastionWarsimLink; ?>">&raquo; 🧮 Buka Simulasi Tempur Lawan Penjaga (Combat Simulator)</a></td></tr>
<?php endif; ?>
<?php } elseif ($isBanditCamp) { ?>
<tr><td class="none">
    <?php if (!empty($village->resarray['f39'])) { ?>
        <a href="a2b.php?s=2&z=<?php echo $d; ?>&c=4" style="color: #c0392b; font-weight: bold;">&raquo; ⚔️ Serbu / Jarah Sarang Ini (Raid)</a>
    <?php } else { ?>
        &raquo; ⚔️ Serbu Sarang Ini (<?php echo BUILDRALLY; ?>)
    <?php } ?>
</td></tr>
<?php if (!empty($banditData['tier']) && (int)$banditData['tier'] >= 3 && (int)$banditData['cur_hp'] > 0) { ?>
<tr><td><a href="expedition.php?camp=<?php echo $banditData['id']; ?>" style="color: #4f46e5; font-weight: bold;">&raquo; 🛡️⚔️ Buka / Gabung Alliance Expedition (Forward Camp)</a></td></tr>
<?php } ?>
<tr><td><a href="bandit.php">&raquo; 🗺️ Buka Radar Sarang Bandit &amp; World Boss</a></td></tr>
<?php } elseif(!$basearray['occupied']){?>
<tr><td class="none">
<?php
if($isOasis){
    $canRaid = $village->resarray['f39']>0;
    if($canRaid){
        echo '<a href="a2b.php?z='.$d.'&o">&raquo; '.RAID.' '.$otext.'</a>';
    } else {
        echo '&raquo; '.RAID.' '.$otext.' ('.BUILDRALLY.')';
    }
    if($oasislink) echo '</td></tr><tr><td><a href="'.$oasislink.'">&raquo; Combat Simulator</a>';
} else {
    $total = count($database->getProfileVillages($session->uid));
    $need = ${'cp'.CP}[$total+1];
    $have = floor($database->getUserField($session->uid,'cp',0));
    $vTribe = (!empty($village->tribe) && $village->tribe > 0) ? (int)$village->tribe : ((!empty($session->tribe) && $session->tribe > 0) ? (int)$session->tribe : 1);
    $settlers = (int)($village->unitarray['u' . $vTribe . '0'] ?? 0);
    if ($settlers < 3) {
        $maxSettlers = $settlers;
        foreach ([7, 10, 6, 8, 9, 1, 2, 3] as $altTribe) {
            $altSettlers = (int)($village->unitarray['u' . ($altTribe * 10)] ?? 0);
            if ($altSettlers > $maxSettlers) {
                $maxSettlers = $altSettlers;
                $vTribe = $altTribe;
            }
        }
        $settlers = $maxSettlers;
    }
    if($settlers>=3 && $have>=$need && $village->resarray['f39']>0){
        echo '<a href="a2b.php?id='.$d.'&s=1">&raquo; '.FNEWVILLAGE.'</a>';
    } elseif($settlers>=3 && $have<$need){
        echo '&raquo; '.FNEWVILLAGE.' ('.$have.'/'.$need.' '.CULTUREPOINT.')';
    } elseif(!$village->resarray['f39']){
        echo '&raquo; '.FNEWVILLAGE.' ('.BUILDRALLY.')';
    } else {
        echo '&raquo; '.FNEWVILLAGE.' ('.$settlers.'/3 '.SETTLERSAVAIL.')';
    }

    // Relokasi Pemula link if player is under protection and has not relocated yet
    require_once __DIR__ . '/../../GameEngine/VillageRelocate.php';
    $relocCheck = VillageRelocate::canRelocate($session->uid, $village->wid);
    if ($relocCheck['hasProtection'] && !$relocCheck['hasUsed']) {
        echo '</td></tr><tr><td>';
        echo '<a href="relocate.php?target=' . $d . '" style="color: #27ae60; font-weight: bold;">&raquo; 📍 Pindahkan Desa ke Lembah Ini (Relokasi Pemula)</a>';
    }
}
?>
</td></tr>
<?php
/**
 * FIX (PHP log): $_SESSION['wid'] se seteaza doar in paginile care
 * primesc newdid in query string. karte.php insa poate ajunge aici
 * doar cu ?d=X&c=Y (popup sat pe harta, fara newdid) - daca sesiunea
 * n-a trecut inca prin nicio pagina cu newdid (ex. sesiune noua),
 * cheia lipseste -> "Undefined array key wid". Fallback 0 (nu poate
 * fi egal cu niciun wref real).
 */
} elseif($basearray['occupied'] && $basearray['wref']!= ($_SESSION['wid'] ?? 0)){
    $tbl = $isOasis? 'odata' : 'vdata';
    $qr = $database->dblink->query('SELECT owner FROM `'.TB_PREFIX.$tbl.'` WHERE wref='.(int)$d);
    $ownerId = $qr? $qr->fetch_assoc() : array('owner'=>0);
    $ownerId = $ownerId['owner'];
    $tUser = $database->dblink->query('SELECT access,id,vac_mode,protect FROM `'.TB_PREFIX.'users` WHERE id='.(int)$ownerId)->fetch_assoc();
    $banned = $tUser['access']==0 || ($tUser['access']==MULTIHUNTER && $tUser['id']==5) || (!ADMIN_ALLOW_INCOMING_RAIDS && $tUser['access']==9);
?>
<tr><td class="none">
<?php
if($banned) echo '&raquo; '.SENDTROOP.' ('.BAN.')';
elseif($tUser['vac_mode']=='1') echo '&raquo; Send troops. (Vacation mode on)';
elseif($tUser['protect'] < time()) echo $village->resarray['f39']>0? '<a href="a2b.php?s=2&z='.$d.'">&raquo; '.SENDTROOP.'</a>' : '&raquo; '.SENDTROOP.' ('.BUILDRALLY.')';
else echo '&raquo; '.SENDTROOP.' ('.BEGINPRO.')';
?>
</td></tr>
<tr><td class="none">
<?php
if($banned) echo '&raquo; '.SENDMERC.' ('.BAN.')';
elseif($tUser['vac_mode']=='1') echo '&raquo; Send merchant(s). (Vacation mode on)';
else echo $building->getTypeLevel(17)? '<a href="build.php?z='.$d.'&id='.$building->getTypeField(17).'">&raquo; '.SENDMERC.'</a>' : '&raquo; '.SENDMERC.' ('.BUILDMARKET.')';
?>
</td></tr>
<?php }?>
</tbody></table>
</div>