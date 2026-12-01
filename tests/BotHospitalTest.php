<?php

#################################################################################
##  Filename       : tests/BotHospitalTest.php                                 ##
##  Type           : Unit Test for BotAI Hospital Construction & Healing       ##
#################################################################################

require_once dirname(__DIR__) . '/autoloader.php';
require_once dirname(__DIR__) . '/GameEngine/config.php';
require_once dirname(__DIR__) . '/GameEngine/BotAI.php';
require_once dirname(__DIR__) . '/GameEngine/Data/buidata.php';
require_once dirname(__DIR__) . '/GameEngine/Data/unitdata.php';

function assertTrue($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message" . PHP_EOL);
        exit(1);
    }
}

function assertEqual($expected, $actual, $message) {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: $message (Expected: " . var_export($expected, true) . ", got: " . var_export($actual, true) . ")" . PHP_EOL);
        exit(1);
    }
}

echo "=== Running BotHospitalTest ===" . PHP_EOL;

class MockHospitalDatabase {
    public array $fdata = [];
    public array $vdata = [];
    public array $units = [];
    public array $hospital = [];
    public array $healing = [];
    public array $bdata = [];
    public array $config = [];

    public function escape($str) {
        return addslashes((string)$str);
    }

    public function getResourceLevel($wid, $use_cache = true) {
        return $this->fdata[$wid] ?? null;
    }

    public function getFieldLevelInVillage($wid, $gid, $use_cache = true) {
        $f = $this->fdata[$wid] ?? [];
        $max = 0;
        for ($i = 19; $i <= 40; $i++) {
            if ((int)($f['f' . $i . 't'] ?? 0) === (int)$gid) {
                $max = max($max, (int)($f['f' . $i] ?? 0));
            }
        }
        return $max;
    }

    public function getVillageFields($wid, $fields, $use_cache = true) {
        return $this->vdata[$wid] ?? null;
    }

    public function updateResField($wid) {
        return true;
    }

    public function modifyResource($wid, $w, $c, $i, $cr, $mode) {
        if (!isset($this->vdata[$wid])) return false;
        if ($mode == 0) {
            if ($this->vdata[$wid]['wood'] < $w || $this->vdata[$wid]['clay'] < $c || $this->vdata[$wid]['iron'] < $i || $this->vdata[$wid]['crop'] < $cr) {
                return false;
            }
            $this->vdata[$wid]['wood'] -= $w;
            $this->vdata[$wid]['clay'] -= $c;
            $this->vdata[$wid]['iron'] -= $i;
            $this->vdata[$wid]['crop'] -= $cr;
        }
        return true;
    }

    public function addBuilding($wid, $slot, $type, $loop, $timestamp, $master, $level) {
        $this->bdata[] = [
            'id' => count($this->bdata) + 1,
            'wid' => $wid,
            'field' => $slot,
            'type' => $type,
            'level' => $level,
            'timestamp' => $timestamp,
            'loopcon' => $loop,
        ];
    }

    public function getBuildingTime($slot, $type, $plus, $wid, $fdata) {
        return 60;
    }

    public function getWounded($vid) {
        return $this->hospital[$vid] ?? null;
    }

    public function deductWounded($vid, $unit, $amt) {
        if (!isset($this->hospital[$vid])) return false;
        $key = 'u' . (int)$unit;
        $cur = (int)($this->hospital[$vid][$key] ?? 0);
        $this->hospital[$vid][$key] = max(0, $cur - (int)$amt);
        return true;
    }

    public function getHealing($vid) {
        return array_values(array_filter($this->healing, function($row) use ($vid) {
            return (int)$row['vref'] === (int)$vid;
        }));
    }

    public function healUnit($vid, $unit, $amt, $each) {
        $this->healing[] = [
            'id' => count($this->healing) + 1,
            'vref' => (int)$vid,
            'unit' => (int)$unit,
            'amt' => (int)$amt,
            'eachtime' => (int)$each,
        ];
        return true;
    }

