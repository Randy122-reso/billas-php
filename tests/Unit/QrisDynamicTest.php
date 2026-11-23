<?php

declare(strict_types=1);

namespace Billas\Tests\Unit;

use Billas\Domain\QrisUtil;
use Billas\Domain\UniqueCodeService;
use Billas\Support\Time;
use Billas\Tests\DatabaseTestCase;

final class QrisDynamicTest extends DatabaseTestCase
{
    private string $sampleStaticPayload = '';

    protected function setUp(): void
    {
        parent::setUp();
        // Standard static QRIS payload
        $this->sampleStaticPayload = QrisUtil::demoPayload('DEMO123456789012', 'BILLAS TEST', 'JAKARTA', '10000');
    }

    public function testWithAmountProducesTag0112Tag54AndValidCrc(): void
    {
        $dynamic = QrisUtil::withAmount($this->sampleStaticPayload, 150055);
        $tags = QrisUtil::parse($dynamic);

        self::assertSame('12', $tags['01']);
        self::assertSame('150055', $tags['54']);
        self::assertTrue(QrisUtil::isValid($dynamic));
        self::assertNotSame(substr($this->sampleStaticPayload, -4), substr($dynamic, -4));
    }

    public function testWithAmountTlvFormatting(): void
    {
        $dynamic150000 = QrisUtil::withAmount($this->sampleStaticPayload, 150000);
        $tags = QrisUtil::parse($dynamic150000);
        self::assertSame('150000', $tags['54']);
        self::assertStringContainsString('5406150000', $dynamic150000);

        $dynamic100022 = QrisUtil::withAmount($this->sampleStaticPayload, 100022);
        $tags100022 = QrisUtil::parse($dynamic100022);
        self::assertSame('100022', $tags100022['54']);
        self::assertStringContainsString('5406100022', $dynamic100022);
    }

    public function testWithoutAmountRestoresStaticTag0111AndRemovesTag54(): void
    {
        $dynamic = QrisUtil::withAmount($this->sampleStaticPayload, 150055);
        $static = QrisUtil::withoutAmount($dynamic);
        $tags = QrisUtil::parse($static);

        self::assertSame('11', $tags['01']);
        self::assertArrayNotHasKey('54', $tags);
        self::assertTrue(QrisUtil::isValid($static));
    }

    public function testCrc16ReturnsFourUppercaseHexCharacters(): void
    {
        $crc = QrisUtil::crc16('000201010212');
        self::assertMatchesRegularExpression('/^[0-9A-F]{4}$/', $crc);
        self::assertSame(4, strlen($crc));
    }

    public function testIsValidRejectsDamagedOrPlaceholderPayload(): void
    {
        self::assertFalse(QrisUtil::isValid(''));
        self::assertFalse(QrisUtil::isValid('INVALID_PAYLOAD'));
        self::assertFalse(QrisUtil::isValid('00020101021163040000'));
    }

    public function testUniqueCodeServiceGeneratesValidRangeAndAvoidsCollision(): void
    {
        /** @var UniqueCodeService $service */
        $service = $this->service(UniqueCodeService::class);
        $base = 150000;
        $payable1 = $service->forPayment($base);

        self::assertGreaterThanOrEqual(150101, $payable1);
        self::assertLessThanOrEqual(150999, $payable1);

        // Insert pending transaction with this payable amount (without foreign key check or with valid invoice)
        $this->db->exec('PRAGMA foreign_keys = OFF');
        $stmt = $this->db->prepare(
            'INSERT INTO payment_transactions (invoice_id, gateway, merchant_ref, amount, status, expires_at, created_at, updated_at)
             VALUES (1, "qris_static", "REF-TEST-1", ?, "pending", ?, ?, ?)'
        );
        $stmt->execute([$payable1, Time::now() + 900, Time::now(), Time::now()]);
        $this->db->exec('PRAGMA foreign_keys = ON');

        // Next payment for same base should avoid payable1
        $payable2 = $service->forPayment($base);
        self::assertNotSame($payable1, $payable2);
        self::assertGreaterThanOrEqual(150101, $payable2);
        self::assertLessThanOrEqual(150999, $payable2);
    }
}
