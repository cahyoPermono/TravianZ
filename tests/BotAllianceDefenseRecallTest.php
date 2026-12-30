<?php

#################################################################################
##  Filename       : BotAllianceDefenseRecallTest.php                          ##
##  Type           : Unit Test for BotAI Smart Alliance Defense Recall         ##
#################################################################################

if (!defined('TB_PREFIX')) define('TB_PREFIX', 's1_');
if (!defined('INCREASE_SPEED')) define('INCREASE_SPEED', 1);
if (!defined('WORLD_MAX')) define('WORLD_MAX', 400);

require_once dirname(__DIR__) . '/GameEngine/BotAI.php';

function assertTrue($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

function assertEqual($expected, $actual, $message) {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: $message (Expected: " . var_export($expected, true) . ", got: " . var_export($actual, true) . ")\n");
        exit(1);
    }
}

class MockDatabaseRecall {
    public $enforcements = [];
    public $incomingCounts = [];
    public $netCrops = [];
    public $addedAttacks = [];
    public $addedMovements = [];
    public $deletedEnforcements = [];

    public function getCoor($wid) {
        return ['x' => ($wid === 101 ? 10 : 15), 'y' => ($wid === 101 ? 20 : 25)];
    }

    public function getCropProdstarv($wref) {
        return $this->netCrops[$wref] ?? 100;
    }

    public function query_return($sql) {
        if (strpos($sql, "FROM " . TB_PREFIX . "enforcement e") !== false) {
            return $this->enforcements;
        }
        if (strpos($sql, "incoming_cnt") !== false) {
            foreach ($this->incomingCounts as $wref => $cnt) {
                if (strpos($sql, "m.`to` = $wref") !== false) {
                    return [['incoming_cnt' => $cnt]];
                }
            }
            return [['incoming_cnt' => 0]];
        }
        return [];
    }

    public function query($sql) {
        if (preg_match('/DELETE FROM .*enforcement WHERE id = (\d+)/', $sql, $m)) {
            $this->deletedEnforcements[] = (int)$m[1];
        }
        return true;
    }

    public function addAttack($vid, $t1, $t2, $t3, $t4, $t5, $t6, $t7, $t8, $t9, $t10, $t11, $type, $ctar1, $ctar2, $spy) {
        $id = count($this->addedAttacks) + 1;
        $this->addedAttacks[] = [
            'id' => $id,
            'vid' => $vid,
            'troops' => [$t1, $t2, $t3, $t4, $t5, $t6, $t7, $t8, $t9, $t10],
            'hero' => $t11,
            'type' => $type
        ];
        return $id;
    }

    public function addMovement($type, $from, $to, $ref, $starttime, $endtime) {
        $this->addedMovements[] = [
            'type' => $type,
            'from' => $from,
            'to' => $to,
            'ref' => $ref,
            'starttime' => $starttime,
            'endtime' => $endtime
        ];
        return 1;
    }
}

$bot = [
    'uid' => 12,
    'username' => 'Bot_Helper',
    'tribe' => 1,
    'wref' => 101,
    'pop' => 200,
    'alliance' => 5
];

global $database;

// Test 1: Negative stored crop + no incoming attack -> RECALL
$database = new MockDatabaseRecall();
$database->enforcements = [[
    'id' => 1, 'vref' => 202, 'from' => 101, 'ally_uid' => 55,
    'ally_username' => 'Teman_A', 'vname' => 'Desa Minus', 'crop' => -50, 'pop' => 300,
    'u1' => 10, 'u2' => 25, 'u3' => 0, 'u4' => 0, 'u5' => 0,
    'u6' => 0, 'u7' => 0, 'u8' => 0, 'u9' => 0, 'u10' => 0, 'hero' => 1
]];
$database->incomingCounts = [202 => 0];
$res = BotAI::processAllianceDefenseRecall($bot);
assertTrue($res !== null && strpos($res, 'Recall 36 pasukan') !== false, "Should recall when stored crop is negative and attack ended");
assertEqual(1, count($database->addedMovements), "Should create 1 return movement");
assertEqual(4, $database->addedMovements[0]['type'], "Movement sort_type must be 4 (return)");
assertEqual(202, $database->addedMovements[0]['from'], "Return movement from ally village 202");
assertEqual(101, $database->addedMovements[0]['to'], "Return movement to bot village 101");
assertEqual([1], $database->deletedEnforcements, "Should delete enforcement row 1");

// Test 2: Negative crop + STILL under attack -> DO NOT RECALL
$database = new MockDatabaseRecall();
$database->enforcements = [[
    'id' => 2, 'vref' => 203, 'from' => 101, 'ally_uid' => 55,
    'ally_username' => 'Teman_B', 'vname' => 'Desa Diserang', 'crop' => -50, 'pop' => 300,
    'u1' => 0, 'u2' => 20, 'u3' => 0, 'u4' => 0, 'u5' => 0,
    'u6' => 0, 'u7' => 0, 'u8' => 0, 'u9' => 0, 'u10' => 0, 'hero' => 0
]];
$database->incomingCounts = [203 => 1];
$res = BotAI::processAllianceDefenseRecall($bot);
assertEqual(null, $res, "Should NOT recall while attack is still incoming");
assertEqual(0, count($database->addedMovements), "No return movement while under attack");
assertEqual([], $database->deletedEnforcements, "Enforcement must remain while under attack");

