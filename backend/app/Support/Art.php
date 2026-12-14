<?php

namespace App\Support;

use Mpdf\Mpdf;

/**
 * One side of a card as a list of shapes, pictures and text, measured in millimetres.
 * The same list is drawn into a PDF page (for printing) and written as SVG (to look at on a screen).
 */
class Art
{
    private array $items = [];

    public function __construct(public float $w, public float $h, private Mpdf $measure) {}

    public function rect(float $x, float $y, float $w, float $h, ?string $fill, float $radius = 0, ?string $stroke = null, float $line = 0.2): self
    {
        $this->items[] = ['rect', $x, $y, $w, $h, $fill, $radius, $stroke, $line];

        return $this;
    }

    public function circle(float $cx, float $cy, float $r, ?string $fill, ?string $stroke = null, float $line = 0.3): self
    {
        $this->items[] = ['circle', $cx, $cy, $r, $fill, $stroke, $line];

        return $this;
    }

    public function line(float $x1, float $y1, float $x2, float $y2, string $color, float $width = 0.2): self
    {
        $this->items[] = ['line', $x1, $y1, $x2, $y2, $color, $width];

        return $this;
    }

    /** a picture fitted inside the box and centred in it */
    public function image(?string $png, float $x, float $y, float $w, float $h): self
    {
        if (! $png || ! ($size = @getimagesizefromstring($png))) {
            return $this;
        }
        $k = min($w / $size[0], $h / $size[1]);
        $iw = $size[0] * $k;
        $ih = $size[1] * $k;
        $this->items[] = ['image', $png, $x + ($w - $iw) / 2, $y + ($h - $ih) / 2, $iw, $ih, $size['mime']];

        return $this;
    }

    /** text with its baseline at $y; $x is the left edge, centre or right edge by $align. Shrinks to fit $max. */
    public function text(float $x, float $y, ?string $s, float $size, string $color, string $kind = 'sans', bool $bold = false, string $align = 'L', ?float $max = null, float $spacing = 0): self
    {
        $s = trim((string) $s);
        if ($s === '') {
            return $this;
        }
        $family = $this->family($s, $kind);
        $width = $this->width($s, $size, $family, $bold, $spacing);
        if ($max && $width > $max) {
            $size *= $max / $width;
            $spacing *= $max / $width;
            $width = $max;
        }
        $left = match ($align) {
            'C' => $x - $width / 2, 'R' => $x - $width, default => $x
        };
        $this->items[] = ['text', $left, $y, $s, $size, $color, $family, $bold, $width, $spacing];

        return $this;
    }

    /** how wide this text would be */
    public function textWidth(string $s, float $size, string $kind = 'sans', bool $bold = false): float
    {
        return $this->width($s, $size, $this->family($s, $kind), $bold, 0);
    }

    /** Bangla needs the font that has the letters */
    private function family(string $s, string $kind): string
    {
        return preg_match('/[\x{0980}-\x{09FF}]/u', $s) ? 'freeserif' : Pdf::family($kind);
    }

    private function width(string $s, float $size, string $family, bool $bold, float $spacing): float
    {
        $this->measure->SetFont($family, $bold ? 'B' : '', $size * 72 / 25.4);

        return $this->measure->GetStringWidth($s) + $spacing * max(0, mb_strlen($s) - 1);
    }

    private static function rgb(string $hex): array
    {
        return array_map('hexdec', str_split(ltrim($hex, '#'), 2));
    }

    private function pen(Mpdf $pdf, ?string $fill, ?string $stroke, float $line): string
    {
        if ($fill) {
            $pdf->SetFillColor(...self::rgb($fill));
        }
        if ($stroke) {
            $pdf->SetDrawColor(...self::rgb($stroke));
            $pdf->SetLineWidth($line);
        }

        return $fill && $stroke ? 'DF' : ($fill ? 'F' : 'D');
    }

