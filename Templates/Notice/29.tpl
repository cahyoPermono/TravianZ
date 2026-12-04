<?php

#################################################################################
##                -= YOU MAY NOT REMOVE OR CHANGE THIS NOTICE =-               ##
## --------------------------------------------------------------------------- ##
##  Filename       : 29.tpl                                                    ##
##  Type           : Starvation Report                                         ##
## --------------------------------------------------------------------------- ##
##  Project        : TravianZ                                                  ##
##  URLs:          : https://travianz.org                                      ##
##  GitHub         : https://github.com/Shadowss/TravianZ                      ##
## --------------------------------------------------------------------------- ##
##  License        : TravianZ Project                                          ##
##  Copyright      : TravianZ (c) 2010-2026. All rights reserved.              ##
## --------------------------------------------------------------------------- ##
#################################################################################

parse_str((string)($message->readingNotice['data'] ?? ''), $starvData);

$wref      = (int)($starvData['wref'] ?? 0);
$vname     = htmlspecialchars((string)($starvData['vname'] ?? 'Desa'), ENT_QUOTES, 'UTF-8');
$type      = (int)($starvData['type'] ?? 2);
$total     = (int)($starvData['total'] ?? 0);
$heroDied  = (int)($starvData['hero'] ?? 0) === 1;
$unitsRaw  = (string)($starvData['units'] ?? '');

$typeLabels = [
    0 => 'Pasukan Bantuan (Reinforcement)',
    1 => 'Tawanan (Prisoners)',
    2 => 'Pasukan Desa Sendiri',
    3 => 'Pasukan Dalam Perjalanan',
];
$groupLabel = $typeLabels[$type] ?? 'Pasukan';

$unitList = [];
if ($unitsRaw !== '') {
    foreach (explode(',', $unitsRaw) as $pair) {
        $parts = explode(':', $pair);
        if (count($parts) === 2) {
            $uIdx = (int)$parts[0];
            $uQty = (int)$parts[1];
            if ($uIdx > 0 && $uQty > 0) {
                $unitList[] = ['idx' => $uIdx, 'qty' => $uQty];
            }
        }
    }
}
?>
<table cellpadding="1" cellspacing="1" id="report_surround">
    <thead>
        <tr>
            <th>Subject:</th>
            <th><?php echo htmlspecialchars($message->readingNotice['topic'], ENT_QUOTES, 'UTF-8'); ?></th>
        </tr>
        <tr>
            <td class="sent">Sent:</td>
            <td><?php echo $generator->procMtime($message->readingNotice['time'])[0]; ?> <span>at <?php echo $generator->procMtime($message->readingNotice['time'])[1]; ?></span></td>
        </tr>
    </thead>
    <tbody>
        <tr>
            <td colspan="2" class="empty"></td>
        </tr>
        <tr>
            <td colspan="2" class="report_content">
                <p>
                    Pasukan di <a href="karte.php?d=<?php echo $wref; ?>"><?php echo $vname; ?></a> mati karena <strong>kelaparan (stok gandum di lumbung habis / 0 dan produksi gandum defisit)</strong>.
                </p>
                <table cellpadding="1" cellspacing="1" class="row_table_data" style="width:100%; margin-top:8px;">
                    <tbody>
                        <tr>
                            <th style="width:35%; text-align:left;">Kelompok Pasukan</th>
                            <td><?php echo $groupLabel; ?></td>
                        </tr>
                        <tr>
                            <th style="text-align:left;">Total Pasukan Mati</th>
                            <td><strong><?php echo number_format($total); ?></strong></td>
                        </tr>
                        <?php if (!empty($unitList)): ?>
                        <tr>
                            <th style="text-align:left; vertical-align:top;">Rincian Unit</th>
                            <td>
                                <?php foreach ($unitList as $u): ?>
                                    <div style="margin-bottom:3px;">
                                        <img class="unit u<?php echo $u['idx']; ?>" src="img/x.gif" alt="" />
                                        <?php echo htmlspecialchars($technology->getUnitName($u['idx']), ENT_QUOTES, 'UTF-8'); ?>:
                                        <strong>-<?php echo number_format($u['qty']); ?></strong>
                                    </div>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                        <?php endif; ?>
                        <?php if ($heroDied): ?>
                        <tr>
                            <th style="text-align:left;">Hero</th>
                            <td><strong style="color:#b00;">Hero ikut mati karena kelaparan</strong></td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </td>
        </tr>
    </tbody>
</table>
