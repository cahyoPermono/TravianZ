<?php

#################################################################################
##              -= YOU MAY NOT REMOVE OR CHANGE THIS NOTICE =-                 ##
## --------------------------------------------------------------------------- ##
##  Filename       : Technology.php                      	                   ##
##  Type           : Technology System Backend                                 ##
## --------------------------------------------------------------------------- ##
##  Developed by   : Dzoki           			                               ##
##  Refactored by  : Shadow & Ferywir									       ##
##  Thanks to      : ronix, InCube, Akakori, Elmar & Kirilloid                 ##
## --------------------------------------------------------------------------- ##
##  Contact        : cata7007@gmail.com                                        ##
##  Project        : TravianZ                                                  ##
##  URLs:          : https://travianz.org                                      ##
##  GitHub         : https://github.com/Shadowss/TravianZ                      ##
## --------------------------------------------------------------------------- ##
##  License        : TravianZ Project                                          ##
##  Copyright      : TravianZ (c) 2010-2026. All rights reserved.              ##
## --------------------------------------------------------------------------- ##
#################################################################################

global $autoprefix;

// even with autoloader created, we can't use it here yet, as it's not been created
// ... so, let's see where it is and include it
$autoloader_found = false;
// go max 5 levels up - we don't have folders that go deeper than that
for ($i = 0; $i < 5; $i++) {
    $autoprefix = str_repeat('../', $i);
    if (file_exists($autoprefix.'autoloader.php')) {
        $autoloader_found = true;
        include_once $autoprefix.'autoloader.php';
        break;
    }
}

if (!$autoloader_found) {
    die('Could not find autoloading class.');
}

// this is needed for installation, since the lang file would not be included yet
include_once($autoprefix."GameEngine/Lang/en.php");
@include_once __DIR__ . "/Data/unitdata.php";
@include_once __DIR__ . "/Data/buidata.php";

class Technology {

	public $unarray = [1 => U1, U2, U3, U4, U5, U6, U7, U8, U9, U10, U11, U12, U13, U14, U15, U16, U17, U18, U19, U20, U21, U22, U23, U24, U25, U26, U27, U28, U29, U30, U31, U32, U33, U34, U35, U36, U37, U38, U39, U40, U41, U42, U43, U44, U45, U46, U47, U48, U49, U50, U51, U52, U53, U54, U55, U56, U57, U58, U59, U60, U61, U62, U63, U64, U65, U66, U67, U68, U69, U70, U71, U72, U73, U74, U75, U76, U77, U78, U79, U80, U81, U82, U83, U84, U85, U86, U87, U88, U89, U90, 91 => U91, 92 => U92, 93 => U93, 94 => U94, 95 => U95, 96 => U96, 97 => U97, 98 => U98, 99 => U99, 100 => U100, 0 => U0];

	public function grabAcademyRes() {
		global $village;
		$holder = [];
		foreach($village->researching as $research) {
			if(substr($research['tech'], 0, 1) == "t") array_push($holder, $research);
		}
		return $holder;
	}

	public function getABUpgrades($type='a') {
		global $village;
		$holder = [];
		foreach($village->researching as $research) {
			if(substr($research['tech'], 0, 1) == $type) array_push($holder, $research);
		}
		return $holder;
	}

	public function isResearch($tech, $type) {
		global $village;
		
		if(count($village->researching) == 0) return false;			
		else
		{
		switch($type) {
			case 1: $string = "t"; break;
			case 2: $string = "a"; break;
			case 3: $string = "b"; break;
		}
		
		foreach($village->researching as $research) {
			if($research['tech'] == $string.$tech) return true;
		}
		
		return false;
		}
	}

	public function procTech($post) {
		if(isset($post['ft'])) {
			switch($post['ft']) {
				case "t1":
				$this->procTrain($post);
				break;
				case "t3":
				$this->procTrain($post,true);
				break;
				case "heal":
				$this->procHeal($post);
				break;
			}
		}
	}

	/**
	 * Vindecarea ranitilor din Spital (46) / Spitalul Mare (48).
	 * Cost: 50% din costul de antrenare al unitatii.
	 * Timp per unitate: unit_time x attri (1.0 -> 0.1351) / SPEED.
	 */
	private function procHeal($post) {
		global $building, $database, $village;
		global $bid46, $bid48;

		if(!empty($post['discard_all'])) {
			$this->procDiscardAllWounded();
			return;
		}
		if(isset($post['dunit'])) {
			$this->procDiscardWounded($post);
			return;
		}

		$unit = isset($post['hunit']) ? (int)$post['hunit'] : 0;
		$amt = isset($post['hamt'][$unit]) ? (int)$post['hamt'][$unit] : 0;
		if($unit < 1 || $unit > 100 || $amt <= 0) return;

		$hospital = $building->getTypeLevel(46);
		$bighospital = $building->getTypeLevel(48);
		if($hospital <= 0 && $bighospital <= 0) return;

		// doar raniti existenti in spitalul acestui sat
		$wounded = $database->getWounded($village->wid);
		$available = !empty($wounded) && isset($wounded['u'.$unit]) ? (int)$wounded['u'.$unit] : 0;
		if($available <= 0) return;
		if($amt > $available) $amt = $available;

		if(!isset($GLOBALS['u'.$unit])) {
			@include_once __DIR__ . '/Data/unitdata.php';
		}
		if(!isset($GLOBALS['u'.$unit])) return;
		$unitdata = $GLOBALS['u'.$unit];

		// cost: jumatate din costul de antrenare
		$wood = (int)ceil($unitdata['wood'] * $amt / 2);
		$clay = (int)ceil($unitdata['clay'] * $amt / 2);
		$iron = (int)ceil($unitdata['iron'] * $amt / 2);
		$crop = (int)ceil($unitdata['crop'] * $amt / 2);

		$attri = $bighospital > 0 ? $bid48[$bighospital]['attri'] : $bid46[$hospital]['attri'];
		$each = (int)round($unitdata['time'] * $attri / SPEED);
		if($each < 1) $each = 1;

		// nu vindeca gratis: modifyResource limiteaza la 0, deci verificam explicit stocul
		$have = [(int)$village->awood, (int)$village->aclay, (int)$village->airon, (int)$village->acrop];
		{
			if($have[0] < $wood || $have[1] < $clay || $have[2] < $iron || $have[3] < $crop) {
				// resurse insuficiente: reducem cantitatea la cat isi permite jucatorul
				$maxByRes = $amt;
				foreach([['wood', $wood], ['clay', $clay], ['iron', $iron], ['crop', $crop]] as $k => $pair) {
					if($pair[1] > 0) {
						$possible = (int)floor($have[$k] * $amt / $pair[1]);
						if($possible < $maxByRes) $maxByRes = $possible;
					}
				}
				$amt = $maxByRes;
				if($amt <= 0) return;
				$wood = (int)ceil($unitdata['wood'] * $amt / 2);
				$clay = (int)ceil($unitdata['clay'] * $amt / 2);
				$iron = (int)ceil($unitdata['iron'] * $amt / 2);
				$crop = (int)ceil($unitdata['crop'] * $amt / 2);
			}
		}

		if($database->modifyResource($village->wid, $wood, $clay, $iron, $crop, 0)) {
			$database->deductWounded($village->wid, $unit, $amt);
			$database->healUnit($village->wid, $unit, $amt, $each);
		}
	}

	/**
	 * Discard (dismiss) wounded troops from the Hospital (46) / Big Hospital (48)
	 * to free up capacity for newer wounded troops.
	 */
	private function procDiscardWounded($post) {
		global $building, $database, $village;

		$unit = isset($post['dunit']) ? (int)$post['dunit'] : 0;
		if($unit < 1 || $unit > 100) return;

		$hospital = $building->getTypeLevel(46);
		$bighospital = $building->getTypeLevel(48);
		if($hospital <= 0 && $bighospital <= 0) return;

		$wounded = $database->getWounded($village->wid);
		$available = !empty($wounded) && isset($wounded['u'.$unit]) ? (int)$wounded['u'.$unit] : 0;
		if($available <= 0) return;

		$amt = isset($post['hamt'][$unit]) ? (int)$post['hamt'][$unit] : 0;
		if($amt <= 0 || $amt > $available) {
			$amt = $available;
		}

		$database->deductWounded($village->wid, $unit, $amt);
	}

	/**
	 * Discard all wounded troops currently waiting in the Hospital (46) / Big Hospital (48).
	 */
	private function procDiscardAllWounded() {
		global $building, $database, $village;

		$hospital = $building->getTypeLevel(46);
		$bighospital = $building->getTypeLevel(48);
		if($hospital <= 0 && $bighospital <= 0) return;

		$wounded = $database->getWounded($village->wid);
		if(empty($wounded)) return;

		for($wi = 1; $wi <= 100; $wi++) {
			$avail = isset($wounded['u'.$wi]) ? (int)$wounded['u'.$wi] : 0;
			if($avail > 0) {
				$database->deductWounded($village->wid, $wi, $avail);
			}
		}
	}

	public function procTechno($get) {
		global $village;
		if(isset($get['a'])) {
			switch($village->resarray['f'.$get['id'].'t']) {
				case 22:
				$this->researchTech($get);
				break;
				case 13:
				$this->upgradeWeaponOrArmour($get, 'a');
				break;
				case 12:
				$this->upgradeWeaponOrArmour($get, 'b');
				break;
			}
		}
	}

