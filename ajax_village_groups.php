<?php
include_once("GameEngine/Village.php");
require_once("GameEngine/VillageGroups.php");

header('Content-Type: application/json; charset=utf-8');

if (!isset($session) || !$session->logged_in || (int)$session->uid <= 0) {
    echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
    exit;
}

$uid = (int)$session->uid;
$action = isset($_POST['action']) ? trim($_POST['action']) : '';

switch ($action) {
    case 'create':
        $name = isset($_POST['name']) ? (string)$_POST['name'] : '';
        $color = isset($_POST['color']) ? (string)$_POST['color'] : '#3b82f6';
        $id = VillageGroups::createGroup($uid, $name, $color);
        if ($id) {
            echo json_encode([
                'ok' => true,
                'id' => $id,
                'groups' => VillageGroups::getUserGroups($uid),
            ]);
        } else {
            echo json_encode(['ok' => false, 'error' => 'Nama grup tidak valid']);
        }
        break;

    case 'delete':
        $groupId = isset($_POST['group_id']) ? (int)$_POST['group_id'] : 0;
        $ok = VillageGroups::deleteGroup($uid, $groupId);
        echo json_encode([
            'ok' => $ok,
            'groups' => VillageGroups::getUserGroups($uid),
            'map' => VillageGroups::getUserVillageGroupMap($uid),
        ]);
        break;

    case 'assign':
        $wref = isset($_POST['wref']) ? (int)$_POST['wref'] : 0;
        $groupId = isset($_POST['group_id']) ? (int)$_POST['group_id'] : 0;
        $ok = VillageGroups::assignVillage($uid, $wref, $groupId);
        echo json_encode([
            'ok' => $ok,
            'map' => VillageGroups::getUserVillageGroupMap($uid),
        ]);
        break;

    default:
        echo json_encode([
            'ok' => true,
            'groups' => VillageGroups::getUserGroups($uid),
            'map' => VillageGroups::getUserVillageGroupMap($uid),
        ]);
        break;
}
