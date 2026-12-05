<?php

namespace Tests\Feature\Services;

use App\Services\TwoFactorQrCode;
use Tests\TestCase;

class TwoFactorQrCodeTest extends TestCase
{
    public function test_qr_code_is_svg_without_xml_declaration(): void
    {
        $svg = app(TwoFactorQrCode::class)->svg('operator@hive.test', 'JBSWY3DPEHPK3PXP');

        $this->assertStringStartsWith('<svg', $svg);
        $this->assertStringContainsString('</svg>', $svg);
        $this->assertStringNotContainsString('<?xml', $svg);
    }
}
