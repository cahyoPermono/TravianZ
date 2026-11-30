<?php

#################################################################################
##              -= YOU MAY NOT REMOVE OR CHANGE THIS NOTICE =-                 ##
## --------------------------------------------------------------------------- ##
##  Filename       : Ormas.php                                                 ##
##  Type           : Dynamic Village Thug & Ormas Nuisance Engine for TravianZ ##
##  Purpose        : Random events where local gangs (Pemuda Pancasila,        ##
##                   Banser Pencari Rawon, Komplotan Herkules, Ormas Setempat) ##
##                   visit villages, extort resources/crop, and apply debuffs  ##
## --------------------------------------------------------------------------- ##
##  Project        : TravianZ                                                  ##
##  License        : TravianZ Project                                          ##
##  Copyright      : TravianZ (c) 2010-2026. All rights reserved.              ##
#################################################################################

class Ormas {

    const TYPE_NONE       = 0;
    const TYPE_PP         = 1; // Pemuda Pancasila (Pungli Loreng Jeruk)
    const TYPE_BANSER     = 2; // Banser Pencari Rawon di Kondangan
    const TYPE_HERKULES   = 3; // Komplotan Herkules (Penguasa Lapak Pasar)
    const TYPE_SETEMPAT   = 4; // Ormas Setempat (Uang Rokok & Jatah Kamling)

    /**
     * Database connection resolution.
     */
    private static function db() {
        if (isset($GLOBALS['database']) && isset($GLOBALS['database']->dblink)) {
            return $GLOBALS['database']->dblink;
        }
        if (isset($GLOBALS['link']) && $GLOBALS['link']) {
            return $GLOBALS['link'];
        }
        return null;
    }

