<?php

#################################################################################
##              -= YOU MAY NOT REMOVE OR CHANGE THIS NOTICE =-                 ##
## --------------------------------------------------------------------------- ##
##  Project:       TravianZ                                                    ##
##  Filename:      AutomationStarvation.php                                    ##
##  Split&Refactor Shadow													   ##
##  Purpose:       Complete starvation pipeline (starvation*)                  ##
##                                                                             ##
##  Phase S2: Trait extracted from GameEngine/Automation.php                   ##
##            (Automation class).                                              ##
##  Methods were moved IDENTICALLY, with no logic changes.                     ##
##                                                                             ##
##  License:       TravianZ Project                                            ##
##  Copyright:     TravianZ (c) 2010-2026. All rights reserved.                ##
##  URLs:          https://travianz.org                                        ##
##                 https://github.com/Shadowss/TravianZ                        ##
#################################################################################

trait AutomationStarvation {

    
    /**
     * Function for starvation - by brainiacX and Shadow
     * Rework by ronix
     * Refactored by iopietro
     */
    
    private function starvation() {
        global $database, $technology;

        // Starvation is disabled during the peace period (holidays).
        if(PEACE) return;
        
        $time = time();

        // 1. Update starvation data for all villages.
        $this->starvationUpdateAllVillages();

        // 2. Load villages with negative production.
        $starvarray = $this->starvationGetVillagesWithDeficit();
        if (empty($starvarray)) return;

        $vilIDs = array_column($starvarray, 'wref');
        
        // 3. Prepare caches to reduce queries.
        $this->starvationPrepareCaches($vilIDs);

        foreach ($starvarray as $starv) {
            $this->starvationProcessVillage($starv, $time);
        }
    }

    /**
     * Update the starvation table for all villages.
    **/
	 
    private function starvationUpdateAllVillages() {
        global $database;
        $starvarray = $database->getProfileVillages(0, 7);
        foreach($starvarray as $starv) {
            $database->addStarvationData($starv['wref']);
        }
    }

    /**
     * Return villages with crop deficit.
    **/
	
    private function starvationGetVillagesWithDeficit() {
        global $database;
        return $database->getStarvation();
    }

    /**
     * Prepare troop caches.
    **/
	
    private function starvationPrepareCaches(array $vilIDs) {
        global $database;
        $database->getEnforceVillage($vilIDs, 0);
        $database->getOasisEnforce($vilIDs, 2);
        $database->getOasisEnforce($vilIDs, 3);
        $database->getPrisoners($vilIDs, 1);
        $database->getMovement(3, $vilIDs, 0);
        $database->getMovement(4, $vilIDs, 1);
    }

    /**
     * Process a single village for starvation.
    **/
	
