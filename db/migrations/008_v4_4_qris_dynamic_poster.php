<?php

declare(strict_types=1);

use Billas\Database\Migrator;

/**
 * Fitur H (v4.4): QRIS Dinamis Terkunci + Poster BRI R.NET WIFI.
 *
 * Additive-only migration. Seeds poster settings, opts in to optional audit
 * columns, and adds a reconciliation lookup index. Safe to re-run and safe to
 * leave in place on rollback. QRIS_STATIC_PAYLOAD is never stored in the DB.
 */
return static function (PDO $db, Migrator $migrator): void {
    $bool = static function (string $key, bool $default): string {
        $value = getenv($key);
        if ($value === false || $value === '') {
            return $default ? '1' : '0';
        }

        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true) ? '1' : '0';
    };
    $string = static function (string $key, string $default): string {
        $value = getenv($key);

        return $value === false || trim($value) === '' ? $default : trim($value);
    };

    $defaults = [
        'features.qris_dynamic_poster' => $bool('FEATURE_QRIS_DYNAMIC_POSTER', true),
        'qris_dynamic.poster_brand' => $string('QRIS_DYNAMIC_POSTER_BRAND', 'R.NET WIFI'),
        'qris_dynamic.poster_show_nmid' => $bool('QRIS_DYNAMIC_POSTER_SHOW_NMID', true),
        'qris_dynamic.poster_show_base' => $bool('QRIS_DYNAMIC_POSTER_SHOW_BASE', true),
        'qris_dynamic.poster_show_unique' => $bool('QRIS_DYNAMIC_POSTER_SHOW_UNIQUE', true),
        'qris_dynamic.poster_logo_bri' => $string('QRIS_DYNAMIC_POSTER_LOGO_BRI', '/assets/bri.png'),
        'qris_dynamic.poster_logo_danantara' => $string('QRIS_DYNAMIC_POSTER_LOGO_DANANTARA', '/assets/danantara.png'),
        'qris_dynamic.poster_logo_rnet' => $string('QRIS_DYNAMIC_POSTER_LOGO_RNET', '/assets/rnet.png'),
    ];

    $stmt = $db->prepare('INSERT OR IGNORE INTO settings (key, value) VALUES (?, ?)');
    foreach ($defaults as $key => $value) {
        $stmt->execute([$key, $value]);
    }

    // Optional audit columns: code always falls back to payload JSON when absent.
    $migrator->addColumnIfMissing('payment_transactions', 'qris_base_amount', 'INTEGER');
    $migrator->addColumnIfMissing('payment_transactions', 'qris_unique_code', 'INTEGER');

    $migrator->exec(
        'CREATE INDEX IF NOT EXISTS idx_payment_transactions_qris_amount
         ON payment_transactions(gateway, amount, status)'
    );
};
