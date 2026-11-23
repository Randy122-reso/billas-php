<?php

declare(strict_types=1);

namespace Billas\Tests\Unit;

use Billas\Domain\QrisPosterService;
use Billas\Domain\QrisUtil;
use Billas\Tests\DatabaseTestCase;

final class QrisPosterServiceTest extends DatabaseTestCase
{
    private QrisPosterService $poster;

    protected function setUp(): void
    {
        parent::setUp();
        $this->poster = $this->service(QrisPosterService::class);
    }

    public function testDecodeMerchantAndNmid(): void
    {
        $payload = QrisUtil::demoPayload('ID1026615279829', 'R.NET WIFI', 'SURABAYA', '60000');
        self::assertSame('R.NET WIFI', $this->poster->decodeMerchant($payload));
        self::assertSame('ID1026615279829', $this->poster->decodeNmid($payload));
    }

    public function testPosterDataExtraction(): void
    {
        $payload = [
            'base_amount' => 150000,
            'unique_code' => 55,
            'demo' => false,
        ];
        $qr = QrisUtil::withAmount(
            QrisUtil::demoPayload('ID1026615279829', 'R.NET WIFI', 'SURABAYA', '60000'),
            150055
        );
        $transaction = [
            'amount' => 150055,
            'qr_string' => $qr,
            'qris_base_amount' => 150000,
            'qris_unique_code' => 55,
        ];

        $data = $this->poster->posterData($transaction, $payload);

        self::assertSame('R.NET WIFI', $data['merchant']);
        self::assertSame('ID1026615279829', $data['nmid']);
        self::assertSame(150000, $data['base']);
        self::assertSame(150055, $data['payable']);
        self::assertSame(55, $data['unique']);
        self::assertFalse($data['demo']);
        self::assertTrue($data['show_nmid']);
        self::assertTrue($data['show_base']);
        self::assertTrue($data['show_unique']);
    }

    public function testPosterDataFallbackToBrandWhenTag59Empty(): void
    {
        $data = $this->poster->posterData(
            ['amount' => 100000, 'qr_string' => ''],
            ['base_amount' => 100000]
        );

        self::assertSame('R.NET WIFI', $data['brand']);
        self::assertSame('R.NET WIFI', $data['merchant']);
        self::assertSame('', $data['nmid']);
    }

    public function testMaskPayloadNeverRevealsFullPayload(): void
    {
        $payload = QrisUtil::demoPayload('ID1026615279829', 'R.NET WIFI', 'SURABAYA', '60000');
        $masked = $this->poster->maskPayload($payload);

        self::assertStringContainsString('01=', $masked);
        self::assertStringContainsString('59=R.NET WIFI', $masked);
        self::assertStringContainsString('nmid=ID10', $masked);
        self::assertStringNotContainsString('ID1026615279829', $masked);
        self::assertStringEndsWith('9829 crc_valid=yes', $masked);
        self::assertNotSame($payload, $masked);
    }

    public function testFormatRupiah(): void
    {
        self::assertSame('Rp 150.055', $this->poster->formatRupiah(150055));
        self::assertSame('Rp 100.000', $this->poster->formatRupiah(100000));
    }
}
