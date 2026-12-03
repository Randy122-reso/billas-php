<?php

declare(strict_types=1);

namespace Billas\Tests\Integration;

use Billas\Domain\CaptivePortalService;
use Billas\Domain\QrisUtil;
use Billas\Domain\ReconciliationService;
use Billas\Support\Csrf;
use Billas\Support\Session;
use Billas\Support\Time;

/**
 * Scenario 14.9 — Fitur H end-to-end regression:
 * invoice 150000, invoice 100000, hotspot web order, and captive WiFi order.
 */
final class QrisScenario149Test extends HttpTestCase
{
    /**
     * @return array{0:string,1:string} session id + CSRF token
     */
    private function customerSession(int $customerId, string $code, string $name): array
    {
        /** @var Session $session */
        $session = $this->service(Session::class);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        session_id(bin2hex(random_bytes(16)));
        $session->start();
        $session->loginCustomer($customerId, $code, $name);
        $sessionId = session_id();
        $csrf = (string) ($_SESSION['_csrf'] ?? '');
        session_write_close();

        return [$sessionId, $csrf];
    }

    /**
     * @return array{0:string,1:string} session id + CSRF token for a fresh guest
     */
    private function guestSession(): array
    {
        /** @var Session $session */
        $session = $this->service(Session::class);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        session_id(bin2hex(random_bytes(16)));
        $session->start();
        $csrf = Csrf::token();
        $sessionId = session_id();
        session_write_close();

        return [$sessionId, $csrf];
    }

