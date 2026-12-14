<?php

namespace App\Support;

use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

/**
 * mPDF set up the one way the cards and the pad need it. The brand typefaces (Playfair Display, Inter) are used
 * when their .ttf files are in resources/fonts; otherwise the fonts that come with mPDF are used.
 */
class Pdf
{
    /** our name => file per style */
    private const BRAND_FONTS = [
        'playfair' => ['R' => 'PlayfairDisplay-Bold.ttf', 'B' => 'PlayfairDisplay-Bold.ttf'],
        'inter' => ['R' => 'Inter-Regular.ttf', 'B' => 'Inter-SemiBold.ttf'],
    ];

    public static function make(array $options = []): Mpdf
    {
        $tmp = storage_path('app/mpdf');
        if (! is_dir($tmp)) {
            mkdir($tmp, 0775, true);
        }
        $dirs = (new ConfigVariables)->getDefaults()['fontDir'];
        $fonts = (new FontVariables)->getDefaults()['fontdata'];
        foreach (self::BRAND_FONTS as $family => $files) {
            if (static::hasBrandFont($family)) {
                $fonts[$family] = $files;
            }
        }

        return new Mpdf($options + ['mode' => 'utf-8', 'tempDir' => $tmp, 'fontDir' => array_merge($dirs, [resource_path('fonts')]),
            'fontdata' => $fonts, 'default_font' => 'freesans']);
    }

    public static function hasBrandFont(string $family): bool
    {
        foreach (self::BRAND_FONTS[$family] ?? [] as $file) {
            if (! is_file(resource_path('fonts/'.$file))) {
                return false;
            }
        }

        return isset(self::BRAND_FONTS[$family]);
    }

    /** the family to use for headings ("serif") or running text ("sans") */
    public static function family(string $kind): string
    {
        if ($kind === 'serif') {
            return static::hasBrandFont('playfair') ? 'playfair' : 'dejavuserifcondensed';
        }

        return static::hasBrandFont('inter') ? 'inter' : 'freesans';
    }
}