// Test 3: Positive crop + no incoming attack -> DO NOT RECALL (leave there)
$database = new MockDatabaseRecall();
$database->enforcements = [[
    'id' => 3, 'vref' => 204, 'from' => 101, 'ally_uid' => 55,
    'ally_username' => 'Teman_C', 'vname' => 'Desa Aman', 'crop' => 500, 'pop' => 300,
    'u1' => 0, 'u2' => 20, 'u3' => 0, 'u4' => 0, 'u5' => 0,
    'u6' => 0, 'u7' => 0, 'u8' => 0, 'u9' => 0, 'u10' => 0, 'hero' => 0
]];
$database->incomingCounts = [204 => 0];
$database->netCrops = [204 => 120];
$res = BotAI::processAllianceDefenseRecall($bot);
assertEqual(null, $res, "Should leave defense when crop is positive");
assertEqual([], $database->deletedEnforcements, "Enforcement must remain when crop is positive");

// Test 4: Positive stored crop but negative net crop production + no incoming attack -> RECALL
$database = new MockDatabaseRecall();
$database->enforcements = [[
    'id' => 4, 'vref' => 205, 'from' => 101, 'ally_uid' => 55,
    'ally_username' => 'Teman_D', 'vname' => 'Desa Minus Prod', 'crop' => 20, 'pop' => 300,
    'u1' => 0, 'u2' => 15, 'u3' => 0, 'u4' => 0, 'u5' => 0,
    'u6' => 0, 'u7' => 0, 'u8' => 0, 'u9' => 0, 'u10' => 0, 'hero' => 0
]];
$database->incomingCounts = [205 => 0];
$database->netCrops = [205 => -80];
$res = BotAI::processAllianceDefenseRecall($bot);
assertTrue($res !== null && strpos($res, 'prod: -80/jam') !== false, "Should recall when net crop production is negative and attack ended");
assertEqual([4], $database->deletedEnforcements, "Should delete enforcement row 4");

// Test 5: Real TravianZ gross crop + upkeep (Black_Steppe scenario: gross +129, pop 200, troop upkeep 973 => net -1044)
class MockTechnologyRecall {
    public $upkeeps = [];
    public function getAllUnits($wref, $inVillageOnly = false, $mode = 0, $useCache = true) {
        return ['wref' => $wref];
    }
    public function getUpkeep($unitArrays, $type = 0, $vid = 0) {
        return $this->upkeeps[$vid] ?? 0;
    }
}

global $technology;
$database = new MockDatabaseRecall();
$technology = new MockTechnologyRecall();
$database->enforcements = [[
    'id' => 5, 'vref' => 206, 'from' => 101, 'ally_uid' => 55,
    'ally_username' => 'Uldin', 'vname' => 'Black_Steppe', 'crop' => 0, 'pop' => 200, 'starv' => 0,
    'u1' => 50, 'u2' => 0, 'u3' => 0, 'u4' => 0, 'u5' => 0,
    'u6' => 0, 'u7' => 0, 'u8' => 0, 'u9' => 0, 'u10' => 0, 'hero' => 0
]];
$database->incomingCounts = [206 => 0];
$database->netCrops = [206 => 129]; // getCropProdstarv returns GROSS positive crop!
$technology->upkeeps = [206 => 973]; // pop (200) + upkeep (973) = 1173 => net -1044
$res = BotAI::processAllianceDefenseRecall($bot);
assertTrue($res !== null && strpos($res, 'Recall 50 pasukan') !== false, "Should recall when gross crop (129) minus upkeep (1173) is negative (-1044)");
assertTrue(strpos($res, 'prod: -1044/jam') !== false, "Log message should report net crop deficit (-1044/jam)");
assertEqual([5], $database->deletedEnforcements, "Should delete enforcement row 5");

// Test 6: Positive gross crop covers pop + troop upkeep -> DO NOT RECALL
$database = new MockDatabaseRecall();
$technology = new MockTechnologyRecall();
$database->enforcements = [[
    'id' => 6, 'vref' => 207, 'from' => 101, 'ally_uid' => 55,
    'ally_username' => 'Teman_E', 'vname' => 'Desa Surplus', 'crop' => 100, 'pop' => 50, 'starv' => 0,
    'u1' => 10, 'u2' => 0, 'u3' => 0, 'u4' => 0, 'u5' => 0,
    'u6' => 0, 'u7' => 0, 'u8' => 0, 'u9' => 0, 'u10' => 0, 'hero' => 0
]];
$database->incomingCounts = [207 => 0];
$database->netCrops = [207 => 129];
$technology->upkeeps = [207 => 50]; // 129 - (50 + 50) = +29
$res = BotAI::processAllianceDefenseRecall($bot);
assertEqual(null, $res, "Should NOT recall when gross crop covers pop + troop upkeep");
assertEqual([], $database->deletedEnforcements, "Enforcement must remain when net crop is positive");

// Test 7: Fallback using vdata.starv when $technology is unavailable
$technology = null;
$database = new MockDatabaseRecall();
$database->enforcements = [[
    'id' => 7, 'vref' => 208, 'from' => 101, 'ally_uid' => 55,
    'ally_username' => 'Teman_F', 'vname' => 'Desa Starving', 'crop' => 0, 'pop' => 200, 'starv' => 1173,
    'u1' => 12, 'u2' => 0, 'u3' => 0, 'u4' => 0, 'u5' => 0,
    'u6' => 0, 'u7' => 0, 'u8' => 0, 'u9' => 0, 'u10' => 0, 'hero' => 0
]];
$database->incomingCounts = [208 => 0];
$database->netCrops = [208 => 129];
$res = BotAI::processAllianceDefenseRecall($bot);
assertTrue($res !== null && strpos($res, 'prod: -1044/jam') !== false, "Should recall via starv fallback when gross crop < starv");
assertEqual([7], $database->deletedEnforcements, "Should delete enforcement row 7");

echo "PASS BotAllianceDefenseRecallTest passed successfully!\n";
