<?php

namespace App\Support;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Renderer\Color\Rgb;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\Fill;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * Server-rendered QR codes (bacon/bacon-qr-code, installed with Fortify).
 * Always dark modules on white with a quiet zone, so phone cameras read
 * them in dark mode too. Returned as a data: URI for an <img>, which the
 * Content-Security-Policy allows (img-src data:) and which never puts
 * markup into the page.
 */
final class QrCode
{
    public static function svg(string $text, int $size = 240): string
    {
        $svg = (new Writer(
            new ImageRenderer(
                new RendererStyle($size, 2, null, null, Fill::uniformColor(new Rgb(255, 255, 255), new Rgb(17, 24, 39))),
                new SvgImageBackEnd,
            ),
        ))->writeString($text, Encoder::DEFAULT_BYTE_MODE_ENCODING, ErrorCorrectionLevel::M());

        return trim($svg);
    }

    public static function dataUri(string $text, int $size = 240): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode(self::svg($text, $size));
    }
}