    private function starvationProcessVillage($starv, $time) {
        global $database, $technology;

        // Ancient Bastion has zero crop starvation immunity
        if (class_exists('Bastion') && Bastion::isBastionVillage($starv['wref'])) {
            return;
        }

        // Assassin Sanctuary is exempt from starvation
        if (class_exists('Assassin') && Assassin::isSanctuary((int)$starv['wref'])) {
            $database->setVillageFields($starv['wref'], ['starv', 'starvupdate'], [0, 0]);
            return;
        }

        // Bandit Camps and World Bosses have zero crop starvation immunity
        if (!class_exists('BanditCamp') && file_exists(dirname(__DIR__) . '/BanditCamp.php')) {
            require_once dirname(__DIR__) . '/BanditCamp.php';
        }
        if (class_exists('BanditCamp') && (BanditCamp::isBanditCamp((int)$starv['wref']) || BanditCamp::isBanditUser((int)($starv['owner'] ?? 0)))) {
            // Clear any lingering starvation tracking
            $database->setVillageFields($starv['wref'], ['starv', 'starvupdate'], [0, 0]);
            return;
        }

        $unitarrays = $this->getAllUnits($starv['wref']);
        // Original upkeep formula
        $upkeep = $starv['pop'] + $technology->getUpkeep($unitarrays, 0, $starv['wref']);

        $troopData = $this->starvationFindFirstTroopGroup($starv);
        if (empty($troopData['troops'])) {
            // No troops exist, only check reset.
            $this->starvationCheckReset($starv, $upkeep);
            return;
        }

        $starvingTroops = $troopData['troops'];
        $type = $troopData['type'];
        $subtype = $troopData['subtype'];

        $cropProd = $database->getCropProdstarv($starv['wref'], false) - $upkeep;
        if ($cropProd >= 0) {
            $database->setVillageFields($starv['wref'], ['starv', 'starvupdate'], [0, 0]);
            return;
        }

        if ($starv['starvupdate'] <= 0) {
            $database->setVillageField($starv['wref'], 'starvupdate', $time);
            $timedif = 0;
        } else {
            $timedif = max(0, $time - $starv['starvupdate']);
        }
        
        if($cropProd < 0){
            // Deficit calculation
            $starvsec = (abs($cropProd) / 3600);
            $difcrop = ($timedif * $starvsec);
            $oldcrop = (float)$database->getVillageField($starv['wref'], 'crop');
            if ($oldcrop < 0) {
                $oldcrop = 0;
                $database->setVillageField($starv['wref'], 'crop', 0);
            }

            // Use granary crop first for consumption.
            if ($oldcrop > 0) {
                if ($difcrop < $oldcrop) {
                    $newcrop = $oldcrop - $difcrop;
                    $database->setVillageFields($starv['wref'], ['crop', 'starvupdate'], [$newcrop, $time]);
                    $difcrop = 0;
                } else {
                    $difcrop = $difcrop - $oldcrop;
                    $oldcrop = 0;
                    $database->setVillageField($starv['wref'], 'crop', 0);
                }
            }

            if($difcrop > 0 && $oldcrop <= 0){
                require_once __DIR__ . '/../Mercenary.php';
                Mercenary::checkDesertion($starv['wref']);
                $this->starvationKillTroops($starv, $starvingTroops, $type, $subtype, $difcrop, $upkeep, $time);
            }
        }

        $this->starvationCheckReset($starv, $upkeep);
    }

    /**
     * Locate the first troop group eligible for starvation.
     * Processing order: oasis enforcement → village enforcement → prisoners → own units → attacks.
    **/
	 
    private function starvationFindFirstTroopGroup($starv) {
        global $database;
        
        $enforceArrays = [
            $database->getOasisEnforce($starv['wref'], 2),
            $database->getOasisEnforce($starv['wref'], 3),
            $database->getEnforceVillage($starv['wref'], 2),
            $database->getEnforceVillage($starv['wref'], 3)
        ];
        
        $prisonerArrays = [$database->getPrisoners($starv['wref'], 1)];
        $unitArrays = ($database->getUnitsNumber($starv['wref'], 0) > 0) ? [[$database->getUnit($starv['wref'])]] : [];
        $attackArrays = [
            $database->getMovement(3, $starv['wref'], 0),
            $database->getMovement(4, $starv['wref'], 1)
        ];

        $allTroopsArray = [$enforceArrays, $prisonerArrays, $unitArrays, $attackArrays];

        foreach($allTroopsArray as $type => $allTroops) {
            if(!empty($allTroops)){
                foreach($allTroops as $subtype => $troops){
                    if(!empty($troops)){
                        return [
                            'troops' => reset($troops),
                            'type' => $type,
                            'subtype' => $subtype
                        ];
                    }
                }
            }
        }
        return ['troops' => [], 'type' => null, 'subtype' => null];
    }

    /**
     * Kill troops according to crop deficit.
    **/
	