	public function getTrainingList($type) {
		global $database, $village, $session;
		if (!empty($village->wid)) {
			// Auto-recalculate training queue if building level was upgraded
			$typeToBuilding = [1 => 19, 2 => 20, 3 => 21, 4 => 25, 5 => 29, 6 => 30, 7 => 49, 8 => 36];
			$buildingGid = $typeToBuilding[$type] ?? 0;
			$this->recalculateTrainingQueue($village->wid, $buildingGid);
		}
		$trainingarray = !empty($village->wid) ? $database->getTraining($village->wid) : [];
		$listarray = [];

		$ownerTribe = (int)($village->tribe ?? $session->tribe ?? 0);
		if ($ownerTribe === 0 && !empty($village->wid) && isset($database)) {
			$ownerTribe = (int)$database->getVillageField($village->wid, "tribe");
			if ($ownerTribe === 0) {
				$uid = $database->getVillageField($village->wid, "owner");
				$ownerTribe = (int)$database->getUserField($uid, "tribe", 0);
			}
		}

		$barracks = [1, 2, 3, 11, 12, 13, 14, 21, 22, 31, 32, 33, 34, 35, 36, 37, 38, 39, 40, 41, 42, 43, 44, 51, 52, 61, 62, 63, 71, 72, 73, 74, 81, 82, 83, 84, 91, 92, 93];
		$stables = [4, 5, 6, 15, 16, 23, 24, 25, 26, 35, 36, 45, 46, 53, 54, 55, 56, 64, 65, 66, 75, 76, 85, 86, 94, 95, 96];
		$workshop = [7, 8, 17, 18, 27, 28, 37, 38, 47, 48, 57, 58, 67, 68, 77, 78, 87, 88, 97, 98];
		$residence = [9, 10, 19, 20, 29, 30, 39, 40, 49, 50, 59, 60, 69, 70, 79, 80, 89, 90, 100];
		if ($ownerTribe !== 3) {
			$residence[] = 99;
		}
		// great buildings: offset +1000 (vechiul +60 intra in coliziune cu unitatile reale 51-90)
		$greatbarracks = array_map(function($u){ return $u + 1000; }, $barracks);
		$greatstables = array_map(function($u){ return $u + 1000; }, $stables);
		$greatworkshop = array_map(function($u){ return $u + 1000; }, $workshop);
		$trapper = ($ownerTribe === 3) ? [99] : [];
		
		$categories = [
			1 => [$barracks, 0, null],
			2 => [$stables, 0, null],
			3 => [$workshop, 0, null],
			4 => [$residence, 0, null],
			5 => [$greatbarracks, 1000, null],
			6 => [$greatstables, 1000, null],
			7 => [$greatworkshop, 1000, null],
			8 => [$trapper, 0, defined('U99_TRAP') ? U99_TRAP : 'Trap'],
		];
		
		if(count($trainingarray) > 0 && isset($categories[$type])) {
			[$units, $offset, $fallback] = $categories[$type];
			foreach($trainingarray as $train) {
				if(in_array($train['unit'], $units)) {
					$train['unit'] -= $offset;
					$train['name'] = ($type == 8 && defined('U99_TRAP')) ? U99_TRAP : $this->getUnitName($train['unit']);
					array_push($listarray, $train);
				}
			}
		}
		return $listarray;
	}

	public function getUnitList() {
		global $database, $village;
		
		$unitarray = func_num_args() == 1 ? $database->getUnit(func_get_arg(0)) : $village->unitall;
		$listArray = [];
		for($i = 1; $i < count($this->unarray); $i++) {
			$holder = [];
			if(!empty($unitarray['u'.$i]) && $unitarray['u'.$i] > 0 && !empty($unitarray['u'.$i])) {
				$holder['id'] = $i;
				$holder['name'] = $this->unarray[$i];
				$holder['amt'] = $unitarray['u'.$i];
				array_push($listArray, $holder);
			}
		}

		if($unitarray['hero'] > 0 && !empty($unitarray['hero'])) {
		    $holder['id'] = "hero";
		    $holder['name'] = $this->unarray[$i];
		    $holder['amt'] = $unitarray['hero'];
		    array_push($listArray, $holder);
		}
		return $listArray;
	}

	public function maxUnit($unit,$great=false) {
		$unitStr = "u" . $unit;
		global $village, $$unitStr, $database, $session, $building, $u99_trap, $u99_nusantara;
		
		$effectiveTribe = (!empty($village->tribe) && $village->tribe > 0) ? (int)$village->tribe : ((!empty($session->tribe) && $session->tribe > 0) ? (int)$session->tribe : 1);
		$isTrap = ($unit == 99 || $unitStr == "u99") && ($effectiveTribe == 3 || (isset($building) && $building->getTypeLevel(36) > 0));
		if (!isset($GLOBALS[$unitStr]) || !is_array($GLOBALS[$unitStr])) {
			@include_once __DIR__ . '/Data/unitdata.php';
		}
		$rawUnit = $GLOBALS[$unitStr] ?? ($$unitStr ?? null);
		$unitarray = ($unit == 99 || $unitStr == "u99") ? ($isTrap ? ($u99_trap ?? $rawUnit) : ($u99_nusantara ?? $rawUnit)) : $rawUnit;
		if (!is_array($unitarray)) return 0;
		$res = $database->getVillage($village->wid, 0, false);
		if($res['wood'] > $res['maxstore']) $res['wood'] = $res['maxstore'];
		if($res['clay'] > $res['maxstore']) $res['clay'] = $res['maxstore'];
		if($res['iron'] > $res['maxstore']) $res['iron'] = $res['maxstore'];
		if($res['crop'] > $res['maxcrop']) $res['crop'] = $res['maxcrop'];
			
		$woodcalc = floor($res['wood'] / ($unitarray['wood'] * ($great ? 3 : 1)));
		$claycalc = floor($res['clay'] / ($unitarray['clay'] * ($great ? 3 : 1)));
		$ironcalc = floor($res['iron'] / ($unitarray['iron'] * ($great ? 3 : 1)));
		
		if($res['crop'] > 0) $cropcalc = floor($res['crop'] / ($unitarray['crop'] * ($great ? 3 : 1)));
		else $cropcalc = 0;

		if(!$isTrap) $popcalc = floor($village->getProd("crop") / $unitarray['pop']);		
		else $popcalc = $village->getProd("crop");
	
		return min($woodcalc, $claycalc, $ironcalc, $cropcalc);
	}

	public function maxUnitPlus($unit,$great=false) {
		$unitStr = "u" . $unit;	
		global $village, $$unitStr, $database, $session, $building, $u99_trap, $u99_nusantara;
		
		$effectiveTribe = (!empty($village->tribe) && $village->tribe > 0) ? (int)$village->tribe : ((!empty($session->tribe) && $session->tribe > 0) ? (int)$session->tribe : 1);
		$isTrap = ($unit == 99 || $unitStr == "u99") && ($effectiveTribe == 3 || (isset($building) && $building->getTypeLevel(36) > 0));
		if (!isset($GLOBALS[$unitStr]) || !is_array($GLOBALS[$unitStr])) {
			@include_once __DIR__ . '/Data/unitdata.php';
		}
		$rawUnit = $GLOBALS[$unitStr] ?? ($$unitStr ?? null);
		$unitarray = ($unit == 99 || $unitStr == "u99") ? ($isTrap ? ($u99_trap ?? $rawUnit) : ($u99_nusantara ?? $rawUnit)) : $rawUnit;
		if (!is_array($unitarray)) return 0;
		$res = $database->getVillage($village->wid);
		$totalres = $res['wood'] + $res['clay'] + $res['iron'] + $res['crop'];
		$totalresunit = ($unitarray['wood'] * ($great ? 3 : 1)) + ($unitarray['clay'] * ($great ? 3 : 1)) + ($unitarray['iron'] * ($great ? 3 : 1)) + ($unitarray['crop'] * ($great ? 3 : 1));
		$max = round($totalres / $totalresunit);
		return $max;
	}

	/**
	 * Calculeaza numarul maxim de unitati ranite care pot fi vindecate
	 * in functie de resursele curente si numarul de raniti disponibili.
	 * Costul de vindecare: 50% din costul de antrenare (rotunjit prin ceil() per total $amt).
	 *
	 * @param int $unit ID-ul unitatii (1..100)
	 * @param bool $cappedAtWounded Daca rezultatul trebuie limitat la numarul de raniti disponibili
	 * @param int|null $woundedAmt Numarul de raniti (daca este deja cunoscut, pentru a evita interogari DB repetate)
	 * @return int
	 */
	public function maxHeal($unit, $cappedAtWounded = true, $woundedAmt = null) {
		$unit = (int)$unit;
		if ($unit < 1 || $unit > 100) return 0;
		$unitStr = "u" . $unit;
		global $village, $database;

		if (!isset($GLOBALS[$unitStr]) || !is_array($GLOBALS[$unitStr])) {
			@include_once __DIR__ . '/Data/unitdata.php';
		}
		$unitarray = $GLOBALS[$unitStr] ?? null;
		if (!is_array($unitarray)) return 0;

		if (isset($village->awood) && isset($village->aclay) && isset($village->airon) && isset($village->acrop)) {
			$wood = (int)$village->awood;
			$clay = (int)$village->aclay;
			$iron = (int)$village->airon;
			$crop = (int)$village->acrop;
		} elseif (isset($database) && isset($village->wid)) {
			$res = $database->getVillage($village->wid, 0, false);
			$maxstore = (int)($res['maxstore'] ?? 0);
			$maxcrop = (int)($res['maxcrop'] ?? 0);
			$wood = min((int)($res['wood'] ?? 0), $maxstore > 0 ? $maxstore : PHP_INT_MAX);
			$clay = min((int)($res['clay'] ?? 0), $maxstore > 0 ? $maxstore : PHP_INT_MAX);
			$iron = min((int)($res['iron'] ?? 0), $maxstore > 0 ? $maxstore : PHP_INT_MAX);
			$crop = min((int)($res['crop'] ?? 0), $maxcrop > 0 ? $maxcrop : PHP_INT_MAX);
		} else {
			$wood = $clay = $iron = $crop = 0;
		}

		$resHave = [
			'wood' => max(0, $wood),
			'clay' => max(0, $clay),
			'iron' => max(0, $iron),
			'crop' => max(0, $crop),
		];

		$possible = [];
		foreach (['wood', 'clay', 'iron', 'crop'] as $r) {
			$cost = (int)($unitarray[$r] ?? 0);
			if ($cost > 0) {
				$val = $resHave[$r];
				$possible[] = (int)floor(($val * 2) / $cost);
			}
		}

		$maxAfford = !empty($possible) ? min($possible) : 0;
		if ($maxAfford < 0) $maxAfford = 0;

		if ($cappedAtWounded) {
			if ($woundedAmt !== null) {
				$avail = max(0, (int)$woundedAmt);
			} elseif (isset($database) && isset($village->wid)) {
				$wounded = $database->getWounded($village->wid);
				$avail = max(0, (int)($wounded['u'.$unit] ?? 0));
			} else {
				$avail = 0;
			}
			return min($maxAfford, $avail);
		}

		return $maxAfford;
	}