    public function query_return($sql) {
        if (stripos($sql, 'SHOW TABLES LIKE') !== false) {
            return [];
        }
        if (stripos($sql, 'FROM ' . TB_PREFIX . 'bdata') !== false) {
            return $this->bdata;
        }
        if (stripos($sql, 'FROM ' . TB_PREFIX . 'units') !== false) {
            if (preg_match('/vref\s*=\s*(\d+)/', $sql, $m)) {
                $wid = (int)$m[1];
                return isset($this->units[$wid]) ? [$this->units[$wid]] : [];
            }
            return [];
        }
        if (stripos($sql, 'FROM ' . TB_PREFIX . 'movement') !== false) {
            return [['marching' => 0]];
        }
        if (stripos($sql, 'FROM ' . TB_PREFIX . 'training') !== false) {
            return [['queued' => 0]];
        }
        if (stripos($sql, 'FROM ' . TB_PREFIX . 'bot_conquest_orders') !== false) {
            return [];
        }
        return [];
    }

    public function query($sql) {
        return true;
    }
}

global $database;
$database = new MockHospitalDatabase();
BotAI::resetRuntimeConfig();

// 1. Test getHospitalGid per tribe
assertEqual(46, BotAI::getHospitalGid(1), 'Roman uses Hospital (46)');
assertEqual(46, BotAI::getHospitalGid(10), 'Nusantara uses Hospital (46)');
assertEqual(48, BotAI::getHospitalGid(8), 'Tribe 8 uses Big Hospital (48)');
assertEqual(48, BotAI::getHospitalGid(9), 'Tribe 9 uses Big Hospital (48)');
echo "[PASS] getHospitalGid returns 46 for standard/Nusantara tribes and 48 for tribes 8 & 9\n";

// 2. Test processBuild constructs Hospital when prerequisites (MB >= 10, Academy >= 15) are met
$wid = 9001;
$matureTime = time() - (30 * 86400); // 30 days old
$baseFdata = [
    'f26' => 10, 'f26t' => 15, // MB 10
    'f25' => 10, 'f25t' => 10, // WH 10
    'f28' => 10, 'f28t' => 11, // GR 10
    'f39' => 10, 'f39t' => 16, // RP 10
    'f21' => 10, 'f21t' => 19, // Barracks 10
    'f40' => 10, 'f40t' => 31, // Wall 10
    'f31' => 5,  'f31t' => 23, // Cranny 5
    'f22' => 15, 'f22t' => 22, // Academy 15
    'f27' => 5,  'f27t' => 17, // MP 5
    'f20' => 5,  'f20t' => 20, // Stable 5
    'f23' => 5,  'f23t' => 21, // Workshop 5
    'f30' => 5,  'f30t' => 25, // Residence 5
    'f29' => 5,  'f29t' => 8,  // Grain Mill 5
    'f36' => 5,  'f36t' => 12, // Blacksmith 5
    'f24' => 5,  'f24t' => 24, // Town Hall 5
    'f33' => 5,  'f33t' => 5,  // Sawmill 5
    'f34' => 5,  'f34t' => 6,  // Brickyard 5
    'f35' => 5,  'f35t' => 7,  // Iron Foundry 5
    'f32' => 5,  'f32t' => 9,  // Bakery 5
    'f37' => 5,  'f37t' => 27, // Treasury 5
    'f19' => 0,  'f19t' => 0,  // Slot 19 free
];
for ($i = 1; $i <= 18; $i++) {
    $baseFdata['f' . $i] = 10;
    $baseFdata['f' . $i . 't'] = (($i - 1) % 4) + 1;
}
$database->fdata[$wid] = $baseFdata;
$database->vdata[$wid] = ['wood' => 20000, 'clay' => 20000, 'iron' => 20000, 'crop' => 20000];

$bot = [
    'uid' => 50,
    'username' => 'Bot_HospTest',
    'tribe' => 1,
    'wref' => $wid,
    'pop' => 450,
    'wood' => 20000, 'clay' => 20000, 'iron' => 20000, 'crop' => 20000,
    'regtime' => $matureTime,
    'created' => $matureTime,
];
$buildLog = BotAI::processBuild($bot);
assertTrue($buildLog !== null && strpos($buildLog, 'Hospital') !== false, "processBuild should construct Hospital (got: " . var_export($buildLog, true) . ")");
assertEqual(1, count($database->bdata), 'One building job queued');
assertEqual(46, (int)$database->bdata[0]['type'], 'Queued building is Hospital (GID 46)');
assertEqual(19, (int)$database->bdata[0]['field'], 'Queued building is on slot 19');
echo "[PASS] processBuild constructs Hospital (GID 46) on slot 19 when MB >= 10 and Academy >= 15\n";