    private function starvationKillTroops($starv, &$starvingTroops, $type, $subtype, $difcrop, $upkeep, $time) {
        global $database;

        $tribe = $database->getUserField(($type == 2) ? $starv['owner'] : $database->getVillageField($starvingTroops['from'], "owner"), "tribe", 0);
        $special = in_array($type, [1, 3]);
        $start = $special ? 1 : ($tribe - 1) * 10 + 1;
        $end = $special ? 10 : $tribe * 10;
        $utype = $special ? 't' : 'u';
        $heroType = $special ? 't11' : 'hero';

        $killedUnits = [];
        $totalUnits = 0;
        $counting = true;

        while($difcrop > 0) {
            $maxcount = $maxtype = 0;
            for($i = $start; $i <= $end; $i++) {
                $units = (isset($starvingTroops[$utype.$i]) ? $starvingTroops[$utype.$i] : 0);
                if($counting) $totalUnits += $units;
                if($units > $maxcount){
                    $maxcount = $units;
                    $maxtype = $i;
                }
            }
            if($counting) $counting = false;
            
            if($maxtype > 0){
                $starvingTroops[$utype.$maxtype]--;
                $killedUnits[$maxtype] = ($killedUnits[$maxtype] ?? 0) + 1;
                // Original per-unit crop consumption formula unchanged.
                $unitIndex = $special ? $maxtype + ($tribe - 1) * 10 : $maxtype;
                $difcrop -= $GLOBALS['u'.$unitIndex]['crop'];
            } else break;
        }

        $totalKilledUnits = array_sum($killedUnits);
        $newCrop = 0;

        $heroDied = false;
        // Determine whether the hero dies.
        if($starvingTroops[$heroType] > 0 && ($totalUnits == 0 || $totalUnits == $totalKilledUnits)){
            $heroDied = true;
            $totalKilledUnits += $starvingTroops[$heroType];
            $totalUnits += $starvingTroops[$heroType];
            $heroOwner = ($type == 2) ? $starv['owner'] : $database->getVillageField(($type == 3 && $subtype == 1) ? $starvingTroops['to'] : $starvingTroops['from'], "owner");
            $heroInfo = $database->getHero($heroOwner)[0];
            $database->modifyHero("dead", 1, $heroInfo['heroid']);
            $database->modifyHero("health", 0, $heroInfo['heroid']);
            $newCrop = $GLOBALS['h'.$heroInfo['unit'].'_full'][min($heroInfo['level'], 60)]['crop'] + $difcrop;
        } else if($maxtype > 0) {
            $newCrop = $GLOBALS['u'.$maxtype]['crop'];
        }

        if($totalKilledUnits > 0) {
            $this->starvationApplyDatabaseChanges($starv, $starvingTroops, $type, $killedUnits, $totalUnits, $totalKilledUnits, $newCrop, $upkeep, $time);
            $this->starvationSendNotice($starv, $starvingTroops, $type, $subtype, $tribe, $special, $killedUnits, $totalKilledUnits, $heroDied, $time);
        }
    }

