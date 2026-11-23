<?php
/**
 * Fitur H (v4.4): QRIS Dinamis Terkunci poster wrapper.
 *
 * Receives only pre-computed poster data and a qr_data_uri. It never receives
 * or renders a raw qr_string / QRIS_STATIC_PAYLOAD.
 *
 * @var array<string,mixed> $poster
 * @var string $qr_data_uri
 * @var array<string,mixed> $poster_poll
 */
$posterPoll = $poster_poll ?? [];
$showNmid = !empty($poster['show_nmid']) && (string) ($poster['nmid'] ?? '') !== '';
$showBase = !empty($poster['show_base']) && (int) ($poster['base'] ?? 0) > 0;
$showUnique = !empty($poster['show_unique']) && (int) ($poster['unique'] ?? 0) > 0;
$brand = (string) ($poster['brand'] ?? 'R.NET WIFI');
$merchant = (string) ($poster['merchant'] ?? $brand);
$payable = (int) ($poster['payable'] ?? 0);
$base = (int) ($poster['base'] ?? 0);
$unique = (int) ($poster['unique'] ?? 0);
$logoBri = (string) ($poster['logo_bri'] ?? '');
$logoDanantara = (string) ($poster['logo_danantara'] ?? '');
$logoRnet = (string) ($poster['logo_rnet'] ?? '');
?>
<div class="qris-poster"
     <?php if (!empty($posterPoll['qris'])): ?>data-qris-poll data-status-url="<?= e((string) ($posterPoll['status_url'] ?? '')) ?>" data-redirect-url="<?= e((string) ($posterPoll['redirect_url'] ?? '')) ?>" data-expires-at="<?= (int) ($posterPoll['expires_at'] ?? 0) ?>"<?php endif; ?>
     <?php if (!empty($posterPoll['wifi'])): ?>data-wifi-qris data-status-url="<?= e((string) ($posterPoll['status_url'] ?? '')) ?>" data-voucher-url="<?= e((string) ($posterPoll['voucher_url'] ?? '')) ?>" data-expires-at="<?= (int) ($posterPoll['expires_at'] ?? 0) ?>"<?php endif; ?>>
    <div class="qris-poster-head">
        <?php if (!empty($poster['logo_bri_exists']) && $logoBri !== ''): ?>
            <img class="qris-poster-logo qris-poster-logo-bri" src="<?= e(billas_url($logoBri)) ?>" alt="BRI">
        <?php else: ?>
            <span class="qris-poster-logo-text">BRI</span>
        <?php endif; ?>
        <div class="qris-poster-brand">
            <strong><?= e($brand) ?></strong>
            <span>QRIS Pembayaran Tagihan</span>
        </div>
        <?php if (!empty($poster['logo_danantara_exists']) && $logoDanantara !== ''): ?>
            <img class="qris-poster-logo qris-poster-logo-danantara" src="<?= e(billas_url($logoDanantara)) ?>" alt="Danantara">
        <?php else: ?>
            <span class="qris-poster-logo-text">Danantara</span>
        <?php endif; ?>
    </div>

    <?php if (!empty($poster['demo'])): ?>
        <div class="qris-poster-demo" role="status">DEMO — Jangan Bayar</div>
    <?php endif; ?>

    <div class="qris-poster-qr">
        <img src="<?= e($qr_data_uri) ?>" alt="QRIS <?= e($brand) ?>" width="340" height="340">
    </div>

    <div class="qris-poster-merchant">
        <div>Merchant: <strong><?= e($merchant) ?></strong></div>
        <?php if ($showNmid): ?>
            <div>NMID: <span class="mono"><?= e((string) $poster['nmid']) ?></span></div>
        <?php endif; ?>
    </div>

    <div class="qris-poster-amount">Nominal: <?= e('Rp ' . number_format($payable, 0, ',', '.')) ?> (Terkunci Otomatis)</div>

    <div class="qris-poster-note">
        <?php if ($showBase): ?>
            Tagihan: <?= e('Rp ' . number_format($base, 0, ',', '.')) ?><br>
        <?php endif; ?>
        <?php if ($showUnique): ?>
            Kode unik: <?= e('Rp ' . number_format($unique, 0, ',', '.')) ?>, untuk pencocokan otomatis.<br>
        <?php endif; ?>
        Bayar dengan nominal tepat. Jangan ubah nominal di e-wallet.
    </div>

    <div class="qris-poster-foot">
        <span>Scan dengan GoPay, OVO, atau M-Banking</span>
        <?php if (!empty($poster['logo_rnet_exists']) && $logoRnet !== ''): ?>
            <img class="qris-poster-logo-rnet" src="<?= e(billas_url($logoRnet)) ?>" alt="<?= e($brand) ?>">
        <?php else: ?>
            <span><?= e($brand) ?></span>
        <?php endif; ?>
    </div>
</div>
