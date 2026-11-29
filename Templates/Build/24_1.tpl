<?php

#################################################################################
##              -= YOU MAY NOT REMOVE OR CHANGE THIS NOTICE =-                 ##
## --------------------------------------------------------------------------- ##
##  Filename       : TOWNHALL CELEBRATIONS                                     ##
##  Type           : BUILDING TEMPLATE                                         ##
## --------------------------------------------------------------------------- ##
##  Refactored by  : Shadow                                                    ##
##  Redesign by    : Shadow                                                    ##
## --------------------------------------------------------------------------- ##
##  Contact        : cata7007@gmail.com                                        ##
##  Project        : TravianZ                                                  ##
##  Test Server    : https://travianz.org                                      ##
##  GitHub         : https://github.com/Shadowss/TravianZ                      ##
## --------------------------------------------------------------------------- ##
##  License        : TravianZ Project                                          ##
##  Copyright      : TravianZ (c) 2010-2026. All rights reserved.              ##
## --------------------------------------------------------------------------- ##
#################################################################################

global $village, $database, $generator, $building, $session, $cel, $gc, $bid24, $id, $technology;

$level = (int)$village->resarray['f'.$id];
$inuse = (int)$database->getVillageField($village->wid, 'celebration');
$now = time();
$inProgress = $inuse > $now;
?>
<table cellpadding="1" cellspacing="1" class="build_details">
    <thead><tr><td><?php echo CELEBRATIONS;?></td><td><?php echo ACTION;?></td></tr></thead>
    <tbody>
        <?php
        $celTypes = ($level >= 10) ? [1, 2] : [1];
        foreach ($celTypes as $i):
            $c = $village->getCelebrationCost($i);
            $timeSec = ($i === 2)
                ? round($gc[$level] / SPEED)
                : round($c['time'] * ($bid24[$building->getTypeLevel(24)]['attri'] / 100) / SPEED);
            $time = $generator->getTimeFormat($timeSec);
            $total = $c['wood'] + $c['clay'] + $c['iron'] + $c['crop'];
            $showNpc = $session->userinfo['gold'] >= 3 && $building->getTypeLevel(17) >= 1 && $village->atotal >= $total;
            $canAfford = $c['wood'] <= $village->awood && $c['clay'] <= $village->aclay && $c['iron'] <= $village->airon && $c['crop'] <= $village->acrop;
            $title = ($i === 2) ? GREAT_CELEBRATIONS : $c['name'];
            $pctDiff = (int)round(($c['multiplier'] - 1.0) * 100);
        ?>
        <tr>
            <td class="desc">
                <div class="tit">
                    <?php echo $title;?> (<?php echo $c['attri'];?> <?php echo CULTURE_POINTS;?>)
                    <?php if ($pctDiff < 0): ?><span style="color:#389e0d;font-weight:bold;font-size:11px;">(<?php echo $pctDiff; ?>%)</span><?php elseif ($pctDiff > 0): ?><span style="color:#cf1322;font-weight:bold;font-size:11px;">(+<?php echo $pctDiff; ?>%)</span><?php endif; ?>
                </div>
                <div class="details">
                    <img class="r1" src="img/x.gif" title="<?php echo LUMBER;?>"/><?php echo (int)$c['wood'];?>|
                    <img class="r2" src="img/x.gif" title="<?php echo CLAY;?>"/><?php echo (int)$c['clay'];?>|
                    <img class="r3" src="img/x.gif" title="<?php echo IRON;?>"/><?php echo (int)$c['iron'];?>|
                    <img class="r4" src="img/x.gif" title="<?php echo CROP;?>"/><?php echo (int)$c['crop'];?>|
                    <img class="clock" src="img/x.gif" title="<?php echo DURATION;?>"/><?php echo $time;?>
                    <?php if ($showNpc):?>|<a href="build.php?gid=17&t=3&r1=<?php echo $c['wood'];?>&r2=<?php echo $c['clay'];?>&r3=<?php echo $c['iron'];?>&r4=<?php echo $c['crop'];?>" title="<?php echo NPC_TRADE; ?>"><img class="npc" src="img/x.gif"/></a><?php endif;?>
                    <?php if (!$canAfford && !$inProgress): if ($village->getProd("crop") > 0){ $t = $technology->calculateAvaliable(24, $c); echo "<br><span class=\"none\">".ENOUGH_RESOURCES." ".$t[0]." at ".$t[1]."</span>"; } else echo "<br><span class=\"none\">".CROP_NEGATIVE."</span>"; endif;?>
                </div>
            </td>
            <td class="act">
                <?php if ($inProgress):?><div class="none"><?php echo CELEBRATIONS_IN_PROGRESS;?></div>
                <?php elseif (!$canAfford):?><div class="none"><?php echo TOO_FEW_RESOURCES;?></div>
                <?php else:?><a class="research" href="celebration.php?type=<?php echo $i;?>&id=<?php echo $id;?>"><?php echo HOLD;?></a><?php endif;?>
            </td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>