    /**
     * Create ormas table if not existing.
     */
    public static function ensureTable(): void {
        $db = self::db();
        if (!$db) return;

        $q = "CREATE TABLE IF NOT EXISTS `" . TB_PREFIX . "village_ormas` (
            `vref` int(11) NOT NULL,
            `ormas_type` tinyint(2) NOT NULL DEFAULT 0,
            `severity` tinyint(2) NOT NULL DEFAULT 1,
            `start_time` int(11) NOT NULL DEFAULT 0,
            `end_time` int(11) NOT NULL DEFAULT 0,
            `cooldown_until` int(11) NOT NULL DEFAULT 0,
            `demands` varchar(255) NOT NULL DEFAULT '',
            `created_at` int(11) NOT NULL DEFAULT 0,
            PRIMARY KEY (`vref`),
            KEY `end_time` (`end_time`),
            KEY `cooldown_until` (`cooldown_until`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
        @mysqli_query($db, $q);

        // Self-healing migration if table was created previously without cooldown_until
        $chk = @mysqli_query($db, "SHOW COLUMNS FROM `" . TB_PREFIX . "village_ormas` LIKE 'cooldown_until'");
        if ($chk && mysqli_num_rows($chk) == 0) {
            @mysqli_query($db, "ALTER TABLE `" . TB_PREFIX . "village_ormas` ADD COLUMN `cooldown_until` int(11) NOT NULL DEFAULT 0 AFTER `end_time`, ADD INDEX `cooldown_until` (`cooldown_until`);");
        }
    }

    /**
     * Get active ormas record for a village.
     */
    public static function getVillageOrmas(int $vref): ?array {
        if (defined('ORMAS_SYSTEM_ENABLED') && !ORMAS_SYSTEM_ENABLED) {
            return null;
        }

        self::ensureTable();
        $db = self::db();
        if (!$db || $vref <= 0) return null;

        $res = @mysqli_query($db, "SELECT * FROM `" . TB_PREFIX . "village_ormas` WHERE `vref` = " . (int)$vref . " LIMIT 1");
        if ($res && ($row = mysqli_fetch_assoc($res))) {
            if ((int)$row['ormas_type'] > 0) {
                // If end_time has passed, auto-dismiss and start 3-day cooldown
                if ((int)$row['end_time'] > 0 && (int)$row['end_time'] <= time()) {
                    self::dismissOrmas($vref);
                    return null;
                }
                return $row;
            }
        }
        return null;
    }

    /**
     * Check if a village is currently afflicted by an Ormas.
     */
    public static function isVillageAfflicted(int $vref): bool {
        $data = self::getVillageOrmas($vref);
        return !empty($data) && (int)($data['ormas_type'] ?? 0) > 0;
    }

    /**
     * Check if a village is currently immune from Ormas visits (in cooldown period).
     */
    public static function isVillageImmune(int $vref): bool {
        return self::getCooldownRemaining($vref) > 0;
    }

    /**
     * Get remaining cooldown seconds for a village.
     */
    public static function getCooldownRemaining(int $vref): int {
        self::ensureTable();
        $db = self::db();
        if (!$db || $vref <= 0) return 0;

        $res = @mysqli_query($db, "SELECT `cooldown_until` FROM `" . TB_PREFIX . "village_ormas` WHERE `vref` = " . (int)$vref . " LIMIT 1");
        if ($res && ($row = mysqli_fetch_assoc($res))) {
            $until = (int)($row['cooldown_until'] ?? 0);
            $now = time();
            if ($until > $now) {
                return $until - $now;
            }
        }
        return 0;
    }

    /**
     * Manually clear cooldown for a village (e.g. for testing or admin reset).
     */
    public static function clearVillageCooldown(int $vref): bool {
        self::ensureTable();
        $db = self::db();
        if (!$db || $vref <= 0) return false;

        $q = "UPDATE `" . TB_PREFIX . "village_ormas` SET `cooldown_until` = 0 WHERE `vref` = " . (int)$vref;
        return (bool)@mysqli_query($db, $q);
    }

    /**
     * Get all villages currently under cooldown immunity.
     */
    public static function getAllImmuneVillages(): array {
        self::ensureTable();
        $db = self::db();
        if (!$db) return [];

        $now = time();
        $q = "SELECT o.*, v.name AS vname, v.owner, u.username, w.x, w.y
              FROM `" . TB_PREFIX . "village_ormas` o
              JOIN `" . TB_PREFIX . "vdata` v ON o.vref = v.wref
              JOIN `" . TB_PREFIX . "users` u ON v.owner = u.id
              LEFT JOIN `" . TB_PREFIX . "wdata` w ON v.wref = w.id
              WHERE o.ormas_type = 0 AND o.cooldown_until > $now
              ORDER BY o.cooldown_until DESC";

        $res = @mysqli_query($db, $q);
        $list = [];
        if ($res) {
            while ($row = mysqli_fetch_assoc($res)) {
                $list[] = $row;
            }
        }
        return $list;
    }

    /**
     * Dispatch an Ormas to visit a village.
     */
    public static function dispatchOrmas(int $vref, int $ormasType, ?int $duration = null, ?int $severity = null): bool {
        global $database;
        self::ensureTable();
        $db = self::db();
        if (!$db || $vref <= 0) return false;

        $now = time();
        if ($duration === null || $duration <= 0) {
            // Random duration between 1 hour (3600s) and 3 days (259200s)
            $roll = mt_rand(1, 100);
            if ($roll <= 40) {
                $duration = 3600; // 1 jam
            } elseif ($roll <= 70) {
                $duration = 10800; // 3 jam
            } elseif ($roll <= 90) {
                $duration = 86400; // 24 jam (1 hari)
            } else {
                $duration = 259200; // 3 hari
            }
        }

        if ($severity === null || $severity < 1 || $severity > 3) {
            $pop = 0;
            if (isset($database)) {
                $vRes = $database->query_return("SELECT pop FROM " . TB_PREFIX . "vdata WHERE wref = " . (int)$vref . " LIMIT 1");
                if (!empty($vRes[0]['pop'])) {
                    $pop = (int)$vRes[0]['pop'];
                }
            }
            $sRoll = mt_rand(1, 100);
            if ($pop >= 600) {
                $severity = ($sRoll <= 25) ? 1 : (($sRoll <= 70) ? 2 : 3);
            } elseif ($pop >= 250) {
                $severity = ($sRoll <= 60) ? 1 : 2;
            } else {
                $severity = 1;
            }
        }

        $endTime = $now + $duration;
        $q = "INSERT INTO `" . TB_PREFIX . "village_ormas` (`vref`, `ormas_type`, `severity`, `start_time`, `end_time`, `cooldown_until`, `demands`, `created_at`)
              VALUES ($vref, $ormasType, $severity, $now, $endTime, 0, '', $now)
              ON DUPLICATE KEY UPDATE `ormas_type` = $ormasType, `severity` = $severity, `start_time` = $now, `end_time` = $endTime, `cooldown_until` = 0;";
        $ok = (bool)@mysqli_query($db, $q);

        if ($ok && isset($database)) {
            $vRow = $database->query_return("SELECT owner, name FROM " . TB_PREFIX . "vdata WHERE wref = " . (int)$vref . " LIMIT 1");
            if (!empty($vRow[0]['owner']) && (int)$vRow[0]['owner'] > 0) {
                $ownerUid = (int)$vRow[0]['owner'];
                $vName = (string)($vRow[0]['name'] ?? "Desa #$vref");
                $info = self::getOrmasInfo($ormasType, $vref);
                $durHrs = round($duration / 3600, 1);
                $effText = implode("\n- ", $info['effects'] ?? []);
                $reportBody = "Desa {$vName} kedatangan {$info['name']} ({$info['tier_label']}).\n"
                    . "Perkiraan durasi pendudukan: {$durHrs} jam.\n\n"
                    . "Dampak aktif di desa:\n- {$effText}\n\n"
                    . "Segera buka desa Anda untuk membayar uang damai (kebal 3 hari) atau kerahkan pasukan untuk razia (kebal 1 hari).";
                self::sendReport($ownerUid, $vref, "🚨 Ormas Datang di {$vName}: {$info['name']}", $reportBody);
            }
        }

        return $ok;
    }

    /**
     * Send an in-game report notice (type 28) to the village owner.
     */
    private static function sendReport(int $uid, int $vref, string $topic, string $body): void {
        global $database;
        if ($uid <= 0 || !isset($database) || !method_exists($database, 'addNotice')) {
            return;
        }
        $payload = http_build_query(['message' => $body]);
        @$database->addNotice($uid, $vref, 0, 28, $topic, $payload, time());
    }

    /**
     * Dismiss / expel an Ormas from a village and grant 3-day immunity cooldown.
     * @param int $vref Village ID
     * @param int|null $cooldown Cooldown duration in seconds (defaults to 3 days = 259200s)
     */
    public static function dismissOrmas(int $vref, ?int $cooldown = null): bool {
        self::ensureTable();
        $db = self::db();
        if (!$db || $vref <= 0) return false;

        $now = time();
        if ($cooldown === null) {
            $cooldown = defined('ORMAS_COOLDOWN_DURATION') ? (int)ORMAS_COOLDOWN_DURATION : 259200; // 3 hari default (259.200s)
        }
        $cooldownUntil = $now + max(0, $cooldown);

        $q = "UPDATE `" . TB_PREFIX . "village_ormas`
              SET `ormas_type` = 0, `end_time` = 0, `cooldown_until` = $cooldownUntil
              WHERE `vref` = " . (int)$vref;
        return (bool)@mysqli_query($db, $q);
    }

    /**
     * Helper to count total standing combat troops in a village.
     */
    private static function getStandingTroopsCount(int $vref): int {
        global $database;
        if ($vref <= 0 || !isset($database)) return 0;

        $unitCols = [];
        for ($i = 1; $i <= 100; $i++) {
            $unitCols[] = "u" . $i;
        }
        $colsSum = implode(' + ', $unitCols);
        $res = $database->query_return("SELECT ($colsSum) AS total_troops FROM " . TB_PREFIX . "units WHERE vref = " . (int)$vref);
        return (!empty($res) && isset($res[0]['total_troops'])) ? (int)$res[0]['total_troops'] : 0;
    }

    /**
     * Get rich metadata, lore, debuffs, and dismissal requirements.
     * If $vref is provided, dynamically scales bribe & minimum troops with village population, standing army, and Ormas severity.
     */
    public static function getOrmasInfo(?int $type = null, ?int $vref = null): array {
        global $database;
        $pop = 0;
        $standingTroops = 0;
        $severity = 1;

        if ($vref !== null && $vref > 0 && isset($database)) {
            $vRes = $database->query_return("SELECT pop FROM " . TB_PREFIX . "vdata WHERE wref = " . (int)$vref . " LIMIT 1");
            if (!empty($vRes[0]['pop'])) {
                $pop = (int)$vRes[0]['pop'];
            }
            $standingTroops = self::getStandingTroopsCount($vref);
            $activeOrmas = self::getVillageOrmas($vref);
            if ($activeOrmas && isset($activeOrmas['severity'])) {
                $severity = max(1, min(3, (int)$activeOrmas['severity']));
            }
        }

        // Dynamic troop requirement scaling: pop + 12% of standing garrison (capped at +1500), multiplied by severity
        $popTroopBonus = (int)floor($pop * 0.35);
        $armyTroopBonus = min(1500, (int)floor($standingTroops * 0.12));
        $sevTroopMult = ($severity === 3) ? 2.4 : (($severity === 2) ? 1.6 : 1.0);

        // Dynamic bribe scaling: 1 + (pop / 120), multiplied by severity
        $sevBribeMult = ($severity === 3) ? 2.75 : (($severity === 2) ? 1.75 : 1.0);
        $bribeScale = ($vref !== null && $pop > 0) ? ((1.0 + ($pop / 120.0)) * $sevBribeMult) : 1.0;

        $basePP = 15;
        $baseBanser = 20;
        $baseHerkules = 25;
        $baseSetempat = 10;

        $reqPP = (int)round(($basePP + $popTroopBonus + $armyTroopBonus) * $sevTroopMult);
        $reqBanser = (int)round(($baseBanser + $popTroopBonus + $armyTroopBonus) * $sevTroopMult);
        $reqHerkules = (int)round(($baseHerkules + $popTroopBonus + $armyTroopBonus) * $sevTroopMult);
        $reqSetempat = (int)round(($baseSetempat + $popTroopBonus + $armyTroopBonus) * $sevTroopMult);

        $tierLabels = [
            1 => 'Tier 1: Preman Lokal',
            2 => 'Tier 2: Ormas Cabang',
            3 => 'Tier 3: Bos Kartel'
        ];
        $tierLabel = $tierLabels[$severity] ?? $tierLabels[1];
        $popSuffix = ($pop > 0) ? " [Pop {$pop} | {$tierLabel}]" : "";

        $prodPenaltyExtra = ($severity - 1) * 10; // +0%, +10%, +20%
        $banserCropPerHr = ($vref !== null && $pop > 0) ? max(40, (int)round($pop * 0.40 * $severity)) : (40 * $severity);

        $info = [
            self::TYPE_PP => [
                'id' => self::TYPE_PP,
                'severity' => $severity,
                'tier_label' => $tierLabel,
                'name' => 'Pemuda Pancasila',
                'alias' => 'Pungli Loreng Jeruk',
                'icon' => '🍊',
                'badge_color' => '#d4380d',
                'bg_gradient' => 'linear-gradient(135deg, #fff2e8 0%, #ffbb96 100%)',
                'border_color' => '#fa541c',
                'desc' => 'Mendatangi desa membawa map proposal pembangunan posko darurat serta memungut jatah parkir liar di gerbang desa.',
                'effects' => [
                    '🪵 Produksi Kayu -' . (25 + $prodPenaltyExtra) . '%',
                    '🧱 Produksi Tanah Liat -' . (25 + $prodPenaltyExtra) . '%',
                    '🌾 Pungli Gandum -' . (15 + $prodPenaltyExtra) . '%',
                    '🔨 Pembangunan Gedung Melambat +' . (20 + ($severity - 1) * 15) . '%'
                ],
                'bribe' => [
                    'wood' => (int)round(300 * $bribeScale),
                    'clay' => (int)round(300 * $bribeScale),
                    'iron' => 0,
                    'crop' => (int)round(200 * $bribeScale),
                    'label' => 'Uang Proposal Posko'
                ],
                'min_troops_fight' => $reqPP,
                'fight_label' => "Gerebek & Bubarkan Posko (Min. " . number_format($reqPP) . " Prajurit)" . $popSuffix
            ],
            self::TYPE_BANSER => [
                'id' => self::TYPE_BANSER,
                'severity' => $severity,
                'tier_label' => $tierLabel,
                'name' => 'Banser Pencari Rawon di Kondangan',
                'alias' => 'Pemburu Prasmanan Kondangan',
                'icon' => '🍲',
                'badge_color' => '#389e0d',
                'bg_gradient' => 'linear-gradient(135deg, #f6ffed 0%, #b7eb8f 100%)',
                'border_color' => '#52c41a',
                'desc' => 'Nongkrong beramai-ramai di balai desa, menghabiskan seluruh persediaan rawon prasmanan dan nasi kebuli milik warga.',
                'effects' => [
                    '🌾 Konsumsi Gandum Extra +' . number_format($banserCropPerHr) . ' / jam (Makan Rawon)',
                    '🏛️ Poin Budaya (CP) -' . (30 + ($severity - 1) * 10) . '% (Suasana Gaduh)',
                    '🍷 Biaya Pesta Balai Desa +' . (50 + ($severity - 1) * 25) . '%'
                ],
                'bribe' => [
                    'wood' => 0,
                    'clay' => 0,
                    'iron' => 0,
                    'crop' => (int)round(800 * $bribeScale),
                    'label' => 'Bungkuskan ' . (10 * $severity) . ' Panci Rawon'
                ],
                'min_troops_fight' => $reqBanser,
                'fight_label' => "Bubarkan Kongkow Prasmanan (Min. " . number_format($reqBanser) . " Prajurit)" . $popSuffix
            ],
            self::TYPE_HERKULES => [
                'id' => self::TYPE_HERKULES,
                'severity' => $severity,
                'tier_label' => $tierLabel,
                'name' => 'Komplotan Herkules',
                'alias' => 'Penguasa Lapak & Pasar',
                'icon' => '💪',
                'badge_color' => '#722ed1',
                'bg_gradient' => 'linear-gradient(135deg, #f9f0ff 0%, #d3adf7 100%)',
                'border_color' => '#9254de',
                'desc' => 'Preman kekar menduduki pasar desa dan memungut retribusi liar dari setiap pedagang dan karavan yang lewat.',
                'effects' => [
                    '🐎 Kecepatan Pedagang -' . (35 + ($severity - 1) * 10) . '% (Jalur Dipalak)',
                    '⛓️ Produksi Tambang Besi -' . (25 + $prodPenaltyExtra) . '%',
                    '🪵 Produksi Kayu -' . (25 + $prodPenaltyExtra) . '%',
                    '🎒 Kapasitas Jarahan Raid -' . (15 + ($severity - 1) * 10) . '%'
                ],
                'bribe' => [
                    'wood' => (int)round(400 * $bribeScale),
                    'clay' => 0,
                    'iron' => (int)round(400 * $bribeScale),
                    'crop' => (int)round(300 * $bribeScale),
                    'label' => 'Uang Setoran Lapak Pasar'
                ],
                'min_troops_fight' => $reqHerkules,
                'fight_label' => "Adu Mekanik Bersenjata (Min. " . number_format($reqHerkules) . " Prajurit)" . $popSuffix
            ],
            self::TYPE_SETEMPAT => [
                'id' => self::TYPE_SETEMPAT,
                'severity' => $severity,
                'tier_label' => $tierLabel,
                'name' => 'Ormas Setempat',
                'alias' => 'Jatah Keamanan Kamling',
                'icon' => '☕',
                'badge_color' => '#874d00',
                'bg_gradient' => 'linear-gradient(135deg, #fffbe6 0%, #ffe58f 100%)',
                'border_color' => '#faad14',
                'desc' => 'Mondar-mandir berseragam kumal meminta jatah bulanan uang rokok dan kopi harian kepada warga desa.',
                'effects' => [
                    '📉 Seluruh Produksi Sumber Daya -' . (15 + $prodPenaltyExtra) . '%',
                    '⚔️ Nilai Serangan Pasukan -' . (10 + ($severity - 1) * 5) . '% (Moral Turun)'
                ],
                'bribe' => [
                    'wood' => (int)round(150 * $bribeScale),
                    'clay' => (int)round(150 * $bribeScale),
                    'iron' => (int)round(150 * $bribeScale),
                    'crop' => (int)round(150 * $bribeScale),
                    'label' => 'Uang Kopi & Rokok Kampung'
                ],
                'min_troops_fight' => $reqSetempat,
                'fight_label' => "Usir Preman Kampung (Min. " . number_format($reqSetempat) . " Prajurit)" . $popSuffix
            ],
        ];

        if ($type !== null) {
            return $info[$type] ?? $info[self::TYPE_SETEMPAT];
        }

        return $info;
    }

    /**
     * Multiplier for resource production in Village::calculateProduction.
     */
    public static function getProductionMultiplier(int $vref, string $resType): float {
        $ormas = self::getVillageOrmas($vref);
        if (!$ormas) return 1.0;

        $type = (int)($ormas['ormas_type'] ?? 0);
        $severity = max(1, min(3, (int)($ormas['severity'] ?? 1)));
        $extraPenalty = ($severity - 1) * 0.10;

        switch ($type) {
            case self::TYPE_PP:
                if ($resType === 'wood' || $resType === 'clay') return max(0.35, 0.75 - $extraPenalty);
                if ($resType === 'crop') return max(0.45, 0.85 - $extraPenalty);
                return 1.0;

            case self::TYPE_BANSER:
                return 1.0;

            case self::TYPE_HERKULES:
                if ($resType === 'iron' || $resType === 'wood') return max(0.35, 0.75 - $extraPenalty);
                return 1.0;

            case self::TYPE_SETEMPAT:
                return max(0.45, 0.85 - $extraPenalty); // All resources -15% / -25% / -35%

            default:
                return 1.0;
        }
    }

    /**
     * Extra crop consumed per hour (e.g. Banser makan rawon).
     * Scales with village population & severity when village exists in vdata.
     */
    public static function getExtraCropUpkeep(int $vref): int {
        global $database;
        $ormas = self::getVillageOrmas($vref);
        if (!$ormas) return 0;

        $type = (int)($ormas['ormas_type'] ?? 0);
        if ($type === self::TYPE_BANSER) {
            $severity = max(1, min(3, (int)($ormas['severity'] ?? 1)));
            $pop = 0;
            if (isset($database)) {
                $vRes = $database->query_return("SELECT pop FROM " . TB_PREFIX . "vdata WHERE wref = " . (int)$vref . " LIMIT 1");
                if (!empty($vRes[0]['pop'])) {
                    $pop = (int)$vRes[0]['pop'];
                }
            }
            if ($pop > 0) {
                return max(40, (int)round($pop * 0.40 * $severity));
            }
            return 40 * $severity;
        }
        return 0;
    }

    /**
     * Multiplier for merchant travel speed.
     */
    public static function getMerchantSpeedMultiplier(int $vref): float {
        $ormas = self::getVillageOrmas($vref);
        if (!$ormas) return 1.0;

        $type = (int)($ormas['ormas_type'] ?? 0);
        if ($type === self::TYPE_HERKULES) {
            $severity = max(1, min(3, (int)($ormas['severity'] ?? 1)));
            return max(0.35, 0.65 - (($severity - 1) * 0.10));
        }
        return 1.0;
    }

    /**
     * Multiplier for building construction time.
     */
    public static function getBuildTimeMultiplier(int $vref): float {
        $ormas = self::getVillageOrmas($vref);
        if (!$ormas) return 1.0;

        $type = (int)($ormas['ormas_type'] ?? 0);
        if ($type === self::TYPE_PP) {
            $severity = max(1, min(3, (int)($ormas['severity'] ?? 1)));
            return 1.20 + (($severity - 1) * 0.15);
        }
        return 1.0;
    }

    /**
     * Multiplier for raid loot carry capacity.
     */
    public static function getCarryCapacityMultiplier(int $vref): float {
        $ormas = self::getVillageOrmas($vref);
        if (!$ormas) return 1.0;

        $type = (int)($ormas['ormas_type'] ?? 0);
        if ($type === self::TYPE_HERKULES) {
            $severity = max(1, min(3, (int)($ormas['severity'] ?? 1)));
            return max(0.50, 0.85 - (($severity - 1) * 0.10));
        }
        return 1.0;
    }

    /**
     * Multiplier for troop attack bonus.
     */
    public static function getAttackBonusMultiplier(int $vref): float {
        $ormas = self::getVillageOrmas($vref);
        if (!$ormas) return 1.0;

        $type = (int)($ormas['ormas_type'] ?? 0);
        if ($type === self::TYPE_SETEMPAT) {
            $severity = max(1, min(3, (int)($ormas['severity'] ?? 1)));
            return max(0.70, 0.90 - (($severity - 1) * 0.05));
        }
        return 1.0;
    }

    /**
     * Multiplier for daily Culture Points production.
     */
    public static function getCulturePointMultiplier(int $vref): float {
        $ormas = self::getVillageOrmas($vref);
        if (!$ormas) return 1.0;

        $type = (int)($ormas['ormas_type'] ?? 0);
        if ($type === self::TYPE_BANSER) {
            $severity = max(1, min(3, (int)($ormas['severity'] ?? 1)));
            return max(0.40, 0.70 - (($severity - 1) * 0.10));
        }
        return 1.0;
    }

    /**
     * Multiplier for village celebration costs.
     */
    public static function getCelebrationCostMultiplier(int $vref): float {
        $ormas = self::getVillageOrmas($vref);
        if (!$ormas) return 1.0;

        $type = (int)($ormas['ormas_type'] ?? 0);
        if ($type === self::TYPE_BANSER) {
            $severity = max(1, min(3, (int)($ormas['severity'] ?? 1)));
            return 1.50 + (($severity - 1) * 0.25);
        }
        return 1.0;
    }

    /**
     * Player pays bribe demands to dismiss the Ormas.
     */
    public static function bribeOrmas(int $vref, int $uid): array {
        global $database;
        $ormas = self::getVillageOrmas($vref);
        if (!$ormas) {
            return ['success' => false, 'message' => 'Tidak ada Ormas di desa ini.'];
        }

        $type = (int)$ormas['ormas_type'];
        $info = self::getOrmasInfo($type, $vref);
        $bribe = $info['bribe'];

        // Check resources in village
        $res = $database->query_return("SELECT wood, clay, iron, crop FROM " . TB_PREFIX . "vdata WHERE wref = $vref");
        if (empty($res) || !isset($res[0])) {
            return ['success' => false, 'message' => 'Desa tidak ditemukan.'];
        }
        $vRes = $res[0];

        if ($vRes['wood'] < $bribe['wood'] || $vRes['clay'] < $bribe['clay'] ||
            $vRes['iron'] < $bribe['iron'] || $vRes['crop'] < $bribe['crop']) {
            return ['success' => false, 'message' => 'Sumber daya desa tidak cukup untuk memenuhi tuntutan ' . $info['name'] . '!'];
        }

        // Deduct resources (mode 0 = subtract)
        $database->modifyResource($vref, $bribe['wood'], $bribe['clay'], $bribe['iron'], $bribe['crop'], 0);
        self::dismissOrmas($vref); // 3-day full immunity

        $paidParts = [];
        if ($bribe['wood'] > 0) $paidParts[] = number_format($bribe['wood']) . ' Kayu';
        if ($bribe['clay'] > 0) $paidParts[] = number_format($bribe['clay']) . ' Liat';
        if ($bribe['iron'] > 0) $paidParts[] = number_format($bribe['iron']) . ' Besi';
        if ($bribe['crop'] > 0) $paidParts[] = number_format($bribe['crop']) . ' Gandum';
        $paidStr = implode(', ', $paidParts);

        $vNameRow = $database->query_return("SELECT name FROM " . TB_PREFIX . "vdata WHERE wref = $vref LIMIT 1");
        $vName = !empty($vNameRow[0]['name']) ? (string)$vNameRow[0]['name'] : "Desa #$vref";
        self::sendReport(
            $uid,
            $vref,
            "💰 Uang Damai Ormas Dibayarkan ({$vName})",
            "Anda membayar tuntutan {$info['name']} ({$info['tier_label']}) di {$vName}.\n"
            . "Rincian biaya: {$paidStr}.\n"
            . "Ormas membubarkan diri dan desa Anda kebal penuh selama 3 hari ke depan."
        );

        return [
            'success' => true,
            'message' => 'Uang damai (' . $paidStr . ') berhasil diserahkan kepada ' . $info['name'] . '. Mereka membubarkan diri dan desa Anda kebal penuh selama 3 hari ke depan.'
        ];
    }

    /**
     * Deduct casualties from standing troops in village units table and return total + unit breakdown.
     * @return array{total:int, text:string}
     */
    private static function deductCasualtiesWithBreakdown(int $vref, int $count): array {
        global $database;
        if ($count <= 0) return ['total' => 0, 'text' => ''];

        $res = $database->query_return("SELECT * FROM " . TB_PREFIX . "units WHERE vref = $vref LIMIT 1");
        if (empty($res[0])) return ['total' => 0, 'text' => ''];

        $uRow = $res[0];
        $deductedTotal = 0;
        $modUnits = [];
        $modAmounts = [];
        $modModes = [];
        $breakdownParts = [];

        // Deduct from regular combat units u1..u100
        for ($i = 1; $i <= 100; $i++) {
            $col = "u" . $i;
            if (isset($uRow[$col]) && (int)$uRow[$col] > 0) {
                $avail = (int)$uRow[$col];
                $take = min($avail, $count - $deductedTotal);
                if ($take > 0) {
                    $modUnits[] = (string)$i;
                    $modAmounts[] = $take;
                    $modModes[] = 0; // subtract
                    $deductedTotal += $take;
                    $uName = defined('U' . $i) ? constant('U' . $i) : ('Unit #' . $i);
                    $breakdownParts[] = number_format($take) . ' ' . $uName;
                    if ($deductedTotal >= $count) {
                        break;
                    }
                }
            }
        }

        if (!empty($modUnits)) {
            $database->modifyUnit($vref, $modUnits, $modAmounts, $modModes);
        }
        return [
            'total' => $deductedTotal,
            'text' => implode(', ', $breakdownParts)
        ];
    }

    /**
     * Player mobilizes standing village troops to fight and expel the Ormas.
     * Incorporates dynamic population + army scaling, tier severity, brawl casualty risk,
     * escalation on failure, and shorter immunity (1 day) compared to bribing (3 days).
     */
    public static function fightOrmas(int $vref, int $uid): array {
        global $database;
        $ormas = self::getVillageOrmas($vref);
        if (!$ormas) {
            return ['success' => false, 'message' => 'Tidak ada Ormas di desa ini.'];
        }

        $type = (int)$ormas['ormas_type'];
        $severity = max(1, min(3, (int)($ormas['severity'] ?? 1)));
        $info = self::getOrmasInfo($type, $vref);
        $minTroops = (int)$info['min_troops_fight'];

        // Get village name, population, and current resources
        $vRes = $database->query_return("SELECT name, pop, wood, clay, iron, crop FROM " . TB_PREFIX . "vdata WHERE wref = $vref LIMIT 1");
        $vdata = !empty($vRes[0]) ? $vRes[0] : ['name' => "Desa #$vref", 'pop' => 0, 'wood' => 0, 'clay' => 0, 'iron' => 0, 'crop' => 0];
        $vName = (string)($vdata['name'] ?? "Desa #$vref");

        $totalTroops = self::getStandingTroopsCount($vref);

        if ($totalTroops < $minTroops) {
            return [
                'success' => false,
                'message' => 'Pasukan Anda terlalu sedikit! Rombongan massa ' . $info['name'] . ' (' . $info['tier_label'] . ') beranggotakan sekitar ' . number_format($minTroops) . ' orang. Anda hanya memiliki ' . number_format($totalTroops) . ' prajurit siaga, butuh minimal ' . number_format($minTroops) . ' prajurit bersenjata untuk menggerebek posko mereka.'
            ];
        }

        // Force ratio & shorter cooldown after raid (1 day = 86400s) because thugs hold a grudge
        $ratio = $minTroops > 0 ? ((float)$totalTroops / (float)$minTroops) : 2.5;
        $fightCooldown = defined('ORMAS_FIGHT_COOLDOWN_DURATION') ? (int)ORMAS_FIGHT_COOLDOWN_DURATION : 86400;

        // KASUS 1: OVERWHELMING FORCE (Ratio >= 2.2)
        if ($ratio >= 2.2) {
            $loss = ['total' => 0, 'text' => ''];
            if ($severity >= 2) {
                // Tier 2/3 cartels still resist slightly before fleeing (1% casualties, 1..8 troops)
                $casualties = max(1, min((int)round($totalTroops * 0.01), 8));
                $loss = self::deductCasualtiesWithBreakdown($vref, $casualties);
            }
            self::dismissOrmas($vref, $fightCooldown);
            $casualtyNote = ($loss['total'] > 0)
                ? " Korban gugur: {$loss['total']} prajurit ({$loss['text']})."
                : " Tidak ada korban prajurit (0 gugur)!";
            $msg = '⚔️ KEMENANGAN TELAK! Pasukan siaga Anda (' . number_format($totalTroops) . ' prajurit) menggerebek ' . $info['name'] . ' (' . $info['tier_label'] . ')!' . $casualtyNote . ' Desa aman selama 1 hari ke depan.';

            self::sendReport(
                $uid,
                $vref,
                "⚔️ Razia Ormas Berhasil di {$vName}",
                "Pasukan Anda (" . number_format($totalTroops) . " prajurit) berhasil membubarkan {$info['name']} ({$info['tier_label']}) di {$vName}.\n"
                . "Korban pasukan: " . ($loss['total'] > 0 ? "{$loss['total']} prajurit ({$loss['text']})" : "0 prajurit") . ".\n"
                . "Desa kini kebal dari ormas selama 1 hari ke depan."
            );

            return ['success' => true, 'message' => $msg];
        }

        // KASUS 2: PASUKAN UNGGUL (1.6 <= Ratio < 2.2) -> Menang dengan korban ringan (2%..3%, max 15)
        if ($ratio >= 1.6) {
            $casualties = max(1, min((int)round($totalTroops * (0.015 + ($severity * 0.005))), 15));
            $loss = self::deductCasualtiesWithBreakdown($vref, $casualties);
            self::dismissOrmas($vref, $fightCooldown);

            $lossDetail = ($loss['text'] !== '') ? " ({$loss['text']})" : "";
            $msg = '⚔️ RAZIA BERHASIL! Pasukan Anda (' . number_format($totalTroops) . ' prajurit) memukul mundur ' . $info['name'] . ' (' . $info['tier_label'] . '). Korban gugur: ' . $loss['total'] . ' prajurit' . $lossDetail . '. Desa aman selama 1 hari ke depan.';

            self::sendReport(
                $uid,
                $vref,
                "⚔️ Razia Ormas Berhasil di {$vName} (-{$loss['total']} Prajurit)",
                "Pasukan Anda (" . number_format($totalTroops) . " prajurit) berhasil memukul mundur {$info['name']} ({$info['tier_label']}) di {$vName}.\n"
                . "Korban pasukan gugur: {$loss['total']} prajurit{$lossDetail}.\n"
                . "Desa kini aman selama 1 hari ke depan."
            );

            return ['success' => true, 'message' => $msg];
        }

        // KASUS 3: PASUKAN PAS-PASAN (1.0 <= Ratio < 1.6) -> PECAH TAWURAN SENGIT!
        // 65% Peluang Menang (korban 5%..8%, max 30), 35% Gagal & Ormas Mengamuk + Escalate Severity
        $roll = mt_rand(1, 100);

        if ($roll <= 65) {
            $casualties = max(2, min((int)round($totalTroops * (0.05 + ($severity * 0.01))), 30));
            $loss = self::deductCasualtiesWithBreakdown($vref, $casualties);
            self::dismissOrmas($vref, $fightCooldown);

            $lossDetail = ($loss['text'] !== '') ? " ({$loss['text']})" : "";
            $msg = '💥 TAWURAN PECAH & MENANG! Pasukan Anda (' . number_format($totalTroops) . ' prajurit) berhasil mengusir ' . $info['name'] . ' (' . $info['tier_label'] . '). Korban gugur: ' . $loss['total'] . ' prajurit' . $lossDetail . '. Desa aman selama 1 hari ke depan.';

            self::sendReport(
                $uid,
                $vref,
                "💥 Tawuran Razia Ormas Menang di {$vName} (-{$loss['total']} Prajurit)",
                "Terjadi bentrokan sengit saat menggerebek {$info['name']} ({$info['tier_label']}) di {$vName}.\n"
                . "Pasukan dikerahkan: " . number_format($totalTroops) . " prajurit.\n"
                . "Korban pasukan gugur: {$loss['total']} prajurit{$lossDetail}.\n"
                . "Ormas berhasil dibubarkan dan desa aman selama 1 hari ke depan."
            );

            return ['success' => true, 'message' => $msg];
        } else {
            // GAGAL & ORMAS MENGAMUK (RETALIATION + ESCALATION)
            $casualties = max(3, min((int)round($totalTroops * 0.10), 50));
            $loss = self::deductCasualtiesWithBreakdown($vref, $casualties);

            // Penjarahan sumber daya (denda perlawanan: 15% dari stok saat ini)
            $stolenWood = max(50, (int)round((float)$vdata['wood'] * 0.15));
            $stolenClay = max(50, (int)round((float)$vdata['clay'] * 0.15));
            $stolenIron = max(50, (int)round((float)$vdata['iron'] * 0.15));
            $stolenCrop = max(50, (int)round((float)$vdata['crop'] * 0.15));

            $database->modifyResource($vref, $stolenWood, $stolenClay, $stolenIron, $stolenCrop, 0);
            $totalStolen = $stolenWood + $stolenClay + $stolenIron + $stolenCrop;
            $lootStr = number_format($stolenWood) . " Kayu, " . number_format($stolenClay) . " Liat, " . number_format($stolenIron) . " Besi, " . number_format($stolenCrop) . " Gandum";

            // Perpanjang durasi +2 jam (7200s) & eskalasi severity +1 (maks 3)
            $newSeverity = min(3, $severity + 1);
            $escalateNote = ($newSeverity > $severity) ? " Ancaman meningkat ke Tier {$newSeverity}!" : "";
            $database->query("UPDATE " . TB_PREFIX . "village_ormas SET end_time = end_time + 7200, severity = $newSeverity WHERE vref = $vref");

            $lossDetail = ($loss['text'] !== '') ? " ({$loss['text']})" : "";
            $msg = '🚨 RAZIA GAGAL & ORMAS MENGAMUK! Pasukan (' . number_format($totalTroops) . ' prajurit) dipukul balik oleh ' . $info['name'] . '! Korban gugur: ' . $loss['total'] . ' prajurit' . $lossDetail . '. Resource dijarah: ' . $lootStr . ' (Total ' . number_format($totalStolen) . '). Pendudukan diperpanjang 2 jam.' . $escalateNote;

            self::sendReport(
                $uid,
                $vref,
                "🚨 Razia Ormas GAGAL di {$vName} (-{$loss['total']} Prajurit)",
                "Razia terhadap {$info['name']} di {$vName} gagal karena kekuatan pasukan pas-pasan (" . number_format($totalTroops) . " vs min. " . number_format($minTroops) . ").\n"
                . "Korban pasukan gugur: {$loss['total']} prajurit{$lossDetail}.\n"
                . "Sumber daya dijarah paksa: {$lootStr} (Total " . number_format($totalStolen) . ").\n"
                . "Durasi pendudukan diperpanjang +2 jam." . ($escalateNote !== '' ? "\n{$escalateNote}" : "")
            );

            return ['success' => false, 'message' => $msg];
        }
    }

    /**
     * Automated periodic spawning hook for Automation engine.
     * @param bool $force If true, bypasses chance, interval, and system config (for admin manual trigger)
     * @return int Number of villages newly afflicted
     */
    public static function processSpawns(bool $force = false): int {
        if (!$force && defined('ORMAS_SYSTEM_ENABLED') && !ORMAS_SYSTEM_ENABLED) {
            return 0;
        }

        self::ensureTable();
        $db = self::db();
        if (!$db) return 0;

        $interval = defined('ORMAS_PROCESS_INTERVAL') ? (int)ORMAS_PROCESS_INTERVAL : 1800; // 30 menit
        $lockFile = __DIR__ . '/Prevention/ormas_spawn.txt';

        if (!$force && file_exists($lockFile)) {
            $lastRun = filemtime($lockFile);
            if ((time() - $lastRun) < $interval) {
                return 0;
            }
        }

        if (!$force) {
            @touch($lockFile);
            // Roll spawn chance (default 25% chance per automation tick)
            $chance = defined('ORMAS_SPAWN_CHANCE') ? (int)ORMAS_SPAWN_CHANCE : 25;
            if (mt_rand(1, 100) > $chance) {
                return 0;
            }
        }

        $minPop = defined('ORMAS_MIN_POP') ? (int)ORMAS_MIN_POP : 40;
        $now = time();

        // Pick up to 2 candidate player villages (non-admin, not protected, pop >= minPop, no active ormas, not in 3-day cooldown)
        $limit = $force ? 1 : mt_rand(1, 2);
        $q = "SELECT v.wref FROM " . TB_PREFIX . "vdata v
              JOIN " . TB_PREFIX . "users u ON v.owner = u.id
              LEFT JOIN " . TB_PREFIX . "village_ormas o ON v.wref = o.vref
              WHERE u.access < 8
                AND u.protect < $now
                AND v.pop >= $minPop
                AND (o.vref IS NULL OR (o.ormas_type = 0 AND o.cooldown_until < $now))
              ORDER BY RAND() LIMIT $limit";

        $res = @mysqli_query($db, $q);
        $dispatched = 0;
        if ($res) {
            while ($row = mysqli_fetch_assoc($res)) {
                $targetWid = (int)$row['wref'];
                $randomType = mt_rand(1, 4);
                if (self::dispatchOrmas($targetWid, $randomType)) {
                    $dispatched++;
                }
            }
        }
        return $dispatched;
    }

    /**
     * Get all currently active ormas afflictions across the server.
     * Returns village details, player details, coords, and expiration info.
     */
    public static function getAllActiveOrmas(): array {
        self::ensureTable();
        $db = self::db();
        if (!$db) return [];

        $now = time();
        $q = "SELECT o.*, v.name AS vname, v.owner, u.username, w.x, w.y
              FROM `" . TB_PREFIX . "village_ormas` o
              JOIN `" . TB_PREFIX . "vdata` v ON o.vref = v.wref
              JOIN `" . TB_PREFIX . "users` u ON v.owner = u.id
              LEFT JOIN `" . TB_PREFIX . "wdata` w ON v.wref = w.id
              WHERE o.ormas_type > 0 AND o.end_time > $now
              ORDER BY o.end_time ASC";

        $res = @mysqli_query($db, $q);
        $list = [];
        if ($res) {
            while ($row = mysqli_fetch_assoc($res)) {
                $list[] = $row;
            }
        }
        return $list;
    }

    /**
     * Dismiss all active Ormas from all villages on the server.
     * @param int|null $cooldown Cooldown immunity duration granted (defaults to 3 days = 259200s)
     * @return int Number of villages cleared
     */
    public static function dismissAll(?int $cooldown = null): int {
        self::ensureTable();
        $db = self::db();
        if (!$db) return 0;

        $now = time();
        if ($cooldown === null) {
            $cooldown = defined('ORMAS_COOLDOWN_DURATION') ? (int)ORMAS_COOLDOWN_DURATION : 259200;
        }
        $cooldownUntil = $now + max(0, $cooldown);

        $q = "UPDATE `" . TB_PREFIX . "village_ormas`
              SET `ormas_type` = 0, `end_time` = 0, `cooldown_until` = $cooldownUntil
              WHERE `ormas_type` > 0";
        @mysqli_query($db, $q);
        return mysqli_affected_rows($db);
    }
}