	/**
	 * Sum the u1..u50 troops (and optionally the hero) of every source row into $ownunit.
	 */
	private function addUnits(&$ownunit, $sources, $includeHero = true) {
		foreach($sources as $src){
			for($i = 1; $i <= 100; $i++){
				$ownunit['u' . $i] += $src['u' . $i];
			}
			if($includeHero) $ownunit['hero'] += $src['hero'];
		}
	}

	public function getUnits() {
		global $database, $village;

		if(func_num_args() == 1) $base = func_get_arg(0);

		$ownunit = func_num_args() == 2 ? func_get_arg(0) : $database->getUnit($base);
		$enforcementarray = func_num_args() == 2 ? func_get_arg(1) : $database->getEnforceVillage($base, 0);
		$this->addUnits($ownunit, $enforcementarray, false);
		return $ownunit;
	}

    function getAllUnits($base, $InVillageOnly = false, $mode = 0, $useCache = true) {
        global $database;
		
        $ownunit = $database->getUnit($base, $useCache);
		// getUnit() poate intoarce null (sat fara rand in units) sau un rand
		// fara coloanele de prizonieri. Le tratam ca zero.
		if (!is_array($ownunit)) {
			$ownunit = array();
		}

		$owner = $database->getVillageField($base, "owner");
		$ownertribe = (int) $database->getUserField($owner, "tribe", 0);
		if($ownertribe == 3) {
			$ownunit['u99']  = 0;
		}
		$ownunit['u99o'] = 0;
		$enforcementarray = $database->getEnforceVillage($base, 0, $useCache);
		$this->addUnits($ownunit, $enforcementarray);
		if($mode == 0){
			$enforceoasis = $database->getOasisEnforce($base, 1, $useCache);
			$this->addUnits($ownunit, $enforceoasis);

			$prisoners = $database->getPrisoners($base, 1, $useCache);
			if(!empty($prisoners)){
				foreach($prisoners as $prisoner){
					$owner = $database->getVillageField($base, "owner");
					$ownertribe = $database->getUserField($owner, "tribe", 0);
					$start = ($ownertribe - 1) * 10 + 1;
					$end = ($ownertribe * 10);
					for($i = $start; $i <= $end; $i++){
						$j = $i - $start + 1;
						$ownunit['u' . $i] += $prisoner['t' . $j];
					}
					$ownunit['hero'] += $prisoner['t11'];
				}
			}
		}
		
		if(!$InVillageOnly){
			$movement = $database->getVillageMovement($base);
			if(!empty($movement)){
				for($i = 1; $i <= 100; $i++){
				    if(!isset($ownunit['u'.$i])) $ownunit['u'.$i] = 0;
					$ownunit['u'.$i] += (isset($movement['u'.$i]) ? $movement['u'.$i] : 0);
				}
				
				if(!isset($ownunit['hero'])) $ownunit['hero'] = 0;
				$ownunit['hero'] += (isset($movement['hero']) ? $movement['hero'] : 0);
			}

			// Pasukan yang sedang dikerahkan ke Ekspedisi Aliansi (Forward Camp / Marching) tetap makan gandum desa asal
			if (isset($database->dblink) && $database->dblink) {
				$expQuery = "SELECT m.* FROM `" . TB_PREFIX . "expedition_members` m 
							 JOIN `" . TB_PREFIX . "expeditions` e ON m.expedition_id = e.id 
							 WHERE m.from_wref = " . (int)$base . " AND e.status IN (0, 4)";
				$expRows = $database->query_return($expQuery);
				if (!empty($expRows)) {
					foreach ($expRows as $em) {
						$emTribe = (int)($em['tribe'] ?? 1);
						for ($i = 1; $i <= 10; $i++) {
							$cnt = (int)($em['u' . $i] ?? 0);
							if ($cnt > 0) {
								$globalUnitId = ($emTribe - 1) * 10 + $i;
								if (!isset($ownunit['u' . $globalUnitId])) {
									$ownunit['u' . $globalUnitId] = 0;
								}
								$ownunit['u' . $globalUnitId] += $cnt;
							}
						}
						if (!empty($em['has_hero'])) {
							if (!isset($ownunit['hero'])) {
								$ownunit['hero'] = 0;
							}
							$ownunit['hero'] += 1;
						}
					}
				}
			}
		}
		return $ownunit;
    }

	public function meetTRequirement($unit) {
		global $session, $village;
		$session_tribe = (int)($village->tribe ?? $session->tribe ?? 1);
		switch($unit) {
		    
			case 2:
			case 3:
			case 4:
			case 5:
			case 6:
			case 7:
			case 8: return $this->getTech($unit) && $session_tribe == 1;
			
			case 1:
			case 10: return $session_tribe == 1;
			
			case 12:
			case 13:
			case 14:
			case 15:
			case 16:
			case 17:
			case 18: return $session_tribe == 2 && $this->getTech($unit);

			case 11:
			case 20: return $session_tribe == 2;
			
			case 22:
			case 23:
			case 24:
			case 25:
			case 26:
			case 27:
			case 28: return $session_tribe == 3 && $this->getTech($unit);
			
			case 21:
			case 30: return $session_tribe == 3;
			
			case 32:
			case 33:
			case 34:
			case 35:
			case 36:
			case 37:
			case 38: return $session_tribe == 4 && $this->getTech($unit);
			
			case 31:
			case 40: return $session_tribe == 4;
			    
			case 42:
			case 43:
			case 44:
			case 45:
			case 46:
			case 47:
			case 48: return $session_tribe == 5 && $this->getTech($unit);

			case 41:
			case 50: return $session_tribe == 5;

			case 52:
			case 53:
			case 54:
			case 55:
			case 56:
			case 57:
			case 58:
			case 59: return $session_tribe == 6 && $this->getTech($unit);

			case 51:
			case 60: return $session_tribe == 6;

			case 62:
			case 63:
			case 64:
			case 65:
			case 66:
			case 67:
			case 68:
			case 69: return $session_tribe == 7 && $this->getTech($unit);

			case 61:
			case 70: return $session_tribe == 7;

			case 72:
			case 73:
			case 74:
			case 75:
			case 76:
			case 77:
			case 78:
			case 79: return $session_tribe == 8 && $this->getTech($unit);

			case 71:
			case 80: return $session_tribe == 8;

			case 82:
			case 83:
			case 84:
			case 85:
			case 86:
			case 87:
			case 88:
			case 89: return $session_tribe == 9 && $this->getTech($unit);

			case 81:
			case 90: return $session_tribe == 9;

			case 92:
			case 93:
			case 94:
			case 95:
			case 96:
			case 97:
			case 98:
			case 99: return $session_tribe == 10 && $this->getTech($unit);

			case 91:
			case 100: return $session_tribe == 10;
		}
	}

	public function getTech($tech) {
		global $village, $database;
		if (isset($village->techarray['t'.$tech])) {
			return ($village->techarray['t'.$tech] == 1);
		}
		if (!empty($village->wid) && isset($database) && method_exists($database, 'getTech')) {
			$tRow = $database->getTech($village->wid);
			if (is_array($tRow)) {
				$village->techarray = $tRow;
				return !empty($tRow['t'.$tech]);
			}
		}
		return false;
	}

