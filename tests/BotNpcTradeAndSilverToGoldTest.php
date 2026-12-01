<?php
/**
 * Unit tests for BotAI NPC Trade and Hero Silver-to-Gold exchange.
 */

define('TB_PREFIX', 's1_');
define('HERO_SILVER_TO_GOLD', 25);

class MockNpcDatabase {
    public $dblink = null; // triggers fallback SQL path in convertHeroSilverToGold
    public $users = [];
    public $heroes = [];
    public $villages = [];
    public $fdata = [];
    public $spentGoldCalls = [];

    public function query_return($sql) {
        if (preg_match('/SELECT gold FROM s1_users WHERE id = (\d+)/', $sql, $m)) {
            $uid = (int)$m[1];
            return isset($this->users[$uid]) ? [['gold' => $this->users[$uid]['gold']]] : [];
        }
        if (preg_match('/SELECT heroid, silver FROM s1_hero WHERE uid = (\d+)/', $sql, $m)) {
            $uid = (int)$m[1];
            return isset($this->heroes[$uid]) ? [$this->heroes[$uid]] : [];
        }
        if (preg_match('/SELECT .* FROM `s1_bot_config`/', $sql)) {
            return [];
        }
        return [];
    }

    public function query($sql) {
        if (preg_match('/UPDATE s1_hero SET silver = silver - (\d+) WHERE (?:heroid|uid) = (\d+) AND silver >= (\d+)/', $sql, $m)) {
            $amt = (int)$m[1];
            foreach ($this->heroes as $uid => &$h) {
                if ((int)$h['heroid'] === (int)$m[2] || (int)$uid === (int)$m[2]) {
                    if ($h['silver'] >= $amt) {
                        $h['silver'] -= $amt;
                        return true;
                    }
                }
            }
            return false;
        }
        if (preg_match('/UPDATE s1_users SET gold = gold \+ (\d+) WHERE id = (\d+)/', $sql, $m)) {
            $amt = (int)$m[1];
            $uid = (int)$m[2];
            if (isset($this->users[$uid])) {
                $this->users[$uid]['gold'] += $amt;
                return true;
            }
            return false;
        }
        return true;
    }

    public function getResourceLevel($wid, $useCache = true) {
        return $this->fdata[$wid] ?? [];
    }

    public function getVillageFields($wid, $fields, $useCache = true) {
        return $this->villages[$wid] ?? null;
    }

    public function spendGold($uid, $amount, $reason = '') {
        if (!isset($this->users[$uid]) || $this->users[$uid]['gold'] < $amount) {
            return false;
        }
        $this->users[$uid]['gold'] -= $amount;
        $this->spentGoldCalls[] = [$uid, $amount, $reason];
        return true;
    }

    public function setVillageField($wid, $fields, $values) {
        if (!isset($this->villages[$wid])) {
            return false;
        }
        foreach ($fields as $i => $f) {
            $this->villages[$wid][$f] = $values[$i];
        }
        return true;
    }
}

