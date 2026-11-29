<?php

#################################################################################
##              -= YOU MAY NOT REMOVE OR CHANGE THIS NOTICE =-                 ##
## --------------------------------------------------------------------------- ##
##  Filename       : celebration.php                      	                   ##
##  Type           : In Game Celebration Page for Town Hall                    ##
## --------------------------------------------------------------------------- ##
##  Developed by   : Dzoki 						                               ##
##  Refactored by  : Shadow                                                    ##
##  Redesign by    : Shadow                                                    ##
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

use App\Utils\AccessLogger;

include_once("GameEngine/Village.php");
AccessLogger::logRequest();

if(isset($_GET['newdid'])){
	$_SESSION['wid'] = $_GET['newdid'];
	header("Location: ".$_SERVER['PHP_SELF']);
	exit;
}
if($village->resarray['f'.$_GET['id'].'t'] == 24 and $village->currentcel == 0){
	$type = (int)($_GET['type'] ?? 0);
	$level = (int)($village->resarray['f'.$_GET['id']] ?? 0);
	if ($type === 1 || ($type === 2 && $level >= 10)) {
		$cost = $village->getCelebrationCost($type);
		if ($cost['wood'] <= $village->awood && $cost['clay'] <= $village->aclay && $cost['iron'] <= $village->airon && $cost['crop'] <= $village->acrop) {
			$durationTable = ($type === 2) ? $gc : $sc;
			$endtime = ($durationTable[$level] / SPEED) + time();
			$database->modifyResource($village->resarray['vref'], $cost['wood'], $cost['clay'], $cost['iron'], $cost['crop'], 0);
			$database->addCel($village->resarray['vref'], $endtime, $type);
		}
	}
}
header("Location: build.php?id=".$_GET['id']);
exit;