    /**
     * Send a single summary notice when troops die from starvation.
     */
    private function starvationSendNotice($starv, $starvingTroops, $type, $subtype, $tribe, $special, array $killedUnits, int $totalKilledUnits, bool $heroDied, int $time) {
        global $database;

        $unitParts = [];
        foreach ($killedUnits as $uKey => $qty) {
            if ($qty <= 0) continue;
            $unitIndex = $special ? ((int)$uKey + ($tribe - 1) * 10) : (int)$uKey;
            $unitParts[] = $unitIndex . ':' . (int)$qty;
        }

        $vname = $starv['name'] ?? $database->getVillageField($starv['wref'], 'name');
        $topic = 'Pasukan mati kelaparan di ' . addslashes((string)$vname) . ' (-' . $totalKilledUnits . ')';
        $data = http_build_query([
            'wref'  => (int)$starv['wref'],
            'vname' => (string)$vname,
            'type'  => (int)$type,
            'total' => $totalKilledUnits,
            'hero'  => $heroDied ? 1 : 0,
            'units' => implode(',', $unitParts),
        ]);

        if ($type == 2 || $type == 1) {
            $recipientUid = (int)$starv['owner'];
        } else {
            $fromWref = ($type == 3 && $subtype == 1) ? $starvingTroops['to'] : $starvingTroops['from'];
            $recipientUid = (int)$database->getVillageField($fromWref, 'owner');
        }

        if ($recipientUid > 5) {
            $ally = (int)$database->getUserField($recipientUid, 'alliance', 0);
            $wrefId = (int)$starv['wref'];
            $windowStart = $time - 1800; // Gabungkan laporan kelaparan dalam 30 menit terakhir agar tidak spam

            $existing = null;
            if (!empty($database->dblink)) {
                $resEx = @mysqli_query(
                    $database->dblink,
                    "SELECT id, data FROM `" . TB_PREFIX . "ndata`
                     WHERE uid = {$recipientUid} AND toWref = {$wrefId} AND ntype = 29 AND del = 0 AND `time` >= {$windowStart}
                     ORDER BY id DESC LIMIT 1"
                );
                if ($resEx && ($rowEx = mysqli_fetch_assoc($resEx))) {
                    $existing = $rowEx;
                }
            }

            if ($existing) {
                parse_str((string)$existing['data'], $oldData);
                $oldTotal = (int)($oldData['total'] ?? 0);
                $newTotal = $oldTotal + $totalKilledUnits;
                $newHero  = (!empty($oldData['hero']) || $heroDied) ? 1 : 0;

                // Merge unit counts
                $mergedUnits = [];
                if (!empty($oldData['units'])) {
                    foreach (explode(',', (string)$oldData['units']) as $pair) {
                        $kv = explode(':', $pair);
                        if (count($kv) === 2 && (int)$kv[0] > 0) {
                            $mergedUnits[(int)$kv[0]] = ($mergedUnits[(int)$kv[0]] ?? 0) + (int)$kv[1];
                        }
                    }
                }
                foreach ($unitParts as $pair) {
                    $kv = explode(':', $pair);
                    if (count($kv) === 2 && (int)$kv[0] > 0) {
                        $mergedUnits[(int)$kv[0]] = ($mergedUnits[(int)$kv[0]] ?? 0) + (int)$kv[1];
                    }
                }
                $mergedParts = [];
                foreach ($mergedUnits as $uIdx => $uQty) {
                    if ($uQty > 0) {
                        $mergedParts[] = $uIdx . ':' . $uQty;
                    }
                }

                $newTopic = mysqli_real_escape_string($database->dblink, 'Pasukan mati kelaparan di ' . (string)$vname . ' (-' . $newTotal . ')');
                $newDataStr = mysqli_real_escape_string($database->dblink, http_build_query([
                    'wref'  => $wrefId,
                    'vname' => (string)$vname,
                    'type'  => (int)$type,
                    'total' => $newTotal,
                    'hero'  => $newHero,
                    'units' => implode(',', $mergedParts),
                ]));
                $exId = (int)$existing['id'];
                @mysqli_query(
                    $database->dblink,
                    "UPDATE `" . TB_PREFIX . "ndata` SET topic = '{$newTopic}', data = '{$newDataStr}', `time` = {$time}, viewed = 0 WHERE id = {$exId} LIMIT 1"
                );
            } else {
                $database->addNotice($recipientUid, $wrefId, $ally, 29, $topic, $data, $time);
            }
        }
    }

    /**
     * Apply starvation changes to the database.
    **/
	 
