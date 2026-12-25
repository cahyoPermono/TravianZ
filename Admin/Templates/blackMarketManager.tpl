<?php
if ($_SESSION['access'] < ADMIN) die("Access Denied: You are not Admin!");

require_once __DIR__ . '/../../GameEngine/BlackMarket.php';

$bmMsg = '';
$bmMsgType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_bm_fee') {
    if (function_exists('csrf_verify') && !csrf_verify()) {
        $bmMsg = 'Token keamanan (CSRF) tidak valid. Silakan muat ulang halaman.';
        $bmMsgType = 'error';
    } else {
        $newFee = isset($_POST['launder_fee_percent']) ? (int)$_POST['launder_fee_percent'] : BlackMarket::LAUNDER_FEE_PERCENT;
        $newFee = max(0, min(99, $newFee));
        if (BlackMarket::setLaunderFeePercent($newFee)) {
            $bmMsg = "Biaya konversi (pencucian sumber daya) Pasar Gelap berhasil diubah menjadi {$newFee}% (pemain menerima " . (100 - $newFee) . "%).";
            $bmMsgType = 'success';
        } else {
            $bmMsg = 'Gagal menyimpan pengaturan ke database.';
            $bmMsgType = 'error';
        }
    }
}

$currentFee = BlackMarket::getLaunderFeePercent();
?>

<style>
.bm-wrap { font-family: Arial, sans-serif; color: #333; max-width: 720px; }
.bm-card { background: #fff; border: 1px solid #d1d5db; border-radius: 6px; padding: 16px; margin-bottom: 16px; box-shadow: 0 1px 2px rgba(0,0,0,0.05); }
.bm-title { margin: 0 0 8px 0; font-size: 16px; color: #78350f; }
.bm-alert-success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; padding: 10px 14px; border-radius: 4px; margin-bottom: 12px; }
.bm-alert-error { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; padding: 10px 14px; border-radius: 4px; margin-bottom: 12px; }
.bm-btn { background: #92400e; color: #fff; border: none; padding: 8px 16px; border-radius: 4px; font-weight: bold; cursor: pointer; }
.bm-btn:hover { background: #78350f; }
</style>

<div class="bm-wrap">
    <h2 class="bm-title">🏴‍☠️ Black Market Manager (Pengaturan Pasar Gelap)</h2>
    <p style="font-size: 12px; color: #555; margin-top: 0;">
        Atur persentase biaya konversi (pencucian sumber daya) Pasar Gelap langsung dari panel admin tanpa perlu deploy ulang.
    </p>

    <?php if ($bmMsg !== ''): ?>
        <div class="<?php echo $bmMsgType === 'success' ? 'bm-alert-success' : 'bm-alert-error'; ?>">
            <?php echo htmlspecialchars($bmMsg); ?>
        </div>
    <?php endif; ?>

    <div class="bm-card">
        <form method="post" action="admin.php?p=blackMarketManager">
            <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
            <input type="hidden" name="action" value="save_bm_fee">

            <label for="launder_fee_percent" style="display: block; font-weight: bold; font-size: 13px; margin-bottom: 6px;">
                Biaya Konversi / Pencucian Sumber Daya (%)
            </label>
            <div style="display: flex; align-items: center; gap: 10px; margin-bottom: 10px;">
                <input
                    type="number"
                    id="launder_fee_percent"
                    name="launder_fee_percent"
                    min="0"
                    max="99"
                    value="<?php echo (int)$currentFee; ?>"
                    style="width: 90px; padding: 6px; font-size: 14px; border: 1px solid #bbb; border-radius: 4px;"
                    required
                >
                <span style="font-size: 12px; color: #555;">
                    % (Pemain menerima <b><?php echo (int)(100 - $currentFee); ?>%</b> hasil bersih. Default kode: <?php echo (int)BlackMarket::LAUNDER_FEE_PERCENT; ?>%)
                </span>
            </div>

            <button type="submit" class="bm-btn">Simpan Pengaturan</button>
        </form>
    </div>
</div>