	private function procTrain($post, $great = false) {
		global $session, $village, $building, $database;
			
		// first of all, check if we're not trying to train chieftain
		// and settlers together - which we cannot, since that can result
		// in 1 chieftain and 3 settlers, then conquering a village, then
		// founding a new one, all with only 1 available slot
		if (
		    !(
		        (!empty($post['t9']) && !empty($post['t10'])) ||
		        (!empty($post['t19']) && !empty($post['t20'])) ||
		        (!empty($post['t29']) && !empty($post['t30'])) ||
		        (!empty($post['t39']) && !empty($post['t40'])) ||
		        (!empty($post['t49']) && !empty($post['t50'])) ||
		        (!empty($post['t59']) && !empty($post['t60'])) ||
		        (!empty($post['t69']) && !empty($post['t70'])) ||
		        (!empty($post['t79']) && !empty($post['t80'])) ||
		        (!empty($post['t89']) && !empty($post['t90'])) ||
		        (!empty($post['t99']) && !empty($post['t100']))
		        )
		    ) {
		        $trainTribe = (!empty($village->tribe) && $village->tribe > 0) ? (int)$village->tribe : ((!empty($session->tribe) && $session->tribe > 0) ? (int)$session->tribe : 1);
		        $start = ($trainTribe - 1) * 10 + 1;
		        $end   = ($trainTribe * 10);
		        for ($i = $start; $i <= $end; $i ++ ) {
		            if (isset($post['t'.$i]) && $post['t'.$i] != 0) {
		                $amt = intval($post['t'.$i]);
		                if ($amt < 0) $amt = 1;
		                $this->trainUnit($i, $amt, $great);
		            }
		        }

		        // Defensively inspect any other posted tX keys (e.g. cross-tribe or special inputs)
		        foreach ($post as $key => $val) {
		            if (preg_match('/^t(\d+)$/', $key, $matches)) {
		                $u = (int)$matches[1];
		                if ($u >= 1 && $u <= 100 && ($u < $start || $u > $end) && $u != 99) {
		                    $amt = intval($val);
		                    if ($amt > 0) {
		                        $this->trainUnit($u, $amt, $great);
		                    }
		                }
		            }
		        }
		        
		        if($trainTribe == 3 || (isset($building) && $building->getTypeLevel(36) > 0))
		        {
		            if (isset($post['t99']) && $post['t99'] != 0) {
		                $amt = intval($post['t99']);
		                if ($amt < 0) $amt = 1;
		                $this->trainUnit(99, $amt, $great);
		            }
		        }
		        
		        if (!defined('TESTING_MODE')) {
		            header( "Location: build.php?id=" . $post['id'] );
		            exit;
		        }
		    }
	}

	public function getUpkeep($array, $type, $vid = 0, $prisoners = 0, $includeMercenary = true) {
        global $database, $village;

        if ($vid == 0) $vid = $village->wid;
        $upkeep = 0;
        $horsedrinking = $database->getFieldLevelInVillage($vid, 41);
        
        if(!$type){
            $start = 1;
            $end = 100;
        }else{
            $start = ($type - 1) * 10 + 1;
            $end = $type * 10;
        }

        for ($i = $start; $i <= $end; $i ++) {
            $k = $i - $start + 1;
            
            $unit = "u".$i;
            $index = $prisoners == 0 ? $unit : "t".$k;        
            
            global $$unit;
            $dataarray = $$unit;

            // Horse Drinking Trough lets a number of cavalry units drink for free (1 crop less each).
            $freeDrinker = $horsedrinking > 0 && (($i == 4 && $horsedrinking >= 10) || ($i == 5 && $horsedrinking >= 15) || ($i == 6 && $horsedrinking == 20));
            // Bucla trece prin toate cele 100 de unitati, dar tabloul primit are
            // doar unitatile care exista efectiv. O cheie lipsa inseamna zero
            // unitati din tipul acela.
            $unitCount = isset($array[$index]) ? $array[$index] : 0;

            $upkeep += ($dataarray['pop'] - ($freeDrinker ? 1 : 0)) * $unitCount;
        }

        $index = $prisoners > 0 ? 't11' : 'hero';
        
        if(!isset($array[$index])) $array[$index] = 0;
        $upkeep += $array[$index] * 6;

        // Mercenary Garrison Upkeep
        if ($includeMercenary && $prisoners == 0 && $vid > 0) {
            require_once __DIR__ . '/Mercenary.php';
            $upkeep += Mercenary::getVillageUpkeep($vid);
        }

        // Veteran Ranks Upkeep Discount (Full Mode: own village + stationed reinforcements)
        if ($includeMercenary && $prisoners == 0 && $vid > 0 && $upkeep > 0) {
            require_once __DIR__ . '/VeteranRank.php';
            $vetDiscount = VeteranRank::getVillageUpkeepDiscount((int)$vid, is_array($array) ? $array : []);
            if ($vetDiscount > 0) {
                $upkeep = max(0, $upkeep - $vetDiscount);
            }
        }

        // Hero's Mansion Passive Bonus: Crop Upkeep Discount (-0.5% per level, up to -10% at level 20)
        if ($prisoners == 0 && $vid > 0 && $upkeep > 0) {
            $mansionLevel = (int) $database->getFieldLevelInVillage($vid, 37);
            if ($mansionLevel > 0) {
                $discountRate = defined('HERO_MANSION_CROP_DISCOUNT_PER_LEVEL') ? (float)HERO_MANSION_CROP_DISCOUNT_PER_LEVEL : 0.005;
                $cropDiscount = min(0.10, $mansionLevel * $discountRate);
                $upkeep = $upkeep * (1.0 - $cropDiscount);
            }
        }

        $who = $database->getVillageField($vid, "owner");
        
        //If it's a WW village, halve the crop consumption
        if($database->getVillageField($vid, "natar") == 1) $upkeep /= 2;
        
        return (int) ceil($database->getArtifactsValueInfluence($who, $vid, 4, $upkeep, false));
	}

    private function trainUnit($unit, $amt, $great = false) {
		global $database, ${'u'.$unit}, $village, $session, $building, $u99_trap, $u99_nusantara;
		
		if (!$database->getTrainingLock($village->wid)) return;
		try {
		$effectiveTribe = (!empty($village->tribe) && $village->tribe > 0) ? (int)$village->tribe : ((!empty($session->tribe) && $session->tribe > 0) ? (int)$session->tribe : 1);
		$unitTribe = (int) ceil($unit / 10);
		$isTrap = ($unit == 99 && ($effectiveTribe == 3 || (isset($building) && $building->getTypeLevel(36) > 0)));

		// Defensively verify unit belongs to this village's tribe (unless it is a trap)
		if (!$isTrap && $unitTribe !== $effectiveTribe) {
			return;
		}

		$isBaseUnit = ($unit % 10 <= 1);
		if($this->getTech($unit) || $isBaseUnit || $isTrap) {
			if(!$this->checkTrainingBuilding($unit)) return;
			
			$each = $this->getTrainingTime($unit, $great);
			$amt = $this->getMaxTrainable($unit, $amt, $great);
			if ($amt <= 0) return;
			
			$unitStr = 'u' . $unit;
			if (!isset($GLOBALS[$unitStr]) || !is_array($GLOBALS[$unitStr])) {
				@include_once __DIR__ . '/Data/unitdata.php';
			}
			$rawUnit = $GLOBALS[$unitStr] ?? (${'u'.$unit} ?? null);
			$unitData = ($unit == 99) ? ($isTrap ? ($u99_trap ?? $rawUnit) : ($u99_nusantara ?? $rawUnit)) : $rawUnit;
			if (!is_array($unitData)) return;

			$wood = $unitData['wood'] * $amt * ($great ? 3 : 1);
			$clay = $unitData['clay'] * $amt * ($great ? 3 : 1);
			$iron = $unitData['iron'] * $amt * ($great ? 3 : 1);
			$crop = $unitData['crop'] * $amt * ($great ? 3 : 1);

			if($database->modifyResource($village->wid, $wood , $clay, $iron, $crop, 0) && $amt > 0) {
				$database->trainUnit($village->wid, $unit + ($great ? 1000 : 0), $amt, $unitData['pop'], $each, 0);
			}
		}
		} finally {
			$database->releaseTrainingLock($village->wid);
		}
	}

	private function checkTrainingBuilding($unit) {
		global $building, $session, $village;
		
		$footies = [1, 2, 3, 11, 12, 13, 14, 21, 22, 31, 32, 33, 34, 41, 42, 43, 44, 51, 52, 61, 62, 63, 71, 72, 73, 74, 81, 82, 83, 84, 91, 92, 93];
		$calvary = [4, 5, 6, 15, 16, 23, 24, 25, 26, 35, 36, 45, 46, 53, 54, 55, 56, 64, 65, 66, 75, 76, 85, 86, 94, 95, 96];
		$workshop = [7, 8, 17, 18, 27, 28, 37, 38, 47, 48, 57, 58, 67, 68, 77, 78, 87, 88, 97, 98];
		$effectiveTribe = (int)($village->tribe ?? $session->tribe ?? 1);
		$isTrap = ($unit == 99 && ($effectiveTribe == 3 || (isset($building) && $building->getTypeLevel(36) > 0)));
		$special = [9, 10, 19, 20, 29, 30, 39, 40, 49, 50, 59, 60, 69, 70, 79, 80, 89, 90, 100];
		if(!$isTrap) { $special[] = 99; }
		$trapper = $isTrap ? [99] : [];
		
		//Check if the player is trying to train troops without the needed buildings
		// Great Workshop este acum gid 49; Command Center (44) e alternativa hunilor la Residence/Palace
		if((in_array($unit, $footies) && ($building->getTypeLevel(19) == 0 && $building->getTypeLevel(29) == 0)) ||
		    (in_array($unit, $calvary) && ($building->getTypeLevel(20) == 0 && $building->getTypeLevel(30) == 0)) ||
		    (in_array($unit, $workshop) && ($building->getTypeLevel(21) == 0 && $building->getTypeLevel(49) == 0)) ||
		    (in_array($unit, $special) && ($building->getTypeLevel(25) < 10 && $building->getTypeLevel(26) < 10 && $building->getTypeLevel(44) < 10)) ||
		    (in_array($unit, $trapper) && $building->getTypeLevel(36) == 0)) return false;
		
		return true;
	}

