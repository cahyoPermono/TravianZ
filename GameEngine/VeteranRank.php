<?php

#################################################################################
##              -= YOU MAY NOT REMOVE OR CHANGE THIS NOTICE =-                 ##
## --------------------------------------------------------------------------- ##
##  Filename       : VeteranRank.php                                           ##
##  Type           : Engine / Business Logic for Full-Mode Veteran Ranks (T1-3)##
##  Purpose        : Tracks Veteran/Elite/Champion unit ranks across villages, ##
##                   movements, and reinforcements with queue promotion,       ##
##                   World Essence crafting (T3), upkeep discounts, combat     ##
##                   stat bonuses (T2-T3), normal-dies-first casualties, and   ##
##                   battle report breakdowns.                                 ##
## --------------------------------------------------------------------------- ##
##  Project        : TravianZ                                                  ##
##  License        : TravianZ Project                                          ##
##  Copyright      : TravianZ (c) 2010-2026. All rights reserved.              ##
#################################################################################

class VeteranRank
{
    const ESSENCE_ITEM_ID   = 210; // Same World Essence ID as HeroForge
    const BATCH_SIZE        = 10;
    const MAX_VETERAN_RATIO = 0.50; // Maximum 50% of a unit type can be veteran (T1+T2+T3)

    /** @var array|null */
    private static $tableReady = false;

    /**
     * Get mysqli link safely from global $database.
     */
    private static function db()
    {
        global $database;
        return ($database && !empty($database->dblink)) ? $database->dblink : null;
    }

