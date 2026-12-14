<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\IdCard;
use App\Models\UserProfile;
use App\Support\Art;
use App\Support\Features;
use App\Support\Pdf;
use Illuminate\Support\Facades\Storage;
use Mpdf\Mpdf;
use Mpdf\QrCode\Output\Png;
use Mpdf\QrCode\QrCode;

/** Draws the company's cards, following the printed designs: staff ID card, visiting card and member card. */
class CardArt
{
    private const BG = '#EBF7E0';

    private const DARK = '#09402C';

    private const INK = '#1B1F1D';

    private const GOLD = '#C8911F';

    private const RULE = '#B9C9B4';

    private const SIZE = ['STAFF_ID' => [54.0, 85.6], 'VISITING' => [88.9, 50.8], 'MEMBER' => [85.6, 54.0]];

    private ?Mpdf $measure = null;

    public static function verifyUrl(IdCard $c): string
    {
        return rtrim((string) Features::setting('web.url'), '/').'/v/'.$c->code;
    }

    public static function digitalUrl(UserProfile $p): string
    {
        return rtrim((string) Features::setting('web.url'), '/').'/c/'.$p->slug;
    }

    /** front and back of one card */
    public function sides(IdCard $card): array
    {
        return match ($card->type) {
            'STAFF_ID' => [$this->idFront($card), $this->idBack($card)],
            'MEMBER' => [$this->brandFront($card->type), $this->memberBack($card)],
            default => [$this->brandFront($card->type), $this->visitingBack($card)],
        };
    }

    public function svg(IdCard $card, string $side = 'front'): string
    {
        return $this->sides($card)[$side === 'back' ? 1 : 0]->svg();
    }

    /** one PDF, a page per side, each page the size of the card (ready for the printer) */
    public function pdf(iterable $cards): string
    {
        $pdf = null;
        foreach ($cards as $card) {
            foreach ($this->sides($card) as $art) {
                if (! $pdf) {
                    $pdf = Pdf::make(['format' => [$art->w, $art->h], 'margin_left' => 0, 'margin_right' => 0, 'margin_top' => 0, 'margin_bottom' => 0, 'margin_header' => 0, 'margin_footer' => 0]);
                    $pdf->SetAutoPageBreak(false);
                    $pdf->AddPage();
                } else {
                    $pdf->AddPageByArray(['orientation' => 'P', 'sheet-size' => [$art->w, $art->h], 'margin-left' => 0, 'margin-right' => 0, 'margin-top' => 0, 'margin-bottom' => 0]);
                }
                $art->draw($pdf);
            }
        }

        return $pdf ? $pdf->Output('', 'S') : '';
    }

    private function art(string $type): Art
    {
        [$w, $h] = self::SIZE[$type];

        return (new Art($w, $h, $this->measure ??= Pdf::make()))->rect(0, 0, $w, $h, self::BG);
    }

    private static function asset(string $path): ?string
    {
        $f = public_path('img/'.$path);

        return is_file($f) ? file_get_contents($f) : null;
    }

    /** the brand logos in one row, with the slanted rules between them */
    private function brandRow(Art $a, float $x, float $y, float $w, float $h): void
    {
        $logos = Brand::where('active', true)->orderBy('sort')->get()->map(fn (Brand $b) => ($f = $b->logoFile()) ? file_get_contents($f) : null)->filter()->values();
        if ($logos->isEmpty()) {
            return;
        }
        $slot = $w / $logos->count();
        foreach ($logos as $i => $png) {
            $a->image($png, $x + $i * $slot + $slot * 0.08, $y, $slot * 0.84, $h);
            if ($i) {
                $a->line($x + $i * $slot - $h * 0.14, $y + $h, $x + $i * $slot + $h * 0.14, $y, self::DARK, 0.15);
            }
        }
    }

    private function brandHeading(Art $a, float $x, float $y, float $right, float $size): void
    {
        $label = 'Our Brands :';
        $a->text($x, $y, $label, $size, self::DARK, 'sans', true);
        $a->line($x + $a->textWidth($label, $size, 'sans', true) + 1, $y - $size * 0.32, $right, $y - $size * 0.32, self::DARK, 0.15);
    }

    private function brandFront(string $type): Art
    {
        $a = $this->art($type);
        $k = $a->w / 88.9;
        $a->image(self::asset('brand/logo-stacked.png'), 0, 6 * $k, $a->w, 27 * $k);
        $this->brandHeading($a, 3 * $k, $a->h - 11 * $k, $a->w - 3 * $k, 2 * $k);
        $this->brandRow($a, 3 * $k, $a->h - 9.2 * $k, $a->w - 6 * $k, 7.2 * $k);

        return $a;
    }

    /** the brand's site, else the company website, without "https://" */
    private function website(?UserProfile $p): string
    {
        $url = $p?->brand?->website ?: (string) Features::setting('web.url');
        $host = preg_replace('#^https?://(www\.)?#i', '', rtrim($url, '/'));

        return $host === '' ? '' : 'www.'.$host;
    }