	public function getTrainingTime($unit, $great = false, $vid = 0) {
		global $building, $database, $session, $village;
		global $bid19, $bid20, $bid21, $bid25, $bid26, $bid29, $bid30, $bid41, $bid44, $bid49;
		global ${'u'.$unit}, $u99_trap, $u99_nusantara;

		if (!isset(${'u'.$unit}) || !isset($u99_nusantara)) {
			@include_once __DIR__ . '/Data/unitdata.php';
		}
		if (!isset($bid19)) {
			@include_once __DIR__ . '/Data/buidata.php';
		}

		$effectiveVid = $vid > 0 ? (int)$vid : (int)($village->wid ?? 0);

		$getLevel = function($gid) use ($effectiveVid, $building, $database) {
			if ($effectiveVid > 0) {
				if (isset($building) && is_object($building) && method_exists($building, 'getTypeLevel')) {
					$l = (int)$building->getTypeLevel($gid, $effectiveVid);
					if ($l > 0) return $l;
				}
				if (isset($database) && is_object($database) && method_exists($database, 'getFieldLevelInVillage')) {
					return (int)$database->getFieldLevelInVillage($effectiveVid, $gid);
				}
			}
			if (isset($building) && is_object($building) && method_exists($building, 'getTypeLevel')) {
				return (int)$building->getTypeLevel($gid);
			}
			return 0;
		};

		$footies = [1, 2, 3, 11, 12, 13, 14, 21, 22, 31, 32, 33, 34, 41, 42, 43, 44, 51, 52, 61, 62, 63, 71, 72, 73, 74, 81, 82, 83, 84, 91, 92, 93];
		$calvary = [4, 5, 6, 15, 16, 23, 24, 25, 26, 35, 36, 45, 46, 53, 54, 55, 56, 64, 65, 66, 75, 76, 85, 86, 94, 95, 96];
		$workshop = [7, 8, 17, 18, 27, 28, 37, 38, 47, 48, 57, 58, 67, 68, 77, 78, 87, 88, 97, 98];
		$special = [9, 10, 19, 20, 29, 30, 39, 40, 49, 50, 59, 60, 69, 70, 79, 80, 89, 90, 100];

		$effectiveTribe = 0;
		if ($effectiveVid > 0 && isset($database) && method_exists($database, 'getVillageField')) {
			$effectiveTribe = (int)$database->getVillageField($effectiveVid, 'tribe');
			if ($effectiveTribe <= 0) {
				$ownerUid = (int)$database->getVillageField($effectiveVid, 'owner');
				if ($ownerUid > 0 && method_exists($database, 'getUserField')) {
					$effectiveTribe = (int)$database->getUserField($ownerUid, 'tribe', 0);
				}
			}
		}
		if ($effectiveTribe <= 0) {
			$effectiveTribe = (int)($village->tribe ?? $session->tribe ?? 1);
		}

		$isTrap = ($unit == 99 && ($effectiveTribe == 3 || $getLevel(36) > 0));
		if(!$isTrap) { $special[] = 99; }
		$trapper = $isTrap ? [99] : [];

		$speed = defined('SPEED') && SPEED > 0 ? (float)SPEED : 1.0;
		if ($unit == 99) {
			$baseUnitTime = $isTrap ? (float)($u99_trap['time'] ?? 600.0) : (float)($u99_nusantara['time'] ?? (${'u99'}['time'] ?? 85000.0));
		} else {
			$baseUnitTime = isset(${'u'.$unit}['time']) ? (float)${'u'.$unit}['time'] : 1000.0;
		}
		$each = $baseUnitTime / $speed;

		if(in_array($unit, $footies)) {		    
			if($great) {
				$lvl = $getLevel(29);
				$attri = isset($bid29[$lvl]['attri']) ? $bid29[$lvl]['attri'] : 100;
				$each = round(($attri / 100) * $baseUnitTime / $speed);
			} else {
				$lvl = $getLevel(19);
				$attri = isset($bid19[$lvl]['attri']) ? $bid19[$lvl]['attri'] : 100;
				$each = round(($attri / 100) * $baseUnitTime / $speed);
			}
		} elseif(in_array($unit, $calvary)) {		    
			$hdtLvl = $getLevel(41);
			$hdtMult = ($hdtLvl >= 1 && isset($bid41[$hdtLvl]['attri']) && $bid41[$hdtLvl]['attri'] > 0) ? (1.0 / $bid41[$hdtLvl]['attri']) : 1.0;
			if($great) {
				$lvl = $getLevel(30);
				$attri = isset($bid30[$lvl]['attri']) ? $bid30[$lvl]['attri'] : 100;
				$each = round(($attri * $hdtMult / 100) * $baseUnitTime / $speed);
			} else {
				$lvl = $getLevel(20);
				$attri = isset($bid20[$lvl]['attri']) ? $bid20[$lvl]['attri'] : 100;
				$each = round(($attri * $hdtMult / 100) * $baseUnitTime / $speed);
			}
		} elseif(in_array($unit, $workshop)) {	    
			if($great) {
				$lvl = $getLevel(49);
				$attri = isset($bid49[$lvl]['attri']) ? $bid49[$lvl]['attri'] : 100;
				$each = round(($attri / 100) * $baseUnitTime / $speed);
			} else {
				$lvl = $getLevel(21);
				$attri = isset($bid21[$lvl]['attri']) ? $bid21[$lvl]['attri'] : 100;
				$each = round(($attri / 100) * $baseUnitTime / $speed);
			}
		} elseif(in_array($unit, $special)) {			    
			if($getLevel(25) > 0){
				$lvl = $getLevel(25);
				$attri = isset($bid25[$lvl]['attri']) ? $bid25[$lvl]['attri'] : 100;
				$each = round(($attri / 100) * $baseUnitTime / $speed);
			} elseif($getLevel(26) > 0) {
				$lvl = $getLevel(26);
				$attri = isset($bid26[$lvl]['attri']) ? $bid26[$lvl]['attri'] : 100;
				$each = round(($attri / 100) * $baseUnitTime / $speed);
			} else {
				$lvl = $getLevel(44);
				$attri = isset($bid44[$lvl]['attri']) ? $bid44[$lvl]['attri'] : 100;
				$each = round(($attri / 100) * $baseUnitTime / $speed);
			}
		} elseif(in_array($unit, $trapper)) {
			$trapTime = $u99_trap['time'] ?? 600;
			$lvl = $getLevel(36);
			$attri = isset($bid19[$lvl]['attri']) ? $bid19[$lvl]['attri'] : 100;
			$each = round(($attri / 100) * $trapTime / $speed);
		}

		$each = $this->applyArtifactTrainingBonus($each, $effectiveVid);
		$each = $this->applyHeroTrainingBonus($each, $unit, $footies, $calvary, $effectiveVid);
		$each = $this->applyAllianceRecruitmentBonus($each, $effectiveVid);

		// Wabah Pestilensi Medan Tempur: waktu latih melambat +25% (1.25x)
		if (file_exists(__DIR__ . '/Plague.php')) {
			require_once __DIR__ . '/Plague.php';
			if ($effectiveVid > 0) {
				$each = (int)round($each * Plague::getTrainingTimeMultiplier((int)$effectiveVid));
			}
		}

		return (int)max(1, $each);
	}

	/**
	 * Defalcarea reducerilor de timp pentru afisare in cazarma / grajd.
	 *
	 * Primeste timpul de baza pe care sablonul l-a calculat deja (formula
	 * cladirii + artefacte) si intoarce cum arata el dupa fiecare bonus:
	 *
	 *   'hero_percent'     - % dat de coiful eroului (0 daca nu are)
	 *   'after_hero'       - timpul dupa bonusul eroului
	 *   'hero_saved'       - secunde economisite de erou
	 *   'alliance_percent' - % dat de bonusul de alianta Recruitment
	 *   'after_alliance'   - timpul final
	 *   'alliance_saved'   - secunde economisite de alianta
	 *   'total_saved'      - economia totala
	 *   'has_bonus'        - true daca exista cel putin o reducere
	 *
	 * Refoloseste EXACT aceleasi doua metode private pe care le apeleaza si
	 * getTrainingTime(), in aceeasi ordine (erou, apoi alianta). Asa afisajul
	 * nu poate ajunge sa spuna altceva decat calculeaza motorul: daca cineva
	 * schimba candva formula, se schimba in amandoua locurile deodata.
	 */
	public function getTrainingBonusInfo($unit, $baseTime) {

		$footies = [1, 2, 3, 11, 12, 13, 14, 21, 22, 31, 32, 33, 34, 41, 42, 43, 44, 51, 52, 61, 62, 63, 71, 72, 73, 74, 81, 82, 83, 84, 91, 92, 93];
		$calvary = [4, 5, 6, 15, 16, 23, 24, 25, 26, 35, 36, 45, 46, 53, 54, 55, 56, 64, 65, 66, 75, 76, 85, 86, 94, 95, 96];

		$baseTime = (int) $baseTime;

		$info = array(
			'base'             => $baseTime,
			'artifact_percent' => 0,
			'after_artifact'   => $baseTime,
			'artifact_saved'   => 0,
			'hero_percent'     => 0,
			'after_hero'       => $baseTime,
			'hero_saved'       => 0,
			'alliance_percent' => 0,
			'after_alliance'   => $baseTime,
			'alliance_saved'   => 0,
			'total_saved'      => 0,
			'has_bonus'        => false,
		);

		if ($baseTime <= 0) {
			return $info;
		}

		/**
		 * IMPORTANT: procentele se iau din SURSA bonusului, nu din secundele
		 * economisite.
		 *
		 * Pe serverele rapide (100x) timpii ajung la 1-4 secunde, iar o
		 * reducere de 8% din 2 secunde inseamna 0,15s - care dispare la
		 * rotunjirea la secunda intreaga. Calculat din secunde, bonusul de
		 * alianta parea inexistent, desi el se aplica. Procentul nominal e
		 * mereu corect, iar secundele economisite raman doar informative.
		 */

		// --- artefacte ---
		$info['artifact_percent'] = $this->artifactTrainingPercent();
		$afterArtifact            = $this->applyArtifactTrainingBonus($baseTime);
		$info['after_artifact']   = $afterArtifact;
		$info['artifact_saved']   = $baseTime - $afterArtifact;

		// --- coiful eroului ---
		$info['hero_percent'] = $this->heroTrainingPercent($unit, $footies, $calvary);
		$afterHero            = $this->applyHeroTrainingBonus($afterArtifact, $unit, $footies, $calvary);
		$info['after_hero']   = $afterHero;
		$info['hero_saved']   = $afterArtifact - $afterHero;

		// --- bonusul de alianta ---
		$info['alliance_percent'] = $this->allianceTrainingPercent();
		$afterAlliance            = $this->applyAllianceRecruitmentBonus($afterHero);
		$info['after_alliance']   = $afterAlliance;
		$info['alliance_saved']   = $afterHero - $afterAlliance;

		$info['total_saved'] = $baseTime - $afterAlliance;

		$info['has_bonus'] = ($info['artifact_percent'] > 0
			|| $info['hero_percent'] > 0
			|| $info['alliance_percent'] > 0);

		return $info;
	}