    private function starvationApplyDatabaseChanges($starv, $starvingTroops, $type, $killedUnits, $totalUnits, $totalKilledUnits, $newCrop, $upkeep, $time) {
        global $database;

        switch($type){
            case 0: // enforce
                require_once dirname(__DIR__) . '/VeteranRank.php';
                if($totalKilledUnits < $totalUnits){
                    $totalsMap = [];
                    $deadMap = [];
                    foreach ($killedUnits as $uk => $uv) {
                        if (is_numeric($uk)) {
                            $totalsMap[(int)$uk] = (int)($starvingTroops['u' . (int)$uk] ?? 0);
                            $deadMap[(int)$uk] = (int)$uv;
                        }
                    }
                    VeteranRank::applyNormalFirstLosses('enforcement', (int)$starvingTroops['id'], $totalsMap, $deadMap);
                    $database->modifyEnforce($starvingTroops['id'], array_keys($killedUnits), array_values($killedUnits), 0);
                } else {
                    VeteranRank::clearOwner('enforcement', (int)$starvingTroops['id']);
                    $database->deleteReinf($starvingTroops['id']);
                }
                break;
            case 1: // prisoners
                if($totalKilledUnits < $totalUnits){
                    $database->modifyPrisoners($starvingTroops['id'], array_keys($killedUnits), array_values($killedUnits), 0);
                    $database->modifyUnit($starvingTroops['wref'], ["99o"], [$totalKilledUnits], [0]);
                } else {
                    $database->deletePrisoners($starvingTroops['id']);
                    $database->modifyUnit($starvingTroops['wref'], ["99o"], [$totalUnits], [0]);
                }
                break;
            case 2: // own units
                // BUG FIXED: modifyUnit() indexes $array_mode[$i] per unit (no scalar
                // broadcast), but only one mode element was passed here regardless of how
                // many unit types starved -> "Undefined array key 1"/"2" whenever more than
                // one troop type died of starvation in the same tick. All deaths use mode 0
                // (subtract), so fill one 0 per unit - identical resulting SQL, no warning.
                require_once dirname(__DIR__) . '/VeteranRank.php';
                $totalsMap = [];
                $deadMap = [];
                foreach ($killedUnits as $uk => $uv) {
                    if (is_numeric($uk)) {
                        $totalsMap[(int)$uk] = (int)($starvingTroops['u' . (int)$uk] ?? 0);
                        $deadMap[(int)$uk] = (int)$uv;
                    }
                }
                VeteranRank::applyNormalFirstLosses('village', (int)$starv['wref'], $totalsMap, $deadMap);
                $database->modifyUnit($starv['wref'], array_keys($killedUnits), array_values($killedUnits), array_fill(0, count($killedUnits), 0));
                break;
            case 3: // moving attacks.
                require_once dirname(__DIR__) . '/VeteranRank.php';
                if($totalKilledUnits < $totalUnits){
                    $totalsMap = [];
                    $deadMap = [];
                    $stTribe = (int)$database->getVillageField($starvingTroops['from'] ?? 0, 'tribe');
                    if ($stTribe <= 0) $stTribe = 1;
                    $stStart = ($stTribe - 1) * 10 + 1;
                    foreach ($killedUnits as $uk => $uv) {
                        if (is_string($uk) && strpos($uk, 't') === 0) {
                            $idx = (int)substr($uk, 1);
                            if ($idx >= 1 && $idx <= 10) {
                                $uidKey = $stStart + $idx - 1;
                                $totalsMap[$uidKey] = (int)($starvingTroops[$uk] ?? 0);
                                $deadMap[$uidKey] = (int)$uv;
                            }
                        }
                    }
                    if (!empty($starvingTroops['ref']) && !empty($totalsMap)) {
                        VeteranRank::applyNormalFirstLosses('movement', (int)$starvingTroops['ref'], $totalsMap, $deadMap);
                    }
                    $database->modifyAttack2($starvingTroops['id'], array_keys($killedUnits), array_values($killedUnits), 0);
                } else {
                    if (!empty($starvingTroops['ref'])) {
                        VeteranRank::clearOwner('movement', (int)$starvingTroops['ref']);
                    }
                    $database->setMovementProc($starvingTroops['moveid']);
                }
                break;
        }
        
        $database->modifyResource($starv['wref'], 0, 0, 0, max($newCrop, 0), 1);
        $database->setVillageFields($starv['wref'], ['starv', 'starvupdate'], [$upkeep, $time]);
    }

    /**
     * Verify whether starvation reset is allowed.
    **/
	 
    private function starvationCheckReset($starv, $upkeep) {
        global $database;
        $crop = $database->getCropProdstarv($starv['wref'], false);
        if ($crop >= $upkeep) {
            $database->setVillageFields($starv['wref'], ['starv', 'starvupdate'], [0, 0]);
        }
    }
}
