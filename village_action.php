<?php

#################################################################################
##              -= YOU MAY NOT REMOVE OR CHANGE THIS NOTICE =-                 ##
## --------------------------------------------------------------------------- ##
##  Filename       : village_action.php                                        ##
##  Type           : Action handler for Weather & Plague mechanics             ##
##  Purpose        : Processes traditional herbal cures, quarantine toggles    ##
## --------------------------------------------------------------------------- ##
##  Project        : TravianZ                                                  ##
##  License        : TravianZ Project                                          ##
##  Copyright      : TravianZ (c) 2010-2026. All rights reserved.              ##
#################################################################################

include_once("GameEngine/Session.php");
include_once("GameEngine/Village.php");
include_once("GameEngine/Weather.php");
include_once("GameEngine/Plague.php");
include_once("GameEngine/Ormas.php");

if (!$session->logged_in) {
    header("Location: login.php");
    exit;
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$wid = (int)($village->wid ?? $_SESSION['wid'] ?? 0);

// Verify ownership
$owner = (int)$database->getVillageField($wid, 'owner');
if ($wid > 0 && $owner === (int)$session->uid) {
    if ($action === 'cure_plague') {
        $result = Plague::applyTraditionalMedicine($wid, $session->uid);
        $_SESSION['weather_plague_msg'] = $result['message'];
        $_SESSION['weather_plague_type'] = $result['success'] ? 'success' : 'error';
    } elseif ($action === 'toggle_quarantine') {
        Plague::toggleQuarantine($wid);
        $plague = Plague::getVillagePlague($wid);
        $isQ = !empty($plague['quarantine']);
        $_SESSION['weather_plague_msg'] = $isQ 
            ? 'Desa berhasil dikarantina! Pasar luar ditutup & produksi melambat -15%, namun eskalasi serta penularan wabah ke desa lain dihentikan.' 
            : 'Karantina telah dicabut! Warga dan pedagang kembali beraktivitas, namun waspadai risiko penularan & kenaikan level wabah.';
        $_SESSION['weather_plague_type'] = 'info';
    } elseif ($action === 'ormas_bribe') {
        $res = Ormas::bribeOrmas($wid, (int)$session->uid);
        $_SESSION['ormas_msg'] = $res['message'];
        $_SESSION['ormas_msg_type'] = $res['success'] ? 'success' : 'error';
    } elseif ($action === 'ormas_fight') {
        $res = Ormas::fightOrmas($wid, (int)$session->uid);
        $_SESSION['ormas_msg'] = $res['message'];
        $_SESSION['ormas_msg_type'] = $res['success'] ? 'success' : 'error';
    }
}

$ref = $_SERVER['HTTP_REFERER'] ?? 'dorf1.php';
header("Location: " . $ref);
exit;