	/**
	 * Procentul de reducere dat de artefacte, dedus din chiar functia care il
	 * aplica: o valoare mare trece prin ea, iar raportul da procentul. Asa nu
	 * duplicam logica multiplicatorilor si a "artefactului nebunului".
	 */
	private function artifactTrainingPercent() {

		$probe = 1000000;
		$out   = $this->applyArtifactTrainingBonus($probe);

		if ($out >= $probe) {
			return 0;
		}

		return (int) round(($probe - $out) * 100 / $probe);
	}

	/** Procentul dat de coiful echipat al eroului (0 daca nu are). */
	private function heroTrainingPercent($unit, array $footies, array $calvary) {
		global $village, $database;

		if (!class_exists('HeroBattleBonus') || !HeroBattleBonus::enabled()) {
			return 0;
		}

		$uid = (isset($village->wid) && $database)
			? (int) $database->getVillageField($village->wid, 'owner')
			: 0;

		if ($uid <= 0) {
			return 0;
		}

		$bonuses = HeroBattleBonus::bonuses($uid);

		if (!$bonuses) {
			return 0;
		}

		if (in_array($unit, $footies)) {
			$percent = (int) $bonuses[HB_TRAIN_INF];
		} elseif (in_array($unit, $calvary)) {
			$percent = (int) $bonuses[HB_TRAIN_CAV];
		} else {
			return 0;
		}

		if ($percent < 0)  $percent = 0;
		if ($percent > 90) $percent = 90;

		return $percent;
	}

	/**
	 * Procentul efectiv al bonusului de alianta "Recruitment".
	 *
	 * Bonusul e multiplicativ (timpul se imparte la 1+x), deci un bonus
	 * anuntat ca +8% inseamna 1 - 1/1.08 = 7% timp mai putin. Afisam procentul
	 * real de reducere, nu pe cel din panoul aliantei.
	 */
	private function allianceTrainingPercent() {
		global $village, $database;

		if (!class_exists('AllianceBonus') || !AllianceBonus::enabled()) {
			return 0;
		}

		$owner = (isset($village->wid) && $database)
			? (int) $database->getVillageField($village->wid, 'owner')
			: 0;

		if ($owner <= 0) {
			return 0;
		}

		$mult = AllianceBonus::multiplier($owner, AllianceBonus::RECRUITMENT);

		if ($mult <= 1.0) {
			return 0;
		}

		return (int) round((1 - (1 / $mult)) * 100);
	}

	/**
	* Aplica influenta artefactelor de instruire (kind 5) asupra timpului.
	*
	* Proprietarul si satul se iau la fel ca la celelalte doua bonusuri, ca sa
	* fie corect si cand codul ruleaza in alt context (cron, sitter, admin).
	*/

	private function applyArtifactTrainingBonus($each, $vid = 0) {
		global $village, $database;

		$targetVid = $vid > 0 ? (int)$vid : (int)($village->wid ?? 0);
		if (!$database || $targetVid <= 0 || !method_exists($database, 'getVillageField') || !method_exists($database, 'getArtifactsValueInfluence')) {
			return $each;
		}

		$uid = (int) $database->getVillageField($targetVid, 'owner');

		if ($uid <= 0) {
			return $each;
		}

		$out = (int) $database->getArtifactsValueInfluence($uid, $targetVid, 5, $each);

		return $out > 0 ? $out : 1;
	}

	/**
	* Aplica bonusul de alianta "Recruitment" asupra timpului de instruire.
	*
	* Proprietarul se ia din satul in care se instruieste, nu din sesiune, ca sa
	* fie corect si cand codul ruleaza in alt context (cron, sitter).
	*/
	
	private function applyAllianceRecruitmentBonus($each, $vid = 0) {
		global $village, $database;

		if (!class_exists('AllianceBonus') || !AllianceBonus::enabled()) {
			return $each;
		}

		$targetVid = $vid > 0 ? (int)$vid : (int)($village->wid ?? 0);
		$owner = ($targetVid > 0 && $database && method_exists($database, 'getVillageField'))
			? (int) $database->getVillageField($targetVid, 'owner')
			: 0;

		if ($owner <= 0) {
			return $each;
		}

		$mult = AllianceBonus::multiplier($owner, AllianceBonus::RECRUITMENT);

		if ($mult <= 1.0) {
			return $each;
		}

		// bonusul de X% inseamna productie mai rapida, deci timp impartit
		return max(1, (int) round($each / $mult));
	}
	
	/**
	* Reduce timpul de instruire cu procentul dat de coiful echipat al eroului.
	*
	* Proprietarul e luat din satul in care se face instruirea (nu din sesiune),
	* ca sa fie corect si cand codul ruleaza in alt context decat o pagina a
	* jucatorului. HeroBattleBonus::bonuses() are deja gard de feature flag si
	* cache per request, si intoarce null cand sistemul T4 e oprit.
	*/

	private function applyHeroTrainingBonus($each, $unit, array $footies, array $calvary, $vid = 0) {
		global $village, $database;

		if (!class_exists('HeroBattleBonus') || !HeroBattleBonus::enabled()) {
			return $each;
		}

		$targetVid = $vid > 0 ? (int)$vid : (int)($village->wid ?? 0);
		$uid = ($targetVid > 0 && $database && method_exists($database, 'getVillageField'))
			? (int) $database->getVillageField($targetVid, 'owner')
			: 0;

		if ($uid <= 0) {
			return $each;
		}

		$bonuses = HeroBattleBonus::bonuses($uid);

		if (!$bonuses) {
			return $each;
		}

		$percent = 0;

		if (in_array($unit, $footies)) {
			$percent = (int) $bonuses[HB_TRAIN_INF];
		} elseif (in_array($unit, $calvary)) {
			$percent = (int) $bonuses[HB_TRAIN_CAV];
		}

		if ($percent <= 0) {
			return $each;
		}

		// plasa de siguranta: chiar daca s-ar aduna mai multe surse, timpul nu
		// poate cobori sub 10% din valoarea de baza
		if ($percent > 90) {
			$percent = 90;
		}

		$each = (int) round($each * (100 - $percent) / 100);

		return $each > 0 ? $each : 1;
	}

	private function getMaxTrainable($unit, $amt, $great) {
		global $database, $village, $bid36, $session, $building;
		
		$effectiveTribe = (int)($village->tribe ?? $session->tribe ?? 1);
		$isTrap = ($unit == 99 && ($effectiveTribe == 3 || (isset($building) && $building->getTypeLevel(36) > 0)));
		if($unit % 10 == 0 || ($unit % 10 == 9 && !$isTrap)) {
			if($this->maxUnit($unit, $great) < $amt) $amt = 0;
			else
			{
		   		$slots = $database->getAvailableExpansionTraining();
		   		if($unit % 10 == 0) {
                    $amt = min($amt, $slots['settlers']);
                    // Maksimal 3 pionir (settler) per desa
                    $homeSettlers = 0;
                    if (isset($village->unitarray['u' . $unit])) {
                        $homeSettlers = (int)$village->unitarray['u' . $unit];
                    } elseif (method_exists($database, 'query_return')) {
                        $uRow = $database->query_return("SELECT u{$unit} as s FROM " . TB_PREFIX . "units WHERE vref = " . (int)$village->wid);
                        $homeSettlers = (int)($uRow[0]['s'] ?? 0);
                    }
                    $queuedSettlers = 0;
                    $trainlist = $this->getTrainingList(4);
                    if (!empty($trainlist)) {
                        foreach ($trainlist as $tr) {
                            if ((int)$tr['unit'] === (int)$unit) {
                                $queuedSettlers += (int)$tr['amt'];
                            }
                        }
                    }
                    $allowedSettlers = max(0, 3 - ($homeSettlers + $queuedSettlers));
                    $amt = min($amt, $allowedSettlers);
                }
		   		if($unit % 10 == 9 && $slots['chiefs'] <= $amt) $amt = $slots['chiefs'];
			}
		}else{
		    if(!$isTrap){
		        if($this->maxUnit($unit, $great) < $amt) $amt = 0;
		    }else{
		        $trainlist = $this->getTrainingList(8);
		        $train_amt = 0;
		        foreach($trainlist as $train) $train_amt += $train['amt'];
		        
		        $max = 0;
		        for($i = 19; $i < 41; $i++){
		            if($village->resarray['f'.$i.'t'] == 36){
		                $max += $bid36[$village->resarray['f'.$i]]['attri']*TRAPPER_CAPACITY;
		            }
		        }
		        $max1 = $max - ($village->unitarray['u99'] + $train_amt);
		        $maxAffordable = $this->maxUnit(99, $great);
		        $maxAllowed = max(0, min($max1, $maxAffordable));
		        if($amt > $maxAllowed) $amt = $maxAllowed;
		    }
		}
		
		return $amt;
	}