    public function testInvoice150000CustomerPortalLoginPayPosterAndReconciliation(): void
    {
        $code = 'SCENARIO150';
        $periodEnd = Time::addDays(Time::today(), 20);
        $customerId = $this->createCustomer([
            'code' => $code,
            'name' => 'Pelanggan Skenario 150',
            'status' => 'isolir',
            'paid_until' => Time::addDays(Time::today(), -10),
            'service_guaranteed_until' => null,
        ]);
        $invoiceId = $this->createInvoice($customerId, [
            'period_end' => $periodEnd,
            'amount' => 150000,
        ]);
        $invoiceNo = (string) $this->scalar('SELECT invoice_no FROM invoices WHERE id = ?', [$invoiceId]);

        // 1. Customer login via the real HTTP route.
        [$guestSessionId, $csrf] = $this->guestSession();
        $login = $this->http('POST', '/portal/login', [
            'session' => $guestSessionId,
            'body' => [
                '_csrf' => $csrf,
                'identifier' => $code,
                'password' => 'pelanggan123',
            ],
        ]);
        self::assertSame(302, $login->getStatusCode());
        self::assertSame('/portal/check', $login->getHeaderLine('Location'));
        $sessionId = session_id();
        self::assertNotSame($guestSessionId, $sessionId);

        // Refresh CSRF from the regenerated customer session.
        /** @var Session $session */
        $session = $this->service(Session::class);
        session_id($sessionId);
        $session->start();
        $csrf = (string) ($_SESSION['_csrf'] ?? '');
        session_write_close();

        // 2. GET /portal/check lists the open invoice; GET /portal/invoice shows Bayar Tagihan.
        $check = $this->http('GET', '/portal/check', ['session' => $sessionId]);
        self::assertSame(200, $check->getStatusCode());
        self::assertStringContainsString($invoiceNo, (string) $check->getBody());

        $invoicePage = $this->http('GET', '/portal/invoice/' . $invoiceId, ['session' => $sessionId]);
        self::assertSame(200, $invoicePage->getStatusCode());
        $invoiceHtml = (string) $invoicePage->getBody();
        self::assertStringContainsString('Bayar tagihan', $invoiceHtml);
        self::assertStringContainsString('/portal/pay/' . $invoiceId, $invoiceHtml);

        // 3. POST /portal/pay/{id} redirects to payment-status.
        $pay = $this->http('POST', '/portal/pay/' . $invoiceId, [
            'session' => $sessionId,
            'body' => [
                '_csrf' => $csrf,
                'gateway' => 'qris_static',
            ],
        ]);
        self::assertSame(302, $pay->getStatusCode());
        $location = $pay->getHeaderLine('Location');
        self::assertMatchesRegularExpression('#^/portal/payment-status/\d+$#', $location);

        $transactionId = (int) substr($location, strrpos($location, '/') + 1);
        $transaction = $this->db()->query('SELECT * FROM payment_transactions WHERE id = ' . $transactionId)->fetch();
        self::assertIsArray($transaction);
        self::assertSame('qris_static', $transaction['gateway']);
        self::assertSame('pending', $transaction['status']);

        $payable = (int) $transaction['amount'];
        self::assertGreaterThanOrEqual(150101, $payable);
        self::assertLessThanOrEqual(150999, $payable);
        self::assertSame(150000, (int) $transaction['qris_base_amount']);
        self::assertSame($payable - 150000, (int) $transaction['qris_unique_code']);

        $payload = json_decode((string) $transaction['payload'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(150000, (int) $payload['base_amount']);
        self::assertSame($payable - 150000, (int) $payload['unique_code']);

        $qr = (string) $transaction['qr_string'];
        self::assertTrue(QrisUtil::isValid($qr));
        $tags = QrisUtil::parse($qr);
        self::assertSame('12', $tags['01']);
        self::assertSame((string) $payable, $tags['54']);

        // 4. Poster displays BRI/Danantara/R.NET, merchant, NMID, locked nominal, base, unique.
        $status = $this->http('GET', $location, ['session' => $sessionId]);
        self::assertSame(200, $status->getStatusCode());
        $html = (string) $status->getBody();
        self::assertStringContainsString('class="qris-poster"', $html);
        self::assertStringContainsString('alt="BRI"', $html);
        self::assertStringContainsString('alt="Danantara"', $html);
        self::assertStringContainsString('R.NET WIFI', $html);
        self::assertStringContainsString('Merchant: <strong>BILLAS TEST</strong>', $html);
        self::assertStringContainsString('DEMO000000000000', $html);
        self::assertStringContainsString(
            'Nominal: Rp ' . number_format($payable, 0, ',', '.') . ' (Terkunci Otomatis)',
            $html
        );
        self::assertStringContainsString('Tagihan: Rp 150.000', $html);
        self::assertStringContainsString(
            'Kode unik: Rp ' . number_format($payable - 150000, 0, ',', '.'),
            $html
        );
        self::assertMatchesRegularExpression('/data:image\/(svg\+xml|png);base64,/', $html);
        self::assertStringNotContainsString($qr, $html);

        // 7. Admin reconciliation lists the reference and rejects the base amount, then accepts payable.
        [$adminSessionId, $adminCsrf] = $this->adminSession();
        $reconciliationPage = $this->http('GET', '/admin/reconciliation', ['session' => $adminSessionId]);
        self::assertSame(200, $reconciliationPage->getStatusCode());
        $reconciliationHtml = (string) $reconciliationPage->getBody();
        self::assertStringContainsString((string) $transaction['merchant_ref'], $reconciliationHtml);
        self::assertStringContainsString(number_format($payable, 0, ',', '.'), $reconciliationHtml);
        self::assertStringContainsString(number_format(150000, 0, ',', '.'), $reconciliationHtml);
        self::assertStringContainsString(number_format($payable - 150000, 0, ',', '.'), $reconciliationHtml);

        $wrong = $this->http('POST', '/admin/reconciliation/confirm', [
            'session' => $adminSessionId,
            'body' => [
                '_csrf' => $adminCsrf,
                'merchant_ref' => (string) $transaction['merchant_ref'],
                'amount' => '150000',
            ],
        ]);
        self::assertSame(302, $wrong->getStatusCode());
        self::assertSame('unpaid', $this->scalar('SELECT status FROM invoices WHERE id = ?', [$invoiceId]));

        $right = $this->http('POST', '/admin/reconciliation/confirm', [
            'session' => $adminSessionId,
            'body' => [
                '_csrf' => $adminCsrf,
                'merchant_ref' => (string) $transaction['merchant_ref'],
                'amount' => (string) $payable,
            ],
        ]);
        self::assertSame(302, $right->getStatusCode());

        // 8. Invoice paid, paid_until + guarantee extended, isolir customer reactivated.
        self::assertSame('paid', $this->scalar('SELECT status FROM invoices WHERE id = ?', [$invoiceId]));
        self::assertSame('paid', $this->scalar('SELECT status FROM payment_transactions WHERE id = ?', [$transactionId]));
        self::assertSame('active', $this->scalar('SELECT status FROM customers WHERE id = ?', [$customerId]));
        self::assertSame($periodEnd, $this->scalar('SELECT paid_until FROM customers WHERE id = ?', [$customerId]));
        self::assertSame($periodEnd, $this->scalar('SELECT service_guaranteed_until FROM customers WHERE id = ?', [$customerId]));
        self::assertGreaterThanOrEqual(1, (int) $this->scalar(
            "SELECT COUNT(*) FROM retry_queue WHERE task_type = 'pppoe_enable' AND status = 'pending'"
        ));
        self::assertGreaterThanOrEqual(1, (int) $this->scalar(
            "SELECT COUNT(*) FROM audit_trail WHERE action = 'reconciliation.confirm'"
        ));
    }

    public function testInvoice100000DynamicLockedAndExactReconciliation(): void
    {
        $periodEnd = Time::addDays(Time::today(), 25);
        $customerId = $this->createCustomer([
            'code' => 'SCENARIO100',
            'name' => 'Pelanggan Skenario 100',
            'status' => 'active',
        ]);
        $invoiceId = $this->createInvoice($customerId, [
            'period_end' => $periodEnd,
            'amount' => 100000,
        ]);
        [$sessionId, $csrf] = $this->customerSession($customerId, 'SCENARIO100', 'Pelanggan Skenario 100');

        $pay = $this->http('POST', '/portal/pay/' . $invoiceId, [
            'session' => $sessionId,
            'body' => ['_csrf' => $csrf, 'gateway' => 'qris_static'],
        ]);
        self::assertSame(302, $pay->getStatusCode());
        $location = $pay->getHeaderLine('Location');
        $transactionId = (int) substr($location, strrpos($location, '/') + 1);
        $transaction = $this->db()->query('SELECT * FROM payment_transactions WHERE id = ' . $transactionId)->fetch();
        self::assertIsArray($transaction);

        $payable = (int) $transaction['amount'];
        self::assertGreaterThanOrEqual(100101, $payable);
        self::assertLessThanOrEqual(100999, $payable);
        self::assertSame(100000, (int) $transaction['qris_base_amount']);
        self::assertSame($payable - 100000, (int) $transaction['qris_unique_code']);

        $tags = QrisUtil::parse((string) $transaction['qr_string']);
        self::assertSame('12', $tags['01']);
        self::assertSame((string) $payable, $tags['54']);
        self::assertTrue(QrisUtil::isValid((string) $transaction['qr_string']));

        $status = $this->http('GET', $location, ['session' => $sessionId]);
        $html = (string) $status->getBody();
        self::assertStringContainsString('Tagihan: Rp 100.000', $html);
        self::assertStringContainsString(
            'Nominal: Rp ' . number_format($payable, 0, ',', '.') . ' (Terkunci Otomatis)',
            $html
        );
        self::assertStringContainsString(
            'Kode unik: Rp ' . number_format($payable - 100000, 0, ',', '.'),
            $html
        );

        /** @var ReconciliationService $reconciliation */
        $reconciliation = $this->service(ReconciliationService::class);
        $result = $reconciliation->confirmTarget((string) $transaction['merchant_ref'], $payable, 'tester', 'MUT-100000');
        self::assertSame('processed', $result['status']);
        self::assertSame('paid', $this->scalar('SELECT status FROM invoices WHERE id = ?', [$invoiceId]));
        self::assertSame($periodEnd, $this->scalar('SELECT service_guaranteed_until FROM customers WHERE id = ?', [$customerId]));
    }

    public function testHotspotWebOrderDynamicPosterAndVoucherAfterReconciliation(): void
    {
        $packageId = $this->createPackage([
            'name' => 'Hotspot Skenario 14.9',
            'price' => 10000,
            'duration_mode' => 'calendar',
            'calendar_days' => 1,
        ]);
        [$sessionId, $csrf] = $this->guestSession();

        $create = $this->http('POST', '/api/pay/create', [
            'session' => $sessionId,
            'body' => ['_csrf' => $csrf, 'package_id' => $packageId],
        ]);
        self::assertSame(200, $create->getStatusCode());
        $json = $this->jsonResponse($create);
        self::assertTrue((bool) ($json['ok'] ?? false));
        $orderId = (string) $json['order']['id'];
        $payable = (int) $json['order']['amount'];
        self::assertGreaterThanOrEqual(10101, $payable);
        self::assertLessThanOrEqual(10999, $payable);

        $order = $this->db()->query("SELECT * FROM orders WHERE id = '" . $orderId . "'")->fetch();
        self::assertIsArray($order);
        self::assertSame('qris_static', $order['gateway']);
        self::assertSame('pending', $order['status']);
        self::assertSame($payable, (int) $order['amount']);
        $payload = json_decode((string) $order['gateway_payload'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(10000, (int) $payload['base_amount']);
        self::assertSame($payable - 10000, (int) $payload['unique_code']);
        $tags = QrisUtil::parse((string) $order['gateway_qr_string']);
        self::assertSame('12', $tags['01']);
        self::assertSame((string) $payable, $tags['54']);
        self::assertTrue(QrisUtil::isValid((string) $order['gateway_qr_string']));

        $qrisPage = $this->http('GET', '/voucher/' . rawurlencode($orderId));
        self::assertSame(200, $qrisPage->getStatusCode());
        $html = (string) $qrisPage->getBody();
        self::assertStringContainsString('class="qris-poster"', $html);
        self::assertStringContainsString('Tagihan: Rp 10.000', $html);
        self::assertStringContainsString(
            'Nominal: Rp ' . number_format($payable, 0, ',', '.') . ' (Terkunci Otomatis)',
            $html
        );
        self::assertStringContainsString(
            'Kode unik: Rp ' . number_format($payable - 10000, 0, ',', '.'),
            $html
        );
        self::assertStringNotContainsString((string) $order['gateway_qr_string'], $html);

        /** @var ReconciliationService $reconciliation */
        $reconciliation = $this->service(ReconciliationService::class);
        $result = $reconciliation->confirmTarget((string) $order['merchant_ref'], $payable, 'tester', 'MUT-HOTSPOT');
        self::assertSame('processed', $result['status']);
        self::assertSame('paid', $this->scalar('SELECT status FROM orders WHERE id = ?', [$orderId]));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM vouchers WHERE order_id = ?', [$orderId]));

        $voucherPage = $this->http('GET', '/voucher/' . rawurlencode($orderId));
        self::assertSame(200, $voucherPage->getStatusCode());
        $voucherHtml = (string) $voucherPage->getBody();
        self::assertStringContainsString('Voucher hotspot Anda', $voucherHtml);
        self::assertStringContainsString('Kode voucher', $voucherHtml);
        self::assertStringContainsString('Password', $voucherHtml);
    }

    public function testCaptiveWifiOrderDynamicPosterAndPasswordAfterReconciliation(): void
    {
        $routerId = $this->createRouter('Captive Scenario Router');
        $packageId = $this->createPackage([
            'name' => 'WiFi Skenario 14.9',
            'price' => 5000,
            'available_on_captive' => 1,
            'mikrotik_profile' => 'hs-scenario',
        ]);

        /** @var CaptivePortalService $captive */
        $captive = $this->service(CaptivePortalService::class);
        $captiveSession = $captive->createSession($routerId, 'RTRWNET', '192.168.88.10', 'AA:BB:CC:DD:14:09');

        $create = $this->http('POST', '/api/wifi/pay/create', [
            'body' => [
                'package_id' => $packageId,
                'session_token' => $captiveSession['session_token'],
                'client_mac' => 'AA:BB:CC:DD:14:09',
            ],
        ]);
        self::assertSame(200, $create->getStatusCode());
        $json = $this->jsonResponse($create);
        self::assertTrue((bool) ($json['ok'] ?? false));
        $orderId = (string) $json['order']['id'];
        $payable = (int) $json['order']['amount'];
        self::assertGreaterThanOrEqual(5101, $payable);
        self::assertLessThanOrEqual(5999, $payable);
        self::assertSame('/api/wifi/status/' . $orderId, (string) $json['status_url']);
        self::assertSame('/wifi/voucher/' . $orderId, (string) $json['voucher_url']);

        $order = $this->db()->query("SELECT * FROM orders WHERE id = '" . $orderId . "'")->fetch();
        self::assertIsArray($order);
        self::assertSame('captive_portal', $order['source']);
        self::assertSame('qris_static', $order['gateway']);
        $payload = json_decode((string) $order['gateway_payload'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(5000, (int) $payload['base_amount']);
        self::assertSame($payable - 5000, (int) $payload['unique_code']);
        $tags = QrisUtil::parse((string) $order['gateway_qr_string']);
        self::assertSame('12', $tags['01']);
        self::assertSame((string) $payable, $tags['54']);
        self::assertTrue(QrisUtil::isValid((string) $order['gateway_qr_string']));

        $qrisPage = $this->http('GET', '/wifi/voucher/' . rawurlencode($orderId));
        self::assertSame(200, $qrisPage->getStatusCode());
        $html = (string) $qrisPage->getBody();
        self::assertStringContainsString('class="qris-poster"', $html);
        self::assertStringContainsString('Tagihan: Rp 5.000', $html);
        self::assertStringContainsString(
            'Nominal: Rp ' . number_format($payable, 0, ',', '.') . ' (Terkunci Otomatis)',
            $html
        );
        self::assertStringContainsString(
            'Kode unik: Rp ' . number_format($payable - 5000, 0, ',', '.'),
            $html
        );
        self::assertStringNotContainsString((string) $order['gateway_qr_string'], $html);

        /** @var ReconciliationService $reconciliation */
        $reconciliation = $this->service(ReconciliationService::class);
        $result = $reconciliation->confirmTarget((string) $order['merchant_ref'], $payable, 'tester', 'MUT-CAPTIVE');
        self::assertSame('processed', $result['status']);
        self::assertSame('paid', $this->scalar('SELECT status FROM orders WHERE id = ?', [$orderId]));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM vouchers WHERE order_id = ?', [$orderId]));
        self::assertSame('paid', $this->scalar(
            'SELECT status FROM captive_portal_sessions WHERE session_token = ?',
            [$captiveSession['session_token']]
        ));

        $voucherPage = $this->http('GET', '/wifi/voucher/' . rawurlencode($orderId));
        self::assertSame(200, $voucherPage->getStatusCode());
        $voucherHtml = (string) $voucherPage->getBody();
        self::assertStringContainsString('Password WiFi Anda', $voucherHtml);
        self::assertStringContainsString('RTRWNET', $voucherHtml);
        self::assertStringContainsString('Password WiFi', $voucherHtml);
    }
}