function assertEqual($expected, $actual, $message) {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: $message | Expected: " . var_export($expected, true) . ", Got: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

function assertTrue($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

require_once __DIR__ . '/../GameEngine/BotAI.php';

global $database;
$database = new MockNpcDatabase();
BotAI::resetRuntimeConfig();

// 1. Test distributeResourcesForNpc (even balancing with warehouse/granary caps)
$distEven = BotAI::distributeResourcesForNpc([3000, 200, 100, 700], [1200, 1200, 1200, 800]);
assertEqual([1067, 1067, 1066, 800], $distEven, "Even distribution must respect maxcrop=800 and distribute remainder across wood/clay/iron");
assertEqual(4000, array_sum($distEven), "Total resources must be preserved");

// 2. Test distributeResourcesForNpc (targeted cost + even leftover)
$distTarget = BotAI::distributeResourcesForNpc([1800, 200, 200, 200], [3200, 3200, 3200, 3200], [600, 600, 600, 200]);
assertTrue($distTarget !== null && $distTarget[0] >= 600 && $distTarget[1] >= 600 && $distTarget[2] >= 600 && $distTarget[3] >= 200, "Targeted distribution must cover target cost");
assertEqual(2400, array_sum($distTarget), "Total resources must be preserved for targeted NPC trade");

// 3. Test already affordable returns null
assertEqual(null, BotAI::distributeResourcesForNpc([700, 700, 700, 300], [3200, 3200, 3200, 3200], [600, 600, 600, 200]), "Already affordable should not trigger NPC trade");

// 4. Test tryNpcTrade when bot has >= 3 Gold and Marketplace >= 1
$uid1 = 101;
$wid1 = 201;
$database->users[$uid1] = ['gold' => 5];
$database->heroes[$uid1] = ['heroid' => 1, 'silver' => 0];
$database->fdata[$wid1] = ['f27' => 1, 'f27t' => 17, 'f99t' => 0];
$database->villages[$wid1] = ['wood' => 2800, 'clay' => 200, 'iron' => 200, 'crop' => 400, 'maxstore' => 3200, 'maxcrop' => 3200];

$bot1 = ['uid' => $uid1, 'wref' => $wid1];
$log1 = BotAI::tryNpcTrade($bot1, null, 'balance');
assertTrue($log1 !== null && strpos($log1, '-3 Gold') !== false, "Bot with >= 3 gold should perform NPC trade");
assertEqual(2, $database->users[$uid1]['gold'], "Gold should decrease by 3");
assertEqual(900, (int)$database->villages[$wid1]['wood'], "Wood should be balanced to 900");
assertEqual(900, (int)$database->villages[$wid1]['clay'], "Clay should be balanced to 900");
assertEqual(900, (int)$database->villages[$wid1]['iron'], "Iron should be balanced to 900");
assertEqual(900, (int)$database->villages[$wid1]['crop'], "Crop should be balanced to 900");

// 5. Test tryNpcTrade when bot has 1 Gold and 100 Hero Silver (needs 2 Gold = 50 Silver)
$uid2 = 102;
$wid2 = 202;
$database->users[$uid2] = ['gold' => 1];
$database->heroes[$uid2] = ['heroid' => 2, 'silver' => 100];
$database->fdata[$wid2] = ['f27' => 2, 'f27t' => 17, 'f99t' => 0];
$database->villages[$wid2] = ['wood' => 1500, 'clay' => 100, 'iron' => 100, 'crop' => 300, 'maxstore' => 3200, 'maxcrop' => 3200];

$bot2 = ['uid' => $uid2, 'wref' => $wid2];
$log2 = BotAI::tryNpcTrade($bot2, [400, 400, 400, 200], 'Build Main Building lvl 5');
assertTrue($log2 !== null && strpos($log2, 'exchanged 50 Silver -> +2 Gold') !== false, "Bot with < 3 gold should exchange hero silver to gold first");
assertEqual(0, $database->users[$uid2]['gold'], "Gold should be 1 + 2 - 3 = 0");
assertEqual(50, $database->heroes[$uid2]['silver'], "Hero silver should decrease by 50 (100 -> 50)");
assertTrue($bot2['clay'] >= 400 && $bot2['iron'] >= 400, "Resources should be rebalanced to cover target cost");

// 6. Test tryNpcTrade when bot has 0 Gold and insufficient Hero Silver (40 < 75)
$uid3 = 103;
$wid3 = 203;
$database->users[$uid3] = ['gold' => 0];
$database->heroes[$uid3] = ['heroid' => 3, 'silver' => 40];
$database->fdata[$wid3] = ['f27' => 1, 'f27t' => 17, 'f99t' => 0];
$database->villages[$wid3] = ['wood' => 2800, 'clay' => 100, 'iron' => 100, 'crop' => 200, 'maxstore' => 3200, 'maxcrop' => 3200];

$bot3 = ['uid' => $uid3, 'wref' => $wid3];
$log3 = BotAI::tryNpcTrade($bot3, null, 'balance');
assertEqual(null, $log3, "Bot without enough gold or silver must not perform NPC trade");
assertEqual(0, $database->users[$uid3]['gold'], "Gold must remain unchanged");
assertEqual(40, $database->heroes[$uid3]['silver'], "Silver must remain unchanged");
assertEqual(2800, $database->villages[$wid3]['wood'], "Resources must remain unchanged");

// 7. Test WW village (f99t == 40) and missing Marketplace (f27 == 0) are blocked
$database->users[$uid1]['gold'] = 10;
$database->fdata[$wid1] = ['f27' => 1, 'f27t' => 17, 'f99t' => 40];
$database->villages[$wid1] = ['wood' => 2800, 'clay' => 100, 'iron' => 100, 'crop' => 200, 'maxstore' => 3200, 'maxcrop' => 3200];
assertEqual(null, BotAI::tryNpcTrade($bot1, null, 'balance'), "WW village must not allow NPC trade");

$database->fdata[$wid1] = ['f27' => 0, 'f27t' => 0, 'f99t' => 0];
assertEqual(null, BotAI::tryNpcTrade($bot1, null, 'balance'), "Village without Marketplace must not allow NPC trade");

echo "=== ALL BOT NPC TRADE & SILVER-TO-GOLD TESTS PASSED! ===\n";
