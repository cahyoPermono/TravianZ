<?php

#################################################################################
##              -= YOU MAY NOT REMOVE OR CHANGE THIS NOTICE =-                 ##
## --------------------------------------------------------------------------- ##
##  Filename       : Plague.php                                                ##
##  Type           : Epidemic & Village Health Engine for TravianZ             ##
##  Purpose        : Dynamic disease, contamination, quarantine, and herbal     ##
##                   medicine system with tactical crisis & cure mechanics     ##
## --------------------------------------------------------------------------- ##
##  Project        : TravianZ                                                  ##
##  License        : TravianZ Project                                          ##
##  Copyright      : TravianZ (c) 2010-2026. All rights reserved.              ##
#################################################################################

class Plague {

    const PLAGUE_NONE       = 0;
    const PLAGUE_CHOLERA    = 1; // Wabah Kolera (Krisis Pangan & Kelaparan)
    const PLAGUE_MALARIA    = 2; // Demam Rawa & Gigitan Nyamuk (Tropis Rawa)
    const PLAGUE_PESTILENCE = 3; // Pestilensi Medan Tempur (Sisa Perang Berdarah)

    const TICK_INTERVAL                 = 1800;  // 30 menit antar evaluasi wabah/penularan
    const SPREAD_COOLDOWN               = 7200;  // 2 jam jeda antar penularan dari desa yang sama
    const IMMUNITY_HERBAL               = 21600; // 6 jam kebal setelah sembuh alami / jamu
    const IMMUNITY_ANTIDOTE             = 43200; // 12 jam kebal setelah obat penawar pasar gelap
    const MAX_ACTIVE_PLAGUES_PER_PLAYER = 2;     // Maksimal 2 desa terinfeksi bersamaan per pemain (otomatis)

    /**
     * Database connection resolution.
     */
    private static function db() {
        if (isset($GLOBALS['database']) && isset($GLOBALS['database']->dblink) && $GLOBALS['database']->dblink instanceof \mysqli) {
            return $GLOBALS['database']->dblink;
        }
        if (isset($GLOBALS['link']) && $GLOBALS['link'] instanceof \mysqli) {
            return $GLOBALS['link'];
        }
        if (isset($GLOBALS['database']) && isset($GLOBALS['database']->connection) && $GLOBALS['database']->connection instanceof \mysqli) {
            return $GLOBALS['database']->connection;
        }
        static $fallbackDb = null;
        if ($fallbackDb === null && defined('SQL_SERVER') && defined('SQL_USER') && defined('SQL_PASS') && defined('SQL_DB')) {
            $port = defined('SQL_PORT') ? (int)SQL_PORT : 3306;
            try {
                $conn = @mysqli_connect(SQL_SERVER, SQL_USER, SQL_PASS, SQL_DB, $port);
                if ($conn instanceof \mysqli) {
                    $fallbackDb = $conn;
                }
            } catch (\Throwable $e) {
                // Silently ignore fallback connection error
            }
        }
        return $fallbackDb;
    }