	public function meetRRequirement($tech) {
		global $session, $building;
		switch($tech) {
			case 2: return $building->getTypeLevel(22) >= 1 && $building->getTypeLevel(13) >= 1;
			case 3: return $building->getTypeLevel(22) >= 5 && $building->getTypeLevel(12) >= 1;
			
			case 4:
			case 23: return$building->getTypeLevel(22) >= 5 && $building->getTypeLevel(20) >= 1;

			case 5:
			case 25: return $building->getTypeLevel(22) >= 5 && $building->getTypeLevel(20) >= 5;
			
			case 6: return $building->getTypeLevel(22) >= 15 && $building->getTypeLevel(20) >= 10;
			
			case 9:
			case 29: return $building->getTypeLevel(22) >= 20 && $building->getTypeLevel(16) >= 10;

			case 12:
			case 32:
			case 42: return $building->getTypeLevel(22) >= 1 && $building->getTypeLevel(19) >= 3;

			case 13:
			case 33:
			case 43: return $building->getTypeLevel(22) >= 3 && $building->getTypeLevel(12) >= 1;

			case 14:
			case 34:
			case 44: return $building->getTypeLevel(22) >= 1 && $building->getTypeLevel(15) >= 5;

			case 15:
			case 35:
			case 45: return $building->getTypeLevel(22) >= 1 && $building->getTypeLevel(20) >= 3;

			case 16:
			case 26:
			case 36:
			case 46: return $building->getTypeLevel(22) >= 15 && $building->getTypeLevel(20) >= 10;
			
			case 7:
			case 17:
			case 27:
			case 37:
			case 47: return $building->getTypeLevel(22) >= 10 && $building->getTypeLevel(21) >= 1;
			
			case 8:
			case 18:
			case 28:
			case 38:
			case 48: return $building->getTypeLevel(22) >= 15 && $building->getTypeLevel(21) >= 10;
			
			case 19:
			case 39:
			case 49: return $building->getTypeLevel(22) >= 20 && $building->getTypeLevel(16) >= 5;
			
			case 22: return $building->getTypeLevel(22) >= 3 && $building->getTypeLevel(12) >= 1;
			
			case 24: return $building->getTypeLevel(22) >= 5 && $building->getTypeLevel(20) >= 3;

			// scout de cavalerie (ca 4/23) - Egipteni, Nusantara
			case 64:
			case 94: return $building->getTypeLevel(22) >= 5 && $building->getTypeLevel(20) >= 1;

			// scout de infanterie: Huni (cerinta proiectului) + Spartani (Sentinel: Academie 1 + Fierarie 1)
			case 52: return $building->getTypeLevel(22) >= 1 && $building->getTypeLevel(15) >= 5;
			case 74: return $building->getTypeLevel(22) >= 1 && $building->getTypeLevel(12) >= 1;

			// infanterie defensiva (ca 2)
			case 62:
			case 72: return $building->getTypeLevel(22) >= 1 && $building->getTypeLevel(13) >= 1;

			// Prajurit Tombak Nusantara (unit 92):
			// Di 22_10.tpl dan Manual 192 tertulis: Akademi Lv 1 & Pandai Besi (Blacksmith GID 12) Lv 1.
			// Izinkan baik Pandai Besi (12) maupun Tempat Senjata Pelindung (13) agar fleksibel dan tidak macet di desa baru.
			case 92: return $building->getTypeLevel(22) >= 1 && ($building->getTypeLevel(12) >= 1 || $building->getTypeLevel(13) >= 1);

			// infanterie elita/ofensiva (ca 3)
			case 73:
			case 84: return $building->getTypeLevel(22) >= 5 && $building->getTypeLevel(12) >= 1;

			// infanterie de atac (ca 13/33/43)
			case 63:
			case 83:
			case 93: return $building->getTypeLevel(22) >= 3 && $building->getTypeLevel(12) >= 1;

			// scout de infanterie (ca 14/34/44)
			case 82: return $building->getTypeLevel(22) >= 1 && $building->getTypeLevel(15) >= 5;

			// cavalerie usoara de raid (ca 24)
			case 53:
			case 95: return $building->getTypeLevel(22) >= 5 && $building->getTypeLevel(20) >= 3;

			// cavalerie medie (ca 5/25)
			case 54:
			case 65:
			case 85: return $building->getTypeLevel(22) >= 5 && $building->getTypeLevel(20) >= 5;

			// cavalerie defensiva (ca 15/35/45)
			case 75: return $building->getTypeLevel(22) >= 1 && $building->getTypeLevel(20) >= 3;

			// cavalerie grea/elita (ca 6/16/26)
			case 55:
			case 56:
			case 66:
			case 76:
			case 86:
			case 96: return $building->getTypeLevel(22) >= 15 && $building->getTypeLevel(20) >= 10;

			// berbece (ca 7/17/27)
			case 57:
			case 67:
			case 77:
			case 87:
			case 97: return $building->getTypeLevel(22) >= 10 && $building->getTypeLevel(21) >= 1;

			// catapulta (ca 8/18/28)
			case 58:
			case 68:
			case 78:
			case 88:
			case 98: return $building->getTypeLevel(22) >= 15 && $building->getTypeLevel(21) >= 10;

			// chief (ca 9/29)
			case 59:
			case 69:
			case 79:
			case 89:
			case 99: return $building->getTypeLevel(22) >= 20 && $building->getTypeLevel(16) >= 10;
		}
	}

	private function researchTech($get) {
		global $database,$session,${'r'.$get['a']},$bid22,$building,$village,$logging;
		if (!$database->getResearchLock($village->wid)) return;
		try {
			$village->researching = $database->getResearching($village->wid, false);
			if($this->meetRRequirement($get['a']) && hash_equals((string) $session->mchecker, (string) ($get['c'] ?? ''))) {
				$data = ${'r'.$get['a']};
				$time = time() + round(($data['time'] * ($bid22[$building->getTypeLevel(22)]['attri'] / 100))/SPEED);
				$database->modifyResource($village->wid,$data['wood'],$data['clay'],$data['iron'],$data['crop'],0);
				$database->addResearch($village->wid,"t".$get['a'],$time);
				$logging->addTechLog($village->wid,"t".$get['a'],1);
			}
		} finally {
			$database->releaseResearchLock($village->wid);
		}
		$session->changeChecker();
		header("Location: build.php?id=".$get['id']);
		exit;
	}

	// Smithy weapon upgrade ($type 'b', building 12) and Armoury upgrade ($type 'a', building 13)
	// share the same flow; $type is the AB-tech key prefix from which the building type is derived.
	private function upgradeWeaponOrArmour($get, $type) {
		global $database,$session,$building,$village,$logging;
		if (!$database->getResearchLock($village->wid)) return;
		$buildingType = ($type == 'b') ? 12 : 13;
		global ${'bid'.$buildingType};
		$bidBuilding = ${'bid'.$buildingType};
		try {
			$ABTech = $database->getABTech($village->wid, false);
			$village->researching = $database->getResearching($village->wid, false);
			$ABUpgrades = $this->getABUpgrades($type);
			$ABUpgradesCount = count($ABUpgrades);

			$ups = 0;
			if($ABUpgradesCount > 0){
			    foreach($ABUpgrades as $upgrade){
			        if(in_array(($type.$get['a']), $upgrade)) $ups++;
			    }
			}

			$CurrentTech = $ABTech[$type.$get['a']]+$ups;
			$effectiveTribe = (int)($village->tribe ?? $session->tribe ?? 1);
			$unit = ($effectiveTribe - 1) * 10 + intval($get['a']);
			if(($ABUpgradesCount < 2 && $session->plus || $ABUpgradesCount == 0) && ($this->getTech($unit) || ($unit % 10) == 1) && ($CurrentTech < $building->getTypeLevel($buildingType)) && hash_equals((string) $session->mchecker, (string) ($get['c'] ?? ''))) {
				global ${'ab'.strval($unit)};
				$data = ${'ab'.strval($unit)};
				$time = time() + round(($data[$CurrentTech+1]['time'] * ($bidBuilding[$building->getTypeLevel($buildingType)]['attri'] / 100))/SPEED) + ($ABUpgradesCount > 0 ? ($ABUpgrades[$ABUpgradesCount-1]['timestamp'] - time()) + ceil(60/SPEED) : 0);
				if ($database->modifyResource($village->wid,$data[$CurrentTech+1]['wood'],$data[$CurrentTech+1]['clay'],$data[$CurrentTech+1]['iron'],$data[$CurrentTech+1]['crop'],0)) {
					$database->addResearch($village->wid,$type.$get['a'],$time);
					$logging->addTechLog($village->wid,$type.$get['a'],$CurrentTech+1);
				}
			}
		} finally {
			$database->releaseResearchLock($village->wid);
		}
		$session->changeChecker();
		header("Location: build.php?id=".$get['id']);
		exit;
	}

	public function getUnitName($i) {
		global $session, $village;
		$effectiveTribe = (int)($village->tribe ?? $session->tribe ?? 0);
		if ($i == 99 && ($effectiveTribe == 3 || (isset($GLOBALS['building']) && $GLOBALS['building']->getTypeLevel(36) > 0))) {
			return defined('U99_TRAP') ? U99_TRAP : 'Trap';
		}
		return $this->unarray[$i] ?? '';
	}