// 3. Test processHospital returns null when no hospital
$resNoHosp = BotAI::processHospital($bot);
assertEqual(null, $resNoHosp, 'processHospital returns null when village has no Hospital');
echo "[PASS] processHospital returns null without Hospital\n";

// 4. Test processHospital heals highest-value wounded troops at 50% cost
$database->fdata[$wid]['f19'] = 5;
$database->fdata[$wid]['f19t'] = 46;
$database->units[$wid] = ['u1' => 10, 'u2' => 5, 'u3' => 0, 'u4' => 0, 'u5' => 0, 'u6' => 0, 'u7' => 0, 'u8' => 0, 'u9' => 0, 'u10' => 0];
$database->hospital[$wid] = ['vref' => $wid, 'u1' => 10, 'u6' => 10]; // u1 (Legionnaire, cheap) and u6 (Equites Caesaris, expensive)
$database->vdata[$wid] = ['wood' => 5000, 'clay' => 5000, 'iron' => 5000, 'crop' => 5000];

$healLog = BotAI::processHospital($bot);
assertTrue($healLog !== null && strpos($healLog, 'Healing queued in Hospital') !== false, "processHospital should queue healing (got: " . var_export($healLog, true) . ")");
assertTrue(count($database->healing) >= 1, 'Healing queue should have at least 1 entry');
assertEqual(6, (int)$database->healing[0]['unit'], 'Highest-value unit (u6 Equites Caesaris) should be healed first');
assertTrue((int)$database->hospital[$wid]['u6'] < 10, 'Wounded u6 count should be deducted');
assertTrue($database->vdata[$wid]['wood'] < 5000, 'Resources should be deducted');
echo "[PASS] processHospital heals highest-value wounded units first at 50% cost\n";

// 5. Test processHospital discards lowest-value wounded when army is at cap and hospital >= 90% full
$wid2 = 9002;
$database->fdata[$wid2] = $baseFdata;
$database->fdata[$wid2]['f19'] = 1; // Hospital lvl 1 -> capacity 30
$database->fdata[$wid2]['f19t'] = 46;
$database->units[$wid2] = ['u1' => 500, 'u2' => 0, 'u3' => 0, 'u4' => 0, 'u5' => 0, 'u6' => 0, 'u7' => 0, 'u8' => 0, 'u9' => 0, 'u10' => 0];
$database->hospital[$wid2] = ['vref' => $wid2, 'u1' => 20, 'u6' => 8]; // 28/30 = 93% full
$database->vdata[$wid2] = ['wood' => 5000, 'clay' => 5000, 'iron' => 5000, 'crop' => 5000];
$bot2 = [
    'uid' => 51,
    'username' => 'Bot_HospFull',
    'tribe' => 1,
    'wref' => $wid2,
    'pop' => 200, // maxTroops ~ 250, atHomeTotal = 500 -> headroom <= 0
    'wood' => 5000, 'clay' => 5000, 'iron' => 5000, 'crop' => 5000,
    'regtime' => $matureTime,
    'created' => $matureTime,
];
$discardLog = BotAI::processHospital($bot2);
assertTrue($discardLog !== null && strpos($discardLog, 'Discarded') !== false, "processHospital should discard low-value wounded when full at army cap (got: " . var_export($discardLog, true) . ")");
assertTrue((int)$database->hospital[$wid2]['u1'] < 20, 'Lowest-value wounded unit (u1) should be discarded');
assertEqual(8, (int)$database->hospital[$wid2]['u6'], 'Higher-value wounded unit (u6) should be preserved');
echo "[PASS] processHospital discards lowest-value wounded units when full at army cap\n";

echo PHP_EOL . "✅ ALL BOT HOSPITAL TESTS PASSED!" . PHP_EOL;