    private function contacts(Art $a, ?UserProfile $p, float $x, float $y, float $step, float $size, float $max): void
    {
        $rows = [['icon-phone', $p?->work_phone ? self::spaced($p->work_phone) : null], ['icon-mail', $p?->work_email], ['icon-web', $this->website($p)]];
        foreach ($rows as [$icon, $value]) {
            if (! $value) {
                continue;
            }
            $a->image(self::asset('brand/'.$icon.'.png'), $x, $y - $size * 0.88, $size, $size);
            $a->text($x + $size + 1.3, $y, $value, $size, self::INK, max: $max);
            $y += $step;
        }
    }

    /** +8801XXXXXXXXX → +880 1XXX XXXXXX */
    private static function spaced(string $phone): string
    {
        return preg_match('/^\+880(\d{4})(\d{6})$/', $phone, $m) ? "+880 $m[1] $m[2]" : $phone;
    }

    private function qr(Art $a, string $data, float $x, float $y, float $size): void
    {
        $qr = new QrCode($data, 'M');
        $qr->disableBorder();
        $png = (new Png)->output($qr, 600, [255, 255, 255], [9, 30, 22]);
        $a->rect($x, $y, $size, $size, '#FFFFFF', 1.4, self::DARK, 0.25);
        $a->image($png, $x + $size * 0.07, $y + $size * 0.07, $size * 0.86, $size * 0.86);
    }

    /** title, second title, brand in capitals */
    private function titles(IdCard $c): array
    {
        $p = $c->user->profile;

        return [$c->user->position ?: $c->user->role?->name, $p?->title_2, $p?->brand ? mb_strtoupper($p->brand->name) : null];
    }

    private function visitingBack(IdCard $c): Art
    {
        $u = $c->user;
        $p = $u->profile ?? UserProfile::of($u);
        $a = $this->art('VISITING');
        $a->rect(0, 0, 1.8, $a->h, self::DARK);

        $lines = $this->nameLines($a, $u->name, 6.2, 45);
        $two = count($lines) > 1;
        $y = $two ? 10.8 : 14;
        foreach ($lines as $line) {
            $a->text(7, $y, $line, 6.2, self::DARK, 'serif', true, max: 46);
            $y += 6.8;
        }
        $y = $two ? 23.3 : 20;
        [$title, $second, $brand] = $this->titles($c);
        $a->text(7, $y, $title, 3.1, self::INK, max: 46);
        $gold = trim($second.($second && $brand ? '   |   ' : '').$brand);
        $a->text(7, $y + 3.6, $gold, 2.2, self::GOLD, 'sans', true, max: 46);
        if ($second) {
            $a->line(7, $y + 4.9, 7 + min(46, $a->textWidth($second, 2.2, 'sans', true)), $y + 4.9, self::GOLD, 0.15);
        }
        $this->contacts($a, $p, 7, 34.2, 5.6, 2.8, 41);

        $this->qr($a, $p->whatsapp ? 'https://wa.me/'.ltrim($p->whatsapp, '+') : self::digitalUrl($p), 56.5, 12.5, 25);
        $a->text(69, 42, $p->whatsapp ? 'SCAN FOR WHATSAPP' : 'SCAN TO SAVE CONTACT', 1.8, self::INK, align: 'C', max: 30, spacing: 0.35);

        return $a;
    }

    /** one line when it fits, else two balanced ones */
    private function nameLines(Art $a, string $name, float $size, float $max): array
    {
        $words = preg_split('/\s+/', trim($name)) ?: [$name];
        if (count($words) < 2 || $a->textWidth($name, $size, 'serif', true) <= $max) {
            return [$name];
        }
        $best = null;
        for ($i = 1; $i < count($words); $i++) {
            $pair = [implode(' ', array_slice($words, 0, $i)), implode(' ', array_slice($words, $i))];
            $len = max(mb_strlen($pair[0]), mb_strlen($pair[1]));
            if (! $best || $len < $best[0]) {
                $best = [$len, $pair];
            }
        }

        return $best[1];
    }

    /** the portrait cut to a circle, or null */
    private function portrait(?UserProfile $p): ?string
    {
        if (! $p?->portrait || ! Storage::disk('local')->exists($p->portrait)) {
            return null;
        }
        $src = @imagecreatefromstring(Storage::disk('local')->get($p->portrait));
        if (! $src) {
            return null;
        }
        $side = min(imagesx($src), imagesy($src));
        $d = 480;
        $img = imagecreatetruecolor($d, $d);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        // faces sit nearer the top of a portrait than the middle
        imagecopyresampled($img, $src, 0, 0, intdiv(imagesx($src) - $side, 2), intdiv(imagesy($src) - $side, 4), $d, $d, $side, $side);
        $r = $d / 2;
        $clear = imagecolorallocatealpha($img, 235, 247, 224, 127);
        for ($y = 0; $y < $d; $y++) {
            $half = sqrt(max(0, $r * $r - ($y + 0.5 - $r) ** 2));
            for ($x = 0, $from = (int) round($r - $half); $x < $from; $x++) {
                imagesetpixel($img, $x, $y, $clear);
                imagesetpixel($img, $d - 1 - $x, $y, $clear);
            }
        }
        ob_start();
        imagepng($img);

        return ob_get_clean();
    }

