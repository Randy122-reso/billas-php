<?php

declare(strict_types=1);

namespace Billas\Domain;

use Billas\Support\Env;
use Billas\Support\Settings;

/**
 * Fitur H (v4.4): read-only data provider for the QRIS poster wrapper.
 *
 * The poster never generates or modifies a QR. It only exposes safe display
 * fields decoded from the per-transaction qr_string and payload. The full
 * QRIS_STATIC_PAYLOAD is never accepted from the frontend, echoed, stored, or
 * logged; maskPayload() may only be used for operator-facing logs.
 */
final class QrisPosterService
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Env $env,
    ) {
    }

    public function enabled(): bool
    {
        return $this->settings->feature('qris_dynamic_poster');
    }

    /**
     * @param array<string,mixed> $transactionOrOrder row from payment_transactions or orders
     * @param array<string,mixed> $payload decoded gateway payload for that row
     * @return array{
     *   brand:string, merchant:string, nmid:string, base:int, payable:int, unique:int,
     *   demo:bool, show_nmid:bool, show_base:bool, show_unique:bool,
     *   logo_bri:string, logo_bri_exists:bool,
     *   logo_danantara:string, logo_danantara_exists:bool,
     *   logo_rnet:string, logo_rnet_exists:bool
     * }
     */
    public function posterData(array $transactionOrOrder, array $payload): array
    {
        $qr = $this->qrString($transactionOrOrder, $payload);

        $merchant = $this->decodeMerchant($qr);
        $nmid = $this->decodeNmid($qr);

        $brand = trim($this->settings->string('qris_dynamic.poster_brand', $this->env->string('QRIS_DYNAMIC_POSTER_BRAND', 'R.NET WIFI')));
        if ($brand === '') {
            $brand = $merchant !== '' ? $merchant : $this->env->string('WIFI_BRAND_NAME', 'R.NET WIFI');
        }
        if ($merchant === '') {
            $merchant = $brand;
        }

        $payable = (int) ($transactionOrOrder['amount'] ?? 0);
        $base = (int) ($payload['base_amount'] ?? $transactionOrOrder['qris_base_amount'] ?? $payable);
        if ($base <= 0) {
            $base = $payable;
        }
        if ($base > $payable && $payable > 0) {
            $base = $payable;
        }
        $unique = array_key_exists('unique_code', $payload)
            ? max(0, (int) $payload['unique_code'])
            : max(0, $payable - $base);

        $demo = in_array(
            strtolower(trim((string) ($payload['demo'] ?? '0'))),
            ['1', 'true', 'yes', 'on'],
            true
        );

        [$logoBri, $logoBriExists] = $this->logo('qris_dynamic.poster_logo_bri', 'QRIS_DYNAMIC_POSTER_LOGO_BRI', '/assets/bri.png');
        [$logoDanantara, $logoDanantaraExists] = $this->logo('qris_dynamic.poster_logo_danantara', 'QRIS_DYNAMIC_POSTER_LOGO_DANANTARA', '/assets/danantara.png');
        [$logoRnet, $logoRnetExists] = $this->logo('qris_dynamic.poster_logo_rnet', 'QRIS_DYNAMIC_POSTER_LOGO_RNET', '/assets/rnet.png');

        return [
            'brand' => $brand,
            'merchant' => $merchant,
            'nmid' => $nmid,
            'base' => $base,
            'payable' => $payable,
            'unique' => $unique,
            'demo' => $demo,
            'show_nmid' => $this->settings->bool('qris_dynamic.poster_show_nmid', true),
            'show_base' => $this->settings->bool('qris_dynamic.poster_show_base', true),
            'show_unique' => $this->settings->bool('qris_dynamic.poster_show_unique', true),
            'logo_bri' => $logoBri,
            'logo_bri_exists' => $logoBriExists,
            'logo_danantara' => $logoDanantara,
            'logo_danantara_exists' => $logoDanantaraExists,
            'logo_rnet' => $logoRnet,
            'logo_rnet_exists' => $logoRnetExists,
        ];
    }

    /** Merchant display name from Tag 59 of the per-transaction QR. */
    public function decodeMerchant(string $qrString): string
    {
        if ($qrString === '') {
            return '';
        }
        $tag59 = QrisUtil::parse($qrString)['59'] ?? '';

        return trim((string) $tag59);
    }

    /** NMID from Tag 26 sub-tag 01 of the per-transaction QR. */
    public function decodeNmid(string $qrString): string
    {
        if ($qrString === '') {
            return '';
        }
        $tags = QrisUtil::parse($qrString);
        $merchantAccount = (string) ($tags['26'] ?? '');
        if ($merchantAccount === '') {
            return '';
        }
        $sub = QrisUtil::parse($merchantAccount);

        return trim((string) ($sub['01'] ?? ''));
    }

    /**
     * Safe operator log line. Never returns the full payload or complete NMID;
     * only Tag 01/54/59, a masked NMID and the CRC validity flag.
     */
    public function maskPayload(string $payload): string
    {
        if ($payload === '') {
            return '';
        }
        $tags = QrisUtil::parse($payload);
        $parts = [];
        foreach (['01', '54', '59'] as $tag) {
            if (isset($tags[$tag])) {
                $parts[] = $tag . '=' . $tags[$tag];
            }
        }
        $nmid = $this->decodeNmid($payload);
        if ($nmid !== '') {
            $parts[] = 'nmid=' . $this->maskNmid($nmid);
        }
        $parts[] = 'crc_valid=' . (QrisUtil::isValid($payload) ? 'yes' : 'no');

        return implode(' ', $parts);
    }

    public function maskNmid(string $nmid): string
    {
        $nmid = trim($nmid);
        $length = strlen($nmid);
        if ($length === 0) {
            return '';
        }
        if ($length <= 6) {
            return str_repeat('•', max(0, $length - 2)) . substr($nmid, -2);
        }

        return substr($nmid, 0, 4) . str_repeat('•', $length - 8) . substr($nmid, -4);
    }

    public function formatRupiah(int $amount): string
    {
        return 'Rp ' . number_format($amount, 0, ',', '.');
    }

    /**
     * Health/admin status. Shows presence booleans and masked NMID only.
     *
     * @return array{
     *   enabled:bool, configured:bool, payload_present:bool, demo:bool,
     *   merchant:string, nmid_masked:string, unique_code:bool,
     *   poster_enabled:bool, reason:string
     * }
     */
    public function status(): array
    {
        $payload = $this->env->string('QRIS_STATIC_PAYLOAD');
        $merchantId = $this->env->string('QRIS_STATIC_MERCHANT_ID');
        $enabled = $this->env->bool('QRIS_STATIC_ENABLED', true);
        $configured = $enabled && ($payload !== '' || $merchantId !== '' || $this->env->isLocal());
        $demo = $enabled && $payload === '';

        $merchant = '';
        $nmid = '';
        if ($payload !== '') {
            $merchant = $this->decodeMerchant($payload);
            $nmid = $this->decodeNmid($payload);
        } elseif ($configured) {
            $demoPayload = QrisUtil::demoPayload(
                $merchantId,
                $this->env->string('QRIS_STATIC_MERCHANT_NAME'),
                $this->env->string('QRIS_STATIC_CITY'),
                $this->env->string('QRIS_STATIC_POSTAL')
            );
            $merchant = $this->decodeMerchant($demoPayload);
            $nmid = $this->decodeNmid($demoPayload);
        }

        $reason = '';
        if (!$enabled) {
            $reason = 'QRIS_STATIC_ENABLED=false';
        } elseif ($this->env->isProduction() && $payload === '' && $merchantId === '') {
            $reason = 'QRIS_STATIC_PAYLOAD kosong';
        }

        return [
            'enabled' => $enabled,
            'configured' => $configured,
            'payload_present' => $payload !== '',
            'demo' => $demo,
            'merchant' => $merchant,
            'nmid_masked' => $this->maskNmid($nmid),
            'unique_code' => $this->env->bool('QRIS_STATIC_UNIQUE_CODE', true),
            'poster_enabled' => $this->enabled(),
            'reason' => $reason,
        ];
    }

    /** @param array<string,mixed> $row @param array<string,mixed> $payload */
    private function qrString(array $row, array $payload): string
    {
        $qr = (string) ($row['qr_string'] ?? $row['gateway_qr_string'] ?? '');
        if ($qr === '') {
            $qr = (string) ($payload['qr_string'] ?? '');
        }

        return $qr;
    }

    /** @return array{0:string,1:bool} */
    private function logo(string $settingKey, string $envKey, string $default): array
    {
        $path = trim($this->settings->string($settingKey, $this->env->string($envKey, $default)));
        if ($path === '') {
            return ['', false];
        }
        $relative = ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
        $exists = is_file($this->env->path('public' . DIRECTORY_SEPARATOR . $relative));

        return [$path, $exists];
    }
}
