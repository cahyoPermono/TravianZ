<?php

#################################################################################
##              -= YOU MAY NOT REMOVE OR CHANGE THIS NOTICE =-                 ##
## --------------------------------------------------------------------------- ##
##  Filename       : BotAI.php                                                 ##
##  Type           : Autonomous Bot AI Engine for TravianZ                    ##
##  Purpose        : Automated building, troop training, and early-game raids  ##
##                   for simulated bot players. Designed for co-op & multiplayer##
## --------------------------------------------------------------------------- ##
##  Project        : TravianZ                                                  ##
##  License        : TravianZ Project                                          ##
##  Copyright      : TravianZ (c) 2010-2026. All rights reserved.              ##
#################################################################################

require_once __DIR__ . '/Data/buidata.php';
require_once __DIR__ . '/Data/unitdata.php';

class BotAI {

    private static ?array $runtimeConfig = null;
    private static bool $dbTableChecked = false;

    /**
     * Reset cached runtime configuration (used for testing or reload).
     */
    public static function resetRuntimeConfig(): void {
        self::$runtimeConfig = null;
        self::$dbTableChecked = false;
    }

    /**
     * Ensure database table for bot configuration exists.
     */
    private static function ensureConfigTable(): void {
        global $database;
        if (self::$dbTableChecked) {
            return;
        }
        if (isset($database) && is_object($database) && method_exists($database, 'query')) {
            try {
                $prefix = defined('TB_PREFIX') ? TB_PREFIX : 's1_';
                $database->query("
                    CREATE TABLE IF NOT EXISTS `{$prefix}bot_config` (
                        `k` VARCHAR(64) NOT NULL PRIMARY KEY,
                        `v` TEXT NOT NULL,
                        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
                ");
                self::$dbTableChecked = true;
            } catch (\Throwable $e) {
                // Ignore errors if DB is unreachable or mock DB
            }
        }
    }

    /**
     * Retrieve Bot AI dynamic configuration setting.
     * If $key is null, returns the entire configuration array.
     * Priority for specific key:
     * 1. Database table (TB_PREFIX . "bot_config") - immune to file overwrite / zip extractions
     * 2. Prevention/bot_config.json (customized via Admin GUI)
     * 3. PHP Constant defined in config.php (e.g. BOT_AI_MAX_POP)
     * 4. Default fallback
     */
    public static function getConfig(?string $key = null, $default = null) {
        if (self::$runtimeConfig === null) {
            $config = [];

            // 1. Load from file if available
            $configFile = __DIR__ . '/Prevention/bot_config.json';
            if (file_exists($configFile)) {
                $content = @file_get_contents($configFile);
                $decoded = json_decode($content, true);
                if (is_array($decoded)) {
                    $config = $decoded;
                }
            }

            // 2. Overlay from Database (if available) - immune to zip overwrites
            global $database;
            if (isset($database) && is_object($database) && method_exists($database, 'query_return')) {
                try {
                    self::ensureConfigTable();
                    $prefix = defined('TB_PREFIX') ? TB_PREFIX : 's1_';
                    $rows = @$database->query_return("SELECT `k`, `v` FROM `{$prefix}bot_config`");
                    if (is_array($rows) && !empty($rows)) {
                        foreach ($rows as $row) {
                            $k = $row['k'] ?? null;
                            if (!$k) continue;
                            $val = json_decode($row['v'] ?? '', true);
                            $config[$k] = ($val !== null) ? $val : ($row['v'] ?? null);
                        }
                    }
                } catch (\Throwable $e) {
                    // Ignore DB errors during bootstrap or tests
                }
            }

            self::$runtimeConfig = $config;
        }

        if ($key === null) {
            return self::$runtimeConfig;
        }

        if (array_key_exists($key, self::$runtimeConfig)) {
            return self::$runtimeConfig[$key];
        }

        if (defined($key)) {
            return constant($key);
        }

        return $default;
    }

    /**
     * Persist Bot AI dynamic configuration to database and Prevention/bot_config.json.
     * Completely safe: never touches or damages config.php.
     */
    public static function saveConfig(array $settings): bool {
        global $database;

        if (self::$runtimeConfig === null) {
            self::getConfig();
        }

        $current = self::$runtimeConfig ?? [];
        foreach ($settings as $k => $v) {
            $current[$k] = $v;
        }
        self::$runtimeConfig = $current;

        $dbSuccess = false;
        $fileSuccess = false;

        // 1. Persist to Database table (TB_PREFIX . "bot_config")
        if (isset($database) && is_object($database) && method_exists($database, 'query')) {
            try {
                self::ensureConfigTable();
                $prefix = defined('TB_PREFIX') ? TB_PREFIX : 's1_';
                foreach ($settings as $k => $v) {
                    $kEsc = method_exists($database, 'escape') ? $database->escape($k) : addslashes($k);
                    $vJson = json_encode($v);
                    $vEsc = method_exists($database, 'escape') ? $database->escape($vJson) : addslashes($vJson);
                    $database->query("
                        INSERT INTO `{$prefix}bot_config` (`k`, `v`)
                        VALUES ('$kEsc', '$vEsc')
                        ON DUPLICATE KEY UPDATE `v` = '$vEsc'
                    ");
                }
                $dbSuccess = true;
            } catch (\Throwable $e) {
                // Ignore DB error and fallback to file
            }
        }

        // 2. Persist to Prevention/bot_config.json
        $configFile = __DIR__ . '/Prevention/bot_config.json';
        $dir = dirname($configFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        if (file_exists($configFile) && !is_writable($configFile)) {
            @chmod($configFile, 0777);
        }
        if (is_dir($dir) && !is_writable($dir)) {
            @chmod($dir, 0777);
        }

        $written = @file_put_contents($configFile, json_encode($current, JSON_PRETTY_PRINT));
        if ($written !== false) {
            $fileSuccess = true;
        }

        return $dbSuccess || $fileSuccess;
    }

    /**
     * Main execution cycle for all active bots.
     * Can be invoked from Automation.php or standalone via CLI.
     *
     * @param bool $force If true, bypasses the interval throttle.
     * @return array Execution report.
     */
    public static function run($force = false) {
        global $database;

        if (self::getConfig('BOT_AI_ENABLED', true) === false) {
            return ['status' => 'disabled', 'message' => 'Bot AI is disabled in config'];
        }

        $interval = (int)self::getConfig('BOT_AI_INTERVAL', 120);
        $lockFile = __DIR__ . '/Prevention/bot_ai.txt';

        if (!$force && file_exists($lockFile)) {
            $lastRun = filemtime($lockFile);
            if ((time() - $lastRun) < $interval) {
                return [
                    'status' => 'throttled',
                    'message' => 'Next Bot AI run in ' . ($interval - (time() - $lastRun)) . 's'
                ];
            }
        }

        @touch($lockFile);

        // Self-heal excess/obsolete settlers across all bot villages
        self::healExcessSettlers();

        // Fetch all active bot accounts and their villages
        $sql = "SELECT u.id as uid, u.username, u.tribe, u.access, u.alliance, u.regtime, u.timestamp,
                       v.wref, v.name as vname, v.pop, v.wood, v.clay, v.iron, v.crop, v.maxstore, v.maxcrop, v.lastupdate, v.created
                FROM " . TB_PREFIX . "users u
                JOIN " . TB_PREFIX . "vdata v ON u.id = v.owner
                WHERE u.access = 2
                  AND (u.is_bot = 1 OR u.email LIKE '%@bot.travianz' OR u.desc1 LIKE '%[#BOT]%' OR u.desc2 LIKE '%[#BOT]%' OR u.username LIKE 'Bot_%')
                ORDER BY u.id ASC, v.wref ASC";

        $bots = $database->query_return($sql);

        if (empty($bots)) {
            return ['status' => 'idle', 'message' => 'No active bot accounts found', 'bots_processed' => 0];
        }

        $logs = [];

        foreach ($bots as $bot) {
            $botLogs = [];

            // 1. Maintain resources & storage
            self::replenishResources($bot);

            // 2. Automated Natural Chief Village Conquest (Penaklukan Desa Non-Capital dengan Chief & Pengawal)
            // Diproses sebelum konstruksi agar desa bot dengan Target Lock aktif langsung mengalokasikan
            // sumber daya untuk melatih Chief dan pengawal secara alami sebelum dipakai upgrade gedung umum
            $conquestResult = self::processConquest($bot);
            if ($conquestResult) {
                $botLogs[] = "Conquest: " . $conquestResult;
            }

            // 3. Automated Village Upkeep / Building progression (Mematuhi prioritas sumber daya penaklukan)
            $buildResult = self::processBuild($bot);
            if ($buildResult) {
                $botLogs[] = "Build: " . $buildResult;
            }

            // 4. Automated Natural Village Expansion (Prioritas ekspansi pemukim saat syarat terpenuhi)
            $expansionResult = self::processExpansion($bot);
            if ($expansionResult) {
                $botLogs[] = "Expansion: " . $expansionResult;
            }

            // 5. Automated Hospital Healing (Sembuhkan pasukan terluka dengan biaya 50% sebelum melatih pasukan baru)
            $hospitalResult = self::processHospital($bot);
            if ($hospitalResult) {
                $botLogs[] = "Hospital: " . $hospitalResult;
            }

            // 6. Automated Troop Training (Prioritas pasukan pengawal & ketapel untuk misi penaklukan)
            $trainResult = self::processTrain($bot);
            if ($trainResult) {
                $botLogs[] = "Train: " . $trainResult;
            }

            // 6b. Automated Veteran Promotion (Hanya pakai surplus SDA setelah kebutuhan bangunan & pasukan normal)
            $vetResult = self::processVeteran($bot);
            if ($vetResult) {
                $botLogs[] = "Veteran: " . $vetResult;
            }

            // 5. Automated Nusantara Paranormal & Astral Spirits Management (Suku Nusantara)
            $paranormalResult = self::processParanormal($bot);
            if ($paranormalResult) {
                $botLogs[] = "Paranormal: " . $paranormalResult;
            }

            // 6. Automated Alliance Mutual Defense (Bantuan Bertahan Aliansi)
            $recallResult = self::processAllianceDefenseRecall($bot);
            if ($recallResult) {
                $botLogs[] = "DefenseRecall: " . $recallResult;
            }
            $defenseResult = self::processAllianceDefense($bot);
            if ($defenseResult) {
                $botLogs[] = "Defense: " . $defenseResult;
            }

            // 7. Automated Bastion Warfare (Benteng Kuno: Attack, Occupy, Defend, Counter-Attack)
            // Aktif otomatis saat Event Benteng Kuno berlangsung (processBastionWarfare memeriksa Bastion::isEventActive()).
            if (self::getConfig('BOT_AI_BASTION_WARFARE_ENABLED', true) !== false) {
                $bastionResult = self::processBastionWarfare($bot);
                if ($bastionResult) {
                    $botLogs[] = "Bastion: " . $bastionResult;
                }
            }

            // 8. Automated Player Oasis Conquest (Rebut Oasis Milik Player Manusia; abaikan Oasis milik Bot)
            $oasisResult = self::processOasisConquest($bot);
            if ($oasisResult) {
                $botLogs[] = "Oasis: " . $oasisResult;
            }

            // 9. Automated Active Scouting (Misi Pengintaian Unit Scout)
            $scoutResult = self::processScout($bot);
            if ($scoutResult) {
                $botLogs[] = "Scout: " . $scoutResult;
            }

            // 10. Automated Raiding / Attacks (Hero included when available)
            $attackResult = self::processAttack($bot);
            if ($attackResult) {
                $botLogs[] = "Attack: " . $attackResult;
            }

            // 11. Automated Hero Management (Auto Revive & throttled Auto Adventure)
            // Dijalankan setelah semua aksi tempur (Conquest, Bastion, Oasis, Attack) agar hero
            // diprioritaskan ikut menyerang terlebih dahulu sebelum berangkat adventure.
            $heroResult = self::processHero($bot);
            if ($heroResult) {
                $botLogs[] = "Hero: " . $heroResult;
            }

            // 12. Proactive NPC Trade Balancing (Menyeimbangkan SDA jika timpang/penuh seperti user)
            $npcResult = self::processNpcTrade($bot);
            if ($npcResult) {
                $botLogs[] = "NPC: " . $npcResult;
            }

            if (!empty($botLogs)) {
                $logs[$bot['username']] = $botLogs;
            }
        }

        return [
            'status' => 'success',
            'bots_total' => count($bots),
            'bots_active' => count($logs),
            'logs' => $logs
        ];
    }

    /**
     * Replenish resources for bot villages naturally based on genuine resource field levels
     * and elapsed time, exactly mirroring standard Travian player production.
     * Raided bot villages stay depleted and accumulate resources realistically over time.
     */
    public static function replenishResources(array $bot) {
        global $database, $bid1, $bid2, $bid3, $bid4, $bid5, $bid6, $bid7, $bid8, $bid9, $bid10, $bid11;

        if (!isset($bid1) || !isset($bid4)) {
            include_once __DIR__ . '/Data/buidata.php';
        }

        $wid = (int)$bot['wref'];
        $fdata = $database->getResourceLevel($wid, false);
        if (!$fdata) {
            return;
        }

        $storageBase = defined('STORAGE_BASE') ? (int)STORAGE_BASE : 800;
        $speed = defined('SPEED') ? max(1, (float)SPEED) : 1.0;

        // 1. Calculate realistic warehouse & granary limits
        $whLevel = (int)($fdata['f25'] ?? 0);
        $grLevel = (int)($fdata['f28'] ?? 0);
        $maxStore = max($storageBase, (int)($bot['maxstore'] ?? $storageBase));
        $maxCrop  = max($storageBase, (int)($bot['maxcrop'] ?? $storageBase));

        if ($whLevel > 0) {
            $maxStore = max($maxStore, self::getStorageCapacity($whLevel));
        }
        if ($grLevel > 0) {
            $maxCrop = max($maxCrop, self::getStorageCapacity($grLevel));
        }

        // 2. Elapsed time since lastupdate
        $now = time();
        $lastupdate = (int)($bot['lastupdate'] ?? 0);
        if ($lastupdate <= 0 && method_exists($database, 'getVillageField')) {
            $lastupdate = (int)$database->getVillageField($wid, 'lastupdate');
        }
        if ($lastupdate <= 0 || $lastupdate > $now) {
            $lastupdate = $now - 60;
        }

        $timepast = $now - $lastupdate;
        if ($timepast <= 0) {
            return;
        }
        // Cap max elapsed time to 24 hours to avoid extreme jumps after server maintenance
        $timepast = min(86400, $timepast);

        // 3. Compute true gross production per hour from resource fields (f1..f18)
        $woodProd = 0;
        $clayProd = 0;
        $ironProd = 0;
        $cropProd = 0;

        for ($i = 1; $i <= 18; $i++) {
            $fType = (int)($fdata['f' . $i . 't'] ?? 0);
            $fLvl  = (int)($fdata['f' . $i] ?? 0);
            if ($fLvl < 0) $fLvl = 0;

            switch ($fType) {
                case 1:
                    $woodProd += (int)($bid1[$fLvl]['prod'] ?? 2);
                    break;
                case 2:
                    $clayProd += (int)($bid2[$fLvl]['prod'] ?? 2);
                    break;
                case 3:
                    $ironProd += (int)($bid3[$fLvl]['prod'] ?? 2);
                    break;
                case 4:
                    $cropProd += (int)($bid4[$fLvl]['prod'] ?? 2);
                    break;
            }
        }

        // Fallback baseline if fields not configured yet
        if ($woodProd <= 0) $woodProd = 8;
        if ($clayProd <= 0) $clayProd = 8;
        if ($ironProd <= 0) $ironProd = 8;
        if ($cropProd <= 0) $cropProd = 12;

        // 4. Bonus buildings (Sawmill=5, Brickyard=6, Iron Foundry=7, Grain Mill=8, Bakery=9)
        $woodBonus = 0;
        $clayBonus = 0;
        $ironBonus = 0;
        $cropBonus = 0;
        for ($i = 19; $i <= 38; $i++) {
            $bType = (int)($fdata['f' . $i . 't'] ?? 0);
            $bLvl  = (int)($fdata['f' . $i] ?? 0);
            if ($bLvl <= 0) continue;

            if ($bType == 5 && isset($bid5[$bLvl]['attri'])) $woodBonus += (int)$bid5[$bLvl]['attri'];
            if ($bType == 6 && isset($bid6[$bLvl]['attri'])) $clayBonus += (int)$bid6[$bLvl]['attri'];
            if ($bType == 7 && isset($bid7[$bLvl]['attri'])) $ironBonus += (int)$bid7[$bLvl]['attri'];
            if ($bType == 8 && isset($bid8[$bLvl]['attri'])) $cropBonus += (int)$bid8[$bLvl]['attri'];
            if ($bType == 9 && isset($bid9[$bLvl]['attri'])) $cropBonus += (int)$bid9[$bLvl]['attri'];
        }

        if ($woodBonus > 0) $woodProd += round($woodProd * ($woodBonus / 100));
        if ($clayBonus > 0) $clayProd += round($clayProd * ($clayBonus / 100));
        if ($ironBonus > 0) $ironProd += round($ironProd * ($ironBonus / 100));
        if ($cropBonus > 0) $cropProd += round($cropProd * ($cropBonus / 100));

        // Scale hourly production by server SPEED
        $woodProdPerHour = round($woodProd * $speed);
        $clayProdPerHour = round($clayProd * $speed);
        $ironProdPerHour = round($ironProd * $speed);
        $cropProdPerHour = round($cropProd * $speed);

        // 5. Account for crop upkeep (population consumption)
        $pop = max(2, (int)($bot['pop'] ?? 2));
        $netCropPerHour = max(5 * $speed, $cropProdPerHour - $pop);

        // 6. Natural delta produced during elapsed time
        $deltaWood = ($woodProdPerHour / 3600.0) * $timepast;
        $deltaClay = ($clayProdPerHour / 3600.0) * $timepast;
        $deltaIron = ($ironProdPerHour / 3600.0) * $timepast;
        $deltaCrop = ($netCropPerHour / 3600.0) * $timepast;

        // 7. Atomic update in database using modifyResource with clamp to maxstore / maxcrop
        if (method_exists($database, 'modifyResource')) {
            $database->query("
                UPDATE " . TB_PREFIX . "vdata
                SET maxstore = $maxStore, maxcrop = $maxCrop
                WHERE wref = $wid AND (maxstore != $maxStore OR maxcrop != $maxCrop)
            ");
            $database->modifyResource($wid, $deltaWood, $deltaClay, $deltaIron, $deltaCrop, 1, true);
        } else {
            $database->query("
                UPDATE " . TB_PREFIX . "vdata
                SET wood = LEAST($maxStore, wood + $deltaWood),
                    clay = LEAST($maxStore, clay + $deltaClay),
                    iron = LEAST($maxStore, iron + $deltaIron),
                    crop = LEAST($maxCrop, crop + $deltaCrop),
                    maxstore = $maxStore,
                    maxcrop = $maxCrop,
                    lastupdate = $now
                WHERE wref = $wid
            ");
        }
    }

    /**
     * Proactive NPC Trade balancing for bot villages.
     * Balances heavily skewed or near-overflowing resources using NPC merchant (3 Gold),
     * converting hero silver to gold first if the bot has fewer than 3 Gold.
     */
    public static function processNpcTrade(array &$bot): ?string {
        return self::tryNpcTrade($bot, null, 'balance');
    }

    /**
     * Convert hero silver to gold when the bot lacks enough gold (e.g., < 3 Gold for NPC trade),
     * following the exact same HERO_SILVER_TO_GOLD exchange rule as regular players.
     *
     * @param int $uid Bot user ID
     * @param int $minGoldNeeded Minimum gold required (default 3 for NPC trade)
     * @return array ['ok' => bool, 'gold' => int, 'converted_gold' => int, 'spent_silver' => int]
     */
    public static function convertHeroSilverToGold(int $uid, int $minGoldNeeded = 3): array {
        global $database;

        if ($uid <= 0 || $minGoldNeeded <= 0) {
            return ['ok' => false, 'gold' => 0, 'converted_gold' => 0, 'spent_silver' => 0];
        }

        $userRow = method_exists($database, 'query_return')
            ? $database->query_return("SELECT gold FROM " . TB_PREFIX . "users WHERE id = $uid LIMIT 1")
            : [];
        $curGold = !empty($userRow[0]) ? (int)$userRow[0]['gold'] : 0;

        if ($curGold >= $minGoldNeeded) {
            return ['ok' => true, 'gold' => $curGold, 'converted_gold' => 0, 'spent_silver' => 0];
        }

        if (!class_exists('HeroItems') && file_exists(__DIR__ . '/HeroItems.php')) {
            require_once __DIR__ . '/HeroItems.php';
        }

        $rate = class_exists('HeroItems')
            ? HeroItems::silverForOneGold()
            : (defined('HERO_SILVER_TO_GOLD') ? max(1, (int)HERO_SILVER_TO_GOLD) : 25);

        $needGold = $minGoldNeeded - $curGold;
        $needSilver = $needGold * $rate;

        $heroRow = method_exists($database, 'query_return')
            ? $database->query_return("SELECT heroid, silver FROM " . TB_PREFIX . "hero WHERE uid = $uid ORDER BY silver DESC LIMIT 1")
            : [];

        if (empty($heroRow[0])) {
            return ['ok' => false, 'gold' => $curGold, 'converted_gold' => 0, 'spent_silver' => 0];
        }

        $heroSilver = (int)($heroRow[0]['silver'] ?? 0);
        if ($heroSilver < $needSilver) {
            return ['ok' => false, 'gold' => $curGold, 'converted_gold' => 0, 'spent_silver' => 0];
        }

        if (class_exists('HeroItems') && !empty($database->dblink)) {
            $heroItems = new HeroItems();
            $res = $heroItems->exchangeSilverToGold($uid, $needSilver);
            if ($res !== HeroItems::EXCHANGE_OK) {
                return ['ok' => false, 'gold' => $curGold, 'converted_gold' => 0, 'spent_silver' => 0];
            }
        } else {
            // Fallback for mock database environments without mysqli dblink
            $heroid = (int)($heroRow[0]['heroid'] ?? 0);
            $whereHero = $heroid > 0 ? "heroid = $heroid" : "uid = $uid";
            $database->query("UPDATE " . TB_PREFIX . "hero SET silver = silver - $needSilver WHERE $whereHero AND silver >= $needSilver");
            $database->query("UPDATE " . TB_PREFIX . "users SET gold = gold + $needGold WHERE id = $uid");
        }

        return [
            'ok' => true,
            'gold' => $curGold + $needGold,
            'converted_gold' => $needGold,
            'spent_silver' => $needSilver,
        ];
    }

    /**
     * Compute a valid NPC resource redistribution respecting warehouse/granary caps and total sum.
     *
     * @param array $current [wood, clay, iron, crop]
     * @param array $caps [maxstore, maxstore, maxstore, maxcrop]
     * @param array|null $targetCost Optional minimum target cost [w, c, i, cr]
     * @return array|null [newWood, newClay, newIron, newCrop] or null if trade is unnecessary/impossible
     */
    public static function distributeResourcesForNpc(array $current, array $caps, ?array $targetCost = null): ?array {
        $cur = [
            max(0, (int)floor((float)($current[0] ?? 0))),
            max(0, (int)floor((float)($current[1] ?? 0))),
            max(0, (int)floor((float)($current[2] ?? 0))),
            max(0, (int)floor((float)($current[3] ?? 0))),
        ];
        $cap = [
            max(1, (int)($caps[0] ?? 800)),
            max(1, (int)($caps[1] ?? 800)),
            max(1, (int)($caps[2] ?? 800)),
            max(1, (int)($caps[3] ?? 800)),
        ];

        $totalRes = $cur[0] + $cur[1] + $cur[2] + $cur[3];
        if ($totalRes <= 0) {
            return null;
        }

        if ($targetCost !== null) {
            $target = [
                max(0, (int)($targetCost[0] ?? 0)),
                max(0, (int)($targetCost[1] ?? 0)),
                max(0, (int)($targetCost[2] ?? 0)),
                max(0, (int)($targetCost[3] ?? 0)),
            ];

            // Already affordable without NPC trade
            if ($cur[0] >= $target[0] && $cur[1] >= $target[1] && $cur[2] >= $target[2] && $cur[3] >= $target[3]) {
                return null;
            }

            $targetSum = $target[0] + $target[1] + $target[2] + $target[3];
            if ($targetSum <= 0 || $targetSum > $totalRes) {
                return null;
            }

            for ($i = 0; $i < 4; $i++) {
                if ($target[$i] > $cap[$i]) {
                    return null;
                }
            }

            $dist = $target;
            $rem = $totalRes - $targetSum;
        } else {
            $dist = [0, 0, 0, 0];
            $rem = $totalRes;
        }

        while ($rem > 0) {
            $eligible = [];
            for ($i = 0; $i < 4; $i++) {
                if ($dist[$i] < $cap[$i]) {
                    $eligible[] = $i;
                }
            }
            if (empty($eligible)) {
                break;
            }
            $share = intdiv($rem, count($eligible));
            if ($share <= 0) {
                foreach ($eligible as $idx) {
                    if ($rem <= 0) {
                        break;
                    }
                    $dist[$idx]++;
                    $rem--;
                }
                break;
            }
            $distributed = 0;
            foreach ($eligible as $idx) {
                $add = min($share, $cap[$idx] - $dist[$idx]);
                $dist[$idx] += $add;
                $rem -= $add;
                $distributed += $add;
            }
            if ($distributed === 0) {
                break;
            }
        }

        // No effective change
        if ($dist[0] === $cur[0] && $dist[1] === $cur[1] && $dist[2] === $cur[2] && $dist[3] === $cur[3]) {
            return null;
        }

        return $dist;
    }

    /**
     * Attempt an NPC merchant trade (3 Gold) for a bot village to balance resources or meet a target cost.
     * Mirrors regular player rules: requires Marketplace lvl >= 1, non-WW village, and 3 Gold
     * (automatically exchanging hero silver to gold if gold < 3).
     *
     * @param array $bot Bot village row (updated in-place on success)
     * @param array|null $targetCost Optional required [wood, clay, iron, crop]
     * @param string $reason Log context
     * @return string|null Log message on trade, null otherwise
     */
    public static function tryNpcTrade(array &$bot, ?array $targetCost = null, string $reason = 'balance'): ?string {
        global $database;

        if (self::getConfig('BOT_AI_NPC_TRADE_ENABLED', true) === false) {
            return null;
        }

        $uid = (int)($bot['uid'] ?? $bot['id'] ?? 0);
        $wid = (int)($bot['wref'] ?? $bot['wid'] ?? 0);
        if ($uid <= 0 || $wid <= 0) {
            return null;
        }

        // Same prerequisite as regular users: Marketplace level >= 1 and not a WW village
        if (self::getBuildingLevel($wid, 17) < 1) {
            return null;
        }

        $fdata = method_exists($database, 'getResourceLevel') ? $database->getResourceLevel($wid, false) : [];
        if (is_array($fdata) && (int)($fdata['f99t'] ?? 0) === 40) {
            return null;
        }

        $vRes = method_exists($database, 'getVillageFields')
            ? $database->getVillageFields($wid, 'wood, clay, iron, crop, maxstore, maxcrop', false)
            : null;

        $curW = (int)floor((float)($vRes['wood'] ?? $bot['wood'] ?? 0));
        $curC = (int)floor((float)($vRes['clay'] ?? $bot['clay'] ?? 0));
        $curI = (int)floor((float)($vRes['iron'] ?? $bot['iron'] ?? 0));
        $curCr = (int)floor((float)($vRes['crop'] ?? $bot['crop'] ?? 0));
        $maxStore = max(800, (int)($vRes['maxstore'] ?? $bot['maxstore'] ?? 800));
        $maxCrop = max(800, (int)($vRes['maxcrop'] ?? $bot['maxcrop'] ?? 800));

        $current = [$curW, $curC, $curI, $curCr];
        $caps = [$maxStore, $maxStore, $maxStore, $maxCrop];
        $totalRes = $curW + $curC + $curI + $curCr;

        if ($targetCost !== null) {
            $targetSum = (int)($targetCost[0] ?? 0) + (int)($targetCost[1] ?? 0) + (int)($targetCost[2] ?? 0) + (int)($targetCost[3] ?? 0);
            $deficit = max(0, (int)($targetCost[0] ?? 0) - $curW)
                + max(0, (int)($targetCost[1] ?? 0) - $curC)
                + max(0, (int)($targetCost[2] ?? 0) - $curI)
                + max(0, (int)($targetCost[3] ?? 0) - $curCr);
            if ($targetSum < 350 || $deficit < 100) {
                return null; // Avoid burning 3 Gold on tiny early-game costs
            }
        } else {
            if ($totalRes < 2000) {
                return null;
            }
            $maxRes = max($current);
            $minRes = min($current);
            $nearCap = ($curW >= $maxStore * 0.85) || ($curC >= $maxStore * 0.85) || ($curI >= $maxStore * 0.85) || ($curCr >= $maxCrop * 0.85);
            $heavilySkewed = ($maxRes >= 1500 && ($minRes * 3) < $maxRes);
            if (!$nearCap && !$heavilySkewed) {
                return null;
            }
        }

        $dist = self::distributeResourcesForNpc($current, $caps, $targetCost);
        if ($dist === null) {
            return null;
        }

        // Ensure bot has 3 Gold (trade hero silver -> gold if needed)
        $goldResult = self::convertHeroSilverToGold($uid, 3);
        if (empty($goldResult['ok'])) {
            return null;
        }

        // Spend 3 Gold atomically
        if (method_exists($database, 'spendGold')) {
            if (!$database->spendGold($uid, 3, 'NPC merchant')) {
                return null;
            }
        } else {
            $database->query("UPDATE " . TB_PREFIX . "users SET gold = gold - 3 WHERE id = $uid AND gold >= 3");
        }

        // Apply redistributed resources
        if (method_exists($database, 'setVillageField')) {
            $database->setVillageField($wid, ['wood', 'clay', 'iron', 'crop'], $dist);
        } else {
            $database->query("UPDATE " . TB_PREFIX . "vdata SET wood = {$dist[0]}, clay = {$dist[1]}, iron = {$dist[2]}, crop = {$dist[3]} WHERE wref = $wid");
        }

        $bot['wood'] = $dist[0];
        $bot['clay'] = $dist[1];
        $bot['iron'] = $dist[2];
        $bot['crop'] = $dist[3];

        $silverNote = ($goldResult['converted_gold'] > 0)
            ? ", exchanged {$goldResult['spent_silver']} Silver -> +{$goldResult['converted_gold']} Gold"
            : "";

        return "NPC Trade ({$reason}): {$curW}/{$curC}/{$curI}/{$curCr} -> {$dist[0]}/{$dist[1]}/{$dist[2]}/{$dist[3]} (-3 Gold{$silverNote})";
    }

    /**
     * Retrieve building data array for a specific building type (GID) from Data/buidata.php.
     */
    public static function getBuildingData(int $type): ?array {
        $varName = 'bid' . $type;
        $data = $GLOBALS[$varName] ?? null;
        if (!is_array($data)) {
            global $$varName;
            $data = $$varName ?? null;
        }
        if (!is_array($data) && file_exists(__DIR__ . '/Data/buidata.php')) {
            require __DIR__ . '/Data/buidata.php';
            $data = $GLOBALS[$varName] ?? ($$varName ?? null);
        }
        return is_array($data) ? $data : null;
    }

    /**
     * Process progressive building construction for bot village.
     * 100% Natural mechanics matching real Travian players:
     * - Genuine resource costs from Data/buidata.php (no flat 40 caps).
     * - Builder queue limits via bdata:
     *   * Romans: 1 resource field (dorf1, slots 1-18) + 1 village building (dorf2, slots 19-40) concurrently.
     *   * Other tribes (Teutons, Gauls, Egyptians, Huns, Nusantara): 1 construction concurrently.
     * - Realistic construction duration calculated via getBuildingTime() (scales with Main Building & SPEED).
     * - Catapult vulnerability: Destroyed buildings must be re-queued level by level with full resources and time.
     */
    public static function processBuild(array $bot) {
        global $database;

        $wid = (int)$bot['wref'];
        $tribe = (int)$bot['tribe'];
        $pop = max(10, (int)($bot['pop'] ?? 0));
        $fdata = $database->getResourceLevel($wid, false);

        if (!$fdata) {
            return null;
        }

        $wallType = self::getTribeWallType($tribe);
        $dynamicScaling = defined('BOT_AI_DYNAMIC_SCALING') ? (bool)BOT_AI_DYNAMIC_SCALING : true;
        $maxFieldLvl = $dynamicScaling ? 10 : (defined('BOT_MAX_FIELD_LEVEL') ? (int)BOT_MAX_FIELD_LEVEL : 6);
        $maxBuildingLvl = (int)self::getConfig('BOT_AI_MAX_BUILDING_LEVEL', 15);
        $adminMaxPop = (int)self::getConfig('BOT_AI_MAX_POP', 800);
        $enableCavalry = defined('BOT_AI_ENABLE_CAVALRY') ? (bool)BOT_AI_ENABLE_CAVALRY : true;

        // Pacing pertumbuhan alami berdasarkan umur desa bot & server speed
        $vCreated = (int)($bot['created'] ?? 0);
        $villageAgeBase = ($vCreated > 0) ? $vCreated : (int)($bot['regtime'] ?? $bot['timestamp'] ?? time() - 86400);
        $ageSeconds = max(60, time() - $villageAgeBase);
        $speed = defined('SPEED') ? max(1, (float)SPEED) : 1.0;
        $effectiveAgeDays = ($ageSeconds / 86400.0) * sqrt($speed);

        // 1. Batas maksimal populasi berdasarkan umur & konfigurasi admin
        $basePopLimit = 25;
        $maxGrowthRange = max(100, $adminMaxPop - $basePopLimit);
        $maxPopByAge = (int)round($basePopLimit + min($maxGrowthRange, pow($effectiveAgeDays + 0.3, 1.15) * 28));

        // Auto-normalize overgrown bot village to natural building levels
        if ($pop > max($adminMaxPop, ($maxPopByAge * 1.5))) {
            self::rebalanceVillageBuildings($wid, $tribe, $effectiveAgeDays);
            return "Auto-normalized overgrown bot village buildings & population down to natural cap";
        }

        if ($pop >= $maxPopByAge || $pop >= $adminMaxPop) {
            return null; // Batas populasi wajar sesuai umur akun / admin cap tercapai
        }

        // 2. Batas level ladang berdasarkan umur (Hari 1: max lvl 2, Hari 2: max lvl 3-4, dst)
        $ageFieldCap = max(2, min(10, (int)floor(1.2 + ($effectiveAgeDays * 1.0))));
        $maxFieldLvl = min($maxFieldLvl, $ageFieldCap);

        // 3. Batas level gedung kota berdasarkan umur (Hari 1: max lvl 3, Hari 2: max lvl 4-5)
        $ageBuildingCap = max(2, min(20, (int)floor(2 + ($effectiveAgeDays * 1.2))));
        $maxBuildingLvl = min($maxBuildingLvl, $ageBuildingCap);

        // 4. Builder Queue Check (100% Alami):
        // Periksa antrean pekerjaan konstruksi aktif di tabel bdata
        $activeJobs = [];
        if (method_exists($database, 'query_return')) {
            $activeJobs = $database->query_return("SELECT id, field, type, level, timestamp, loopcon FROM " . TB_PREFIX . "bdata WHERE wid = $wid AND master = 0 ORDER BY timestamp ASC");
        }

        $romanQueue = ($tribe == 1 || (defined('ALLOW_ALL_TRIBE') && ALLOW_ALL_TRIBE));
        $activeDorf1 = 0;
        $activeDorf2 = 0;
        $busySlots = [];
        if (is_array($activeJobs)) {
            foreach ($activeJobs as $job) {
                $f = (int)($job['field'] ?? 0);
                $busySlots[$f] = true;
                if ($f <= 18) {
                    $activeDorf1++;
                } else {
                    $activeDorf2++;
                }
            }
        }

        // Kapasitas antrean tukang Travian:
        // - Romawi: 1 ladang SDA (slot 1-18) + 1 gedung kota (slot 19-40) bersamaan.
        // - Suku lain: maksimal 1 konstruksi aktif secara keseluruhan.
        $canBuildDorf1 = $romanQueue ? ($activeDorf1 < 1) : (($activeDorf1 + $activeDorf2) < 1);
        $canBuildDorf2 = $romanQueue ? ($activeDorf2 < 1) : (($activeDorf1 + $activeDorf2) < 1);

        if (!$canBuildDorf1 && !$canBuildDorf2) {
            return null; // Seluruh tukang bangunan sedang sibuk bekerja
        }

        // 5. Resource check awal: Jika desa bot baru saja dirampok dan sumber daya tiris (< 30), tunda konstruksi
        $vRes = method_exists($database, 'getVillageFields') ? $database->getVillageFields($wid, 'wood, clay, iron, crop, maxstore, maxcrop', false) : null;
        $curWood = (float)($vRes['wood'] ?? $bot['wood'] ?? 0);
        $curClay = (float)($vRes['clay'] ?? $bot['clay'] ?? 0);
        $curIron = (float)($vRes['iron'] ?? $bot['iron'] ?? 0);
        $curCrop = (float)($vRes['crop'] ?? $bot['crop'] ?? 0);
        if ($curWood < 30 || $curClay < 30 || $curIron < 30 || $curCrop < 20) {
            return null; // Sumber daya habis dijarah pemain, tunggu produksi pulih
        }

        // 5b. Prioritas Sumber Daya Penaklukan (Active Conquest Order Priority):
        // Jika ada target lock penaklukan dari admin, utamakan sumber daya untuk membuat Chief dan pasukan pengawal!
        $activeConquest = self::getConquestOrder($wid);
        if (!empty($activeConquest)) {
            $chiefUnit = self::getChiefUnit($tribe);
            if ($chiefUnit > 0) {
                $unitRow = $database->query_return("SELECT u{$chiefUnit} as c FROM " . TB_PREFIX . "units WHERE vref = $wid");
                $homeChiefs = (int)($unitRow[0]['c'] ?? 0);
                $trainRow = $database->query_return("SELECT SUM(amt) as queued FROM " . TB_PREFIX . "training WHERE vref = $wid AND unit = $chiefUnit");
                $queuedChiefs = (int)($trainRow[0]['queued'] ?? 0);

                // 1. Jika Chief belum ada di rumah dan belum dalam antrean pelatihan:
                if ($homeChiefs < 1 && $queuedChiefs < 1) {
                    $chiefName = self::getUnitName($chiefUnit);
                    return "Pembangunan ditunda sementara: Desa bot memprioritaskan seluruh sumber daya untuk melatih {$chiefName} (Misi Penaklukan Aktif)";
                }

                // 2. Jika Chief sudah ada/antre, tapi pasukan pengawal atau ketapel belum mencukupi target:
                $targetEscort = (int)($activeConquest['escort_count'] ?? 500);
                $targetCatapult = (int)($activeConquest['catapult_count'] ?? 25);
                $offensiveUnits = self::getOffensiveUnits($tribe, false);
                $settlerUnit = $tribe * 10;
                $unitsRow = $database->query_return("SELECT * FROM " . TB_PREFIX . "units WHERE vref = $wid LIMIT 1");
                $uRow = !empty($unitsRow[0]) ? $unitsRow[0] : [];
                $homeEscort = 0;
                foreach ($offensiveUnits as $uNum) {
                    if ($uNum === $chiefUnit || $uNum === $settlerUnit) continue;
                    $homeEscort += (int)($uRow['u' . $uNum] ?? 0);
                }
                $qEscort = (int)($database->query_return("
                    SELECT SUM(amt) as queued FROM " . TB_PREFIX . "training
                    WHERE vref = $wid AND unit IN (" . implode(',', $offensiveUnits) . ")
                ")[0]['queued'] ?? 0);
                $totalEscort = $homeEscort + $qEscort;

                $catUnit = self::getTribeUnits($tribe)['catapult'] ?? 0;
                $homeCat = $catUnit > 0 ? (int)($uRow['u' . $catUnit] ?? 0) : 0;
                $qCat = $catUnit > 0 ? (int)($database->query_return("SELECT SUM(amt) as queued FROM " . TB_PREFIX . "training WHERE vref = $wid AND unit = $catUnit")[0]['queued'] ?? 0) : 0;
                $totalCat = $homeCat + $qCat;

                if ($totalEscort < $targetEscort || ($targetCatapult > 0 && $totalCat < $targetCatapult)) {
                    // Jika sumber daya belum berlebih, tunda upgrade gedung non-militer agar dialirkan ke barak/bengkel
                    if ($curWood < 3000 || $curClay < 3000 || $curIron < 3000 || $curCrop < 2000) {
                        return "Pembangunan ditunda: Mengutamakan sumber daya untuk melatih pasukan rombongan penaklukan ({$totalEscort}/{$targetEscort} pengawal, {$totalCat}/{$targetCatapult} ketapel)";
                    }
                }
            }
        }

        // Infrastructure levels
        $mbLevel = (int)($fdata['f26'] ?? 0); // slot 26: Main Building (type 15)
        $whLevel = (int)($fdata['f25'] ?? 0); // slot 25: Warehouse (type 10)
        $grLevel = (int)($fdata['f28'] ?? 0); // slot 28: Granary (type 11)
        $rpLevel = (int)($fdata['f39'] ?? 0); // slot 39: Rally Point (type 16)
        $brLevel = (int)($fdata['f21'] ?? 0); // slot 21: Barracks (type 19)
        $wlLevel = (int)($fdata['f40'] ?? 0); // slot 40: Wall (type $wallType)
        $crLevel = (int)($fdata['f31'] ?? 0); // slot 31: Cranny (type 23)

        // Advanced buildings (dynamic scaling)
        $acLevel = (int)($fdata['f22'] ?? 0); // slot 22: Academy (type 22)
        $stLevel = (int)($fdata['f20'] ?? 0); // slot 20: Stable (type 20)
        $mpLevel = (int)($fdata['f27'] ?? 0); // slot 27: Marketplace (type 17)
        $rsLevel = (int)($fdata['f30'] ?? 0); // slot 30: Residence (type 25)
        $wsLevel = (int)($fdata['f23'] ?? 0); // slot 23: Workshop (type 21)
        $thLevel = (int)($fdata['f24'] ?? 0); // slot 24: Town Hall (type 24)
        $gmLevel = (int)($fdata['f29'] ?? 0); // slot 29: Grain Mill (type 8)
        $bkLevel = (int)($fdata['f32'] ?? 0); // slot 32: Bakery (type 9)
        $smLevel = (int)($fdata['f33'] ?? 0); // slot 33: Sawmill (type 5)
        $byLevel = (int)($fdata['f34'] ?? 0); // slot 34: Brickyard (type 6)
        $ifLevel = (int)($fdata['f35'] ?? 0); // slot 35: Iron Foundry (type 7)
        $bsLevel = (int)($fdata['f36'] ?? 0); // slot 36: Blacksmith (type 12)
        $trLevel = (int)($fdata['f37'] ?? 0); // slot 37: Treasury (type 27)
        $spLevel = ((int)($fdata['f38t'] ?? 0) === 51) ? (int)($fdata['f38'] ?? 0) : 0; // slot 38: Sanggar Paranormal (type 51, Nusantara)

        // Hospital (GID 46) / Big Hospital (GID 48 for tribes 8 & 9): check any existing slot or default to slot 19
        $hospGid = self::getHospitalGid($tribe);
        $hospName = ($hospGid === 48) ? 'Big Hospital' : 'Hospital';
        $hospSlot = 0;
        $hospLevel = 0;
        for ($si = 19; $si <= 40; $si++) {
            if ((int)($fdata['f' . $si . 't'] ?? 0) === $hospGid) {
                $hospSlot = $si;
                $hospLevel = (int)($fdata['f' . $si] ?? 0);
                break;
            }
        }
        if ($hospSlot === 0 && (int)($fdata['f19t'] ?? 0) === 0) {
            $hospSlot = 19;
        }

        // Find minimum level among resource fields (f1..f18)
        $minFieldLevel = 999;
        $lowestFields = [];
        for ($i = 1; $i <= 18; $i++) {
            $lvl = (int)($fdata['f' . $i] ?? 0);
            if ($lvl < $minFieldLevel) {
                $minFieldLevel = $lvl;
                $lowestFields = [$i];
            } elseif ($lvl === $minFieldLevel) {
                $lowestFields[] = $i;
            }
        }

        // Available lowest fields not currently under construction
        $freeLowest = array_values(array_filter($lowestFields, function($s) use ($busySlots) {
            return !isset($busySlots[$s]);
        }));

        $candidate = null;

        // Phase 1: Early-game foundational progression (lvl 1 baseline)
        if ($minFieldLevel < 1 && $canBuildDorf1 && !empty($freeLowest)) {
            $slot = $freeLowest[array_rand($freeLowest)];
            $type = (int)($fdata['f' . $slot . 't'] ?? 0);
            if ($type < 1) {
                $type = (($slot - 1) % 4) + 1;
            }
            $candidate = ['slot' => $slot, 'type' => $type, 'lvl' => 1, 'name' => "Resource field slot $slot"];
        } elseif ($mbLevel < 3 && $canBuildDorf2 && !isset($busySlots[26])) {
            $candidate = ['slot' => 26, 'type' => 15, 'lvl' => $mbLevel + 1, 'name' => 'Main Building'];
        } elseif ($whLevel < 1 && $canBuildDorf2 && !isset($busySlots[25])) {
            $candidate = ['slot' => 25, 'type' => 10, 'lvl' => 1, 'name' => 'Warehouse'];
        } elseif ($grLevel < 1 && $canBuildDorf2 && !isset($busySlots[28])) {
            $candidate = ['slot' => 28, 'type' => 11, 'lvl' => 1, 'name' => 'Granary'];
        } elseif ($rpLevel < 1 && $canBuildDorf2 && !isset($busySlots[39])) {
            $candidate = ['slot' => 39, 'type' => 16, 'lvl' => 1, 'name' => 'Rally Point'];
        } elseif ($brLevel < 1 && $canBuildDorf2 && !isset($busySlots[21])) {
            $candidate = ['slot' => 21, 'type' => 19, 'lvl' => 1, 'name' => 'Barracks'];
        } elseif ($wlLevel < 1 && $canBuildDorf2 && !isset($busySlots[40])) {
            $candidate = ['slot' => 40, 'type' => $wallType, 'lvl' => 1, 'name' => 'Wall'];
        } elseif ($crLevel < 1 && $canBuildDorf2 && !isset($busySlots[31])) {
            $candidate = ['slot' => 31, 'type' => 23, 'lvl' => 1, 'name' => 'Cranny'];
        }
        // Phase 2: Construct advanced buildings when prerequisites and age requirements are satisfied
        elseif ($canBuildDorf2 && $acLevel < 1 && $mbLevel >= 3 && $brLevel >= 2 && $effectiveAgeDays >= 1.5 && !isset($busySlots[22])) {
            $candidate = ['slot' => 22, 'type' => 22, 'lvl' => 1, 'name' => 'Academy'];
        } elseif ($canBuildDorf2 && $mpLevel < 1 && $mbLevel >= 3 && $whLevel >= 1 && $grLevel >= 1 && $effectiveAgeDays >= 1.0 && !isset($busySlots[27])) {
            $candidate = ['slot' => 27, 'type' => 17, 'lvl' => 1, 'name' => 'Marketplace'];
        } elseif ($canBuildDorf2 && $enableCavalry && $stLevel < 1 && $mbLevel >= 3 && ($acLevel >= 1 || $pop >= 80) && $effectiveAgeDays >= 2.5 && !isset($busySlots[20])) {
            $candidate = ['slot' => 20, 'type' => 20, 'lvl' => 1, 'name' => 'Stable'];
        } elseif ($canBuildDorf2 && $wsLevel < 1 && $mbLevel >= 5 && ($acLevel >= 2 || $pop >= 150) && $effectiveAgeDays >= 4.5 && !isset($busySlots[23])) {
            $candidate = ['slot' => 23, 'type' => 21, 'lvl' => 1, 'name' => 'Workshop'];
        } elseif ($canBuildDorf2 && $rsLevel < 1 && $mbLevel >= 5 && $effectiveAgeDays >= 2.5 && !isset($busySlots[30])) {
            $candidate = ['slot' => 30, 'type' => 25, 'lvl' => 1, 'name' => 'Residence'];
        } elseif ($canBuildDorf2 && $dynamicScaling && $gmLevel < 1 && $minFieldLevel >= 5 && $effectiveAgeDays >= 2.5 && !isset($busySlots[29])) {
            $candidate = ['slot' => 29, 'type' => 8, 'lvl' => 1, 'name' => 'Grain Mill'];
        } elseif ($canBuildDorf2 && $dynamicScaling && $bsLevel < 1 && $mbLevel >= 3 && $acLevel >= 1 && $effectiveAgeDays >= 2.0 && !isset($busySlots[36])) {
            $candidate = ['slot' => 36, 'type' => 12, 'lvl' => 1, 'name' => 'Blacksmith'];
        } elseif ($canBuildDorf2 && $dynamicScaling && $thLevel < 1 && $mbLevel >= 10 && $acLevel >= 10 && $effectiveAgeDays >= 4.5 && !isset($busySlots[24])) {
            $candidate = ['slot' => 24, 'type' => 24, 'lvl' => 1, 'name' => 'Town Hall'];
        } elseif ($canBuildDorf2 && $dynamicScaling && $smLevel < 1 && $minFieldLevel >= 10 && $mbLevel >= 5 && $effectiveAgeDays >= 5.0 && !isset($busySlots[33])) {
            $candidate = ['slot' => 33, 'type' => 5, 'lvl' => 1, 'name' => 'Sawmill'];
        } elseif ($canBuildDorf2 && $dynamicScaling && $byLevel < 1 && $minFieldLevel >= 10 && $mbLevel >= 5 && $effectiveAgeDays >= 5.0 && !isset($busySlots[34])) {
            $candidate = ['slot' => 34, 'type' => 6, 'lvl' => 1, 'name' => 'Brickyard'];
        } elseif ($canBuildDorf2 && $dynamicScaling && $ifLevel < 1 && $minFieldLevel >= 10 && $mbLevel >= 5 && $effectiveAgeDays >= 5.0 && !isset($busySlots[35])) {
            $candidate = ['slot' => 35, 'type' => 7, 'lvl' => 1, 'name' => 'Iron Foundry'];
        } elseif ($canBuildDorf2 && $dynamicScaling && $bkLevel < 1 && $minFieldLevel >= 10 && $gmLevel >= 5 && $mbLevel >= 5 && $effectiveAgeDays >= 6.0 && !isset($busySlots[32])) {
            $candidate = ['slot' => 32, 'type' => 9, 'lvl' => 1, 'name' => 'Bakery'];
        } elseif ($canBuildDorf2 && $dynamicScaling && $trLevel < 1 && $mbLevel >= 10 && $effectiveAgeDays >= 6.0 && !isset($busySlots[37])) {
            $candidate = ['slot' => 37, 'type' => 27, 'lvl' => 1, 'name' => 'Treasury'];
        } elseif ($canBuildDorf2 && $dynamicScaling && self::getConfig('BOT_AI_HOSPITAL_ENABLED', true) && $hospLevel < 1 && $hospSlot > 0 && $mbLevel >= 10 && $acLevel >= 15 && $effectiveAgeDays >= 5.0 && !isset($busySlots[$hospSlot])) {
            $candidate = ['slot' => $hospSlot, 'type' => $hospGid, 'lvl' => 1, 'name' => $hospName];
        }
        // Nusantara: Cranny upgrade to lvl 3 as prerequisite for Sanggar Paranormal
        elseif ($canBuildDorf2 && $tribe === 10 && $crLevel < 3 && $mbLevel >= 3 && !isset($busySlots[31])) {
            $targetLevel = $crLevel + 1;
            $candidate = [
                'slot' => 31,
                'type' => 23,
                'lvl' => $targetLevel,
                'name' => 'Cranny',
                'log' => "Upgraded Cranny (slot 31) to lvl $targetLevel (Prerequisite for Sanggar Paranormal)",
            ];
        }
        // Nusantara: Construct Sanggar Paranormal (GID 51) on slot 38 naturally
        elseif ($canBuildDorf2 && $tribe === 10 && self::getConfig('BOT_AI_PARANORMAL_ENABLED', true) && $spLevel < 1 && (int)($fdata['f38t'] ?? 0) === 0 && $mbLevel >= 3 && $crLevel >= 3 && $effectiveAgeDays >= 1.5 && !isset($busySlots[38])) {
            $candidate = [
                'slot' => 38,
                'type' => 51,
                'lvl' => 1,
                'name' => 'Sanggar Paranormal',
                'log' => "Constructed Sanggar Paranormal (slot 38) lvl 1",
            ];
        }
        // Phase 3: Progressive expansion (Resource Fields vs City Infrastructure)
        else {
            // Storage check: ensure Warehouse & Granary keep pace with resource fields
            $needsStorageUpgrade = false;
            if ($minFieldLevel >= 3 && $canBuildDorf2) {
                if ($whLevel < min($maxBuildingLvl, $minFieldLevel - 1) && !isset($busySlots[25])) {
                    $targetWH = $whLevel + 1;
                    $candidate = ['slot' => 25, 'type' => 10, 'lvl' => $targetWH, 'name' => 'Warehouse'];
                    $needsStorageUpgrade = true;
                } elseif ($grLevel < min($maxBuildingLvl, $minFieldLevel - 1) && !isset($busySlots[28])) {
                    $targetGR = $grLevel + 1;
                    $candidate = ['slot' => 28, 'type' => 11, 'lvl' => $targetGR, 'name' => 'Granary'];
                    $needsStorageUpgrade = true;
                }
            }

            if (!$needsStorageUpgrade) {
                // If fields below maxFieldLvl and roll succeeds, upgrade field
                $upgradeFieldChance = $dynamicScaling ? 55 : 65;
                if ($minFieldLevel < $maxFieldLvl && $canBuildDorf1 && !empty($freeLowest) && (!$canBuildDorf2 || rand(1, 100) <= $upgradeFieldChance)) {
                    $slot = $freeLowest[array_rand($freeLowest)];
                    $type = (int)($fdata['f' . $slot . 't'] ?? 0);
                    if ($type < 1) {
                        $type = (($slot - 1) % 4) + 1;
                    }
                    $curLvl = (int)($fdata['f' . $slot] ?? 0);
                    $targetLevel = $curLvl + 1;
                    $candidate = ['slot' => $slot, 'type' => $type, 'lvl' => $targetLevel, 'name' => "Resource field slot $slot"];
                } elseif ($canBuildDorf2) {
                    // Upgrade city buildings
                    $candidates = [];
                    if ($mbLevel < $maxBuildingLvl && !isset($busySlots[26])) $candidates[] = ['slot' => 26, 'type' => 15, 'lvl' => $mbLevel + 1, 'name' => 'Main Building'];
                    if ($brLevel < $maxBuildingLvl && !isset($busySlots[21])) $candidates[] = ['slot' => 21, 'type' => 19, 'lvl' => $brLevel + 1, 'name' => 'Barracks'];
                    if ($whLevel < $maxBuildingLvl && !isset($busySlots[25])) $candidates[] = ['slot' => 25, 'type' => 10, 'lvl' => $whLevel + 1, 'name' => 'Warehouse'];
                    if ($grLevel < $maxBuildingLvl && !isset($busySlots[28])) $candidates[] = ['slot' => 28, 'type' => 11, 'lvl' => $grLevel + 1, 'name' => 'Granary'];
                    if ($wlLevel < $maxBuildingLvl && !isset($busySlots[40])) $candidates[] = ['slot' => 40, 'type' => $wallType, 'lvl' => $wlLevel + 1, 'name' => 'Wall'];

                    // Rally Point progression (Lvl 5 for Teuton, Lvl 10 for others to meet Chief prerequisites)
                    $rpChiefReq = ($tribe === 2) ? 5 : 10;
                    if ($rpLevel < min($rpChiefReq, $maxBuildingLvl) && !isset($busySlots[39])) {
                        $candidates[] = ['slot' => 39, 'type' => 16, 'lvl' => $rpLevel + 1, 'name' => 'Rally Point'];
                        if (self::getConfig('BOT_AI_CONQUEST_ENABLED', true)) {
                            $candidates[] = ['slot' => 39, 'type' => 16, 'lvl' => $rpLevel + 1, 'name' => 'Rally Point'];
                        }
                    }

                    $crMax = $dynamicScaling ? 10 : 3;
                    if ($crLevel < $crMax && !isset($busySlots[31])) $candidates[] = ['slot' => 31, 'type' => 23, 'lvl' => $crLevel + 1, 'name' => 'Cranny'];

                    if ($dynamicScaling) {
                        if ($acLevel > 0 && $acLevel < min(20, $maxBuildingLvl) && !isset($busySlots[22])) {
                            $candidates[] = ['slot' => 22, 'type' => 22, 'lvl' => $acLevel + 1, 'name' => 'Academy'];
                            // Boost priority of Academy so bot naturally achieves level 20 for Chief research
                            if (self::getConfig('BOT_AI_CONQUEST_ENABLED', true)) {
                                $candidates[] = ['slot' => 22, 'type' => 22, 'lvl' => $acLevel + 1, 'name' => 'Academy'];
                            }
                        }
                        if ($stLevel > 0 && $stLevel < min(20, $maxBuildingLvl) && !isset($busySlots[20])) {
                            $candidates[] = ['slot' => 20, 'type' => 20, 'lvl' => $stLevel + 1, 'name' => 'Stable'];
                        }
                        if ($wsLevel > 0 && $wsLevel < min(20, $maxBuildingLvl) && !isset($busySlots[23])) {
                            $candidates[] = ['slot' => 23, 'type' => 21, 'lvl' => $wsLevel + 1, 'name' => 'Workshop'];
                        }
                        if ($mpLevel > 0 && $mpLevel < min(20, $maxBuildingLvl) && !isset($busySlots[27])) {
                            $candidates[] = ['slot' => 27, 'type' => 17, 'lvl' => $mpLevel + 1, 'name' => 'Marketplace'];
                        }
                        if ($rsLevel > 0 && $rsLevel < min(20, $maxBuildingLvl) && !isset($busySlots[30])) {
                            $candidates[] = ['slot' => 30, 'type' => 25, 'lvl' => $rsLevel + 1, 'name' => 'Residence'];
                            // Prioritize Residence up to level 10 if expansion enabled and age >= 2.5
                            // Only prioritize Residence for expansion if this village has not already expanded
                            $hasExp = !empty($bot['vdata']['exp1'] ?? $bot['exp1'] ?? 0);
                            if (!$hasExp && $rsLevel < 10 && self::getConfig('BOT_AI_EXPANSION_ENABLED', true) && $effectiveAgeDays >= 2.5) {
                                $candidates[] = ['slot' => 30, 'type' => 25, 'lvl' => $rsLevel + 1, 'name' => 'Residence'];
                                $candidates[] = ['slot' => 30, 'type' => 25, 'lvl' => $rsLevel + 1, 'name' => 'Residence'];
                            }
                        }
                        if ($thLevel > 0 && $thLevel < min(20, $maxBuildingLvl) && !isset($busySlots[24])) {
                            $candidates[] = ['slot' => 24, 'type' => 24, 'lvl' => $thLevel + 1, 'name' => 'Town Hall'];
                        }
                        if ($gmLevel > 0 && $gmLevel < min(5, $maxBuildingLvl) && !isset($busySlots[29])) {
                            $candidates[] = ['slot' => 29, 'type' => 8, 'lvl' => $gmLevel + 1, 'name' => 'Grain Mill'];
                        }
                        if ($bkLevel > 0 && $bkLevel < min(5, $maxBuildingLvl) && !isset($busySlots[32])) {
                            $candidates[] = ['slot' => 32, 'type' => 9, 'lvl' => $bkLevel + 1, 'name' => 'Bakery'];
                        }
                        if ($smLevel > 0 && $smLevel < min(5, $maxBuildingLvl) && !isset($busySlots[33])) {
                            $candidates[] = ['slot' => 33, 'type' => 5, 'lvl' => $smLevel + 1, 'name' => 'Sawmill'];
                        }
                        if ($byLevel > 0 && $byLevel < min(5, $maxBuildingLvl) && !isset($busySlots[34])) {
                            $candidates[] = ['slot' => 34, 'type' => 6, 'lvl' => $byLevel + 1, 'name' => 'Brickyard'];
                        }
                        if ($ifLevel > 0 && $ifLevel < min(5, $maxBuildingLvl) && !isset($busySlots[35])) {
                            $candidates[] = ['slot' => 35, 'type' => 7, 'lvl' => $ifLevel + 1, 'name' => 'Iron Foundry'];
                        }
                        if ($bsLevel > 0 && $bsLevel < min(20, $maxBuildingLvl) && !isset($busySlots[36])) {
                            $candidates[] = ['slot' => 36, 'type' => 12, 'lvl' => $bsLevel + 1, 'name' => 'Blacksmith'];
                        }
                        if ($trLevel > 0 && $trLevel < min(20, $maxBuildingLvl) && !isset($busySlots[37])) {
                            $candidates[] = ['slot' => 37, 'type' => 27, 'lvl' => $trLevel + 1, 'name' => 'Treasury'];
                        }
                        if ($tribe === 10 && self::getConfig('BOT_AI_PARANORMAL_ENABLED', true) && $spLevel > 0 && $spLevel < min(20, $maxBuildingLvl) && (int)($fdata['f38t'] ?? 0) === 51 && !isset($busySlots[38])) {
                            $candidates[] = ['slot' => 38, 'type' => 51, 'lvl' => $spLevel + 1, 'name' => 'Sanggar Paranormal'];
                        }
                        if (self::getConfig('BOT_AI_HOSPITAL_ENABLED', true) && $hospLevel > 0 && $hospSlot > 0 && $hospLevel < min(20, $maxBuildingLvl) && !isset($busySlots[$hospSlot])) {
                            $candidates[] = ['slot' => $hospSlot, 'type' => $hospGid, 'lvl' => $hospLevel + 1, 'name' => $hospName];
                            // Boost Hospital upgrade priority if wounded troops are waiting
                            if (method_exists($database, 'getWounded')) {
                                $wRow = $database->getWounded($wid);
                                if (!empty($wRow)) {
                                    $hasWounded = false;
                                    for ($wi = 1; $wi <= 100; $wi++) {
                                        if ((int)($wRow['u' . $wi] ?? 0) > 0) {
                                            $hasWounded = true;
                                            break;
                                        }
                                    }
                                    if ($hasWounded) {
                                        $candidates[] = ['slot' => $hospSlot, 'type' => $hospGid, 'lvl' => $hospLevel + 1, 'name' => $hospName];
                                    }
                                }
                            }
                        }
                    }

                    if (!empty($candidates)) {
                        $candidate = $candidates[array_rand($candidates)];
                    } elseif ($minFieldLevel < $maxFieldLvl && $canBuildDorf1 && !empty($freeLowest)) {
                        $slot = $freeLowest[array_rand($freeLowest)];
                        $type = (int)($fdata['f' . $slot . 't'] ?? 0);
                        if ($type < 1) {
                            $type = (($slot - 1) % 4) + 1;
                        }
                        $curLvl = (int)($fdata['f' . $slot] ?? 0);
                        $targetLevel = $curLvl + 1;
                        $candidate = ['slot' => $slot, 'type' => $type, 'lvl' => $targetLevel, 'name' => "Resource field slot $slot"];
                    }
                }
            }
        }

        if (!$candidate) {
            return null;
        }

        $slot = (int)$candidate['slot'];
        $type = (int)$candidate['type'];
        $targetLevel = (int)$candidate['lvl'];
        $name = $candidate['name'] ?? 'Building';

        // Ambil data biaya & waktu asli dari Data/buidata.php
        $bData = self::getBuildingData($type);
        $levelData = $bData[$targetLevel] ?? null;
        if (!$levelData) {
            return null; // Level maksimal tercapai atau data tidak valid
        }

        $wCost = (int)($levelData['wood'] ?? 0);
        $cCost = (int)($levelData['clay'] ?? 0);
        $iCost = (int)($levelData['iron'] ?? 0);
        $crCost = (int)($levelData['crop'] ?? 0);

        // Verifikasi apakah sumber daya desa bot benar-benar mencukupi (TIDAK ADA LAGI FLAT 40!)
        // Jika total SDA cukup tapi tidak seimbang, coba NPC Trade terlebih dahulu (seperti pemain asli)
        $npcTradeLog = null;
        if ($curWood < $wCost || $curClay < $cCost || $curIron < $iCost || $curCrop < $crCost) {
            $npcTradeLog = self::tryNpcTrade($bot, [$wCost, $cCost, $iCost, $crCost], "Build {$name} lvl {$targetLevel}");
            if ($npcTradeLog !== null) {
                $curWood = (float)$bot['wood'];
                $curClay = (float)$bot['clay'];
                $curIron = (float)$bot['iron'];
                $curCrop = (float)$bot['crop'];
            }
        }
        if ($curWood < $wCost || $curClay < $cCost || $curIron < $iCost || $curCrop < $crCost) {
            return null; // Menabung sumber daya secara alami sampai cukup
        }

        // Hitung durasi waktu pembangunan alami Travian (dipengaruhi Main Building & SPEED server)
        $curLvl = (int)($fdata['f' . $slot] ?? 0);
        $plus = max(1, $targetLevel - $curLvl);
        $duration = 0;
        if (method_exists($database, 'getBuildingTime')) {
            global $bid15, ${'bid' . $type};
            if (!isset($bid15) || !isset(${'bid' . $type})) {
                include_once __DIR__ . '/Data/buidata.php';
            }
            $duration = (int)$database->getBuildingTime($slot, $type, $plus, $wid, $fdata);
        }
        if ($duration <= 0) {
            $rawTime = (int)($levelData['time'] ?? 300);
            $duration = max(3, (int)round($rawTime / max(1, (float)$speed)));
        }

        // Kurangi sumber daya desa bot sebesar biaya ASLI
        if (method_exists($database, 'modifyResource')) {
            $database->modifyResource($wid, $wCost, $cCost, $iCost, $crCost, 0);
        }

        // Masukkan pekerjaan pembangunan ke antrean tukang bdata
        $finishTimestamp = time() + $duration;
        if (method_exists($database, 'addBuilding')) {
            $database->addBuilding($wid, $slot, $type, 0, $finishTimestamp, 0, $targetLevel);
        } else {
            // Fallback untuk mock database / lingkungan testing tanpa addBuilding
            $database->query("UPDATE " . TB_PREFIX . "fdata SET f{$slot} = $targetLevel, f{$slot}t = $type WHERE vref = $wid");
            if ($type == 10) {
                $cap = self::getStorageCapacity($targetLevel);
                $database->query("UPDATE " . TB_PREFIX . "vdata SET maxstore = $cap WHERE wref = $wid");
            } elseif ($type == 11) {
                $cap = self::getStorageCapacity($targetLevel);
                $database->query("UPDATE " . TB_PREFIX . "vdata SET maxcrop = $cap WHERE wref = $wid");
            }
            self::recountPop($wid);
        }

        if (!empty($candidate['log'])) {
            return $candidate['log'];
        }

        $durationStr = ($duration >= 60) ? round($duration / 60, 1) . 'm' : $duration . 's';
        if (strpos($name, 'Resource field') !== false) {
            return "Resource field slot $slot to lvl $targetLevel (Duration: {$durationStr}, Cost: W:{$wCost} C:{$cCost} I:{$iCost} Cr:{$crCost})";
        }
        if ($targetLevel == 1 && $curLvl == 0) {
            return "Constructed {$name} (slot $slot) lvl 1 (Duration: {$durationStr}, Cost: W:{$wCost} C:{$cCost} I:{$iCost} Cr:{$crCost})";
        }
        return "Upgraded {$name} (slot $slot) to lvl $targetLevel (Duration: {$durationStr}, Cost: W:{$wCost} C:{$cCost} I:{$iCost} Cr:{$crCost})";
    }

    /**
     * Process training of military units.
     * Supports dynamic scaling:
     * - Army cap scales with village population (e.g. pop * 1.8 up to 3000)
     * - Counts full army across all 10 unit columns and outgoing attacks
     * - Produces multi-tier units (advanced infantry & cavalry) when buildings allow
     * - Batch size scales proportionally with village size
     */
    /**
     * Helper to safely retrieve building level (GID) in village.
     */
    public static function getBuildingLevel(int $wid, int $gid, array $fdata = []): int {
        global $database;
        if (!empty($fdata)) {
            $maxLvl = 0;
            for ($i = 19; $i <= 40; $i++) {
                if ((int)($fdata['f' . $i . 't'] ?? 0) === $gid) {
                    $maxLvl = max($maxLvl, (int)($fdata['f' . $i] ?? 0));
                }
            }
            return $maxLvl;
        }
        if (method_exists($database, 'getFieldLevelInVillage')) {
            $lvl = (int)$database->getFieldLevelInVillage($wid, $gid, false);
            if ($lvl > 0) {
                return $lvl;
            }
        }
        if (method_exists($database, 'getResourceLevel')) {
            $fdata = $database->getResourceLevel($wid, false);
        }
        $maxLvl = 0;
        for ($i = 19; $i <= 40; $i++) {
            if ((int)($fdata['f' . $i . 't'] ?? 0) === $gid) {
                $maxLvl = max($maxLvl, (int)($fdata['f' . $i] ?? 0));
            }
        }
        return $maxLvl;
    }

    /**
     * Return the Hospital building GID for a tribe (48 Big Hospital for tribes 8 & 9, 46 Hospital otherwise).
     */
    public static function getHospitalGid(int $tribe): int {
        return in_array($tribe, [8, 9], true) ? 48 : 46;
    }

    /**
     * Automated Hospital utilization: heal wounded troops at 50% training cost
     * and discard excess low-value wounded troops when hospital is full at army cap.
     */
    public static function processHospital(array $bot): ?string {
        global $database, $bid46, $bid48;

        if (!self::getConfig('BOT_AI_HOSPITAL_ENABLED', true)) {
            return null;
        }

        $wid = (int)$bot['wref'];
        $tribe = (int)$bot['tribe'];
        $pop = max(10, (int)($bot['pop'] ?? 0));

        $hospital = self::getBuildingLevel($wid, 46);
        $bighospital = self::getBuildingLevel($wid, 48);
        if ($hospital <= 0 && $bighospital <= 0) {
            return null;
        }

        if (!method_exists($database, 'getWounded') || !method_exists($database, 'deductWounded') || !method_exists($database, 'healUnit')) {
            return null;
        }

        $wounded = $database->getWounded($wid);
        if (empty($wounded) || !is_array($wounded)) {
            return null;
        }

        @include_once __DIR__ . '/Data/unitdata.php';
        @include_once __DIR__ . '/Data/buidata.php';

        // Collect all wounded combat units with their resource value
        $woundedList = [];
        $storedWounded = 0;
        for ($u = 1; $u <= 100; $u++) {
            $amt = isset($wounded['u' . $u]) ? (int)$wounded['u' . $u] : 0;
            if ($amt <= 0) {
                continue;
            }
            $storedWounded += $amt;
            $uKey = 'u' . $u;
            if (!isset($GLOBALS[$uKey]) || !is_array($GLOBALS[$uKey])) {
                continue;
            }
            $uData = $GLOBALS[$uKey];
            $value = (int)($uData['wood'] ?? 0) + (int)($uData['clay'] ?? 0) + (int)($uData['iron'] ?? 0) + (int)($uData['crop'] ?? 0);
            $woundedList[] = [
                'unit' => $u,
                'amt' => $amt,
                'value' => $value,
                'data' => $uData,
            ];
        }

        if (empty($woundedList)) {
            return null;
        }

        // Prioritize highest-value units first for healing
        usort($woundedList, function($a, $b) {
            return $b['value'] <=> $a['value'];
        });

        // Active healing queue check
        $activeHealing = method_exists($database, 'getHealing') ? $database->getHealing($wid) : [];
        $activeHealRows = is_array($activeHealing) ? count($activeHealing) : 0;
        $healingTotal = 0;
        if (is_array($activeHealing)) {
            foreach ($activeHealing as $hRow) {
                $healingTotal += (int)($hRow['amt'] ?? 0);
            }
        }
        if ($activeHealRows >= 8) {
            return null; // Healing queue already busy
        }

        // Compute natural army cap (matching processTrain)
        $regTime = (int)($bot['regtime'] ?? $bot['timestamp'] ?? 0);
        if ($regTime <= 0) {
            $regTime = time() - 86400;
        }
        $ageSeconds = max(60, time() - $regTime);
        $speed = defined('SPEED') ? max(1, (float)SPEED) : 1.0;
        $effectiveAgeDays = ($ageSeconds / 86400.0) * sqrt($speed);
        $homeReserve = self::getHomeReserve($pop);
        $popFactor = (float)self::getConfig('BOT_AI_TROOP_POP_FACTOR', 1.25);
        $popArmyCap = max(8, (int)round($pop * $popFactor));
        $ageArmyCap = (int)round(50 + ($effectiveAgeDays * 120));
        $scaledMinCap = ($pop >= 200) ? (int)round($pop * min(1.0, $popFactor)) : 30;
        $ageArmyCap = max($scaledMinCap, $ageArmyCap);
        $adminMaxArmy = (int)self::getConfig('BOT_AI_MAX_ARMY', 2500);
        $maxTroops = max($homeReserve + 20, min($adminMaxArmy, min($ageArmyCap, $popArmyCap)));

        if ((bool)self::getConfig('BOT_AI_MASS_ARMY_FIRST', false)) {
            $massArmyMinTroops = max(50, (int)self::getConfig('BOT_AI_MASS_ARMY_MIN_TROOPS', 1000));
            $massArmyCap = $massArmyMinTroops + $homeReserve + 100;
            $maxTroops = max($maxTroops, min(max($adminMaxArmy, $massArmyCap), $massArmyCap));
        }

        $isBastionContender = self::isBastionContestingBot($bot);
        $isBastionDefender = (class_exists('Bastion') && Bastion::isEventActive() && Bastion::isFriendlyWithHolder((int)($bot['uid'] ?? $bot['id'] ?? 0), (int)($bot['alliance'] ?? 0)));
        if (($isBastionContender || $isBastionDefender) && self::getConfig('BOT_AI_BASTION_WAR_MOBILIZATION', true)) {
            $bastionTarget = self::getBastionTargetStrikeForce();
            $bastionArmyCap = max($bastionTarget + $homeReserve + 30, (int)round($pop * 2.5));
            $maxTroops = max($maxTroops, min($adminMaxArmy, $bastionArmyCap));
        }

        $activeConquest = self::getConquestOrder($wid);
        if (!empty($activeConquest)) {
            $conquestEscortTarget = (int)($activeConquest['escort_count'] ?? 500);
            $conquestCatTarget = (int)($activeConquest['catapult_count'] ?? 25);
            $conquestArmyCap = $conquestEscortTarget + $conquestCatTarget + $homeReserve + 20;
            $maxTroops = max($maxTroops, min($adminMaxArmy, $conquestArmyCap));
        }

        // Count total standing + marching + training + healing army
        $tribeUnits = self::getTribeUnits($tribe);
        $unitCols = array_map(function($u) { return 'u' . $u; }, $tribeUnits['all']);
        $resUnits = $database->query_return("SELECT " . implode(', ', $unitCols) . " FROM " . TB_PREFIX . "units WHERE vref = $wid");
        $atHomeTotal = 0;
        if (!empty($resUnits[0])) {
            foreach ($tribeUnits['all'] as $u) {
                $atHomeTotal += (int)($resUnits[0]['u' . $u] ?? 0);
            }
        }
        $resMarching = $database->query_return("
            SELECT SUM(a.t1 + a.t2 + a.t3 + a.t4 + a.t5 + a.t6 + a.t7 + a.t8 + a.t9 + a.t10) as marching
            FROM " . TB_PREFIX . "movement m
            JOIN " . TB_PREFIX . "attacks a ON m.ref = a.id
            WHERE m.from = $wid AND m.sort_type = 3 AND m.proc = 0
        ");
        $marchingTotal = (int)($resMarching[0]['marching'] ?? 0);
        $resQueued = $database->query_return("SELECT SUM(amt) as queued FROM " . TB_PREFIX . "training WHERE vref = $wid");
        $queuedTotal = (int)($resQueued[0]['queued'] ?? 0);

        $totalArmy = $atHomeTotal + $marchingTotal + $queuedTotal + $healingTotal;
        $headroom = $maxTroops - $totalArmy;

        $capacity = $bighospital > 0 ? $bighospital * 60 : $hospital * 30;
        if ($headroom <= 0) {
            // Army is at cap: if hospital is nearly full (>= 90%), discard lowest-value wounded to free space
            if ($capacity > 0 && $storedWounded >= (int)floor($capacity * 0.90)) {
                $lowest = end($woundedList);
                $discardAmt = min((int)$lowest['amt'], max(1, (int)ceil($capacity * 0.20)));
                $database->deductWounded($wid, (int)$lowest['unit'], $discardAmt);
                $uName = self::getUnitName((int)$lowest['unit']);
                return "Discarded {$discardAmt} wounded {$uName} to free full Hospital capacity ({$storedWounded}/{$capacity})";
            }
            return null;
        }

        // Update resource production to current timestamp
        if (method_exists($database, 'updateResField')) {
            $database->updateResField($wid);
        }

        $vRes = method_exists($database, 'getVillageFields') ? $database->getVillageFields($wid, 'wood, clay, iron, crop', false) : null;
        $curWood = (float)($vRes['wood'] ?? $bot['wood'] ?? 0);
        $curClay = (float)($vRes['clay'] ?? $bot['clay'] ?? 0);
        $curIron = (float)($vRes['iron'] ?? $bot['iron'] ?? 0);
        $curCrop = (float)($vRes['crop'] ?? $bot['crop'] ?? 0);

        // Resource reservations (matching processTrain)
        $resWood = $curWood;
        $resClay = $curClay;
        $resIron = $curIron;
        $resCrop = $curCrop;

        $settlerUnit = $tribe * 10;
        $unitRow = $database->query_return("SELECT u{$settlerUnit} as s FROM " . TB_PREFIX . "units WHERE vref = $wid");
        $homeSettlers = (int)($unitRow[0]['s'] ?? 0);
        if ($homeSettlers >= 3) {
            $resWood = max(0, $resWood - 750);
            $resClay = max(0, $resClay - 750);
            $resIron = max(0, $resIron - 750);
            $resCrop = max(0, $resCrop - 750);
        }

        $hasChiefReserve = false;
        if (!empty($activeConquest)) {
            $chiefUnit = self::getChiefUnit($tribe);
            if ($chiefUnit > 0) {
                $cRow = $database->query_return("SELECT u{$chiefUnit} as c FROM " . TB_PREFIX . "units WHERE vref = $wid");
                $homeChiefs = (int)($cRow[0]['c'] ?? 0);
                $tRow = $database->query_return("SELECT SUM(amt) as queued FROM " . TB_PREFIX . "training WHERE vref = $wid AND unit = $chiefUnit");
                $queuedChiefs = (int)($tRow[0]['queued'] ?? 0);
                if ($homeChiefs < 1 && $queuedChiefs < 1) {
                    $hasChiefReserve = true;
                    $uChief = $GLOBALS['u' . $chiefUnit] ?? [];
                    $resWood = max(0, $resWood - (int)($uChief['wood'] ?? 30000));
                    $resClay = max(0, $resClay - (int)($uChief['clay'] ?? 30000));
                    $resIron = max(0, $resIron - (int)($uChief['iron'] ?? 30000));
                    $resCrop = max(0, $resCrop - (int)($uChief['crop'] ?? 30000));
                }
            }
        }

        $attri = $bighospital > 0 ? (float)($bid48[$bighospital]['attri'] ?? 1.0) : (float)($bid46[$hospital]['attri'] ?? 1.0);
        $batchCap = ($pop >= 400) ? 60 : (($pop >= 200) ? 35 : 20);
        $npcTried = false;
        $healedLogs = [];
        $typesProcessed = 0;

        foreach ($woundedList as $entry) {
            if ($typesProcessed >= 3 || $activeHealRows >= 8 || $headroom <= 0) {
                break;
            }

            $unit = (int)$entry['unit'];
            $avail = (int)$entry['amt'];
            $uData = $entry['data'];
            $uw = (int)($uData['wood'] ?? 0);
            $uc = (int)($uData['clay'] ?? 0);
            $ui = (int)($uData['iron'] ?? 0);
            $ucr = (int)($uData['crop'] ?? 0);

            $cost1W = (int)ceil($uw / 2);
            $cost1C = (int)ceil($uc / 2);
            $cost1I = (int)ceil($ui / 2);
            $cost1Cr = (int)ceil($ucr / 2);

            $canAfford = min(
                $cost1W > 0 ? (int)floor($resWood / $cost1W) : 999,
                $cost1C > 0 ? (int)floor($resClay / $cost1C) : 999,
                $cost1I > 0 ? (int)floor($resIron / $cost1I) : 999,
                $cost1Cr > 0 ? (int)floor($resCrop / $cost1Cr) : 999
            );

            if ($canAfford < 1 && !$npcTried && !$hasChiefReserve) {
                $npcTried = true;
                $uName = self::getUnitName($unit);
                $npcLog = self::tryNpcTrade($bot, [$cost1W, $cost1C, $cost1I, $cost1Cr], "Heal {$uName}");
                if ($npcLog !== null) {
                    $curWood = (float)$bot['wood'];
                    $curClay = (float)$bot['clay'];
                    $curIron = (float)$bot['iron'];
                    $curCrop = (float)$bot['crop'];
                    $resWood = ($homeSettlers >= 3) ? max(0, $curWood - 750) : $curWood;
                    $resClay = ($homeSettlers >= 3) ? max(0, $curClay - 750) : $curClay;
                    $resIron = ($homeSettlers >= 3) ? max(0, $curIron - 750) : $curIron;
                    $resCrop = ($homeSettlers >= 3) ? max(0, $curCrop - 750) : $curCrop;
                    $canAfford = min(
                        $cost1W > 0 ? (int)floor($resWood / $cost1W) : 999,
                        $cost1C > 0 ? (int)floor($resClay / $cost1C) : 999,
                        $cost1I > 0 ? (int)floor($resIron / $cost1I) : 999,
                        $cost1Cr > 0 ? (int)floor($resCrop / $cost1Cr) : 999
                    );
                }
            }

            if ($canAfford < 1) {
                continue;
            }

            $healAmt = min($avail, $canAfford, $headroom, $batchCap);
            if ($healAmt <= 0) {
                continue;
            }

            $totalW = (int)ceil($uw * $healAmt / 2);
            $totalC = (int)ceil($uc * $healAmt / 2);
            $totalI = (int)ceil($ui * $healAmt / 2);
            $totalCr = (int)ceil($ucr * $healAmt / 2);

            if ($totalW > $resWood || $totalC > $resClay || $totalI > $resIron || $totalCr > $resCrop) {
                continue;
            }

            $each = (int)round(((int)($uData['time'] ?? 1200)) * $attri / $speed);
            if ($each < 1) {
                $each = 1;
            }

            if (method_exists($database, 'modifyResource')) {
                if (!$database->modifyResource($wid, $totalW, $totalC, $totalI, $totalCr, 0)) {
                    continue;
                }
            }

            $database->deductWounded($wid, $unit, $healAmt);
            $database->healUnit($wid, $unit, $healAmt, $each);

            $resWood -= $totalW;
            $resClay -= $totalC;
            $resIron -= $totalI;
            $resCrop -= $totalCr;
            $headroom -= $healAmt;
            $activeHealRows++;
            $typesProcessed++;

            $uName = self::getUnitName($unit);
            $healedLogs[] = "+{$healAmt} {$uName} ({$each}s/unit)";
        }

        if (empty($healedLogs)) {
            return null;
        }

        return "Healing queued in " . ($bighospital > 0 ? "Big Hospital" : "Hospital") . ": " . implode(', ', $healedLogs);
    }

    /**
     * Smart Veteran Rank promotion for bots:
     * - Runs AFTER build, expansion, hospital, and normal troop training.
     * - Keeps a 25% warehouse/granary safety buffer so growth is never stalled.
     * - Limits to max 2 queued promotions per village and 1 batch (10 units) per tick.
     * - Prioritizes the bot's largest combat unit stack (T2->T3 if Essence available, else T1->T2, else Normal->T1).
     */
    public static function processVeteran(array $bot): ?string {
        global $database, $technology;

        $uid   = (int)($bot['uid'] ?? 0);
        $wid   = (int)($bot['wid'] ?? 0);
        $tribe = (int)($bot['tribe'] ?? 1);
        if ($uid <= 0 || $wid <= 0 || $tribe <= 0 || $tribe === 4) {
            return null;
        }

        require_once __DIR__ . '/VeteranRank.php';
        VeteranRank::ensureTables();

        // Don't overcrowd the veteran queue (max 2 active entries per village)
        $queue = VeteranRank::getVillageQueue($wid);
        if (count($queue) >= 2) {
            return null;
        }

        $vInfo = $database->getVillage($wid);
        if (!$vInfo) {
            return null;
        }

        $maxStore = max(800, (float)($vInfo['maxstore'] ?? 800));
        $maxCrop  = max(800, (float)($vInfo['maxcrop'] ?? 800));
        $bufRes   = max(4000.0, $maxStore * 0.25);
        $bufCrop  = max(4000.0, $maxCrop * 0.25);

        $awood = (float)($vInfo['wood'] ?? 0);
        $aclay = (float)($vInfo['clay'] ?? 0);
        $airon = (float)($vInfo['iron'] ?? 0);
        $acrop = (float)($vInfo['crop'] ?? 0);

        // Quick exit if village doesn't even have buffer resources
        if ($awood < $bufRes || $aclay < $bufRes || $airon < $bufRes || $acrop < $bufCrop) {
            return null;
        }

        $eligible = VeteranRank::getEligibleUnitsForTribe($tribe);
        if (empty($eligible)) {
            return null;
        }

        $unitRow = $database->getUnit($wid, false);
        if (empty($unitRow)) {
            return null;
        }

        // Sort eligible units by total count descending (promote main army first)
        usort($eligible, function ($a, $b) use ($unitRow) {
            return (int)($unitRow['u' . $b] ?? 0) <=> (int)($unitRow['u' . $a] ?? 0);
        });

        $batchSize = VeteranRank::BATCH_SIZE;
        $essence = VeteranRank::getEssenceCount($uid);

        foreach ($eligible as $uId) {
            $totalCnt = (int)($unitRow['u' . $uId] ?? 0);
            if ($totalCnt < $batchSize * 2) {
                continue; // Need at least 20 units for 50% cap >= 10
            }

            $uClass = VeteranRank::getUnitClass($uId);

            // Try highest feasible tier first: T3 -> T2 -> T1
            for ($targetTier = 3; $targetTier >= 1; $targetTier--) {
                $fromTier = $targetTier - 1;
                $req = VeteranRank::checkBuildingRequirements($wid, $targetTier, $uClass);
                if (!$req['met']) {
                    continue;
                }

                $avail = VeteranRank::getAvailableSourceUnits($wid, $uId, $fromTier);
                if ($avail < $batchSize) {
                    continue;
                }

                $cost = VeteranRank::getPromotionCostAndTime($wid, $uId, $targetTier, $batchSize);
                if ($cost['essence'] > 0 && $essence < $cost['essence']) {
                    continue;
                }

                // Ensure 25% warehouse/granary safety buffer remains AFTER paying promotion cost
                if (
                    ($awood - $cost['wood']) < $bufRes ||
                    ($aclay - $cost['clay']) < $bufRes ||
                    ($airon - $cost['iron']) < $bufRes ||
                    ($acrop - $cost['crop']) < $bufCrop
                ) {
                    continue;
                }

                $res = VeteranRank::queuePromotion($uid, $wid, $uId, $targetTier, $batchSize);
                if (!empty($res['ok'])) {
                    $uName = is_object($technology) ? $technology->getUnitName($uId) : ('u' . $uId);
                    return "{$batchSize}x {$uName} -> Tier {$targetTier}";
                }
            }
        }

        return null;
    }

    /**
     * Automated troop training in barracks, stable, or workshop.
     * 100% Natural mechanics:
     * - Requires actual Barracks (GID 19), Stable (GID 20), or Workshop (GID 21).
     * - Queues troops into standard training table with realistic build times.
     * - Consumes genuine village resources based on unit cost from Data/unitdata.php.
     * - Incremental graduation via standard AutomationTraining::trainingComplete().
     */
    public static function processTrain(array $bot) {
        global $database;

        $wid = (int)$bot['wref'];
        $tribe = (int)$bot['tribe'];
        $pop = max(10, (int)$bot['pop']);

        // Check building levels using getBuildingLevel
        $brLevel = self::getBuildingLevel($wid, 19);
        if ($brLevel < 1) {
            return null; // Barracks not yet built
        }

        // Pacing pasukan alami berdasarkan umur akun bot & populasi
        $regTime = (int)($bot['regtime'] ?? $bot['timestamp'] ?? 0);
        if ($regTime <= 0) {
            $regTime = time() - 86400;
        }
        $ageSeconds = max(60, time() - $regTime);
        $speed = defined('SPEED') ? max(1, (float)SPEED) : 1.0;
        $effectiveAgeDays = ($ageSeconds / 86400.0) * sqrt($speed);

        // Hitung batas pertahanan garnisun rumah (Home Garrison Reserve)
        $homeReserve = self::getHomeReserve($pop);

        // Rasio pasukan realistis terhadap populasi (default 1.25x atau sesuai konfigurasi admin)
        $popFactor = (float)self::getConfig('BOT_AI_TROOP_POP_FACTOR', 1.25);
        $popArmyCap = max(8, (int)round($pop * $popFactor));

        // Batas maksimal pasukan berdasarkan umur bot & kematangan desa
        $ageArmyCap = (int)round(50 + ($effectiveAgeDays * 120));
        // Jika desa sudah berkembang (pop >= 200), jangan kerdilkan pasukan dengan age cap yang terlalu lambat
        $scaledMinCap = ($pop >= 200) ? (int)round($pop * min(1.0, $popFactor)) : 30;
        $ageArmyCap = max($scaledMinCap, $ageArmyCap);
        $maxTroops = min($ageArmyCap, $popArmyCap);
        // Pastikan batas maksimal pasukan mencukupi home reserve + surplus tempur, dibatasi BOT_AI_MAX_ARMY
        $adminMaxArmy = (int)self::getConfig('BOT_AI_MAX_ARMY', 2500);
        $maxTroops = max($homeReserve + 20, min($adminMaxArmy, $maxTroops));

        // Mode Himpun Pasukan Sebelum Serang (Anti-Misi Bunuh Diri):
        // Jika mode ini aktif, tingkatkan batas kapasitas pasukan desa agar bot tidak tertahan di batas populasi kecil,
        // sehingga bot leluasa menghimpun pasukan tempur hingga mencapai target minimal yang ditentukan admin.
        $massArmyFirst = (bool)self::getConfig('BOT_AI_MASS_ARMY_FIRST', false);
        $massArmyMinTroops = max(50, (int)self::getConfig('BOT_AI_MASS_ARMY_MIN_TROOPS', 1000));
        if ($massArmyFirst) {
            $massArmyCap = $massArmyMinTroops + $homeReserve + 100;
            $maxTroops = max($maxTroops, min(max($adminMaxArmy, $massArmyCap), $massArmyCap));
        }

        // Mode Mobilisasi Perang Benteng Kuno (Bastion War Mobilization):
        // Jika bot sedang bersiap merebut atau mempertahankan Benteng Kuno, tingkatkan batas pasukan desa
        // agar bot tidak mentok di batas populasi kecil (misal pop 100 mentok di 125 tentara).
        $isBastionContender = self::isBastionContestingBot($bot);
        $isBastionDefender = (class_exists('Bastion') && Bastion::isEventActive() && Bastion::isFriendlyWithHolder((int)($bot['uid'] ?? $bot['id'] ?? 0), (int)($bot['alliance'] ?? 0)));
        $bastionTarget = ($isBastionContender || $isBastionDefender) ? self::getBastionTargetStrikeForce() : 0;
        if (($isBastionContender || $isBastionDefender) && self::getConfig('BOT_AI_BASTION_WAR_MOBILIZATION', true)) {
            $bastionArmyCap = max($bastionTarget + $homeReserve + 30, (int)round($pop * 2.5));
            $maxTroops = max($maxTroops, min($adminMaxArmy, $bastionArmyCap));
        }

        // Mode Mobilisasi Penaklukan Desa (Admin Conquest Mobilization):
        // Jika ada target lock penaklukan aktif, tingkatkan batas pasukan desa agar bot leluasa
        // melatih seluruh pasukan pengawal (escort_count) dan ketapel (catapult_count) yang diperintahkan.
        $activeConquest = self::getConquestOrder($wid);
        if (!empty($activeConquest)) {
            $conquestEscortTarget = (int)($activeConquest['escort_count'] ?? 500);
            $conquestCatTarget = (int)($activeConquest['catapult_count'] ?? 25);
            $conquestArmyCap = $conquestEscortTarget + $conquestCatTarget + $homeReserve + 20;
            $maxTroops = max($maxTroops, min($adminMaxArmy, $conquestArmyCap));
        }

        $tribeUnits = self::getTribeUnits($tribe);

        // Sum standing army across all 10 unit columns for this tribe
        $unitCols = array_map(function($u) { return 'u' . $u; }, $tribeUnits['all']);
        $colsSql = implode(', ', $unitCols);
        $res = $database->query_return("SELECT {$colsSql} FROM " . TB_PREFIX . "units WHERE vref = $wid");

        $atHomeTotal = 0;
        if (!empty($res[0])) {
            foreach ($tribeUnits['all'] as $u) {
                $atHomeTotal += (int)($res[0]['u' . $u] ?? 0);
            }
        }

        // Units marching in outgoing attacks
        $resMarching = $database->query_return("
            SELECT SUM(a.t1 + a.t2 + a.t3 + a.t4 + a.t5 + a.t6 + a.t7 + a.t8 + a.t9 + a.t10) as marching
            FROM " . TB_PREFIX . "movement m
            JOIN " . TB_PREFIX . "attacks a ON m.ref = a.id
            WHERE m.from = $wid AND m.sort_type = 3 AND m.proc = 0
        ");
        $marchingTotal = (int)($resMarching[0]['marching'] ?? 0);

        // Units currently queued in training
        $resQueued = $database->query_return("
            SELECT SUM(amt) as queued
            FROM " . TB_PREFIX . "training
            WHERE vref = $wid
        ");
        $queuedTotal = (int)($resQueued[0]['queued'] ?? 0);

        $totalArmy = $atHomeTotal + $marchingTotal + $queuedTotal;

        // Auto-trimming dinonaktifkan agar pasukan bot tidak terpotong otomatis
        // if ($totalArmy > ($maxTroops * 1.5)) {
        //     self::trimVillageTroops($wid, $tribe, $maxTroops);
        //     return "Rebalanced troops: trimmed excess army from $totalArmy down to natural cap of $maxTroops";
        // }

        if ($totalArmy >= $maxTroops) {
            return null; // Batas pasukan wajar tercapai
        }

        // Mode Pemulihan Darurat, Mode Himpun Pasukan Benteng Kuno, atau Mode Himpun Pasukan Server
        $isEmergencyRecovery = ($totalArmy < $homeReserve);
        $isAmassingBastion = (($isBastionContender || $isBastionDefender) && $atHomeTotal < ($bastionTarget + $homeReserve) && self::getConfig('BOT_AI_BASTION_WAR_MOBILIZATION', true));
        $isAmassingTroops = ($massArmyFirst && $atHomeTotal < ($massArmyMinTroops + $homeReserve));

        // Batas antrean pelatihan di barak/stable:
        // Semakin maju desanya, semakin banyak antrean yang diizinkan agar barak/stable aktif berproduksi secara natural
        if ($isEmergencyRecovery || $isAmassingBastion || $isAmassingTroops) {
            $maxQueued = ($pop >= 400) ? 250 : max(80, min(150, $homeReserve * 2));
        } else {
            if ($pop >= 500 && $brLevel >= 8) {
                $maxQueued = 200;
            } elseif ($pop >= 300 && $brLevel >= 5) {
                $maxQueued = 120;
            } elseif ($pop >= 150 && $brLevel >= 3) {
                $maxQueued = 60;
            } else {
                $maxQueued = 25;
            }
        }
        if ($queuedTotal >= $maxQueued) {
            return null; // Antrean pelatihan masih penuh
        }

        // Pacing pelatihan:
        // 100% aktif saat pemulihan darurat, himpun pasukan Benteng Kuno, atau mode himpun pasukan;
        // Jaga agar antrean pelatihan tidak menganggur (idle) seperti pemain aktif
        if (!$isEmergencyRecovery && !$isAmassingBastion && !$isAmassingTroops) {
            $chance = ($pop >= 200 && $queuedTotal < 25) ? 90 : (($pop >= 100) ? 75 : 60);
            if (rand(1, 100) > $chance) {
                return null; // Menunggu tick berikutnya
            }
        }

        // Determine trainable unit types based on buildings, population, and bot age
        $acLevel = self::getBuildingLevel($wid, 22);
        $stLevel = self::getBuildingLevel($wid, 20);
        $wsLevel = self::getBuildingLevel($wid, 21);
        $enableCavalry = defined('BOT_AI_ENABLE_CAVALRY') ? (bool)BOT_AI_ENABLE_CAVALRY : true;

        // Hitung kekuatan pertahanan vs serangan saat ini di desa bot
        $offensiveUnits = self::getOffensiveUnits($tribe, false);
        $isBasicOffensive = in_array($tribeUnits['basic'], $offensiveUnits, true);
        $scoutU = $tribeUnits['scout'] ?? 0;
        $chiefU = self::getChiefUnit($tribe);
        $settlerU = $tribe * 10;
        $standingDef = 0;
        $standingOff = 0;
        foreach ($tribeUnits['all'] as $u) {
            $uCount = (int)($res[0]['u' . $u] ?? 0);
            if (in_array($u, $offensiveUnits, true)) {
                $standingOff += $uCount;
            } else {
                if ($u !== $scoutU && $u !== $settlerU && $u !== $chiefU) {
                    $standingDef += $uCount;
                }
            }
        }

        $trainCandidates = [];
        if ($tribe === 7) {
            // Suku Mesir (Egypt): Fokus Temple Guardian (63) untuk bertahan (bukan menyerang)
            // dan Royal Chariot (66) untuk menyerang & bertahan.
            // Armed Slave (61), Egyptian Fighter (62), dan Chariot (65) tidak dibuat.
            if ($isEmergencyRecovery) {
                $trainCandidates[63] = 80; // Temple Guardian (infanteri bertahan utama)
                if ($enableCavalry && $stLevel >= 1) {
                    $trainCandidates[66] = 20; // Royal Chariot (bisa bertahan dan menyerang)
                }
            } elseif ($isAmassingBastion || $isAmassingTroops) {
                if ($enableCavalry && $stLevel >= 1) {
                    $trainCandidates[66] = 65; // Royal Chariot (kavaleri serang & bertahan)
                    $trainCandidates[63] = 25; // Temple Guardian (infanteri bertahan)
                } else {
                    $trainCandidates[63] = 100;
                }
                if ($wsLevel >= 1) {
                    if (!empty($tribeUnits['ram'])) $trainCandidates[$tribeUnits['ram']] = 15;
                    if (!empty($tribeUnits['catapult'])) $trainCandidates[$tribeUnits['catapult']] = 15;
                }
            } elseif (!empty($activeConquest)) {
                $catUnit = $tribeUnits['catapult'] ?? 0;
                $curCat = $catUnit > 0 ? (int)($res[0]['u' . $catUnit] ?? 0) : 0;
                $targetCat = (int)($activeConquest['catapult_count'] ?? 25);

                if ($targetCat > 0 && $curCat < $targetCat && $wsLevel >= 1) {
                    $trainCandidates[$catUnit] = 85;
                }
                if ($enableCavalry && $stLevel >= 1) {
                    $trainCandidates[66] = 80; // Royal Chariot sebagai pengawal serang
                    $trainCandidates[63] = 20; // Temple Guardian untuk pertahanan desa
                } else {
                    $trainCandidates[63] = 100;
                }
            } else {
                // Mode Normal: Fokus Temple Guardian (bertahan) & Royal Chariot (serang + bertahan)
                $defenseSecure = ($standingDef >= $homeReserve);
                $trainCandidates[63] = $defenseSecure ? 35 : 65; // Temple Guardian
                if ($enableCavalry && $stLevel >= 1 && ($pop >= 50 || $effectiveAgeDays >= 0.8)) {
                    $trainCandidates[66] = $defenseSecure ? 65 : 35; // Royal Chariot
                }
                if ($wsLevel >= 1 && ($pop >= 100 || $effectiveAgeDays >= 2.0)) {
                    if (!empty($tribeUnits['ram'])) $trainCandidates[$tribeUnits['ram']] = 10;
                    if (!empty($tribeUnits['catapult']) && $wsLevel >= 2) $trainCandidates[$tribeUnits['catapult']] = 8;
                }
            }
        } elseif ($tribe === 6) {
            // Suku Hun: Fokus kavaleri saja (selain Scout Rider 52), tanpa infanteri (tanpa Hun Warrior 51).
            // Pasukan normal: Steppe Rider (54), pasukan final: Elite Rider (56).
            if ($isEmergencyRecovery) {
                if ($enableCavalry && $stLevel >= 1) {
                    $trainCandidates[54] = 80; // Steppe Rider
                    if ($stLevel >= 3) {
                        $trainCandidates[56] = 20; // Elite Rider
                    }
                }
            } elseif ($isAmassingBastion || $isAmassingTroops) {
                if ($enableCavalry && $stLevel >= 1) {
                    $trainCandidates[54] = 45; // Steppe Rider
                    if ($stLevel >= 3) {
                        $trainCandidates[56] = 55; // Elite Rider
                    }
                }
                if ($wsLevel >= 1) {
                    if (!empty($tribeUnits['ram'])) $trainCandidates[$tribeUnits['ram']] = 15;
                    if (!empty($tribeUnits['catapult'])) $trainCandidates[$tribeUnits['catapult']] = 15;
                }
            } elseif (!empty($activeConquest)) {
                $catUnit = $tribeUnits['catapult'] ?? 0;
                $curCat = $catUnit > 0 ? (int)($res[0]['u' . $catUnit] ?? 0) : 0;
                $targetCat = (int)($activeConquest['catapult_count'] ?? 25);

                if ($targetCat > 0 && $curCat < $targetCat && $wsLevel >= 1) {
                    $trainCandidates[$catUnit] = 85;
                }
                if ($enableCavalry && $stLevel >= 1) {
                    $trainCandidates[54] = 40; // Steppe Rider
                    if ($stLevel >= 3) {
                        $trainCandidates[56] = 60; // Elite Rider
                    }
                }
            } else {
                // Mode Normal: Fokus Steppe Rider (54) & Elite Rider (56) sebagai pasukan final
                if ($enableCavalry && $stLevel >= 1 && ($pop >= 50 || $effectiveAgeDays >= 0.8)) {
                    $hasElite = ($stLevel >= 3 && ($pop >= 100 || $effectiveAgeDays >= 1.5));
                    $trainCandidates[54] = $hasElite ? 45 : 100; // Steppe Rider
                    if ($hasElite) {
                        $trainCandidates[56] = 55; // Elite Rider
                    }
                }
                if ($wsLevel >= 1 && ($pop >= 100 || $effectiveAgeDays >= 2.0)) {
                    if (!empty($tribeUnits['ram'])) $trainCandidates[$tribeUnits['ram']] = 10;
                    if (!empty($tribeUnits['catapult']) && $wsLevel >= 2) $trainCandidates[$tribeUnits['catapult']] = 8;
                }
            }
        } elseif ($isEmergencyRecovery) {
            // Mode Darurat: Fokus prioritaskan pemulihan pertahanan desa
            if ($isBasicOffensive) {
                $trainCandidates[$tribeUnits['basic']] = 60;
                if (!empty($tribeUnits['inf_def'])) {
                    $trainCandidates[$tribeUnits['inf_def']] = 40;
                }
            } else {
                $trainCandidates[$tribeUnits['basic']] = 50;
                if (!empty($tribeUnits['inf_def'])) {
                    $trainCandidates[$tribeUnits['inf_def']] = 25;
                }
                if (!empty($tribeUnits['inf_adv'])) {
                    $trainCandidates[$tribeUnits['inf_adv']] = 25;
                }
            }
        } elseif ($isAmassingBastion || $isAmassingTroops) {
            // Mode Mobilisasi Benteng Kuno & Himpun Pasukan: Prioritaskan infanteri ofensif & senjata kepung
            $trainCandidates[$tribeUnits['basic']] = ($tribe === 2) ? 60 : 35;
            if (!empty($tribeUnits['inf_adv']) && ($acLevel >= 1 || $brLevel >= 2 || $pop >= 40)) {
                $trainCandidates[$tribeUnits['inf_adv']] = 50;
            }
            if ($enableCavalry && $stLevel >= 1) {
                if (!empty($tribeUnits['cav_heavy'])) $trainCandidates[$tribeUnits['cav_heavy']] = 35;
                elseif (!empty($tribeUnits['cav_light'])) $trainCandidates[$tribeUnits['cav_light']] = 30;
            }
            if ($wsLevel >= 1) {
                if (!empty($tribeUnits['ram'])) $trainCandidates[$tribeUnits['ram']] = 15;
                if (!empty($tribeUnits['catapult'])) $trainCandidates[$tribeUnits['catapult']] = 15;
            }
        } elseif (!empty($activeConquest)) {
            // Mode Mobilisasi Penaklukan Desa: Prioritaskan pasukan pengawal ofensif & ketapel
            $catUnit = $tribeUnits['catapult'] ?? 0;
            $curCat = $catUnit > 0 ? (int)($res[0]['u' . $catUnit] ?? 0) : 0;
            $targetCat = (int)($activeConquest['catapult_count'] ?? 25);

            if ($targetCat > 0 && $curCat < $targetCat && $wsLevel >= 1) {
                $trainCandidates[$catUnit] = 85;
            }

            $trainCandidates[$tribeUnits['basic']] = 50;
            if (!empty($tribeUnits['inf_adv']) && ($acLevel >= 1 || $brLevel >= 2 || $pop >= 40)) {
                $trainCandidates[$tribeUnits['inf_adv']] = 75;
            }
            if ($enableCavalry && $stLevel >= 1) {
                if (!empty($tribeUnits['cav_heavy'])) $trainCandidates[$tribeUnits['cav_heavy']] = 40;
                elseif (!empty($tribeUnits['cav_light'])) $trainCandidates[$tribeUnits['cav_light']] = 30;
            }
        } else {
            // Mode Normal: Seimbang & Agresif (Proporsi Serang 60% - 75% saat pertahanan rumah sudah aman)
            $defenseSecure = ($standingDef >= $homeReserve);

            // 1. Infanteri Dasar
            if ($isBasicOffensive) {
                // Untuk suku dengan unit dasar serang (Teuton Clubswinger, Hun, Viking, Nusantara):
                $trainCandidates[$tribeUnits['basic']] = $defenseSecure ? 45 : 35;
            } else {
                // Untuk suku dengan unit dasar defensif/hybrid (Gaul Phalanx, Romawi Legionnaire, Mesir, Spartan):
                $trainCandidates[$tribeUnits['basic']] = $defenseSecure ? 15 : 30;
            }

            // 2. Infanteri Bertahan Murni (Praetorian, Tombak, Ash Warden, Sentinel):
            if (!empty($tribeUnits['inf_def']) && ($brLevel >= 2 || $pop >= 40)) {
                $trainCandidates[$tribeUnits['inf_def']] = $defenseSecure ? 10 : 25;
            }

            // 3. Infanteri Serang Mahir (Pedang Galia, Imperian Romawi, Kapak Teuton, Khopesh, Homoioi, Pemanah Nusantara):
            // Syarat dibuat lebih wajar: Barak lvl 2 atau Akademi lvl 1 atau pop >= 40 atau umur >= 0.5 hari
            if (!empty($tribeUnits['inf_adv']) && ($acLevel >= 1 || $brLevel >= 2 || $pop >= 40 || $effectiveAgeDays >= 0.5)) {
                $trainCandidates[$tribeUnits['inf_adv']] = $defenseSecure ? 55 : 40;
            }

            // 4. Kavaleri: Terbuka jika memiliki Stable (lvl >= 1) dan pop >= 50 atau umur >= 0.8 hari
            if ($enableCavalry && $stLevel >= 1 && ($pop >= 50 || $effectiveAgeDays >= 0.8)) {
                if (!empty($tribeUnits['cav_light'])) $trainCandidates[$tribeUnits['cav_light']] = $defenseSecure ? 30 : 20;
                if (!empty($tribeUnits['cav_def']) && $stLevel >= 2) $trainCandidates[$tribeUnits['cav_def']] = 10;
                if (!empty($tribeUnits['cav_heavy']) && $stLevel >= 3 && ($pop >= 100 || $effectiveAgeDays >= 1.5)) {
                    $trainCandidates[$tribeUnits['cav_heavy']] = $defenseSecure ? 20 : 10;
                }
            }

            // 5. Senjata Pengepungan: Terbuka jika memiliki Workshop (lvl >= 1) dan pop >= 100 atau umur >= 2.0 hari
            if ($wsLevel >= 1 && ($pop >= 100 || $effectiveAgeDays >= 2.0)) {
                if (!empty($tribeUnits['ram'])) $trainCandidates[$tribeUnits['ram']] = 10;
                if (!empty($tribeUnits['catapult']) && $wsLevel >= 2) $trainCandidates[$tribeUnits['catapult']] = 8;
            }
        }

        // Unit Scout (Pengintai): Latih scout secara berkala jika syarat gedung terpenuhi
        $scoutUnit = $tribeUnits['scout'] ?? null;
        $isMountedScout = self::isMountedScout($tribe);
        $scoutEligible = false;
        if ($scoutUnit && self::getConfig('BOT_AI_SCOUT_ENABLED', true)) {
            if ($isMountedScout) {
                // Kavaleri intai: butuh Stable (lvl >= 1) dan Akademi (lvl >= 2 atau pop >= 80)
                $scoutEligible = ($stLevel >= 1 && ($acLevel >= 2 || $pop >= 80));
            } else {
                // Infanteri intai: butuh Barak (lvl >= 1) dan Akademi (lvl >= 1 atau pop >= 50)
                $scoutEligible = ($brLevel >= 1 && ($acLevel >= 1 || $pop >= 50));
            }

            if ($scoutEligible) {
                $standingScouts = (int)($res[0]['u' . $scoutUnit] ?? 0);
                $resQScout = $database->query_return("
                    SELECT SUM(amt) as queued
                    FROM " . TB_PREFIX . "training
                    WHERE vref = $wid AND (unit = $scoutUnit OR unit = " . ($scoutUnit + 1000) . ")
                ");
                $queuedScouts = (int)($resQScout[0]['queued'] ?? 0);
                $totalCurrentScouts = $standingScouts + $queuedScouts;
                $targetScouts = ($pop >= 500) ? 25 : (($pop >= 200) ? 12 : 5);

                if ($totalCurrentScouts < $targetScouts) {
                    // Bobot tinggi jika bot belum memiliki scout sama sekali untuk anti-spionase desa
                    $trainCandidates[$scoutUnit] = ($totalCurrentScouts < 3) ? 35 : 15;
                }
            }
        }

        if (empty($trainCandidates)) {
            return;
        }

        // Weighted random selection of unit to train
        $randRoll = rand(1, array_sum($trainCandidates));
        $cum = 0;
        $chosenUnit = $tribeUnits['basic'];
        foreach ($trainCandidates as $u => $weight) {
            $cum += $weight;
            if ($randRoll <= $cum) {
                $chosenUnit = $u;
                break;
            }
        }

        // Fetch unit cost and training time from Data/unitdata.php and Data/buidata.php
        global ${'u' . $chosenUnit}, $bid19, $bid20, $bid21;
        if (!isset(${'u' . $chosenUnit})) {
            include_once __DIR__ . '/Data/unitdata.php';
        }
        if (!isset($bid19) || !isset($bid20) || !isset($bid21)) {
            include_once __DIR__ . '/Data/buidata.php';
        }
        $uData = ${'u' . $chosenUnit} ?? null;
        if (!$uData) {
            return null;
        }

        $wCost = (int)($uData['wood'] ?? 100);
        $cCost = (int)($uData['clay'] ?? 100);
        $iCost = (int)($uData['iron'] ?? 100);
        $crCost = (int)($uData['crop'] ?? 100);
        $unitPop = (int)($uData['pop'] ?? 1);
        $baseTime = (int)($uData['time'] ?? 1200);

        // Update resource production to current timestamp
        if (method_exists($database, 'updateResField')) {
            $database->updateResField($wid);
        }

        // Cek ketersediaan sumber daya desa bot
        $vRes = method_exists($database, 'getVillageFields') ? $database->getVillageFields($wid, 'wood, clay, iron, crop', false) : null;
        $curWood = (float)($vRes['wood'] ?? $bot['wood'] ?? 0);
        $curClay = (float)($vRes['clay'] ?? $bot['clay'] ?? 0);
        $curIron = (float)($vRes['iron'] ?? $bot['iron'] ?? 0);
        $curCrop = (float)($vRes['crop'] ?? $bot['crop'] ?? 0);

        $canAffordWood = ($wCost > 0) ? (int)floor($curWood / $wCost) : 999;
        $canAffordClay = ($cCost > 0) ? (int)floor($curClay / $cCost) : 999;
        $canAffordIron = ($iCost > 0) ? (int)floor($curIron / $iCost) : 999;
        $canAffordCrop = ($crCost > 0) ? (int)floor($curCrop / $crCost) : 999;

        // Jika bot memiliki 3 pionir siap berangkat, cadangkan minimal 750 bekal agar tidak dihabiskan untuk melatih prajurit biasa
        $settlerUnit = $tribe * 10;
        $unitRow = $database->query_return("SELECT u{$settlerUnit} as s FROM " . TB_PREFIX . "units WHERE vref = $wid");
        $homeSettlers = (int)($unitRow[0]['s'] ?? 0);
        if ($homeSettlers >= 3) {
            $canAffordWood = ($wCost > 0) ? (int)floor(max(0, $curWood - 750) / $wCost) : 999;
            $canAffordClay = ($cCost > 0) ? (int)floor(max(0, $curClay - 750) / $cCost) : 999;
            $canAffordIron = ($iCost > 0) ? (int)floor(max(0, $curIron - 750) / $iCost) : 999;
            $canAffordCrop = ($crCost > 0) ? (int)floor(max(0, $curCrop - 750) / $crCost) : 999;
        }

        // Jika ada active conquest order dan Chief belum siap di rumah atau antrean,
        // cadangkan sumber daya agar TIDAK dihabiskan melatih prajurit biasa
        if (!empty($activeConquest)) {
            $chiefUnit = self::getChiefUnit($tribe);
            if ($chiefUnit > 0) {
                $unitRow = $database->query_return("SELECT u{$chiefUnit} as c FROM " . TB_PREFIX . "units WHERE vref = $wid");
                $homeChiefs = (int)($unitRow[0]['c'] ?? 0);
                $trainRow = $database->query_return("SELECT SUM(amt) as queued FROM " . TB_PREFIX . "training WHERE vref = $wid AND unit = $chiefUnit");
                $queuedChiefs = (int)($trainRow[0]['queued'] ?? 0);

                if ($homeChiefs < 1 && $queuedChiefs < 1) {
                    global ${'u' . $chiefUnit};
                    if (!isset(${'u' . $chiefUnit})) {
                        @include_once __DIR__ . '/Data/unitdata.php';
                    }
                    $uChief = ${'u' . $chiefUnit} ?? [];
                    $wChief = (int)($uChief['wood'] ?? 30000);
                    $cChief = (int)($uChief['clay'] ?? 30000);
                    $iChief = (int)($uChief['iron'] ?? 30000);
                    $crChief = (int)($uChief['crop'] ?? 30000);

                    $canAffordWood = ($wCost > 0) ? (int)floor(max(0, $curWood - $wChief) / $wCost) : 999;
                    $canAffordClay = ($cCost > 0) ? (int)floor(max(0, $curClay - $cChief) / $cCost) : 999;
                    $canAffordIron = ($iCost > 0) ? (int)floor(max(0, $curIron - $iChief) / $iCost) : 999;
                    $canAffordCrop = ($crCost > 0) ? (int)floor(max(0, $curCrop - $crChief) / $crCost) : 999;
                }
            }
        }

        $maxAffordable = min($canAffordWood, $canAffordClay, $canAffordIron, $canAffordCrop);

        if ($maxAffordable < 1 && !isset($wChief)) {
            $npcTrainLog = self::tryNpcTrade($bot, [$wCost, $cCost, $iCost, $crCost], "Train unit {$chosenUnit}");
            if ($npcTrainLog !== null) {
                $curWood = (float)$bot['wood'];
                $curClay = (float)$bot['clay'];
                $curIron = (float)$bot['iron'];
                $curCrop = (float)$bot['crop'];
                $canAffordWood = ($wCost > 0) ? (int)floor($curWood / $wCost) : 999;
                $canAffordClay = ($cCost > 0) ? (int)floor($curClay / $cCost) : 999;
                $canAffordIron = ($iCost > 0) ? (int)floor($curIron / $iCost) : 999;
                $canAffordCrop = ($crCost > 0) ? (int)floor($curCrop / $crCost) : 999;
                $maxAffordable = min($canAffordWood, $canAffordClay, $canAffordIron, $canAffordCrop);
            }
        }

        if ($maxAffordable < 1) {
            return null; // Sumber daya belum cukup, bot harus menunggu produksi lapangan (seperti pemain asli)
        }

        // Batch size natural sesuai kapasitas desa dan level gedung barak/kandang
        if ($scoutUnit && $chosenUnit === $scoutUnit) {
            $batchSize = ($pop >= 400) ? rand(3, 8) : rand(1, 3);
        } elseif ($isEmergencyRecovery) {
            $batchSize = ($pop >= 400) ? rand(15, 30) : rand(6, 15);
        } elseif (!empty($activeConquest)) {
            $batchSize = ($pop >= 400) ? rand(20, 35) : (($pop >= 200) ? rand(10, 20) : rand(5, 12));
        } elseif ($isAmassingTroops) {
            $batchSize = ($pop >= 400) ? rand(25, 50) : (($pop >= 200) ? rand(15, 30) : rand(10, 20));
        } else {
            if ($pop >= 500 && $brLevel >= 12) {
                $batchSize = rand(15, 35);
            } elseif ($pop >= 300 && $brLevel >= 6) {
                $batchSize = rand(10, 20);
            } elseif ($pop >= 150 && $brLevel >= 3) {
                $batchSize = rand(5, 12);
            } else {
                $batchSize = rand(2, 6);
            }
        }
        $trainCount = min($batchSize, $maxAffordable, $maxTroops - $totalArmy);
        if ($trainCount <= 0) {
            return null;
        }

        // Deduct genuine village resources
        $totalW = $wCost * $trainCount;
        $totalC = $cCost * $trainCount;
        $totalI = $iCost * $trainCount;
        $totalCr = $crCost * $trainCount;
        if (method_exists($database, 'modifyResource')) {
            $database->modifyResource($wid, $totalW, $totalC, $totalI, $totalCr, 0);
        }

        // Calculate natural training duration per unit ($eachTime) based on building level
        $bLevel = 1;
        $attri = 100;

        if (in_array($chosenUnit, [4, 5, 6, 15, 16, 23, 24, 25, 26, 35, 36, 45, 46, 52, 53, 54, 55, 56, 64, 65, 66, 75, 76, 85, 86, 94, 95, 96])) {
            $bLevel = max(1, $stLevel);
            $attri = (float)($bid20[$bLevel]['attri'] ?? 100);
        } elseif (in_array($chosenUnit, [7, 8, 17, 18, 27, 28, 37, 38, 47, 48, 57, 58, 67, 68, 77, 78, 87, 88, 97, 98])) {
            $bLevel = max(1, $wsLevel);
            $attri = (float)($bid21[$bLevel]['attri'] ?? 100);
        } else {
            $bLevel = max(1, $brLevel);
            $attri = (float)($bid19[$bLevel]['attri'] ?? 100);
        }

        $eachTime = max(3, (int)round(($attri / 100) * $baseTime / $speed));

        // Enqueue into standard training table
        global $technology, $village;
        if (empty($technology)) {
            require_once __DIR__ . '/Technology.php';
            $technology = new Technology();
        }
        $savedWid = $village->wid ?? null;
        if (empty($village)) {
            $village = (object)['wid' => $wid];
        } else {
            $village->wid = $wid;
        }

        $database->trainUnit($wid, $chosenUnit, $trainCount, $unitPop, $eachTime, 0);

        if ($savedWid !== null) {
            $village->wid = $savedWid;
        }

        $uName = self::getUnitName($chosenUnit);
        return "Queued +$trainCount $uName into training queue (duration: {$eachTime}s each, Cost: {$totalW}w, {$totalC}c, {$totalI}i, {$totalCr}cr, Total army: " . ($totalArmy + $trainCount) . "/$maxTroops)";
    }

    /**
     * Trim excess troops in a bot village down to a target natural garrison size.
     */
    /**
     * Trim excess troops in a bot village down to a target natural garrison size.
     * Guarantees that only basic infantry is kept, zeroing out premature cavalry, siege, and high-tier units.
     */
    public static function trimVillageTroops(int $wid, int $tribe, int $targetTotal = 25): int {
        global $database;
        $tribeUnits = self::getTribeUnits($tribe);
        $unitCols = array_map(function($u) { return 'u' . $u; }, $tribeUnits['all']);
        $colsSql = implode(', ', $unitCols);
        $res = $database->query_return("SELECT {$colsSql} FROM " . TB_PREFIX . "units WHERE vref = $wid");
        if (empty($res[0])) return 0;

        $row = $res[0];
        $currentTotal = 0;
        foreach ($tribeUnits['all'] as $u) {
            $currentTotal += (int)($row['u' . $u] ?? 0);
        }

        $chiefU = self::getChiefUnit($tribe);
        $settlerU = $tribe * 10;

        // Check whether this village has already expanded
        $vFields = method_exists($database, 'getVillageFields') ? $database->getVillageFields($wid, 'exp1, exp2, exp3', false) : null;
        $hasExpanded = !empty($vFields['exp1']) && (int)$vFields['exp1'] > 0;
        $settlerCount = (int)($row['u' . $settlerU] ?? 0);
        $chiefCount = (int)($row['u' . $chiefU] ?? 0);

        // Conditions requiring trim:
        // 1. Army exceeds targetTotal
        // 2. Village already expanded but still has settlers (must be 0)
        // 3. Unexpanded village has > 3 settlers (must be capped at max 3)
        // 4. Chiefs exceed 3 (must be capped at max 3)
        $needsSettlerTrim = ($hasExpanded && $settlerCount > 0) || (!$hasExpanded && $settlerCount > 3);
        $needsChiefTrim = ($chiefCount > 3);

        if ($currentTotal <= $targetTotal && !$needsSettlerTrim && !$needsChiefTrim) {
            return 0;
        }

        // Proportional trimming: scales down existing unit types proportionally
        // so the army retains its balanced composition (defenders, attackers, scouts)
        // Chiefs and Settlers are capped: settlers = 0 if expanded, max 3 if not; chiefs = max 3
        $ratio = ($currentTotal > 0) ? (float)$targetTotal / (float)$currentTotal : 1.0;
        $updates = [];
        $newTotal = 0;
        $unitCounts = [];

        foreach ($tribeUnits['all'] as $u) {
            $cnt = (int)($row['u' . $u] ?? 0);
            if ($u === $settlerU) {
                // Settler cap: max 3 per village. If already expanded, obsolete settlers are zeroed
                $cappedSettlers = $hasExpanded ? 0 : min(3, $cnt);
                $unitCounts[$u] = $cappedSettlers;
                $newTotal += $cappedSettlers;
                continue;
            }
            if ($u === $chiefU) {
                // Chief cap: strictly preserve existing chiefs, max 3
                $cappedChiefs = min(3, $cnt);
                $unitCounts[$u] = $cappedChiefs;
                $newTotal += $cappedChiefs;
                continue;
            }
            if ($cnt > 0) {
                $scaled = (int)floor($cnt * $ratio);
                $unitCounts[$u] = $scaled;
                $newTotal += $scaled;
            } else {
                $unitCounts[$u] = 0;
            }
        }

        // Distribute any remainder to basic unit
        $diff = $targetTotal - $newTotal;
        $basicUnit = $tribeUnits['basic'];
        if ($diff > 0) {
            $unitCounts[$basicUnit] = ($unitCounts[$basicUnit] ?? 0) + $diff;
        }

        foreach ($unitCounts as $u => $cnt) {
            $updates[] = "u{$u} = $cnt";
        }
        $database->query("UPDATE " . TB_PREFIX . "units SET " . implode(', ', $updates) . " WHERE vref = $wid");
        if (method_exists($database, 'addStarvationData')) {
            $database->addStarvationData($wid);
        }
        return max(0, $currentTotal - $targetTotal);
    }

    /**
     * Helper to rebalance a bot village's resource fields, city buildings, and queues to natural age limits.
     * Also clears pending building, training, and research queues so the village does not jump back up on the next tick.
     */
    public static function rebalanceVillageBuildings(int $wid, int $tribe, float $effectiveAgeDays = 1.0): int {
        global $database;

        // Natural resource field level (Day 1 = max lvl 2, Day 2 = max lvl 3, Day 3 = max lvl 4)
        if ($effectiveAgeDays <= 1.0) {
            $fieldLvl = 2;
        } elseif ($effectiveAgeDays <= 2.0) {
            $fieldLvl = 3;
        } elseif ($effectiveAgeDays <= 3.0) {
            $fieldLvl = 4;
        } else {
            $fieldLvl = max(2, min(10, (int)floor(1.0 + ($effectiveAgeDays * 1.0))));
        }

        // Natural city infrastructure levels
        $mbLvl = max(1, min(20, (int)floor(2 + ($effectiveAgeDays * 1.2)))); // Day 1 = 3, Day 2 = 4
        $whLvl = max(1, min(20, (int)floor(1 + ($effectiveAgeDays * 0.8)))); // Day 1 = 1, Day 2 = 2
        $grLvl = max(1, min(20, (int)floor(1 + ($effectiveAgeDays * 0.8)))); // Day 1 = 1, Day 2 = 2
        $brLvl = max(1, min(20, (int)floor(1 + ($effectiveAgeDays * 0.9)))); // Day 1 = 1, Day 2 = 2
        $wlLvl = max(1, min(20, (int)floor(1 + ($effectiveAgeDays * 0.8)))); // Day 1 = 1, Day 2 = 2
        $crLvl = max(1, min(10, (int)floor(1 + ($effectiveAgeDays * 0.7)))); // Day 1 = 1, Day 2 = 2
        $wallType = self::getTribeWallType($tribe);

        // Advanced buildings (unlocked only after maturity)
        $acLvl = ($effectiveAgeDays >= 1.5) ? max(1, min(20, (int)floor(($effectiveAgeDays - 1.0) * 1.8))) : 0;
        $mpLvl = ($effectiveAgeDays >= 1.2) ? max(1, min(20, (int)floor($effectiveAgeDays * 0.8))) : 0;
        $stLvl = ($effectiveAgeDays >= 2.5) ? max(1, min(20, (int)floor(($effectiveAgeDays - 2.0) * 1.2))) : 0;
        $wsLvl = ($effectiveAgeDays >= 4.5) ? max(1, min(20, (int)floor(($effectiveAgeDays - 4.0) * 1.0))) : 0;
        $rsLvl = ($effectiveAgeDays >= 3.0) ? max(1, min(20, (int)floor(($effectiveAgeDays - 2.5) * 1.5))) : 0;
        $spLvl = ($tribe === 10 && $effectiveAgeDays >= 1.5) ? max(1, min(20, (int)floor(($effectiveAgeDays - 1.0) * 1.0))) : 0;
        $hospGid = self::getHospitalGid($tribe);
        $hospLvl = ($mbLvl >= 10 && $acLvl >= 15) ? max(1, min(20, (int)floor(($acLvl - 14) * 1.5))) : 0;
        $rpLvl = ($effectiveAgeDays >= 2.0) ? max(1, min(10, (int)floor(($effectiveAgeDays - 1.0) * 1.5))) : 1;

        // Build full SQL update for fdata
        $setParts = [];
        for ($fi = 1; $fi <= 18; $fi++) {
            $setParts[] = "f{$fi} = $fieldLvl";
        }

        // Core city slots
        $setParts[] = "f26 = $mbLvl, f26t = 15"; // Main Building
        $setParts[] = "f25 = $whLvl, f25t = 10"; // Warehouse
        $setParts[] = "f28 = $grLvl, f28t = 11"; // Granary
        $setParts[] = "f39 = $rpLvl, f39t = 16"; // Rally Point
        $setParts[] = "f21 = $brLvl, f21t = 19"; // Barracks
        $setParts[] = "f40 = $wlLvl, f40t = $wallType"; // Wall
        $setParts[] = "f31 = $crLvl, f31t = 23"; // Cranny

        // Advanced buildings (reset to 0 if age not reached)
        $setParts[] = $acLvl > 0 ? "f22 = $acLvl, f22t = 22" : "f22 = 0, f22t = 0";
        $setParts[] = $mpLvl > 0 ? "f27 = $mpLvl, f27t = 17" : "f27 = 0, f27t = 0";
        $setParts[] = $stLvl > 0 ? "f20 = $stLvl, f20t = 20" : "f20 = 0, f20t = 0";
        $setParts[] = $wsLvl > 0 ? "f23 = $wsLvl, f23t = 21" : "f23 = 0, f23t = 0";
        $setParts[] = $rsLvl > 0 ? "f30 = $rsLvl, f30t = 25" : "f30 = 0, f30t = 0";

        // Sanggar Paranormal (slot 38, Nusantara tribe only)
        if ($tribe === 10 && $spLvl > 0) {
            $setParts[] = "f38 = $spLvl, f38t = 51";
        }

        // Hospital / Big Hospital (slot 19)
        if ($hospLvl > 0) {
            $setParts[] = "f19 = $hospLvl, f19t = $hospGid";
        }

        // Clear unused / unbuilt slots: f19, f24, f29, f32..f38
        $unusedSlots = [24, 29, 32, 33, 34, 35, 36, 37];
        if ($hospLvl <= 0) {
            $unusedSlots[] = 19;
        }
        if (!($tribe === 10 && $spLvl > 0)) {
            $unusedSlots[] = 38;
        }
        foreach ($unusedSlots as $us) {
            $setParts[] = "f{$us} = 0, f{$us}t = 0";
        }

        // Normalize astral spirits to building capacity
        if ($tribe === 10 && class_exists('Paranormal')) {
            Paranormal::ensureTableExists();
            if ($spLvl <= 0) {
                $database->query("UPDATE " . TB_PREFIX . "paranormal SET pocong = 0, kuntilanak = 0, genderuwo = 0 WHERE vref = $wid");
            } else {
                $maxCap = Paranormal::getMaxCapacity($spLvl);
                $spirits = Paranormal::getVillageSpirits($wid);
                $used = Paranormal::getUsedSlots($spirits);
                if ($used > $maxCap) {
                    $ratio = $maxCap / max(1, $used);
                    $newP = (int)floor((int)($spirits['pocong'] ?? 0) * $ratio);
                    $newK = (int)floor((int)($spirits['kuntilanak'] ?? 0) * $ratio);
                    $newG = (int)floor((int)($spirits['genderuwo'] ?? 0) * $ratio);
                    $database->query("UPDATE " . TB_PREFIX . "paranormal SET pocong = $newP, kuntilanak = $newK, genderuwo = $newG WHERE vref = $wid");
                }
            }
        }

        $database->query("UPDATE " . TB_PREFIX . "fdata SET " . implode(', ', $setParts) . " WHERE vref = $wid");

        // Clear pending building, training, research, and demolition queues
        $database->query("DELETE FROM " . TB_PREFIX . "bdata WHERE wid = $wid");
        $database->query("DELETE FROM " . TB_PREFIX . "training WHERE vref = $wid");
        $database->query("DELETE FROM " . TB_PREFIX . "research WHERE vref = $wid");
        $database->query("DELETE FROM " . TB_PREFIX . "demolition WHERE vref = $wid");

        // Update storage capacities in vdata and normalize resource stock to realistic partial fill (~35% cap)
        $whCap = self::getStorageCapacity($whLvl);
        $grCap = self::getStorageCapacity($grLvl);
        $initRes = min(400, (int)round($whCap * 0.35));
        $initCrop = min(400, (int)round($grCap * 0.35));
        $database->query("
            UPDATE " . TB_PREFIX . "vdata
            SET wood = LEAST(wood, $initRes),
                clay = LEAST(clay, $initRes),
                iron = LEAST(iron, $initRes),
                crop = LEAST(crop, $initCrop),
                maxstore = $whCap,
                maxcrop = $grCap,
                lastupdate = " . time() . "
            WHERE wref = $wid
        ");

        // Invalidate database resource level cache
        if (class_exists('DatabaseVillageQueries') && method_exists('DatabaseVillageQueries', 'clearResourseLevelsCache')) {
            DatabaseVillageQueries::clearResourseLevelsCache();
        }

        // Recount population
        return self::recountPop($wid);
    }

    /**
     * Rebalance all bot villages on the server to natural population and garrison levels.
     * Can be invoked from Admin Bot Manager.
     */
    public static function rebalanceBotTroops($targetGarrison = 0, $rebalancePop = false, $targetDay = 1): array {
        global $database;

        $sql = "SELECT u.id as uid, u.username, u.tribe, u.regtime, u.timestamp, v.wref, v.pop
                FROM " . TB_PREFIX . "users u
                JOIN " . TB_PREFIX . "vdata v ON u.id = v.owner
                WHERE u.access = 2
                  AND (u.is_bot = 1 OR u.email LIKE '%@bot.travianz' OR u.desc1 LIKE '%[#BOT]%' OR u.desc2 LIKE '%[#BOT]%' OR u.username LIKE 'Bot_%')
                ORDER BY u.id ASC";
        $bots = $database->query_return($sql);

        if (empty($bots)) {
            return [
                'status' => 'idle',
                'message' => 'No active bot accounts found',
                'villages_processed' => 0,
                'troops_trimmed' => 0,
                'total_troops_after' => 0,
            ];
        }

        $speed = defined('SPEED') ? max(1, (float)SPEED) : 1.0;
        $trimmedBots = 0;
        $totalTrimmedTroops = 0;
        $popAdjustedBots = 0;

        foreach ($bots as $bot) {
            $wid = (int)$bot['wref'];
            $tribe = (int)$bot['tribe'];
            $bUid = (int)$bot['uid'];

            // Determine effective age days
            if ($targetDay > 0) {
                $effectiveAgeDays = (float)$targetDay;
                // Synchronize bot regtime to chosen target day
                $syncedRegTime = time() - (int)($targetDay * 86400);
                $database->query("UPDATE " . TB_PREFIX . "users SET regtime = $syncedRegTime WHERE id = $bUid");
            } else {
                $regTime = (int)($bot['regtime'] ?? $bot['timestamp'] ?? 0);
                if ($regTime <= 0) {
                    $regTime = time() - 86400;
                }
                $ageSeconds = max(60, time() - $regTime);
                $effectiveAgeDays = ($ageSeconds / 86400.0) * sqrt($speed);
            }

            // 1. Rebalance buildings & population to natural age curve if requested
            if ($rebalancePop) {
                self::rebalanceVillageBuildings($wid, $tribe, $effectiveAgeDays);
                $popAdjustedBots++;
            }

            // 2. Rebalance garrison troops
            if ($targetGarrison > 0) {
                $allowedTroops = $targetGarrison;
            } else {
                $pop = (int)($database->getVillageField($wid, 'pop') ?: $bot['pop']);
                $homeReserve = self::getHomeReserve($pop);
                $popFactor = (float)self::getConfig('BOT_AI_TROOP_POP_FACTOR', 1.25);
                $ageArmyCap = (int)round(25 + ($effectiveAgeDays * 65));
                $popArmyCap = max(8, (int)round($pop * $popFactor));
                $allowedTroops = min($ageArmyCap, $popArmyCap);
                $adminMaxArmy = (int)self::getConfig('BOT_AI_MAX_ARMY', 2500);
                $allowedTroops = max($homeReserve, min($adminMaxArmy, $allowedTroops));
            }

            // Clear foreign reinforcements stationed in or sent from the bot village
            $database->query("DELETE FROM " . TB_PREFIX . "enforcement WHERE vref = $wid OR `from` = $wid");

            // Trim standing army to natural garrison size
            $trimmed = self::trimVillageTroops($wid, $tribe, $allowedTroops);
            if ($trimmed > 0) {
                $totalTrimmedTroops += $trimmed;
                $trimmedBots++;
            }
        }

        if (method_exists($database, 'clearUnitsCache')) {
            $database->clearUnitsCache();
        }

        // Calculate remaining troops across all bot villages
        $totalTroopsAfter = 0;
        $vrefs = array_map(function($b) { return (int)$b['wref']; }, $bots);
        if (!empty($vrefs)) {
            $vrefList = implode(',', $vrefs);
            $allUnits = $database->query_return("SELECT * FROM " . TB_PREFIX . "units WHERE vref IN ($vrefList)");
            if (!empty($allUnits)) {
                foreach ($allUnits as $uRow) {
                    for ($ui = 1; $ui <= 100; $ui++) {
                        $totalTroopsAfter += (int)($uRow['u' . $ui] ?? 0);
                    }
                }
            }
        }

        return [
            'status' => 'success',
            'villages_processed' => count($bots),
            'bots_total' => count($bots),
            'bots_trimmed' => $trimmedBots,
            'troops_trimmed' => $totalTrimmedTroops,
            'troops_removed' => $totalTrimmedTroops,
            'pop_adjusted_bots' => $popAdjustedBots,
            'total_troops_after' => $totalTroopsAfter,
            'target_day' => $targetDay,
        ];
    }

    /**
     * Self-healing routine to enforce maximum 3 settlers per village across all bot villages.
     * If a village has already expanded (exp1 > 0), any obsolete settlers are cleared (0).
     * If an unexpanded village has > 3 settlers, it is clamped to 3.
     *
     * @return int Number of excess settlers cleaned up
     */
    public static function healExcessSettlers(): int {
        global $database;
        $healed = 0;
        $botVillages = $database->query_return("
            SELECT v.wref, u.tribe, v.exp1
            FROM " . TB_PREFIX . "vdata v
            JOIN " . TB_PREFIX . "users u ON v.owner = u.id
            WHERE u.access = 2
              AND (u.is_bot = 1 OR u.email LIKE '%@bot.travianz' OR u.desc1 LIKE '%[#BOT]%' OR u.desc2 LIKE '%[#BOT]%' OR u.username LIKE 'Bot_%')
        ");
        if (empty($botVillages)) return 0;

        foreach ($botVillages as $bv) {
            $wid = (int)$bv['wref'];
            $tribe = (int)$bv['tribe'];
            $settlerU = $tribe * 10;
            $hasExpanded = !empty($bv['exp1']) && (int)$bv['exp1'] > 0;

            $uRow = $database->query_return("SELECT u{$settlerU} as s FROM " . TB_PREFIX . "units WHERE vref = $wid");
            $curS = (int)($uRow[0]['s'] ?? 0);

            if ($hasExpanded && $curS > 0) {
                $database->query("UPDATE " . TB_PREFIX . "units SET u{$settlerU} = 0 WHERE vref = $wid");
                $database->query("DELETE FROM " . TB_PREFIX . "training WHERE vref = $wid AND unit = $settlerU");
                $healed += $curS;
            } elseif (!$hasExpanded && $curS > 3) {
                $database->query("UPDATE " . TB_PREFIX . "units SET u{$settlerU} = 3 WHERE vref = $wid");
                $healed += ($curS - 3);
            }
        }

        if ($healed > 0 && method_exists($database, 'clearUnitsCache')) {
            $database->clearUnitsCache();
        }

        return $healed;
    }

    /**
     * Automated Natural Village Expansion:
     * 100% genuine Travian mechanics for sequential village expansion (Desa 1 -> Desa 2 -> Desa 3 -> ...):
     * - Requires Residence / Palace Level 10 (exp1 == 0).
     * - Once a village expands (exp1 > 0), it NEVER trains settlers again; expansion passes to the child village.
     * - Strictly enforces maximum 3 settlers per village (home + queued <= 3).
     * - Requires genuine village storage capacity to fund settler costs.
     * - Trains 3 Settlers sequentially, consuming real resources and taking genuine training time.
     * - Requires sufficient Culture Points (CP) accumulated naturally by the bot's buildings.
     * - Requires 750 wood, 750 clay, 750 iron, 750 crop starting supplies.
     * - Dispatches genuine travel movement across the map (movement sort_type = 5).
     * - When movement arrives, standard AutomationTroopMovements::sendSettlersComplete() founds the village.
     */
    public static function processExpansion(array $bot): ?string {
        global $database;

        if (!self::getConfig('BOT_AI_EXPANSION_ENABLED', true)) {
            return null;
        }

        $maxVillages = (int)self::getConfig('BOT_AI_MAX_VILLAGES', 2);
        if ($maxVillages <= 1) {
            return null;
        }

        $uid = (int)($bot['uid'] ?? $bot['id'] ?? 0);
        $wid = (int)$bot['wref'];
        $tribe = (int)$bot['tribe'];
        $settlerUnit = $tribe * 10;

        // 1. Check total villages owned by this bot
        $userVillages = $database->query_return("
            SELECT wref, name, capital, exp1, exp2, exp3, created
            FROM " . TB_PREFIX . "vdata
            WHERE owner = $uid AND (wref != 20201 OR owner = 91016)
            ORDER BY capital DESC, created ASC, wref ASC
        ");
        if (empty($userVillages) && method_exists($database, 'getProfileVillages')) {
            $userVillages = $database->getProfileVillages($uid);
        }
        $villageCount = is_array($userVillages) ? count($userVillages) : 1;
        if ($villageCount >= $maxVillages) {
            // Already reached max villages configured by admin
            $curS = $database->query_return("SELECT u{$settlerUnit} as s FROM " . TB_PREFIX . "units WHERE vref = $wid");
            if (!empty($curS[0]['s']) && (int)$curS[0]['s'] > 0) {
                $database->query("UPDATE " . TB_PREFIX . "units SET u{$settlerUnit} = 0 WHERE vref = $wid");
            }
            return null;
        }

        // 2. Sequential Expansion Rule:
        // Desa ke-1 mendirikan Desa ke-2.
        // Setelah Desa ke-2 berdiri, Desa ke-1 (exp1 > 0) TIDAK BOLEH lagi membuat settler / mendirikan desa!
        // Settler untuk Desa ke-3 dibuat di Desa ke-2 (desa terbaru dengan exp1 == 0).
        // Begitu seterusnya untuk Desa ke-4 dibuat di Desa ke-3, dst.
        $vFields = method_exists($database, 'getVillageFields') ? $database->getVillageFields($wid, 'exp1, exp2, exp3', false) : null;
        $hasExpanded = !empty($vFields['exp1']) && (int)$vFields['exp1'] > 0;

        if ($hasExpanded) {
            // Desa ini sudah mendirikan desa anak! Bersihkan sisa pionir usang jika ada
            $curS = $database->query_return("SELECT u{$settlerUnit} as s FROM " . TB_PREFIX . "units WHERE vref = $wid");
            if (!empty($curS[0]['s']) && (int)$curS[0]['s'] > 0) {
                $database->query("UPDATE " . TB_PREFIX . "units SET u{$settlerUnit} = 0 WHERE vref = $wid");
                $database->query("DELETE FROM " . TB_PREFIX . "training WHERE vref = $wid AND unit = $settlerUnit");
            }
            return null; // Desa ini sudah pernah ekspansi
        }

        // 3. Tentukan desa yang berhak melakukan ekspansi berikutnya (desa pertama dalam rantai urutan dengan exp1 == 0):
        $designatedWid = 0;
        if (is_array($userVillages)) {
            foreach ($userVillages as $uv) {
                $uExp1 = $uv['exp1'] ?? 0;
                if (empty($uExp1) || (int)$uExp1 == 0) {
                    $designatedWid = (int)($uv['wref'] ?? 0);
                    break;
                }
            }
        }
        if ($designatedWid > 0 && $wid !== $designatedWid) {
            return null; // Belum giliran desa ini untuk ekspansi
        }

        // 4. Hard cap pionir di desa: maksimal 3 pionir per desa
        $unitRow = $database->query_return("SELECT u{$settlerUnit} as s FROM " . TB_PREFIX . "units WHERE vref = $wid");
        $homeSettlers = (int)($unitRow[0]['s'] ?? 0);
        if ($homeSettlers > 3) {
            $database->query("UPDATE " . TB_PREFIX . "units SET u{$settlerUnit} = 3 WHERE vref = $wid");
            $homeSettlers = 3;
        }

        // 5. Check Residence or Palace level in this designated village (Level >= 10 required)
        $rsLevel = self::getBuildingLevel($wid, 25, $bot['fdata'] ?? []);
        $palaceLevel = self::getBuildingLevel($wid, 26, $bot['fdata'] ?? []);
        $effectiveBuildingLvl = max($rsLevel, $palaceLevel);

        if ($effectiveBuildingLvl < 10) {
            return null; // Residence/Palace not yet level 10, bot continues natural progression
        }

        // Check if expansion slot is already reserved / occupied by Chief (at home, in training, or marching)
        $chiefUnit = self::getChiefUnit($tribe);
        if ($chiefUnit > 0) {
            $chiefRow = $database->query_return("SELECT u{$chiefUnit} as c FROM " . TB_PREFIX . "units WHERE vref = $wid");
            $homeChiefs = (int)($chiefRow[0]['c'] ?? 0);
            $chiefTrainRow = $database->query_return("SELECT SUM(amt) as queued FROM " . TB_PREFIX . "training WHERE vref = $wid AND unit = $chiefUnit");
            $queuedChiefs = (int)($chiefTrainRow[0]['queued'] ?? 0);
            $mChiefsRow = $database->query_return("
                SELECT COUNT(*) as cnt FROM " . TB_PREFIX . "movement m
                JOIN " . TB_PREFIX . "attacks a ON m.ref = a.id
                WHERE m.from = $wid AND m.proc = 0 AND a.t9 > 0
            ");
            $marchingChiefs = (int)($mChiefsRow[0]['cnt'] ?? 0);
            if (($homeChiefs + $queuedChiefs + $marchingChiefs) >= 1) {
                return null; // Slot is occupied/reserved for Chief conquest
            }
        }

        // 6. Check if there is already a settlement movement in progress from this village
        $inProgress = $database->query_return("
            SELECT moveid, endtime FROM " . TB_PREFIX . "movement
            WHERE `from` = $wid AND sort_type = 5 AND proc = 0
            LIMIT 1
        ");
        if (!empty($inProgress)) {
            $remaining = max(0, (int)$inProgress[0]['endtime'] - time());
            return "Settler expedition in transit to found new village (arrives in " . round($remaining / 60) . " mins)";
        }

        // 7. Settler Unit & Cost
        $uVar = 'u' . $settlerUnit;
        $uData = $GLOBALS[$uVar] ?? null;
        if (!is_array($uData) && file_exists(__DIR__ . '/Data/unitdata.php')) {
            require_once __DIR__ . '/Data/unitdata.php';
            $uData = $GLOBALS[$uVar] ?? null;
        }
        if (!is_array($uData)) {
            return null;
        }

        // 8. Check existing settlers (at home + in training)
        $trainRow = $database->query_return("
            SELECT SUM(amt) as queued FROM " . TB_PREFIX . "training
            WHERE vref = $wid AND unit = $settlerUnit
        ");
        $queuedSettlers = (int)($trainRow[0]['queued'] ?? 0);
        $totalSettlers = $homeSettlers + $queuedSettlers;

        // If training queue has excess (total > 3), remove excess from training queue
        if ($totalSettlers > 3) {
            $database->query("DELETE FROM " . TB_PREFIX . "training WHERE vref = $wid AND unit = $settlerUnit");
            $queuedSettlers = 0;
            $totalSettlers = $homeSettlers;
        }

        // 9. If total settlers < 3, train the next settler naturally if resources are available
        if ($totalSettlers < 3) {
            $vRes = method_exists($database, 'getVillageFields') ? $database->getVillageFields($wid, 'wood, clay, iron, crop', false) : null;
            $curWood = (float)($vRes['wood'] ?? $bot['wood'] ?? $bot['vdata']['wood'] ?? 0);
            $curClay = (float)($vRes['clay'] ?? $bot['clay'] ?? $bot['vdata']['clay'] ?? 0);
            $curIron = (float)($vRes['iron'] ?? $bot['iron'] ?? $bot['vdata']['iron'] ?? 0);
            $curCrop = (float)($vRes['crop'] ?? $bot['crop'] ?? $bot['vdata']['crop'] ?? 0);

            $wCost = (int)$uData['wood'];
            $cCost = (int)$uData['clay'];
            $iCost = (int)$uData['iron'];
            $crCost = (int)$uData['crop'];

            if ($curWood < $wCost || $curClay < $cCost || $curIron < $iCost || $curCrop < $crCost) {
                if (self::tryNpcTrade($bot, [$wCost, $cCost, $iCost, $crCost], "Train Settler") !== null) {
                    $curWood = (float)$bot['wood'];
                    $curClay = (float)$bot['clay'];
                    $curIron = (float)$bot['iron'];
                    $curCrop = (float)$bot['crop'];
                }
            }

            // Pacing: train 1 settler when resources allow
            if ($curWood >= $wCost && $curClay >= $cCost && $curIron >= $iCost && $curCrop >= $crCost) {
                // Deduct resources
                if (method_exists($database, 'modifyResource')) {
                    $database->modifyResource($wid, $wCost, $cCost, $iCost, $crCost, 0);
                }

                // Calculate training duration
                $speed = defined('SPEED') ? max(1, (float)SPEED) : 1.0;
                $baseTime = (int)($uData['time'] ?? 24000);
                $resBonus = pow(0.95, max(0, $effectiveBuildingLvl - 1));
                $duration = max(45, (int)round(($baseTime * $resBonus) / $speed));

                // Queue training in Residence/Palace
                $now = time();
                $lastQueue = $database->query_return("
                    SELECT timestamp FROM " . TB_PREFIX . "training
                    WHERE vref = $wid AND unit = $settlerUnit
                    ORDER BY timestamp DESC LIMIT 1
                ");
                $startTime = !empty($lastQueue) ? (int)$lastQueue[0]['timestamp'] : $now;
                $endTime = $startTime + $duration;

                $database->query("
                    INSERT INTO " . TB_PREFIX . "training (vref, unit, amt, pop, timestamp, eachtime, timestamp2)
                    VALUES ($wid, $settlerUnit, 1, 1, $endTime, $duration, $startTime + $duration)
                ");

                return "Trained Settler (" . ($totalSettlers + 1) . "/3 queued in Residence/Palace, duration: " . round($duration / 60) . " mins, Cost: {$wCost}w, {$cCost}c, {$iCost}i, {$crCost}cr)";
            }

            return null; // Saving resources to train settler
        }

        // If we reach here, we have 3 settlers either completed or in training
        if ($homeSettlers < 3) {
            return "Waiting for 3 Settlers to complete training ($homeSettlers/3 ready, $queuedSettlers in training)";
        }

        // 10. 3 Settlers are ready at home! Check Culture Points requirement
        $mode = defined('CP') ? (int)CP : 1;
        global ${'cp' . $mode};
        if (!isset(${'cp' . $mode})) {
            require_once __DIR__ . '/Data/cp.php';
        }
        $cpTable = ${'cp' . $mode} ?? $GLOBALS['cp1'] ?? [];
        $targetVillageIndex = $villageCount + 1;
        $neededCP = (int)($cpTable[$targetVillageIndex] ?? 2000);
        $userCP = (int)$database->getUserField($uid, 'cp', 0);

        if ($userCP < $neededCP) {
            return "3 Settlers ready, awaiting Culture Points: {$userCP}/{$neededCP} CP needed for village #{$targetVillageIndex}";
        }

        // 11. Check 750 starting resources for founding the new village
        $vRes = method_exists($database, 'getVillageFields') ? $database->getVillageFields($wid, 'wood, clay, iron, crop', false) : null;
        $curWood = (float)($vRes['wood'] ?? $bot['wood'] ?? $bot['vdata']['wood'] ?? 0);
        $curClay = (float)($vRes['clay'] ?? $bot['clay'] ?? $bot['vdata']['clay'] ?? 0);
        $curIron = (float)($vRes['iron'] ?? $bot['iron'] ?? $bot['vdata']['iron'] ?? 0);
        $curCrop = (float)($vRes['crop'] ?? $bot['crop'] ?? $bot['vdata']['crop'] ?? 0);
        if ($curWood < 750 || $curClay < 750 || $curIron < 750 || $curCrop < 750) {
            return "3 Settlers ready, awaiting 750 of each resource for new village foundation";
        }

        // 12. Check Rally Point (must be at least lvl 1 to dispatch movement)
        $rpLvl = self::getBuildingLevel($wid, 16, $bot['fdata'] ?? []);
        if ($rpLvl < 1) {
            return null; // Rally point needed
        }

        // 13. Find a valid uninhabited wilderness tile near this village
        $fromCoor = $database->getCoor($wid);
        if (!$fromCoor) return null;
        $fromX = (int)$fromCoor['x'];
        $fromY = (int)$fromCoor['y'];

        $targetTile = self::findSettlingTile($wid, $fromX, $fromY);
        if (!$targetTile) {
            return "3 Settlers ready, searching for free uninhabited wilderness tile near ($fromX|$fromY)";
        }

        $targetWid = (int)$targetTile['id'];
        $toX = (int)$targetTile['x'];
        $toY = (int)$targetTile['y'];

        // 14. Deduct 750 of each resource and 3 settlers
        $database->modifyResource($wid, 750, 750, 750, 750, 0);
        $database->modifyUnit($wid, [$settlerUnit], [3], [0]);

        // 15. Calculate travel time
        $speed = defined('SPEED') ? max(1, (float)SPEED) : 1.0;
        $dist = sqrt(pow($toX - $fromX, 2) + pow($toY - $fromY, 2));
        $travelSec = max(60, (int)round(($dist / (5.0 * $speed)) * 3600));

        // 16. Dispatch settlement movement (sort_type = 5)
        $database->addMovement(5, $wid, $targetWid, 0, time(), time() + $travelSec);

        return "Dispatched 3 Settlers to found Village #{$targetVillageIndex} at ($toX|$toY)! Distance: " . round($dist, 1) . " tiles (" . round($travelSec / 60) . " mins travel)";
    }

    /**
     * Find an unoccupied, non-oasis wilderness tile suitable for a new village.
     */
    public static function findSettlingTile(int $fromWid, int $fromX, int $fromY): ?array {
        global $database;

        for ($rad = 10; $rad <= 30; $rad += 10) {
            $minX = $fromX - $rad;
            $maxX = $fromX + $rad;
            $minY = $fromY - $rad;
            $maxY = $fromY + $rad;

            $sql = "SELECT id, x, y, fieldtype
                    FROM " . TB_PREFIX . "wdata
                    WHERE occupied = 0
                      AND oasistype = 0
                      AND fieldtype > 0
                      AND x BETWEEN $minX AND $maxX
                      AND y BETWEEN $minY AND $maxY
                    ORDER BY ABS(x - $fromX) + ABS(y - $fromY) ASC
                    LIMIT 30";

            $candidates = $database->query_return($sql);
            if (empty($candidates)) {
                continue;
            }

            foreach ($candidates as $tile) {
                $tid = (int)$tile['id'];
                $dist = sqrt(pow((int)$tile['x'] - $fromX, 2) + pow((int)$tile['y'] - $fromY, 2));
                if ($dist < 2.5) {
                    continue; // Leave room immediately adjacent to capital
                }

                // Verify no other settlement movement is already heading to this tile
                $moveCheck = $database->query_return("
                    SELECT moveid FROM " . TB_PREFIX . "movement
                    WHERE `to` = $tid AND sort_type = 5 AND proc = 0
                    LIMIT 1
                ");
                if (!empty($moveCheck)) {
                    continue;
                }

                return $tile;
            }
        }

        return null;
    }

    /**
     * Retrieve detailed expansion progress for a bot village (for Admin display).
     */
    public static function getExpansionStatus(int $uid, int $wid, int $tribe): array {
        global $database;

        $userVillages = $database->query_return("
            SELECT wref, name, capital, exp1, exp2, exp3, created
            FROM " . TB_PREFIX . "vdata
            WHERE owner = $uid AND (wref != 20201 OR owner = 91016)
            ORDER BY capital DESC, created ASC, wref ASC
        ");
        if (empty($userVillages) && method_exists($database, 'getProfileVillages')) {
            $userVillages = $database->getProfileVillages($uid);
        }
        $villageCount = is_array($userVillages) ? count($userVillages) : 1;
        $maxVillages = (int)self::getConfig('BOT_AI_MAX_VILLAGES', 2);
        $rsLevel = self::getBuildingLevel($wid, 25);
        $palaceLevel = self::getBuildingLevel($wid, 26);
        $effectiveBuildingLvl = max($rsLevel, $palaceLevel);
        $settlerUnit = $tribe * 10;

        $vFields = method_exists($database, 'getVillageFields') ? $database->getVillageFields($wid, 'exp1, exp2, exp3', false) : null;
        $hasExpanded = !empty($vFields['exp1']) && (int)$vFields['exp1'] > 0;

        $unitRow = $database->query_return("SELECT u{$settlerUnit} as s FROM " . TB_PREFIX . "units WHERE vref = $wid");
        $homeSettlers = (int)($unitRow[0]['s'] ?? 0);

        $trainRow = $database->query_return("
            SELECT SUM(amt) as queued FROM " . TB_PREFIX . "training
            WHERE vref = $wid AND unit = $settlerUnit
        ");
        $queuedSettlers = (int)($trainRow[0]['queued'] ?? 0);

        // Self-heal excess / obsolete settlers
        if ($hasExpanded && ($homeSettlers > 0 || $queuedSettlers > 0)) {
            $database->query("UPDATE " . TB_PREFIX . "units SET u{$settlerUnit} = 0 WHERE vref = $wid");
            $database->query("DELETE FROM " . TB_PREFIX . "training WHERE vref = $wid AND unit = $settlerUnit");
            $homeSettlers = 0;
            $queuedSettlers = 0;
        } elseif (!$hasExpanded && $homeSettlers > 3) {
            $database->query("UPDATE " . TB_PREFIX . "units SET u{$settlerUnit} = 3 WHERE vref = $wid");
            $homeSettlers = 3;
        }

        // Designated expanding village in sequential chain
        $designatedWid = 0;
        if (is_array($userVillages)) {
            foreach ($userVillages as $uv) {
                $uExp1 = $uv['exp1'] ?? 0;
                if (empty($uExp1) || (int)$uExp1 == 0) {
                    $designatedWid = (int)($uv['wref'] ?? 0);
                    break;
                }
            }
        }

        $inProgress = $database->query_return("
            SELECT m.moveid, m.endtime, w.x, w.y
            FROM " . TB_PREFIX . "movement m
            LEFT JOIN " . TB_PREFIX . "wdata w ON m.to = w.id
            WHERE m.`from` = $wid AND m.sort_type = 5 AND m.proc = 0
            LIMIT 1
        ");

        $mode = defined('CP') ? (int)CP : 1;
        global ${'cp' . $mode};
        if (!isset(${'cp' . $mode})) {
            @include_once __DIR__ . '/Data/cp.php';
        }
        $cpTable = ${'cp' . $mode} ?? $GLOBALS['cp1'] ?? [];
        $targetVillageIndex = $villageCount + 1;
        $neededCP = (int)($cpTable[$targetVillageIndex] ?? 2000);
        $userCP = (int)$database->getUserField($uid, 'cp', 0);

        $statusText = '';
        if ($villageCount >= $maxVillages) {
            $statusText = "✅ Memiliki $villageCount Desa (Maksimal)";
        } elseif ($hasExpanded) {
            $childWid = (int)$vFields['exp1'];
            $childName = $database->getVillageField($childWid, 'name') ?: ("Desa #" . $childWid);
            $statusText = "✅ Sudah mendirikan " . htmlspecialchars($childName) . " (Slot ekspansi selesai)";
        } elseif (!empty($inProgress)) {
            $rem = max(0, (int)$inProgress[0]['endtime'] - time());
            $tx = $inProgress[0]['x'] ?? '?';
            $ty = $inProgress[0]['y'] ?? '?';
            $statusText = "🚶 Ekspedisi ke ($tx|$ty) - " . round($rem / 60) . "m";
        } elseif ($designatedWid > 0 && $wid !== $designatedWid) {
            $statusText = "⏸️ Menunggu giliran ekspansi";
        } elseif ($homeSettlers >= 3) {
            if ($userCP < $neededCP) {
                $statusText = "⏳ 3 Pionir Siap (Menunggu CP: " . number_format($userCP) . "/" . number_format($neededCP) . " untuk Desa #$targetVillageIndex)";
            } else {
                $vRes = method_exists($database, 'getVillageFields') ? $database->getVillageFields($wid, 'wood, clay, iron, crop', false) : null;
                $curWood = (float)($vRes['wood'] ?? 0);
                $curClay = (float)($vRes['clay'] ?? 0);
                $curIron = (float)($vRes['iron'] ?? 0);
                $curCrop = (float)($vRes['crop'] ?? 0);

                $missing = [];
                if ($curWood < 750) $missing[] = 'Kayu (' . round($curWood) . '/750)';
                if ($curClay < 750) $missing[] = 'Tanah (' . round($curClay) . '/750)';
                if ($curIron < 750) $missing[] = 'Besi (' . round($curIron) . '/750)';
                if ($curCrop < 750) $missing[] = 'Gandum (' . round($curCrop) . '/750)';

                $rpLevel = self::getBuildingLevel($wid, 16);
                if ($rpLevel < 1) {
                    $statusText = "🏗️ 3 Pionir Siap (Perlu Titik Temu Lvl 1)";
                } elseif (!empty($missing)) {
                    $statusText = "⏳ 3 Pionir Siap (Menabung bekal: " . implode(', ', $missing) . " untuk Desa #$targetVillageIndex)";
                } else {
                    $statusText = "🏕️ 3 Pionir Siap (Siap mendirikan Desa #$targetVillageIndex pada siklus bot)";
                }
            }
        } elseif ($queuedSettlers > 0) {
            $statusText = "🔨 Melatih Pionir (" . min(3, $homeSettlers + $queuedSettlers) . "/3) untuk Desa #$targetVillageIndex";
        } elseif ($effectiveBuildingLvl >= 10) {
            $statusText = "🏛️ Padepokan Lvl $effectiveBuildingLvl (Menabung bahan pionir Desa #$targetVillageIndex)";
        } else {
            $statusText = "🏗️ Padepokan Lvl $effectiveBuildingLvl/10 (Persiapan Desa #$targetVillageIndex)";
        }

        return [
            'villages' => $villageCount,
            'max_villages' => $maxVillages,
            'rs_level' => $effectiveBuildingLvl,
            'cp' => $userCP,
            'cp_needed' => $neededCP,
            'settlers_home' => $hasExpanded ? 0 : min(3, $homeSettlers),
            'settlers_queued' => $hasExpanded ? 0 : min(3, $queuedSettlers),
            'in_progress' => !empty($inProgress),
            'has_expanded' => $hasExpanded,
            'status_text' => $statusText,
        ];
    }

    /**
     * Train Chief unit naturally in Residence / Palace / Command Center.
     * Consumes genuine resources, enqueues into standard training table,
     * and calculates natural duration based on building level and server speed.
     *
     * @param array $bot Bot village data
     * @param int $chiefUnit Chief unit ID (e.g. 9, 19, 29, 39, 49, 59, 69, 79, 89, 99)
     * @param array $options Configuration options (e.g. auto_prepare)
     * @return string Status message describing action taken
     */
    public static function trainChiefNaturally(array $bot, int $chiefUnit, array $options = []): string {
        global $database;
        $wid = (int)$bot['wref'];
        $tribe = (int)$bot['tribe'];
        $chiefName = self::getUnitName($chiefUnit);
        $autoPrepare = !empty($options['auto_prepare']);

        // 1. Residence (GID 25), Palace (GID 26), or Command Center (GID 44) level check
        $rsLevel = self::getBuildingLevel($wid, 25);
        $palaceLevel = self::getBuildingLevel($wid, 26);
        $ccLevel = self::getBuildingLevel($wid, 44);
        $effectiveLvl = max($rsLevel, max($palaceLevel, $ccLevel));

        if ($effectiveLvl < 10) {
            if ($autoPrepare) {
                $fdata = $database->getResourceLevel($wid);
                $targetSlot = 0;
                for ($s = 19; $s <= 38; $s++) {
                    if ((int)($fdata['f' . $s . 't'] ?? 0) === 25) {
                        $targetSlot = $s;
                        break;
                    }
                    if ($targetSlot === 0 && (int)($fdata['f' . $s . 't'] ?? 0) === 0 && (int)($fdata['f' . $s] ?? 0) === 0) {
                        $targetSlot = $s;
                    }
                }
                if ($targetSlot === 0) $targetSlot = 28;
                $database->query("UPDATE " . TB_PREFIX . "fdata SET f{$targetSlot} = 10, f{$targetSlot}t = 25 WHERE vref = $wid");
                $effectiveLvl = 10;
            } else {
                return "Padepokan/Istana belum level 10 (saat ini level {$effectiveLvl}); belum memenuhi syarat melatih {$chiefName}";
            }
        }

        // 1b. Guard: enforce expansion slot & max 1 Chief per village (home + queued + marching)
        $unitRow = $database->query_return("SELECT u{$chiefUnit} as c FROM " . TB_PREFIX . "units WHERE vref = $wid LIMIT 1");
        $homeChiefs = (int)($unitRow[0]['c'] ?? 0);
        $trainRow = $database->query_return("SELECT SUM(amt) as queued FROM " . TB_PREFIX . "training WHERE vref = $wid AND unit = $chiefUnit");
        $queuedChiefs = (int)($trainRow[0]['queued'] ?? 0);
        $marchRow = $database->query_return("
            SELECT COALESCE(SUM(a.t9), 0) as marching
            FROM " . TB_PREFIX . "movement m
            JOIN " . TB_PREFIX . "attacks a ON m.ref = a.id
            WHERE m.from = $wid AND m.proc = 0 AND a.t9 > 0
        ");
        $marchingChiefs = (int)($marchRow[0]['marching'] ?? 0);
        if (($homeChiefs + $queuedChiefs + $marchingChiefs) >= 1) {
            return "Desa sudah memiliki {$chiefName} (di rumah: {$homeChiefs}, antrean: {$queuedChiefs}, perjalanan: {$marchingChiefs}); pelatihan dibatalkan";
        }

        $vExp = $database->query_return("SELECT exp1, exp2, exp3 FROM " . TB_PREFIX . "vdata WHERE wref = $wid LIMIT 1");
        $usedExp = 0;
        if (!empty($vExp[0])) {
            if ((int)$vExp[0]['exp1'] > 0) $usedExp++;
            if ((int)$vExp[0]['exp2'] > 0) $usedExp++;
            if ((int)$vExp[0]['exp3'] > 0) $usedExp++;
        }
        $maxSlots = 0;
        if ($palaceLevel >= 20 || $ccLevel >= 20) $maxSlots = 3;
        elseif ($palaceLevel >= 15 || $ccLevel >= 15 || $rsLevel >= 20) $maxSlots = 2;
        elseif ($effectiveLvl >= 10) $maxSlots = 1;
        $freeSlots = max(0, $maxSlots - $usedExp);
        if ($freeSlots < 1) {
            return "Slot ekspansi desa sudah penuh ({$usedExp}/{$maxSlots} terpakai); tidak dapat melatih {$chiefName}";
        }

        // 2. Check Academy research (tdata.t{$chiefUnit})
        $tdataRow = $database->query_return("SELECT t{$chiefUnit} FROM " . TB_PREFIX . "tdata WHERE vref = $wid LIMIT 1");
        $isResearched = !empty($tdataRow[0]['t' . $chiefUnit]);
        if (!$isResearched) {
            if ($autoPrepare) {
                $database->query("UPDATE " . TB_PREFIX . "tdata SET t{$chiefUnit} = 1 WHERE vref = $wid");
            } else {
                return "Teknologi {$chiefName} belum diteliti di Akademi";
            }
        }

        // 3. Load Chief unit data
        global ${'u' . $chiefUnit};
        if (!isset(${'u' . $chiefUnit})) {
            @include_once __DIR__ . '/Data/unitdata.php';
        }
        $uData = ${'u' . $chiefUnit} ?? null;
        if (!is_array($uData)) {
            return "Data unit {$chiefName} (u{$chiefUnit}) tidak ditemukan";
        }

        $wCost = (int)($uData['wood'] ?? 30000);
        $cCost = (int)($uData['clay'] ?? 30000);
        $iCost = (int)($uData['iron'] ?? 30000);
        $crCost = (int)($uData['crop'] ?? 30000);
        $unitPop = (int)($uData['pop'] ?? 1);
        $baseTime = (int)($uData['time'] ?? 90700);

        // 4. Ensure storage capacity is at least sufficient to store Chief training costs
        $neededStore = max($wCost, max($cCost, $iCost)) + 1000;
        $neededCrop = $crCost + 1000;
        $database->query("UPDATE " . TB_PREFIX . "vdata SET maxstore = GREATEST(maxstore, $neededStore), maxcrop = GREATEST(maxcrop, $neededCrop) WHERE wref = $wid");

        // 5. Check village resources
        $vRes = method_exists($database, 'getVillageFields') ? $database->getVillageFields($wid, 'wood, clay, iron, crop', false) : null;
        $curWood = (float)($vRes['wood'] ?? 0);
        $curClay = (float)($vRes['clay'] ?? 0);
        $curIron = (float)($vRes['iron'] ?? 0);
        $curCrop = (float)($vRes['crop'] ?? 0);

        if ($curWood < $wCost || $curClay < $cCost || $curIron < $iCost || $curCrop < $crCost) {
            if (self::tryNpcTrade($bot, [$wCost, $cCost, $iCost, $crCost], "Train {$chiefName}") !== null) {
                $curWood = (float)$bot['wood'];
                $curClay = (float)$bot['clay'];
                $curIron = (float)$bot['iron'];
                $curCrop = (float)$bot['crop'];
            }
        }

        if ($curWood >= $wCost && $curClay >= $cCost && $curIron >= $iCost && $curCrop >= $crCost) {
            // Deduct genuine resources
            if (method_exists($database, 'modifyResource')) {
                $database->modifyResource($wid, $wCost, $cCost, $iCost, $crCost, 0);
            }

            $speed = defined('SPEED') ? max(1, (float)SPEED) : 1.0;
            $resBonus = pow(0.95, max(0, $effectiveLvl - 1));
            $duration = max(60, (int)round(($baseTime * $resBonus) / $speed));

            $now = time();
            $settlerUnit = $tribe * 10;
            $lastQueue = $database->query_return("
                SELECT timestamp FROM " . TB_PREFIX . "training
                WHERE vref = $wid AND unit IN ($chiefUnit, $settlerUnit)
                ORDER BY timestamp DESC LIMIT 1
            ");
            $startTime = !empty($lastQueue) ? max($now, (int)$lastQueue[0]['timestamp']) : $now;
            $endTime = $startTime + $duration;

            $database->query("
                INSERT INTO " . TB_PREFIX . "training (vref, unit, amt, pop, timestamp, eachtime, timestamp2)
                VALUES ($wid, $chiefUnit, 1, $unitPop, $endTime, $duration, $startTime + $duration)
            ");

            return "Memulai pelatihan alami {$chiefName} di Padepokan/Istana (durasi: " . round($duration / 60) . " menit, biaya: {$wCost}w, {$cCost}c, {$iCost}i, {$crCost}cr); gelombang berikutnya meluncur setelah selesai";
        }

        return "Menabung sumber daya untuk melatih {$chiefName} secara alami (Butuh: {$wCost}w, {$cCost}c, {$iCost}i, {$crCost}cr | Saat ini: " . round($curWood) . "w, " . round($curClay) . "c, " . round($curIron) . "i, " . round($curCrop) . "cr)";
    }

    /**
     * Automated Natural Chief Village Conquest (Penaklukan Desa Non-Capital dengan Chief & Pasukan Pengawal).
     * 100% Natural mechanics:
     * - Requires genuine Academy (GID 22) lvl 20 and Rally Point (GID 16) lvl 10 (lvl 5 for Teutons).
     * - Naturally researches Chief in Academy consuming genuine resources from resdata.php into research table.
     * - Naturally trains Chief in Residence (GID 25) / Palace (GID 26) / Command Center (GID 44) consuming genuine resources from unitdata.php.
     * - Requires available village expansion slot (exp1, exp2, exp3) and sufficient Culture Points (CP).
     * - Strictly targets NON-CAPITAL villages (v.capital = 0, official Travian rule).
     * - Strictly targets players who own more than 1 village (cannot conquer a player's last village).
     * - Prioritizes real human player villages over bot villages (configurable).
     * - Prioritizes villages with reduced loyalty (< 100) to ensure the conquest completes.
     * - Requires sufficient escort army (BOT_AI_CONQUEST_MIN_ESCORT) while preserving village garrison defense.
     * - Deploys Normal Attack (sort_type = 3, attack_type = 3) with Chief (t9=1), escort combat units, rams, catapults targeting Residence/Palace, and Hero.
     */
    public static function processConquest(array $bot): ?string {
        global $database;

        if (!self::getConfig('BOT_AI_CONQUEST_ENABLED', true)) {
            return null;
        }

        // Ketika Event Benteng Kuno (Ancient Bastion) sedang aktif & Bastion Warfare bot diaktifkan:
        // Seluruh misi penaklukan desa pemain biasa ditunda agar bot fokus penuh pada perebutan Benteng Kuno di (0|0).
        if (self::getConfig('BOT_AI_BASTION_WARFARE_ENABLED', true) !== false) {
            if (!class_exists('Bastion')) {
                @include_once __DIR__ . '/Bastion.php';
            }
            if (class_exists('Bastion') && Bastion::isEventActive()) {
                return "Benteng Kuno sedang aktif: misi penaklukan desa pemain ditunda demi fokus perebutan Benteng Kuno.";
            }
        }

        $maxVillages = (int)self::getConfig('BOT_AI_MAX_VILLAGES', 2);
        if ($maxVillages <= 1) {
            return null;
        }

        $uid = (int)($bot['uid'] ?? $bot['id'] ?? 0);
        $wid = (int)$bot['wref'];
        $tribe = (int)$bot['tribe'];

        $chiefUnit = self::getChiefUnit($tribe);
        if ($chiefUnit <= 0) {
            return null; // Nature or Natars cannot conquer
        }

        // 0. CHECK PERSISTENT CONQUEST ORDER (TARGET LOCK DARI ADMIN)
        $activeOrder = self::getConquestOrder($wid);
        if (!empty($activeOrder)) {
            $tWid = (int)$activeOrder['target_wid'];
            $tCheck = $database->query_return("
                SELECT v.wref, v.owner, v.name as vname, v.loyalty, v.capital, u.username
                FROM " . TB_PREFIX . "vdata v
                JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                WHERE v.wref = $tWid
                LIMIT 1
            ");
            if (empty($tCheck[0]) || (int)$tCheck[0]['owner'] === $uid) {
                // Target has been successfully conquered by this bot!
                self::clearConquestOrder($wid);
                $activeOrder = null;
            } else {
                $protReason = self::getTargetProtectionReason($tWid, (int)$tCheck[0]['owner'], (string)$tCheck[0]['username'], 3);
                if ($protReason !== null) {
                    return "Target penaklukan #{$tWid} ({$tCheck[0]['username']}) {$protReason}; gelombang penaklukan dihentikan.";
                }
                if (self::isNightTime()) {
                    return "Night sleep window active (20:00 - 08:00 WIB); persistent conquest to #{$tWid} paused until dawn";
                }

                // Check if an expedition is currently moving towards this target
                $inFlight = $database->query_return("
                    SELECT COUNT(*) as cnt FROM " . TB_PREFIX . "movement m
                    JOIN " . TB_PREFIX . "attacks a ON m.ref = a.id
                    WHERE m.from = $wid AND m.to = $tWid AND m.proc = 0 AND a.t9 > 0
                ");
                if (!empty($inFlight[0]['cnt']) && (int)$inFlight[0]['cnt'] > 0) {
                    return "Chief expedition to #{$tWid} ({$tCheck[0]['vname']}) currently en route";
                }

                // Check if troops/Chief are returning home (sort_type = 4)
                $returning = $database->query_return("
                    SELECT COUNT(*) as cnt FROM " . TB_PREFIX . "movement
                    WHERE `to` = $wid AND sort_type = 4 AND proc = 0
                ");
                $unitRow = $database->query_return("SELECT u{$chiefUnit} as c FROM " . TB_PREFIX . "units WHERE vref = $wid");
                $homeChiefs = (int)($unitRow[0]['c'] ?? 0);

                if ($homeChiefs < 1) {
                    if (!empty($returning[0]['cnt']) && (int)$returning[0]['cnt'] > 0) {
                        return "Chief returning home from previous wave; will relaunch automatically upon arrival";
                    }

                    // Check if Chief is in training queue
                    $trainRow = $database->query_return("
                        SELECT SUM(amt) as queued, MIN(timestamp) as next_finish
                        FROM " . TB_PREFIX . "training
                        WHERE vref = $wid AND unit = $chiefUnit
                    ");
                    $queuedChiefs = (int)($trainRow[0]['queued'] ?? 0);

                    if ($queuedChiefs > 0) {
                        $remMins = max(1, (int)round(max(0, (int)$trainRow[0]['next_finish'] - time()) / 60));
                        $chiefName = self::getUnitName($chiefUnit);
                        return "Chief ({$chiefName}) saat ini sedang dilatih secara alami di Padepokan/Istana (siap dalam ~{$remMins}m); menunggu pelatihan selesai sebelum meluncurkan gelombang ke #{$tWid}";
                    }

                    // Chief gugur/belum ada dan belum dalam antrean pelatihan. Latih secara alami tanpa spawn instant:
                    return self::trainChiefNaturally($bot, $chiefUnit, $activeOrder);
                }

                // Chief is home! Check escort troops & catapults before launching
                $unitsRow = $database->query_return("SELECT * FROM " . TB_PREFIX . "units WHERE vref = $wid LIMIT 1");
                $uRow = !empty($unitsRow[0]) ? $unitsRow[0] : [];
                $offensiveUnits = self::getOffensiveUnits($tribe, false);
                $settlerUnit = $tribe * 10;
                $homeEscort = 0;
                foreach ($offensiveUnits as $uNum) {
                    if ($uNum === $chiefUnit || $uNum === $settlerUnit) continue;
                    $homeEscort += (int)($uRow['u' . $uNum] ?? 0);
                }

                $targetEscort = (int)($activeOrder['escort_count'] ?? 500);
                $minSafeEscort = max(40, min((int)round($targetEscort * 0.5), $targetEscort));
                if ($homeEscort < $minSafeEscort) {
                    $chiefName = self::getUnitName($chiefUnit);
                    return "Chief ({$chiefName}) siap di rumah; menunggu pelatihan alami pasukan pengawal ({$homeEscort}/{$targetEscort} siap, min {$minSafeEscort} prajurit) sebelum meluncurkan gelombang ke #{$tWid}";
                }

                $targetCat = (int)($activeOrder['catapult_count'] ?? 25);
                if ($targetCat > 0) {
                    $catUnit = self::getTribeUnits($tribe)['catapult'] ?? 0;
                    $homeCat = $catUnit > 0 ? (int)($uRow['u' . $catUnit] ?? 0) : 0;
                    $qCat = $catUnit > 0 ? (int)($database->query_return("SELECT SUM(amt) as queued FROM " . TB_PREFIX . "training WHERE vref = $wid AND unit = $catUnit")[0]['queued'] ?? 0) : 0;
                    if ($homeCat < 1 && $qCat > 0) {
                        $chiefName = self::getUnitName($chiefUnit);
                        return "Chief ({$chiefName}) siap di rumah; menunggu ketapel pengepungan ({$qCat} antre di bengkel) sebelum meluncurkan gelombang ke #{$tWid}";
                    }
                }

                // Chief is home & escort ready! Automatically launch next wave (100% natural, NO auto_prepare cheats)
                $nextWave = self::orderConquest("village:{$wid}", $tWid, [
                    'escort_count' => $targetEscort,
                    'catapult_count' => $targetCat,
                    'send_hero' => !empty($activeOrder['send_hero']),
                    'auto_prepare' => false, // 100% Alami, dilarang spawn instant unit
                    'allow_capital_conquest' => !empty($activeOrder['allow_capital_conquest']),
                ]);
                if (!empty($nextWave['status']) && $nextWave['status'] === 'success') {
                    $curLoyalty = round((float)($tCheck[0]['loyalty'] ?? 100));
                    return "Dispatched next conquest wave to locked target '{$tCheck[0]['vname']}' (Loyalty: {$curLoyalty}%)";
                }
                return "Gagal meluncurkan gelombang penaklukan: " . ($nextWave['message'] ?? 'Unknown error');
            }
        }

        $maxVillages = (int)self::getConfig('BOT_AI_MAX_VILLAGES', 2);
        if ($maxVillages <= 1) {
            return null;
        }

        // 1. Check total villages owned by this bot
        $userVillages = $database->getProfileVillages($uid);
        $villageCount = is_array($userVillages) ? count($userVillages) : 1;
        if ($villageCount >= $maxVillages) {
            return null; // Already reached max villages configured by admin
        }

        // 2. Check Residence, Palace, or Command Center level
        $rsLevel = self::getBuildingLevel($wid, 25, $bot['fdata'] ?? []);
        $palaceLevel = self::getBuildingLevel($wid, 26, $bot['fdata'] ?? []);
        $ccLevel = self::getBuildingLevel($wid, 44, $bot['fdata'] ?? []);

        $allowedSlots = 0;
        if ($rsLevel >= 20) {
            $allowedSlots = 2;
        } elseif ($rsLevel >= 10) {
            $allowedSlots = 1;
        }
        if ($palaceLevel >= 20) {
            $allowedSlots = max($allowedSlots, 3);
        } elseif ($palaceLevel >= 15) {
            $allowedSlots = max($allowedSlots, 2);
        } elseif ($palaceLevel >= 10) {
            $allowedSlots = max($allowedSlots, 1);
        }
        if ($ccLevel >= 20) {
            $allowedSlots = max($allowedSlots, 3);
        } elseif ($ccLevel >= 15) {
            $allowedSlots = max($allowedSlots, 2);
        } elseif ($ccLevel >= 10) {
            $allowedSlots = max($allowedSlots, 1);
        }

        if ($allowedSlots < 1) {
            return null; // Residence/Palace not yet level 10
        }

        // 3. Check used expansion slots
        $vFields = method_exists($database, 'getVillageFields') ? $database->getVillageFields($wid, 'exp1, exp2, exp3', false) : null;
        $usedSlots = 0;
        if (!empty($vFields['exp1']) && (int)$vFields['exp1'] > 0) $usedSlots++;
        if (!empty($vFields['exp2']) && (int)$vFields['exp2'] > 0) $usedSlots++;
        if (!empty($vFields['exp3']) && (int)$vFields['exp3'] > 0) $usedSlots++;

        $freeSlots = $allowedSlots - $usedSlots;
        if ($freeSlots <= 0) {
            return null; // No free expansion slot in this village
        }

        // 4. Check existing Chiefs & Settlers
        $unitRow = $database->query_return("SELECT u{$chiefUnit} as c FROM " . TB_PREFIX . "units WHERE vref = $wid");
        $homeChiefs = (int)($unitRow[0]['c'] ?? 0);

        $trainRow = $database->query_return("
            SELECT SUM(amt) as queued FROM " . TB_PREFIX . "training
            WHERE vref = $wid AND unit = $chiefUnit
        ");
        $queuedChiefs = (int)($trainRow[0]['queued'] ?? 0);

        $marchingChiefsRow = $database->query_return("
            SELECT COUNT(*) as cnt FROM " . TB_PREFIX . "movement m
            JOIN " . TB_PREFIX . "attacks a ON m.ref = a.id
            WHERE m.from = $wid AND m.proc = 0 AND a.t9 > 0
        ");
        $marchingChiefs = (int)($marchingChiefsRow[0]['cnt'] ?? 0);

        $settlerUnit = $tribe * 10;
        $settlerRow = $database->query_return("SELECT u{$settlerUnit} as s FROM " . TB_PREFIX . "units WHERE vref = $wid");
        $homeSettlers = (int)($settlerRow[0]['s'] ?? 0);
        $settlerTrainRow = $database->query_return("
            SELECT SUM(amt) as queued FROM " . TB_PREFIX . "training
            WHERE vref = $wid AND unit = $settlerUnit
        ");
        $queuedSettlers = (int)($settlerTrainRow[0]['queued'] ?? 0);
        $settlersInTransit = $database->query_return("
            SELECT COUNT(*) as cnt FROM " . TB_PREFIX . "movement
            WHERE `from` = $wid AND sort_type = 5 AND proc = 0
        ");
        $marchingSettlers = !empty($settlersInTransit[0]['cnt']) ? (int)$settlersInTransit[0]['cnt'] * 3 : 0;
        $totalSettlers = $homeSettlers + $queuedSettlers + $marchingSettlers;
        $settlerSlotsUsed = (int)ceil($totalSettlers / 3);

        $occupiedSlots = $homeChiefs + $queuedChiefs + $marchingChiefs + $settlerSlotsUsed;

        // 5. Research Chief in Academy if not yet researched
        $tdataRow = $database->query_return("SELECT t{$chiefUnit} FROM " . TB_PREFIX . "tdata WHERE vref = $wid LIMIT 1");
        $isResearched = !empty($tdataRow[0]['t' . $chiefUnit]);

        if (!$isResearched) {
            // Check if Chief research is already running in Academy
            $resRow = $database->query_return("
                SELECT id, timestamp FROM " . TB_PREFIX . "research
                WHERE vref = $wid AND tech = 't{$chiefUnit}'
                LIMIT 1
            ");
            if (!empty($resRow)) {
                $remaining = max(0, (int)$resRow[0]['timestamp'] - time());
                return "Chief research in progress in Academy (ready in " . round($remaining / 60) . " mins)";
            }

            // Check prerequisites: Academy 20, Rally Point 10 (or 5 for Teutons)
            $acLevel = self::getBuildingLevel($wid, 22, $bot['fdata'] ?? []);
            if ($acLevel < 20) {
                return null; // Academy not yet level 20
            }
            $rpLevel = self::getBuildingLevel($wid, 16, $bot['fdata'] ?? []);
            $rpReq = ($tribe === 2) ? 5 : 10;
            if ($rpLevel < $rpReq) {
                return null; // Rally Point not yet required level
            }

            // Check if Academy is currently busy researching another unit
            $busyResearch = $database->query_return("
                SELECT id FROM " . TB_PREFIX . "research
                WHERE vref = $wid
                LIMIT 1
            ");
            if (!empty($busyResearch)) {
                return null; // Academy busy
            }

            // Load research cost
            global ${'r' . $chiefUnit};
            if (!isset(${'r' . $chiefUnit})) {
                @include_once __DIR__ . '/Data/resdata.php';
            }
            $rData = ${'r' . $chiefUnit} ?? null;
            if (!is_array($rData)) {
                return null;
            }

            $curRes = method_exists($database, 'getVillageFields') ? $database->getVillageFields($wid, 'wood, clay, iron, crop', false) : null;
            $curWood = (float)($curRes['wood'] ?? $bot['wood'] ?? 0);
            $curClay = (float)($curRes['clay'] ?? $bot['clay'] ?? 0);
            $curIron = (float)($curRes['iron'] ?? $bot['iron'] ?? 0);
            $curCrop = (float)($curRes['crop'] ?? $bot['crop'] ?? 0);

            $wCost = (int)$rData['wood'];
            $cCost = (int)$rData['clay'];
            $iCost = (int)$rData['iron'];
            $crCost = (int)$rData['crop'];

            if ($curWood >= $wCost && $curClay >= $cCost && $curIron >= $iCost && $curCrop >= $crCost) {
                $database->modifyResource($wid, $wCost, $cCost, $iCost, $crCost, 0);

                global $bid22;
                if (!isset($bid22)) {
                    @include_once __DIR__ . '/Data/buidata.php';
                }
                $speed = defined('SPEED') ? max(1, (float)SPEED) : 1.0;
                $acFactor = isset($bid22[20]['attri']) ? ($bid22[20]['attri'] / 100.0) : 0.33;
                $duration = max(60, (int)round(($rData['time'] * $acFactor) / $speed));
                $finishTime = time() + $duration;

                $database->addResearch($wid, "t" . $chiefUnit, $finishTime);
                $chiefName = self::getUnitName($chiefUnit);
                return "Started natural research for {$chiefName} (u{$chiefUnit}) in Academy (duration: " . round($duration / 60) . " mins, cost: {$wCost}w, {$cCost}c, {$iCost}i, {$crCost}cr)";
            }

            return null; // Saving resources for Chief research
        }

        // 6. Chief is Researched! Train Chief in Residence / Palace / Command Center
        if ($occupiedSlots < $freeSlots && ($homeChiefs + $queuedChiefs + $marchingChiefs) < 1) {
            global ${'u' . $chiefUnit};
            if (!isset(${'u' . $chiefUnit})) {
                @include_once __DIR__ . '/Data/unitdata.php';
            }
            $uData = ${'u' . $chiefUnit} ?? null;
            if (is_array($uData)) {
                $curRes = method_exists($database, 'getVillageFields') ? $database->getVillageFields($wid, 'wood, clay, iron, crop', false) : null;
                $curWood = (float)($curRes['wood'] ?? $bot['wood'] ?? 0);
                $curClay = (float)($curRes['clay'] ?? $bot['clay'] ?? 0);
                $curIron = (float)($curRes['iron'] ?? $bot['iron'] ?? 0);
                $curCrop = (float)($curRes['crop'] ?? $bot['crop'] ?? 0);

                $wCost = (int)$uData['wood'];
                $cCost = (int)$uData['clay'];
                $iCost = (int)$uData['iron'];
                $crCost = (int)$uData['crop'];

                if ($curWood >= $wCost && $curClay >= $cCost && $curIron >= $iCost && $curCrop >= $crCost) {
                    $database->modifyResource($wid, $wCost, $cCost, $iCost, $crCost, 0);

                    $speed = defined('SPEED') ? max(1, (float)SPEED) : 1.0;
                    $baseTime = (int)($uData['time'] ?? 90700);
                    $effectiveLvl = max($rsLevel, max($palaceLevel, $ccLevel));
                    $resBonus = pow(0.95, max(0, $effectiveLvl - 1));
                    $duration = max(60, (int)round(($baseTime * $resBonus) / $speed));

                    $now = time();
                    $lastQueue = $database->query_return("
                        SELECT timestamp FROM " . TB_PREFIX . "training
                        WHERE vref = $wid AND unit IN ($chiefUnit, $settlerUnit)
                        ORDER BY timestamp DESC LIMIT 1
                    ");
                    $startTime = !empty($lastQueue) ? max($now, (int)$lastQueue[0]['timestamp']) : $now;
                    $endTime = $startTime + $duration;

                    $unitPop = (int)($uData['pop'] ?? 1);
                    $database->query("
                        INSERT INTO " . TB_PREFIX . "training (vref, unit, amt, pop, timestamp, eachtime, timestamp2)
                        VALUES ($wid, $chiefUnit, 1, $unitPop, $endTime, $duration, $startTime + $duration)
                    ");

                    $chiefName = self::getUnitName($chiefUnit);
                    return "Trained {$chiefName} (u{$chiefUnit}) in Residence/Palace (queued, ready in " . round($duration / 60) . " mins, cost: {$wCost}w, {$cCost}c, {$iCost}i, {$crCost}cr)";
                }
            }
        }

        // 7. If Chief is currently in training, report progress
        if ($homeChiefs < 1) {
            if ($queuedChiefs > 0) {
                $trainRow = $database->query_return("SELECT timestamp FROM " . TB_PREFIX . "training WHERE vref = $wid AND unit = $chiefUnit ORDER BY timestamp ASC LIMIT 1");
                $remaining = !empty($trainRow) ? max(0, (int)$trainRow[0]['timestamp'] - time()) : 0;
                return "Chief currently in training in Residence/Palace (completes in " . round($remaining / 60) . " mins)";
            }
            return null;
        }

        // 8. Chief is at home! Prepare Conquest Expedition
        if ($marchingChiefs > 0) {
            return "Conquest expedition currently in transit / marching with Chief";
        }

        if (self::isNightTime()) {
            return "Chief ready at home; waiting for morning daylight before launching conquest march";
        }

        // Check Culture Points requirement
        $mode = defined('CP') ? (int)CP : 1;
        global ${'cp' . $mode};
        if (!isset(${'cp' . $mode})) {
            @include_once __DIR__ . '/Data/cp.php';
        }
        $cpTable = ${'cp' . $mode} ?? $GLOBALS['cp1'] ?? [];
        $targetVillageIndex = $villageCount + 1;
        $neededCP = (int)($cpTable[$targetVillageIndex] ?? 2000);
        $userCP = (int)$database->getUserField($uid, 'cp', 0);

        if ($userCP < $neededCP) {
            return "Chief ready at home, awaiting Culture Points: {$userCP}/{$neededCP} CP needed for village #{$targetVillageIndex}";
        }

        // Escort army check: ensure sufficient combat escort so Chief survives
        $minEscort = (int)self::getConfig('BOT_AI_CONQUEST_MIN_ESCORT', 80);
        $massArmyFirst = (bool)self::getConfig('BOT_AI_MASS_ARMY_FIRST', false);
        $massArmyMinTroops = max(50, (int)self::getConfig('BOT_AI_MASS_ARMY_MIN_TROOPS', 1000));
        if ($massArmyFirst) {
            $minEscort = max($minEscort, min(1000, (int)round($massArmyMinTroops * 0.5)));
        }
        $homeReserve = self::getHomeReserve((int)($bot['pop'] ?? 50));

        $unitsRow = $database->query_return("SELECT * FROM " . TB_PREFIX . "units WHERE vref = $wid LIMIT 1");
        if (empty($unitsRow[0])) return null;
        $uRow = $unitsRow[0];

        // Pasukan pengawal WAJIB prajurit tempur aktif (infantri/kavaleri).
        // Senjata pengepungan (ketapel/ram) BUKAN pengawal dan tidak dihitung dalam kuota proteksi Chief!
        $offensiveUnits = self::getOffensiveUnits($tribe, false);
        $basicUnit = self::getTribeBasicUnit($tribe);
        $homeBasic = (int)($uRow['u' . $basicUnit] ?? 0);
        $availBasic = max(0, $homeBasic - $homeReserve);

        $dispatched = [];
        $dispatchedSpeeds = [];
        $totalEscort = 0;

        foreach ($offensiveUnits as $uNum) {
            if ($uNum === $chiefUnit || $uNum === $settlerUnit) continue;
            $cnt = (int)($uRow['u' . $uNum] ?? 0);
            if ($uNum === $basicUnit) {
                $cnt = $availBasic;
            }
            if ($cnt > 0) {
                $dispatched[$uNum] = $cnt;
                $dispatchedSpeeds[] = self::getUnitSpeed($uNum);
                $totalEscort += $cnt;
            }
        }

        if ($totalEscort < $minEscort) {
            return "Chief ready at home, amassing escort army: {$totalEscort}/{$minEscort} combat troops ready (preserving {$homeReserve} garrison reserve)";
        }

        // 9. Target Village Selection
        $fromCoor = $database->getCoor($wid);
        if (!$fromCoor) return null;
        $fromX = (int)$fromCoor['x'];
        $fromY = (int)$fromCoor['y'];

        $maxDist = (float)self::getConfig('BOT_AI_CONQUEST_MAX_DISTANCE', 200.0);
        $prioritizePlayers = (bool)self::getConfig('BOT_AI_CONQUEST_PRIORITIZE_PLAYERS', true);
        $botAlliance = (int)($bot['alliance'] ?? 0);

        $bastionWref = class_exists('Bastion') ? Bastion::BASTION_WREF : 20201;
        $candidates = $database->query_return("
            SELECT v.wref, v.name as vname, v.owner, v.pop, v.capital, v.loyalty,
                   u.username, u.tribe as dtribe, u.alliance as dally, u.access, u.protect, u.is_bot, u.email, u.desc1, u.desc2,
                   (SELECT COUNT(*) FROM " . TB_PREFIX . "vdata WHERE owner = v.owner) as owner_villages
            FROM " . TB_PREFIX . "vdata v
            JOIN " . TB_PREFIX . "users u ON v.owner = u.id
            WHERE v.wref != $wid
              AND v.wref != $bastionWref
              AND v.owner != $uid
              AND v.capital = 0
              AND v.name != 'WW Buildingplan'
              AND v.owner > 4
              AND u.id NOT IN (1, 2, 4, 5, 91016)
              AND u.username NOT IN ('Gembong Bandit', 'Klan Assassin', 'Penjaga Kuno')
              AND u.email NOT LIKE '%bandit@system%'
              AND u.email NOT LIKE '%assassin@syndicate%'
              AND v.wref NOT IN (SELECT wref FROM " . TB_PREFIX . "bandit_camps WHERE status = 1)
              AND u.access != 0 AND " . ((defined('ADMIN_ALLOW_INCOMING_RAIDS') && ADMIN_ALLOW_INCOMING_RAIDS) ? "(u.access < 8 OR u.access = 9)" : "u.access < 8") . "
              AND (u.protect IS NULL OR u.protect < " . time() . ")
        ");

        if (empty($candidates)) {
            return "Chief ready at home with {$totalEscort} escort troops; searching for valid non-capital target villages";
        }

        $playerCandidates = [];
        $botCandidates = [];
        $ongoingConquests = [];

        foreach ($candidates as $cand) {
            $toWid = (int)$cand['wref'];
            if (self::isProtectedSpecialTarget($toWid)) continue;
            $toCoor = $database->getCoor($toWid);
            if (!$toCoor) continue;
            $dist = self::getDistance($fromX, $fromY, (int)$toCoor['x'], (int)$toCoor['y']);
            if ($dist > $maxDist) continue;
            if ((int)$cand['owner_villages'] <= 1) continue; // Cannot take player's last village

            if ($botAlliance > 0 && (int)$cand['dally'] === $botAlliance) {
                continue; // Do not attack alliance members
            }

            $isBot = (!empty($cand['is_bot']) ||
                      strpos((string)($cand['email'] ?? ''), '@bot.travianz') !== false ||
                      strpos((string)($cand['desc1'] ?? ''), '[#BOT]') !== false ||
                      strpos((string)($cand['desc2'] ?? ''), '[#BOT]') !== false ||
                      strpos((string)($cand['username'] ?? ''), 'Bot_') === 0);

            // Anti-Dogpiling untuk ekspedisi Chief ke desa pemain manusia:
            // Cegah banyak bot mengirim serangan Chief ke desa yang sama secara serentak
            if (!$isBot) {
                $maxGangAttacks = (int)self::getConfig('BOT_AI_GANG_ATTACK_MAX', 1);
                if (self::getActiveIncomingBotAttacks($toWid) >= $maxGangAttacks) {
                    continue;
                }
            }

            $loyalty = (float)($cand['loyalty'] ?? 100);
            $cand['dist'] = $dist;
            $cand['is_bot_target'] = $isBot;

            // 1. TOP PRIORITY: Ongoing conquest!
            // If loyalty < 100, someone (or this bot) is already reducing loyalty. Lock on until 0%!
            if ($loyalty < 100) {
                $cand['ongoing_score'] = (100.0 - $loyalty) * 100 + (!$isBot ? 5000 : 0);
                $ongoingConquests[] = $cand;
            } elseif (!$isBot) {
                $playerCandidates[] = $cand;
            } else {
                $botCandidates[] = $cand;
            }
        }

        $bestCandidate = null;

        // A. Jika ada penaklukan yang sedang berjalan (loyalitas < 100%), kunci target sampai tuntas 0%
        if (!empty($ongoingConquests)) {
            usort($ongoingConquests, function($a, $b) {
                return $b['ongoing_score'] <=> $a['ongoing_score'];
            });
            $bestCandidate = $ongoingConquests[0];
        } elseif (!empty($playerCandidates)) {
            // B. Utamakan desa ke-2 atau ke-3 pemain manusia dulu, scan semua lalu pilih RANDOM (bukan hanya yang dekat)
            $bestCandidate = $playerCandidates[array_rand($playerCandidates)];
        } elseif (!empty($botCandidates)) {
            // C. Jika belum ada desa non-capital pemain manusia, pilih random dari desa ke-2 sesama bot
            $bestCandidate = $botCandidates[array_rand($botCandidates)];
        }

        if (!$bestCandidate) {
            return "Chief ready with {$totalEscort} escort troops; no valid target in range ({$maxDist} tiles)";
        }

        // 10. Assemble & Dispatch Expedition
        // Add 1 Chief
        $dispatched[$chiefUnit] = 1;
        $dispatchedSpeeds[] = self::getUnitSpeed($chiefUnit);

        // Tambahkan senjata pengepungan (Rams / Ketapel) yang tersedia di desa untuk bantuan meruntuhkan Istana/Residensi
        $siegeUnits = self::getSiegeUnits($tribe);
        foreach ($siegeUnits as $sUnit) {
            $sCnt = (int)($uRow['u' . $sUnit] ?? 0);
            if ($sCnt > 0) {
                $takeSiege = min($sCnt, 50);
                $dispatched[$sUnit] = $takeSiege;
                $dispatchedSpeeds[] = self::getUnitSpeed($sUnit);
            }
        }

        // Hero participation: if bot hero is alive and stationed at home
        $sendHero = 0;
        if (!empty($uRow['hero']) && (int)$uRow['hero'] > 0) {
            $hCheck = $database->query_return("SELECT heroid, health, dead FROM " . TB_PREFIX . "hero WHERE uid = $uid AND dead = 0 LIMIT 1");
            if (!empty($hCheck[0]) && (int)$hCheck[0]['dead'] === 0 && (float)$hCheck[0]['health'] >= 30) {
                $sendHero = 1;
            }
        }

        // Deduct troops from bot village
        $unitNums = array_keys($dispatched);
        $amounts = array_values($dispatched);
        $modes = array_fill(0, count($amounts), 0);
        $database->modifyUnit($wid, $unitNums, $amounts, $modes);
        if ($sendHero) {
            $database->query("UPDATE " . TB_PREFIX . "units SET hero = hero - 1 WHERE vref = $wid AND hero > 0");
        }

        // Map to t1..t10 for addAttack
        $t = array_fill(1, 10, 0);
        $baseUnit = ($tribe - 1) * 10;
        foreach ($dispatched as $uNum => $cnt) {
            $slot = $uNum - $baseUnit;
            if ($slot >= 1 && $slot <= 10) {
                $t[$slot] = $cnt;
            }
        }

        // Catapult targeting: target Residence (25) and Palace (26)
        $ctar1 = 0;
        $ctar2 = 0;
        if (!empty($t[8]) && $t[8] > 0) {
            $ctar1 = 25; // Residence
            $ctar2 = 26; // Palace
        }

        // Travel time based on slowest marching unit
        $marchSpeed = !empty($dispatchedSpeeds) ? min($dispatchedSpeeds) : 4;
        $speedMultiplier = defined('INCREASE_SPEED') ? max(1, (float)INCREASE_SPEED) : (defined('SPEED') ? max(1, (float)SPEED) : 1.0);
        $duration = max(30, (int)round(($bestCandidate['dist'] / $marchSpeed) * 3600 / $speedMultiplier));

        // Create Attack: Normal Attack (type = 3) is REQUIRED for chief loyalty reduction!
        $attackId = $database->addAttack(
            $wid,
            $t[1], $t[2], $t[3], $t[4], $t[5], $t[6], $t[7], $t[8], $t[9], $t[10], $sendHero,
            3, // Normal Attack (Wajib tipe 3)
            $ctar1, $ctar2,
            0
        );

        if (!$attackId) {
            // Rollback on failure
            $database->modifyUnit($wid, $unitNums, $amounts, array_fill(0, count($amounts), 1));
            if ($sendHero) {
                $database->query("UPDATE " . TB_PREFIX . "units SET hero = 1 WHERE vref = $wid");
            }
            return null;
        }

        // Dispatch movement (sort_type = 3 for attack)
        $database->addMovement(
            3,
            $wid,
            $bestCandidate['wref'],
            $attackId,
            time(),
            time() + $duration
        );

        $targetTypeLabel = $bestCandidate['is_bot_target'] ? "Desa Bot" : "Pemain Manusia";
        $chiefName = self::getUnitName($chiefUnit);
        $catStr = (!empty($t[8]) && $t[8] > 0) ? " + {$t[8]} Ketapel (Target: Padepokan/Istana)" : "";
        $heroStr = $sendHero ? " + Hero" : "";

        return "🚩 Ekspedisi Penaklukan Diberangkatkan! 1 {$chiefName} + {$totalEscort} Pasukan Pengawal{$catStr}{$heroStr} menyerbu {$bestCandidate['vname']} ({$bestCandidate['username']} - {$targetTypeLabel}, Loyalitas: " . round($bestCandidate['loyalty']) . "%) - Jarak: " . round($bestCandidate['dist'], 1) . " kotak (tiba dlm " . round($duration / 60) . " menit)";
    }

    /**
     * Automated Player Oasis Conquest:
     * Actively sends Normal Attack (type 3) with Hero + offensive escort to seize
     * occupied oases owned by human players (is_bot = 0) within the village's 7x7 radius.
     * Oases already occupied by bots (is_bot = 1) are strictly left untouched.
     */
    public static function processOasisConquest(array $bot): ?string {
        global $database;

        if (!self::getConfig('BOT_AI_OASIS_CONQUEST_ENABLED', true)) {
            return null;
        }

        if (self::isNightTime()) {
            return null;
        }

        $uid = (int)($bot['uid'] ?? $bot['id'] ?? 0);
        $wid = (int)($bot['wref'] ?? $bot['wid'] ?? 0);
        $tribe = (int)($bot['tribe'] ?? 0);
        $pop = (int)($bot['pop'] ?? 0);
        $botAlliance = (int)($bot['alliance'] ?? 0);

        if ($uid <= 0 || $wid <= 0 || $tribe <= 0) {
            return null;
        }

        // 1. Check hero availability (alive, healthy >= 40%, stationed at home)
        $hCheck = $database->query_return("SELECT heroid, level, health, dead FROM " . TB_PREFIX . "hero WHERE uid = $uid AND dead = 0 LIMIT 1");
        if (empty($hCheck[0]) || (float)$hCheck[0]['health'] < 40) {
            return null;
        }
        $heroLevel = (int)($hCheck[0]['level'] ?? 0);

        $tribeUnits = self::getTribeUnits($tribe);
        $unitCols = array_map(function($u) { return 'u' . $u; }, $tribeUnits['all']);
        $colsSql = implode(', ', $unitCols);
        $uRes = $database->query_return("SELECT {$colsSql}, hero FROM " . TB_PREFIX . "units WHERE vref = $wid LIMIT 1");
        if (empty($uRes[0]) || (int)($uRes[0]['hero'] ?? 0) <= 0) {
            return null;
        }
        $homeUnits = $uRes[0];

        // 2. Check available oasis slots for this village (Hero's Mansion OR Hero Level)
        $heroMansionLevel = 0;
        $fields = $database->getResourceLevel($wid);
        if (is_array($fields)) {
            for ($i = 19; $i <= 38; $i++) {
                if (isset($fields['f' . $i . 't']) && (int)$fields['f' . $i . 't'] === 37) {
                    $heroMansionLevel = (int)($fields['f' . $i] ?? 0);
                    break;
                }
            }
        }
        $mansionSlots = (int)floor(($heroMansionLevel - 5) / 5);
        $heroSlots = (int)floor(($heroLevel - 5) / 5);
        $maxOases = min(3, max(0, $mansionSlots, $heroSlots));

        if ($maxOases <= 0 || $database->VillageOasisCount($wid) >= $maxOases) {
            return null;
        }

        // 3. Find occupied oases within 7x7 radius owned ONLY by human players (is_bot = 0)
        $botCoor = $database->getCoor($wid);
        if (!$botCoor) {
            return null;
        }
        $bx = (int)$botCoor['x'];
        $by = (int)$botCoor['y'];
        $worldMax = defined('WORLD_MAX') ? (int)WORLD_MAX : 400;
        $maxWrap = 2 * $worldMax + 1;
        $now = time();

        $allyCond = ($botAlliance > 0) ? "AND u.alliance != $botAlliance" : "";
        $candidates = $database->query_return("
            SELECT o.wref, o.owner, o.loyalty, o.conqured, w.x, w.y, u.username, u.protect
            FROM " . TB_PREFIX . "odata o
            JOIN " . TB_PREFIX . "wdata w ON w.id = o.wref
            JOIN " . TB_PREFIX . "users u ON u.id = o.owner
            WHERE o.conqured != 0
              AND o.owner > 5
              AND o.owner != $uid
              AND u.is_bot = 0
              AND u.protect <= $now
              $allyCond
        ");

        if (empty($candidates)) {
            return null;
        }

        $validTargets = [];
        foreach ($candidates as $cand) {
            $ox = (int)$cand['x'];
            $oy = (int)$cand['y'];
            $dx = min(abs($bx - $ox), abs($maxWrap - abs($bx - $ox)));
            $dy = min(abs($by - $oy), abs($maxWrap - abs($by - $oy)));

            if ($dx > 3 || $dy > 3) {
                continue; // Outside 7x7 oasis conquest range
            }

            $oasisWref = (int)$cand['wref'];
            $ownerUid = (int)$cand['owner'];
            $ownerName = (string)$cand['username'];

            if (self::getTargetProtectionReason($oasisWref, $ownerUid, $ownerName, 3) !== null) {
                continue;
            }

            // Skip if an attack from this village is already marching to this oasis
            $inFlight = $database->query_return("
                SELECT COUNT(*) as cnt
                FROM " . TB_PREFIX . "movement
                WHERE `from` = $wid AND `to` = $oasisWref AND sort_type = 3 AND proc = 0
            ");
            if (!empty($inFlight[0]['cnt']) && (int)$inFlight[0]['cnt'] > 0) {
                continue;
            }

            $cand['dist'] = round(sqrt($dx * $dx + $dy * $dy), 1);
            $validTargets[] = $cand;
        }

        if (empty($validTargets)) {
            return null;
        }

        // Prioritize lowest loyalty first, then closest distance
        usort($validTargets, function($a, $b) {
            $loyCmp = (int)$a['loyalty'] <=> (int)$b['loyalty'];
            if ($loyCmp !== 0) {
                return $loyCmp;
            }
            return $a['dist'] <=> $b['dist'];
        });

        // 4. Calculate deployable offensive combat troops while preserving home garrison reserve
        $offensiveUnits = self::getOffensiveUnits($tribe, false);
        $availableOff = [];
        $totalOffAvailable = 0;
        foreach ($offensiveUnits as $uNum) {
            $cnt = (int)($homeUnits['u' . $uNum] ?? 0);
            if ($cnt > 0) {
                $availableOff[$uNum] = $cnt;
                $totalOffAvailable += $cnt;
            }
        }

        $ramNum = $tribeUnits['ram'] ?? null;
        $catNum = $tribeUnits['catapult'] ?? null;
        $siegeUnits = array_values(array_filter([$ramNum, $catNum]));
        $scoutU = $tribeUnits['scout'] ?? 0;
        $chiefU = self::getChiefUnit($tribe);
        $settlerU = $tribe * 10;

        $totalDefensiveAtHome = 0;
        foreach ($tribeUnits['all'] as $uNum) {
            if (!in_array($uNum, $offensiveUnits, true) && !in_array($uNum, $siegeUnits, true)) {
                if ($uNum === $scoutU || $uNum === $settlerU || $uNum === $chiefU) continue;
                $totalDefensiveAtHome += (int)($homeUnits['u' . $uNum] ?? 0);
            }
        }

        $homeReserve = max(10, (int)round($pop * 0.12));
        $defenseDeficit = max(0, $homeReserve - $totalDefensiveAtHome);
        $deployableCombat = max(0, $totalOffAvailable - $defenseDeficit);

        $target = $validTargets[0];
        $targetWref = (int)$target['wref'];
        $oasisTroops = (int)$database->countOasisTroops($targetWref, false);
        $minRequired = max(15, (int)ceil($oasisTroops * 1.5));

        if ($deployableCombat < $minRequired) {
            return null; // Not enough offensive escort to safely seize this player's oasis
        }

        // Dispatch up to 80% of deployable offensive force (at least minRequired) + Hero
        $sendCount = max($minRequired, (int)round($deployableCombat * 0.8));
        $sendCount = min($deployableCombat, $sendCount);

        $dispatched = [];
        $dispatchedSpeeds = [];
        $remaining = $sendCount;
        foreach ($availableOff as $uNum => $cnt) {
            if ($remaining <= 0) break;
            $take = min($cnt, $remaining);
            if ($take > 0) {
                $dispatched[$uNum] = $take;
                $dispatchedSpeeds[] = self::getUnitSpeed($uNum);
                $remaining -= $take;
            }
        }

        if (empty($dispatched)) {
            return null;
        }

        // Deduct troops & hero
        $unitNums = array_keys($dispatched);
        $amounts = array_values($dispatched);
        $database->modifyUnit($wid, $unitNums, $amounts, array_fill(0, count($amounts), 0));
        $database->query("UPDATE " . TB_PREFIX . "units SET hero = hero - 1 WHERE vref = $wid AND hero > 0");

        $t = array_fill(1, 10, 0);
        $baseUnit = ($tribe - 1) * 10;
        foreach ($dispatched as $uNum => $cnt) {
            $slot = $uNum - $baseUnit;
            if ($slot >= 1 && $slot <= 10) {
                $t[$slot] = $cnt;
            }
        }

        $marchSpeed = !empty($dispatchedSpeeds) ? min($dispatchedSpeeds) : 6;
        $incSpeed = defined('INCREASE_SPEED') ? max(1, (int)INCREASE_SPEED) : 1;
        $duration = max(30, (int)round(($target['dist'] / $marchSpeed) * 3600 / $incSpeed));

        // Normal Attack (attack_type = 3) + Hero (t11 = 1) is required to reduce oasis loyalty / conquer
        $attackId = $database->addAttack(
            $wid,
            $t[1], $t[2], $t[3], $t[4], $t[5], $t[6], $t[7], $t[8], $t[9], $t[10], 1,
            3,
            0, 0, 0
        );

        if (!$attackId) {
            $database->modifyUnit($wid, $unitNums, $amounts, array_fill(0, count($amounts), 1));
            $database->query("UPDATE " . TB_PREFIX . "units SET hero = 1 WHERE vref = $wid");
            return null;
        }

        $database->addMovement(3, $wid, $targetWref, $attackId, time(), time() + $duration);
        $totalEscort = array_sum($dispatched);

        return "🏝️ Perebutan Oasis Player! Hero + {$totalEscort} pasukan menyerang oasis milik {$target['username']} ({$target['x']}|{$target['y']}, Loyalitas: {$target['loyalty']}%) - jarak {$target['dist']} kotak";
    }

    /**
     * Get real-time status of Chief conquest progression for ACP dashboard.
     */
    public static function getConquestStatus(int $uid, int $wid, int $tribe): array {
        global $database;

        $userVillages = $database->getProfileVillages($uid);
        $villageCount = is_array($userVillages) ? count($userVillages) : 1;
        $maxVillages = (int)self::getConfig('BOT_AI_MAX_VILLAGES', 2);
        $chiefUnit = self::getChiefUnit($tribe);

        if ($chiefUnit <= 0) {
            return [
                'conquest_enabled' => false,
                'status_text' => 'Nonaktif (Suku tidak memiliki Chief)',
            ];
        }

        $chiefName = self::getUnitName($chiefUnit);
        $acLevel = self::getBuildingLevel($wid, 22);
        $rpLevel = self::getBuildingLevel($wid, 16);
        $rsLevel = self::getBuildingLevel($wid, 25);
        $palaceLevel = self::getBuildingLevel($wid, 26);
        $ccLevel = self::getBuildingLevel($wid, 44);
        $rpReq = ($tribe === 2) ? 5 : 10;

        $tdataRow = $database->query_return("SELECT t{$chiefUnit} FROM " . TB_PREFIX . "tdata WHERE vref = $wid LIMIT 1");
        $isResearched = !empty($tdataRow[0]['t' . $chiefUnit]);

        $resRow = $database->query_return("
            SELECT id, timestamp FROM " . TB_PREFIX . "research
            WHERE vref = $wid AND tech = 't{$chiefUnit}'
            LIMIT 1
        ");
        $isResearching = !empty($resRow);
        $resTime = $isResearching ? max(0, (int)$resRow[0]['timestamp'] - time()) : 0;

        $unitRow = $database->query_return("SELECT u{$chiefUnit} as c FROM " . TB_PREFIX . "units WHERE vref = $wid");
        $homeChiefs = (int)($unitRow[0]['c'] ?? 0);

        $trainRow = $database->query_return("
            SELECT amt, timestamp FROM " . TB_PREFIX . "training
            WHERE vref = $wid AND unit = $chiefUnit
            ORDER BY timestamp ASC LIMIT 1
        ");
        $queuedChiefs = !empty($trainRow) ? (int)$trainRow[0]['amt'] : 0;
        $trainTime = !empty($trainRow) ? max(0, (int)$trainRow[0]['timestamp'] - time()) : 0;

        $marchingRow = $database->query_return("
            SELECT m.moveid, m.endtime, w.x, w.y, v.name as target_name
            FROM " . TB_PREFIX . "movement m
            JOIN " . TB_PREFIX . "attacks a ON m.ref = a.id
            LEFT JOIN " . TB_PREFIX . "vdata v ON m.to = v.wref
            LEFT JOIN " . TB_PREFIX . "wdata w ON m.to = w.id
            WHERE m.from = $wid AND m.proc = 0 AND a.t9 > 0
            LIMIT 1
        ");
        $inProgress = !empty($marchingRow);
        $marchTime = $inProgress ? max(0, (int)$marchingRow[0]['endtime'] - time()) : 0;

        $mode = defined('CP') ? (int)CP : 1;
        global ${'cp' . $mode};
        if (!isset(${'cp' . $mode})) {
            @include_once __DIR__ . '/Data/cp.php';
        }
        $cpTable = ${'cp' . $mode} ?? $GLOBALS['cp1'] ?? [];
        $neededCP = (int)($cpTable[$villageCount + 1] ?? 2000);
        $userCP = (int)$database->getUserField($uid, 'cp', 0);

        $statusText = '';
        if ($villageCount >= $maxVillages) {
            $statusText = "✅ Memiliki $villageCount Desa (Maksimal)";
        } elseif ($inProgress) {
            $tName = $marchingRow[0]['target_name'] ?? 'Sasaran';
            $statusText = "⚔️ Menyerbu {$tName} dgn {$chiefName} (" . round($marchTime / 60) . "m)";
        } elseif ($homeChiefs >= 1) {
            if ($userCP < $neededCP) {
                $statusText = "⏳ {$chiefName} Siap (Menunggu CP: " . number_format($userCP) . "/" . number_format($neededCP) . ")";
            } else {
                $minEscort = (int)self::getConfig('BOT_AI_CONQUEST_MIN_ESCORT', 80);
                $vData = $database->query_return("SELECT pop FROM " . TB_PREFIX . "vdata WHERE wref = $wid LIMIT 1");
                $botPop = !empty($vData[0]) ? (int)$vData[0]['pop'] : 50;
                $homeReserve = self::getHomeReserve($botPop);

                $unitsRow = $database->query_return("SELECT * FROM " . TB_PREFIX . "units WHERE vref = $wid LIMIT 1");
                $uRow = !empty($unitsRow[0]) ? $unitsRow[0] : [];
                $offensiveUnits = self::getOffensiveUnits($tribe, true);
                $basicUnit = self::getTribeBasicUnit($tribe);
                $homeBasic = (int)($uRow['u' . $basicUnit] ?? 0);
                $availBasic = max(0, $homeBasic - $homeReserve);

                $totalEscort = 0;
                $settlerUnit = $tribe * 10;
                foreach ($offensiveUnits as $uNum) {
                    if ($uNum === $chiefUnit || $uNum === $settlerUnit) continue;
                    $cnt = (int)($uRow['u' . $uNum] ?? 0);
                    if ($uNum === $basicUnit) {
                        $cnt = $availBasic;
                    }
                    if ($cnt > 0) {
                        $totalEscort += $cnt;
                    }
                }

                if ($totalEscort < $minEscort) {
                    $statusText = "🚩 {$chiefName} Siap (Mempersiapkan pengawal: " . number_format($totalEscort) . "/{$minEscort} unit)";
                } elseif (self::isNightTime()) {
                    $statusText = "🌙 {$chiefName} & " . number_format($totalEscort) . " Pengawal Siap (Menunggu fajar pk 08:00 WIB)";
                } else {
                    $maxDist = (float)self::getConfig('BOT_AI_CONQUEST_MAX_DISTANCE', 200.0);
                    $fromCoor = $database->getCoor($wid);
                    $fromX = (int)($fromCoor['x'] ?? 0);
                    $fromY = (int)($fromCoor['y'] ?? 0);

                    $botAlliance = (int)$database->getUserField($uid, 'alliance', 0);
                    $adminRaids = (defined('ADMIN_ALLOW_INCOMING_RAIDS') && ADMIN_ALLOW_INCOMING_RAIDS);
                    $accessClause = $adminRaids ? "(u.access < 8 OR u.access = 9)" : "u.access < 8";

                    $bastionWref = class_exists('Bastion') ? Bastion::BASTION_WREF : 20201;
                    $candidates = $database->query_return("
                        SELECT v.wref, v.name as vname, u.alliance as dally, u.is_bot, u.email, u.desc1, u.desc2, u.username,
                               (SELECT COUNT(*) FROM " . TB_PREFIX . "vdata WHERE owner = v.owner) as owner_villages
                        FROM " . TB_PREFIX . "vdata v
                        JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                        WHERE v.wref != $wid
                          AND v.wref != $bastionWref
                          AND v.owner != $uid
                          AND v.capital = 0
                          AND v.name != 'WW Buildingplan'
                          AND v.owner > 4
                          AND u.id NOT IN (1, 2, 4, 5, 91016)
                          AND u.username NOT IN ('Gembong Bandit', 'Klan Assassin', 'Penjaga Kuno')
                          AND u.email NOT LIKE '%bandit@system%'
                          AND u.email NOT LIKE '%assassin@syndicate%'
                          AND v.wref NOT IN (SELECT wref FROM " . TB_PREFIX . "bandit_camps WHERE status = 1)
                          AND u.access != 0 AND {$accessClause}
                          AND (u.protect IS NULL OR u.protect < " . time() . ")
                    ");

                    $playerTargetCount = 0;
                    $botTargetCount = 0;
                    if (!empty($candidates)) {
                        foreach ($candidates as $cand) {
                            if (self::isProtectedSpecialTarget((int)$cand['wref'])) continue;
                            if ((int)$cand['owner_villages'] <= 1) continue;
                            if ($botAlliance > 0 && (int)($cand['dally'] ?? 0) === $botAlliance) continue;
                            $toCoor = $database->getCoor((int)$cand['wref']);
                            if (!$toCoor) continue;
                            $dist = self::getDistance($fromX, $fromY, (int)$toCoor['x'], (int)$toCoor['y']);
                            if ($dist <= $maxDist) {
                                $isBot = (!empty($cand['is_bot']) ||
                                          strpos((string)($cand['email'] ?? ''), '@bot.travianz') !== false ||
                                          strpos((string)($cand['desc1'] ?? ''), '[#BOT]') !== false ||
                                          strpos((string)($cand['desc2'] ?? ''), '[#BOT]') !== false ||
                                          strpos((string)($cand['username'] ?? ''), 'Bot_') === 0);
                                if ($isBot) {
                                    $botTargetCount++;
                                } else {
                                    $playerTargetCount++;
                                }
                            }
                        }
                    }

                    if ($playerTargetCount > 0) {
                        $statusText = "⚔️ {$chiefName} & " . number_format($totalEscort) . " Pengawal Siap ({$playerTargetCount} desa ke-2/3 player di radar {$maxDist} kotak - pilih acak saat siklus)";
                    } elseif ($botTargetCount > 0) {
                        $statusText = "⚔️ {$chiefName} & " . number_format($totalEscort) . " Pengawal Siap ({$botTargetCount} desa ke-2/3 bot di radar {$maxDist} kotak - pilih acak saat siklus)";
                    } else {
                        $statusText = "🚩 {$chiefName} & " . number_format($totalEscort) . " Pengawal Siap (Menunggu sasaran desa non-capital di radar {$maxDist} kotak)";
                    }
                }
            }
        } elseif ($queuedChiefs > 0) {
            $statusText = "🔨 Melatih {$chiefName} (" . round($trainTime / 60) . "m)";
        } elseif ($isResearched) {
            $statusText = "🏛️ {$chiefName} Diteliti (Menabung bahan pelatihan)";
        } elseif ($isResearching) {
            $statusText = "🔬 Riset {$chiefName} di Akademi (" . round($resTime / 60) . "m)";
        } elseif ($acLevel < 20 || $rpLevel < $rpReq) {
            $statusText = "🏗️ Prasyarat: Akademi Lvl {$acLevel}/20, Titik Temu Lvl {$rpLevel}/{$rpReq}";
        } else {
            $statusText = "📖 Siap Riset {$chiefName} di Akademi";
        }

        return [
            'conquest_enabled' => (bool)self::getConfig('BOT_AI_CONQUEST_ENABLED', true),
            'chief_unit' => $chiefUnit,
            'chief_name' => $chiefName,
            'chief_researched' => $isResearched,
            'chief_researching' => $isResearching,
            'chiefs_home' => $homeChiefs,
            'chiefs_queued' => $queuedChiefs,
            'in_progress' => $inProgress,
            'marching_moveid' => $inProgress ? (int)$marchingRow[0]['moveid'] : 0,
            'target_name' => $inProgress ? ($marchingRow[0]['target_name'] ?? 'Sasaran') : '',
            'status_text' => $statusText,
        ];
    }

    /**
     * Automated Nusantara Paranormal & Astral Spirits Management (Suku Nusantara - Tribe 10).
     * 100% Natural mechanics:
     * - Only applies to Nusantara tribe (tribe 10) with an existing Sanggar Paranormal (GID 51, lvl >= 1).
     * - Strictly respects maximum astral spirit capacity based on building level (Paranormal::getMaxCapacity).
     * - Consumes genuine village resources; leaves a safe economic reserve so village never starves.
     * - Incremental, natural summoning batches (1 to 2 spirits per cycle, organic cadence).
     * - Naturally activates Khodam Tuyul ritual (24h raid bounty) only when village has surplus resources and active raiding.
     */
    public static function processParanormal(array $bot): ?string {
        global $database;

        $tribe = (int)($bot['tribe'] ?? 0);
        if ($tribe !== 10) {
            return null;
        }

        if (!self::getConfig('BOT_AI_PARANORMAL_ENABLED', true)) {
            return null;
        }

        if (!class_exists('Paranormal')) {
            require_once __DIR__ . '/Paranormal.php';
        }

        $wid = (int)($bot['wref'] ?? $bot['wid'] ?? 0);
        if ($wid <= 0) {
            return null;
        }

        $spLevel = self::getBuildingLevel($wid, 51);
        if ($spLevel < 1) {
            return null;
        }

        Paranormal::ensureTableExists();
        $spirits = Paranormal::getVillageSpirits($wid);
        $maxCap = Paranormal::getMaxCapacity($spLevel);
        $usedSlots = Paranormal::getUsedSlots($spirits);
        $freeSlots = max(0, $maxCap - $usedSlots);

        // Fetch current village resources
        $vRes = method_exists($database, 'getVillageFields') ? $database->getVillageFields($wid, 'wood, clay, iron, crop', false) : null;
        $curWood = (float)($vRes['wood'] ?? $bot['wood'] ?? 0);
        $curClay = (float)($vRes['clay'] ?? $bot['clay'] ?? 0);
        $curIron = (float)($vRes['iron'] ?? $bot['iron'] ?? 0);
        $curCrop = (float)($vRes['crop'] ?? $bot['crop'] ?? 0);

        // Safe reserve: keep at least 100 of each resource so normal village production/building isn't halted
        $reserve = 100;
        $availWood = max(0, $curWood - $reserve);
        $availClay = max(0, $curClay - $reserve);
        $availIron = max(0, $curIron - $reserve);
        $availCrop = max(0, $curCrop - $reserve);

        // 1. Natural Khodam Tuyul Ritual Activation (+15% raid bounty for 24h)
        // Conditions: Sanggar Paranormal lvl >= 2, raid enabled, tuyul not active, plenty of surplus resources
        $attacksEnabled = (bool)self::getConfig('BOT_AI_ENABLE_ATTACKS', true);
        $tuyulUntil = (int)($spirits['tuyul_until'] ?? 0);
        $tuyulCost = Paranormal::$tuyulCost; // 500 wood, 500 clay, 500 iron, 1000 crop

        if ($attacksEnabled && $spLevel >= 2 && $tuyulUntil <= time()) {
            if ($availWood >= $tuyulCost['wood'] && $availClay >= $tuyulCost['clay'] && $availIron >= $tuyulCost['iron'] && $availCrop >= $tuyulCost['crop']) {
                // Organic activation chance
                if (rand(1, 100) <= 40) {
                    $database->modifyResource($wid, $tuyulCost['wood'], $tuyulCost['clay'], $tuyulCost['iron'], $tuyulCost['crop'], 0);
                    $newUntil = time() + Paranormal::$tuyulDuration;
                    $table = TB_PREFIX . "paranormal";
                    $database->query("UPDATE `$table` SET `tuyul_until` = $newUntil WHERE `vref` = $wid");
                    return "Activated Khodam Tuyul ritual (+15% raid bounty for 24 hours)";
                }
            }
        }

        // 2. Astral Spirits Summoning (Pocong, Kuntilanak, Genderuwo)
        if ($freeSlots <= 0) {
            return null; // Slot kapasitas penuh
        }

        // Natural cadence: don't summon on every single tick
        if (rand(1, 100) > 50) {
            return null;
        }

        // Build list of eligible spirits based on resources and slots
        $candidates = [];

        // Pocong (Type 1, 1 slot, def_i: 40, def_c: 20)
        $pCost = Paranormal::$spiritStats[1]['cost'];
        if ($freeSlots >= 1 && $availWood >= $pCost['wood'] && $availClay >= $pCost['clay'] && $availIron >= $pCost['iron'] && $availCrop >= $pCost['crop']) {
            $curP = (int)($spirits['pocong'] ?? 0);
            $curK = (int)($spirits['kuntilanak'] ?? 0);
            $weight = ($curP <= $curK) ? 2 : 1;
            for ($w = 0; $w < $weight; $w++) {
                $candidates[] = 1;
            }
        }

        // Kuntilanak (Type 2, 1 slot, def_i: 20, def_c: 60)
        $kCost = Paranormal::$spiritStats[2]['cost'];
        if ($freeSlots >= 1 && $availWood >= $kCost['wood'] && $availClay >= $kCost['clay'] && $availIron >= $kCost['iron'] && $availCrop >= $kCost['crop']) {
            $curP = (int)($spirits['pocong'] ?? 0);
            $curK = (int)($spirits['kuntilanak'] ?? 0);
            $weight = ($curK <= $curP) ? 2 : 1;
            for ($w = 0; $w < $weight; $w++) {
                $candidates[] = 2;
            }
        }

        // Genderuwo (Type 3, 2 slots, def_i: 75, def_c: 75, heavy defender)
        if ($spLevel >= 3 && $freeSlots >= 2) {
            $gCost = Paranormal::$spiritStats[3]['cost'];
            if ($availWood >= $gCost['wood'] && $availClay >= $gCost['clay'] && $availIron >= $gCost['iron'] && $availCrop >= $gCost['crop']) {
                $candidates[] = 3;
            }
        }

        if (empty($candidates)) {
            return null; // Tidak ada cukup sumber daya surplus
        }

        $chosenType = $candidates[array_rand($candidates)];
        $stat = Paranormal::$spiritStats[$chosenType];
        $slotNeeded = $stat['slots'];

        // Natural batch size: 1 unit per cycle (or 2 if single-slot, slots >= 3, and abundant resources)
        $batch = 1;
        if ($slotNeeded == 1 && $freeSlots >= 3 && rand(1, 100) <= 25) {
            $reqW2 = $stat['cost']['wood'] * 2;
            $reqC2 = $stat['cost']['clay'] * 2;
            $reqI2 = $stat['cost']['iron'] * 2;
            $reqCr2 = $stat['cost']['crop'] * 2;
            if ($availWood >= $reqW2 && $availClay >= $reqC2 && $availIron >= $reqI2 && $availCrop >= $reqCr2) {
                $batch = 2;
            }
        }

        $totalWood = $stat['cost']['wood'] * $batch;
        $totalClay = $stat['cost']['clay'] * $batch;
        $totalIron = $stat['cost']['iron'] * $batch;
        $totalCrop = $stat['cost']['crop'] * $batch;

        // Deduct genuine resources
        $database->modifyResource($wid, $totalWood, $totalClay, $totalIron, $totalCrop, 0);

        // Update paranormal table
        $field = ($chosenType === 1) ? 'pocong' : (($chosenType === 2) ? 'kuntilanak' : 'genderuwo');
        $table = TB_PREFIX . "paranormal";
        $database->query("UPDATE `$table` SET `$field` = `$field` + $batch WHERE `vref` = $wid");

        $newUsed = $usedSlots + ($slotNeeded * $batch);
        return "Summoned natural astral spirit: {$batch}x {$stat['name']} (Slots: {$newUsed}/{$maxCap})";
    }

    /**
     * Get paranormal status of a village (level, capacities, spirits, tuyul).
     */
    public static function getParanormalStatus(int $wid): array {
        if (!class_exists('Paranormal')) {
            require_once __DIR__ . '/Paranormal.php';
        }
        $spLevel = self::getBuildingLevel($wid, 51);
        $spirits = Paranormal::getVillageSpirits($wid);
        $maxCap = Paranormal::getMaxCapacity($spLevel);
        $usedSlots = Paranormal::getUsedSlots($spirits);

        return [
            'level' => $spLevel,
            'max_cap' => $maxCap,
            'used_slots' => $usedSlots,
            'free_slots' => max(0, $maxCap - $usedSlots),
            'pocong' => (int)($spirits['pocong'] ?? 0),
            'kuntilanak' => (int)($spirits['kuntilanak'] ?? 0),
            'genderuwo' => (int)($spirits['genderuwo'] ?? 0),
            'tuyul_active' => (!empty($spirits['tuyul_until']) && (int)$spirits['tuyul_until'] > time()),
            'tuyul_until' => (int)($spirits['tuyul_until'] ?? 0),
        ];
    }

    /**
     * Automated Hero AI:
     * 1. Auto-create starter hero if missing.
     * 2. Auto-allocate unassigned stat points (Full Offence: Fighting Strength max 100, then Off-Bonus max 100).
     * 3. Auto-revive hero if dead.
     * 4. Auto-dispatch hero on adventure if alive, healthy (>= 30% HP), and idle at home.
     */
    public static function processHero(array $bot): ?string {
        global $database;

        $uid = (int)($bot['uid'] ?? $bot['id'] ?? 0);
        $wid = (int)($bot['wref'] ?? $bot['wid'] ?? 0);
        $tribe = (int)($bot['tribe'] ?? 0);

        if ($uid <= 0 || $wid <= 0) {
            return null;
        }

        // 1. Check hero record
        $heroRow = $database->query_return("SELECT heroid, unit, level, dead, health, inrevive, trainingtime, wref, points, attack, defence, attackbonus FROM " . TB_PREFIX . "hero WHERE uid = $uid LIMIT 1");

        if (empty($heroRow[0])) {
            // Auto-create starter hero
            if (class_exists('Units')) {
                Units::createStarterHero($uid, $wid, $tribe, $bot['username']);
                self::autoAllocateHeroPoints($uid);
                return "Starter hero auto-created & stat points allocated to Offence";
            }
            return null;
        }

        $hero = $heroRow[0];
        $isDead = (int)$hero['dead'];
        $health = (float)$hero['health'];
        $inRevive = (int)$hero['inrevive'];
        $trainingTime = (int)$hero['trainingtime'];

        $logEvents = [];

        // 1b. Auto-allocate any unassigned stat points (Full Offence: Fighting Strength -> Off-Bonus)
        $statAllocLog = self::autoAllocateHeroPoints($uid, $hero);
        if ($statAllocLog) {
            $logEvents[] = $statAllocLog;
        }

        // Clean up damaged/desynced hero if health is 0, then let normal revive flow handle cost & timer
        if ($isDead === 0 && $health <= 0) {
            $database->query("UPDATE " . TB_PREFIX . "hero SET dead = 1, inrevive = 0, health = 0 WHERE uid = $uid");
            $database->query("UPDATE " . TB_PREFIX . "units SET hero = 0 WHERE vref = $wid");
            $isDead = 1;
            $inRevive = 0;
            $logEvents[] = "Cleared wounded hero (0% HP)";
        }

        // 2. Auto-revive if dead (same resource cost & revive time formula as players)
        if ($isDead === 1) {
            if ($inRevive === 1) {
                if ($trainingTime <= time()) {
                    // Ready to finish revival
                    $reviveWid = ((int)($hero['wref'] ?? 0) > 0) ? (int)$hero['wref'] : $wid;
                    $database->query("UPDATE " . TB_PREFIX . "hero SET dead = 0, inrevive = 0, health = 100, lastupdate = " . time() . " WHERE uid = $uid");
                    $database->query("UPDATE " . TB_PREFIX . "units SET hero = 1 WHERE vref = $reviveWid");
                    $logEvents[] = "Hero revive completed (100% HP, back in garrison)";
                    return implode(' | ', $logEvents);
                }
                $logEvents[] = "Hero in revival (" . max(0, $trainingTime - time()) . "s remaining)";
                return implode(' | ', $logEvents);
            } else {
                $heroUnit = (int)($hero['unit'] ?? 0);
                $heroLevel = (int)($hero['level'] ?? 0);
                $req = self::getHeroReviveRequirements($heroUnit, $heroLevel, $uid, $wid);

                $vRes = method_exists($database, 'getVillageFields')
                    ? $database->getVillageFields($wid, 'wood, clay, iron, crop', false)
                    : null;
                $curWood = (float)($vRes['wood'] ?? $bot['wood'] ?? 0);
                $curClay = (float)($vRes['clay'] ?? $bot['clay'] ?? 0);
                $curIron = (float)($vRes['iron'] ?? $bot['iron'] ?? 0);
                $curCrop = (float)($vRes['crop'] ?? $bot['crop'] ?? 0);

                if ($curWood < $req['wood'] || $curClay < $req['clay'] || $curIron < $req['iron'] || $curCrop < $req['crop']) {
                    $npcLog = self::tryNpcTrade($bot, [$req['wood'], $req['clay'], $req['iron'], $req['crop']], "Revive hero lvl {$heroLevel}");
                    if ($npcLog !== null) {
                        $curWood = (float)($bot['wood'] ?? $curWood);
                        $curClay = (float)($bot['clay'] ?? $curClay);
                        $curIron = (float)($bot['iron'] ?? $curIron);
                        $curCrop = (float)($bot['crop'] ?? $curCrop);
                        $logEvents[] = $npcLog;
                    }
                }

                if ($curWood < $req['wood'] || $curClay < $req['clay'] || $curIron < $req['iron'] || $curCrop < $req['crop']) {
                    // Save resources naturally until enough to revive
                    return !empty($logEvents) ? implode(' | ', $logEvents) : null;
                }

                if (method_exists($database, 'modifyResource')) {
                    $paid = $database->modifyResource($wid, $req['wood'], $req['clay'], $req['iron'], $req['crop'], 0);
                    if ($paid === false) {
                        return !empty($logEvents) ? implode(' | ', $logEvents) : null;
                    }
                }

                $readyTime = time() + $req['time'];
                $database->query("UPDATE " . TB_PREFIX . "hero SET inrevive = 1, trainingtime = $readyTime, wref = $wid WHERE uid = $uid");
                $logEvents[] = "Hero revival started (cost: {$req['wood']}/{$req['clay']}/{$req['iron']}/{$req['crop']}, ready in {$req['time']}s)";
                return implode(' | ', $logEvents);
            }
        }

        // 3. Auto Adventure dinonaktifkan: hero bot tetap standby di desa
        // agar bisa ikut menyerang saat menyerang player dan ikut bertahan.

        return !empty($logEvents) ? implode(' | ', $logEvents) : null;
    }

    /**
     * Calculate hero revive resource cost and training time using the exact same
     * formula as players (Templates/Build/37_revive.tpl + GameEngine/Data/hero_full.php).
     *
     * @param int $unit Hero unit ID
     * @param int $level Hero level
     * @param int $uid User ID (for artifact influence)
     * @param int $wid Village ID (for Hero's Mansion discount & artifact influence)
     * @return array{wood:int, clay:int, iron:int, crop:int, time:int}
     */
    public static function getHeroReviveRequirements(int $unit, int $level, int $uid, int $wid): array {
        global $database;

        static $heroFullData = null;
        if ($heroFullData === null) {
            $heroFullFile = __DIR__ . '/Data/hero_full.php';
            if (file_exists($heroFullFile)) {
                include $heroFullFile;
            }
            $unitIds = [
                1, 2, 3, 5, 6,
                11, 12, 13, 15, 16,
                21, 22, 24, 25, 26,
                51, 53, 54, 55, 56,
                61, 62, 63, 65, 66,
                71, 72, 73, 75, 76,
                81, 83, 84, 85, 86,
                91, 92, 93, 95, 96,
            ];
            $heroFullData = [];
            foreach ($unitIds as $id) {
                $varName = 'h' . $id . '_full';
                if (isset($$varName) && is_array($$varName)) {
                    $heroFullData[$id] = $$varName;
                }
            }
        }

        $levelKey = ($level <= 60) ? max(0, $level) : 60;
        $heroLevelData = $heroFullData[$unit][$levelKey] ?? null;
        if (!$heroLevelData) {
            if (!isset($GLOBALS['u' . $unit]) && file_exists(__DIR__ . '/Data/unitdata.php')) {
                include_once __DIR__ . '/Data/unitdata.php';
            }
            $baseU = $GLOBALS['u' . $unit] ?? ['wood' => 100, 'clay' => 100, 'iron' => 100, 'crop' => 100, 'time' => 1000];
            $heroLevelData = [
                'wood' => (int)($baseU['wood'] * 2),
                'clay' => (int)($baseU['clay'] * 2),
                'iron' => (int)($baseU['iron'] * 2),
                'crop' => (int)($baseU['crop'] * 2),
                'time' => (int)($baseU['time'] * 2 * ($levelKey + 1)),
            ];
        }

        $speed = defined('SPEED') ? max(1, (float)SPEED) : 1;
        $rawTime = (float)($heroLevelData['time'] ?? 0) / $speed;
        if (isset($database) && is_object($database) && method_exists($database, 'getArtifactsValueInfluence')) {
            $timeToTrain = (float)$database->getArtifactsValueInfluence($uid, $wid, 5, $rawTime);
        } else {
            $timeToTrain = $rawTime;
        }

        $mansionLevel = self::getBuildingLevel($wid, 37);
        $discountRate = defined('HERO_MANSION_REVIVE_DISCOUNT') ? (float)HERO_MANSION_REVIVE_DISCOUNT : 0.025;
        $mansionDiscount = min(0.50, $mansionLevel * $discountRate);
        if ($mansionDiscount > 0) {
            $timeToTrain = max(1, (int)round($timeToTrain * (1 - $mansionDiscount)));
        } else {
            $timeToTrain = max(1, (int)round($timeToTrain));
        }

        return [
            'wood' => (int)($heroLevelData['wood'] ?? 0),
            'clay' => (int)($heroLevelData['clay'] ?? 0),
            'iron' => (int)($heroLevelData['iron'] ?? 0),
            'crop' => (int)($heroLevelData['crop'] ?? 0),
            'time' => $timeToTrain,
        ];
    }

    /**
     * Automatically allocates a bot hero's unspent stat points into full offence:
     * 1. Fighting Strength (attack / offence) up to 100/100.
     * 2. Off-Bonus (attackbonus) up to 100/100.
     * Synchronizes defence = attack for complete T4 mechanics consistency.
     *
     * @param int $uid Bot user ID
     * @param array|null $hero Optional preloaded hero row
     * @return string|null Log message if points were allocated, null otherwise
     */
    public static function autoAllocateHeroPoints(int $uid, ?array $hero = null): ?string {
        global $database;
        if ($uid <= 0) return null;

        if ($hero === null) {
            $heroRow = $database->query_return("SELECT heroid, points, attack, defence, attackbonus FROM " . TB_PREFIX . "hero WHERE uid = $uid LIMIT 1");
            if (empty($heroRow[0])) return null;
            $hero = $heroRow[0];
        }

        $heroid = (int)$hero['heroid'];
        $points = (int)($hero['points'] ?? 0);
        $attack = (int)($hero['attack'] ?? 0);
        $defence = (int)($hero['defence'] ?? 0);
        $attackbonus = (int)($hero['attackbonus'] ?? 0);

        // Under T4 rules, if any legacy defence points exist, convert them to available points
        if (defined('NEW_FUNCTIONS_HERO_T4') && NEW_FUNCTIONS_HERO_T4 && $defence > 0 && $defence !== $attack) {
            $points += $defence;
            $defence = $attack;
        }

        if ($points <= 0) {
            return null;
        }

        $allocAtk = 0;
        $allocBonus = 0;

        // Priority 1: Fighting Strength (kolom attack / defence di T4) max 100
        if ($attack < 100) {
            $neededAtk = 100 - $attack;
            $allocAtk = min($points, $neededAtk);
            $attack += $allocAtk;
            $points -= $allocAtk;
        }

        // Priority 2: Off-Bonus (kolom attackbonus) max 100
        if ($points > 0 && $attackbonus < 100) {
            $neededBonus = 100 - $attackbonus;
            $allocBonus = min($points, $neededBonus);
            $attackbonus += $allocBonus;
            $points -= $allocBonus;
        }

        if ($allocAtk > 0 || $allocBonus > 0) {
            $defVal = (defined('NEW_FUNCTIONS_HERO_T4') && NEW_FUNCTIONS_HERO_T4) ? $attack : $defence;
            $now = time();
            $database->query("UPDATE " . TB_PREFIX . "hero 
                SET `attack` = $attack, `defence` = $defVal, `attackbonus` = $attackbonus, `points` = $points, `lastupdate` = $now 
                WHERE `heroid` = $heroid");

            $logParts = [];
            if ($allocAtk > 0) $logParts[] = "+{$allocAtk} Fighting Strength ({$attack}/100)";
            if ($allocBonus > 0) $logParts[] = "+{$allocBonus} Off-Bonus ({$attackbonus}/100)";

            return "Poin Hero Bot dialokasikan: " . implode(', ', $logParts) . " (Sisa: {$points} poin)";
        }

        return null;
    }

    /**
     * Batch upgrades all bot heroes across the database:
     * Allocates all unspent hero stat points into Fighting Strength (attack) and Off-Bonus (attackbonus).
     *
     * @return int Number of bot heroes updated.
     */
    public static function upgradeAllBotHeroes(): int {
        global $database;
        $updated = 0;

        $query = "SELECT h.heroid, h.uid, h.points, h.attack, h.defence, h.attackbonus 
                  FROM " . TB_PREFIX . "hero h 
                  JOIN " . TB_PREFIX . "users u ON h.uid = u.id 
                  WHERE u.is_bot = 1 
                     OR u.email LIKE '%@bot.travianz%' 
                     OR u.desc1 LIKE '%[#BOT]%' 
                     OR u.desc2 LIKE '%[#BOT]%' 
                     OR u.username LIKE 'Bot_%'";

        $heroes = $database->query_return($query);
        if (empty($heroes)) {
            return 0;
        }

        foreach ($heroes as $hero) {
            $res = self::autoAllocateHeroPoints((int)$hero['uid'], $hero);
            if ($res !== null) {
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * Automated Alliance Mutual Defense (Bantuan Bertahan Aliansi):
     * When any bot or member in the same alliance is attacked, other bots in that
     * alliance dispatch defensive reinforcements (attack_type = 2) to garrison
     * and defend the ally's village.
     *
     * Detection priorities:
     * 1. Active Incoming Attacks (Priority 1):
     *    Checks movement table for attacks/raids currently marching towards an ally village.
     *    Dispatches ~40% of available defense troops (up to 150) + Hero if available.
     * 2. Recent Attack Casualties (Priority 2):
     *    Checks ndata for reports (ntype 4,5,6,7) within the last 2 hours.
     *    Dispatches ~25% of available defense troops (up to 80) to replenish garrison.
     *
     * Safeguards:
     * - Preserves 60-75% garrison at home for self defense.
     * - Prevents duplicate reinforcements (if this bot is already marching or stationed there).
     * - Caps helper bots per village (max 3 bots reinforcing the same village simultaneously).
     * - Excludes internal alliance attacks.
     *
     * @param array $bot Bot record row
     * @return string|null Log message if reinforcement dispatched, or null
     */
    public static function processAllianceDefense(array $bot): ?string {
        global $database;
        if (!isset($database) || $database === null) {
            return null;
        }

        // Feature toggle (default: true, configurable via Admin GUI)
        if (!self::getConfig('BOT_AI_ALLIANCE_DEFENSE_ENABLED', true)) {
            return null;
        }

        $botAlliance = (int)($bot['alliance'] ?? 0);
        if ($botAlliance <= 0) {
            return null; // Bot is not part of any alliance
        }

        $wid = (int)$bot['wref'];
        $uid = (int)$bot['uid'];
        $tribe = (int)$bot['tribe'];

        // Get bot village coordinates
        $botCoor = $database->getCoor($wid);
        if (!$botCoor) {
            return null;
        }

        // Check standing troops at home
        $tribeUnits = self::getTribeUnits($tribe);
        $unitCols = array_map(function($u) { return 'u' . $u; }, $tribeUnits['all']);
        $colsSql = implode(', ', $unitCols);
        $res = $database->query_return("SELECT {$colsSql}, hero FROM " . TB_PREFIX . "units WHERE vref = $wid");
        if (empty($res[0])) {
            return null;
        }
        $homeUnits = $res[0];

        // Group available troops by role (prioritize genuine defensive specialists)
        $pureDefOnly = (bool)self::getConfig('BOT_AI_DEFENSE_PURE_DEF_ONLY', true);

        // Specialist defense roles per tribe (primary defenders)
        $specialistDefRoles = [
            1  => ['inf_def', 'basic', 'cav_heavy'],          // Praetorian, Legionnaire, Caesaris
            2  => ['inf_def', 'cav_light'],                   // Spearman, Paladin (EXCLUDES Clubswinger & Axeman!)
            3  => ['basic', 'cav_def', 'cav_heavy'],          // Phalanx, Druidrider, Haeduan
            6  => ['inf_adv', 'cav_light'],                   // Bowman, Steppe Rider
            7  => ['inf_adv', 'cav_heavy'],                   // Temple Guardian (u63), Royal Chariot (u66)
            8  => ['inf_def', 'basic'],                       // Shieldsworn, Hoplite
            9  => ['inf_def', 'basic'],                       // Huskarl, Thrall
            10 => ['inf_adv', 'inf_def', 'basic'],            // Pendekar Tombak, Pemanah Busur, Prajurit Keris
        ];

        if ($pureDefOnly && isset($specialistDefRoles[$tribe])) {
            $defensiveRoles = $specialistDefRoles[$tribe];
            $secondaryRoles = []; // Jangan gunakan unit serang jika mode pertahanan murni aktif
        } else {
            $defensiveRoles = ($tribe === 3)
                ? ['basic', 'inf_def', 'cav_def']
                : ['inf_def', 'cav_def', 'basic'];
            $secondaryRoles = ['inf_adv', 'cav_heavy', 'cav_light'];
        }

        $availableDef = [];
        $totalDefAvailable = 0;
        foreach (array_merge($defensiveRoles, $secondaryRoles) as $role) {
            if (isset($tribeUnits[$role])) {
                $uNum = $tribeUnits[$role];
                $cnt = (int)($homeUnits['u' . $uNum] ?? 0);
                if ($cnt > 0 && !isset($availableDef[$uNum])) {
                    $availableDef[$uNum] = $cnt;
                    $totalDefAvailable += $cnt;
                }
            }
        }

        // Jika mode pertahanan murni TIDAK aktif dan bot belum punya spesialis defense,
        // izinkan fallback ke infanteri/kavaleri dasar jika diizinkan admin
        if ($totalDefAvailable <= 0 && !$pureDefOnly) {
            foreach (['basic', 'inf_adv', 'cav_light'] as $fallbackRole) {
                if (isset($tribeUnits[$fallbackRole])) {
                    $uNum = $tribeUnits[$fallbackRole];
                    $cnt = (int)($homeUnits['u' . $uNum] ?? 0);
                    if ($cnt > 0 && !isset($availableDef[$uNum])) {
                        $availableDef[$uNum] = $cnt;
                        $totalDefAvailable += $cnt;
                    }
                }
            }
        }

        $pop = max(10, (int)($bot['pop'] ?? 10));
        $homeReserve = self::getHomeReserve($pop);
        $deployableDef = max(0, $totalDefAvailable - $homeReserve);

        // Jika home reserve memakan seluruh cadangan tetapi ada ancaman darurat,
        // izinkan mobilisasi sebagian (hingga 40% pasukan bertahan yang ada)
        if ($deployableDef < 10 && $totalDefAvailable >= 20) {
            $deployableDef = max(10, (int)round($totalDefAvailable * 0.40));
        }

        $minTroops = (int)self::getConfig('BOT_AI_MIN_DEFENSE_TROOPS', 10);
        if ($deployableDef < $minTroops) {
            return null; // Garnisun pertahanan rumah wajib dipertahankan; tidak ada sisa pasukan untuk dikirim
        }

        // Limit concurrent outgoing reinforcement movements per bot (default 3)
        $maxOutgoingDefense = (int)self::getConfig('BOT_AI_MAX_OUTGOING_DEFENSE', 3);
        $activeReinf = $database->query_return("
            SELECT COUNT(*) as active_reinf
            FROM " . TB_PREFIX . "movement m
            JOIN " . TB_PREFIX . "attacks a ON m.ref = a.id
            WHERE m.`from` = $wid AND m.sort_type = 3 AND m.proc = 0 AND a.attack_type = 2
        ");
        if ((int)($activeReinf[0]['active_reinf'] ?? 0) >= $maxOutgoingDefense) {
            return null;
        }

        $maxDefenseDist = (float)self::getConfig('BOT_AI_MAX_DEFENSE_DISTANCE', 120.0);
        $maxHelpersPerVillage = (int)self::getConfig('BOT_AI_MAX_HELPERS_PER_VILLAGE', 6);

        // =========================================================================
        // STEP 1: SEARCH FOR THREATENED ALLY VILLAGES IN SAME ALLIANCE
        // =========================================================================
        $threatTarget = null;
        $threatReason = '';
        $threatLevel = 0; // 1 = Active incoming attack, 2 = Recent attack recovery

        // 1A. PRIORITY 1: Active Incoming Attacks / Raids on an alliance village
        $activeIncoming = $database->query_return("
            SELECT m.moveid, m.to as target_wid, m.from as attacker_wid, m.endtime,
                   v.name as vname, v.pop, w.x, w.y, u.username as ally_username, u.id as ally_uid,
                   a.attack_type
            FROM " . TB_PREFIX . "movement m
            JOIN " . TB_PREFIX . "attacks a ON m.ref = a.id
            JOIN " . TB_PREFIX . "vdata v ON m.to = v.wref
            JOIN " . TB_PREFIX . "wdata w ON v.wref = w.id
            JOIN " . TB_PREFIX . "users u ON v.owner = u.id
            LEFT JOIN " . TB_PREFIX . "vdata v_atk ON m.`from` = v_atk.wref
            LEFT JOIN " . TB_PREFIX . "users u_atk ON v_atk.owner = u_atk.id
            WHERE u.alliance = $botAlliance
              AND m.to != $wid
              AND m.proc = 0
              AND m.sort_type = 3
              AND a.attack_type IN (3, 4)
              AND m.endtime > " . time() . "
              AND (u_atk.alliance IS NULL OR u_atk.alliance != $botAlliance)
            ORDER BY m.endtime ASC
            LIMIT 10
        ");

        if (!empty($activeIncoming)) {
            foreach ($activeIncoming as $inc) {
                // Tactical Weather Check: under Karhutla (Wildfire Haze), incoming attacks with remaining time > 10m (600s) are masked
                if (!self::isAttackVisibleUnderWeather((int)$inc['endtime'], (int)$inc['attack_type'])) {
                    continue; // Masked by Karhutla smoke haze; bot cannot detect this attack yet!
                }

                $tWid = (int)$inc['target_wid'];
                $dist = self::getDistance($botCoor['x'], $botCoor['y'], $inc['x'], $inc['y']);
                if ($dist > $maxDefenseDist || $dist < 0.5) {
                    continue;
                }

                // Check if this bot is already marching troops or already has stationed troops there
                $alreadyMarching = $database->query_return("
                    SELECT m.moveid
                    FROM " . TB_PREFIX . "movement m
                    JOIN " . TB_PREFIX . "attacks a ON m.ref = a.id
                    WHERE m.`from` = $wid AND m.`to` = $tWid AND m.sort_type = 3 AND m.proc = 0 AND a.attack_type = 2
                    LIMIT 1
                ");
                if (!empty($alreadyMarching)) {
                    continue;
                }

                $alreadyStationed = $database->query_return("
                    SELECT id FROM " . TB_PREFIX . "enforcement WHERE vref = $tWid AND `from` = $wid LIMIT 1
                ");
                if (!empty($alreadyStationed)) {
                    continue;
                }

                // Check how many helpers are already aiding this village
                $currentHelpers = $database->query_return("
                    SELECT COUNT(*) as total_marching
                    FROM " . TB_PREFIX . "movement m
                    JOIN " . TB_PREFIX . "attacks a ON m.ref = a.id
                    WHERE m.`to` = $tWid AND m.sort_type = 3 AND m.proc = 0 AND a.attack_type = 2
                ");
                $marchingCount = (int)($currentHelpers[0]['total_marching'] ?? 0);
                if ($marchingCount >= $maxHelpersPerVillage) {
                    continue;
                }

                $timeLeft = max(1, (int)$inc['endtime'] - time());
                $minsLeft = round($timeLeft / 60, 1);
                $atkTypeLabel = ((int)$inc['attack_type'] === 3) ? 'Serangan Penuh' : 'Raid';
                $threatTarget = [
                    'wref' => $tWid,
                    'vname' => $inc['vname'],
                    'x' => $inc['x'],
                    'y' => $inc['y'],
                    'dist' => $dist,
                    'ally_username' => $inc['ally_username'],
                    'ally_uid' => (int)$inc['ally_uid'],
                ];
                $threatReason = "Diserang ({$atkTypeLabel}) - Tiba dalam {$minsLeft}m";
                $threatLevel = 1;
                break;
            }
        }

        // 1B. PRIORITY 2: Recent Attack Casualties (Alliance member attacked in last 2 hours)
        if ($threatTarget === null) {
            $recentAttacks = $database->query_return("
                SELECT n.toWref as target_wid, n.time, n.data,
                       v.name as vname, v.pop, w.x, w.y, u.username as ally_username, u.id as ally_uid
                FROM " . TB_PREFIX . "ndata n
                JOIN " . TB_PREFIX . "users u ON n.uid = u.id
                JOIN " . TB_PREFIX . "vdata v ON n.toWref = v.wref
                JOIN " . TB_PREFIX . "wdata w ON v.wref = w.id
                WHERE u.alliance = $botAlliance
                  AND n.toWref != $wid
                  AND n.ntype IN (4, 5, 6, 7)
                  AND n.time >= " . (time() - 7200) . "
                ORDER BY n.id DESC
                LIMIT 15
            ");

            if (!empty($recentAttacks)) {
                $checkedWrefs = [];
                foreach ($recentAttacks as $atk) {
                    $tWid = (int)$atk['target_wid'];
                    if ($tWid <= 0 || isset($checkedWrefs[$tWid])) {
                        continue;
                    }
                    $checkedWrefs[$tWid] = true;

                    $dist = self::getDistance($botCoor['x'], $botCoor['y'], $atk['x'], $atk['y']);
                    if ($dist > $maxDefenseDist || $dist < 0.5) {
                        continue;
                    }

                    // Check if this bot is already marching troops or already has stationed troops there
                    $alreadyMarching = $database->query_return("
                        SELECT m.moveid
                        FROM " . TB_PREFIX . "movement m
                        JOIN " . TB_PREFIX . "attacks a ON m.ref = a.id
                        WHERE m.`from` = $wid AND m.`to` = $tWid AND m.sort_type = 3 AND m.proc = 0 AND a.attack_type = 2
                        LIMIT 1
                    ");
                    if (!empty($alreadyMarching)) {
                        continue;
                    }

                    $alreadyStationed = $database->query_return("
                        SELECT id FROM " . TB_PREFIX . "enforcement WHERE vref = $tWid AND `from` = $wid LIMIT 1
                    ");
                    if (!empty($alreadyStationed)) {
                        continue;
                    }

                    $currentHelpers = $database->query_return("
                        SELECT COUNT(*) as total_marching
                        FROM " . TB_PREFIX . "movement m
                        JOIN " . TB_PREFIX . "attacks a ON m.ref = a.id
                        WHERE m.`to` = $tWid AND m.sort_type = 3 AND m.proc = 0 AND a.attack_type = 2
                    ");
                    $marchingCount = (int)($currentHelpers[0]['total_marching'] ?? 0);
                    if ($marchingCount >= $maxHelpersPerVillage) {
                        continue;
                    }

                    $agoMins = max(1, round((time() - (int)$atk['time']) / 60));
                    $threatTarget = [
                        'wref' => $tWid,
                        'vname' => $atk['vname'],
                        'x' => $atk['x'],
                        'y' => $atk['y'],
                        'dist' => $dist,
                        'ally_username' => $atk['ally_username'],
                        'ally_uid' => (int)$atk['ally_uid'],
                    ];
                    $threatReason = "Baru diserang {$agoMins}m lalu (Pemulihan Garnisun)";
                    $threatLevel = 2;
                    break;
                }
            }
        }

        if ($threatTarget === null) {
            return null; // No ally currently requires defensive aid
        }

        // =========================================================================
        // STEP 2: CALCULATE TROOP REINFORCEMENTS TO DISPATCH (FROM DEPLOYABLE SURPLUS)
        // =========================================================================
        $activeRatio = (float)self::getConfig('BOT_AI_DEFENSE_RATIO_ACTIVE', 0.75);
        $recoveryRatio = (float)self::getConfig('BOT_AI_DEFENSE_RATIO_RECOVERY', 0.50);
        $activeCap = (int)self::getConfig('BOT_AI_DEFENSE_MAX_CAP', 350);
        $recoveryCap = (int)self::getConfig('BOT_AI_DEFENSE_MAX_CAP_RECOVERY', 150);

        $ratio = ($threatLevel === 1) ? $activeRatio : $recoveryRatio;
        $maxCap = ($threatLevel === 1) ? $activeCap : $recoveryCap;

        // Skala plafon dinamis sesuai kematangan desa (desa pop > 400 bisa mengirim lebih banyak)
        if ($pop > 400) {
            $popBonusCap = (int)round(($pop - 400) * 0.5);
            $maxCap += $popBonusCap;
        }

        $targetPartySize = min($maxCap, max($minTroops, (int)floor($deployableDef * $ratio)));
        $targetPartySize = min($targetPartySize, $deployableDef);

        $dispatched = [];
        $dispatchedSpeeds = [];
        $totalDispatched = 0;

        foreach ($availableDef as $uNum => $avail) {
            $portion = (int)round(($avail / $totalDefAvailable) * $targetPartySize);
            $remainingCap = $deployableDef - $totalDispatched;
            $send = min($avail, max(0, $portion), $remainingCap);
            if ($send > 0) {
                $dispatched[$uNum] = $send;
                $dispatchedSpeeds[] = self::getUnitSpeed($uNum);
                $totalDispatched += $send;
            }
        }

        // Guarantee minimum troops while strictly respecting deployableDef
        if ($totalDispatched < $minTroops && $totalDispatched < $deployableDef) {
            $primaryUnit = key($availableDef);
            $add = min($availableDef[$primaryUnit] - ($dispatched[$primaryUnit] ?? 0), $deployableDef - $totalDispatched, $minTroops - $totalDispatched);
            if ($add > 0) {
                $dispatched[$primaryUnit] = ($dispatched[$primaryUnit] ?? 0) + $add;
                $totalDispatched += $add;
                if (!in_array(self::getUnitSpeed($primaryUnit), $dispatchedSpeeds, true)) {
                    $dispatchedSpeeds[] = self::getUnitSpeed($primaryUnit);
                }
            }
        }

        if ($totalDispatched <= 0) {
            return null;
        }

        // Hero participation: If hero is alive, healthy (health >= 50), stationed at home,
        // and threat is an active incoming attack (Priority 1)
        $sendHero = 0;
        if ($threatLevel === 1 && !empty($homeUnits['hero']) && (int)$homeUnits['hero'] > 0) {
            $hCheck = $database->query_return("SELECT heroid, health, dead FROM " . TB_PREFIX . "hero WHERE uid = $uid AND dead = 0 LIMIT 1");
            if (!empty($hCheck[0]) && (int)$hCheck[0]['dead'] === 0 && (float)$hCheck[0]['health'] >= 50) {
                $sendHero = 1;
                $database->query("UPDATE " . TB_PREFIX . "units SET hero = hero - 1 WHERE vref = $wid AND hero > 0");
            }
        }

        // 1. Deduct troops from bot village (mode 0 = subtract)
        $unitNums = array_keys($dispatched);
        $amounts = array_values($dispatched);
        $modes = array_fill(0, count($amounts), 0);
        $database->modifyUnit($wid, $unitNums, $amounts, $modes);

        // 2. Travel duration based on slowest marching unit & weather conditions
        $marchSpeed = !empty($dispatchedSpeeds) ? min($dispatchedSpeeds) : 6;
        $weatherMult = self::getWeatherSpeedMultiplier($tribe);
        $effectiveSpeed = max(1.0, $marchSpeed * $weatherMult);
        $incSpeed = defined('INCREASE_SPEED') ? max(1, (int)INCREASE_SPEED) : 1;
        $duration = max(30, (int)round(($threatTarget['dist'] / $effectiveSpeed) * 3600 / $incSpeed));

        // 3. Map dispatched units to tribe slots t1..t10
        $t = array_fill(1, 10, 0);
        $baseUnit = ($tribe - 1) * 10;
        foreach ($dispatched as $uNum => $cnt) {
            $slot = $uNum - $baseUnit;
            if ($slot >= 1 && $slot <= 10) {
                $t[$slot] = $cnt;
            }
        }

        // 4. Create attack entry with attack_type = 2 (Reinforcement / Bantuan Bertahan)
        $attackId = $database->addAttack(
            $wid,
            $t[1], $t[2], $t[3], $t[4], $t[5], $t[6], $t[7], $t[8], $t[9], $t[10], $sendHero,
            2, // Reinforcement
            0, 0, 0
        );

        if (!$attackId) {
            // Rollback on failure
            $database->modifyUnit($wid, $unitNums, $amounts, array_fill(0, count($amounts), 1));
            if ($sendHero) {
                $database->query("UPDATE " . TB_PREFIX . "units SET hero = 1 WHERE vref = $wid");
            }
            return null;
        }

        // 5. Create troop movement entry
        $database->addMovement(
            3, // Outward movement
            $wid,
            $threatTarget['wref'],
            $attackId,
            time(),
            time() + $duration
        );

        // Build human-friendly log
        $unitParts = [];
        foreach ($dispatched as $uNum => $cnt) {
            $unitParts[] = self::getUnitName($uNum) . ": " . $cnt;
        }
        if ($sendHero) {
            $unitParts[] = "Hero: 1";
        }
        $unitsDesc = implode(', ', $unitParts);
        $distRounded = round($threatTarget['dist'], 1);
        $durMins = round($duration / 60, 1);

        return "Bantuan bertahan ({$totalDispatched} pasukan [{$unitsDesc}]) dikirim ke sekutu '{$threatTarget['ally_username']}' ({$threatTarget['vname']} [{$threatTarget['x']}|{$threatTarget['y']}]) | Jarak: {$distRounded} | Tiba: {$durMins}m | Status: {$threatReason}";
    }

    /**
     * Smart Recall for Alliance Mutual Defense:
     * When a bot has defensive reinforcements stationed in an ally's village,
     * check whether the ally's crop is negative (stored crop < 0 OR net crop prod < 0).
     * If crop is negative AND there are no longer any active incoming attacks/raids
     * on that village, recall the reinforcements back home.
     * If crop is not negative (still positive), leave the defense stationed there.
     *
     * @param array $bot Bot record row
     * @return string|null Log message if reinforcements were recalled, or null
     */
    public static function processAllianceDefenseRecall(array $bot): ?string {
        global $database;
        if (!isset($database) || $database === null) {
            return null;
        }

        if (!self::getConfig('BOT_AI_ALLIANCE_DEFENSE_ENABLED', true)) {
            return null;
        }

        $wid = (int)($bot['wref'] ?? 0);
        $uid = (int)($bot['uid'] ?? 0);
        $tribe = max(1, (int)($bot['tribe'] ?? 1));
        if ($wid <= 0 || $uid <= 0) {
            return null;
        }

        $enforcements = $database->query_return("
            SELECT e.*, v.name as vname, v.owner as ally_uid, v.crop, v.pop, v.starv,
                   u.username as ally_username
            FROM " . TB_PREFIX . "enforcement e
            JOIN " . TB_PREFIX . "vdata v ON e.vref = v.wref
            JOIN " . TB_PREFIX . "users u ON v.owner = u.id
            WHERE e.`from` = $wid
        ");

        if (empty($enforcements)) {
            return null;
        }

        $bastionWref = (class_exists('Bastion') && defined('Bastion::BASTION_WREF')) ? (int)Bastion::BASTION_WREF : 20201;
        $botCoor = $database->getCoor($wid);
        $recalledMsgs = [];

        foreach ($enforcements as $row) {
            $enfId = (int)($row['id'] ?? 0);
            $targetWref = (int)($row['vref'] ?? 0);
            $allyUid = (int)($row['ally_uid'] ?? 0);

            if ($enfId <= 0 || $targetWref <= 0) {
                continue;
            }
            // Jangan recall dari desa milik sendiri atau Benteng Kuno
            if ($allyUid === $uid || $targetWref === $bastionWref) {
                continue;
            }

            // 1. Cek apakah masih ada serangan aktif menuju desa teman tersebut
            $incoming = $database->query_return("
                SELECT COUNT(*) as incoming_cnt
                FROM " . TB_PREFIX . "movement m
                JOIN " . TB_PREFIX . "attacks a ON m.ref = a.id
                WHERE m.`to` = $targetWref AND m.sort_type = 3 AND m.proc = 0 AND a.attack_type IN (3, 4)
            ");
            if ((int)($incoming[0]['incoming_cnt'] ?? 0) > 0) {
                continue; // Serangan belum berakhir, tetap jaga desa teman
            }

            // 2. Cek apakah gandum desa teman minus (stok gandum < 0 ATAU produksi gandum bersih < 0)
            // CATATAN: $database->getCropProdstarv() mengembalikan produksi KOTOR (gross),
            // sehingga wajib dikurangi konsumsi (populasi + upkeep seluruh pasukan di desa tersebut).
            $storedCrop = (float)($row['crop'] ?? 0);
            $netCrop = null;
            $isCropNegative = ($storedCrop < 0);

            if (!$isCropNegative && method_exists($database, 'getCropProdstarv')) {
                global $technology;
                $grossCrop = (float)$database->getCropProdstarv($targetWref, false);

                // Pastikan $technology tersedia saat berjalan dengan koneksi DB asli
                if ((!isset($technology) || !is_object($technology)) && isset($database->dblink) && $database->dblink) {
                    $techFile = __DIR__ . '/Technology.php';
                    if (file_exists($techFile)) {
                        include_once $techFile;
                        if (class_exists('Technology')) {
                            $technology = new Technology();
                        }
                    }
                }

                if (isset($technology) && is_object($technology) && method_exists($technology, 'getAllUnits') && method_exists($technology, 'getUpkeep')) {
                    $unitArrays = $technology->getAllUnits($targetWref, false, 0, false);
                    $villageUpkeep = (float)($row['pop'] ?? 0) + (float)$technology->getUpkeep($unitArrays, 0, $targetWref);
                    $netCrop = $grossCrop - $villageUpkeep;
                } else {
                    $netCrop = $grossCrop;
                }

                if ($netCrop < 0) {
                    $isCropNegative = true;
                } elseif ((float)($row['starv'] ?? 0) > 0 && $grossCrop < (float)$row['starv']) {
                    $netCrop = $grossCrop - (float)$row['starv'];
                    $isCropNegative = true;
                }
            }

            if (!$isCropNegative) {
                continue; // Gandum masih ada dan tidak minus, biarkan pasukan bertahan di sana
            }

            // 3. Hitung pasukan yang akan ditarik pulang
            $t = array_fill(1, 10, 0);
            $speeds = [];
            $totalTroops = 0;
            $start = ($tribe - 1) * 10 + 1;
            $end = $tribe * 10;
            for ($i = $start, $j = 1; $i <= $end; $i++, $j++) {
                $amt = max(0, (int)($row['u' . $i] ?? 0));
                $t[$j] = $amt;
                $totalTroops += $amt;
                if ($amt > 0) {
                    $speeds[] = self::getUnitSpeed($i);
                }
            }
            $hero = max(0, (int)($row['hero'] ?? 0));
            $totalWithHero = $totalTroops + $hero;

            if ($totalWithHero <= 0) {
                $database->query("DELETE FROM " . TB_PREFIX . "enforcement WHERE id = $enfId");
                continue;
            }

            // 4. Hitung durasi perjalanan pulang
            $targetCoor = $database->getCoor($targetWref);
            $dist = 10.0;
            if ($botCoor && $targetCoor) {
                $dx = (float)$botCoor['x'] - (float)$targetCoor['x'];
                $dy = (float)$botCoor['y'] - (float)$targetCoor['y'];
                $dist = sqrt($dx * $dx + $dy * $dy);
            }
            $marchSpeed = !empty($speeds) ? min($speeds) : 6;
            $weatherMult = self::getWeatherSpeedMultiplier($tribe);
            $effectiveSpeed = max(1.0, $marchSpeed * $weatherMult);
            $incSpeed = defined('INCREASE_SPEED') ? max(1, (int)INCREASE_SPEED) : 1;
            $duration = max(30, (int)round(($dist / $effectiveSpeed) * 3600 / $incSpeed));

            // 5. Buat record attack & movement pulang (sort_type = 4), lalu hapus dari enforcement
            $attackId = $database->addAttack(
                $wid,
                $t[1], $t[2], $t[3], $t[4], $t[5], $t[6], $t[7], $t[8], $t[9], $t[10], $hero,
                2, // Reinforcement
                0, 0, 0
            );
            if (!$attackId) {
                continue;
            }

            $database->addMovement(
                4, // Return movement
                $targetWref,
                $wid,
                $attackId,
                time(),
                time() + $duration
            );
            $database->query("DELETE FROM " . TB_PREFIX . "enforcement WHERE id = $enfId");

            $cropInfo = ($netCrop !== null && $netCrop < 0)
                ? "prod: " . round($netCrop) . "/jam"
                : "stok: " . round($storedCrop);
            $allyName = $row['ally_username'] ?? ('uid#' . $allyUid);
            $vname = $row['vname'] ?? ('wref#' . $targetWref);
            $recalledMsgs[] = "Recall {$totalWithHero} pasukan dari '{$allyName}' ({$vname}) karena gandum minus ({$cropInfo}) & serangan berakhir";
        }

        return !empty($recalledMsgs) ? implode(' | ', $recalledMsgs) : null;
    }

    /**
     * Automated King of the Hill Warfare for Benteng Kuno (0|0 / wref 20201).
     *
     * Handles:
     * 1. Bastion Defense / Reinforcement:
     *    - STRICT RULE: ONLY allowed if bot's alliance is currently occupying Benteng Kuno.
     *    - Dispatches defensive reinforcements (attack_type = 2) to maintain the 12-hour hold timer.
     * 2. Bastion Counter-Attack / Reclaim:
     *    - Triggered if bot's alliance previously held Benteng Kuno and was recently overthrown/dethroned.
     *    - Launches priority Normal Attack (attack_type = 3) to retake the throne.
     * 3. Bastion Conquest / Assault:
     *    - Triggered during active event when Benteng Kuno is held by rival alliance or Natars/Penjaga Kuno.
     *    - Gathers combat forces for a full Normal Attack (attack_type = 3) to wipe defenders and conquer.
     *
     * @param array $bot Bot village data row
     * @return string|null Log summary if action dispatched, or null
     */
    /**
     * Check if the bot village is actively competing to capture Benteng Kuno (not friendly with current holder).
     * Works for both alliance bots and solo bots.
     */
    public static function isBastionContestingBot(array $bot): bool {
        if (self::getConfig('BOT_AI_BASTION_WARFARE_ENABLED', true) === false) {
            return false;
        }
        if (!class_exists('Bastion')) {
            require_once __DIR__ . '/Bastion.php';
        }
        if (!Bastion::isEventActive()) {
            return false;
        }
        $uid = (int)($bot['uid'] ?? $bot['id'] ?? 0);
        $botAlliance = (int)($bot['alliance'] ?? 0);
        return !Bastion::isFriendlyWithHolder($uid, $botAlliance);
    }

    /**
     * Calculate the dynamic required strike force against Benteng Kuno.
     * Evaluates the fortress garrison at (0|0) and prevents tiny/tickle attacks.
     * Bots will amass troops until reaching this threshold before attacking.
     */
    public static function getBastionTargetStrikeForce(int $bastionWref = 0): int {
        if (!class_exists('Bastion')) {
            require_once __DIR__ . '/Bastion.php';
        }
        if ($bastionWref <= 0) {
            $bastionWref = class_exists('Bastion') ? Bastion::BASTION_WREF : 20201;
        }
        $defenderCount = 0;
        if (class_exists('Bastion')) {
            if (method_exists('Bastion', 'getBastionGarrison')) {
                $stationed = Bastion::getBastionGarrison();
                $defenderCount = (int)($stationed['total'] ?? 0);
            } elseif (method_exists('Bastion', 'getTotalTroops')) {
                $stationed = Bastion::getTotalTroops($bastionWref);
                $defenderCount = (int)($stationed['total'] ?? 0);
            }
        }

        // Ambang batas dasar minimal serang (default: 60 prajurit, atau sesuai config admin)
        $baseMin = (int)self::getConfig('BOT_AI_BASTION_MIN_ATTACK_TROOPS', 60);
        $intelRatio = (float)self::getConfig('BOT_AI_BASTION_GARRISON_FACTOR', 0.40);

        // Jika benteng memiliki penjaga (misal pemain atau penjaga kuno), targetkan proporsi yang wajar:
        if ($defenderCount > 0) {
            $scaled = max($baseMin, (int)round($defenderCount * $intelRatio));
        } else {
            $scaled = min($baseMin, 40);
        }
        return min(2500, $scaled);
    }

    public static function processBastionWarfare(array $bot): ?string {
        global $database;
        if (!isset($database) || $database === null) {
            return null;
        }

        require_once __DIR__ . '/Bastion.php';
        if (!Bastion::isEventActive()) {
            return null;
        }

        // Strict Blackout Window: Bots are forbidden from attacking Benteng Kuno at night (20:00 - 08:00)
        // to allow them to safely train and regenerate troops without attrition.
        if (self::isNightTime()) {
            return null;
        }

        // Feature toggle (default: true)
        if (self::getConfig('BOT_AI_BASTION_WARFARE_ENABLED', true) === false) {
            return null;
        }

        $botAlliance = (int)($bot['alliance'] ?? 0);
        $wid = (int)$bot['wref'];
        $uid = (int)($bot['uid'] ?? $bot['id'] ?? 0);
        $tribe = (int)$bot['tribe'];
        $pop = max(10, (int)($bot['pop'] ?? 10));

        // Coordinate check: get distance to (0|0)
        $botCoor = $database->getCoor($wid);
        if (!$botCoor) {
            return null;
        }
        $bastionWref = Bastion::BASTION_WREF;
        $bastionCoor = ['x' => 0, 'y' => 0];
        $dist = self::getDistance($botCoor['x'], $botCoor['y'], $bastionCoor['x'], $bastionCoor['y']);

        // Max distance filter (e.g. within 250 tiles)
        $maxBastionDist = defined('BOT_AI_MAX_BASTION_DISTANCE') ? (float)BOT_AI_MAX_BASTION_DISTANCE : 250.0;
        if ($dist > $maxBastionDist || $dist < 0.5) {
            return null;
        }

        // Check if this bot village already has an active outgoing movement toward Bastion
        $activeFromVillage = $database->query_return("
            SELECT COUNT(*) as active_cnt
            FROM " . TB_PREFIX . "movement m
            WHERE m.`from` = $wid AND m.`to` = $bastionWref AND m.sort_type = 3 AND m.proc = 0
        ");
        if ((int)($activeFromVillage[0]['active_cnt'] ?? 0) >= 1) {
            return null;
        }

        // 1. Village Cooldown Check: Prevent any single bot village from repeatedly marching on (0|0)
        // Gives the village at least 60 minutes to replenish troops and farm resources safely.
        $villageCooldown = (int)self::getConfig('BOT_AI_BASTION_VILLAGE_COOLDOWN', 3600);
        if ($villageCooldown > 0) {
            $recentVillageAction = $database->query_return("
                SELECT m.moveid
                FROM " . TB_PREFIX . "movement m
                WHERE m.`from` = $wid AND m.`to` = $bastionWref AND m.sort_type = 3
                  AND m.starttime >= " . (time() - $villageCooldown) . "
                LIMIT 1
            ");
            if (!empty($recentVillageAction)) {
                return null; // Desa bot sedang cooldown agar pasukannya pulih
            }
        }

        // Fetch standing units at home
        $tribeUnits = self::getTribeUnits($tribe);
        $unitCols = array_map(function($u) { return 'u' . $u; }, $tribeUnits['all']);
        $colsSql = implode(', ', $unitCols);
        $res = $database->query_return("SELECT {$colsSql}, hero FROM " . TB_PREFIX . "units WHERE vref = $wid");
        if (empty($res[0])) {
            return null;
        }
        $homeUnits = $res[0];

        $event = Bastion::getEvent();
        $holderAlly = (int)($event['holder_alliance'] ?? 0);
        $holderUid = (int)($event['holder_uid'] ?? 0);
        $previousHolderAlly = (int)($event['previous_holder_alliance'] ?? 0);
        $isFriendlyWithHolder = Bastion::isFriendlyWithHolder($uid, $botAlliance);

        // =========================================================================
        // SCENARIO 1: BOT (OR ITS ALLIANCE) CURRENTLY OCCUPIES BENTENG KUNO -> DEFEND / REINFORCE
        // =========================================================================
        if ($isFriendlyWithHolder) {
            // Priority roles for defense
            $defensiveRoles = ($tribe === 3)
                ? ['basic', 'inf_def', 'cav_def']
                : ['inf_def', 'cav_def', 'basic'];
            $secondaryRoles = ['inf_adv', 'cav_heavy', 'cav_light'];

            $availableDef = [];
            $totalDefAvailable = 0;
            foreach (array_merge($defensiveRoles, $secondaryRoles) as $role) {
                if (isset($tribeUnits[$role])) {
                    $uNum = $tribeUnits[$role];
                    $cnt = (int)($homeUnits['u' . $uNum] ?? 0);
                    if ($cnt > 0 && !isset($availableDef[$uNum])) {
                        $availableDef[$uNum] = $cnt;
                        $totalDefAvailable += $cnt;
                    }
                }
            }

            // Troop preservation: keep at least 25% of defense troops safe at home
            $homeReserve = max(self::getHomeReserve($pop), (int)round($totalDefAvailable * 0.25));
            $deployableDef = max(0, $totalDefAvailable - $homeReserve);
            $minTroops = 10;
            if ($deployableDef < $minTroops) {
                return null; // Garnisun pertahanan desa wajib aman
            }

            // Cap reinforcement helpers: allow up to 4 simultaneous alliance reinforcement marches (or 2 for solo bot)
            if ($botAlliance > 0) {
                $marchingHelpers = $database->query_return("
                    SELECT COUNT(*) as marching_cnt
                    FROM " . TB_PREFIX . "movement m
                    JOIN " . TB_PREFIX . "vdata v ON m.`from` = v.wref
                    JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                    WHERE u.alliance = $botAlliance AND m.`to` = $bastionWref 
                      AND m.sort_type = 3 AND m.proc = 0
                ");
                if ((int)($marchingHelpers[0]['marching_cnt'] ?? 0) >= 4) {
                    return null;
                }
            } else {
                $marchingHelpers = $database->query_return("
                    SELECT COUNT(*) as marching_cnt
                    FROM " . TB_PREFIX . "movement m
                    WHERE m.`from` = $wid AND m.`to` = $bastionWref 
                      AND m.sort_type = 3 AND m.proc = 0
                ");
                if ((int)($marchingHelpers[0]['marching_cnt'] ?? 0) >= 2) {
                    return null;
                }
            }

            // Send substantial reinforcement party: 70% of deployable troops, capped at max 1500 units
            $partySize = min(1500, max($minTroops, (int)floor($deployableDef * 0.70)));
            $dispatched = [];
            $dispatchedSpeeds = [];
            $remainingNeed = $partySize;

            foreach ($availableDef as $uNum => $avail) {
                if ($remainingNeed <= 0) break;
                $take = min($avail, $remainingNeed);
                if ($take > 0) {
                    $dispatched[$uNum] = $take;
                    $dispatchedSpeeds[] = self::getUnitSpeed($uNum);
                    $remainingNeed -= $take;
                }
            }

            if (empty($dispatched)) {
                return null;
            }

            // Deduct troops
            $unitNums = array_keys($dispatched);
            $amounts = array_values($dispatched);
            $database->modifyUnit($wid, $unitNums, $amounts, array_fill(0, count($amounts), 0));

            $marchSpeed = !empty($dispatchedSpeeds) ? min($dispatchedSpeeds) : 6;
            $incSpeed = defined('INCREASE_SPEED') ? max(1, (int)INCREASE_SPEED) : 1;
            $duration = max(30, (int)round(($dist / $marchSpeed) * 3600 / $incSpeed));

            $t = array_fill(1, 10, 0);
            $baseUnit = ($tribe - 1) * 10;
            foreach ($dispatched as $uNum => $cnt) {
                $slot = $uNum - $baseUnit;
                if ($slot >= 1 && $slot <= 10) {
                    $t[$slot] = $cnt;
                }
            }

            $attackId = $database->addAttack(
                $wid,
                $t[1], $t[2], $t[3], $t[4], $t[5], $t[6], $t[7], $t[8], $t[9], $t[10], 0,
                2, // Reinforcement (Bala Bantuan)
                0, 0, 0
            );

            if (!$attackId) {
                $database->modifyUnit($wid, $unitNums, $amounts, array_fill(0, count($amounts), 1));
                return null;
            }

            $database->addMovement(3, $wid, $bastionWref, $attackId, time(), time() + $duration);
            $totalDispatched = array_sum($dispatched);
            return "Benteng Kuno (Bertahan): Mengirim {$totalDispatched} prajurit bala bantuan untuk menjaga (0|0).";
        }

        // =========================================================================
        // SCENARIOS 2 & 3: BOT DOES NOT HOLD BENTENG KUNO -> MUST ATTACK / CAPTURE!
        // (Sesuai aturan: bala bantuan dilarang, harus menyerang dengan Normal Attack)
        // =========================================================================

        // Check if this is a COUNTER-ATTACK (Aliansi/bot baru saja dikalahkan/kehilangan benteng)
        $isCounterAttack = ($botAlliance > 0 && $previousHolderAlly > 0 && $previousHolderAlly === $botAlliance && $holderAlly !== $botAlliance);

        // 2. Pacing Cooldown: Space out attacks to allow fierce coordinated waves
        // 5 minutes between attacks for regular conquest, 2 minutes for counter-attack
        $defaultAllyCd = $isCounterAttack ? 120 : 300;
        $allyCooldown = (int)self::getConfig('BOT_AI_BASTION_ALLY_COOLDOWN', $defaultAllyCd);
        if ($allyCooldown > 0) {
            if ($botAlliance > 0) {
                $recentAllyAction = $database->query_return("
                    SELECT m.moveid
                    FROM " . TB_PREFIX . "movement m
                    JOIN " . TB_PREFIX . "vdata v ON m.`from` = v.wref
                    JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                    WHERE u.alliance = $botAlliance AND m.`to` = $bastionWref AND m.sort_type = 3
                      AND m.starttime >= " . (time() - $allyCooldown) . "
                    LIMIT 1
                ");
                if (!empty($recentAllyAction)) {
                    return null; // Aliansi bot sedang menjaga jeda serangan
                }
            } else {
                $recentSoloAction = $database->query_return("
                    SELECT m.moveid
                    FROM " . TB_PREFIX . "movement m
                    WHERE m.`from` = $wid AND m.`to` = $bastionWref AND m.sort_type = 3
                      AND m.starttime >= " . (time() - $allyCooldown) . "
                    LIMIT 1
                ");
                if (!empty($recentSoloAction)) {
                    return null;
                }
            }
        }

        // Gather all offensive combat units INCLUDING siege weapons (rams, catapults) for a true epic siege!
        $offensiveUnits = self::getOffensiveUnits($tribe, true);
        $availableCombat = [];
        $totalCombatAvailable = 0;
        foreach ($offensiveUnits as $uNum) {
            $cnt = (int)($homeUnits['u' . $uNum] ?? 0);
            if ($cnt > 0 && !isset($availableCombat[$uNum])) {
                $availableCombat[$uNum] = $cnt;
                $totalCombatAvailable += $cnt;
            }
        }

        // Army mobilization: keep small home reserve (20% or 15% in counter-attack)
        $reservePercent = $isCounterAttack ? 0.15 : 0.20;
        $homeReserve = max(self::getHomeReserve($pop), (int)round($totalCombatAvailable * $reservePercent));
        $deployableCombat = max(0, $totalCombatAvailable - $homeReserve);

        // 1. Dapatkan info pertahanan terkini di Benteng Kuno (0|0)
        $bastionGarrison = ['total' => 0];
        if (class_exists('Bastion')) {
            if (method_exists('Bastion', 'getBastionGarrison')) {
                $bastionGarrison = Bastion::getBastionGarrison();
            } elseif (method_exists('Bastion', 'getTotalTroops')) {
                $bastionGarrison = Bastion::getTotalTroops($bastionWref);
            }
        }
        $defenderCount = (int)($bastionGarrison['total'] ?? 0);

        // 2. Ambang batas target ekspedisi serang (Kumpulin Pasukan Dulu, cegah serangan geli-geli)
        $targetMinArmy = self::getBastionTargetStrikeForce($bastionWref);
        $minPop = (int)self::getConfig('BOT_AI_BASTION_MIN_POP', 40);
        $minTotalArmy = $isCounterAttack ? max(50, (int)round($targetMinArmy * 0.80)) : $targetMinArmy;
        $minDeployable = (int)round($minTotalArmy * 0.80);

        if ($pop < $minPop || $totalCombatAvailable < $minTotalArmy || $deployableCombat < $minDeployable) {
            return "Benteng Kuno: Menghimpun kekuatan tempur ($totalCombatAvailable / $minTotalArmy prajurit) sebelum melancarkan ekspedisi.";
        }

        // Coordination limiter: allow up to 3 simultaneous attacks en route per alliance (up to 4 if counter-attack)
        if ($botAlliance > 0) {
            $activeAllyAttacks = $database->query_return("
                SELECT COUNT(m.moveid) as ally_atks
                FROM " . TB_PREFIX . "movement m
                JOIN " . TB_PREFIX . "vdata v ON m.`from` = v.wref
                JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                WHERE u.alliance = $botAlliance AND m.`to` = $bastionWref 
                  AND m.sort_type = 3 AND m.proc = 0
            ");
            $maxConcurrent = $isCounterAttack ? 4 : 3;
            if ((int)($activeAllyAttacks[0]['ally_atks'] ?? 0) >= $maxConcurrent) {
                return null;
            }
        }

        // Tactical pacing roll: default 75% (aggressive focus on Benteng Kuno)
        $bastionChance = (int)self::getConfig('BOT_AI_BASTION_ATTACK_CHANCE', 75);
        if (!$isCounterAttack && $bastionChance < 100 && rand(1, 100) > $bastionChance) {
            return null;
        }

        // Massive Expeditionary Siege Force:
        // Regular attack: mobilize 80% to 90% of deployable combat forces
        // Counter-attack: mobilize 85% to 95% of deployable combat forces
        // Generous ceiling up to 3,500 troops so high-level bots send massive siege forces!
        $ratio = $isCounterAttack ? 0.90 : 0.85;
        $maxCap = (int)self::getConfig('BOT_AI_BASTION_MAX_ATTACK_TROOPS', 3500);
        $partySize = min($maxCap, max($minDeployable, (int)floor($deployableCombat * $ratio)));
        $partySize = min($partySize, $deployableCombat);

        $dispatched = [];
        $dispatchedSpeeds = [];
        $remainingNeed = $partySize;

        foreach ($availableCombat as $uNum => $avail) {
            if ($remainingNeed <= 0) break;
            $take = min($avail, $remainingNeed);
            if ($take > 0) {
                $dispatched[$uNum] = $take;
                $dispatchedSpeeds[] = self::getUnitSpeed($uNum);
                $remainingNeed -= $take;
            }
        }

        if (empty($dispatched)) {
            return null;
        }

        // Hero participation: only send hero if high health (>= 40%)
        $sendHero = 0;
        if (!empty($homeUnits['hero']) && (int)$homeUnits['hero'] > 0) {
            $hCheck = $database->query_return("SELECT heroid, health, dead FROM " . TB_PREFIX . "hero WHERE uid = $uid AND dead = 0 LIMIT 1");
            if (!empty($hCheck[0]) && (int)$hCheck[0]['dead'] === 0 && (float)$hCheck[0]['health'] >= 40) {
                $sendHero = 1;
                $database->query("UPDATE " . TB_PREFIX . "units SET hero = hero - 1 WHERE vref = $wid AND hero > 0");
            }
        }

        // Deduct troops
        $unitNums = array_keys($dispatched);
        $amounts = array_values($dispatched);
        $database->modifyUnit($wid, $unitNums, $amounts, array_fill(0, count($amounts), 0));

        $marchSpeed = !empty($dispatchedSpeeds) ? min($dispatchedSpeeds) : 6;
        $incSpeed = defined('INCREASE_SPEED') ? max(1, (int)INCREASE_SPEED) : 1;
        $duration = max(30, (int)round(($dist / $marchSpeed) * 3600 / $incSpeed));

        $t = array_fill(1, 10, 0);
        $baseUnit = ($tribe - 1) * 10;
        foreach ($dispatched as $uNum => $cnt) {
            $slot = $uNum - $baseUnit;
            if ($slot >= 1 && $slot <= 10) {
                $t[$slot] = $cnt;
            }
        }

        // CRITICAL: Normal Attack (attack_type = 3) is REQUIRED to conquer Benteng Kuno!
        $attackId = $database->addAttack(
            $wid,
            $t[1], $t[2], $t[3], $t[4], $t[5], $t[6], $t[7], $t[8], $t[9], $t[10], $sendHero,
            3, // Normal Attack (Wajib tipe 3 untuk merebut benteng)
            0, 0, 0
        );

        if (!$attackId) {
            $database->modifyUnit($wid, $unitNums, $amounts, array_fill(0, count($amounts), 1));
            if ($sendHero) {
                $database->query("UPDATE " . TB_PREFIX . "units SET hero = 1 WHERE vref = $wid");
            }
            return null;
        }

        $database->addMovement(3, $wid, $bastionWref, $attackId, time(), time() + $duration);
        $totalDispatched = array_sum($dispatched) + $sendHero;

        if ($isCounterAttack) {
            return "Benteng Kuno (Serangan Balasan Terukur): Mengerahkan regu {$totalDispatched} prajurit (Normal Attack) untuk merebut kembali tahta (0|0)!";
        } else {
            return "Benteng Kuno (Penyerangan Terukur): Mengerahkan regu {$totalDispatched} prajurit (Normal Attack) untuk menaklukkan pertahanan (0|0).";
        }
    }

    /**
     * Check if current time is within peaceful nighttime window (20:00 - 08:00).
     * Bots are strictly prohibited from attacking anyone (players, other bots, oases, revenge)
     * during this blackout window so they can safely train/regenerate troops.
     * Attacks are only permitted from 08:00:00 to 19:59:59 server time.
     */
    public static function isNightTime(): bool {
        if (!self::getConfig('BOT_AI_NIGHT_SLEEP_ENABLED', true)) {
            return false;
        }
        $startHour = (int)self::getConfig('BOT_AI_ATTACK_START_HOUR', defined('BOT_AI_ATTACK_START_HOUR') ? (int)BOT_AI_ATTACK_START_HOUR : 8);
        $endHour   = (int)self::getConfig('BOT_AI_ATTACK_END_HOUR', defined('BOT_AI_ATTACK_END_HOUR') ? (int)BOT_AI_ATTACK_END_HOUR : 20);
        $hour      = (int)date('G');

        if ($startHour < $endHour) {
            return ($hour < $startHour || $hour >= $endHour);
        }
        return ($hour >= $endHour && $hour < $startHour);
    }

    /**
     * Automated active reconnaissance scouting for bot players.
     * Dispatches pure scout missions (type 1) against nearby targets
     * while retaining an essential counter-espionage garrison at home.
     *
     * @param array $bot Bot user and village row
     * @return string|null Log message if scout mission was dispatched
     */
    public static function processScout(array $bot): ?string {
        if (self::isNightTime()) {
            return null; // No night scouting
        }

        // Ketika Event Benteng Kuno (Ancient Bastion) sedang aktif:
        // Misi pengintaian ke desa pemain ditangguhkan agar tidak mendistraksi pertahanan bot.
        if (self::getConfig('BOT_AI_BASTION_WARFARE_ENABLED', true) !== false) {
            if (!class_exists('Bastion')) {
                @include_once __DIR__ . '/Bastion.php';
            }
            if (class_exists('Bastion') && Bastion::isEventActive()) {
                return "Benteng Kuno sedang aktif: pengintaian desa pemain ditunda.";
            }
        }

        if (self::getConfig('BOT_AI_SCOUT_ENABLED', true) === false) {
            return null;
        }

        global $database;
        if (!isset($database) || $database === null) {
            return null;
        }

        $wid = (int)$bot['wref'];
        $uid = (int)$bot['uid'];
        $tribe = (int)$bot['tribe'];
        $pop = max(10, (int)$bot['pop']);

        $tribeUnits = self::getTribeUnits($tribe);
        $scoutUnit = $tribeUnits['scout'] ?? null;
        if (!$scoutUnit) {
            return null;
        }

        // Check standing scouts at home
        $res = $database->query_return("SELECT u{$scoutUnit} FROM " . TB_PREFIX . "units WHERE vref = $wid");
        $standingScouts = (int)($res[0]['u' . $scoutUnit] ?? 0);
        if ($standingScouts < 3) {
            return null; // Not enough scouts to spare
        }

        // Mandatory counter-espionage home reserve: keeps the village protected against enemy spies
        $homeScoutReserve = ($pop >= 500) ? 8 : (($pop >= 200) ? 4 : 2);
        $deployableScouts = $standingScouts - $homeScoutReserve;
        if ($deployableScouts < 2) {
            return null; // Keep home scouts for defense
        }

        // Limit concurrent outgoing scout missions from this village (max 1 active scout mission)
        $activeScouts = $database->query_return("
            SELECT COUNT(m.moveid) as cnt
            FROM " . TB_PREFIX . "movement m
            JOIN " . TB_PREFIX . "attacks a ON m.ref = a.id
            WHERE m.from = $wid AND m.sort_type = 3 AND a.attack_type = 1 AND m.proc = 0
        ");
        if ((int)($activeScouts[0]['cnt'] ?? 0) >= 1) {
            return null; // Already has an outgoing scouting mission
        }

        // Pacing: 50% chance per bot tick if eligible
        $scoutChance = (int)self::getConfig('BOT_AI_SCOUT_CHANCE', 50);
        if (rand(1, 100) > $scoutChance) {
            return null;
        }

        $botCoor = $database->getCoor($wid);
        if (!$botCoor) {
            return null;
        }

        $botAlliance = (int)($bot['alliance'] ?? 0);
        $maxScoutDist = (float)self::getConfig('BOT_AI_MAX_SCOUT_DISTANCE', 200.0);

        // Find candidate targets: strictly human players (non-bot, non-alliance, not protected) within radius (default 200 tiles)
        $targetCandidates = [];

        $bastionWref = class_exists('Bastion') ? Bastion::BASTION_WREF : 20201;
        $adminRaidSql = (defined('ADMIN_ALLOW_INCOMING_RAIDS') && ADMIN_ALLOW_INCOMING_RAIDS)
            ? "(u.access = 2 OR u.access = 9)"
            : "u.access = 2";

        // Query candidate player villages (strictly exclude fellow bots, system accounts, bandits, and protected players)
        $villages = $database->query_return("
            SELECT v.wref, v.name as vname, v.pop, v.owner, u.id as uid, u.username, u.alliance, u.access, u.protect,
                   u.is_bot, u.email, u.desc1, u.desc2,
                   w.x, w.y
            FROM " . TB_PREFIX . "vdata v
            JOIN " . TB_PREFIX . "users u ON v.owner = u.id
            JOIN " . TB_PREFIX . "wdata w ON v.wref = w.id
            WHERE v.wref != $wid
              AND v.wref != $bastionWref
              AND v.owner != $uid
              AND u.id NOT IN (1, 2, 4, 5, 91016)
              AND u.username NOT IN ('Gembong Bandit', 'Klan Assassin', 'Penjaga Kuno')
              AND u.email NOT LIKE '%bandit@system%'
              AND u.email NOT LIKE '%assassin@syndicate%'
              AND (u.is_bot = 0 OR u.is_bot IS NULL)
              AND u.email NOT LIKE '%@bot.travianz%'
              AND u.desc1 NOT LIKE '%[#BOT]%'
              AND u.desc2 NOT LIKE '%[#BOT]%'
              AND u.username NOT LIKE 'Bot_%'
              AND v.wref NOT IN (SELECT wref FROM " . TB_PREFIX . "bandit_camps WHERE status = 1)
              AND $adminRaidSql
              AND (u.protect IS NULL OR u.protect < " . time() . ")
        ");

        if (!empty($villages)) {
            $maxGangAttacks = (int)self::getConfig('BOT_AI_GANG_ATTACK_MAX', 1);

            foreach ($villages as $v) {
                $targetUid = (int)($v['uid'] ?? $v['owner'] ?? 0);
                $targetWid = (int)$v['wref'];

                // 1. Strictly verify the target is NOT a bot (no scouting fellow bots)
                if (self::isBotUser($targetUid)) {
                    continue;
                }
                $isBot = (!empty($v['is_bot']) ||
                          strpos((string)($v['email'] ?? ''), '@bot.travianz') !== false ||
                          strpos((string)($v['desc1'] ?? ''), '[#BOT]') !== false ||
                          strpos((string)($v['desc2'] ?? ''), '[#BOT]') !== false ||
                          strpos((string)($v['username'] ?? ''), 'Bot_') === 0);
                if ($isBot) {
                    continue;
                }

                // 2. Skip bandit, assassin sanctuary, and bastion targets
                if (self::isProtectedSpecialTarget($targetWid)) {
                    continue;
                }

                // 3. Skip alliance members
                if ($botAlliance > 0 && (int)$v['alliance'] === $botAlliance) {
                    continue;
                }

                // 4. Skip beginner protected villages
                if (method_exists($database, 'hasBeginnerProtection') && $database->hasBeginnerProtection($targetWid)) {
                    continue;
                }

                // 5. Check distance within max scout distance (radius 200 petak)
                $dist = self::getDistance($botCoor['x'], $botCoor['y'], (int)$v['x'], (int)$v['y']);
                if ($dist < 0.5 || $dist > $maxScoutDist) {
                    continue;
                }

                // 6. Cegah bot mengirim scout ganda jika bot ini sudah memiliki gerakan aktif ke target tersebut
                $ongoingToTarget = $database->query_return("
                    SELECT moveid
                    FROM " . TB_PREFIX . "movement
                    WHERE `from` = $wid AND `to` = $targetWid AND sort_type = 3 AND proc = 0
                    LIMIT 1
                ");
                if (!empty($ongoingToTarget)) {
                    continue;
                }

                // 7. Anti-Dogpiling: Lewati desa yang saat ini sudah memiliki serangan/intai aktif dari bot
                if (self::getActiveIncomingBotAttacks($targetWid) >= $maxGangAttacks) {
                    continue;
                }

                $targetCandidates[] = [
                    'wref' => $targetWid,
                    'vname' => $v['vname'],
                    'owner' => $targetUid,
                    'username' => $v['username'],
                    'dist' => $dist,
                    'is_oasis' => false,
                ];
            }
        }

        if (empty($targetCandidates)) {
            return null;
        }

        // Pick one target (weighted towards closer targets)
        usort($targetCandidates, function($a, $b) {
            return $a['dist'] <=> $b['dist'];
        });
        $pickIndex = rand(0, min(4, count($targetCandidates) - 1));
        $target = $targetCandidates[$pickIndex];

        // Number of scouts to dispatch: 2 to 5 units
        $sendCount = min($deployableScouts, rand(2, 5));
        if ($sendCount <= 0) {
            return null;
        }

        // Fetch scout unit data for march speed
        global ${'u' . $scoutUnit};
        if (!isset(${'u' . $scoutUnit})) {
            include_once __DIR__ . '/Data/unitdata.php';
        }
        $uData = ${'u' . $scoutUnit} ?? null;
        $marchSpeed = (int)($uData['speed'] ?? 16);
        $increaseSpeed = defined('INCREASE_SPEED') ? max(1, (float)INCREASE_SPEED) : 1.0;
        $duration = max(30, (int)round(($target['dist'] / $marchSpeed) * 3600 / $increaseSpeed));

        // Last-mile Anti-Dogpiling Check untuk Pengintaian ke Desa Pemain Manusia:
        // Verifikasi instan sebelum pasukan dipotong
        $maxGangAttacks = (int)self::getConfig('BOT_AI_GANG_ATTACK_MAX', 1);
        if (self::getActiveIncomingBotAttacks((int)$target['wref']) >= $maxGangAttacks) {
            return null;
        }

        // Deduct scouts from village
        $database->modifyUnit($wid, [$scoutUnit], [$sendCount], [0]);

        // Map dispatched unit into t1..t10
        $t = array_fill(1, 10, 0);
        $baseUnit = ($tribe - 1) * 10;
        $slot = $scoutUnit - $baseUnit;
        if ($slot >= 1 && $slot <= 10) {
            $t[$slot] = $sendCount;
        }

        // Spy type: 1 = spy resources and troops, 2 = spy defenses and troops
        $spyMode = rand(1, 2);

        $attackId = $database->addAttack(
            $wid,
            $t[1], $t[2], $t[3], $t[4], $t[5], $t[6], $t[7], $t[8], $t[9], $t[10], 0,
            1, // attack_type = 1 (Spy / Scouting mission)
            0, 0,
            $spyMode
        );

        if (!$attackId) {
            // Refund scouts on failure
            $database->modifyUnit($wid, [$scoutUnit], [$sendCount], [1]);
            return null;
        }

        // Add movement
        $database->addMovement(
            3, // Attack/Scout movement
            $wid,
            $target['wref'],
            $attackId,
            time(),
            time() + $duration
        );

        $scoutName = self::getUnitName($scoutUnit);
        $modeDesc = ($spyMode === 1) ? 'sumber daya & pasukan' : 'pertahanan & bangunan';
        return "Pengintaian diluncurkan! {$sendCount} {$scoutName} dikirim mengintai target {$target['vname']} ({$target['username']} - Pemain Asli) [mode: {$modeDesc}] - jarak: " . round($target['dist'], 1) . " tile, tiba dalam {$duration}s";
    }

    /**
     * Process automated raids to nearby villages.
     * Supports dynamic scaling:
     * - Raid party size scales with standing army (up to 120 troops under dynamic scaling)
     * - Dispatches combined arms (infantry + cavalry + Hero)
     * - Calculates duration using the slowest marching unit
     */
    public static function processAttack(array $bot) {
        // Strict Blackout Window: Bots are forbidden from attacking ANYONE (including bots, players, oases, revenge)
        // between 20:00 (8:00 PM) and 08:00 (8:00 AM) server time so troops can safely regenerate.
        if (self::isNightTime()) {
            return null;
        }

        // Ketika Event Benteng Kuno (Ancient Bastion) sedang aktif:
        // Seluruh serangan rutin dan balas dendam ke pemain DITANGGUHKAN 100%!
        // Seluruh kekuatan militer bot dipusatkan penuh untuk merebut dan mempertahankan Benteng Kuno di (0|0).
        if (self::getConfig('BOT_AI_BASTION_WARFARE_ENABLED', true) !== false) {
            if (!class_exists('Bastion')) {
                @include_once __DIR__ . '/Bastion.php';
            }
            if (class_exists('Bastion') && Bastion::isEventActive()) {
                return "Benteng Kuno sedang aktif: serangan ke pemain ditangguhkan, seluruh fokus militer dipusatkan untuk perang di (0|0).";
            }
        }

        global $database;

        $wid = (int)$bot['wref'];
        $uid = (int)$bot['uid'];
        $tribe = (int)$bot['tribe'];
        $pop = max(10, (int)$bot['pop']);

        // Mandatory Home Garrison Reserve:
        $homeReserve = self::getHomeReserve($pop);
        $minDeployable = max(20, min(50, (int)round($pop * 0.15)));
        $minTroopsConfig = (int)self::getConfig('BOT_AI_MIN_RAID_TROOPS', defined('BOT_AI_MIN_RAID_TROOPS') ? (int)BOT_AI_MIN_RAID_TROOPS : 25);
        $minAttackForce = max($minDeployable, $minTroopsConfig);

        $attackChance = (int)self::getConfig('BOT_AI_ATTACK_CHANCE', defined('BOT_AI_ATTACK_CHANCE') ? (int)BOT_AI_ATTACK_CHANCE : 50);
        $maxDistance = (float)self::getConfig('BOT_AI_MAX_DISTANCE', defined('BOT_AI_MAX_DISTANCE') ? (float)BOT_AI_MAX_DISTANCE : 70.0);
        $maxConcurrent = (int)self::getConfig('BOT_AI_MAX_CONCURRENT_ATTACKS', defined('BOT_AI_MAX_CONCURRENT_ATTACKS') ? (int)BOT_AI_MAX_CONCURRENT_ATTACKS : 1);
        $dynamicScaling = (bool)self::getConfig('BOT_AI_DYNAMIC_SCALING', defined('BOT_AI_DYNAMIC_SCALING') ? (bool)BOT_AI_DYNAMIC_SCALING : true);

        // Allow up to 2 concurrent raids for developed villages
        if ($dynamicScaling && $pop >= 300) {
            $maxConcurrent = max(2, $maxConcurrent);
        }

        $tribeUnits = self::getTribeUnits($tribe);

        // Fetch available units at home (including hero)
        $unitCols = array_map(function($u) { return 'u' . $u; }, $tribeUnits['all']);
        $colsSql = implode(', ', $unitCols);
        $res = $database->query_return("SELECT {$colsSql}, hero FROM " . TB_PREFIX . "units WHERE vref = $wid");

        if (empty($res[0])) {
            return null;
        }

        $homeUnits = $res[0];

        $ramNum = $tribeUnits['ram'] ?? null;
        $catNum = $tribeUnits['catapult'] ?? null;
        $siegeUnits = array_values(array_filter([$ramNum, $catNum]));

        // Distinguish non-siege offensive combat units vs siege units (rams & catapults)
        // Strictly exclude defensive units (e.g. Phalanx u21, Praetorian u2, Spearman u12, Druidrider u25)
        $offensiveUnits = self::getOffensiveUnits($tribe, false);
        $availableNonSiege = [];
        $totalNonSiegeAvailable = 0;

        foreach ($offensiveUnits as $uNum) {
            $cnt = (int)($homeUnits['u' . $uNum] ?? 0);
            if ($cnt > 0) {
                $availableNonSiege[$uNum] = $cnt;
                $totalNonSiegeAvailable += $cnt;
            }
        }

        $availableSiege = [];
        $totalSiegeAvailable = 0;
        foreach ($siegeUnits as $uNum) {
            $cnt = (int)($homeUnits['u' . $uNum] ?? 0);
            if ($cnt > 0) {
                $availableSiege[$uNum] = $cnt;
                $totalSiegeAvailable += $cnt;
            }
        }

        $totalCombatAvailable = $totalNonSiegeAvailable + $totalSiegeAvailable;

        // Hitung total pasukan bertahan murni yang sedang ada di rumah (misal Phalanx, Praetorian, Tombak, dll.)
        $scoutU = $tribeUnits['scout'] ?? 0;
        $chiefU = self::getChiefUnit($tribe);
        $settlerU = $tribe * 10;
        $totalDefensiveAtHome = 0;
        foreach ($tribeUnits['all'] as $uNum) {
            if (!in_array($uNum, $offensiveUnits, true) && !in_array($uNum, $siegeUnits, true)) {
                // Kecualikan scout, settler, chief dari hitungan pertahanan aktif
                if ($uNum === $scoutU || $uNum === $settlerU || $uNum === $chiefU) continue;
                $totalDefensiveAtHome += (int)($homeUnits['u' . $uNum] ?? 0);
            }
        }

        // Defisit pertahanan rumah: Jika pasukan bertahan sudah mencukupi $homeReserve,
        // seluruh pasukan serang ($totalCombatAvailable) bebas dikerahkan tanpa ditahan!
        $defenseDeficit = max(0, $homeReserve - $totalDefensiveAtHome);
        $deployableCombat = max(0, $totalCombatAvailable - $defenseDeficit);
        if ($deployableCombat < $minAttackForce) {
            return null; // Pasukan tempur ofensif belum mencukupi batas minimal serangan
        }

        // Mode Himpun Pasukan (Anti-Misi Bunuh Diri):
        // Jika fitur ini diaktifkan di admin, tahan seluruh serangan (raid biasa & balas dendam) sampai
        // kekuatan tempur siap serang ($deployableCombat) mencapai ambang batas minimal yang ditentukan admin.
        $massArmyFirst = (bool)self::getConfig('BOT_AI_MASS_ARMY_FIRST', false);
        $massArmyMinTroops = max(50, (int)self::getConfig('BOT_AI_MASS_ARMY_MIN_TROOPS', 1000));
        if ($massArmyFirst && $deployableCombat < $massArmyMinTroops) {
            return "Mode Himpun Pasukan aktif: desa sedang menghimpun kekuatan tempur ({$deployableCombat}/{$massArmyMinTroops} unit) sebelum menyerang demi mencegah misi bunuh diri.";
        }

        // Cek apakah desa sedang fokus menghimpun pasukan untuk ekspedisi Benteng Kuno (War Mobilization)
        if (self::isBastionContestingBot($bot) && self::getConfig('BOT_AI_BASTION_WAR_MOBILIZATION', true)) {
            $bastionTarget = self::getBastionTargetStrikeForce();
            // Jika total pasukan tempur ofensif saat ini masih di bawah target Benteng Kuno,
            // tahan serangan raid biasa agar pasukan tidak terpecah atau mati sia-sia sebelum perang benteng!
            if ($totalCombatAvailable < $bastionTarget) {
                return null; // Tahan pasukan tempur untuk persiapan ekspedisi Benteng Kuno
            }
        }

        // Check active outgoing attacks (only count real attacks/raids; exclude defensive reinforcements)
        $resActive = $database->query_return("
            SELECT COUNT(m.moveid) as active_attacks
            FROM " . TB_PREFIX . "movement m
            LEFT JOIN " . TB_PREFIX . "attacks a ON m.ref = a.id
            WHERE m.`from` = $wid AND m.sort_type = 3 AND m.proc = 0
              AND (a.attack_type IS NULL OR a.attack_type IN (3, 4))
        ");
        $activeAttacks = (int)($resActive[0]['active_attacks'] ?? 0);
        if ($activeAttacks >= 3) {
            return null;
        }

        // Get bot village coordinates
        $botCoor = $database->getCoor($wid);
        if (!$botCoor) {
            return null;
        }

        $protectedList = defined('PROTECTED_PLAYERS') && strlen(PROTECTED_PLAYERS) > 0
            ? array_map('trim', explode(',', PROTECTED_PLAYERS))
            : [];
        $botAlliance = (int)($bot['alliance'] ?? 0);
        $revengeMaxDist = defined('BOT_AI_REVENGE_MAX_DISTANCE') ? (float)BOT_AI_REVENGE_MAX_DISTANCE : 250.0;

        // =========================================================================
        // PRIORITY 1: GLOBAL & ALLIANCE REVENGE (Balas Dendam Aktif & Laporan Tempur)
        // =========================================================================
        $revengeTarget = null;
        $pendingBotRevengeTarget = null;
        $isRevenge = false;

        if (!defined('BOT_AI_REVENGE_ENABLED') || BOT_AI_REVENGE_ENABLED) {
            $attackerWrefs = []; // [attacker_wref => last_incident_time]

            // Channel A: Serangan Musuh yang Sedang Aktif Berjalan Menuju Bot atau Sekutu
            // Pasukan musuh sedang di jalan, desa asalnya rentan diserang balik!
            $allyWrefs = [$wid];
            if ($botAlliance > 0) {
                $allyVids = $database->query_return("
                    SELECT v.wref
                    FROM " . TB_PREFIX . "vdata v
                    JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                    WHERE u.alliance = $botAlliance
                ");
                if (!empty($allyVids)) {
                    $allyWrefs = array_map('intval', array_column($allyVids, 'wref'));
                }
            }
            $allyWrefFilter = implode(',', array_unique($allyWrefs));

            $activeIncoming = $database->query_return("
                SELECT m.`from` as attacker_wref, m.starttime, m.endtime, a.attack_type
                FROM " . TB_PREFIX . "movement m
                JOIN " . TB_PREFIX . "attacks a ON m.ref = a.id
                WHERE m.`to` IN ($allyWrefFilter)
                  AND m.sort_type = 3
                  AND m.proc = 0
                  AND a.attack_type IN (3, 4)
                  AND m.`from` != $wid
                ORDER BY m.starttime DESC
                LIMIT 15
            ");

            if (!empty($activeIncoming)) {
                foreach ($activeIncoming as $inc) {
                    if (!self::isAttackVisibleUnderWeather((int)($inc['endtime'] ?? 0), (int)($inc['attack_type'] ?? 3))) {
                        continue; // Hidden by Karhutla smoke haze
                    }
                    $aw = (int)$inc['attacker_wref'];
                    if ($aw > 0 && !isset($attackerWrefs[$aw])) {
                        $attackerWrefs[$aw] = (int)$inc['starttime'];
                    }
                }
            }

            // Channel B: Laporan Tempur Terakhir (ndata) 24 jam terakhir
            $recentAttacks = [];
            if ($botAlliance > 0) {
                $recentAttacks = $database->query_return("
                    SELECT n.data, n.time
                    FROM " . TB_PREFIX . "ndata n
                    JOIN " . TB_PREFIX . "users u ON n.uid = u.id
                    WHERE (n.uid = $uid OR u.alliance = $botAlliance)
                      AND n.ntype IN (4, 5, 6, 7)
                      AND n.time >= " . (time() - 86400) . "
                    ORDER BY n.id DESC LIMIT 50
                ");
            } else {
                $recentAttacks = $database->query_return("
                    SELECT data, time
                    FROM " . TB_PREFIX . "ndata
                    WHERE uid = $uid
                      AND ntype IN (4, 5, 6, 7)
                      AND time >= " . (time() - 86400) . "
                    ORDER BY id DESC LIMIT 20
                ");
            }

            if (!empty($recentAttacks)) {
                foreach ($recentAttacks as $atkNotice) {
                    $parts = explode(',', $atkNotice['data']);
                    if (isset($parts[1]) && is_numeric($parts[1])) {
                        $w = (int)$parts[1];
                        if ($w > 0) {
                            $t = (int)$atkNotice['time'];
                            if (!isset($attackerWrefs[$w]) || $t > $attackerWrefs[$w]) {
                                $attackerWrefs[$w] = $t;
                            }
                        }
                    }
                }
            }

            if (!empty($attackerWrefs)) {
                $wrefList = implode(',', array_keys($attackerWrefs));
                $bastionWref = class_exists('Bastion') ? Bastion::BASTION_WREF : 20201;
                $adminRaidSql = (defined('ADMIN_ALLOW_INCOMING_RAIDS') && ADMIN_ALLOW_INCOMING_RAIDS)
                    ? "(u.access < 8 OR u.access = 9)"
                    : "u.access < 8";

                $targetVillages = $database->query_return("
                    SELECT v.wref, v.owner, v.name as vname, v.pop, w.x, w.y, u.username, u.access, u.protect, u.alliance,
                           u.is_bot, u.email, u.desc1, u.desc2
                    FROM " . TB_PREFIX . "vdata v
                    JOIN " . TB_PREFIX . "wdata w ON v.wref = w.id
                    JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                    WHERE v.wref IN ($wrefList)
                      AND v.wref != $wid
                      AND v.wref != $bastionWref
                      AND v.owner != $uid
                      AND u.id NOT IN (1, 2, 4, 5, 91016)
                      AND u.username NOT IN ('Gembong Bandit', 'Klan Assassin', 'Penjaga Kuno')
                      AND u.email NOT LIKE '%bandit@system%'
                      AND u.email NOT LIKE '%assassin@syndicate%'
                      AND v.wref NOT IN (SELECT wref FROM " . TB_PREFIX . "bandit_camps WHERE status = 1)
                      AND u.access != 0
                      AND $adminRaidSql
                      AND u.protect < " . time() . "
                ");

                if (!empty($targetVillages)) {
                    $validPlayerRevenge = [];
                    $validBotRevenge = [];

                    foreach ($targetVillages as $tgt) {
                        if (self::isProtectedSpecialTarget((int)$tgt['wref'])) {
                            continue;
                        }
                        if (in_array($tgt['username'], $protectedList, true)) {
                            continue;
                        }
                        if ($botAlliance > 0 && !empty($tgt['alliance']) && (int)$tgt['alliance'] === $botAlliance) {
                            continue;
                        }

                        $w = (int)$tgt['wref'];
                        $lastAtkTime = (int)($attackerWrefs[$w] ?? 0);

                        // Cek apakah bot ini sudah meluncurkan serangan balasan setelah insiden ini terjadi
                        $alreadyRetaliated = $database->query_return("
                            SELECT moveid
                            FROM " . TB_PREFIX . "movement
                            WHERE `from` = $wid AND `to` = $w AND sort_type = 3 AND starttime >= $lastAtkTime
                            LIMIT 1
                        ");
                        if (!empty($alreadyRetaliated)) {
                            continue; // Sudah melancarkan balas dendam untuk insiden ini
                        }

                        // 1. Cek apakah ada gerakan serangan aktif yang sedang berjalan ke desa target dari bot ini
                        $ongoingToTarget = $database->query_return("
                            SELECT moveid
                            FROM " . TB_PREFIX . "movement
                            WHERE `from` = $wid AND `to` = $w AND sort_type = 3 AND proc = 0
                            LIMIT 1
                        ");
                        if (!empty($ongoingToTarget)) {
                            continue;
                        }

                        // 2. War Fatigue & Anti-Ping-Pong Cooldown:
                        // Cegah balas-membalas non-stop antara 2 desa dalam 2 jam (7200 detik)
                        $revengeCooldown = defined('BOT_AI_REVENGE_COOLDOWN') ? (int)BOT_AI_REVENGE_COOLDOWN : 7200;
                        $recentRetaliation = $database->query_return("
                            SELECT moveid
                            FROM " . TB_PREFIX . "movement
                            WHERE `from` = $wid AND `to` = $w AND sort_type = 3 AND starttime >= " . (time() - $revengeCooldown) . "
                            LIMIT 1
                        ");
                        if (!empty($recentRetaliation)) {
                            continue; // Masih dalam masa jeda / pendinginan perang
                        }

                        // 3. Anti-Dogpiling & Anti-Bullying pada Balas Dendam (Revenge):
                        // Pastikan balas dendam tetap mematuhi batas maksimal serangan serentak ke desa pemain manusia!
                        $isTargetBot = (!empty($tgt['is_bot']) ||
                                        strpos((string)($tgt['email'] ?? ''), '@bot.travianz') !== false ||
                                        strpos((string)($tgt['desc1'] ?? ''), '[#BOT]') !== false ||
                                        strpos((string)($tgt['desc2'] ?? ''), '[#BOT]') !== false ||
                                        strpos((string)($tgt['username'] ?? ''), 'Bot_') === 0);
                        $tgt['is_bot'] = $isTargetBot;

                        if (!$isTargetBot) {
                            $maxGangAttacks = (int)self::getConfig('BOT_AI_GANG_ATTACK_MAX', 1);
                            if (self::getActiveIncomingBotAttacks($w) >= $maxGangAttacks) {
                                continue; // Desa pemain sudah sedang diserang oleh bot lain, jangan dikerubungi!
                            }
                        } elseif ($botAlliance > 0) {
                            // Antar-bot: batasi maksimal 2 serangan per aliansi
                            $allianceSwarm = $database->query_return("
                                SELECT COUNT(m.moveid) as ally_atks
                                FROM " . TB_PREFIX . "movement m
                                JOIN " . TB_PREFIX . "vdata v ON m.`from` = v.wref
                                JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                                WHERE u.alliance = $botAlliance AND m.`to` = $w AND m.sort_type = 3 AND m.proc = 0
                            ");
                            if ((int)($allianceSwarm[0]['ally_atks'] ?? 0) >= 2) {
                                continue;
                            }
                        }

                        $dist = self::getDistance($botCoor['x'], $botCoor['y'], $tgt['x'], $tgt['y']);
                        if ($dist < 0.5) {
                            continue;
                        }

                        // Jangkauan Balas Dendam (default 250 tile atau 0 untuk tanpa batas)
                        if ($revengeMaxDist > 0 && $dist > $revengeMaxDist) {
                            continue;
                        }

                        $tgt['dist'] = $dist;
                        $tgt['last_incident_time'] = $lastAtkTime;

                        $isBotTarget = (!empty($tgt['is_bot']) ||
                                        strpos((string)($tgt['email'] ?? ''), '@bot.travianz') !== false ||
                                        strpos((string)($tgt['desc1'] ?? ''), '[#BOT]') !== false ||
                                        strpos((string)($tgt['desc2'] ?? ''), '[#BOT]') !== false ||
                                        strpos((string)($tgt['username'] ?? ''), 'Bot_') === 0);
                        $tgt['is_bot'] = $isBotTarget;

                        if ($isBotTarget) {
                            $validBotRevenge[] = $tgt;
                        } else {
                            $validPlayerRevenge[] = $tgt;
                        }
                    }

                    $sortRevenge = function(&$arr) {
                        usort($arr, function($a, $b) {
                            if ($a['last_incident_time'] !== $b['last_incident_time']) {
                                return $b['last_incident_time'] <=> $a['last_incident_time'];
                            }
                            return $a['dist'] <=> $b['dist'];
                        });
                    };

                    // Jika ada pemain manusia yang menyerang, ITU ADALAH PRIORITAS BALAS DENDAM UTAMA (#1)
                    if (!empty($validPlayerRevenge)) {
                        $sortRevenge($validPlayerRevenge);
                        $revengeTarget = $validPlayerRevenge[0];
                        $isRevenge = true;
                    } elseif (!empty($validBotRevenge)) {
                        // Jika yang menyerang sesama bot, simpan sebagai opsi cadangan,
                        // JANGAN kunci langsung agar bot tidak terjebak loop perang sesama bot!
                        $sortRevenge($validBotRevenge);
                        $pendingBotRevengeTarget = $validBotRevenge[0];
                    }
                }
            }
        }

        // =========================================================================
        // TARGET SELECTION & PEACEFUL HOUR CHECKS
        // =========================================================================
        $target = null;

        if ($revengeTarget !== null) {
            // REVENGE IS ACTIVE (Balas dendam nyata ke pemain manusia):
            $target = $revengeTarget;
        } else {
            // REGULAR RANDOM RAID (FARMING):
            // Check active attacks limit for routine farming raids
            if ($activeAttacks >= $maxConcurrent) {
                return null;
            }

            // Check attack window (default 08:00 - 20:00 server time)
            if (self::isNightTime()) {
                return null; // Outside attack hours
            }

            // Probability roll for regular raids (default 50%)
            if (rand(1, 100) > $attackChance) {
                return null;
            }

            $bastionWref = class_exists('Bastion') ? Bastion::BASTION_WREF : 20201;
            $adminRaidSql = (defined('ADMIN_ALLOW_INCOMING_RAIDS') && ADMIN_ALLOW_INCOMING_RAIDS)
                ? "(u.access < 8 OR u.access = 9)"
                : "u.access < 8";

            // Query candidate target villages
            $targets = $database->query_return("
                SELECT v.wref, v.owner, v.name as vname, v.pop, w.x, w.y, u.username, u.access, u.protect, u.alliance,
                       u.is_bot, u.email, u.desc1, u.desc2
                FROM " . TB_PREFIX . "vdata v
                JOIN " . TB_PREFIX . "wdata w ON v.wref = w.id
                JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                WHERE v.wref != $wid
                  AND v.wref != $bastionWref
                  AND v.owner != $uid
                  AND u.id NOT IN (1, 2, 4, 5, 91016)
                  AND u.username NOT IN ('Gembong Bandit', 'Klan Assassin', 'Penjaga Kuno')
                  AND u.email NOT LIKE '%bandit@system%'
                  AND u.email NOT LIKE '%assassin@syndicate%'
                  AND v.wref NOT IN (SELECT wref FROM " . TB_PREFIX . "bandit_camps WHERE status = 1)
                  AND u.access != 0
                  AND $adminRaidSql
                  AND u.protect < " . time() . "
            ");

            if (empty($targets) && empty($pendingBotRevengeTarget)) {
                return null;
            }

            // Anti-Bullying, Anti-Dogpiling, and Fair Rotation Protection:
            $globalCooldownSec = (int)self::getConfig('BOT_AI_TARGET_GLOBAL_COOLDOWN', 2700); // Default 45 mins
            $maxIncomingBotAttacks = (int)self::getConfig('BOT_AI_GANG_ATTACK_MAX', 1); // Max 1 active incoming bot attack per village

            $activeBotAttacksMap = [];
            $recentBotAttacksMap = [];

            // 1. Serangan bot yang sedang aktif berjalan ke suatu desa (proc = 0)
            $activeIncomingRows = $database->query_return("
                SELECT m.`to` as target_wref, COUNT(m.moveid) as cnt
                FROM " . TB_PREFIX . "movement m
                JOIN " . TB_PREFIX . "vdata v ON m.`from` = v.wref
                JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                WHERE m.sort_type = 3 AND m.proc = 0
                  AND (u.is_bot = 1 OR u.email LIKE '%@bot.travianz' OR u.desc1 LIKE '%[#BOT]%' OR u.desc2 LIKE '%[#BOT]%' OR u.username LIKE 'Bot_%')
                GROUP BY m.`to`
            ");
            if (!empty($activeIncomingRows)) {
                foreach ($activeIncomingRows as $air) {
                    $activeBotAttacksMap[(int)$air['target_wref']] = (int)$air['cnt'];
                }
            }

            // 2. Serangan bot terakhir ke suatu desa dalam kurun masa jeda global
            $recentBotRows = $database->query_return("
                SELECT m.`to` as target_wref, MAX(m.starttime) as last_time
                FROM " . TB_PREFIX . "movement m
                JOIN " . TB_PREFIX . "vdata v ON m.`from` = v.wref
                JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                WHERE m.sort_type = 3 AND m.starttime >= " . (time() - $globalCooldownSec) . "
                  AND (u.is_bot = 1 OR u.email LIKE '%@bot.travianz' OR u.desc1 LIKE '%[#BOT]%' OR u.desc2 LIKE '%[#BOT]%' OR u.username LIKE 'Bot_%')
                GROUP BY m.`to`
            ");
            if (!empty($recentBotRows)) {
                foreach ($recentBotRows as $rbr) {
                    $recentBotAttacksMap[(int)$rbr['target_wref']] = (int)$rbr['last_time'];
                }
            }

            $candidates = [];
            $playerCandidates = [];
            $botCandidates = [];
            $maxPlayerDist = (float)self::getConfig('BOT_AI_MAX_PLAYER_DISTANCE', 200.0);

            if (!empty($targets)) {
                foreach ($targets as $tgt) {
                    if (self::isProtectedSpecialTarget((int)$tgt['wref'])) {
                        continue;
                    }
                    if (in_array($tgt['username'], $protectedList, true)) {
                        continue;
                    }
                    if ($botAlliance > 0 && !empty($tgt['alliance']) && (int)$tgt['alliance'] === $botAlliance) {
                        continue;
                    }

                    $dist = self::getDistance($botCoor['x'], $botCoor['y'], $tgt['x'], $tgt['y']);
                    if ($dist < 0.5) {
                        continue;
                    }

                    // Deteksi apakah target adalah bot atau pemain asli (manusia)
                    $isBot = (!empty($tgt['is_bot']) ||
                              strpos((string)($tgt['email'] ?? ''), '@bot.travianz') !== false ||
                              strpos((string)($tgt['desc1'] ?? ''), '[#BOT]') !== false ||
                              strpos((string)($tgt['desc2'] ?? ''), '[#BOT]') !== false ||
                              strpos((string)($tgt['username'] ?? ''), 'Bot_') === 0);
                    $tgt['is_bot'] = $isBot;

                    // Batas jangkauan: untuk pemain asli diberi toleransi jangkauan hingga 200 tile agar selalu terjangkau
                    $maxAllowedDist = $isBot ? $maxDistance : max($maxDistance, $maxPlayerDist);
                    if ($dist > $maxAllowedDist) {
                        continue;
                    }

                    $tw = (int)$tgt['wref'];

                    // 1. Cek apakah bot ini sudah memiliki gerakan serangan aktif yang sedang berjalan ke desa target
                    $ongoingToTarget = $database->query_return("
                        SELECT moveid
                        FROM " . TB_PREFIX . "movement
                        WHERE `from` = $wid AND `to` = $tw AND sort_type = 3 AND proc = 0
                        LIMIT 1
                    ");
                    if (!empty($ongoingToTarget)) {
                        continue;
                    }

                    // 2. Anti-Dogpiling: Jangan kerubungi desa yang saat ini sedang diserang oleh bot lain
                    $activeIncoming = $activeBotAttacksMap[$tw] ?? 0;
                    if ($activeIncoming >= $maxIncomingBotAttacks) {
                        continue;
                    }

                    // 3. Global Grace Period / Anti-Bullying Cooldown:
                    // Jika desa pemain manusia baru saja diserang bot mana pun dalam kurun masa jeda ($globalCooldownSec),
                    // beri waktu istirahat agar tidak dirundung non-stop!
                    if (!$isBot && isset($recentBotAttacksMap[$tw])) {
                        continue;
                    }

                    // 4. Cooldown antar serangan dari bot ini ke desa yang sama (default 30 menit / 1800 detik)
                    $cooldownSec = (int)self::getConfig('BOT_AI_TARGET_COOLDOWN', 1800);
                    $recentAttack = $database->query_return("
                        SELECT moveid
                        FROM " . TB_PREFIX . "movement
                        WHERE `from` = $wid AND `to` = $tw AND sort_type = 3 AND starttime >= " . (time() - $cooldownSec) . "
                        LIMIT 1
                    ");
                    if (!empty($recentAttack)) {
                        continue;
                    }

                    // Smart Target Matching: Jangan serang desa metropolis raksasa (>600 pop) dengan pasukan < 50 unit
                    $tgtPop = (int)($tgt['pop'] ?? 0);
                    if ($tgtPop >= 600 && $deployableCombat < 50) {
                        continue;
                    }

                    $tgt['dist'] = $dist;
                    $candidates[] = $tgt;
                    if ($isBot) {
                        $botCandidates[] = $tgt;
                    } else {
                        $playerCandidates[] = $tgt;
                    }
                }
            }

            if (empty($candidates) && empty($pendingBotRevengeTarget)) {
                return null;
            }

            // Target Pemain Asli (Real Human Player): Default 90% prioritas menyerang pemain manusia jika ada dalam jangkauan
            $targetPlayerPercent = (int)self::getConfig('BOT_AI_TARGET_PLAYER_PERCENT', 90);
            $chosenPool = [];

            if ($targetPlayerPercent >= 100) {
                // Mode 100% Eksklusif Pemain Manusia: Dilarang keras menyerang sesama bot
                if (!empty($playerCandidates)) {
                    $chosenPool = $playerCandidates;
                } else {
                    return null;
                }
            } elseif (!empty($playerCandidates) && !empty($botCandidates)) {
                if (rand(1, 100) <= $targetPlayerPercent) {
                    $chosenPool = $playerCandidates;
                } else {
                    $chosenPool = $botCandidates;
                }
            } elseif (!empty($playerCandidates)) {
                $chosenPool = $playerCandidates;
            } elseif (!empty($pendingBotRevengeTarget)) {
                // Jika tidak ada kandidat pemain manusia yang valid/terjangkau, baru balas dendam ke bot penyerang
                $target = $pendingBotRevengeTarget;
                $isRevenge = true;
            } else {
                $chosenPool = $botCandidates;
            }

            if ($target === null && !empty($chosenPool)) {
                $isPlayerPool = (!empty($chosenPool[0]) && empty($chosenPool[0]['is_bot']));

                if ($isPlayerPool) {
                    // ROTASI ADIL (ROUND-ROBIN FAIR PLAY):
                    // Query waktu serangan bot terakhir untuk sistem rotasi adil
                    $allLastAttacks = $database->query_return("
                        SELECT m.`to` as target_wref, MAX(m.starttime) as last_time
                        FROM " . TB_PREFIX . "movement m
                        JOIN " . TB_PREFIX . "vdata v ON m.`from` = v.wref
                        JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                        WHERE m.sort_type = 3
                          AND (u.is_bot = 1 OR u.email LIKE '%@bot.travianz' OR u.desc1 LIKE '%[#BOT]%' OR u.desc2 LIKE '%[#BOT]%' OR u.username LIKE 'Bot_%')
                        GROUP BY m.`to`
                    ");
                    $lastAttackMap = [];
                    if (!empty($allLastAttacks)) {
                        foreach ($allLastAttacks as $ala) {
                            $lastAttackMap[(int)$ala['target_wref']] = (int)$ala['last_time'];
                        }
                    }

                    // Prioritaskan pemain yang paling lama tidak diserang bot (atau belum pernah diserang).
                    // Hal ini mencegah pemain terdekat menjadi satu-satunya korban yang diserang terus-menerus!
                    usort($chosenPool, function($a, $b) use ($lastAttackMap) {
                        $lastA = $lastAttackMap[$a['wref']] ?? 0;
                        $lastB = $lastAttackMap[$b['wref']] ?? 0;
                        if ($lastA === 0 && $lastB > 0) return -1;
                        if ($lastB === 0 && $lastA > 0) return 1;
                        if ($lastA !== $lastB) {
                            return $lastA <=> $lastB; // Yang lebih lama (timestamp lebih kecil) didahulukan
                        }
                        return $a['dist'] <=> $b['dist']; // Jarak sebagai penentu jika waktu serangan sama
                    });

                    // Ambil dari kandidat dengan antrean giliran tertinggi (maksimal 3 teratas yang paling siap diserang)
                    $topCandidates = array_slice($chosenPool, 0, min(3, count($chosenPool)));
                    $target = $topCandidates[array_rand($topCandidates)];
                } else {
                    // Pool bot: urutkan berdasarkan jarak terdekat
                    usort($chosenPool, function($a, $b) {
                        return $a['dist'] <=> $b['dist'];
                    });

                    $topCandidates = array_slice($chosenPool, 0, min(3, count($chosenPool)));
                    $target = $topCandidates[array_rand($topCandidates)];
                }
            }
        }

        // =========================================================================
        // ATTACK TYPE & TROOP DISPATCH CALCULATION
        // =========================================================================
        $targetPop = (int)($target['pop'] ?? 0);
        $isHumanTarget = empty($target['is_bot']);

        // Calculate tentative target party size based on deployable surplus:
        $maxPartyCap = $massArmyFirst ? max(2500, (int)round($massArmyMinTroops * 1.5)) : 800;
        if ($isRevenge) {
            // Retaliation strike: Send ~60-70% of deployable surplus
            $targetPartySize = min($maxPartyCap, max($minAttackForce, (int)floor($deployableCombat * ($massArmyFirst ? 0.70 : 0.60))));
        } elseif ($isHumanTarget && $targetPop >= 200) {
            // Serangan ke Pemain Manusia Berkembang: Kerahkan 70-75% kekuatan tempur siap tempur
            $targetPartySize = min($maxPartyCap, max($minAttackForce, (int)floor($deployableCombat * ($massArmyFirst ? 0.75 : 0.70))));
        } elseif ($dynamicScaling) {
            // Dynamic scaling attack: ~45-60% of deployable surplus
            $dynCap = $massArmyFirst ? $maxPartyCap : 350;
            $targetPartySize = min($dynCap, max($minAttackForce, (int)floor($deployableCombat * ($massArmyFirst ? 0.60 : 0.45))));
        } else {
            // Standard cap
            $stdCap = $massArmyFirst ? $maxPartyCap : 150;
            $targetPartySize = min($stdCap, max($minAttackForce, (int)floor($deployableCombat * ($massArmyFirst ? 0.50 : 0.40))));
        }
        $targetPartySize = min($targetPartySize, $deployableCombat);

        // Rule: Rams and Catapults are ONLY used in Normal Attacks (Type 3). In Raids (Type 4), siege weapons
        // are NEVER brought because they do zero structural damage in raids and severely slow down the march speed.
        // A bot only mounts a Normal Attack assault if it has siege weapons AND an overwhelming strike force (>= 80 troops).
        $hasSiege = ($totalSiegeAvailable > 0);
        $canSiegeAssault = ($hasSiege && $targetPartySize >= 80);

        if ($canSiegeAssault) {
            $attackType = 3; // Full assault with siege weapons (Normal Attack)
            $availableCombat = $availableNonSiege + $availableSiege;
            $totalCombatAvailable = $totalNonSiegeAvailable + $totalSiegeAvailable;
        } else {
            $attackType = 4; // Raid (Type 4) - strictly NO rams or catapults!
            $availableCombat = $availableNonSiege;
            $totalCombatAvailable = $totalNonSiegeAvailable;

            // Recalculate deployable non-siege troops
            $deployableNonSiege = max(0, $totalNonSiegeAvailable - $homeReserve);
            if ($deployableNonSiege < $minAttackForce) {
                return null; // Pasukan non-siege tidak cukup untuk melakukan raid tanpa melanggar kuota garnisun
            }
            $deployableCombat = $deployableNonSiege;
            $targetPartySize = min($targetPartySize, $deployableCombat);
        }
        $attackTypeName = ($attackType === 3) ? 'Normal Attack' : 'Raid';

        // Allocate quotas across available combat units strictly within deployableCombat
        $dispatched = [];
        $dispatchedSpeeds = [];
        $totalDispatched = 0;

        foreach ($availableCombat as $uNum => $avail) {
            $portion = (int)round(($avail / $totalCombatAvailable) * $targetPartySize);
            $remainingCap = $deployableCombat - $totalDispatched;
            $send = min($avail, max(0, $portion), $remainingCap);
            if ($send > 0) {
                $dispatched[$uNum] = $send;
                $dispatchedSpeeds[] = self::getUnitSpeed($uNum);
                $totalDispatched += $send;
            }
        }

        // Guarantee minimum troops while strictly respecting deployableCombat
        if ($totalDispatched < $minAttackForce && $totalDispatched < $deployableCombat) {
            $primaryUnit = key($availableCombat);
            if ($primaryUnit !== null) {
                $maxCanAdd = min(
                    $availableCombat[$primaryUnit] - ($dispatched[$primaryUnit] ?? 0),
                    $deployableCombat - $totalDispatched,
                    $minAttackForce - $totalDispatched
                );
                if ($maxCanAdd > 0) {
                    $dispatched[$primaryUnit] = ($dispatched[$primaryUnit] ?? 0) + $maxCanAdd;
                    $totalDispatched += $maxCanAdd;
                    if (!in_array(self::getUnitSpeed($primaryUnit), $dispatchedSpeeds, true)) {
                        $dispatchedSpeeds[] = self::getUnitSpeed($primaryUnit);
                    }
                }
            }
        }

        // Safety guarantee: If raid, purge any siege units that could have slipped in
        if ($attackType === 4 && !empty($dispatched)) {
            foreach ($siegeUnits as $su) {
                if (isset($dispatched[$su])) {
                    $totalDispatched -= $dispatched[$su];
                    unset($dispatched[$su]);
                }
            }
        }

        if ($totalDispatched <= 0 || self::isProtectedSpecialTarget((int)$target['wref'])) {
            return null;
        }

        // Last-mile Anti-Dogpiling Check:
        // Verifikasi instan sebelum pasukan dipotong, mencegah race-condition jika ada bot lain
        // yang baru saja meluncurkan serangan ke desa pemain manusia ini di siklus/detik yang sama
        $targetIsBot = !empty($target['is_bot']);
        if (!$targetIsBot) {
            $maxGangAttacks = (int)self::getConfig('BOT_AI_GANG_ATTACK_MAX', 1);
            if (self::getActiveIncomingBotAttacks((int)$target['wref']) >= $maxGangAttacks) {
                return null;
            }
        }

        // 1. Deduct troops from bot village
        $unitNums = array_keys($dispatched);
        $amounts = array_values($dispatched);
        $modes = array_fill(0, count($amounts), 0);
        $database->modifyUnit($wid, $unitNums, $amounts, $modes);

        // 2. Travel time based on slowest marching unit & weather
        $marchSpeed = !empty($dispatchedSpeeds) ? min($dispatchedSpeeds) : 6;
        $weatherMult = self::getWeatherSpeedMultiplier($tribe);
        $effectiveSpeed = max(1.0, $marchSpeed * $weatherMult);
        $duration = max(30, (int)round(($target['dist'] / $effectiveSpeed) * 3600 / INCREASE_SPEED));

        // 3. Map dispatched units to tribe slots t1..t10 for addAttack()
        $t = array_fill(1, 10, 0);
        $baseUnit = ($tribe - 1) * 10;
        foreach ($dispatched as $uNum => $cnt) {
            $slot = $uNum - $baseUnit;
            if ($slot >= 1 && $slot <= 10) {
                $t[$slot] = $cnt;
            }
        }

        // Hero participation: if bot hero is alive and stationed at home
        $sendHero = 0;
        if (!empty($homeUnits['hero']) && (int)$homeUnits['hero'] > 0) {
            $hCheck = $database->query_return("SELECT heroid, health, dead FROM " . TB_PREFIX . "hero WHERE uid = $uid AND dead = 0 LIMIT 1");
            if (!empty($hCheck[0]) && (int)$hCheck[0]['dead'] === 0 && (float)$hCheck[0]['health'] >= 25) {
                $sendHero = 1;
                $database->query("UPDATE " . TB_PREFIX . "units SET hero = hero - 1 WHERE vref = $wid AND hero > 0");
            }
        }

        $attackId = $database->addAttack(
            $wid,
            $t[1], $t[2], $t[3], $t[4], $t[5], $t[6], $t[7], $t[8], $t[9], $t[10], $sendHero,
            $attackType,
            0, 0, 0
        );

        if (!$attackId) {
            return null;
        }

        // 4. Create movement entry
        $database->addMovement(
            3, // Attack/Raid
            $wid,
            $target['wref'],
            $attackId,
            time(),
            time() + $duration
        );

        $summaryParts = [];
        foreach ($dispatched as $uNum => $cnt) {
            $summaryParts[] = "u{$uNum}: {$cnt}";
        }
        if ($sendHero) {
            $summaryParts[] = "Hero: 1";
        }
        $summaryStr = implode(', ', $summaryParts);

        $revengePrefix = $isRevenge ? "[BALAS DENDAM ALIANSI / REVENGE] " : "";
        $targetTypeLabel = !empty($target['is_bot']) ? "[Desa Bot]" : "[Pemain Asli]";
        return "{$revengePrefix}{$attackTypeName} {$targetTypeLabel} dispatched! " . ($totalDispatched + $sendHero) . " troops [{$summaryStr}] marched towards {$target['vname']} ({$target['username']}) - distance: " . round($target['dist'], 1) . " tiles, arrival in {$duration}s";
    }

    /**
     * Check whether a target village/player is currently protected from attacks/raids/conquests.
     * Mirrors Units::validateTargetPlayer() rules: Beginner Protection, PROTECTED_PLAYERS,
     * Vacation Mode, and Banned/Admin/Multihunter accounts.
     *
     * @param int $targetWid Target village wref
     * @param int $targetOwner Target owner user ID (optional, resolved if 0)
     * @param string $targetUsername Target owner username (optional, resolved if empty)
     * @param int $attackType 2 = Reinforcement (allowed), 3 = Normal Attack, 4 = Raid
     * @return string|null Protection reason in Indonesian if protected, or null if attackable.
     */
    public static function getTargetProtectionReason(int $targetWid, int $targetOwner = 0, string $targetUsername = '', int $attackType = 3): ?string {
        global $database;

        // Reinforcements (type 2) are always allowed
        if ($attackType === 2) {
            return null;
        }

        // 0. Special system/event targets (Assassin Sanctuary, Benteng Kuno, Bandit Camps)
        if ($targetWid > 0) {
            $specialType = self::getSpecialTargetType($targetWid);
            if ($specialType === 'assassin') {
                return 'adalah Kuil Bayangan (Assassin Sanctuary) yang dilindungi dari serangan bot';
            }
            if ($specialType === 'bastion') {
                if (!self::isBastionEventActive()) {
                    return 'adalah Benteng Kuno (0|0) yang dilindungi dari serangan bot';
                }
                return null;
            }
            if ($specialType === 'bandit') {
                return 'adalah Sarang Bandit / World Boss yang dilindungi dari serangan bot';
            }
        }

        if ($targetOwner <= 0 && $targetWid > 0) {
            $vRow = $database->query_return("SELECT owner FROM " . TB_PREFIX . "vdata WHERE wref = $targetWid LIMIT 1");
            $targetOwner = !empty($vRow[0]['owner']) ? (int)$vRow[0]['owner'] : 0;
        }

        if ($targetUsername === '' && $targetOwner > 0) {
            $targetUsername = (string)$database->getUserField($targetOwner, 'username', 0, false);
        }

        // 1. Beginner Protection (u.protect > time())
        $hasBeginnerProt = false;
        if ($targetWid > 0 && method_exists($database, 'hasBeginnerProtection')) {
            $hasBeginnerProt = (bool)$database->hasBeginnerProtection($targetWid);
        } elseif ($targetOwner > 0) {
            $hasBeginnerProt = ((int)$database->getUserField($targetOwner, 'protect', 0, false) > time());
        }
        if ($hasBeginnerProt) {
            return 'sedang dalam masa perlindungan pemula (Beginner Protection)';
        }

        // 2. PROTECTED_PLAYERS list from Server Settings (case-insensitive)
        if ($targetUsername !== '' && defined('PROTECTED_PLAYERS') && trim(PROTECTED_PLAYERS) !== '') {
            foreach (explode(',', PROTECTED_PLAYERS) as $protectedName) {
                $protectedName = trim($protectedName);
                if ($protectedName !== '' && strcasecmp($protectedName, $targetUsername) === 0) {
                    return 'termasuk dalam daftar pemain yang dilindungi (PROTECTED_PLAYERS)';
                }
            }
        }

        // 3. Vacation Mode (vac_mode == 1)
        $inVacation = false;
        if ($targetWid > 0 && method_exists($database, 'getvacmodexy')) {
            $inVacation = (bool)$database->getvacmodexy($targetWid);
        } elseif ($targetOwner > 0) {
            $inVacation = ((int)$database->getUserField($targetOwner, 'vac_mode', 0, false) === 1);
        }
        if ($inVacation) {
            return 'sedang dalam mode liburan (Vacation Mode)';
        }

        // 4. Banned / Multihunter / Protected Admin
        if ($targetOwner > 0) {
            $userAccess = (int)$database->getUserField($targetOwner, 'access', 0, false);
            $multihunterAccess = defined('MULTIHUNTER') ? (int)MULTIHUNTER : 8;
            $adminAccess = defined('ADMIN') ? (int)ADMIN : 9;
            $allowAdminRaids = defined('ADMIN_ALLOW_INCOMING_RAIDS') ? (bool)ADMIN_ALLOW_INCOMING_RAIDS : false;

            if (
                $userAccess === 0 ||
                ($userAccess === $multihunterAccess && $targetOwner === 5) ||
                (!$allowAdminRaids && $userAccess === $adminAccess)
            ) {
                return 'adalah akun Admin / Multihunter / Terblokir yang dilindungi dari serangan';
            }
        }

        return null;
    }

    /**
     * Dispatch an admin-commanded AI attack/raid against a specific player, village, or entire alliance.
     *
     * @param int|string $botUid 0 for closest bot, 'all' for all available bots, 'alliance:<id>' for all bots in alliance, or specific bot UID.
     * @param string|int $targetInput Target username, "x|y" coordinate, village wref, or 'alliance:<id>' / alliance tag/name.
     * @param int $attackType 4 = Raid, 3 = Normal Attack, 2 = Reinforcement (Bantuan Bertahan).
     * @param int $troopCount Minimum / custom troop count to dispatch (0 = auto 35-50 garrison).
     * @param string $composition 'balanced', 'cavalry', 'infantry', 'siege', or 'defense'.
     * @return array Result array with status, message, and details.
     */
    public static function orderAttack($botUid, $targetInput, $attackType = 4, $troopCount = 0, $composition = 'balanced') {
        global $database;
        if (!isset($database) || $database === null) {
            require_once __DIR__ . '/Database.php';
        }

        $targetInput = trim((string)$targetInput);
        if (empty($targetInput)) {
            return ['status' => 'error', 'message' => 'Target tidak boleh kosong (masukkan username, koordinat X|Y, atau pilih aliansi sasaran).'];
        }

        $attackType = in_array((int)$attackType, [2, 3, 4], true) ? (int)$attackType : 4;
        $attackTypeName = ($attackType === 2) ? 'Reinforcement' : (($attackType === 3) ? 'Normal Attack' : 'Raid');
        $validCompositions = ['balanced', 'cavalry', 'infantry', 'siege', 'defense'];
        $composition = in_array($composition, $validCompositions, true) ? $composition : 'balanced';

        // 1. Resolve Target (Single Village vs Alliance)
        $isAllianceTarget = false;
        $targetAlliance = null;
        $targetVillages = [];
        $skippedProtectedCount = 0;

        // Check if targetInput is 'alliance:<id>' or matches an existing alliance tag/name
        $targetAliId = 0;
        if (strpos($targetInput, 'alliance:') === 0) {
            $targetAliId = (int)substr($targetInput, 9);
        } else {
            $escTarget = $database->escape($targetInput);
            $aliCheck = $database->query_return("SELECT id, name, tag FROM " . TB_PREFIX . "alidata WHERE tag = '$escTarget' OR name = '$escTarget' LIMIT 1");
            if (!empty($aliCheck[0]['id'])) {
                $targetAliId = (int)$aliCheck[0]['id'];
            }
        }

        if ($targetAliId > 0) {
            $aliData = $database->query_return("SELECT id, name, tag FROM " . TB_PREFIX . "alidata WHERE id = $targetAliId LIMIT 1");
            if (!empty($aliData[0])) {
                $targetAlliance = $aliData[0];
                $isAllianceTarget = true;
                $tVils = $database->query_return("
                    SELECT v.wref, v.owner, v.name as vname, v.pop, w.x, w.y, u.username, u.access, u.protect, a.tag as ali_tag, a.name as ali_name
                    FROM " . TB_PREFIX . "vdata v
                    JOIN " . TB_PREFIX . "wdata w ON v.wref = w.id
                    JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                    LEFT JOIN " . TB_PREFIX . "alidata a ON u.alliance = a.id
                    WHERE u.alliance = $targetAliId
                    ORDER BY v.pop DESC
                ");
                if (!empty($tVils)) {
                    $targetVillages = array_values(array_filter($tVils, function($tv) use ($attackType) {
                        if ($attackType === 2) {
                            return !BotAI::isBanditTarget((int)$tv['wref']);
                        }
                        if (BotAI::getSpecialTargetType((int)$tv['wref']) === 'bastion' && BotAI::isBastionEventActive()) {
                            return true;
                        }
                        return !BotAI::isProtectedSpecialTarget((int)$tv['wref']);
                    }));
                    if (empty($targetVillages)) {
                        return ['status' => 'error', 'message' => "Aliansi target tidak memiliki desa yang valid (konten khusus/bandit diabaikan)."];
                    }
                    if ($attackType !== 2) {
                        $beforeProtectCount = count($targetVillages);
                        $targetVillages = array_values(array_filter($targetVillages, function($tv) use ($attackType) {
                            return self::getTargetProtectionReason(
                                (int)$tv['wref'],
                                (int)$tv['owner'],
                                (string)($tv['username'] ?? ''),
                                $attackType
                            ) === null;
                        }));
                        $skippedProtectedCount = $beforeProtectCount - count($targetVillages);
                        if (empty($targetVillages)) {
                            return ['status' => 'error', 'message' => "Semua desa di aliansi target [{$targetAlliance['tag']}] {$targetAlliance['name']} sedang dalam status perlindungan (pemula / PROTECTED_PLAYERS / liburan / admin) dan tidak dapat diserang."];
                        }
                    }
                } else {
                    return ['status' => 'error', 'message' => "Aliansi target [{$targetAlliance['tag']}] {$targetAlliance['name']} tidak memiliki desa yang aktif."];
                }
            }
        }

        // If not alliance target, resolve single village
        if (!$isAllianceTarget) {
            $singleTarget = null;
            if (preg_match('/^(-?\d+)\s*\|\s*(-?\d+)$/', $targetInput, $matches)) {
                $tx = (int)$matches[1];
                $ty = (int)$matches[2];
                $wRow = $database->query_return("SELECT id FROM " . TB_PREFIX . "wdata WHERE x = $tx AND y = $ty LIMIT 1");
                $tWref = !empty($wRow[0]['id']) ? (int)$wRow[0]['id'] : 0;
                if ($tWref > 0) {
                    $singleTarget = $database->getMInfo($tWref);
                }
            } elseif (is_numeric($targetInput)) {
                $singleTarget = $database->getMInfo((int)$targetInput);
            } else {
                // Treat as username
                $tUser = $database->getUserField($database->escape($targetInput), 'id', 1);
                if ($tUser) {
                    $tVillages = $database->getProfileVillages($tUser);
                    if (!empty($tVillages)) {
                        $singleTarget = $database->getMInfo((int)$tVillages[0]['wref']);
                    }
                }
            }

            if (empty($singleTarget) || empty($singleTarget['wref']) || empty($singleTarget['owner'])) {
                return ['status' => 'error', 'message' => "Target '{$targetInput}' tidak ditemukan atau bukan desa yang dihuni."];
            }

            if (self::isBanditTarget((int)$singleTarget['wref'])) {
                return ['status' => 'error', 'message' => "Target adalah Sarang Bandit / World Boss! Konten PvE Bandit hanya untuk pemain asli."];
            }
            if ($attackType !== 2 && self::isProtectedSpecialTarget((int)$singleTarget['wref'])) {
                $specialType = self::getSpecialTargetType((int)$singleTarget['wref']);
                if ($specialType === 'assassin') {
                    return ['status' => 'error', 'message' => "Target adalah Kuil Bayangan (Assassin Sanctuary) yang dilindungi dari serangan bot."];
                }
                if ($specialType === 'bastion' && !self::isBastionEventActive()) {
                    return ['status' => 'error', 'message' => "Target adalah Benteng Kuno (0|0) yang dilindungi dari serangan bot."];
                }
            }

            $targetOwner = (int)$singleTarget['owner'];
            $targetUser = $database->getUserField($targetOwner, 'username', 0, false);
            if ($attackType !== 2) {
                $protReason = self::getTargetProtectionReason((int)$singleTarget['wref'], $targetOwner, (string)$targetUser, $attackType);
                if ($protReason !== null) {
                    return ['status' => 'error', 'message' => "Target '{$targetUser}' {$protReason} dan tidak dapat diserang."];
                }
            }
            $targetVillages = [[
                'wref'     => (int)$singleTarget['wref'],
                'owner'    => $targetOwner,
                'vname'    => $singleTarget['name'] ?? 'Desa',
                'username' => $targetUser,
                'x'        => (int)$singleTarget['x'],
                'y'        => (int)$singleTarget['y'],
                'ali_tag'  => '',
                'ali_name' => '',
            ]];
        }

        // 2. Fetch Eligible Attacker Bots
        $sql = "SELECT u.id as uid, u.username, u.tribe, u.alliance, v.wref, v.name as vname, w.x, w.y,
                       a.tag as ali_tag, a.name as ali_name
                FROM " . TB_PREFIX . "users u
                JOIN " . TB_PREFIX . "vdata v ON u.id = v.owner
                JOIN " . TB_PREFIX . "wdata w ON v.wref = w.id
                LEFT JOIN " . TB_PREFIX . "alidata a ON u.alliance = a.id
                WHERE u.access = 2
                  AND (u.is_bot = 1 OR u.email LIKE '%@bot.travianz%' OR u.desc1 LIKE '%[#BOT]%' OR u.desc2 LIKE '%[#BOT]%' OR u.username LIKE 'Bot_%')";

        $attackerAllianceInfo = null;
        if (strpos((string)$botUid, 'alliance:') === 0) {
            $aliId = (int)substr($botUid, 9);
            $sql .= " AND u.alliance = $aliId";
            $aRow = $database->query_return("SELECT id, name, tag FROM " . TB_PREFIX . "alidata WHERE id = $aliId LIMIT 1");
            if (!empty($aRow[0])) {
                $attackerAllianceInfo = $aRow[0];
            }
        } elseif ($botUid !== 'all' && is_numeric($botUid) && (int)$botUid > 0) {
            $sql .= " AND u.id = " . (int)$botUid;
        }

        // Exclude bots that own any target village
        $targetWrefs = array_column($targetVillages, 'wref');
        $targetOwners = array_unique(array_column($targetVillages, 'owner'));

        $bots = $database->query_return($sql);
        if (empty($bots)) {
            $msg = ($attackerAllianceInfo !== null)
                ? "Tidak ada akun bot aktif yang tergabung dalam aliansi [{$attackerAllianceInfo['tag']}] {$attackerAllianceInfo['name']}."
                : "Tidak ada bot aktif yang tersedia untuk melakukan serangan.";
            return ['status' => 'error', 'message' => $msg];
        }

        // Filter out bots targeting their own villages
        $bots = array_values(array_filter($bots, function($b) use ($targetWrefs, $targetOwners) {
            return !in_array((int)$b['wref'], $targetWrefs, true) && !in_array((int)$b['uid'], $targetOwners, true);
        }));

        if (empty($bots)) {
            return ['status' => 'error', 'message' => 'Bot tidak dapat menyerang desanya sendiri atau target tidak valid.'];
        }

        // Prepare fair distribution tracking across all members and villages of the target alliance
        $playerAttackCounts = [];
        $villageAttackCounts = [];
        $targetVillagesByPlayer = [];
        if ($isAllianceTarget) {
            foreach ($targetVillages as $tv) {
                $pUid = (int)$tv['owner'];
                $vWref = (int)$tv['wref'];
                if (!isset($playerAttackCounts[$pUid])) {
                    $playerAttackCounts[$pUid] = 0;
                    $targetVillagesByPlayer[$pUid] = [];
                }
                $targetVillagesByPlayer[$pUid][] = $tv;
                $villageAttackCounts[$vWref] = 0;
            }
        }

        // Select bots to dispatch
        $selectedBots = [];
        if ($botUid === 'all' || strpos((string)$botUid, 'alliance:') === 0 || $isAllianceTarget) {
            $selectedBots = $bots;
        } elseif (is_numeric($botUid) && (int)$botUid > 0) {
            $selectedBots = $bots;
        } else {
            // Closest single bot to target village
            $firstTv = $targetVillages[0];
            foreach ($bots as &$b) {
                $b['dist'] = self::getDistance($b['x'], $b['y'], $firstTv['x'], $firstTv['y']);
            }
            unset($b);
            usort($bots, function($a, $b) { return $a['dist'] <=> $b['dist']; });
            $selectedBots = [ $bots[0] ];
        }

        $incSpeed = defined('INCREASE_SPEED') ? max(1, (int)INCREASE_SPEED) : 1;
        $dispatchedReports = [];
        $actualDispatchedCount = 0;

        foreach ($selectedBots as $botIndex => $bot) {
            $bWid = (int)$bot['wref'];
            $bUid = (int)$bot['uid'];
            $bTribe = (int)$bot['tribe'];
            $tribeUnits = self::getTribeUnits($bTribe);

            // Determine target village for this bot
            if ($isAllianceTarget && !empty($playerAttackCounts)) {
                // Fair round-robin / load-balanced distribution across all members (orang-orang) of the alliance
                // 1. Find the minimum attack count among all players in the target alliance
                $minPlayerAttacks = min($playerAttackCounts);

                // 2. Filter players who currently have received the least attacks
                $eligiblePlayerUids = array_keys(array_filter($playerAttackCounts, function($cnt) use ($minPlayerAttacks) {
                    return $cnt === $minPlayerAttacks;
                }));

                // 3. Among eligible players, pick the best target village for this bot
                // Prioritize rotating villages of that player, then closest distance
                $assignedTarget = null;
                $bestScore = 999999999;
                $chosenPlayerUid = null;

                foreach ($eligiblePlayerUids as $pUid) {
                    foreach ($targetVillagesByPlayer[$pUid] as $tv) {
                        $vWref = (int)$tv['wref'];
                        $vAttacks = $villageAttackCounts[$vWref] ?? 0;
                        $dist = self::getDistance($bot['x'], $bot['y'], $tv['x'], $tv['y']);

                        // Score: rotate among villages, then closest
                        $score = ($vAttacks * 10000) + $dist;
                        if ($score < $bestScore) {
                            $bestScore = $score;
                            $assignedTarget = $tv;
                            $assignedTarget['dist'] = $dist;
                            $chosenPlayerUid = $pUid;
                        }
                    }
                }

                // Fallback in case of any edge case
                if ($assignedTarget === null) {
                    $assignedTarget = $targetVillages[0];
                    $assignedTarget['dist'] = self::getDistance($bot['x'], $bot['y'], $assignedTarget['x'], $assignedTarget['y']);
                    $chosenPlayerUid = (int)$assignedTarget['owner'];
                }

                // Increment attack counts for both the chosen player and chosen village
                $playerAttackCounts[$chosenPlayerUid]++;
                $villageAttackCounts[(int)$assignedTarget['wref']] = ($villageAttackCounts[(int)$assignedTarget['wref']] ?? 0) + 1;
                $currentTarget = $assignedTarget;
            } else {
                $currentTarget = $targetVillages[0];
                $currentTarget['dist'] = self::getDistance($bot['x'], $bot['y'], $currentTarget['x'], $currentTarget['y']);
            }

            $targetWref = (int)$currentTarget['wref'];
            $targetUser = $currentTarget['username'];
            $targetVname = $currentTarget['vname'];
            $targetX = (int)$currentTarget['x'];
            $targetY = (int)$currentTarget['y'];
            $dist = (float)$currentTarget['dist'];

            // Fetch available units at home
            $unitCols = array_map(function($u) { return 'u' . $u; }, $tribeUnits['all']);
            $colsSql = implode(', ', $unitCols);
            $res = $database->query_return("SELECT {$colsSql}, hero FROM " . TB_PREFIX . "units WHERE vref = $bWid LIMIT 1");
            $homeUnits = !empty($res[0]) ? $res[0] : [];

            $baseUnit = ($bTribe - 1) * 10;
            $settlerU = $baseUnit + 10;
            $chiefU = $baseUnit + 9;
            $ramU = $tribeUnits['ram'] ?? null;
            $catU = $tribeUnits['catapult'] ?? null;
            $siegeUnits = self::getSiegeUnits($bTribe);
            $scoutU = $tribeUnits['scout'] ?? null;

            $allCav = self::getCavalryUnits($bTribe, false);
            $offCav = self::getCavalryUnits($bTribe, true);
            $allInf = self::getInfantryUnits($bTribe, false);
            $offInf = self::getInfantryUnits($bTribe, true);
            $defUnits = self::getDefensiveUnits($bTribe);

            // Determine allowed unit candidates according to operation ($attackType) and $composition
            if ($attackType === 2) {
                // Reinforcement (Bantuan Bertahan)
                if ($composition === 'cavalry') {
                    $eligibleUnitIds = $allCav;
                } elseif ($composition === 'infantry') {
                    $eligibleUnitIds = $defUnits;
                } else {
                    $eligibleUnitIds = $defUnits;
                }
            } else {
                // Attacks / Raids (attackType 3 or 4) - STRICTLY OFFENSIVE FORCE ONLY!
                if ($composition === 'cavalry') {
                    // STRICTLY CAVALRY ONLY (100% horses). ZERO infantry allowed, so march speed is never penalized!
                    $eligibleUnitIds = !empty($offCav) ? $offCav : $allCav;
                } elseif ($composition === 'infantry') {
                    // STRICTLY OFFENSIVE INFANTRY ONLY. Exclude defensive infantry (Phalanx, Praetorian, Spearman, etc.)
                    $eligibleUnitIds = $offInf;
                } elseif ($composition === 'siege') {
                    if ($attackType === 3) {
                        $eligibleUnitIds = array_unique(array_merge($siegeUnits, $offInf, $offCav));
                    } else {
                        // In raid, siege cannot participate
                        $eligibleUnitIds = array_unique(array_merge($offInf, $offCav));
                    }
                } elseif ($composition === 'defense') {
                    $eligibleUnitIds = $defUnits;
                } else { // balanced
                    // Offensive units only (Swordsmen, Theutates, Haeduan, etc.)
                    $eligibleUnitIds = self::getOffensiveUnits($bTribe, $attackType === 3);
                }
            }

            // Exclude non-combat / special units
            if ($attackType === 4) {
                $eligibleUnitIds = array_values(array_diff($eligibleUnitIds, $siegeUnits));
            }
            if ($scoutU) {
                $eligibleUnitIds = array_values(array_diff($eligibleUnitIds, [$scoutU]));
            }
            $eligibleUnitIds = array_values(array_diff($eligibleUnitIds, [$settlerU]));
            if ($attackType !== 3) {
                $eligibleUnitIds = array_values(array_diff($eligibleUnitIds, [$chiefU]));
            }

            // Fetch available units from eligible list only
            $availableUnits = [];
            $totalAvailable = 0;
            foreach ($eligibleUnitIds as $uNum) {
                $cur = (int)($homeUnits['u' . $uNum] ?? 0);
                if ($cur > 0) {
                    $availableUnits[$uNum] = $cur;
                    $totalAvailable += $cur;
                }
            }

            // Check hero availability
            $sendHero = 0;
            $hCheck = $database->query_return("SELECT u.hero, h.dead, h.health, h.unit FROM " . TB_PREFIX . "units u LEFT JOIN " . TB_PREFIX . "hero h ON h.uid = $bUid WHERE u.vref = $bWid LIMIT 1");
            $heroAvailable = (!empty($hCheck[0]) && (int)($hCheck[0]['hero'] ?? 0) > 0 && (int)($hCheck[0]['dead'] ?? 0) === 0 && (float)($hCheck[0]['health'] ?? 0) >= 25);
            $heroUnit = !empty($hCheck[0]) ? (int)($hCheck[0]['unit'] ?? 0) : 0;
            $isHeroMounted = in_array($heroUnit, $allCav, true);

            // If no eligible troops at all:
            if ($totalAvailable <= 0) {
                if ($composition === 'cavalry') {
                    $dispatchedReports[] = "⚠️ <b>{$bot['username']}</b> [{$bot['vname']}] dilewati karena tidak memiliki unit kavaleri di desanya.";
                } elseif ($composition === 'infantry') {
                    $dispatchedReports[] = "⚠️ <b>{$bot['username']}</b> [{$bot['vname']}] dilewati karena tidak memiliki infantri penyerang di desanya.";
                } elseif ($attackType === 3 || $attackType === 4) {
                    $dispatchedReports[] = "⚠️ <b>{$bot['username']}</b> [{$bot['vname']}] dilewati karena tidak memiliki pasukan khusus serang di desanya (hanya memiliki garnisun pertahanan).";
                }
                continue;
            }

            // Target party size capped strictly by total available units at home
            if ($troopCount > 0) {
                $targetSend = min((int)$troopCount, $totalAvailable);
            } else {
                $targetSend = min(50, $totalAvailable);
            }

            if ($targetSend <= 0) {
                continue;
            }

            $dispatched = [];
            if ($targetSend >= $totalAvailable) {
                $dispatched = $availableUnits;
            } else {
                $weights = [];
                foreach ($availableUnits as $uNum => $avail) {
                    $w = 1.0;
                    $isCav = in_array($uNum, $allCav, true);
                    $isSiege = in_array($uNum, $siegeUnits, true);

                    if ($composition === 'cavalry') {
                        $w = in_array($uNum, $offCav, true) ? 2.0 : 1.0;
                    } elseif ($composition === 'siege' && $attackType === 3) {
                        $w = $isSiege ? 3.0 : ($isCav ? 1.5 : 1.0);
                    } elseif ($composition === 'infantry') {
                        $w = in_array($uNum, $offInf, true) ? 2.0 : 1.0;
                    } else { // balanced
                        $w = $isCav ? 1.5 : 1.0;
                    }
                    $weights[$uNum] = $w * $avail;
                }

                $sumWeights = array_sum($weights);
                $remaining = $targetSend;

                if ($sumWeights > 0) {
                    foreach ($availableUnits as $uNum => $avail) {
                        $portion = (int)floor(($weights[$uNum] / $sumWeights) * $targetSend);
                        $send = min($avail, $portion);
                        if ($send > 0) {
                            $dispatched[$uNum] = $send;
                            $remaining -= $send;
                        }
                    }
                }

                // If any remainder left due to floor rounding, fill from available units with remaining headroom
                if ($remaining > 0) {
                    $headroom = [];
                    foreach ($availableUnits as $uNum => $avail) {
                        $hr = $avail - ($dispatched[$uNum] ?? 0);
                        if ($hr > 0) {
                            $headroom[$uNum] = $hr;
                        }
                    }
                    arsort($headroom);
                    foreach ($headroom as $uNum => $hr) {
                        $take = min($hr, $remaining);
                        $dispatched[$uNum] = ($dispatched[$uNum] ?? 0) + $take;
                        $remaining -= $take;
                        if ($remaining <= 0) {
                            break;
                        }
                    }
                }
            }

            $dispatched = array_filter($dispatched, function($cnt) { return $cnt > 0; });

            // Ensure no siege in raid
            if ($attackType !== 3 && !empty($dispatched)) {
                foreach ($siegeUnits as $su) {
                    unset($dispatched[$su]);
                }
            }

            if (empty($dispatched)) {
                continue;
            }

            // Deduct dispatched units from bot village (mode 0 = subtract)
            $database->modifyUnit($bWid, array_keys($dispatched), array_values($dispatched), array_fill(0, count($dispatched), 0));

            // Hero participation
            // On pure cavalry operations, only send hero if hero is mounted so hero doesn't slow down cavalry!
            if ($heroAvailable) {
                if ($composition === 'cavalry') {
                    if ($isHeroMounted) {
                        $sendHero = 1;
                    }
                } else {
                    $sendHero = 1;
                }

                if ($sendHero) {
                    $database->query("UPDATE " . TB_PREFIX . "units SET hero = hero - 1 WHERE vref = $bWid AND hero > 0");
                }
            }

            // March speed
            $dispatchedSpeeds = [];
            foreach (array_keys($dispatched) as $un) {
                $dispatchedSpeeds[] = self::getUnitSpeed((int)$un);
            }
            $marchSpeed = !empty($dispatchedSpeeds) ? min($dispatchedSpeeds) : 6;
            $duration = max(30, (int)round(($dist / $marchSpeed) * 3600 / $incSpeed));

            // Map dispatched units to tribe slots t1..t10
            $t = array_fill(1, 10, 0);
            $baseUnit = ($bTribe - 1) * 10;
            $sumDispatched = 0;
            foreach ($dispatched as $uNum => $cnt) {
                $slot = $uNum - $baseUnit;
                if ($slot >= 1 && $slot <= 10) {
                    $t[$slot] = $cnt;
                    $sumDispatched += $cnt;
                }
            }

            $attackId = $database->addAttack(
                $bWid,
                $t[1], $t[2], $t[3], $t[4], $t[5], $t[6], $t[7], $t[8], $t[9], $t[10], $sendHero,
                $attackType,
                0, 0, 0
            );

            if (!$attackId) {
                // Rollback on failure
                if (!empty($dispatched)) {
                    $database->modifyUnit($bWid, array_keys($dispatched), array_values($dispatched), array_fill(0, count($dispatched), 1));
                }
                if ($sendHero) {
                    $database->query("UPDATE " . TB_PREFIX . "units SET hero = 1 WHERE vref = $bWid");
                }
                continue;
            }

            $database->addMovement(
                3, // Attack/Raid
                $bWid,
                $targetWref,
                $attackId,
                time(),
                time() + $duration
            );

            $actualDispatchedCount++;

            $troopBreakdown = [];
            foreach ($dispatched as $uNum => $c) {
                $troopBreakdown[] = self::getUnitName($uNum) . ": " . number_format($c);
            }
            if ($sendHero) {
                $troopBreakdown[] = "Hero: 1";
            }

            $attackerAliPrefix = !empty($bot['ali_tag']) ? "[{$bot['ali_tag']}] " : "";
            $targetAliPrefix = !empty($currentTarget['ali_tag']) ? "[{$currentTarget['ali_tag']}] " : "";

            $attackVerb = ($attackType === 2) ? 'Bantuan Bertahan' : $attackTypeName;
            $dispatchedReports[] = "<b>{$attackerAliPrefix}{$bot['username']}</b> [{$bot['vname']}] mengerahkan " . ($sumDispatched + $sendHero) . " pasukan (" . implode(', ', $troopBreakdown) . ") via {$attackVerb} ke <b>{$targetAliPrefix}{$targetUser}</b> [{$targetVname} ({$targetX}|{$targetY})], tiba dalam " . round($duration / 60, 1) . " menit (Jarak: " . round($dist, 1) . " petak).";
        }

        if ($actualDispatchedCount === 0) {
            return [
                'status'  => 'error',
                'reports' => $dispatchedReports,
                'message' => 'Tidak ada pasukan yang dapat dikerahkan. Bot yang dipilih tidak memiliki pasukan yang sesuai dengan komposisi yang diminta di desanya.'
            ];
        }

        $summaryMsg = "";
        if ($attackType === 2) {
            $summaryMsg = "🛡️ <b>BANTUAN BERTAHAN BERHASIL DIKERAHKAN!</b> Sebanyak " . $actualDispatchedCount . " bot meluncurkan bala bantuan pasukan ke {$targetUser}!";
        } elseif ($isAllianceTarget && $attackerAllianceInfo !== null) {
            $summaryMsg = "⚔️ <b>PERANG ALIANSI PECAH!</b> Aliansi [{$attackerAllianceInfo['tag']}] {$attackerAllianceInfo['name']} mengerahkan " . $actualDispatchedCount . " bot untuk menyerang seluruh anggota Aliansi [{$targetAlliance['tag']}] {$targetAlliance['name']} secara merata!";
        } elseif ($isAllianceTarget) {
            $summaryMsg = "🎯 <b>SERANGAN MASSAL KE ALIANSI!</b> Sebanyak " . $actualDispatchedCount . " bot dikerahkan untuk menggempur seluruh anggota Aliansi [{$targetAlliance['tag']}] {$targetAlliance['name']} secara merata!";
        } else {
            $summaryMsg = "🎯 Berhasil memerintahkan " . $actualDispatchedCount . " bot untuk melancarkan serangan ke {$targetUser}!";
        }
        if (count($dispatchedReports) > $actualDispatchedCount) {
            $skippedCount = count($dispatchedReports) - $actualDispatchedCount;
            $summaryMsg .= " ($skippedCount bot dilewati karena tidak memiliki unit yang sesuai).";
        }
        if ($skippedProtectedCount > 0) {
            $summaryMsg .= " ($skippedProtectedCount desa dalam masa perlindungan pemula dilewati).";
        }

        return [
            'status'   => 'success',
            'count'    => $actualDispatchedCount,
            'reports'  => $dispatchedReports,
            'message'  => $summaryMsg
        ];
    }

    /**
     * Admin Command: Order a specific Bot (by name or UID, or nearest ready bot)
     * to launch a Chief Conquest Expedition against a specific target village.
     *
     * @param string|int $botUidOrName Bot UID, username, or '0'/'auto' for nearest ready bot.
     * @param string|int $targetInput Target coordinate 'X|Y', village name, village wref, or owner username.
     * @param array $options Configuration options:
     *        - escort_count: int (default 500)
     *        - catapult_count: int (default 25)
     *        - send_hero: bool (default true)
     *        - auto_prepare: bool (default true)
     *        - allow_capital_conquest: bool (default false)
     * @return array Status array with 'status', 'message', 'details'
     */
    public static function orderConquest($botUidOrName, $targetInput, array $options = []): array {
        global $database;
        if (!isset($database) || $database === null) {
            require_once __DIR__ . '/Database.php';
        }

        $targetInput = trim((string)$targetInput);
        if (empty($targetInput)) {
            return ['status' => 'error', 'message' => 'Target sasaran tidak boleh kosong. Masukkan nama desa, username pemilik, atau koordinat X|Y.'];
        }

        $escortCount = max(20, (int)($options['escort_count'] ?? 500));
        $catapultCount = max(0, min(500, (int)($options['catapult_count'] ?? 25)));
        $sendHero = !empty($options['send_hero']);
        $autoPrepare = isset($options['auto_prepare']) ? (bool)$options['auto_prepare'] : true;
        $allowCapital = !empty($options['allow_capital_conquest']);

        // 1. Resolve Target Village
        $targetVillage = null;
        if (preg_match('/^(-?\d+)\s*\|\s*(-?\d+)$/', $targetInput, $matches)) {
            $tx = (int)$matches[1];
            $ty = (int)$matches[2];
            $wRow = $database->query_return("
                SELECT v.wref, v.owner, v.name as vname, v.pop, v.capital, v.loyalty,
                       w.x, w.y, u.username, u.tribe as dtribe, u.alliance as dally, u.access,
                       (SELECT COUNT(*) FROM " . TB_PREFIX . "vdata WHERE owner = v.owner) as owner_villages
                FROM " . TB_PREFIX . "wdata w
                JOIN " . TB_PREFIX . "vdata v ON w.id = v.wref
                JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                WHERE w.x = $tx AND w.y = $ty
                LIMIT 1
            ");
            if (!empty($wRow[0])) {
                $targetVillage = $wRow[0];
            }
        } elseif (is_numeric($targetInput)) {
            $tWref = (int)$targetInput;
            $wRow = $database->query_return("
                SELECT v.wref, v.name as vname, v.owner, v.pop, v.capital, v.loyalty,
                       w.x, w.y, u.username, u.tribe as dtribe, u.alliance as dally, u.access,
                       (SELECT COUNT(*) FROM " . TB_PREFIX . "vdata WHERE owner = v.owner) as owner_villages
                FROM " . TB_PREFIX . "vdata v
                JOIN " . TB_PREFIX . "wdata w ON v.wref = w.id
                JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                WHERE v.wref = $tWref
                LIMIT 1
            ");
            if (!empty($wRow[0])) {
                $targetVillage = $wRow[0];
            }
        }

        // Search by village name or username
        if (empty($targetVillage)) {
            $escTarget = $database->escape($targetInput);
            $vByName = $database->query_return("
                SELECT v.wref, v.name as vname, v.owner, v.pop, v.capital, v.loyalty,
                       w.x, w.y, u.username, u.tribe as dtribe, u.alliance as dally, u.access,
                       (SELECT COUNT(*) FROM " . TB_PREFIX . "vdata WHERE owner = v.owner) as owner_villages
                FROM " . TB_PREFIX . "vdata v
                JOIN " . TB_PREFIX . "wdata w ON v.wref = w.id
                JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                WHERE v.name = '$escTarget'
                ORDER BY v.capital ASC, v.pop DESC
                LIMIT 1
            ");
            if (!empty($vByName[0])) {
                $targetVillage = $vByName[0];
            } else {
                $vByUser = $database->query_return("
                    SELECT v.wref, v.name as vname, v.owner, v.pop, v.capital, v.loyalty,
                           w.x, w.y, u.username, u.tribe as dtribe, u.alliance as dally, u.access,
                           (SELECT COUNT(*) FROM " . TB_PREFIX . "vdata WHERE owner = v.owner) as owner_villages
                    FROM " . TB_PREFIX . "users u
                    JOIN " . TB_PREFIX . "vdata v ON u.id = v.owner
                    JOIN " . TB_PREFIX . "wdata w ON v.wref = w.id
                    WHERE u.username = '$escTarget'
                    ORDER BY v.capital ASC, v.wref DESC
                    LIMIT 1
                ");
                if (!empty($vByUser[0])) {
                    $targetVillage = $vByUser[0];
                }
            }
        }

        if (empty($targetVillage) || empty($targetVillage['wref'])) {
            return ['status' => 'error', 'message' => "Desa target '{$targetInput}' tidak ditemukan atau bukan desa yang dihuni."];
        }

        $targetWid = (int)$targetVillage['wref'];
        if (self::isBanditTarget($targetWid)) {
            return ['status' => 'error', 'message' => "Target adalah Sarang Bandit / World Boss! Konten PvE Bandit hanya untuk pemain asli."];
        }
        $specialType = self::getSpecialTargetType($targetWid);
        if ($specialType === 'assassin') {
            return ['status' => 'error', 'message' => "Target adalah Kuil Bayangan (Assassin Sanctuary) yang dilindungi dari serangan bot."];
        }
        if ($specialType === 'bastion') {
            return ['status' => 'error', 'message' => "Target adalah Benteng Kuno (0|0) yang dilindungi dari serangan bot."];
        }
        $protReason = self::getTargetProtectionReason($targetWid, (int)$targetVillage['owner'], (string)$targetVillage['username'], 3);
        if ($protReason !== null) {
            return ['status' => 'error', 'message' => "Target '{$targetVillage['username']}' {$protReason} dan tidak dapat diserang/ditaklukkan."];
        }
        $targetOwner = (int)$targetVillage['owner'];
        $targetX = (int)$targetVillage['x'];
        $targetY = (int)$targetVillage['y'];
        $targetIsCapital = (int)$targetVillage['capital'] === 1;
        $targetOwnerVillages = (int)$targetVillage['owner_villages'];

        // Validate Capital and Single-village protection
        if ($targetIsCapital || $targetOwnerVillages <= 1) {
            if ($allowCapital) {
                if ($targetIsCapital) {
                    $database->query("UPDATE " . TB_PREFIX . "vdata SET capital = 0 WHERE wref = $targetWid");
                    $targetVillage['capital'] = 0;
                }
            } else {
                $reason = $targetIsCapital
                    ? "Desa '{$targetVillage['vname']}' merupakan Ibu Kota (Capital) milik {$targetVillage['username']}."
                    : "Pemain {$targetVillage['username']} hanya memiliki 1 desa.";
                return [
                    'status' => 'error',
                    'message' => "{$reason} Sesuai aturan baku Travian, Ibu Kota atau satu-satunya desa tidak dapat ditaklukkan dengan Chief.<br><br>💡 <b>Tip Admin:</b> Aktifkan centang <i>'👑 Izinkan Menaklukkan Ibu Kota / Desa Tunggal'</i> jika Anda ingin memaksakan penaklukan desa ini."
                ];
            }
        }

        // 2. Resolve Attacking Bot
        $bot = null;
        $botUidOrName = trim((string)$botUidOrName);

        $sqlBase = "
            SELECT u.id as uid, u.username, u.tribe, u.alliance, v.wref, v.name as vname, v.pop, w.x, w.y,
                   a.tag as ali_tag, a.name as ali_name
            FROM " . TB_PREFIX . "users u
            JOIN " . TB_PREFIX . "vdata v ON u.id = v.owner
            JOIN " . TB_PREFIX . "wdata w ON v.wref = w.id
            LEFT JOIN " . TB_PREFIX . "alidata a ON u.alliance = a.id
            WHERE u.access = 2
              AND (u.is_bot = 1 OR u.email LIKE '%@bot.travianz' OR u.desc1 LIKE '%[#BOT]%' OR u.desc2 LIKE '%[#BOT]%' OR u.username LIKE 'Bot_%')
              AND v.wref != $targetWid
              AND u.id != $targetOwner
        ";

        // A. Explicit Village format (e.g. "village:123" or "v:123" or "wref:123")
        if (preg_match('/^(?:village:|v:|wref:)(\d+)$/i', $botUidOrName, $vm)) {
            $specWref = (int)$vm[1];
            $botRes = $database->query_return($sqlBase . " AND v.wref = $specWref LIMIT 1");
            if (!empty($botRes[0])) {
                $bot = $botRes[0];
            }
        }

        // B. Search by Bot Username, User ID, Village ID, or Village Name
        if (empty($bot)) {
            $candidateQuery = "";
            if ($botUidOrName === '0' || $botUidOrName === 'auto' || empty($botUidOrName)) {
                $candidateQuery = $sqlBase;
            } elseif (is_numeric($botUidOrName)) {
                $numVal = (int)$botUidOrName;
                // Could be explicit village wref
                $wCheck = $database->query_return($sqlBase . " AND v.wref = $numVal LIMIT 1");
                if (!empty($wCheck[0])) {
                    $bot = $wCheck[0];
                } else {
                    $candidateQuery = $sqlBase . " AND u.id = $numVal";
                }
            } else {
                $escBot = $database->escape($botUidOrName);
                // First check if matching exact village name
                $vNameCheck = $database->query_return($sqlBase . " AND v.name = '$escBot' LIMIT 1");
                if (!empty($vNameCheck[0])) {
                    $bot = $vNameCheck[0];
                } else {
                    $candidateQuery = $sqlBase . " AND u.username = '$escBot'";
                }
            }

            if (empty($bot) && !empty($candidateQuery)) {
                $candidates = $database->query_return($candidateQuery);
                if (!empty($candidates)) {
                    // Score each village candidate to prioritize the village that ACTUALLY HAS A CHIEF!
                    foreach ($candidates as &$c) {
                        $cWid = (int)$c['wref'];
                        $cTribe = (int)$c['tribe'];
                        $cChiefUnit = self::getChiefUnit($cTribe);
                        $uRow = $database->query_return("SELECT * FROM " . TB_PREFIX . "units WHERE vref = $cWid LIMIT 1");
                        $cChiefs = !empty($uRow[0]['u' . $cChiefUnit]) ? (int)$uRow[0]['u' . $cChiefUnit] : 0;
                        
                        $cTroops = 0;
                        if (!empty($uRow[0])) {
                            $basicUnit = self::getTribeBasicUnit($cTribe);
                            $cTroops = (int)($uRow[0]['u' . $basicUnit] ?? 0);
                        }

                        $rsLvl = self::getBuildingLevel($cWid, 25);
                        $palLvl = self::getBuildingLevel($cWid, 26);
                        $ccLvl = self::getBuildingLevel($cWid, 44);
                        $hasAdminBldg = ($rsLvl >= 10 || $palLvl >= 10 || $ccLvl >= 10);

                        $dist = self::getDistance((int)$c['x'], (int)$c['y'], $targetX, $targetY);
                        $c['dist'] = $dist;

                        // Scoring: Chief present (+1M), Residence 10+ (+50k), Troops (+10x), Pop (+1x), Dist (-2x)
                        $score = 0;
                        if ($cChiefs > 0) {
                            $score += 1000000 * $cChiefs;
                        }
                        if ($hasAdminBldg) {
                            $score += 50000;
                        }
                        $score += ($cTroops * 10);
                        $score += (int)$c['pop'];
                        $score -= (int)round($dist * 2);

                        $c['score'] = $score;
                        $c['has_chief'] = $cChiefs;
                    }
                    unset($c);

                    usort($candidates, function($a, $b) {
                        return $b['score'] <=> $a['score'];
                    });
                    $bot = $candidates[0];
                }
            }
        }

        if (empty($bot)) {
            return ['status' => 'error', 'message' => "Bot penyerang '{$botUidOrName}' tidak ditemukan atau merupakan pemilik dari desa target."];
        }

        $bWid = (int)$bot['wref'];
        $bUid = (int)$bot['uid'];
        $bTribe = (int)$bot['tribe'];
        $chiefUnit = self::getChiefUnit($bTribe);
        $chiefName = self::getUnitName($chiefUnit);
        $tribeUnits = self::getTribeUnits($bTribe);
        $basicUnit = self::getTribeBasicUnit($bTribe);
        $catUnit = $tribeUnits['catapult'] ?? ($basicUnit + 7);

        // 3. Auto-Prepare Bot Readiness
        if ($autoPrepare) {
            // A. Pastikan Padepokan / Istana level >= 10 ada di desa bot
            $rsLevel = self::getBuildingLevel($bWid, 25);
            $palaceLevel = self::getBuildingLevel($bWid, 26);
            $ccLevel = self::getBuildingLevel($bWid, 44);
            if ($rsLevel < 10 && $palaceLevel < 10 && $ccLevel < 10) {
                $fdata = $database->getResourceLevel($bWid);
                $targetSlot = 0;
                for ($s = 19; $s <= 38; $s++) {
                    if ((int)($fdata['f' . $s . 't'] ?? 0) === 25) {
                        $targetSlot = $s;
                        break;
                    }
                    if ($targetSlot === 0 && (int)($fdata['f' . $s . 't'] ?? 0) === 0 && (int)($fdata['f' . $s] ?? 0) === 0) {
                        $targetSlot = $s;
                    }
                }
                if ($targetSlot === 0) $targetSlot = 28;
                $database->query("UPDATE " . TB_PREFIX . "fdata SET f{$targetSlot} = 10, f{$targetSlot}t = 25 WHERE vref = $bWid");
            }

            // B. Pastikan Culture Points (CP) bot mencukupi
            $mode = defined('CP') ? (int)CP : 1;
            global ${'cp' . $mode};
            if (!isset(${'cp' . $mode})) {
                @include_once __DIR__ . '/Data/cp.php';
            }
            $cpTable = ${'cp' . $mode} ?? $GLOBALS['cp1'] ?? [];
            $vCount = count($database->getProfileVillages($bUid));
            $neededCp = (int)($cpTable[$vCount + 1] ?? 2000);
            $database->query("UPDATE " . TB_PREFIX . "users SET cp = GREATEST(cp, " . ($neededCp + 500) . ") WHERE id = $bUid");

            // C. Pastikan Chief diteliti di Akademi & ada minimal 1 Chief di rumah
            $database->query("UPDATE " . TB_PREFIX . "tdata SET t{$chiefUnit} = 1 WHERE vref = $bWid");
            $curChiefs = (int)($database->query_return("SELECT u{$chiefUnit} as c FROM " . TB_PREFIX . "units WHERE vref = $bWid")[0]['c'] ?? 0);
            if ($curChiefs < 1) {
                $database->query("UPDATE " . TB_PREFIX . "units SET u{$chiefUnit} = 1 WHERE vref = $bWid");
            }

            // D. Lengkapi Pasukan Pengawal jika kurang
            $unitsRow = $database->query_return("SELECT * FROM " . TB_PREFIX . "units WHERE vref = $bWid LIMIT 1");
            $uRow = !empty($unitsRow[0]) ? $unitsRow[0] : [];
            $curBasic = (int)($uRow['u' . $basicUnit] ?? 0);
            if ($curBasic < $escortCount) {
                $addTroops = $escortCount - $curBasic + 50;
                $database->query("UPDATE " . TB_PREFIX . "units SET u{$basicUnit} = u{$basicUnit} + $addTroops WHERE vref = $bWid");
            }

            // E. Lengkapi Ketapel jika diminta dan kurang
            if ($catapultCount > 0) {
                $curCat = (int)($uRow['u' . $catUnit] ?? 0);
                if ($curCat < $catapultCount) {
                    $addCat = $catapultCount - $curCat + 5;
                    $database->query("UPDATE " . TB_PREFIX . "units SET u{$catUnit} = u{$catUnit} + $addCat WHERE vref = $bWid");
                }
            }

            // F. Cek Hero jika diminta
            if ($sendHero) {
                $hRow = $database->query_return("SELECT heroid, dead FROM " . TB_PREFIX . "hero WHERE uid = $bUid LIMIT 1");
                if (!empty($hRow[0])) {
                    $database->query("UPDATE " . TB_PREFIX . "hero SET dead = 0, health = 100 WHERE uid = $bUid");
                    $database->query("UPDATE " . TB_PREFIX . "units SET hero = 1 WHERE vref = $bWid");
                }
            }
        }

        // 4. Assemble Troop Dispatch
        $unitsRow = $database->query_return("SELECT * FROM " . TB_PREFIX . "units WHERE vref = $bWid LIMIT 1");
        if (empty($unitsRow[0])) {
            return ['status' => 'error', 'message' => "Data unit desa bot #{$bWid} tidak ditemukan."];
        }
        $uRow = $unitsRow[0];

        $targetUserStr = $targetVillage['username'] ?? 'Enemy';

        $homeChiefs = (int)($uRow['u' . $chiefUnit] ?? 0);
        if ($homeChiefs < 1) {
            // Daftarkan Target Lock penaklukan agar bot fokus mempersiapkan penaklukan secara alami
            self::setConquestOrder($bWid, [
                'bot_wid' => $bWid,
                'bot_uid' => $bUid,
                'bot_username' => $bot['username'],
                'target_wid' => $targetWid,
                'target_village' => $targetVillage['vname'],
                'target_owner' => $targetOwner,
                'target_username' => $targetUserStr,
                'escort_count' => $escortCount,
                'catapult_count' => $catapultCount,
                'send_hero' => $sendHero,
                'auto_prepare' => false,
                'allow_capital_conquest' => $allowCapital,
                'started_at' => time(),
            ]);

            // Cek antrean pelatihan
            $trainRow = $database->query_return("
                SELECT SUM(amt) as queued, MIN(timestamp) as next_finish
                FROM " . TB_PREFIX . "training
                WHERE vref = $bWid AND unit = $chiefUnit
            ");
            $queuedChiefs = (int)($trainRow[0]['queued'] ?? 0);

            if ($queuedChiefs > 0) {
                $remMins = max(1, (int)round(max(0, (int)$trainRow[0]['next_finish'] - time()) / 60));
                $chiefStatus = "Chief ({$chiefName}) saat ini sedang dalam proses pelatihan alami di Padepokan/Istana (siap dalam ~{$remMins} menit).";
            } else {
                $chiefStatus = self::trainChiefNaturally($bot, $chiefUnit, ['auto_prepare' => $autoPrepare]);
            }

            return [
                'status' => 'success',
                'message' => "🎯 <b>Misi Penaklukan (Target Lock) Diaktifkan!</b><br><br>"
                    . "Bot <b>{$bot['username']}</b> dari desa <b>{$bot['vname']}</b> telah mengunci sasaran desa <b>{$targetVillage['vname']}</b> milik <b>{$targetUserStr}</b>.<br><br>"
                    . "• <b>Status Chief:</b> {$chiefStatus}<br>"
                    . "• <b>Prioritas Sumber Daya Aktif:</b> Bot memprioritaskan 100% alokasi sumber daya untuk menyelesaikan pelatihan Chief dan {$escortCount} pasukan pengawal ({$catapultCount} ketapel). Pembangunan gedung non-militer ditunda.<br>"
                    . "• <b>Pemberangkatan Otomatis:</b> Gelombang penaklukan pertama akan otomatis diluncurkan segera setelah Chief dan pengawal selesai dilatih dan siap di rumah!",
                'details' => [
                    'bot_uid' => $bUid,
                    'bot_username' => $bot['username'],
                    'bot_village' => $bot['vname'],
                    'bot_village_wref' => $bWid,
                    'target_wid' => $targetWid,
                    'target_village' => $targetVillage['vname'],
                    'target_user' => $targetUserStr,
                    'status' => 'preparing_naturally',
                ]
            ];
        }

        $dispatched = [];
        $dispatchedSpeeds = [];

        // Add 1 Chief
        $dispatched[$chiefUnit] = 1;
        $dispatchedSpeeds[] = self::getUnitSpeed($chiefUnit);

        // Add Escort Troops (use basic unit and other offensive infantry/cavalry)
        $offensiveUnits = self::getOffensiveUnits($bTribe, false);
        $settlerUnit = $bTribe * 10;
        $assignedEscort = 0;

        foreach ($offensiveUnits as $uNum) {
            if ($uNum === $chiefUnit || $uNum === $settlerUnit) continue;
            $cnt = (int)($uRow['u' . $uNum] ?? 0);
            if ($cnt > 0) {
                $needed = $escortCount - $assignedEscort;
                if ($needed <= 0) break;
                $take = min($cnt, $needed);
                $dispatched[$uNum] = $take;
                $dispatchedSpeeds[] = self::getUnitSpeed($uNum);
                $assignedEscort += $take;
            }
        }

        // Jika pasukan pengawal kurang dari batas minimal aman, tunda keberangkatan agar Chief tidak mati sia-sia
        $minSafeEscort = max(40, min((int)round($escortCount * 0.5), $escortCount));
        if ($assignedEscort < $minSafeEscort) {
            self::setConquestOrder($bWid, [
                'bot_wid' => $bWid,
                'bot_uid' => $bUid,
                'bot_username' => $bot['username'],
                'target_wid' => $targetWid,
                'target_village' => $targetVillage['vname'],
                'target_owner' => $targetOwner,
                'target_username' => $targetUserStr,
                'escort_count' => $escortCount,
                'catapult_count' => $catapultCount,
                'send_hero' => $sendHero,
                'auto_prepare' => false,
                'allow_capital_conquest' => $allowCapital,
                'started_at' => time(),
            ]);

            return [
                'status' => 'success',
                'message' => "🎯 <b>Misi Penaklukan (Target Lock) Diaktifkan!</b><br><br>"
                    . "Bot <b>{$bot['username']}</b> telah memiliki {$chiefName} di rumah, namun pasukan pengawal masih dalam persiapan ({$assignedEscort}/{$escortCount} pengawal siap, butuh min {$minSafeEscort}).<br><br>"
                    . "• <b>Keamanan Chief:</b> Ekspedisi ditunda sementara agar Chief tidak terbunuh sia-sia tanpa pengawalan memadai.<br>"
                    . "• <b>Prioritas Sumber Daya Aktif:</b> Bot mengutamakan sumber daya untuk menyelesaikan pelatihan pengawal di Barak.<br>"
                    . "• <b>Pemberangkatan Otomatis:</b> Gelombang penaklukan pertama akan otomatis diluncurkan segera setelah pengawal minimal siap di rumah!",
                'details' => [
                    'bot_uid' => $bUid,
                    'bot_username' => $bot['username'],
                    'bot_village' => $bot['vname'],
                    'bot_village_wref' => $bWid,
                    'target_wid' => $targetWid,
                    'target_village' => $targetVillage['vname'],
                    'target_user' => $targetUserStr,
                    'status' => 'waiting_for_escort',
                ]
            ];
        }

        // Add Catapults if requested
        $assignedCat = 0;
        if ($catapultCount > 0) {
            $curCat = (int)($uRow['u' . $catUnit] ?? 0);
            if ($curCat > 0) {
                $takeCat = min($curCat, $catapultCount);
                $dispatched[$catUnit] = $takeCat;
                $dispatchedSpeeds[] = self::getUnitSpeed($catUnit);
                $assignedCat = $takeCat;
            }
        }

        // Hero
        $actualHero = 0;
        if ($sendHero && !empty($uRow['hero']) && (int)$uRow['hero'] > 0) {
            $actualHero = 1;
        }

        // Deduct from units
        $unitNums = array_keys($dispatched);
        $amounts = array_values($dispatched);
        $modes = array_fill(0, count($amounts), 0);
        $database->modifyUnit($bWid, $unitNums, $amounts, $modes);
        if ($actualHero) {
            $database->query("UPDATE " . TB_PREFIX . "units SET hero = hero - 1 WHERE vref = $bWid AND hero > 0");
        }

        // Map to t1..t10
        $t = array_fill(1, 10, 0);
        $baseUnit = ($bTribe - 1) * 10;
        foreach ($dispatched as $uNum => $cnt) {
            $slot = $uNum - $baseUnit;
            if ($slot >= 1 && $slot <= 10) {
                $t[$slot] = $cnt;
            }
        }

        // Catapult target: Residence (25) and Palace (26)
        $ctar1 = 0;
        $ctar2 = 0;
        if ($assignedCat > 0) {
            $ctar1 = 25;
            $ctar2 = 26;
        }

        // Travel time calculation
        $dist = self::getDistance((int)$bot['x'], (int)$bot['y'], $targetX, $targetY);
        $marchSpeed = !empty($dispatchedSpeeds) ? min($dispatchedSpeeds) : 4;
        $speedMultiplier = defined('INCREASE_SPEED') ? max(1, (float)INCREASE_SPEED) : (defined('SPEED') ? max(1, (float)SPEED) : 1.0);
        $duration = max(30, (int)round(($dist / $marchSpeed) * 3600 / $speedMultiplier));

        // Add attack (Normal Attack type = 3)
        $attackId = $database->addAttack(
            $bWid,
            $t[1], $t[2], $t[3], $t[4], $t[5], $t[6], $t[7], $t[8], $t[9], $t[10],
            $actualHero,
            3, // Normal Attack (Wajib tipe 3 untuk penaklukan Chief)
            $ctar1, $ctar2, 0
        );

        if (!$attackId) {
            // Rollback on failure
            $database->modifyUnit($bWid, $unitNums, $amounts, array_fill(0, count($amounts), 1));
            if ($actualHero) {
                $database->query("UPDATE " . TB_PREFIX . "units SET hero = 1 WHERE vref = $bWid");
            }
            return ['status' => 'error', 'message' => 'Gagal membuat rekaman serangan di database.'];
        }

        // Add movement (sort_type = 3)
        $startTime = time();
        $endTime = $startTime + $duration;
        $database->addMovement(3, $bWid, $targetWid, $attackId, $startTime, $endTime);

        $targetUserStr = $targetVillage['username'] ?? 'Enemy';

        // Register persistent conquest order (Target Lock) so bot AI continues attacking until conquered
        self::setConquestOrder($bWid, [
            'bot_wid' => $bWid,
            'bot_uid' => $bUid,
            'bot_username' => $bot['username'],
            'target_wid' => $targetWid,
            'target_village' => $targetVillage['vname'],
            'target_owner' => $targetOwner,
            'target_username' => $targetUserStr,
            'escort_count' => $escortCount,
            'catapult_count' => $catapultCount,
            'send_hero' => $sendHero,
            'auto_prepare' => false, // Set false for persistent recurrent waves so dead units are never cheat-spawned
            'allow_capital_conquest' => $allowCapital,
            'started_at' => time(),
        ]);

        // Build report
        $troopsList = ["1 {$chiefName}"];
        if ($assignedEscort > 0) {
            $troopsList[] = number_format($assignedEscort) . " Pengawal Tempur";
        }
        if ($assignedCat > 0) {
            $troopsList[] = "{$assignedCat} Ketapel (Target: Padepokan/Istana)";
        }
        if ($actualHero) {
            $troopsList[] = "1 Hero";
        }

        $aliBotStr = !empty($bot['ali_tag']) ? "[{$bot['ali_tag']}] " : "";
        $targetUserStr = $targetVillage['username'];
        $arrivalTimeStr = date('H:i:s', $endTime) . ' WIB';

        $reportMsg = "Bot <b>{$aliBotStr}{$bot['username']}</b> dari desa <b>{$bot['vname']}</b> ({$bot['x']}|{$bot['y']}) berhasil diperintahkan menaklukkan desa <b>{$targetVillage['vname']}</b> ({$targetX}|{$targetY}) milik <b>{$targetUserStr}</b>!<br><br>"
            . "• <b>Komposisi Ekspedisi:</b> " . implode(' + ', $troopsList) . "<br>"
            . "• <b>Tipe Serangan:</b> Normal Attack (Tipe 3 - Wajib Penaklukan)<br>"
            . "• <b>Jarak Koordinat:</b> " . round($dist, 1) . " kotak peta<br>"
            . "• <b>Waktu Tempuh:</b> " . round($duration / 60, 1) . " menit (Tiba pk <b>{$arrivalTimeStr}</b>)<br>"
            . "• <b>Status Titik Temu:</b> Target menerima indikator pedang merah secara real-time!<br>"
            . "• <b>Misi Terkunci (Target Lock):</b> Bot akan otomatis bolak-balik meluncurkan Chief gelombang berikutnya setiap kali pasukan kembali pulang sampai loyalitas habis (0%) dan desa resmi direbut!";

        return [
            'status' => 'success',
            'message' => $reportMsg,
            'details' => [
                'bot_uid' => $bUid,
                'bot_username' => $bot['username'],
                'bot_village' => $bot['vname'],
                'bot_village_wref' => $bWid,
                'target_wid' => $targetWid,
                'target_village' => $targetVillage['vname'],
                'target_user' => $targetUserStr,
                'duration' => $duration,
                'distance' => $dist,
                'troops' => $dispatched,
            ]
        ];
    }

    /**
     * Retrieve all active persistent conquest orders (Target Locks).
     */
    public static function getConquestOrders(): array {
        $orders = self::getConfig('BOT_AI_ACTIVE_CONQUEST_ORDERS', []);
        return is_array($orders) ? $orders : [];
    }

    /**
     * Get active persistent conquest order for a specific bot village.
     */
    public static function getConquestOrder(int $botWid): ?array {
        $orders = self::getConquestOrders();
        return $orders[$botWid] ?? null;
    }

    /**
     * Set/register a persistent conquest order for a bot village.
     */
    public static function setConquestOrder(int $botWid, array $order): void {
        $orders = self::getConquestOrders();
        $orders[$botWid] = $order;
        self::saveConfig(['BOT_AI_ACTIVE_CONQUEST_ORDERS' => $orders]);
    }

    /**
     * Clear/remove active conquest order for a bot village upon completion or cancellation.
     */
    public static function clearConquestOrder(int $botWid): void {
        $orders = self::getConquestOrders();
        if (isset($orders[$botWid])) {
            unset($orders[$botWid]);
            self::saveConfig(['BOT_AI_ACTIVE_CONQUEST_ORDERS' => $orders]);
        }
    }

    /**
     * Admin Command: Abort an active in-flight bot movement immediately.
     * Deletes movement and attack records, and refunds troops to the sender village.
     *
     * @param int $moveid Movement ID to cancel
     * @param bool $refundTroops Whether to return troops to sender village units table
     * @return array Status array
     */
    public static function abortMovement(int $moveid, bool $refundTroops = true): array {
        global $database;
        if (!isset($database) || $database === null) {
            require_once __DIR__ . '/Database.php';
        }

        $mRow = $database->query_return("
            SELECT m.*, 
                   COALESCE(v1.name, 'Desa Bot') as from_name, 
                   COALESCE(v2.name, 'Desa Target') as to_name, 
                   COALESCE(u1.tribe, 1) as tribe,
                   COALESCE(u2.tribe, 1) as to_tribe
            FROM " . TB_PREFIX . "movement m
            LEFT JOIN " . TB_PREFIX . "vdata v1 ON m.from = v1.wref
            LEFT JOIN " . TB_PREFIX . "vdata v2 ON m.to = v2.wref
            LEFT JOIN " . TB_PREFIX . "users u1 ON v1.owner = u1.id
            LEFT JOIN " . TB_PREFIX . "users u2 ON v2.owner = u2.id
            WHERE m.moveid = $moveid AND m.proc = 0
            LIMIT 1
        ");

        if (empty($mRow[0])) {
            return ['status' => 'error', 'message' => "Pergerakan pasukan #$moveid tidak ditemukan atau sudah selesai/diproses."];
        }

        $mov = $mRow[0];
        $isReturn = ((int)($mov['sort_type'] ?? 0) === 4);
        $homeWid = $isReturn ? (int)$mov['to'] : (int)$mov['from'];
        $refId = (int)$mov['ref'];
        $tribe = $isReturn ? (int)$mov['to_tribe'] : (int)$mov['tribe'];

        // Optionally refund troops from attacks table
        if ($refundTroops && $refId > 0) {
            $attRow = $database->query_return("SELECT * FROM " . TB_PREFIX . "attacks WHERE id = $refId LIMIT 1");
            if (!empty($attRow[0])) {
                $att = $attRow[0];
                $baseUnit = ($tribe - 1) * 10;
                $refunds = [];
                for ($i = 1; $i <= 10; $i++) {
                    $cnt = (int)($att['t' . $i] ?? 0);
                    if ($cnt > 0) {
                        $uNum = $baseUnit + $i;
                        $refunds[] = "u{$uNum} = u{$uNum} + {$cnt}";
                    }
                }
                if (!empty($att['t11']) && (int)$att['t11'] > 0) {
                    $refunds[] = "hero = 1";
                }
                if (!empty($refunds)) {
                    $database->query("UPDATE " . TB_PREFIX . "units SET " . implode(', ', $refunds) . " WHERE vref = $homeWid");
                }
            }
        }

        // Delete movement and attack
        $database->query("DELETE FROM " . TB_PREFIX . "movement WHERE moveid = $moveid");
        if ($refId > 0) {
            $database->query("DELETE FROM " . TB_PREFIX . "attacks WHERE id = $refId");
        }

        // Clear active conquest order if any for this village
        self::clearConquestOrder($homeWid);

        return [
            'status' => 'success',
            'message' => "Serangan dari <b>{$mov['from_name']}</b> ke <b>{$mov['to_name']}</b> (Move ID #{$moveid}) berhasil dibatalkan dan ditarik seketika! Indikator serangan target telah dihapus.",
        ];
    }

    /**
     * Map wrap-around distance calculation.
     */
    public static function getDistance($x1, $y1, $x2, $y2) {
        $worldMax = defined('WORLD_MAX') ? (int)WORLD_MAX : 400;

        $xd = abs($x1 - $x2);
        if ($xd > $worldMax) {
            $xd = (2 * $worldMax + 1) - $xd;
        }

        $yd = abs($y1 - $y2);
        if ($yd > $worldMax) {
            $yd = (2 * $worldMax + 1) - $yd;
        }

        return sqrt($xd * $xd + $yd * $yd);
    }

    /**
     * Calculate mandatory home garrison reserve that must never march out on attacks or distant reinforcements.
     * Keeps villages defended and prevents army extinction.
     *
     * @param int $pop Village population
     * @return int Minimum garrison troops to retain at home
     */
    public static function getHomeReserve(int $pop): int {
        $pop = max(10, $pop);
        $maxReserve = (int)self::getConfig('BOT_AI_MAX_HOME_RESERVE', 400);

        // Natural scaling:
        // Pop <= 300: 20% pop (minimum 15, maximum 60 at pop 300)
        // Pop > 300: scales smoothly up to ~35% of pop so mature villages have solid defense
        if ($pop <= 300) {
            return max(15, (int)round($pop * 0.20));
        }

        $reserve = (int)round(60 + (($pop - 300) * 0.35));
        return max(15, min($maxReserve, $reserve));
    }

    /**
     * Determine if a tribe's scout unit is mounted (trained in Stable) or foot (trained in Barracks).
     */
    public static function isMountedScout(int $tribe): bool {
        // Mounted scouts: Roman (1), Gaul (3), Hun (6), Egyptian (7), Nusantara (10)
        // Foot scouts: Teuton (2), Spartan (8), Viking (9)
        return in_array($tribe, [1, 3, 6, 7, 10]);
    }

    /**
     * Resolves the chief unit ID for a given tribe.
     * Returns 0 for Nature (4) and Natars (5).
     */
    public static function getChiefUnit(int $tribe): int {
        if ($tribe <= 0 || $tribe === 4 || $tribe === 5) {
            return 0;
        }
        return ($tribe * 10) - 1;
    }

    /**
     * Determines whether a given user ID belongs to an AI bot account.
     */
    public static function isBotUser(int $userId): bool {
        global $database;
        if ($userId <= 0) return false;
        $row = $database->query_return("
            SELECT id, is_bot, email, desc1, desc2, username
            FROM " . TB_PREFIX . "users
            WHERE id = $userId
            LIMIT 1
        ");
        if (empty($row[0])) return false;
        $u = $row[0];
        if (!empty($u['is_bot'])) return true;
        if (strpos((string)($u['email'] ?? ''), '@bot.travianz') !== false) return true;
        if (strpos((string)($u['desc1'] ?? ''), '[#BOT]') !== false) return true;
        if (strpos((string)($u['desc2'] ?? ''), '[#BOT]') !== false) return true;
        if (strpos((string)($u['username'] ?? ''), 'Bot_') === 0) return true;
        return false;
    }

    public static function isBot(int $userId): bool {
        return self::isBotUser($userId);
    }

    /**
     * Menghitung total serangan / pengintaian bot yang sedang aktif berjalan ke suatu desa target (sort_type = 3, proc = 0).
     */
    public static function getActiveIncomingBotAttacks(int $targetWref): int {
        global $database;
        $targetWref = (int)$targetWref;
        if ($targetWref <= 0) return 0;
        $res = $database->query_return("
            SELECT COUNT(m.moveid) as cnt
            FROM " . TB_PREFIX . "movement m
            JOIN " . TB_PREFIX . "vdata v ON m.`from` = v.wref
            JOIN " . TB_PREFIX . "users u ON v.owner = u.id
            WHERE m.`to` = $targetWref
              AND m.sort_type = 3
              AND m.proc = 0
              AND (u.is_bot = 1 OR u.email LIKE '%@bot.travianz%' OR u.desc1 LIKE '%[#BOT]%' OR u.desc2 LIKE '%[#BOT]%' OR u.username LIKE 'Bot_%')
        ");
        return (int)($res[0]['cnt'] ?? 0);
    }

    /**
     * Check if the Ancient Bastion (Benteng Kuno) event is currently active.
     */
    public static function isBastionEventActive(): bool {
        if (!class_exists('Bastion')) {
            @include_once __DIR__ . '/Bastion.php';
        }
        return class_exists('Bastion') && Bastion::isEventActive();
    }

    /**
     * Identify if a village belongs to a protected special/system target
     * ('bandit', 'assassin', or 'bastion'), or null if it is a normal village.
     */
    public static function getSpecialTargetType(int $wref): ?string {
        global $database;
        $wref = (int)$wref;
        if ($wref <= 0) {
            return null;
        }

        if (self::isBanditTarget($wref)) {
            return 'bandit';
        }

        $bastionWref = class_exists('Bastion') ? Bastion::BASTION_WREF : 20201;
        if ($wref === $bastionWref) {
            return 'bastion';
        }

        static $specialMap = null;
        static $lastSpecialCheck = 0;
        $now = time();
        if ($specialMap === null || ($now - $lastSpecialCheck) > 30) {
            $specialMap = [];
            $specialMap[$bastionWref] = 'bastion';

            // Check Penjaga Kuno & Klan Assassin owners in vdata/users
            $ownerRows = $database->query_return("
                SELECT v.wref, u.id AS uid, u.username, u.email
                FROM " . TB_PREFIX . "vdata v
                JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                WHERE u.id = 91016
                   OR u.username IN ('Penjaga Kuno', 'Klan Assassin')
                   OR u.email LIKE '%assassin@syndicate%'
            ");
            if (!empty($ownerRows)) {
                foreach ($ownerRows as $r) {
                    $rWref = (int)$r['wref'];
                    $uname = (string)($r['username'] ?? '');
                    $uemail = (string)($r['email'] ?? '');
                    if ((int)$r['uid'] === 91016 || $uname === 'Penjaga Kuno') {
                        $specialMap[$rWref] = 'bastion';
                    } elseif ($uname === 'Klan Assassin' || stripos($uemail, 'assassin@syndicate') !== false) {
                        $specialMap[$rWref] = 'assassin';
                    }
                }
            }

            // Safely check assassin_sanctuary table if it exists
            $tableCheck = @$database->query_return("SHOW TABLES LIKE '" . TB_PREFIX . "assassin_sanctuary'");
            if (!empty($tableCheck)) {
                $sancRows = @$database->query_return("SELECT wref FROM " . TB_PREFIX . "assassin_sanctuary WHERE status = 1");
                if (!empty($sancRows)) {
                    foreach ($sancRows as $sr) {
                        $specialMap[(int)$sr['wref']] = 'assassin';
                    }
                }
            }

            $lastSpecialCheck = $now;
        }

        return $specialMap[$wref] ?? null;
    }

    /**
     * Check if a village is a protected special/system target
     * (Bandit Camp, Assassin Sanctuary, or Benteng Kuno).
     */
    public static function isProtectedSpecialTarget(int $wref): bool {
        return self::getSpecialTargetType($wref) !== null;
    }

    /**
     * Check if a village belongs to Bandit Camps or World Bosses (strictly reserved for real human players).
     */
    public static function isBanditTarget(int $wref): bool {
        global $database;
        $wref = (int)$wref;
        if ($wref <= 0) return false;
        static $banditMap = null;
        static $lastCheck = 0;
        $now = time();
        if ($banditMap === null || ($now - $lastCheck) > 30) {
            $banditMap = [];
            $rows = $database->query_return("
                SELECT wref FROM " . TB_PREFIX . "bandit_camps WHERE status = 1
                UNION
                SELECT v.wref FROM " . TB_PREFIX . "vdata v
                JOIN " . TB_PREFIX . "users u ON v.owner = u.id
                WHERE u.username = 'Gembong Bandit' OR u.email LIKE '%bandit@system%'
            ");
            if (!empty($rows)) {
                foreach ($rows as $r) {
                    $banditMap[(int)$r['wref']] = true;
                }
            }
            $lastCheck = $now;
        }
        return isset($banditMap[$wref]);
    }

    /**
     * Get basic infantry unit number for a given tribe.
     */
    public static function getTribeBasicUnit(int $tribe): int {
        return ($tribe - 1) * 10 + 1;
    }

    /**
     * Returns structured unit information for a given tribe.
     *
     * @param int $tribe
     * @return array
     */
    public static function getTribeUnits(int $tribe): array {
        $base = ($tribe - 1) * 10;
        $all = range($base + 1, $base + 10);

        $map = [
            1  => [ // Roman
                'basic' => 1, 'inf_def' => 2, 'inf_adv' => 3, 'scout' => 4, 'cav_light' => 5, 'cav_heavy' => 6, 'ram' => 7, 'catapult' => 8
            ],
            2  => [ // Teuton
                'basic' => 11, 'inf_def' => 12, 'inf_adv' => 13, 'scout' => 14, 'cav_light' => 15, 'cav_heavy' => 16, 'ram' => 17, 'catapult' => 18
            ],
            3  => [ // Gaul
                'basic' => 21, 'inf_adv' => 22, 'scout' => 23, 'cav_light' => 24, 'cav_def' => 25, 'cav_heavy' => 26, 'ram' => 27, 'catapult' => 28
            ],
            6  => [ // Hun
                'basic' => 51, 'scout' => 52, 'inf_adv' => 53, 'cav_light' => 54, 'cav_heavy' => 56, 'ram' => 57, 'catapult' => 58
            ],
            7  => [ // Egyptian
                'basic' => 61, 'inf_def' => 62, 'inf_adv' => 63, 'scout' => 64, 'cav_light' => 65, 'cav_heavy' => 66, 'ram' => 67, 'catapult' => 68
            ],
            8  => [ // Spartan
                'basic' => 71, 'inf_def' => 72, 'inf_adv' => 73, 'scout' => 74, 'cav_light' => 75, 'cav_heavy' => 76, 'ram' => 77, 'catapult' => 78
            ],
            9  => [ // Viking
                'basic' => 81, 'scout' => 82, 'inf_def' => 83, 'inf_adv' => 84, 'cav_light' => 85, 'cav_heavy' => 86, 'ram' => 87, 'catapult' => 88
            ],
            10 => [ // Nusantara
                'basic' => 91, 'inf_def' => 92, 'inf_adv' => 93, 'scout' => 94, 'cav_light' => 95, 'cav_heavy' => 96, 'ram' => 97, 'catapult' => 98
            ],
        ];

        $info = $map[$tribe] ?? [
            'basic'     => $base + 1,
            'inf_def'   => $base + 2,
            'inf_adv'   => $base + 3,
            'scout'     => $base + 4,
            'cav_light' => $base + 5,
            'cav_heavy' => $base + 6,
            'ram'       => $base + 7,
            'catapult'  => $base + 8,
        ];

        $info['all'] = $all;
        return $info;
    }

    /**
     * Returns siege unit IDs (ram, catapult) for a given tribe.
     *
     * @param int $tribe
     * @return int[]
     */
    public static function getSiegeUnits(int $tribe): array {
        $base = ($tribe - 1) * 10;
        return [$base + 7, $base + 8];
    }

    /**
     * Returns pure offensive unit IDs for a given tribe.
     * Guaranteed to exclude defensive units (e.g. Phalanx u21, Praetorian u2, Spearman u12, Prajurit Tombak u92).
     *
     * @param int $tribe
     * @param bool $includeSiege Whether to include rams and catapults
     * @return int[]
     */
    public static function getOffensiveUnits(int $tribe, bool $includeSiege = true): array {
        $units = [
            // Romans: Imperian (3), Equites Imperatoris (5), Equites Caesaris (6), Rams (7), Catapults (8), Legionnaire (1).
            // Praetorian (2) is STRICTLY DEFENSIVE (30 atk, 65 di) - NEVER ATTACK!
            1 => [3, 5, 6, 7, 8, 1],
            // Teutons: Clubswinger (11), Axeman (13), Teutonic Knight (16), Ram (17), Catapult (18).
            // Spearman (12) is STRICTLY DEFENSIVE (10 atk, 60 dc) - NEVER ATTACK!
            // Paladin (15) is defensive cavalry (55 atk, 100 di).
            2 => [11, 13, 16, 17, 18],
            // Gauls: Swordsman (22), Theutates Thunder (24), Haeduan (26), Ram (27), Trebuchet (28).
            // Phalanx (21) is STRICTLY DEFENSIVE (15 atk, 40 di, 50 dc) - NEVER ATTACK!
            // Druidrider (25) is defensive cavalry (45 atk, 115 di) - NEVER ATTACK!
            3 => [22, 24, 26, 27, 28],
            // Huns: Mercenary (51), Horse Archer (53), Steppe Rider (54), Hun Lancer (55), Elite Rider (56), Ram (57), Catapult (58).
            6 => [51, 53, 54, 55, 56, 57, 58],
            // Egyptians: Royal Chariot (66), Ram (67), Catapult (68).
            // Armed Slave (61), Egyptian Fighter (62), Temple Guardian (63), and Chariot (65) are NOT used for attacking.
            7 => [66, 67, 68],
            // Spartans: Homoioi (73), Hippeis (76), Ram (77), Catapult (78), Spartan Hoplite (71).
            // Sentinel (72) and Spartan Rider (75) are defensive.
            8 => [73, 76, 77, 78, 71],
            // Vikings: Viking Raider (81), Berserker (84), Viking Rider (85), Huscarl (86), Ram (87), Catapult (88), Axeman (83).
            9 => [81, 84, 85, 86, 87, 88, 83],
            // Nusantara: Pendekar Keris (91), Pemanah Busur Gendewa (93), Prajurit Berkuda (95), Kavaleri Berat (96), Penghancur Gerbang (97), Pelepar Batu (98).
            // Prajurit Tombak (92) is STRICTLY DEFENSIVE (25 atk, 60 dc) - NEVER ATTACK!
            10 => [91, 93, 95, 96, 97, 98],
        ];

        $tribeOff = $units[$tribe] ?? [];
        if (!$includeSiege) {
            $siege = self::getSiegeUnits($tribe);
            $tribeOff = array_values(array_diff($tribeOff, $siege));
        }
        return $tribeOff;
    }

    /**
     * Returns defensive unit IDs for a given tribe.
     *
     * @param int $tribe
     * @return int[]
     */
    public static function getDefensiveUnits(int $tribe): array {
        $units = [
            1  => [2, 1],          // Praetorian, Legionnaire
            2  => [12, 15],        // Spearman, Paladin
            3  => [21, 25],        // Phalanx, Druidrider
            6  => [51],            // Hun Mercenary
            7  => [63, 66],        // Temple Guardian (infantry def), Royal Chariot (cavalry def/off)
            8  => [72, 75],        // Agoge Warrior, Spartan Rider
            9  => [83],            // Axeman / Shieldmaiden
            10 => [92],            // Prajurit Tombak
        ];
        return $units[$tribe] ?? [];
    }

    /**
     * Returns combat cavalry unit IDs for a given tribe (scout excluded).
     *
     * @param int $tribe
     * @param bool $offensiveOnly If true, returns only offensive cavalry.
     * @return int[]
     */
    public static function getCavalryUnits(int $tribe, bool $offensiveOnly = true): array {
        if ($offensiveOnly) {
            $cav = [
                1  => [5, 6],               // Equites Imperatoris, Equites Caesaris
                2  => [16],                 // Teutonic Knight (Paladin 15 is defensive!)
                3  => [24, 26],             // Theutates Thunder (spd 19), Haeduan (Druidrider 25 is defensive!)
                6  => [53, 54, 55, 56],     // Horse Archer, Steppe Rider, Hun Lancer, Elite Rider
                7  => [66],                 // Resheph Chariot (Anhur Guard 65 is def)
                8  => [76],                 // Hippeis (Spartan Rider 75 is def)
                9  => [85, 86],             // Viking Rider, Huscarl
                10 => [95, 96],             // Prajurit Berkuda (120 atk), Kavaleri Berat (190 atk)
            ];
            return $cav[$tribe] ?? [];
        }

        // All combat cavalry (excluding scout)
        $cavAll = [
            1  => [5, 6],
            2  => [15, 16],
            3  => [24, 25, 26],
            6  => [53, 54, 55, 56],
            7  => [65, 66],
            8  => [75, 76],
            9  => [85, 86],
            10 => [95, 96],
        ];
        return $cavAll[$tribe] ?? [];
    }

    /**
     * Returns infantry unit IDs for a given tribe.
     *
     * @param int $tribe
     * @param bool $offensiveOnly If true, returns only offensive infantry.
     * @return int[]
     */
    public static function getInfantryUnits(int $tribe, bool $offensiveOnly = true): array {
        if ($offensiveOnly) {
            $inf = [
                1  => [3, 1],       // Imperian (70 atk), Legionnaire (40 atk)
                2  => [11, 13],     // Clubswinger, Axeman
                3  => [22],         // Swordsman ONLY! STRICTLY NO Phalanx (21)!
                6  => [51],         // Hun Mercenary
                7  => [],             // Temple Guardian (63) is strictly defensive; no offensive infantry trained
                8  => [73, 71],     // Homoioi, Hoplite
                9  => [81, 84, 83], // Viking Raider, Berserker, Axeman
                10 => [91, 93],     // Pendekar Keris, Pemanah Busur Gendewa
            ];
            return $inf[$tribe] ?? [];
        }

        $base = ($tribe - 1) * 10;
        $tribeUnits = self::getTribeUnits($tribe);
        $scout = $tribeUnits['scout'] ?? null;
        $cav = self::getCavalryUnits($tribe, false);
        $siege = self::getSiegeUnits($tribe);
        $chief = $base + 9;
        $settler = $base + 10;

        $exclude = array_filter(array_merge([$scout, $chief, $settler], $cav, $siege));
        $all = range($base + 1, $base + 10);
        return array_values(array_diff($all, $exclude));
    }

    /**
     * Get human-readable unit name.
     */
    public static function getUnitName(int $unitNum): string {
        $cName = 'U' . $unitNum;
        if (defined($cName)) {
            return (string)constant($cName);
        }
        static $unitNames = [
            1 => 'Legionnaire', 2 => 'Praetorian', 3 => 'Imperian', 4 => 'Equites Legati', 5 => 'Equites Imperatoris', 6 => 'Equites Caesaris', 7 => 'Battering Ram', 8 => 'Fire Catapult', 9 => 'Senator', 10 => 'Settler',
            11 => 'Clubswinger', 12 => 'Spearman', 13 => 'Axeman', 14 => 'Scout', 15 => 'Paladin', 16 => 'Teutonic Knight', 17 => 'Ram', 18 => 'Catapult', 19 => 'Chief', 20 => 'Settler',
            21 => 'Phalanx', 22 => 'Swordsman', 23 => 'Pathfinder', 24 => 'Theutates Thunder', 25 => 'Druidrider', 26 => 'Haeduan', 27 => 'Ram', 28 => 'Trebuchet', 29 => 'Chieftain', 30 => 'Settler',
            31 => 'Rat', 32 => 'Spider', 33 => 'Snake', 34 => 'Bat', 35 => 'Wild Boar', 36 => 'Wolf', 37 => 'Bear', 38 => 'Crocodile', 39 => 'Tiger', 40 => 'Elephant',
            41 => 'Pikeman', 42 => 'Thorned Warrior', 43 => 'Guardsman', 44 => 'Birds Of Prey', 45 => 'Axerider', 46 => 'Natarian Knight', 47 => 'War Elephant', 48 => 'Ballista', 49 => 'Natarian Emperor', 50 => 'Natarian Settler',
            51 => 'Hun Warrior', 52 => 'Scout Rider', 53 => 'Horse Archer', 54 => 'Steppe Rider', 55 => 'Hun Lancer', 56 => 'Elite Rider', 57 => 'Ram', 58 => 'Catapult', 59 => 'Tribal Chief', 60 => 'Hun Settler',
            61 => 'Armed Slave', 62 => 'Egyptian Fighter', 63 => 'Temple Guardian', 64 => 'Horse Scout', 65 => 'Chariot', 66 => 'Royal Chariot', 67 => 'Ram', 68 => 'Catapult', 69 => 'Nomarch', 70 => 'Egyptian Settler',
            71 => 'Spartan Hoplite', 72 => 'Agoge Warrior', 73 => 'Homoioi', 74 => 'Perioikoi Scout', 75 => 'Spartan Rider', 76 => 'Hippeis', 77 => 'Ram', 78 => 'Catapult', 79 => 'Ephor', 80 => 'Spartan Settler',
            81 => 'Viking Raider', 82 => 'Viking Scout', 83 => 'Axeman', 84 => 'Berserker', 85 => 'Viking Rider', 86 => 'Huscarl', 87 => 'Ram', 88 => 'Catapult', 89 => 'Jarl', 90 => 'Viking Settler',
            91 => 'Pendekar Keris', 92 => 'Prajurit Tombak', 93 => 'Pemanah Busur Gendewa', 94 => 'Telik Sandi', 95 => 'Prajurit Berkuda', 96 => 'Kavaleri Berat', 97 => 'Penghancur Gerbang', 98 => 'Pelepar Batu', 99 => 'Patih', 100 => 'Perintis Desa'
        ];
        return $unitNames[$unitNum] ?? ("Unit " . $unitNum);
    }

    /**
     * Get defensive wall building type for a given tribe.
     */
    public static function getTribeWallType(int $tribe): int {
        $map = [
            1 => 31, // Roman City Wall
            2 => 32, // Teuton Earth Wall
            3 => 33, // Gaul Palisade
            6 => 43, // Hun Makeshift Wall (43)
            7 => 42, // Egyptian Stone Wall (42)
            8 => 47, // Spartan Wall
            9 => 50, // Viking Wooden Wall
            10 => 32, // Nusantara Benteng Kedaton
        ];
        return $map[$tribe] ?? 31;
    }

    /**
     * Unit walking speed lookup.
     */
    public static function getUnitSpeed(int $unitNum): int {
        $varName = 'u' . $unitNum;
        global $$varName;
        if (isset($$varName) && is_array($$varName) && isset($$varName['speed'])) {
            return (int)$$varName['speed'];
        }

        $speeds = [
            // Romans (Tribe 1)
            1 => 6, 2 => 5, 3 => 7, 4 => 16, 5 => 14, 6 => 10, 7 => 4, 8 => 3, 9 => 5, 10 => 5,
            // Teutons (Tribe 2)
            11 => 7, 12 => 7, 13 => 6, 14 => 9, 15 => 10, 16 => 9, 17 => 4, 18 => 3, 19 => 5, 20 => 5,
            // Gauls (Tribe 3)
            21 => 7, 22 => 6, 23 => 17, 24 => 19, 25 => 16, 26 => 13, 27 => 4, 28 => 3, 29 => 4, 30 => 5,
            // Huns (Tribe 6)
            51 => 6, 52 => 19, 53 => 16, 54 => 15, 55 => 14, 56 => 13, 57 => 4, 58 => 3, 59 => 5, 60 => 5,
            // Egyptians (Tribe 7)
            61 => 7, 62 => 6, 63 => 6, 64 => 16, 65 => 15, 66 => 10, 67 => 4, 68 => 3, 69 => 4, 70 => 5,
            // Spartans (Tribe 8)
            71 => 6, 72 => 6, 73 => 5, 74 => 16, 75 => 16, 76 => 9, 77 => 4, 78 => 3, 79 => 4, 80 => 5,
            // Vikings (Tribe 9)
            81 => 7, 82 => 10, 83 => 6, 84 => 6, 85 => 12, 86 => 10, 87 => 4, 88 => 3, 89 => 5, 90 => 5,
            // Nusantara (Tribe 10)
            91 => 7, 92 => 6, 93 => 6, 94 => 15, 95 => 13, 96 => 9, 97 => 4, 98 => 3, 99 => 5, 100 => 5,
        ];
        return $speeds[$unitNum] ?? 6;
    }

    /**
     * Check if an incoming attack is visible under current weather conditions (e.g. Karhutla smoke haze limit 10m).
     *
     * @param int $endtime Arrival timestamp
     * @param int $attackType Attack type (3=attack, 4=raid)
     * @return bool
     */
    public static function isAttackVisibleUnderWeather(int $endtime, int $attackType = 3): bool {
        if (!class_exists('Weather')) {
            @include_once __DIR__ . '/Weather.php';
        }
        if (class_exists('Weather') && method_exists('Weather', 'isAttackVisibleUnderWeather')) {
            return (bool)\Weather::isAttackVisibleUnderWeather($endtime, $attackType);
        }
        return true;
    }

    /**
     * Get troop walking speed multiplier factoring in weather conditions (Monsoon, Karhutla, Drought, Clear).
     *
     * @param int $tribe Tribe ID
     * @return float
     */
    public static function getWeatherSpeedMultiplier(int $tribe): float {
        if (!class_exists('Weather')) {
            @include_once __DIR__ . '/Weather.php';
        }
        if (class_exists('Weather') && method_exists('Weather', 'getSpeedMultiplier')) {
            return (float)\Weather::getSpeedMultiplier($tribe, false);
        }
        return 1.0;
    }

    /**
     * Storage capacity table for Warehouse / Granary.
     */
    public static function getStorageCapacity(int $level): int {
        $wgarray = [
            1 => 1200, 2 => 1700, 3 => 2300, 4 => 3100, 5 => 4000,
            6 => 5000, 7 => 6300, 8 => 7800, 9 => 9600, 10 => 11800,
            11 => 14400, 12 => 17600, 13 => 21400, 14 => 25900, 15 => 31300,
            16 => 37900, 17 => 45700, 18 => 55100, 19 => 66400, 20 => 80000
        ];
        $storageBase = defined('STORAGE_BASE') ? (int)STORAGE_BASE : 800;
        $base = $wgarray[$level] ?? 1200;
        return (int)($base * ($storageBase / 800));
    }

    /**
     * Recount village population and culture points.
     */
    public static function recountPop(int $vid): int {
        global $database;

        if (!class_exists('Building')) {
            require_once __DIR__ . '/Building.php';
        }

        $vid = (int)$vid;
        $fdata = $database->getResourceLevel($vid, false);
        $popTot = 0;

        for ($i = 1; $i <= 40; $i++) {
            $lvl = (int)($fdata['f' . $i] ?? 0);
            $type = (int)($fdata['f' . $i . 't'] ?? 0);
            if ($type > 0 && $lvl > 0) {
                $popTot += self::buildingPOP($type, $lvl);
            }
        }

        if (class_exists('Building') && method_exists('Building', 'recountCP') && !empty($database->dblink) && $database->dblink instanceof \mysqli) {
            Building::recountCP($database, $vid);
        }
        $database->query("UPDATE " . TB_PREFIX . "vdata SET pop = $popTot WHERE wref = $vid");

        return $popTot;
    }

    /**
     * Compute population contribution of a building.
     */
    public static function buildingPOP(int $type, int $lvl): int {
        $varName = 'bid' . $type;
        $data = $GLOBALS[$varName] ?? null;
        if (!is_array($data)) {
            global $$varName;
            $data = $$varName ?? null;
        }
        if (!is_array($data) && file_exists(__DIR__ . '/Data/buidata.php')) {
            require __DIR__ . '/Data/buidata.php';
            $data = $GLOBALS[$varName] ?? ($$varName ?? null);
        }

        $popTot = 0;
        if (is_array($data)) {
            for ($i = 0; $i <= $lvl; $i++) {
                if (isset($data[$i]['pop'])) {
                    $popTot += (int)$data[$i]['pop'];
                }
            }
        }

        return $popTot;
    }
}
