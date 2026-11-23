<?php

declare(strict_types=1);

namespace Billas\Tests\Integration;

use Billas\Domain\PaymentService;
use Billas\Domain\QrisPosterService;
use Billas\Domain\QrisUtil;
use Billas\Domain\ReconciliationService;
use Billas\Domain\UniqueCodeService;
use Billas\Support\Time;
use RuntimeException;

final class QrisDynamicFlowTest extends HttpTestCase
{
    public function testInvoiceQrisDynamicPaymentFlowAndPosterRender(): void
    {
        $customerId = $this->createCustomer(['status' => 'active', 'username' => 'user01']);
        $periodEnd = Time::addDays(Time::today(), 30);
        $invoiceId = $this->createInvoice($customerId, [
            'period_end' => $periodEnd,
            'amount' => 150000,
        ]);

        $stmt = $this->db->prepare('SELECT * FROM invoices WHERE id = ?');
        $stmt->execute([$invoiceId]);
        $invoice = $stmt->fetch();

        $stmtCust = $this->db->prepare('SELECT * FROM customers WHERE id = ?');
        $stmtCust->execute([$customerId]);
        $customer = $stmtCust->fetch();

        /** @var PaymentService $payments */
        $payments = $this->service(PaymentService::class);

        // Create payment transaction using qris_static
        $paymentResult = $payments->createInvoicePayment($invoice, $customer, 'qris_static');
        $transaction = $paymentResult['transaction'];

        self::assertSame('qris_static', $transaction['gateway']);
        self::assertSame('pending', $transaction['status']);

        // Base amount should be 150000, payable amount should be 150101..150999 (with unique code)
        $payable = (int) $transaction['amount'];
        self::assertGreaterThanOrEqual(150101, $payable);
        self::assertLessThanOrEqual(150999, $payable);

        $payload = json_decode((string) $transaction['payload'], true);
        self::assertIsArray($payload);
        self::assertSame(150000, (int) $payload['base_amount']);
        self::assertSame($payable - 150000, (int) $payload['unique_code']);

        // Check QR string validity and TLV tags
        $qr = (string) $transaction['qr_string'];
        self::assertNotEmpty($qr);
        self::assertTrue(QrisUtil::isValid($qr));
        $tags = QrisUtil::parse($qr);
        self::assertSame('12', $tags['01']); // Dynamic locked
        self::assertSame((string) $payable, $tags['54']); // Payable amount in Tag 54

        // Customer accesses /portal/payment-status/{id}
        // Log in as customer
        $session = $this->service(\Billas\Support\Session::class);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        session_id(bin2hex(random_bytes(16)));
        $session->start();
        $session->loginCustomer($customerId, 'CUST01', 'user01');
        $customerSessionId = session_id();
        session_write_close();

        $response = $this->http('GET', '/portal/payment-status/' . $transaction['id'], [
            'session' => $customerSessionId,
        ]);

        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();

        // Must render poster elements
        self::assertStringContainsString('class="qris-poster"', $html);
        self::assertStringContainsString('Nominal: Rp ' . number_format($payable, 0, ',', '.') . ' (Terkunci Otomatis)', $html);
        self::assertStringContainsString('Tagihan: Rp 150.000', $html);
        self::assertStringContainsString('Kode unik: Rp ' . number_format($payable - 150000, 0, ',', '.'), $html);
        // Raw qr_string should never be echoed as plain text in HTML
        self::assertStringNotContainsString($qr, $html);
        // Should contain qr_data_uri (svg or png data uri)
        self::assertMatchesRegularExpression('/data:image\/(svg\+xml|png);base64,/', $html);
    }

    public function testReconciliationRejectsAmountMismatchAndAcceptsExactPayable(): void
    {
        $customerId = $this->createCustomer(['status' => 'active']);
        $periodEnd = Time::addDays(Time::today(), 30);
        $invoiceId = $this->createInvoice($customerId, [
            'period_end' => $periodEnd,
            'amount' => 150000,
        ]);

        $stmt = $this->db->prepare('SELECT * FROM invoices WHERE id = ?');
        $stmt->execute([$invoiceId]);
        $invoice = $stmt->fetch();

        $stmtCust = $this->db->prepare('SELECT * FROM customers WHERE id = ?');
        $stmtCust->execute([$customerId]);
        $customer = $stmtCust->fetch();

        /** @var PaymentService $payments */
        $payments = $this->service(PaymentService::class);
        $paymentResult = $payments->createInvoicePayment($invoice, $customer, 'qris_static');
        $transaction = $paymentResult['transaction'];
        $payable = (int) $transaction['amount'];
        $merchantRef = (string) $transaction['merchant_ref'];

        /** @var ReconciliationService $reconciliation */
        $reconciliation = $this->service(ReconciliationService::class);

        // Attempting to confirm with base amount (150000) instead of payable must fail
        try {
            $reconciliation->confirmTarget($merchantRef, 150000, 'admin', 'MUT-1');
            self::fail('Expected exception for amount mismatch');
        } catch (\Throwable $e) {
            self::assertStringContainsString('Nominal harus sama persis', $e->getMessage());
        }

        // Confirming with exact payable amount must succeed
        $result = $reconciliation->confirmTarget($merchantRef, $payable, 'admin', 'MUT-EXACT');
        self::assertSame('processed', $result['status']);
        self::assertSame('paid', $this->scalar('SELECT status FROM payment_transactions WHERE id = ?', [$transaction['id']]));
        self::assertSame('paid', $this->scalar('SELECT status FROM invoices WHERE id = ?', [$invoiceId]));
    }

    public function testPosterCanBeDisabledViaSetting(): void
    {
        $customerId = $this->createCustomer(['status' => 'active', 'username' => 'user02']);
        $invoiceId = $this->createInvoice($customerId, ['amount' => 100000]);

        // Disable poster feature in settings
        $this->db->exec("UPDATE settings SET value = '0' WHERE key = 'features.qris_dynamic_poster'");

        $stmt = $this->db->prepare('SELECT * FROM invoices WHERE id = ?');
        $stmt->execute([$invoiceId]);
        $invoice = $stmt->fetch();

        $stmtCust = $this->db->prepare('SELECT * FROM customers WHERE id = ?');
        $stmtCust->execute([$customerId]);
        $customer = $stmtCust->fetch();

        /** @var PaymentService $payments */
        $payments = $this->service(PaymentService::class);
        $paymentResult = $payments->createInvoicePayment($invoice, $customer, 'qris_static');
        $transaction = $paymentResult['transaction'];

        $session = $this->service(\Billas\Support\Session::class);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        session_id(bin2hex(random_bytes(16)));
        $session->start();
        $session->loginCustomer($customerId, 'CUST02', 'user02');
        $customerSessionId = session_id();
        session_write_close();

        $response = $this->http('GET', '/portal/payment-status/' . $transaction['id'], [
            'session' => $customerSessionId,
        ]);

        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();

        // Poster class should NOT be present; standard qr-box should be rendered
        self::assertStringNotContainsString('class="qris-poster"', $html);
        self::assertStringContainsString('class="qr-box"', $html);
    }
}