    private function idFront(IdCard $c): Art
    {
        $u = $c->user;
        $a = $this->art('STAFF_ID');
        $mid = $a->w / 2;
        $a->image(self::asset('brand/logo.png'), 9, 9, 36, 10);

        $a->circle($mid, 35.4, 13.4, '#FFFFFF', self::DARK, 0.6);
        if ($photo = $this->portrait($u->profile)) {
            $a->image($photo, $mid - 12.6, 35.4 - 12.6, 25.2, 25.2);
        } else {
            $initials = collect(preg_split('/\s+/', $u->name))->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode('');
            $a->text($mid, 38.4, $initials, 8.5, self::DARK, 'serif', true, 'C');
        }

        $a->text($mid, 55, $u->name, 4.8, self::DARK, 'serif', true, 'C', 49);
        [$title, $second, $brand] = $this->titles($c);
        $a->text($mid, 59.2, $title, 2.6, self::INK, align: 'C', max: 49);
        $a->text($mid, 62.6, trim($second.($second && $brand ? '  ·  ' : '').$brand), 2.1, self::GOLD, align: 'C', max: 49);

        $a->line(7, 64.8, $a->w - 7, 64.8, self::RULE);
        $a->text($mid, 68.2, 'ID: '.$c->number, 2.5, self::INK, 'sans', true, 'C');
        $a->line(7, 69.7, $a->w - 7, 69.7, self::RULE);
        if ($u->department) {
            $a->text($mid, 73.2, 'Department: '.$u->department->name, 2.4, self::INK, align: 'C', max: 46);
        }

        $a->rect(0, 75.6, $a->w, 1.1, self::DARK);
        $this->brandHeading($a, 2.5, 79.2, $a->w - 2.5, 1.5);
        $this->brandRow($a, 2.5, 80, $a->w - 5, 4.6);

        return $a;
    }

    private function idBack(IdCard $c): Art
    {
        $p = $c->user->profile;
        $a = $this->art('STAFF_ID');
        $mid = $a->w / 2 + 1;
        $a->rect(0, 0, 2.2, $a->h, self::DARK);
        $a->image(self::asset('brand/logo.png'), 14, 9, 28, 9);
        $this->contacts($a, $p, 7, 26, 4.6, 2.6, 41);

        $blood = $p?->blood_group ? 'Blood Group: '.$p->blood_group.'   |   ' : '';
        $a->text($mid, 40.6, $blood.'Issue Date: '.$c->issued_at->format('M Y'), 2.2, self::INK, align: 'C', max: 47);
        if ($c->valid_until) {
            $a->text($mid, 43.8, 'Valid until: '.$c->valid_until->format('d M Y'), 2.2, self::INK, 'sans', true, 'C');
        }

        $whatsapp = Features::setting('cards.id_qr') === 'WHATSAPP' && $p?->whatsapp;
        $this->qr($a, $whatsapp ? 'https://wa.me/'.ltrim($p->whatsapp, '+') : self::verifyUrl($c), $mid - 9, 45.8, 18);
        $a->text($mid, 67, $whatsapp ? 'SCAN FOR WHATSAPP' : 'SCAN TO CHECK THIS CARD', 1.7, self::INK, align: 'C', max: 40, spacing: 0.3);

        $a->text($mid, 71.4, 'If found, please return to '.Features::setting('company.name').',', 1.8, self::INK, align: 'C', max: 47);
        $a->text($mid, 73.8, 'Head Office, Dhaka.', 1.8, self::INK, align: 'C', max: 47);
        $a->line(15, 80, $a->w - 13, 80, '#8A9A8E');
        $a->text($mid, 83, 'Authorized Signature', 2, self::INK, align: 'C');

        return $a;
    }

    private function memberBack(IdCard $c): Art
    {
        $u = $c->user;
        $a = $this->art('MEMBER');
        $a->rect(0, 0, 1.8, $a->h, self::DARK);
        $a->text(7, 13, $u->name, 5.4, self::DARK, 'serif', true, max: 46);
        $a->text(7, 19, mb_strtoupper((string) MemberService::typeName($u->member_type)).' MEMBER', 2.6, self::GOLD, 'sans', true, max: 46);
        $a->text(7, 29, 'Member ID: '.$c->number, 3, self::INK, 'sans', true);
        $a->text(7, 35, 'Issued: '.$c->issued_at->format('M Y').($c->valid_until ? '   ·   Valid until: '.$c->valid_until->format('M Y') : ''), 2.4, self::INK, max: 46);
        $a->text(7, $a->h - 6, $this->website($u->profile), 2.4, self::INK);
        $this->qr($a, self::verifyUrl($c), 56.5, 13, 24);
        $a->text(68.5, 41.5, 'SCAN TO CHECK', 1.8, self::INK, align: 'C', spacing: 0.35);

        return $a;
    }
}