    public function draw(Mpdf $pdf): void
    {
        foreach ($this->items as $it) {
            switch ($it[0]) {
                case 'rect':
                    [, $x, $y, $w, $h, $fill, $radius, $stroke, $line] = $it;
                    $style = $this->pen($pdf, $fill, $stroke, $line);
                    $radius > 0 ? $pdf->RoundedRect($x, $y, $w, $h, $radius, $style) : $pdf->Rect($x, $y, $w, $h, $style);
                    break;
                case 'circle':
                    [, $cx, $cy, $r, $fill, $stroke, $line] = $it;
                    $pdf->Circle($cx, $cy, $r, $this->pen($pdf, $fill, $stroke, $line));
                    break;
                case 'line':
                    [, $x1, $y1, $x2, $y2, $color, $width] = $it;
                    $this->pen($pdf, null, $color, $width);
                    $pdf->Line($x1, $y1, $x2, $y2);
                    break;
                case 'image':
                    [, $png, $x, $y, $w, $h] = $it;
                    $key = 'a'.md5($png);
                    $pdf->imageVars[$key] = $png;
                    $pdf->Image('var:'.$key, $x, $y, $w, $h);
                    break;
                case 'text':
                    [, $x, $y, $s, $size, $color, $family, $bold, , $spacing] = $it;
                    $pdf->SetFont($family, $bold ? 'B' : '', $size * 72 / 25.4);
                    $pdf->SetTextColor(...self::rgb($color));
                    if ($spacing > 0) {
                        foreach (mb_str_split($s) as $ch) {
                            $pdf->Text($x, $y, $ch);
                            $x += $pdf->GetStringWidth($ch) + $spacing;
                        }
                    } else {
                        $pdf->Text($x, $y, $s);
                    }
                    break;
            }
        }
    }

    public function svg(): string
    {
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_XML1);
        $n = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
        $css = ['dejavuserifcondensed' => "'DejaVu Serif Condensed', 'DejaVu Serif', Georgia, serif", 'freeserif' => "'Noto Serif Bengali', FreeSerif, serif",
            'freesans' => 'FreeSans, Helvetica, Arial, sans-serif', 'playfair' => "'Playfair Display', Georgia, serif", 'inter' => 'Inter, Helvetica, Arial, sans-serif'];
        $out = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="'.$n($this->w).'mm" height="'.$n($this->h).'mm" viewBox="0 0 '.$n($this->w).' '.$n($this->h).'">';
        foreach ($this->items as $it) {
            switch ($it[0]) {
                case 'rect':
                    [, $x, $y, $w, $h, $fill, $radius, $stroke, $line] = $it;
                    $out .= '<rect x="'.$n($x).'" y="'.$n($y).'" width="'.$n($w).'" height="'.$n($h).'" rx="'.$n($radius).'" fill="'.($fill ?: 'none').'"'.($stroke ? ' stroke="'.$stroke.'" stroke-width="'.$n($line).'"' : '').'/>';
                    break;
                case 'circle':
                    [, $cx, $cy, $r, $fill, $stroke, $line] = $it;
                    $out .= '<circle cx="'.$n($cx).'" cy="'.$n($cy).'" r="'.$n($r).'" fill="'.($fill ?: 'none').'"'.($stroke ? ' stroke="'.$stroke.'" stroke-width="'.$n($line).'"' : '').'/>';
                    break;
                case 'line':
                    [, $x1, $y1, $x2, $y2, $color, $width] = $it;
                    $out .= '<line x1="'.$n($x1).'" y1="'.$n($y1).'" x2="'.$n($x2).'" y2="'.$n($y2).'" stroke="'.$color.'" stroke-width="'.$n($width).'"/>';
                    break;
                case 'image':
                    [, $png, $x, $y, $w, $h, $mime] = $it;
                    $out .= '<image x="'.$n($x).'" y="'.$n($y).'" width="'.$n($w).'" height="'.$n($h).'" xlink:href="data:'.$mime.';base64,'.base64_encode($png).'"/>';
                    break;
                case 'text':
                    [, $x, $y, $s, $size, $color, $family, $bold, $width, $spacing] = $it;
                    // textLength keeps the layout the same whatever fonts the viewer has
                    $out .= '<text x="'.$n($x).'" y="'.$n($y).'" font-family="'.$e($css[$family] ?? 'sans-serif').'" font-size="'.$n($size).'" font-weight="'.($bold ? 700 : 400).'" fill="'.$color.'"'
                        .($spacing > 0 ? ' letter-spacing="'.$n($spacing).'"' : '').' textLength="'.$n($width).'" lengthAdjust="spacingAndGlyphs">'.$e($s).'</text>';
                    break;
            }
        }

        return $out.'</svg>';
    }
}
