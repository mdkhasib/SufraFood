<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\Letter;
use App\Models\User;
use App\Support\Features;
use App\Support\Pdf;

/** A letter on the company pad: logo at the top, contact bar and brands at the foot of every page. */
class LetterPad
{
    /** make the letter and give it its reference number: [Letter, pdf bytes] */
    public static function write(User $by, string $subject, string $body, ?string $to, string $language = 'en'): array
    {
        $letter = Letter::create(['reference' => Numbering::next('SF-LTR', 'letters', 'reference'), 'user_id' => $by->id,
            'recipient' => $to, 'subject' => $subject, 'language' => $language]);
        Audit::log('letter.create', $letter, null, ['reference' => $letter->reference, 'subject' => $subject]);

        return [$letter, static::pdf($letter, $body, $by)];
    }

    /** a PDF of the letter, or of the empty pad */
    public static function pdf(?Letter $letter = null, ?string $body = null, ?User $by = null): string
    {
        $pdf = Pdf::make(['format' => 'A4', 'margin_left' => 18, 'margin_right' => 18, 'margin_top' => 42, 'margin_bottom' => 46,
            'margin_header' => 12, 'margin_footer' => 5, 'autoScriptToLang' => true, 'autoLangToFont' => true]);
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES);

        $pdf->imageVars['logo'] = file_get_contents(public_path('img/brand/logo.png'));
        $pdf->SetHTMLHeader('<img src="var:logo" style="width:56mm">');

        $brands = '';
        foreach (Brand::where('active', true)->orderBy('sort')->get() as $i => $b) {
            if ($f = $b->logoFile()) {
                $pdf->imageVars['b'.$i] = file_get_contents($f);
                $brands .= '<td style="text-align:center;vertical-align:middle"><img src="var:b'.$i.'" style="height:8mm"></td>';
            }
        }
        $bar = array_filter([Features::setting('company.phone'), Features::setting('company.email'), Features::setting('company.address')]);
        $pdf->SetHTMLFooter('<table width="100%" style="background-color:#5FC41B;border-collapse:collapse"><tr>'
            .implode('', array_map(fn ($v) => '<td style="padding:2.2mm 2mm;text-align:center;font-size:8pt;color:#09402C">'.$e($v).'</td>', $bar))
            .'</tr></table><div style="font-size:7pt;font-weight:bold;color:#09402C;margin-top:1.5mm;border-bottom:0.2mm solid #09402C">Our Brands :</div>'
            .'<table width="100%" style="margin-top:1mm"><tr>'.$brands.'</tr></table>');

        if (! $letter) {
            $pdf->WriteHTML('<p></p>');

            return $pdf->Output('', 'S');
        }

        $paragraphs = collect(preg_split('/\R\s*\R/u', trim((string) $body)))->filter()
            ->map(fn ($p) => '<p style="margin:0 0 3mm 0">'.nl2br($e(trim($p)), false).'</p>')->implode('');
        $bn = $letter->language === 'bn';
        $html = '<div style="font-size:11pt;line-height:1.5;color:#1b1f1d">'
            .'<table width="100%" style="font-size:10pt"><tr><td>'.($bn ? 'সূত্র' : 'Ref').': <b>'.$e($letter->reference).'</b></td><td style="text-align:right">'.($bn ? 'তারিখ' : 'Date').': '.$e($letter->created_at->format('d F Y')).'</td></tr></table>'
            .($letter->recipient ? '<p style="margin:6mm 0 0 0">'.nl2br($e($letter->recipient), false).'</p>' : '')
            .'<p style="margin:5mm 0;font-weight:bold">'.($bn ? 'বিষয়' : 'Subject').': '.$e($letter->subject).'</p>'
            .$paragraphs
            .'<p style="margin:14mm 0 0 0"><b>'.$e($by?->name).'</b><br>'.$e($by?->position).'<br>'.$e(Features::setting('company.name')).'</p></div>';
        $pdf->WriteHTML($html);

        return $pdf->Output('', 'S');
    }
}
