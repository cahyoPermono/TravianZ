<?php
#################################################################################
##              -= YOU MAY NOT REMOVE OR CHANGE THIS NOTICE =-                 ##
## --------------------------------------------------------------------------- ##
##  Filename       multivillage.tpl                                            ##
##  Developed by:  Dzoki                                                       ##
##  Refactored by: Shadow Incremental Refactor 			                       ##
##  License:       TravianZ Project                                            ##
##  Copyright:     TravianZ (c) 2010-2026. All rights reserved.                ##
##                                                                             ##
##  Incremental Refactor Notes:                                                ##
##  - Preserved original functionality and HTML structure                      ##
##  - Compatible with older PHP 7+ environments                                ##
##  - Removed massive duplicated blocks                                        ##
##  - Added safer GET handling                                                 ##
##  - Reduced repeated count() calls                                           ##
##  - Centralized URL generation                                               ##
##  - Added comments for maintainability                                       ##
##                                                                             ##
#################################################################################

/**
 * ---------------------------------------------------------
 * Default fallback
 * ---------------------------------------------------------
 */
if (!isset($id)) {
    $id = '';
}

/**
 * ---------------------------------------------------------
 * Show multivillage only if user owns >1 village
 * ---------------------------------------------------------
 */
if (count($session->villages) > 1) {

    /**
     * Load villages once
     */
    $returnVillageArray = $database->getArrayMemberVillage($session->uid);

    /**
     * Total village count
     */
    $villageCount = count($session->villages);

    /**
     * Current selected village
     */
    $currentVillage = isset($_SESSION['wid'])
        ? (int)$_SESSION['wid']
        : 0;

    /**
     * -----------------------------------------------------
     * Allowed GET parameters
     * -----------------------------------------------------
     * Keeps original functionality while avoiding
     * duplicated if/else blocks.
     */
    $allowedParams = array(
        'w',
        'r',
        'z',
        'o',
        's',
        'c',
        't',
        'd',
        'aid',
        'uid',
        'vill',
        'id'
    );

    /**
     * -----------------------------------------------------
     * Build extra URL parameters
     * -----------------------------------------------------
     */
    $extraParams = '';

    foreach ($allowedParams as $param) {

        if (isset($_GET[$param]) && $_GET[$param] !== '') {

            /**
             * Keep original special logic:
             * if $id >= 19, preserve internal id
             */
            if ($param == 'id' && $id >= 19) {
                continue;
            }

            $extraParams .= '&' . $param . '=' . urlencode($_GET[$param]);
        }
    }

    /**
     * -----------------------------------------------------
     * Preserve original behavior for internal building id
     * -----------------------------------------------------
     */
    if ($id >= 19) {
        $extraParams = '&id=' . (int)$id;
    }

    /**
     * Load Village Groups
     */
    if (!class_exists('VillageGroups') && file_exists(__DIR__ . '/../GameEngine/VillageGroups.php')) {
        require_once __DIR__ . '/../GameEngine/VillageGroups.php';
    }
    $userGroups = class_exists('VillageGroups') ? VillageGroups::getUserGroups((int)$session->uid) : [];
    $villageGroupMap = class_exists('VillageGroups') ? VillageGroups::getUserVillageGroupMap((int)$session->uid) : [];
    $groupColorMap = [];
    foreach ($userGroups as $ug) {
        $groupColorMap[(int)$ug['id']] = $ug['color'];
    }

?>
<style>
.vg-bar { display:flex; flex-wrap:wrap; gap:3px; margin-top:4px; align-items:center; }
.vg-pill { font-size:10px; padding:1px 6px; border-radius:9px; border:1px solid #c5b79d; background:#f7f2e7; color:#333; cursor:pointer; line-height:1.4; display:inline-flex; align-items:center; gap:3px; }
.vg-pill.active { background:#71d000; border-color:#569e00; color:#fff; font-weight:bold; }
.vg-dot { width:6px; height:6px; border-radius:50%; display:inline-block; flex-shrink:0; }
.vg-manage-btn { font-size:10px; padding:1px 5px; border-radius:4px; border:1px solid #c5b79d; background:#efe7d6; color:#444; cursor:pointer; margin-left:auto; }
.vg-panel { margin-top:6px; padding:6px; background:#f9f6ef; border:1px solid #c5b79d; border-radius:4px; font-size:11px; display:none; }
.vg-panel.open { display:block; }
.vg-row { display:flex; align-items:center; justify-content:space-between; gap:4px; margin-bottom:4px; }
.vg-input { width:105px; font-size:11px; padding:2px 4px; border:1px solid #bbb; border-radius:3px; }
.vg-btn { font-size:10px; padding:2px 6px; border:1px solid #569e00; background:#71d000; color:#fff; border-radius:3px; cursor:pointer; font-weight:bold; }
.vg-del { color:#c0392b; cursor:pointer; font-weight:bold; margin-left:4px; text-decoration:none; }
.vg-assign-list { max-height:140px; overflow-y:auto; margin-top:5px; border-top:1px solid #e0d6c3; padding-top:4px; }
.vg-assign-item { display:flex; align-items:center; justify-content:space-between; gap:4px; margin-bottom:3px; font-size:10px; }
.vg-assign-item select { font-size:10px; max-width:85px; }
</style>
<table id="vlist" cellpadding="1" cellspacing="1">

    <thead>
        <tr>
            <td colspan="3">
                <div style="display:flex;align-items:center;justify-content:space-between;">
                    <a href="dorf3.php" accesskey="9">
                        <?php echo VILLAGES; ?>:
                    </a>
                    <button type="button" class="vg-manage-btn" onclick="tzVgTogglePanel()" title="Kelola Grup Desa">⚙ Grup</button>
                </div>
                <?php if (!empty($userGroups)) : ?>
                <div class="vg-bar" id="tzVgBar">
                    <span class="vg-pill active" data-vg-filter="all" onclick="tzVgFilter('all', this)">Semua</span>
                    <?php foreach ($userGroups as $ug) : ?>
                    <span class="vg-pill" data-vg-filter="<?php echo (int)$ug['id']; ?>" onclick="tzVgFilter('<?php echo (int)$ug['id']; ?>', this)">
                        <span class="vg-dot" style="background:<?php echo htmlspecialchars($ug['color'], ENT_QUOTES, 'UTF-8'); ?>;"></span>
                        <?php echo htmlspecialchars($ug['name'], ENT_QUOTES, 'UTF-8'); ?>
                    </span>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </td>
        </tr>
    </thead>

    <tbody>

<?php
    /**
     * -----------------------------------------------------
     * Render village list
     * -----------------------------------------------------
     */
    for ($i = 0; $i < $villageCount; $i++) {

        /**
         * Safety checks for older PHP versions
         */
        if (!isset($returnVillageArray[$i])) {
            continue;
        }

        $villageData = $returnVillageArray[$i];

        /**
         * Village values
         */
        $villageWref = isset($villageData['wref'])
            ? (int)$villageData['wref']
            : 0;

        $villageName = isset($villageData['name'])
            ? $villageData['name']
            : '';

        $villageX = isset($villageData['x'])
            ? (int)$villageData['x']
            : 0;

        $villageY = isset($villageData['y'])
            ? (int)$villageData['y']
            : 0;

        /**
         * Highlight current village
         */
        $highlight = ($currentVillage == $villageWref)
            ? 'hl'
            : '';

        /**
         * Build village switch URL
         */
        $villageUrl =
            '?newdid=' . $villageWref . $extraParams;

        $vTribe = (int)($villageData['tribe'] ?? 0);
        if ($vTribe <= 0) {
            $vTribe = (int)($session->tribe ?? 1);
        }
        $tribeNames = [
            1 => 'Rom',
            2 => 'Teu',
            3 => 'Gau',
            4 => 'Nat',
            5 => 'Nat',
            6 => 'Hun',
            7 => 'Egy',
            8 => 'Spa',
            9 => 'Vik',
            10 => 'Nus'
        ];
        $tribeBadge = isset($tribeNames[$vTribe]) ? '<span style="font-size:9px;color:#888;font-weight:normal;margin-right:3px;">[' . $tribeNames[$vTribe] . ']</span>' : '';
        $assignedGid = isset($villageGroupMap[$villageWref]) ? (int)$villageGroupMap[$villageWref] : 0;
        $assignedColor = ($assignedGid > 0 && isset($groupColorMap[$assignedGid])) ? $groupColorMap[$assignedGid] : '';
        $vgDotHtml = $assignedColor !== '' ? '<span class="vg-dot" style="background:' . htmlspecialchars($assignedColor, ENT_QUOTES, 'UTF-8') . ';margin-right:3px;vertical-align:middle;"></span>' : '';
?>
        <tr data-vg-id="<?php echo $assignedGid; ?>" data-wref="<?php echo $villageWref; ?>">

            <td class="dot <?php echo $highlight; ?>">
                ●
            </td>

            <td class="link">
                <a href="<?php echo $villageUrl; ?>">
                    <?php echo $vgDotHtml . $tribeBadge . htmlspecialchars($villageName, ENT_QUOTES, 'UTF-8'); ?>
                </a>
            </td>

            <td class="aligned_coords">

                <div class="cox">
                    (<?php echo $villageX; ?>
                </div>

                <div class="pi">
                    |
                </div>

                <div class="coy">
                    <?php echo $villageY; ?>)
                </div>

            </td>

        </tr>

<?php
    }
?>

    </tbody>

</table>

<div class="vg-panel" id="tzVgPanel">
    <div style="font-weight:bold;margin-bottom:4px;color:#444;">Kelola Grup Desa</div>
    <div class="vg-row">
        <input type="text" id="tzVgNewName" class="vg-input" placeholder="Nama grup (mis. Off)" maxlength="24" />
        <input type="color" id="tzVgNewColor" value="#e74c3c" style="width:24px;height:20px;padding:0;border:none;cursor:pointer;" title="Warna grup" />
        <button type="button" class="vg-btn" onclick="tzVgCreate()">+</button>
    </div>
    <?php if (!empty($userGroups)) : ?>
    <div style="display:flex;flex-wrap:wrap;gap:4px;margin-bottom:4px;">
        <?php foreach ($userGroups as $ug) : ?>
        <span style="font-size:10px;background:#efe7d6;padding:1px 5px;border-radius:3px;display:inline-flex;align-items:center;gap:3px;">
            <span class="vg-dot" style="background:<?php echo htmlspecialchars($ug['color'], ENT_QUOTES, 'UTF-8'); ?>;"></span>
            <?php echo htmlspecialchars($ug['name'], ENT_QUOTES, 'UTF-8'); ?>
            <a href="javascript:void(0)" class="vg-del" onclick="tzVgDelete(<?php echo (int)$ug['id']; ?>)" title="Hapus grup">×</a>
        </span>
        <?php endforeach; ?>
    </div>
    <div class="vg-assign-list">
        <?php for ($i = 0; $i < $villageCount; $i++) :
            if (!isset($returnVillageArray[$i])) continue;
            $vWref = (int)$returnVillageArray[$i]['wref'];
            $vName = $returnVillageArray[$i]['name'] ?? '';
            $curGid = isset($villageGroupMap[$vWref]) ? (int)$villageGroupMap[$vWref] : 0;
        ?>
        <div class="vg-assign-item">
            <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:95px;" title="<?php echo htmlspecialchars($vName, ENT_QUOTES, 'UTF-8'); ?>">
                <?php echo htmlspecialchars($vName, ENT_QUOTES, 'UTF-8'); ?>
            </span>
            <select onchange="tzVgAssign(<?php echo $vWref; ?>, this.value)">
                <option value="0">- Tanpa Grup -</option>
                <?php foreach ($userGroups as $ug) : ?>
                <option value="<?php echo (int)$ug['id']; ?>" <?php echo ($curGid === (int)$ug['id']) ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($ug['name'], ENT_QUOTES, 'UTF-8'); ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endfor; ?>
    </div>
    <?php endif; ?>
</div>

<script>
(function() {
    var storageKey = 'tz_vgroup_filter_<?php echo (int)$session->uid; ?>';

    window.tzVgTogglePanel = function() {
        var p = document.getElementById('tzVgPanel');
        if (p) p.classList.toggle('open');
    };

    window.tzVgFilter = function(gid, el) {
        var rows = document.querySelectorAll('#vlist tbody tr[data-vg-id]');
        for (var i = 0; i < rows.length; i++) {
            var rGid = rows[i].getAttribute('data-vg-id');
            rows[i].style.display = (gid === 'all' || rGid === String(gid)) ? '' : 'none';
        }
        var pills = document.querySelectorAll('#tzVgBar .vg-pill');
        for (var j = 0; j < pills.length; j++) {
            pills[j].classList.remove('active');
        }
        if (el) {
            el.classList.add('active');
        } else {
            var targetPill = document.querySelector('#tzVgBar .vg-pill[data-vg-filter="' + gid + '"]');
            if (targetPill) targetPill.classList.add('active');
        }
        try { localStorage.setItem(storageKey, String(gid)); } catch (e) {}
    };

    window.tzVgCreate = function() {
        var nameEl = document.getElementById('tzVgNewName');
        var colorEl = document.getElementById('tzVgNewColor');
        var name = nameEl ? nameEl.value.trim() : '';
        if (!name) return;
        var fd = new FormData();
        fd.append('action', 'create');
        fd.append('name', name);
        fd.append('color', colorEl ? colorEl.value : '#3b82f6');
        fetch('ajax_village_groups.php', { method: 'POST', body: fd })
            .then(function(r) { return r.json(); })
            .then(function(res) { if (res && res.ok) location.reload(); });
    };

    window.tzVgDelete = function(gid) {
        var fd = new FormData();
        fd.append('action', 'delete');
        fd.append('group_id', gid);
        fetch('ajax_village_groups.php', { method: 'POST', body: fd })
            .then(function(r) { return r.json(); })
            .then(function(res) {
                if (res && res.ok) {
                    try {
                        if (localStorage.getItem(storageKey) === String(gid)) {
                            localStorage.setItem(storageKey, 'all');
                        }
                    } catch (e) {}
                    location.reload();
                }
            });
    };

    window.tzVgAssign = function(wref, gid) {
        var fd = new FormData();
        fd.append('action', 'assign');
        fd.append('wref', wref);
        fd.append('group_id', gid);
        fetch('ajax_village_groups.php', { method: 'POST', body: fd })
            .then(function(r) { return r.json(); })
            .then(function(res) { if (res && res.ok) location.reload(); });
    };

    // Restore saved filter on load
    try {
        var saved = localStorage.getItem(storageKey);
        if (saved && saved !== 'all') {
            var pill = document.querySelector('#tzVgBar .vg-pill[data-vg-filter="' + saved + '"]');
            if (pill) {
                window.tzVgFilter(saved, pill);
            }
        }
    } catch (e) {}
})();
</script>

<?php
}
?>