    /**
     * Ensure required database tables exist (self-bootstrapping like Mercenary).
     */
    public static function ensureTables(): void
    {
        if (self::$tableReady) {
            return;
        }
        $db = self::db();
        if (!$db) {
            return;
        }

        $prefix = TB_PREFIX;

        @mysqli_query($db, "CREATE TABLE IF NOT EXISTS `{$prefix}unit_veterans` (
            `id` INT(11) NOT NULL AUTO_INCREMENT,
            `owner_type` VARCHAR(16) NOT NULL DEFAULT 'village',
            `owner_id` INT(11) NOT NULL,
            `unit_id` SMALLINT(6) NOT NULL,
            `tier` TINYINT(4) NOT NULL,
            `count` INT(11) NOT NULL DEFAULT 0,
            `updated` INT(11) NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_slot` (`owner_type`, `owner_id`, `unit_id`, `tier`),
            KEY `idx_owner` (`owner_type`, `owner_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;");

        @mysqli_query($db, "CREATE TABLE IF NOT EXISTS `{$prefix}veteran_training` (
            `id` INT(11) NOT NULL AUTO_INCREMENT,
            `vref` INT(11) NOT NULL,
            `uid` INT(11) NOT NULL,
            `unit_id` SMALLINT(6) NOT NULL,
            `from_tier` TINYINT(4) NOT NULL DEFAULT 0,
            `to_tier` TINYINT(4) NOT NULL DEFAULT 1,
            `amt` INT(11) NOT NULL DEFAULT 0,
            `eachtime` DOUBLE NOT NULL DEFAULT 60,
            `timestamp` INT(11) NOT NULL DEFAULT 0,
            `timestamp2` INT(11) NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `idx_vref` (`vref`),
            KEY `idx_due` (`timestamp2`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;");

        @mysqli_query($db, "CREATE TABLE IF NOT EXISTS `{$prefix}veteran_report_logs` (
            `id` INT(11) NOT NULL AUTO_INCREMENT,
            `to_wref` INT(11) NOT NULL,
            `from_wref` INT(11) NOT NULL,
            `arrival_time` INT(11) NOT NULL,
            `role` VARCHAR(24) NOT NULL,
            `owner_uid` INT(11) NOT NULL DEFAULT 0,
            `payload` MEDIUMTEXT NOT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_match` (`to_wref`, `arrival_time`),
            KEY `idx_from_match` (`from_wref`, `to_wref`, `arrival_time`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;");

        self::$tableReady = true;
    }

    /**
     * Tier definitions (balanced per user specification):
     * - Tier 1 (Veteran ★):   -10% upkeep ONLY, +0% combat stats
     * - Tier 2 (Elite ★★):    -15% upkeep, +5% atk/di/dc
     * - Tier 3 (Champion ★★★): -20% upkeep, +10% atk/di/dc, 1 World Essence per batch of 10
     */
    public static function getTiers(): array
    {
        return [
            1 => [
                'tier'              => 1,
                'name'              => 'Veteran',
                'stars'             => '★',
                'css_class'         => 'vet-t1',
                'upkeep_discount'   => 0.10, // -10% upkeep (10 -> 9)
                'stat_bonus'        => 0.00, // Tier 1 pure upkeep saving
                'cost_mult'         => 2.00, // 200% of base unit cost per unit
                'time_mult'         => 0.40, // 40% of base unit training time per unit
                'essence_per_batch' => 0,    // 0 World Essence
                'req_infantry'      => [19 => 10, 12 => 5], // Barracks Lv 10, Blacksmith Lv 5
                'req_cavalry'       => [20 => 10, 12 => 5], // Stable Lv 10, Blacksmith Lv 5
            ],
            2 => [
                'tier'              => 2,
                'name'              => 'Elite',
                'stars'             => '★★',
                'css_class'         => 'vet-t2',
                'upkeep_discount'   => 0.15, // -15% upkeep (20 -> 17)
                'stat_bonus'        => 0.05, // +5% atk/di/dc
                'cost_mult'         => 4.00, // 400% of base unit cost per unit (from T1->T2)
                'time_mult'         => 0.70, // 70% of base unit training time per unit
                'essence_per_batch' => 0,
                'req_infantry'      => [19 => 15, 12 => 10, 13 => 10], // Barracks 15, BS 10, Armoury 10
                'req_cavalry'       => [20 => 15, 12 => 10, 13 => 10], // Stable 15, BS 10, Armoury 10
            ],
            3 => [
                'tier'              => 3,
                'name'              => 'Champion',
                'stars'             => '★★★',
                'css_class'         => 'vet-t3',
                'upkeep_discount'   => 0.20, // -20% upkeep (10 -> 8)
                'stat_bonus'        => 0.10, // +10% atk/di/dc
                'cost_mult'         => 7.00, // 700% of base unit cost per unit (from T2->T3)
                'time_mult'         => 1.00, // 100% of base unit training time per unit
                'essence_per_batch' => 1,    // 1 World Essence per 10 units promoted to T3
                'req_infantry'      => [19 => 20, 12 => 15, 13 => 15, 37 => 10], // Barracks 20, BS 15, Armoury 15, Hero Mansion 10
                'req_cavalry'       => [20 => 20, 12 => 15, 13 => 15, 37 => 10], // Stable 20, BS 15, Armoury 15, Hero Mansion 10
            ],
        ];
    }

    /**
     * Human-readable Indonesian building names for requirement display.
     */
    public static function getBuildingName(int $gid): string
    {
        $names = [
            12 => defined('BLACKSMITH') ? BLACKSMITH : 'Blacksmith',
            13 => defined('ARMOURY') ? ARMOURY : 'Armoury',
            19 => defined('BARRACKS') ? BARRACKS : 'Barracks',
            20 => defined('STABLE') ? STABLE : 'Stable',
            37 => defined('HERO_MANSION') ? HERO_MANSION : "Hero's Mansion",
        ];
        return $names[$gid] ?? ('Building #' . $gid);
    }

    /**
     * Determine whether unit ID is infantry or cavalry combat unit (eligible for Veteran Ranks).
     * Excludes: scouts, rams, catapults, chiefs/senators, settlers, Gaul traps (u99), Nature (31..40).
     */
    public static function isEligibleUnit(int $unitId): bool
    {
        if ($unitId < 1 || $unitId > 100) {
            return false;
        }
        // Exclude Nature (tribe 4) and Gaul traps / Nusantara chief slot 99
        if ($unitId >= 31 && $unitId <= 40) {
            return false;
        }
        if ($unitId === 99) {
            return false;
        }

        global $unitsbytype;
        if (!is_array($unitsbytype)) {
            $path = __DIR__ . '/Data/unitdata.php';
            if (is_file($path)) {
                include $path;
            }
        }
        if (!is_array($unitsbytype)) {
            return false;
        }

        $isCombatClass = in_array($unitId, $unitsbytype['infantry'] ?? [], true)
            || in_array($unitId, $unitsbytype['cavalry'] ?? [], true);
        if (!$isCombatClass) {
            return false;
        }

        $excluded = array_merge(
            $unitsbytype['scout'] ?? [],
            $unitsbytype['siege'] ?? [],
            $unitsbytype['expansion'] ?? []
        );
        return !in_array($unitId, $excluded, true);
    }

    /**
     * Return 'cavalry' or 'infantry' for a given unit ID.
     */
    public static function getUnitClass(int $unitId): string
    {
        global $unitsbytype;
        if (!is_array($unitsbytype)) {
            $path = __DIR__ . '/Data/unitdata.php';
            if (is_file($path)) {
                include $path;
            }
        }
        return in_array($unitId, $unitsbytype['cavalry'] ?? [], true) ? 'cavalry' : 'infantry';
    }

    /**
     * Load unit base data safely ($u1..$u100).
     */
    public static function getUnitData(int $unitId): ?array
    {
        $var = 'u' . $unitId;
        global $$var;
        if (!isset($$var) || !is_array($$var)) {
            $path = __DIR__ . '/Data/unitdata.php';
            if (is_file($path)) {
                include $path;
            }
        }
        return (isset($$var) && is_array($$var)) ? $$var : null;
    }

    /**
     * Get list of eligible unit IDs for a tribe (1..10).
     */
    public static function getEligibleUnitsForTribe(int $tribe): array
    {
        $tribe = (int)$tribe;
        if ($tribe < 1 || $tribe > 10 || $tribe === 4) {
            return [];
        }
        $start = ($tribe - 1) * 10 + 1;
        $end   = $tribe * 10;
        $list  = [];
        for ($i = $start; $i <= $end; $i++) {
            if (self::isEligibleUnit($i)) {
                $list[] = $i;
            }
        }
        return $list;
    }

    /**
     * Check building requirements for promoting a unit class ('infantry'|'cavalry') to target tier.
     * Returns ['met' => bool, 'requirements' => [...], 'missing' => [...]].
     */
    public static function checkBuildingRequirements(int $vref, int $targetTier, string $unitClass = 'infantry'): array
    {
        global $database;
        $tiers = self::getTiers();
        if (!isset($tiers[$targetTier])) {
            return ['met' => false, 'requirements' => [], 'missing' => ['Tier tidak valid']];
        }

        $reqMap = ($unitClass === 'cavalry')
            ? $tiers[$targetTier]['req_cavalry']
            : $tiers[$targetTier]['req_infantry'];

        $requirements = [];
        $missing = [];
        foreach ($reqMap as $gid => $reqLvl) {
            $currLvl = $database ? (int)$database->getFieldLevelInVillage($vref, $gid) : 0;
            $ok = $currLvl >= $reqLvl;
            $name = self::getBuildingName((int)$gid);
            $requirements[] = [
                'gid'      => (int)$gid,
                'name'     => $name,
                'required' => (int)$reqLvl,
                'current'  => $currLvl,
                'met'      => $ok,
            ];
            if (!$ok) {
                $missing[] = sprintf('%s Lv %d (saat ini Lv %d)', $name, $reqLvl, $currLvl);
            }
        }

        return [
            'met'          => empty($missing),
            'requirements' => $requirements,
            'missing'      => $missing,
        ];
    }

    /**
     * Calculate cost & duration for promoting $amt units (must be multiple of BATCH_SIZE) to $toTier.
     */
    public static function getPromotionCostAndTime(int $vref, int $unitId, int $toTier, int $amt): array
    {
        global $database;
        $tiers = self::getTiers();
        $data = self::getUnitData($unitId);
        if (!isset($tiers[$toTier]) || !$data) {
            return ['wood' => 0, 'clay' => 0, 'iron' => 0, 'crop' => 0, 'essence' => 0, 'eachtime' => 60, 'total_time' => 60];
        }

        $t = $tiers[$toTier];
        $batches = max(1, (int)ceil($amt / self::BATCH_SIZE));

        $wood    = (int)round(($data['wood'] ?? 0) * $t['cost_mult'] * $amt);
        $clay    = (int)round(($data['clay'] ?? 0) * $t['cost_mult'] * $amt);
        $iron    = (int)round(($data['iron'] ?? 0) * $t['cost_mult'] * $amt);
        $crop    = (int)round(($data['crop'] ?? 0) * $t['cost_mult'] * $amt);
        $essence = (int)($t['essence_per_batch'] * $batches);

        $speed = (defined('SPEED') && SPEED > 0) ? (float)SPEED : 1.0;
        $unitClass = self::getUnitClass($unitId);
        $trainGid = ($unitClass === 'cavalry') ? 20 : 19;
        $trainLvl = $database ? (int)$database->getFieldLevelInVillage($vref, $trainGid) : 1;
        $reqLvl = ($unitClass === 'cavalry') ? ($t['req_cavalry'][20] ?? 10) : ($t['req_infantry'][19] ?? 10);
        $lvlBonus = max(0, $trainLvl - $reqLvl);
        $speedFactor = max(0.5, 1.0 - ($lvlBonus * 0.03));

        $baseTime = max(10, (float)($data['time'] ?? 600));
        $eachtime = max(1.0, round(($baseTime * $t['time_mult'] * $speedFactor) / $speed, 2));
        $totalTime = (int)ceil($eachtime * $amt);

        return [
            'wood'       => $wood,
            'clay'       => $clay,
            'iron'       => $iron,
            'crop'       => $crop,
            'essence'    => $essence,
            'eachtime'   => $eachtime,
            'total_time' => $totalTime,
        ];
    }

    /**
     * Get World Essence count for user (reuses HeroForge itemid 210).
     */
    public static function getEssenceCount(int $uid): int
    {
        $db = self::db();
        if (!$db || $uid <= 0) {
            return 0;
        }
        $uid = (int)$uid;
        $res = @mysqli_query($db, "SELECT COALESCE(SUM(quantity), 0) AS total FROM `" . TB_PREFIX . "hero_items` WHERE uid = {$uid} AND itemid = " . self::ESSENCE_ITEM_ID . " AND equipped = 0");
        if (!$res) {
            return 0;
        }
        $row = mysqli_fetch_assoc($res);
        return (int)($row['total'] ?? 0);
    }

    /**
     * Deduct World Essence safely from unequipped hero_items rows.
     */
    public static function deductEssence(int $uid, int $amount): bool
    {
        $db = self::db();
        $uid = (int)$uid;
        $amount = (int)$amount;
        if ($amount <= 0) {
            return true;
        }
        if (!$db || $uid <= 0 || self::getEssenceCount($uid) < $amount) {
            return false;
        }

        $remaining = $amount;
        $res = @mysqli_query($db, "SELECT id, quantity FROM `" . TB_PREFIX . "hero_items` WHERE uid = {$uid} AND itemid = " . self::ESSENCE_ITEM_ID . " AND equipped = 0 ORDER BY id ASC");
        if (!$res) {
            return false;
        }
        while ($remaining > 0 && ($row = mysqli_fetch_assoc($res))) {
            $rowId = (int)$row['id'];
            $qty = (int)$row['quantity'];
            if ($qty <= $remaining) {
                @mysqli_query($db, "DELETE FROM `" . TB_PREFIX . "hero_items` WHERE id = {$rowId} LIMIT 1");
                $remaining -= $qty;
            } else {
                $newQty = $qty - $remaining;
                @mysqli_query($db, "UPDATE `" . TB_PREFIX . "hero_items` SET quantity = {$newQty} WHERE id = {$rowId} LIMIT 1");
                $remaining = 0;
            }
        }
        return ($remaining === 0);
    }

    /**
     * Fetch raw veteran counts grouped as [unit_id => [1 => c1, 2 => c2, 3 => c3]].
     */
    public static function getOwnerVeterans(string $ownerType, int $ownerId): array
    {
        self::ensureTables();
        $db = self::db();
        if (!$db || $ownerId <= 0) {
            return [];
        }
        $ot = mysqli_real_escape_string($db, $ownerType);
        $oid = (int)$ownerId;
        $res = @mysqli_query($db, "SELECT unit_id, tier, count FROM `" . TB_PREFIX . "unit_veterans` WHERE owner_type = '{$ot}' AND owner_id = {$oid} AND count > 0");
        if (!$res) {
            return [];
        }
        $out = [];
        while ($row = mysqli_fetch_assoc($res)) {
            $u = (int)$row['unit_id'];
            $t = (int)$row['tier'];
            $c = (int)$row['count'];
            if ($t < 1 || $t > 3 || $c <= 0) {
                continue;
            }
            if (!isset($out[$u])) {
                $out[$u] = [1 => 0, 2 => 0, 3 => 0];
            }
            $out[$u][$t] += $c;
        }
        return $out;
    }

    /**
     * Clamp veteran counts so T1+T2+T3 never exceeds actual total unit count.
     * Drops excess from lowest tier first.
     */
    public static function clampCounts(int $totalUnits, array $tiers): array
    {
        $t1 = max(0, (int)($tiers[1] ?? 0));
        $t2 = max(0, (int)($tiers[2] ?? 0));
        $t3 = max(0, (int)($tiers[3] ?? 0));
        $totalUnits = max(0, $totalUnits);

        $t3 = min($t3, $totalUnits);
        $t2 = min($t2, max(0, $totalUnits - $t3));
        $t1 = min($t1, max(0, $totalUnits - $t3 - $t2));
        return [1 => $t1, 2 => $t2, 3 => $t3];
    }

    /**
     * Add or subtract veteran count for an owner slot.
     */
    public static function modifyVeteranCount(string $ownerType, int $ownerId, int $unitId, int $tier, int $delta): void
    {
        self::ensureTables();
        $db = self::db();
        if (!$db || $ownerId <= 0 || $unitId < 1 || $tier < 1 || $tier > 3 || $delta === 0) {
            return;
        }
        $ot = mysqli_real_escape_string($db, $ownerType);
        $oid = (int)$ownerId;
        $u = (int)$unitId;
        $t = (int)$tier;
        $now = time();

        if ($delta > 0) {
            $d = (int)$delta;
            @mysqli_query($db, "INSERT INTO `" . TB_PREFIX . "unit_veterans` (`owner_type`, `owner_id`, `unit_id`, `tier`, `count`, `updated`)
                VALUES ('{$ot}', {$oid}, {$u}, {$t}, {$d}, {$now})
                ON DUPLICATE KEY UPDATE `count` = `count` + {$d}, `updated` = {$now}");
        } else {
            $abs = (int)abs($delta);
            @mysqli_query($db, "UPDATE `" . TB_PREFIX . "unit_veterans`
                SET `count` = GREATEST(0, `count` - {$abs}), `updated` = {$now}
                WHERE owner_type = '{$ot}' AND owner_id = {$oid} AND unit_id = {$u} AND tier = {$t}");
            @mysqli_query($db, "DELETE FROM `" . TB_PREFIX . "unit_veterans`
                WHERE owner_type = '{$ot}' AND owner_id = {$oid} AND unit_id = {$u} AND tier = {$t} AND count <= 0");
        }
    }

    /**
     * Set exact veteran tier counts for a specific owner & unit.
     */
    public static function setUnitTiers(string $ownerType, int $ownerId, int $unitId, array $tiers): void
    {
        self::ensureTables();
        $db = self::db();
        if (!$db || $ownerId <= 0 || $unitId < 1) {
            return;
        }
        $ot = mysqli_real_escape_string($db, $ownerType);
        $oid = (int)$ownerId;
        $u = (int)$unitId;
        $now = time();

        for ($t = 1; $t <= 3; $t++) {
            $cnt = max(0, (int)($tiers[$t] ?? 0));
            if ($cnt <= 0) {
                @mysqli_query($db, "DELETE FROM `" . TB_PREFIX . "unit_veterans` WHERE owner_type = '{$ot}' AND owner_id = {$oid} AND unit_id = {$u} AND tier = {$t}");
            } else {
                @mysqli_query($db, "INSERT INTO `" . TB_PREFIX . "unit_veterans` (`owner_type`, `owner_id`, `unit_id`, `tier`, `count`, `updated`)
                    VALUES ('{$ot}', {$oid}, {$u}, {$t}, {$cnt}, {$now})
                    ON DUPLICATE KEY UPDATE `count` = {$cnt}, `updated` = {$now}");
            }
        }
    }

    /**
     * Remove all veteran records for an owner (e.g., village conquered, movement deleted).
     */
    public static function clearOwner(string $ownerType, int $ownerId): void
    {
        self::ensureTables();
        $db = self::db();
        if (!$db || $ownerId <= 0) {
            return;
        }
        $ot = mysqli_real_escape_string($db, $ownerType);
        $oid = (int)$ownerId;
        @mysqli_query($db, "DELETE FROM `" . TB_PREFIX . "unit_veterans` WHERE owner_type = '{$ot}' AND owner_id = {$oid}");
    }

    /**
     * Transfer veteran counts when sending troops (attack/raid/reinforce/recall).
     * Automatically prioritizes sending highest tier first (T3 -> T2 -> T1 -> Normal).
     *
     * @param array $sentByUnitId [unit_id => sent_count]
     */
    public static function transferForSend(string $fromType, int $fromId, string $toType, int $toId, array $sentByUnitId): void
    {
        self::ensureTables();
        if ($fromId <= 0 || $toId <= 0 || empty($sentByUnitId)) {
            return;
        }
        $src = self::getOwnerVeterans($fromType, $fromId);
        if (empty($src)) {
            return;
        }

        foreach ($sentByUnitId as $unitId => $sentAmt) {
            $unitId = (int)$unitId;
            $rem = (int)$sentAmt;
            if ($rem <= 0 || empty($src[$unitId])) {
                continue;
            }
            for ($t = 3; $t >= 1; $t--) {
                if ($rem <= 0) {
                    break;
                }
                $avail = (int)($src[$unitId][$t] ?? 0);
                if ($avail <= 0) {
                    continue;
                }
                $take = min($rem, $avail);
                self::modifyVeteranCount($fromType, $fromId, $unitId, $t, -$take);
                self::modifyVeteranCount($toType, $toId, $unitId, $t, $take);
                $rem -= $take;
            }
        }
    }

    /**
     * Transfer ALL veterans from one owner to another (e.g., movement arriving at village/enforcement).
     */
    public static function transferAll(string $fromType, int $fromId, string $toType, int $toId): void
    {
        self::ensureTables();
        if ($fromId <= 0 || $toId <= 0) {
            return;
        }
        $src = self::getOwnerVeterans($fromType, $fromId);
        if (empty($src)) {
            return;
        }
        foreach ($src as $unitId => $tiers) {
            for ($t = 1; $t <= 3; $t++) {
                $cnt = (int)($tiers[$t] ?? 0);
                if ($cnt > 0) {
                    self::modifyVeteranCount($toType, $toId, (int)$unitId, $t, $cnt);
                }
            }
        }
        self::clearOwner($fromType, $fromId);
    }

    /**
     * Calculate total crop upkeep discount for a unit array with optional veteran map.
     * Discounts: T1 = -10%, T2 = -15%, T3 = -20% of unit base pop.
     */
    public static function calculateDiscountFromVeterans(array $vetMap, array $actualCountsByUnitId = []): float
    {
        if (empty($vetMap)) {
            return 0.0;
        }
        $tiersDef = self::getTiers();
        $discount = 0.0;
        foreach ($vetMap as $unitId => $tiers) {
            $unitId = (int)$unitId;
            if (!self::isEligibleUnit($unitId)) {
                continue;
            }
            $data = self::getUnitData($unitId);
            if (!$data) {
                continue;
            }
            $pop = (float)($data['pop'] ?? 1);
            if (array_key_exists($unitId, $actualCountsByUnitId)) {
                $tiers = self::clampCounts((int)$actualCountsByUnitId[$unitId], $tiers);
            }
            for ($t = 1; $t <= 3; $t++) {
                $cnt = (int)($tiers[$t] ?? 0);
                if ($cnt > 0 && isset($tiersDef[$t])) {
                    $discount += $cnt * $pop * $tiersDef[$t]['upkeep_discount'];
                }
            }
        }
        return round($discount, 2);
    }

    /**
     * Calculate total crop upkeep saved for a village (includes own troops + stationed reinforcements).
     */
    public static function getVillageUpkeepDiscount(int $vref, array $ownUnitRow = []): float
    {
        self::ensureTables();
        $db = self::db();
        if (!$db || $vref <= 0) {
            return 0.0;
        }
        $totalDiscount = 0.0;

        // 1. Own village veterans
        $ownVet = self::getOwnerVeterans('village', $vref);
        if (!empty($ownVet)) {
            $actual = [];
            if (!empty($ownUnitRow)) {
                foreach ($ownVet as $uid => $_) {
                    $actual[$uid] = (int)($ownUnitRow['u' . $uid] ?? 0);
                }
            }
            $totalDiscount += self::calculateDiscountFromVeterans($ownVet, $actual);
        }

        // 2. Enforcements stationed at this village
        $res = @mysqli_query($db, "SELECT * FROM `" . TB_PREFIX . "enforcement` WHERE vref = " . (int)$vref);
        if ($res) {
            while ($enf = mysqli_fetch_assoc($res)) {
                $enfId = (int)$enf['id'];
                $enfVet = self::getOwnerVeterans('enforcement', $enfId);
                if (empty($enfVet)) {
                    continue;
                }
                $actual = [];
                foreach ($enfVet as $uid => $_) {
                    $actual[$uid] = (int)($enf['u' . $uid] ?? 0);
                }
                $totalDiscount += self::calculateDiscountFromVeterans($enfVet, $actual);
            }
        }

        return round($totalDiscount, 2);
    }

    /**
     * Return effective combat stat multiplier for a unit group given its tier breakdown.
     * Normal = 1.00, T1 = 1.00, T2 = 1.05, T3 = 1.10.
     */
    public static function getEffectiveStatMultiplier(int $totalUnits, array $tiers): float
    {
        if ($totalUnits <= 0 || empty($tiers)) {
            return 1.0;
        }
        $clamped = self::clampCounts($totalUnits, $tiers);
        $tiersDef = self::getTiers();
        $bonusSum = 0.0;
        for ($t = 1; $t <= 3; $t++) {
            $cnt = (int)($clamped[$t] ?? 0);
            if ($cnt > 0 && isset($tiersDef[$t])) {
                $bonusSum += $cnt * $tiersDef[$t]['stat_bonus'];
            }
        }
        return 1.0 + ($bonusSum / $totalUnits);
    }

    /**
     * Allocate casualties strictly "Normal dies first, then T1, then T2, then T3".
     * Returns detailed breakdown:
     * [
     *   'sent' => ['n'=>, 't1'=>, 't2'=>, 't3'=>],
     *   'dead' => ['n'=>, 't1'=>, 't2'=>, 't3'=>],
     *   'remaining' => [1=>, 2=>, 3=>],
     * ]
     */
    public static function computeNormalFirstLossBreakdown(int $totalUnits, int $deadUnits, array $tiers): array
    {
        $totalUnits = max(0, $totalUnits);
        $deadUnits  = max(0, min($totalUnits, $deadUnits));
        $clamped    = self::clampCounts($totalUnits, $tiers);

        $t1 = $clamped[1];
        $t2 = $clamped[2];
        $t3 = $clamped[3];
        $n  = max(0, $totalUnits - ($t1 + $t2 + $t3));

        $rem = $deadUnits;
        $deadN  = min($rem, $n);  $rem -= $deadN;
        $deadT1 = min($rem, $t1); $rem -= $deadT1;
        $deadT2 = min($rem, $t2); $rem -= $deadT2;
        $deadT3 = min($rem, $t3);

        return [
            'sent' => ['n' => $n, 't1' => $t1, 't2' => $t2, 't3' => $t3],
            'dead' => ['n' => $deadN, 't1' => $deadT1, 't2' => $deadT2, 't3' => $deadT3],
            'remaining' => [
                1 => $t1 - $deadT1,
                2 => $t2 - $deadT2,
                3 => $t3 - $deadT3,
            ],
        ];
    }

    /**
     * Apply "Normal dies first" losses for a set of units on an owner, persist updates,
     * and return breakdown map [unit_id => breakdown] (only for units with veterans).
     */
    public static function applyNormalFirstLosses(string $ownerType, int $ownerId, array $totalsByUnit, array $deadByUnit): array
    {
        self::ensureTables();
        $vetMap = self::getOwnerVeterans($ownerType, $ownerId);
        if (empty($vetMap)) {
            return [];
        }

        $reportBreakdown = [];
        foreach ($vetMap as $unitId => $tiers) {
            $unitId = (int)$unitId;
            $total = (int)($totalsByUnit[$unitId] ?? 0);
            $dead  = (int)($deadByUnit[$unitId] ?? 0);
            if ($total <= 0) {
                self::setUnitTiers($ownerType, $ownerId, $unitId, [1 => 0, 2 => 0, 3 => 0]);
                continue;
            }
            $clamped = self::clampCounts($total, $tiers);
            if (($clamped[1] + $clamped[2] + $clamped[3]) <= 0) {
                self::setUnitTiers($ownerType, $ownerId, $unitId, [1 => 0, 2 => 0, 3 => 0]);
                continue;
            }
            $bd = self::computeNormalFirstLossBreakdown($total, $dead, $clamped);
            self::setUnitTiers($ownerType, $ownerId, $unitId, $bd['remaining']);
            $reportBreakdown[$unitId] = $bd;
        }
        return $reportBreakdown;
    }

    /**
     * Queue promotion of units (in multiples of BATCH_SIZE).
     * Returns ['ok' => bool, 'error' => string, 'message' => string].
     */
    public static function queuePromotion(int $uid, int $vref, int $unitId, int $toTier, int $amt): array
    {
        self::ensureTables();
        global $database;

        $uid    = (int)$uid;
        $vref   = (int)$vref;
        $unitId = (int)$unitId;
        $toTier = (int)$toTier;
        $amt    = (int)$amt;

        if ($uid <= 0 || $vref <= 0) {
            return ['ok' => false, 'error' => 'Desa atau pemain tidak valid.'];
        }
        if (!self::isEligibleUnit($unitId)) {
            return ['ok' => false, 'error' => 'Unit ini tidak dapat dipromosikan menjadi Veteran.'];
        }
        $tiers = self::getTiers();
        if (!isset($tiers[$toTier])) {
            return ['ok' => false, 'error' => 'Tier veteran tidak valid.'];
        }
        if ($amt <= 0 || ($amt % self::BATCH_SIZE) !== 0) {
            return ['ok' => false, 'error' => 'Jumlah promosi harus kelipatan ' . self::BATCH_SIZE . ' unit.'];
        }

        // Check building requirements strictly on backend!
        $unitClass = self::getUnitClass($unitId);
        $reqCheck = self::checkBuildingRequirements($vref, $toTier, $unitClass);
        if (!$reqCheck['met']) {
            return [
                'ok' => false,
                'error' => 'Syarat bangunan belum terpenuhi: ' . implode(', ', $reqCheck['missing']),
            ];
        }

        // Check 50% cap explicitly when promoting Normal -> Tier 1
        $fromTier = $toTier - 1;
        if ($fromTier === 0) {
            $capInfo = self::getCapInfo($vref, $unitId);
            if ($amt > $capInfo['remaining_cap']) {
                return [
                    'ok' => false,
                    'error' => "Batas maksimal veteran 50% tercapai! Kuota terpakai {$capInfo['used_slots']} / {$capInfo['max_veterans']} (sisa kuota: {$capInfo['remaining_cap']}).",
                ];
            }
        }

        // Check available source-tier units in village (subtracting already-queued promotions from same source tier!)
        $available = self::getAvailableSourceUnits($vref, $unitId, $fromTier);
        if ($amt > $available) {
            $srcName = ($fromTier === 0) ? 'Normal' : ($tiers[$fromTier]['name'] . ' ' . $tiers[$fromTier]['stars']);
            return ['ok' => false, 'error' => "Unit {$srcName} yang tersedia tidak cukup (tersedia: {$available})."];
        }

        // Check resources & World Essence
        $cost = self::getPromotionCostAndTime($vref, $unitId, $toTier, $amt);
        $vInfo = $database->getVillage($vref);
        if (!$vInfo) {
            return ['ok' => false, 'error' => 'Data desa tidak ditemukan.'];
        }
        if (
            (float)$vInfo['wood'] < $cost['wood'] ||
            (float)$vInfo['clay'] < $cost['clay'] ||
            (float)$vInfo['iron'] < $cost['iron'] ||
            (float)$vInfo['crop'] < $cost['crop']
        ) {
            return ['ok' => false, 'error' => 'Sumber daya desa tidak mencukupi.'];
        }

        if ($cost['essence'] > 0) {
            $hasEss = self::getEssenceCount($uid);
            if ($hasEss < $cost['essence']) {
                return ['ok' => false, 'error' => "World Essence tidak cukup (butuh {$cost['essence']}, punya {$hasEss})."];
            }
            if (!self::deductEssence($uid, $cost['essence'])) {
                return ['ok' => false, 'error' => 'Gagal memotong World Essence.'];
            }
        }

        // Deduct resources
        $database->modifyResource($vref, $cost['wood'], $cost['clay'], $cost['iron'], $cost['crop'], 0);

        // Deduct source-tier veteran immediately ONLY if fromTier >= 1 (reserves them so they can't be sent away mid-upgrade)
        // For fromTier == 0 (Normal), we check queued reservation in getAvailableSourceUnits().
        if ($fromTier >= 1) {
            self::modifyVeteranCount('village', $vref, $unitId, $fromTier, -$amt);
        }

        // Calculate queue finish time (chains after existing queue for same village)
        $db = self::db();
        $now = time();
        $resLast = @mysqli_query($db, "SELECT MAX(timestamp) AS last_ts FROM `" . TB_PREFIX . "veteran_training` WHERE vref = {$vref}");
        $lastTs = 0;
        if ($resLast && ($r = mysqli_fetch_assoc($resLast))) {
            $lastTs = (int)($r['last_ts'] ?? 0);
        }
        $startAt = ($lastTs > $now) ? $lastTs : $now;
        $endAt = $startAt + (int)ceil($cost['eachtime'] * $amt);
        $nextAt = $startAt + (int)ceil($cost['eachtime']);
        $each = (float)$cost['eachtime'];

        @mysqli_query($db, "INSERT INTO `" . TB_PREFIX . "veteran_training`
            (`vref`, `uid`, `unit_id`, `from_tier`, `to_tier`, `amt`, `eachtime`, `timestamp`, `timestamp2`)
            VALUES ({$vref}, {$uid}, {$unitId}, {$fromTier}, {$toTier}, {$amt}, {$each}, {$endAt}, {$nextAt})");

        $tName = $tiers[$toTier]['name'] . ' ' . $tiers[$toTier]['stars'];
        return [
            'ok' => true,
            'message' => "Pelatihan {$amt} unit menuju {$tName} telah dimasukkan ke antrean!",
        ];
    }

    /**
     * Compute 50% veteran cap info for a unit at a village.
     * Accounts for all active veterans (T1+T2+T3) AND queued promotions
     * (both Normal->T1 and in-flight T1->T2 / T2->T3) so the cap cannot be bypassed.
     */
    public static function getCapInfo(int $vref, int $unitId): array
    {
        global $database;
        $unitRow = $database ? $database->getUnit($vref, false) : [];
        $totalUnits = (int)($unitRow['u' . $unitId] ?? 0);
        $vetMap = self::getOwnerVeterans('village', $vref);
        $clamped = self::clampCounts($totalUnits, $vetMap[$unitId] ?? []);

        $currentVet = $clamped[1] + $clamped[2] + $clamped[3];
        $queuedT1   = self::getQueuedAmountFromTier($vref, $unitId, 0);
        $queuedUp   = self::getQueuedAmountFromTier($vref, $unitId, 1)
                    + self::getQueuedAmountFromTier($vref, $unitId, 2);
        $usedSlots  = $currentVet + $queuedT1 + $queuedUp;
        $maxVet     = (int)floor($totalUnits * self::MAX_VETERAN_RATIO);

        return [
            'total_units'   => $totalUnits,
            'max_veterans'  => $maxVet,
            'current_vet'   => $currentVet,
            'queued_t1'     => $queuedT1,
            'queued_up'     => $queuedUp,
            'used_slots'    => $usedSlots,
            'remaining_cap' => max(0, $maxVet - $usedSlots),
        ];
    }

    /**
     * Get how many units of $fromTier are currently available for promotion at $vref.
     */
    public static function getAvailableSourceUnits(int $vref, int $unitId, int $fromTier): int
    {
        global $database;
        $unitRow = $database ? $database->getUnit($vref, false) : [];
        $totalUnits = (int)($unitRow['u' . $unitId] ?? 0);
        $vetMap = self::getOwnerVeterans('village', $vref);
        $clamped = self::clampCounts($totalUnits, $vetMap[$unitId] ?? []);

        if ($fromTier === 0) {
            $capInfo = self::getCapInfo($vref, $unitId);
            $normal = max(0, $totalUnits - ($clamped[1] + $clamped[2] + $clamped[3]));
            $availNormal = max(0, $normal - $capInfo['queued_t1']);
            return min($availNormal, $capInfo['remaining_cap']);
        }
        // For fromTier >= 1, already deducted from unit_veterans on queue start.
        return max(0, (int)($clamped[$fromTier] ?? 0));
    }

    /**
     * Sum queued promotion units still waiting in queue from $fromTier.
     */
    public static function getQueuedAmountFromTier(int $vref, int $unitId, int $fromTier): int
    {
        self::ensureTables();
        $db = self::db();
        if (!$db) {
            return 0;
        }
        $res = @mysqli_query($db, "SELECT COALESCE(SUM(amt), 0) AS total FROM `" . TB_PREFIX . "veteran_training`
            WHERE vref = " . (int)$vref . " AND unit_id = " . (int)$unitId . " AND from_tier = " . (int)$fromTier);
        if (!$res) {
            return 0;
        }
        $row = mysqli_fetch_assoc($res);
        return (int)($row['total'] ?? 0);
    }

    /**
     * Get active promotion queue for a village.
     */
    public static function getVillageQueue(int $vref): array
    {
        self::ensureTables();
        $db = self::db();
        if (!$db || $vref <= 0) {
            return [];
        }
        $res = @mysqli_query($db, "SELECT * FROM `" . TB_PREFIX . "veteran_training` WHERE vref = " . (int)$vref . " ORDER BY timestamp ASC, id ASC");
        if (!$res) {
            return [];
        }
        $rows = [];
        while ($row = mysqli_fetch_assoc($res)) {
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Process due veteran promotion queue entries (called from AutomationTraining).
     */
    public static function processQueue(): void
    {
        self::ensureTables();
        $db = self::db();
        if (!$db) {
            return;
        }
        $now = time();
        $res = @mysqli_query($db, "SELECT * FROM `" . TB_PREFIX . "veteran_training` WHERE timestamp2 <= {$now} ORDER BY id ASC LIMIT 100");
        if (!$res) {
            return;
        }

        while ($q = mysqli_fetch_assoc($res)) {
            $id       = (int)$q['id'];
            $vref     = (int)$q['vref'];
            $unitId   = (int)$q['unit_id'];
            $toTier   = (int)$q['to_tier'];
            $amt      = (int)$q['amt'];
            $eachtime = max(1.0, (float)$q['eachtime']);
            $ts2      = (int)$q['timestamp2'];

            $done = 1;
            if ($eachtime > 0 && $now > $ts2) {
                $done += (int)floor(($now - $ts2) / $eachtime);
            }
            $done = min($amt, max(1, $done));

            // Add completed veteran units to village
            self::modifyVeteranCount('village', $vref, $unitId, $toTier, $done);

            $remaining = $amt - $done;
            if ($remaining <= 0) {
                @mysqli_query($db, "DELETE FROM `" . TB_PREFIX . "veteran_training` WHERE id = {$id} LIMIT 1");
            } else {
                $newTs2 = $ts2 + (int)ceil($done * $eachtime);
                @mysqli_query($db, "UPDATE `" . TB_PREFIX . "veteran_training` SET amt = {$remaining}, timestamp2 = {$newTs2} WHERE id = {$id} LIMIT 1");
            }
        }
    }

    /**
     * Save battle veteran breakdown for display in Battle Reports (Templates/Notice/1.tpl & 3.tpl).
     */
    public static function saveReportLog(int $toWref, int $fromWref, int $arrivalTime, string $role, int $ownerUid, array $breakdown): void
    {
        if (empty($breakdown)) {
            return;
        }
        self::ensureTables();
        $db = self::db();
        if (!$db) {
            return;
        }
        $roleEsc = mysqli_real_escape_string($db, $role);
        $jsonEsc = mysqli_real_escape_string($db, json_encode($breakdown));
        @mysqli_query($db, "INSERT INTO `" . TB_PREFIX . "veteran_report_logs`
            (`to_wref`, `from_wref`, `arrival_time`, `role`, `owner_uid`, `payload`)
            VALUES (" . (int)$toWref . ", " . (int)$fromWref . ", " . (int)$arrivalTime . ", '{$roleEsc}', " . (int)$ownerUid . ", '{$jsonEsc}')");
    }

    /**
     * Retrieve report logs matching a battle notice row.
     */
    public static function getReportLogs(int $toWref, int $fromWref, int $arrivalTime): array
    {
        self::ensureTables();
        $db = self::db();
        if (!$db || $toWref <= 0 || $arrivalTime <= 0) {
            return [];
        }
        $fromSql = ($fromWref > 0) ? "AND (from_wref = " . (int)$fromWref . " OR from_wref = 0)" : '';
        $res = @mysqli_query($db, "SELECT role, owner_uid, payload FROM `" . TB_PREFIX . "veteran_report_logs`
            WHERE to_wref = " . (int)$toWref . " AND arrival_time = " . (int)$arrivalTime . " {$fromSql} ORDER BY id ASC");
        if (!$res) {
            return [];
        }
        $logs = [];
        while ($row = mysqli_fetch_assoc($res)) {
            $decoded = json_decode($row['payload'], true);
            if (!is_array($decoded) || empty($decoded)) {
                continue;
            }
            $logs[] = [
                'role'      => $row['role'],
                'owner_uid' => (int)$row['owner_uid'],
                'data'      => $decoded,
            ];
        }
        return $logs;
    }

    /**
     * Render HTML for a unit icon with Veteran glowing border + star badge.
     */
    public static function renderUnitIcon(int $unitId, int $tier, string $title = ''): string
    {
        $tier = max(0, min(3, $tier));
        $tTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        if ($tier <= 0) {
            return '<img class="unit u' . $unitId . '" src="img/x.gif" alt="' . $tTitle . '" title="' . $tTitle . '" />';
        }
        $stars = str_repeat('★', $tier);
        return '<span class="vet-icon vet-t' . $tier . '" title="' . $tTitle . '">'
            . '<img class="unit u' . $unitId . '" src="img/x.gif" alt="' . $tTitle . '" />'
            . '<span class="vet-stars">' . $stars . '</span>'
            . '</span>';
    }
}
