<?php

namespace App\Services;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorQrCode
{
    public function svg(string $email, string $secret): string
    {
        $google2fa = new Google2FA;
        $provisioningUri = $google2fa->getQRCodeUrl(config('app.name', 'Hive'), $email, $secret);
        $writer = new Writer(new ImageRenderer(new RendererStyle(280, 4), new SvgImageBackEnd));
        $svg = $writer->writeString($provisioningUri);

        return trim((string) preg_replace('/^<\?xml[^>]*>\s*/', '', $svg));
    }
}