	public function finishTech() {
        global $database,$village;
        $q = "UPDATE ".TB_PREFIX."research SET timestamp=".(time()-1)." WHERE vref = ".(int) $village->wid;
        $result = $database->query($q);
        return mysqli_affected_rows($database->dblink);
    }

	public function calculateAvaliable($id, $resarray = []) {
		global $village,$generator,${'r'.$id};
		if(count($resarray)==0) {
			$resarray['wood'] = ${'r'.$id}['wood'];
			$resarray['clay'] = ${'r'.$id}['clay'];
			$resarray['iron'] = ${'r'.$id}['iron'];
			$resarray['crop'] = ${'r'.$id}['crop'];
		}
		$woodNeed = $resarray['wood'] - $village->awood;
		$clayNeed = $resarray['clay'] - $village->aclay;
		$ironNeed = $resarray['iron'] - $village->airon;
		$cropNeed = $resarray['crop'] - $village->acrop;
		$woodProd = $village->getProd("wood");
		$clayProd = $village->getProd("clay");
		$ironProd = $village->getProd("iron");
		$cropProd = $village->getProd("crop");
		$rwtime = ($woodNeed <= 0) ? 0 : ($woodProd > 0 ? $woodNeed / $woodProd * 3600 : 0);
		$rcltime = ($clayNeed <= 0) ? 0 : ($clayProd > 0 ? $clayNeed / $clayProd * 3600 : 0);
		$ritime = ($ironNeed <= 0) ? 0 : ($ironProd > 0 ? $ironNeed / $ironProd * 3600 : 0);
		$rctime = ($cropNeed <= 0) ? 0 : ($cropProd != 0 ? $cropNeed / $cropProd * 3600 : 0);
		if($cropProd >= 0) {
			$reqtime = max($rwtime,$rcltime,$ritime,$rctime) + time();
		} else {
			$reqtime = max($rwtime,$rcltime,$ritime);
			if($reqtime > $rctime) {
				$reqtime = 0;
			} else {
				$reqtime += time();
			}
		}
		return $generator->procMtime($reqtime);
	}

	public function checkReinf($id, $use_cache = true) {
		global $database;
		$enforce=$database->getEnforceArray($id, 0, $use_cache);
		$fail=0;

        // extins la u100; nota: bucla veche ($i<50) omitea u50 - corectat
        for ($i=1; $i<=100; $i++) {
            if($enforce['u'.$i.'']>0){
                $fail=1;
            }
        }

        if ($enforce['hero']>0) $fail=1;
        if($fail==0){
            $database->deleteReinf($id);
        }

	}

	/**
	 * Recalculate ongoing training queue timestamps and eachtime for a village.
	 * Triggered when a training building is upgraded (or opened), ensuring that
	 * troops in training immediately benefit from the faster training speed of the new level.
	 *
	 * @param int $vid Village ID
	 * @param int $buildingType Specific building GID (19, 20, 21, 25, 26, 29, 30, 36, 41, 44, 49) or 0 for all
	 * @return int Number of training rows updated
	 */
	public function recalculateTrainingQueue($vid, $buildingType = 0) {
		global $database;

		$vid = (int)$vid;
		if ($vid <= 0 || !isset($database) || !method_exists($database, 'getTraining') || !method_exists($database, 'query')) {
			return 0;
		}

		$trainingarray = $database->getTraining($vid);
		if (empty($trainingarray) || !is_array($trainingarray)) {
			return 0;
		}

		// Ensure unit and building data are loaded
		@include_once __DIR__ . '/Data/unitdata.php';
		@include_once __DIR__ . '/Data/buidata.php';

		$footies = [1, 2, 3, 11, 12, 13, 14, 21, 22, 31, 32, 33, 34, 41, 42, 43, 44, 51, 52, 61, 62, 63, 71, 72, 73, 74, 81, 82, 83, 84, 91, 92, 93];
		$calvary = [4, 5, 6, 15, 16, 23, 24, 25, 26, 35, 36, 45, 46, 53, 54, 55, 56, 64, 65, 66, 75, 76, 85, 86, 94, 95, 96];
		$workshop = [7, 8, 17, 18, 27, 28, 37, 38, 47, 48, 57, 58, 67, 68, 77, 78, 87, 88, 97, 98];
		$special = [9, 10, 19, 20, 29, 30, 39, 40, 49, 50, 59, 60, 69, 70, 79, 80, 89, 90, 100];

		$ownerTribe = 0;
		if (method_exists($database, 'getVillageField')) {
			$ownerTribe = (int)$database->getVillageField($vid, "tribe");
			if ($ownerTribe <= 0) {
				$uid = (int)$database->getVillageField($vid, "owner");
				if ($uid > 0 && method_exists($database, 'getUserField')) {
					$ownerTribe = (int)$database->getUserField($uid, "tribe", 0);
				}
			}
		}
		if ($ownerTribe !== 3) {
			$special[] = 99;
		}

		// Group training rows by queue track / building queue:
		// Track 1: Barracks (footies, normal)
		// Track 2: Stables (calvary, normal)
		// Track 3: Workshop (workshop, normal)
		// Track 4: Residence / Palace / Command Center (special)
		// Track 5: Great Barracks (footies + 1000)
		// Track 6: Great Stables (calvary + 1000)
		// Track 7: Great Workshop (workshop + 1000)
		// Track 8: Trapper (trap)
		$tracks = [];
		foreach ($trainingarray as $train) {
			$unit = (int)$train['unit'];
			$isGreat = ($unit > 1000 && $unit != 99);
			$baseUnit = $isGreat ? $unit - 1000 : $unit;

			$trackId = 0;
			if ($baseUnit == 99 && $ownerTribe == 3) {
				$trackId = 8;
			} elseif (in_array($baseUnit, $special)) {
				$trackId = 4;
			} elseif (in_array($baseUnit, $workshop)) {
				$trackId = $isGreat ? 7 : 3;
			} elseif (in_array($baseUnit, $calvary)) {
				$trackId = $isGreat ? 6 : 2;
			} elseif (in_array($baseUnit, $footies)) {
				$trackId = $isGreat ? 5 : 1;
			}

			if ($trackId > 0) {
				$tracks[$trackId][] = $train;
			}
		}

		// Filter tracks if buildingType specified
		$targetTracks = [];
		if ($buildingType > 0) {
			switch ((int)$buildingType) {
				case 19: $targetTracks = [1]; break;
				case 20: $targetTracks = [2]; break;
				case 21: $targetTracks = [3]; break;
				case 25: case 26: case 44: $targetTracks = [4]; break;
				case 29: $targetTracks = [5]; break;
				case 30: $targetTracks = [6]; break;
				case 41: $targetTracks = [2, 6]; break;
				case 49: $targetTracks = [7]; break;
				case 36: $targetTracks = [8]; break;
				default: $targetTracks = array_keys($tracks); break;
			}
		} else {
			$targetTracks = array_keys($tracks);
		}

		$now = time();
		$updatedCount = 0;

		foreach ($targetTracks as $trackId) {
			if (empty($tracks[$trackId])) {
				continue;
			}

			$queueItems = $tracks[$trackId];
			$chainEnd = 0;

			foreach ($queueItems as $index => $train) {
				$unit = (int)$train['unit'];
				$amt = (int)$train['amt'];
				if ($amt <= 0) {
					continue;
				}

				$isGreat = ($unit > 1000 && $unit != 99);
				$baseUnit = $isGreat ? $unit - 1000 : $unit;

				$newEach = (int)$this->getTrainingTime($baseUnit, $isGreat, $vid);
				if ($newEach <= 0) {
					$newEach = 1;
				}

				$oldEach = max(1, (int)$train['eachtime']);
				$oldTimestamp = (int)$train['timestamp'];
				$oldTimestamp2 = (int)$train['timestamp2'];

				// CRITICAL GUARD: If the training speed has not changed, the building level did NOT change.
				// Do NOT alter timestamps or update database, avoiding countdown resets and loops.
				if ($newEach == $oldEach) {
					$chainEnd = $oldTimestamp;
					continue;
				}

				if ($index === 0) {
					// First batch currently in training
					$remCurr = $oldTimestamp2 - $now;
					if ($remCurr <= 0) {
						// Overdue or ready right now - preserve oldTimestamp2 so completion is not delayed or reset
						$remForFirst = 0;
						$newTimestamp2 = $oldTimestamp2;
					} else {
						$elapsed = max(0, $oldEach - $remCurr);
						$progressRatio = min(0.99, max(0.0, (float)$elapsed / (float)$oldEach));
						$remForFirst = max(1, (int)round((1.0 - $progressRatio) * (float)$newEach));
						$newTimestamp2 = $now + $remForFirst;
					}

					$totalBatchDuration = $remForFirst + (($amt - 1) * $newEach);
					$newTimestamp = $now + $totalBatchDuration;
					$chainEnd = $newTimestamp;
				} else {
					// Subsequent batches queued behind
					if ($chainEnd <= 0) {
						$chainEnd = $now;
					}
					$newTimestamp2 = $chainEnd + $newEach;
					$newTimestamp = $chainEnd + ($amt * $newEach);
					$chainEnd = $newTimestamp;
				}

				// Only update if changed
				if ($newEach != $oldEach || $newTimestamp != $oldTimestamp || $newTimestamp2 != $oldTimestamp2) {
					$database->query("UPDATE " . TB_PREFIX . "training SET eachtime = $newEach, timestamp = $newTimestamp, timestamp2 = $newTimestamp2 WHERE id = " . (int)$train['id']);
					$updatedCount++;
				}
			}
		}

		return $updatedCount;
	}

}
$technology = new Technology;
?>
