<?php
/**
 * Unit tests for BotAI::processHero() player-parity revival (resources & time).
 */

define('TB_PREFIX', 's1_');
define('SPEED', 10);
define('HERO_MANSION_REVIVE_DISCOUNT', 0.025);

class MockHeroReviveDatabase {
    public $heroes = [];
    public $villages = [];
    public $fdata = [];
    public $units = [];
    public $users = [];

    public function query_return($sql) {
        if (preg_match('/FROM s1_hero WHERE uid = (\d+)/', $sql, $m)) {
            $uid = (int)$m[1];
            return isset($this->heroes[$uid]) ? [$this->heroes[$uid]] : [];
        }
        if (preg_match('/FROM s1_units WHERE vref = (\d+)/', $sql, $m)) {
            $wid = (int)$m[1];
            return isset($this->units[$wid]) ? [$this->units[$wid]] : [];
        }
        if (preg_match('/FROM s1_users WHERE id = (\d+)/', $sql, $m)) {
            $uid = (int)$m[1];
            return isset($this->users[$uid]) ? [$this->users[$uid]] : [];
        }
        if (preg_match('/FROM `s1_bot_config`/', $sql)) {
            return [];
        }
        return [];
    }

    public function query($sql) {
        if (preg_match('/UPDATE s1_hero SET dead = 1, inrevive = 0, health = 0 WHERE uid = (\d+)/', $sql, $m)) {
            $uid = (int)$m[1];
            if (isset($this->heroes[$uid])) {
                $this->heroes[$uid]['dead'] = 1;
                $this->heroes[$uid]['inrevive'] = 0;
                $this->heroes[$uid]['health'] = 0;
            }
            return true;
        }
        if (preg_match('/UPDATE s1_hero SET inrevive = 1, trainingtime = (\d+), wref = (\d+) WHERE uid = (\d+)/', $sql, $m)) {
            $uid = (int)$m[3];
            if (isset($this->heroes[$uid])) {
                $this->heroes[$uid]['inrevive'] = 1;
                $this->heroes[$uid]['trainingtime'] = (int)$m[1];
                $this->heroes[$uid]['wref'] = (int)$m[2];
            }
            return true;
        }
        if (preg_match('/UPDATE s1_hero SET dead = 0, inrevive = 0, health = 100, lastupdate = (\d+) WHERE uid = (\d+)/', $sql, $m)) {
            $uid = (int)$m[2];
            if (isset($this->heroes[$uid])) {
                $this->heroes[$uid]['dead'] = 0;
                $this->heroes[$uid]['inrevive'] = 0;
                $this->heroes[$uid]['health'] = 100;
            }
            return true;
        }
        if (preg_match('/UPDATE s1_units SET hero = (\d+) WHERE vref = (\d+)/', $sql, $m)) {
            $wid = (int)$m[2];
            $this->units[$wid]['hero'] = (int)$m[1];
            return true;
        }
        return true;
    }

    public function getResourceLevel($wid, $useCache = true) {
        return $this->fdata[$wid] ?? [];
    }

    public function getVillageFields($wid, $fields, $useCache = true) {
        return $this->villages[$wid] ?? null;
    }

    public function getArtifactsValueInfluence($uid, $wid, $type, $value) {
        return $value;
    }

    public function modifyResource($wid, $wood, $clay, $iron, $crop, $mode = 0) {
        if (!isset($this->villages[$wid])) {
            return false;
        }
        if ($mode == 0) {
            if (
                $this->villages[$wid]['wood'] < $wood ||
                $this->villages[$wid]['clay'] < $clay ||
                $this->villages[$wid]['iron'] < $iron ||
                $this->villages[$wid]['crop'] < $crop
            ) {
                return false;
            }
            $this->villages[$wid]['wood'] -= $wood;
            $this->villages[$wid]['clay'] -= $clay;
            $this->villages[$wid]['iron'] -= $iron;
            $this->villages[$wid]['crop'] -= $crop;
        }
        return true;
    }
}

require_once __DIR__ . '/../GameEngine/BotAI.php';

