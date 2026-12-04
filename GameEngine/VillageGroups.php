<?php

class VillageGroups {

    private static $tablesEnsured = false;

    public static function ensureTables(): void {
        if (self::$tablesEnsured) {
            return;
        }
        global $database;
        if (!isset($database->dblink) || !$database->dblink) {
            return;
        }

        $q1 = "CREATE TABLE IF NOT EXISTS `" . TB_PREFIX . "village_groups` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `uid` int(11) NOT NULL,
            `name` varchar(32) NOT NULL,
            `color` varchar(16) NOT NULL DEFAULT '#3b82f6',
            `sort_order` int(11) NOT NULL DEFAULT 0,
            `created_at` int(11) NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `idx_uid` (`uid`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
        mysqli_query($database->dblink, $q1);

        $q2 = "CREATE TABLE IF NOT EXISTS `" . TB_PREFIX . "village_group_map` (
            `uid` int(11) NOT NULL,
            `wref` int(11) NOT NULL,
            `group_id` int(11) NOT NULL,
            PRIMARY KEY (`uid`, `wref`),
            KEY `idx_group` (`group_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
        mysqli_query($database->dblink, $q2);

        self::$tablesEnsured = true;
    }

    public static function getUserGroups(int $uid): array {
        global $database;
        if ($uid <= 0) {
            return [];
        }
        self::ensureTables();
        $sql = "SELECT id, name, color, sort_order FROM `" . TB_PREFIX . "village_groups`
                WHERE uid = " . (int)$uid . "
                ORDER BY sort_order ASC, id ASC";
        $res = $database->query_return($sql);
        return is_array($res) ? $res : [];
    }

    public static function getUserVillageGroupMap(int $uid): array {
        global $database;
        if ($uid <= 0) {
            return [];
        }
        self::ensureTables();
        $sql = "SELECT wref, group_id FROM `" . TB_PREFIX . "village_group_map` WHERE uid = " . (int)$uid;
        $res = $database->query_return($sql);
        $map = [];
        if (is_array($res)) {
            foreach ($res as $row) {
                $map[(int)$row['wref']] = (int)$row['group_id'];
            }
        }
        return $map;
    }

    public static function sanitizeColor(string $color): string {
        $color = trim($color);
        if (preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            return $color;
        }
        return '#3b82f6';
    }

    public static function createGroup(int $uid, string $name, string $color = '#3b82f6'): ?int {
        global $database;
        $name = trim(strip_tags($name));
        if ($uid <= 0 || $name === '') {
            return null;
        }
        if (mb_strlen($name) > 24) {
            $name = mb_substr($name, 0, 24);
        }
        self::ensureTables();

        $color = self::sanitizeColor($color);
        $nameEsc = mysqli_real_escape_string($database->dblink, $name);
        $colorEsc = mysqli_real_escape_string($database->dblink, $color);
        $now = time();

        $q = "INSERT INTO `" . TB_PREFIX . "village_groups` (uid, name, color, sort_order, created_at)
              VALUES (" . (int)$uid . ", '$nameEsc', '$colorEsc', 0, $now)";
        if (mysqli_query($database->dblink, $q)) {
            return (int)mysqli_insert_id($database->dblink);
        }
        return null;
    }

    public static function deleteGroup(int $uid, int $groupId): bool {
        global $database;
        if ($uid <= 0 || $groupId <= 0) {
            return false;
        }
        self::ensureTables();
        $uid = (int)$uid;
        $groupId = (int)$groupId;

        mysqli_query($database->dblink, "DELETE FROM `" . TB_PREFIX . "village_group_map` WHERE uid = $uid AND group_id = $groupId");
        mysqli_query($database->dblink, "DELETE FROM `" . TB_PREFIX . "village_groups` WHERE uid = $uid AND id = $groupId");
        return true;
    }

    public static function assignVillage(int $uid, int $wref, int $groupId): bool {
        global $database;
        if ($uid <= 0 || $wref <= 0) {
            return false;
        }
        self::ensureTables();
        $uid = (int)$uid;
        $wref = (int)$wref;
        $groupId = (int)$groupId;

        if ($groupId <= 0) {
            mysqli_query($database->dblink, "DELETE FROM `" . TB_PREFIX . "village_group_map` WHERE uid = $uid AND wref = $wref");
            return true;
        }

        // Verify group belongs to user
        $chk = $database->query_return("SELECT id FROM `" . TB_PREFIX . "village_groups` WHERE id = $groupId AND uid = $uid LIMIT 1");
        if (empty($chk)) {
            return false;
        }

        $q = "INSERT INTO `" . TB_PREFIX . "village_group_map` (uid, wref, group_id)
              VALUES ($uid, $wref, $groupId)
              ON DUPLICATE KEY UPDATE group_id = $groupId";
        return (bool)mysqli_query($database->dblink, $q);
    }
}