    /**
     * Create plague table if not existing.
     */
    public static function ensureTable(): void {
        $db = self::db();
        if (!$db) return;

        $q = "CREATE TABLE IF NOT EXISTS `" . TB_PREFIX . "village_plague` (
            `vref` int(11) NOT NULL,
            `plague_type` tinyint(2) NOT NULL DEFAULT 0,
            `severity` tinyint(2) NOT NULL DEFAULT 1,
            `infected_at` int(11) NOT NULL DEFAULT 0,
            `cure_time` int(11) NOT NULL DEFAULT 0,
            `quarantine` tinyint(1) NOT NULL DEFAULT 0,
            `last_medicine_at` int(11) NOT NULL DEFAULT 0,
            `last_escalated_at` int(11) NOT NULL DEFAULT 0,
            `last_spread_at` int(11) NOT NULL DEFAULT 0,
            `immune_until` int(11) NOT NULL DEFAULT 0,
            PRIMARY KEY (`vref`),
            KEY `cure_time` (`cure_time`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
        @mysqli_query($db, $q);

        // Self-healing migrations for existing installations
        $chkMed = @mysqli_query($db, "SHOW COLUMNS FROM `" . TB_PREFIX . "village_plague` LIKE 'last_medicine_at'");
        if ($chkMed && mysqli_num_rows($chkMed) == 0) {
            @mysqli_query($db, "ALTER TABLE `" . TB_PREFIX . "village_plague` ADD COLUMN `last_medicine_at` int(11) NOT NULL DEFAULT 0 AFTER `quarantine`;");
        }
        $chkEsc = @mysqli_query($db, "SHOW COLUMNS FROM `" . TB_PREFIX . "village_plague` LIKE 'last_escalated_at'");
        if ($chkEsc && mysqli_num_rows($chkEsc) == 0) {
            @mysqli_query($db, "ALTER TABLE `" . TB_PREFIX . "village_plague` ADD COLUMN `last_escalated_at` int(11) NOT NULL DEFAULT 0 AFTER `last_medicine_at`;");
        }
        $chkSpread = @mysqli_query($db, "SHOW COLUMNS FROM `" . TB_PREFIX . "village_plague` LIKE 'last_spread_at'");
        if ($chkSpread && mysqli_num_rows($chkSpread) == 0) {
            @mysqli_query($db, "ALTER TABLE `" . TB_PREFIX . "village_plague` ADD COLUMN `last_spread_at` int(11) NOT NULL DEFAULT 0 AFTER `last_escalated_at`;");
        }
        $chkImmune = @mysqli_query($db, "SHOW COLUMNS FROM `" . TB_PREFIX . "village_plague` LIKE 'immune_until'");
        if ($chkImmune && mysqli_num_rows($chkImmune) == 0) {
            @mysqli_query($db, "ALTER TABLE `" . TB_PREFIX . "village_plague` ADD COLUMN `immune_until` int(11) NOT NULL DEFAULT 0 AFTER `last_spread_at`;");
        }
    }

    /**
     * Get active plague status for a village.
     */
    public static function getVillagePlague(int $vref): ?array {
        if (defined('PLAGUE_SYSTEM_ENABLED') && !PLAGUE_SYSTEM_ENABLED) {
            return null;
        }

        self::ensureTable();
        $db = self::db();
        if (!$db || $vref <= 0) return null;

        $res = @mysqli_query($db, "SELECT * FROM `" . TB_PREFIX . "village_plague` WHERE `vref` = " . (int)$vref . " LIMIT 1");
        if ($res && ($row = mysqli_fetch_assoc($res))) {
            if ((int)$row['plague_type'] > 0) {
                // If cure time passed, automatically heal with post-recovery immunity
                if ((int)$row['cure_time'] > 0 && (int)$row['cure_time'] <= time()) {
                    self::cureVillage($vref, self::IMMUNITY_HERBAL);
                    return null;
                }
                return $row;
            }
        }
        return null;
    }

    /**
     * Check if a village is infected.
     */
    public static function isVillageInfected(int $vref): bool {
        $plague = self::getVillagePlague($vref);
        return !empty($plague) && (int)($plague['plague_type'] ?? 0) > 0;
    }

    /**
     * Check if a village is currently immune to new plague infections.
     */
    public static function isVillageImmune(int $vref): bool {
        return self::getImmunityRemaining($vref) > 0;
    }

    /**
     * Get remaining immunity seconds for a village.
     */
    public static function getImmunityRemaining(int $vref): int {
        if (defined('PLAGUE_SYSTEM_ENABLED') && !PLAGUE_SYSTEM_ENABLED) {
            return 0;
        }

        self::ensureTable();
        $db = self::db();
        if (!$db || $vref <= 0) return 0;

        $res = @mysqli_query($db, "SELECT `immune_until` FROM `" . TB_PREFIX . "village_plague` WHERE `vref` = " . (int)$vref . " LIMIT 1");
        if ($res && ($row = mysqli_fetch_assoc($res))) {
            $remain = (int)$row['immune_until'] - time();
            return $remain > 0 ? $remain : 0;
        }
        return 0;
    }

    /**
     * Infect a village with a specific plague type.
     */
    public static function infectVillage(int $vref, int $plagueType, int $severity = 1, int $duration = 14400, bool $force = false): bool {
        self::ensureTable();
        $db = self::db();
        if (!$db || $vref <= 0) return false;

        if (!$force && self::isVillageImmune($vref)) {
            return false;
        }

        $now = time();
        $severity = max(1, min(3, $severity));
        $cureTime = $now + $duration;

        $q = "INSERT INTO `" . TB_PREFIX . "village_plague` (`vref`, `plague_type`, `severity`, `infected_at`, `cure_time`, `quarantine`, `last_medicine_at`, `last_escalated_at`, `last_spread_at`, `immune_until`)
              VALUES ($vref, $plagueType, $severity, $now, $cureTime, 0, 0, $now, 0, 0)
              ON DUPLICATE KEY UPDATE `plague_type` = $plagueType, `severity` = $severity, `infected_at` = $now, `cure_time` = $cureTime, `last_medicine_at` = 0, `last_escalated_at` = $now, `last_spread_at` = 0, `immune_until` = 0;";
        return (bool)@mysqli_query($db, $q);
    }

    /**
     * Cure a village immediately, optionally granting post-cure immunity (seconds).
     */
    public static function cureVillage(int $vref, int $immunitySeconds = 0): bool {
        self::ensureTable();
        $db = self::db();
        if (!$db || $vref <= 0) return false;

        $vref = (int)$vref;
        $immuneUntil = ($immunitySeconds > 0) ? (time() + $immunitySeconds) : 0;

        if ($immuneUntil > 0) {
            $q = "INSERT INTO `" . TB_PREFIX . "village_plague` (`vref`, `plague_type`, `severity`, `infected_at`, `cure_time`, `quarantine`, `last_medicine_at`, `last_escalated_at`, `last_spread_at`, `immune_until`)
                  VALUES ($vref, 0, 0, 0, 0, 0, 0, 0, 0, $immuneUntil)
                  ON DUPLICATE KEY UPDATE `plague_type` = 0, `cure_time` = 0, `quarantine` = 0, `severity` = 0, `last_medicine_at` = 0, `last_escalated_at` = 0, `last_spread_at` = 0, `immune_until` = $immuneUntil;";
        } else {
            $q = "UPDATE `" . TB_PREFIX . "village_plague` SET `plague_type` = 0, `cure_time` = 0, `quarantine` = 0, `severity` = 0, `last_medicine_at` = 0, `last_escalated_at` = 0, `last_spread_at` = 0, `immune_until` = 0 WHERE `vref` = $vref";
        }
        return (bool)@mysqli_query($db, $q);
    }

    /**
     * Toggle quarantine status for a village.
     */
    public static function toggleQuarantine(int $vref): bool {
        self::ensureTable();
        $db = self::db();
        if (!$db || $vref <= 0) return false;

        $q = "UPDATE `" . TB_PREFIX . "village_plague` SET `quarantine` = 1 - `quarantine` WHERE `vref` = " . (int)$vref;
        return (bool)@mysqli_query($db, $q);
    }

    /**
     * Calculate dynamic herbal medicine cost based on village population, plague severity, and tribe.
     */
    public static function getHerbalCost(int $vref, int $uid): int {
        global $database;
        $plague = self::getVillagePlague($vref);
        $severity = $plague ? max(1, min(3, (int)($plague['severity'] ?? 1))) : 1;

        $pop = 0;
        $tribe = 0;
        if (isset($database)) {
            $vRes = $database->query_return("SELECT pop FROM " . TB_PREFIX . "vdata WHERE wref = " . (int)$vref . " LIMIT 1");
            if (!empty($vRes[0]['pop'])) {
                $pop = (int)$vRes[0]['pop'];
            }
            $tribe = (int)$database->getUserField($uid, 'tribe', 0);
        }

        $sevMult = ($severity === 3) ? 2.2 : (($severity === 2) ? 1.5 : 1.0);
        $baseCost = (int)round((150 + ($pop * 3)) * $sevMult);
        return ($tribe === 10) ? (int)max(75, round($baseCost * 0.5)) : $baseCost;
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
     * Apply Traditional Herbal Medicine (Jamu Nusantara / Tabib).
     * Costs dynamic resources, has a 1-hour cooldown per dose, reduces severity by 1,
     * and cuts remaining duration by 55% (70% for Nusantara). Cures completely only when
     * severity reaches 1 and remaining duration drops to <= 30 minutes.
     */
    public static function applyTraditionalMedicine(int $vref, int $uid): array {
        global $database;
        self::ensureTable();
        $db = self::db();

        $plague = self::getVillagePlague($vref);
        if (!$plague) {
            return ['success' => false, 'message' => 'Desa ini dalam kondisi sehat, tidak terjangkit wabah!'];
        }

        $now = time();
        $lastMed = (int)($plague['last_medicine_at'] ?? 0);
        $cooldown = 3600; // 1 hour between herbal doses
        if ($lastMed > 0 && ($now - $lastMed) < $cooldown) {
            $waitMin = (int)ceil(($cooldown - ($now - $lastMed)) / 60);
            return [
                'success' => false,
                'message' => "Warga masih dalam masa pemulihan dosis jamu sebelumnya. Tunggu {$waitMin} menit lagi untuk meracik dosis berikutnya."
            ];
        }

        $tribe = (int)$database->getUserField($uid, 'tribe', 0);
        $cost = self::getHerbalCost($vref, $uid);

        // Check if village has enough resources
        $wood = $database->getWoodAvailable($vref);
        $clay = $database->getClayAvailable($vref);
        $iron = $database->getIronAvailable($vref);
        $crop = $database->getCropAvailable($vref);

        if ($wood < $cost || $clay < $cost || $iron < $cost || $crop < $cost) {
            return [
                'success' => false,
                'message' => 'Sumber daya tidak mencukupi untuk meracik Jamu Tradisional! Butuh masing-masing ' . number_format($cost) . ' Kayu, Tanah Liat, Besi, dan Gandum.'
            ];
        }

        // Deduct resources
        $database->modifyResource($vref, $cost, $cost, $cost, $cost, 0);

        $curSeverity = max(1, min(3, (int)($plague['severity'] ?? 1)));
        $newSeverity = max(1, $curSeverity - 1);
        $remain = max(0, (int)$plague['cure_time'] - $now);
        $cutRatio = ($tribe === 10) ? 0.70 : 0.55; // Nusantara cuts 70%, others 55%
        $newRemain = (int)round($remain * (1.0 - $cutRatio));
        $costStr = number_format($cost) . ' Kayu, ' . number_format($cost) . ' Liat, ' . number_format($cost) . ' Besi, ' . number_format($cost) . ' Gandum';

        $vRow = $database->query_return("SELECT name FROM " . TB_PREFIX . "vdata WHERE wref = " . (int)$vref . " LIMIT 1");
        $vName = !empty($vRow[0]['name']) ? (string)$vRow[0]['name'] : "Desa #$vref";
        $pInfo = self::getPlagueInfo((int)$plague['plague_type']);

        if ($curSeverity === 1 && $newRemain <= 1800) {
            self::cureVillage($vref, self::IMMUNITY_HERBAL);
            self::sendReport(
                $uid,
                $vref,
                "🌿 Wabah Sembuh Total di {$vName}",
                "Racikan Jamu Tradisional berhasil menyembuhkan {$pInfo['name']} di {$vName} hingga tuntas.\n"
                . "Biaya racikan: {$costStr}.\n"
                . "Warga desa kini memiliki kekebalan sementara selama 6 jam dari wabah baru."
            );
            return [
                'success' => true,
                'message' => '🌿 Jamu Tradisional berhasil memulihkan seluruh warga hingga sembuh total! Desa kebal wabah selama 6 jam (Biaya: ' . $costStr . ').'
            ];
        }

        $newCureTime = $now + max(600, $newRemain);
        @mysqli_query($db, "UPDATE `" . TB_PREFIX . "village_plague` SET `severity` = $newSeverity, `cure_time` = $newCureTime, `last_medicine_at` = $now WHERE `vref` = " . (int)$vref);

        $remainStr = gmdate("H:i:s", max(600, $newRemain));
        $sevNote = ($newSeverity < $curSeverity) ? " Tingkat keparahan turun dari Level {$curSeverity} ke Level {$newSeverity}!" : "";
        self::sendReport(
            $uid,
            $vref,
            "🌿 Pengobatan Jamu di {$vName} (Level {$newSeverity}/3)",
            "Dosis Jamu Tradisional diberikan untuk {$pInfo['name']} di {$vName}.\n"
            . "Biaya racikan: {$costStr}.\n"
            . "Sisa durasi wabah dipangkas " . (int)($cutRatio * 100) . "% (sisa waktu sembuh alami: {$remainStr})."
            . ($sevNote !== '' ? "\n{$sevNote}" : "")
        );

        return [
            'success' => true,
            'message' => '🌿 Dosis Jamu Tradisional diberikan (Biaya: ' . $costStr . ')! Sisa durasi dipangkas ' . (int)($cutRatio * 100) . '% (sisa ' . $remainStr . ').' . $sevNote . ' (Dosis berikutnya tersedia dalam 1 jam).'
        ];
    }

    /**
     * Metadata info for plague types.
     */
    public static function getPlagueInfo(?int $type = null): array {
        $info = [
            self::PLAGUE_CHOLERA => [
                'name' => 'Wabah Kolera & Krisis Pangan',
                'name_en' => 'Famine Cholera Outbreak',
                'icon' => '☠️',
                'color' => '#cf1322',
                'bg' => '#fff1f0',
                'border' => '#ff4d4f',
                'desc' => 'Kelangkaan gandum dan sanitasi air yang buruk memicu wabah kolera. Penduduk lemas dan ladang terbengkalai.',
                'effects' => [
                    '📉 Produksi Semua Sumber Daya -20%',
                    '⚔️ Daya Serang Pasukan Desa -15%',
                    '🛡️ Daya Tahan Pasukan Melemah'
                ]
            ],
            self::PLAGUE_MALARIA => [
                'name' => 'Demam Rawa & Gigitan Nyamuk',
                'name_en' => 'Swamp Malaria Fever',
                'icon' => '🦟',
                'color' => '#d46b08',
                'bg' => '#fff7e6',
                'border' => '#ffa940',
                'desc' => 'Genangan air dan rawa tropis mendatangkan jutaan nyamuk pembawa demam tinggi. Pasukan dan pedagang menggigil tak berdaya.',
                'effects' => [
                    '🏃 Kecepatan Pasukan -25%',
                    '🌾 Produksi Gandum -15%',
                    '🐫 Kecepatan Pedagang -20%'
                ]
            ],
            self::PLAGUE_PESTILENCE => [
                'name' => 'Pestilensi Medan Tempur',
                'name_en' => 'Battlefield Pestilence',
                'icon' => '💀',
                'color' => '#722ed1',
                'bg' => '#f9f0ff',
                'border' => '#b37feb',
                'desc' => 'Bangkai pertempuran sengit di luar benteng membusuk dan menyebarkan hawa penyakit beracun ke seluruh pemukiman.',
                'effects' => [
                    '👥 Risiko Berkurangnya Populasi Desa (-1 per 6 jam)',
                    '⏳ Waktu Latih Pasukan di Barak/Kandang Melambat +25%',
                    '📉 Produksi Kayu & Besi -10%'
                ]
            ]
        ];

        if ($type !== null) {
            return $info[$type] ?? [
                'name' => 'Kondisi Sehat',
                'icon' => '💚',
                'desc' => 'Desa dalam kondisi sehat dan bugar.',
                'effects' => []
            ];
        }

        return $info;
    }

    /**
     * Multiplier for resource production in Village::calculateProduction.
     * Scales with severity (1..3) and applies -15% lockdown penalty if quarantine is active.
     */
    public static function getProductionMultiplier(int $vref, string $resType): float {
        $plague = self::getVillagePlague($vref);
        if (!$plague) return 1.0;

        $type = (int)$plague['plague_type'];
        $severity = max(1, min(3, (int)($plague['severity'] ?? 1)));
        $extraPenalty = ($severity - 1) * 0.10;
        $isQuarantined = !empty($plague['quarantine']);

        $mult = 1.0;
        switch ($type) {
            case self::PLAGUE_CHOLERA:
                $mult = max(0.40, 0.80 - $extraPenalty); // -20% / -30% / -40%
                break;

            case self::PLAGUE_MALARIA:
                $mult = ($resType === 'crop') ? max(0.45, 0.85 - $extraPenalty) : max(0.55, 0.95 - $extraPenalty);
                break;

            case self::PLAGUE_PESTILENCE:
                $mult = ($resType === 'wood' || $resType === 'iron') ? max(0.50, 0.90 - $extraPenalty) : max(0.55, 0.95 - $extraPenalty);
                break;
        }

        if ($isQuarantined) {
            $mult *= 0.85; // Lockdown reduces active production by an additional 15%, but halts escalation & spread
        }

        return round($mult, 4);
    }

    /**
     * Multiplier for troop speed if village is infected.
     */
    public static function getSpeedMultiplier(int $vref): float {
        $plague = self::getVillagePlague($vref);
        if (!$plague) return 1.0;

        $severity = max(1, min(3, (int)($plague['severity'] ?? 1)));
        if ((int)$plague['plague_type'] === self::PLAGUE_MALARIA) {
            return max(0.45, 0.75 - (($severity - 1) * 0.10)); // -25% / -35% / -45%
        }
        return 1.0;
    }

    /**
     * Multiplier for attack/defense efficiency if infected.
     */
    public static function getCombatMultiplier(int $vref): float {
        $plague = self::getVillagePlague($vref);
        if (!$plague) return 1.0;

        $severity = max(1, min(3, (int)($plague['severity'] ?? 1)));
        if ((int)$plague['plague_type'] === self::PLAGUE_CHOLERA) {
            return max(0.55, 0.85 - (($severity - 1) * 0.10)); // -15% / -25% / -35%
        }
        return 1.0;
    }

    /**
     * Multiplier for troop training time (barracks, stables, etc.).
     * Pestilence slows down troop training by +25% / +40% / +55%.
     */
    public static function getTrainingTimeMultiplier(int $vref): float {
        $plague = self::getVillagePlague($vref);
        if (!$plague) return 1.0;

        $severity = max(1, min(3, (int)($plague['severity'] ?? 1)));
        if ((int)$plague['plague_type'] === self::PLAGUE_PESTILENCE) {
            return 1.25 + (($severity - 1) * 0.15);
        }
        return 1.0;
    }

    /**
     * Trigger battlefield pestilence after bloody battles (>= 500 total casualties).
     */
    public static function evaluateBattlePestilence(int $vref, int $totalCasualties): bool {
        global $database;
        if ($vref <= 0 || $totalCasualties < 500) return false;
        if (defined('PLAGUE_SYSTEM_ENABLED') && !PLAGUE_SYSTEM_ENABLED) return false;
        if (self::isVillageInfected($vref)) return false;

        $chance = ($totalCasualties >= 2000) ? 25 : 15;
        if (mt_rand(1, 100) <= $chance) {
            $severity = ($totalCasualties >= 3000) ? 2 : 1;
            $ok = self::infectVillage($vref, self::PLAGUE_PESTILENCE, $severity, 18000); // 5 hours
            if ($ok && isset($database)) {
                $vRow = $database->query_return("SELECT owner, name FROM " . TB_PREFIX . "vdata WHERE wref = $vref LIMIT 1");
                if (!empty($vRow[0]['owner']) && (int)$vRow[0]['owner'] > 0) {
                    $vName = (string)($vRow[0]['name'] ?? "Desa #$vref");
                    self::sendReport(
                        (int)$vRow[0]['owner'],
                        $vref,
                        "💀 Wabah Pestilensi Pasca-Pertempuran di {$vName} (Level {$severity}/3)",
                        "Pertempuran berdarah di {$vName} (" . number_format($totalCasualties) . " total korban gugur) memicu Wabah Pestilensi Level {$severity}/3 selama 5 jam.\n"
                        . "Segera terapkan Karantina Wilayah agar wabah tidak naik level atau menular ke desa lain, serta racik Jamu Tradisional untuk mempercepat pemulihan."
                    );
                }
            }
            return $ok;
        }
        return false;
    }

    /**
     * Count active plagues currently affecting a player's villages.
     */
    private static function countPlayerActivePlagues(int $uid): int {
        $db = self::db();
        if (!$db || $uid <= 0) return 0;

        $now = time();
        $res = @mysqli_query(
            $db,
            "SELECT COUNT(*) AS cnt FROM `" . TB_PREFIX . "village_plague` p
             JOIN `" . TB_PREFIX . "vdata` v ON p.vref = v.wref
             WHERE v.owner = " . (int)$uid . " AND p.plague_type > 0 AND (p.cure_time = 0 OR p.cure_time > $now)"
        );
        if ($res && ($row = mysqli_fetch_assoc($res))) {
            return (int)$row['cnt'];
        }
        return 0;
    }

    /**
     * Automation tick hook.
     * Cleans up expired plagues, escalates unquarantined outbreaks, spreads severe plagues,
     * and evaluates starvation risk (rate-limited to once every TICK_INTERVAL seconds).
     */
    public static function tick(bool $forceTick = false): void {
        if (defined('PLAGUE_SYSTEM_ENABLED') && !PLAGUE_SYSTEM_ENABLED) {
            return;
        }

        self::ensureTable();
        $db = self::db();
        if (!$db) return;

        $now = time();

        // 1. Clean up expired infections (grant 6h post-recovery immunity so they don't re-infect immediately)
        $herbalImmuneUntil = $now + self::IMMUNITY_HERBAL;
        @mysqli_query($db, "UPDATE `" . TB_PREFIX . "village_plague` SET `plague_type` = 0, `cure_time` = 0, `quarantine` = 0, `severity` = 0, `last_medicine_at` = 0, `last_escalated_at` = 0, `last_spread_at` = 0, `immune_until` = $herbalImmuneUntil WHERE `plague_type` > 0 AND `cure_time` > 0 AND `cure_time` <= $now");

        // Throttle heavy outbreak/spread evaluations so Automation running every few seconds
        // does not repeatedly roll outbreak/spread chances on every single loop.
        if (!$forceTick) {
            $tickFile = __DIR__ . '/Prevention/plague_tick.txt';
            $lastTick = @file_exists($tickFile) ? (int)@file_get_contents($tickFile) : 0;
            if ($lastTick > 0 && ($now - $lastTick) < self::TICK_INTERVAL) {
                return;
            }
            @file_put_contents($tickFile, (string)$now, LOCK_EX);
        }

        // Track active plague counts per player during this tick to enforce MAX_ACTIVE_PLAGUES_PER_PLAYER
        $playerPlagueCounts = [];

        // 2. Escalate unquarantined active plagues & evaluate spread / pop loss
        $activeQ = "SELECT p.*, v.owner, v.pop, v.name AS vname FROM `" . TB_PREFIX . "village_plague` p
                    JOIN `" . TB_PREFIX . "vdata` v ON p.vref = v.wref
                    WHERE p.plague_type > 0 AND p.quarantine = 0
                    LIMIT 30";
        $activeRes = @mysqli_query($db, $activeQ);
        if ($activeRes) {
            while ($row = mysqli_fetch_assoc($activeRes)) {
                $vref = (int)$row['vref'];
                $owner = (int)$row['owner'];
                $vName = (string)($row['vname'] ?? "Desa #$vref");
                $pType = (int)$row['plague_type'];
                $pInfo = self::getPlagueInfo($pType);
                $sev = max(1, min(3, (int)$row['severity']));
                $lastEsc = max((int)$row['infected_at'], (int)($row['last_escalated_at'] ?? 0));
                $lastSpread = max((int)$row['infected_at'], (int)($row['last_spread_at'] ?? 0));

                // Escalate severity every >= 3 hours if unquarantined (35% chance)
                if ($sev < 3 && ($now - $lastEsc) >= 10800) {
                    if (mt_rand(1, 100) <= 35) {
                        $newSev = $sev + 1;
                        @mysqli_query($db, "UPDATE `" . TB_PREFIX . "village_plague` SET `severity` = $newSev, `cure_time` = `cure_time` + 3600, `last_escalated_at` = $now WHERE `vref` = $vref");
                        self::sendReport(
                            $owner,
                            $vref,
                            "⚠️ Wabah di {$vName} Memburuk ke Level {$newSev}/3!",
                            "{$pInfo['name']} di {$vName} tidak dikarantina sehingga menyebar lebih parah ke Level {$newSev}/3 (+1 jam durasi wabah).\n"
                            . "Penalti produksi/tempur meningkat. Aktifkan Karantina Wilayah untuk menghentikan eskalasi."
                        );
                    } else {
                        @mysqli_query($db, "UPDATE `" . TB_PREFIX . "village_plague` SET `last_escalated_at` = $now WHERE `vref` = $vref");
                    }
                } elseif ($sev === 3 && ($now - $lastEsc) >= 21600 && (int)$row['pop'] > 20) {
                    // Critical severity 3 without quarantine: -1 pop every 6 hours
                    @mysqli_query($db, "UPDATE `" . TB_PREFIX . "vdata` SET `pop` = GREATEST(1, `pop` - 1) WHERE `wref` = $vref");
                    @mysqli_query($db, "UPDATE `" . TB_PREFIX . "village_plague` SET `last_escalated_at` = $now WHERE `vref` = $vref");
                    self::sendReport(
                        $owner,
                        $vref,
                        "☠️ Korban Jiwa Wabah di {$vName} (-1 Populasi)",
                        "{$pInfo['name']} (Level 3/3) di {$vName} memakan korban jiwa karena tidak dikarantina.\n"
                        . "Populasi desa berkurang -1 warga."
                    );
                }

                // Spread to another healthy, non-immune village owned by the same player
                // Requires severity >= 2, SPREAD_COOLDOWN elapsed, player below cap, and 5% chance
                if ($sev >= 2 && ($now - $lastSpread) >= self::SPREAD_COOLDOWN && mt_rand(1, 100) <= 5) {
                    if (!isset($playerPlagueCounts[$owner])) {
                        $playerPlagueCounts[$owner] = self::countPlayerActivePlagues($owner);
                    }
                    if ($playerPlagueCounts[$owner] < self::MAX_ACTIVE_PLAGUES_PER_PLAYER) {
                        $targetQ = "SELECT v2.wref, v2.name FROM `" . TB_PREFIX . "vdata` v2
                                    LEFT JOIN `" . TB_PREFIX . "village_plague` p2 ON v2.wref = p2.vref
                                    WHERE v2.owner = $owner AND v2.wref != $vref AND v2.pop > 30
                                      AND (p2.plague_type IS NULL OR p2.plague_type = 0)
                                      AND (p2.immune_until IS NULL OR p2.immune_until <= $now)
                                    ORDER BY RAND() LIMIT 1";
                        $tRes = @mysqli_query($db, $targetQ);
                        if ($tRes && ($tr = mysqli_fetch_assoc($tRes))) {
                            $targetWid = (int)$tr['wref'];
                            $targetName = (string)($tr['name'] ?? "Desa #$targetWid");
                            if (self::infectVillage($targetWid, $pType, 1, 14400)) {
                                $playerPlagueCounts[$owner]++;
                                @mysqli_query($db, "UPDATE `" . TB_PREFIX . "village_plague` SET `last_spread_at` = $now WHERE `vref` = $vref");
                                self::sendReport(
                                    $owner,
                                    $targetWid,
                                    "☣️ Wabah Menular ke {$targetName}!",
                                    "{$pInfo['name']} dari {$vName} telah menular ke {$targetName} (Level 1/3) karena {$vName} tidak dikarantina!\n"
                                    . "Segera terapkan karantina atau racik Jamu Tradisional."
                                );
                            }
                        }
                    }
                }
            }
        }

        // 3. Chance (3% per 30-min tick) for critically starving villages (crop <= 0) to develop cholera
        $starvingQ = "SELECT v.wref, v.owner, v.name, v.crop, v.pop FROM `" . TB_PREFIX . "vdata` v 
                      LEFT JOIN `" . TB_PREFIX . "village_plague` p ON v.wref = p.vref
                      WHERE v.crop <= 0 AND v.pop > 30
                        AND (p.plague_type IS NULL OR p.plague_type = 0)
                        AND (p.immune_until IS NULL OR p.immune_until <= $now)
                      ORDER BY RAND() LIMIT 20";
        $starvingRes = @mysqli_query($db, $starvingQ);
        if ($starvingRes) {
            while ($v = mysqli_fetch_assoc($starvingRes)) {
                $owner = (int)$v['owner'];
                if (!isset($playerPlagueCounts[$owner])) {
                    $playerPlagueCounts[$owner] = self::countPlayerActivePlagues($owner);
                }
                if ($playerPlagueCounts[$owner] >= self::MAX_ACTIVE_PLAGUES_PER_PLAYER) {
                    continue;
                }
                if (mt_rand(1, 100) <= 3) {
                    $wref = (int)$v['wref'];
                    $sev = ((int)$v['pop'] >= 500) ? 2 : 1;
                    if (self::infectVillage($wref, self::PLAGUE_CHOLERA, $sev, 14400)) { // 4 hours
                        $playerPlagueCounts[$owner]++;
                        $vName = (string)($v['name'] ?? "Desa #$wref");
                        self::sendReport(
                            $owner,
                            $wref,
                            "☠️ Wabah Kolera Muncul di {$vName} (Level {$sev}/3)",
                            "Krisis pangan (gandum habis) di {$vName} memicu Wabah Kolera Level {$sev}/3 selama 4 jam.\n"
                            . "Produksi sumber daya dan daya tempur pasukan melemah. Segera suplai gandum dan obati warga!"
                        );
                    }
                }
            }
        }
    }
}