function assertSameVal($expected, $actual, $msg) {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: $msg | Expected: " . var_export($expected, true) . ", Got: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

$database = new MockHeroReviveDatabase();

// Setup village 100 with Hero's Mansion level 20 (slot 20 => f20t = 37, f20 = 20) -> 50% discount
$database->fdata[100] = ['f20t' => 37, 'f20' => 20];
$database->villages[100] = ['wood' => 100, 'clay' => 100, 'iron' => 100, 'crop' => 100, 'maxstore' => 8000, 'maxcrop' => 8000];
$database->units[100] = ['hero' => 0];
$database->users[10] = ['gold' => 0];
$database->heroes[10] = [
    'heroid' => 1,
    'unit' => 1,
    'level' => 0,
    'dead' => 1,
    'health' => 0,
    'inrevive' => 0,
    'trainingtime' => 0,
    'wref' => 100,
    'points' => 0,
    'attack' => 0,
    'defence' => 0,
    'attackbonus' => 0,
];

// 1. Check requirements calculation (unit 1, level 0: 240/200/300/60, base time 3200 / SPEED 10 = 320s, -50% mansion = 160s)
$req = BotAI::getHeroReviveRequirements(1, 0, 10, 100);
assertSameVal(240, $req['wood'], 'Unit 1 lvl 0 wood cost');
assertSameVal(200, $req['clay'], 'Unit 1 lvl 0 clay cost');
assertSameVal(300, $req['iron'], 'Unit 1 lvl 0 iron cost');
assertSameVal(60, $req['crop'], 'Unit 1 lvl 0 crop cost');
assertSameVal(160, $req['time'], 'Unit 1 lvl 0 time with SPEED=10 and Mansion 20');

$bot = ['uid' => 10, 'wref' => 100, 'tribe' => 1, 'username' => 'Bot1', 'wood' => 100, 'clay' => 100, 'iron' => 100, 'crop' => 100];

// 2. Insufficient resources -> should NOT start revive
$res1 = BotAI::processHero($bot);
assertSameVal(null, $res1, 'Should not revive when resources insufficient');
assertSameVal(0, $database->heroes[10]['inrevive'], 'inrevive remains 0 when resources insufficient');
assertSameVal(100, $database->villages[100]['wood'], 'wood untouched when insufficient');

// 3. Give enough resources -> should deduct exact resources and queue revive with calculated time
$database->villages[100] = ['wood' => 500, 'clay' => 500, 'iron' => 500, 'crop' => 500, 'maxstore' => 8000, 'maxcrop' => 8000];
$before = time();
$res2 = BotAI::processHero($bot);
$after = time();
assertSameVal(1, $database->heroes[10]['inrevive'], 'inrevive becomes 1 when resources sufficient');
assertSameVal(260, $database->villages[100]['wood'], 'wood deducted by 240');
assertSameVal(300, $database->villages[100]['clay'], 'clay deducted by 200');
assertSameVal(200, $database->villages[100]['iron'], 'iron deducted by 300');
assertSameVal(440, $database->villages[100]['crop'], 'crop deducted by 60');
if ($database->heroes[10]['trainingtime'] < $before + 160 || $database->heroes[10]['trainingtime'] > $after + 160) {
    fwrite(STDERR, "FAIL: trainingtime out of expected range\n");
    exit(1);
}

// 4. Complete revival once timer expires
$database->heroes[10]['trainingtime'] = time() - 1;
$res3 = BotAI::processHero($bot);
assertSameVal(0, $database->heroes[10]['dead'], 'dead becomes 0 after revive completes');
assertSameVal(0, $database->heroes[10]['inrevive'], 'inrevive becomes 0 after revive completes');
assertSameVal(100, $database->heroes[10]['health'], 'health becomes 100 after revive completes');
assertSameVal(1, $database->units[100]['hero'], 'units.hero becomes 1 after revive completes');

// 5. Desynced 0 HP hero without enough resources -> marked dead, NOT free-revived
$database->heroes[10]['dead'] = 0;
$database->heroes[10]['health'] = 0;
$database->heroes[10]['inrevive'] = 0;
$database->villages[100] = ['wood' => 10, 'clay' => 10, 'iron' => 10, 'crop' => 10, 'maxstore' => 8000, 'maxcrop' => 8000];
$res4 = BotAI::processHero($bot);
assertSameVal(1, $database->heroes[10]['dead'], '0 HP hero marked dead');
assertSameVal(0, $database->heroes[10]['inrevive'], '0 HP hero not revived for free');
assertSameVal(0, $database->units[100]['hero'], '0 HP hero removed from garrison');

echo "ALL TESTS PASSED!\n";
