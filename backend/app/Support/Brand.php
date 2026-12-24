<?php

namespace App\Support;

use App\Models\Location;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Company identity used on bills, the web panel, the app and the download guide. */
class Brand
{
    /** the two greens of the logo as a Tailwind scale: light up to 500, dark from 600 */
    public const PALETTE = [50 => '#f1faea', 100 => '#e1f4d4', 200 => '#c5eaab', 300 => '#9edc6f', 400 => '#7bd045',
        500 => '#5ec41c', 600 => '#0f6a46', 700 => '#0b5438', 800 => '#08402c', 900 => '#052b1e'];

    public static function name(): string
    {
        return (string) Features::setting('company.name', 'Sufra Food Ltd');
    }

    public static function logoPath(): ?string
    {
        $p = (string) Features::setting('company.logo', '');

        return $p !== '' && Storage::disk('public')->exists($p) ? $p : null;
    }

    /** Absolute URL of any uploaded setting picture (e.g. the bKash QR), or null. */
    public static function fileUrl(?string $path, ?string $base = null): ?string
    {
        $p = (string) $path;
        if ($p === '' || ! Storage::disk('public')->exists($p)) {
            return null;
        }

        return rtrim($base ?? request()->getSchemeAndHttpHost(), '/').'/storage/'.$p.'?v='.substr(md5($p), 0, 6);
    }

    /** Absolute URL of the logo (icon and name): the uploaded one, else the built-in Sufra Food logo. */
    public static function logoUrl(?string $base = null): string
    {
        return static::fileUrl(static::logoPath(), $base) ?? static::builtInUrl('logo.png', $base);
    }

    /** For small square places: the uploaded logo, else the built-in icon alone. */
    public static function iconUrl(?string $base = null): string
    {
        return static::fileUrl(static::logoPath(), $base) ?? static::builtInUrl('icon.png', $base);
    }

    private static function builtInUrl(string $file, ?string $base = null): string
    {
        return rtrim($base ?? request()->getSchemeAndHttpHost(), '/').'/img/brand/'.$file.'?v='.substr(md5_file(public_path('img/brand/'.$file)), 0, 6);
    }

    /** The branch's own bill logo, when it has one. */
    public static function branchLogoPath(?Location $branch): ?string
    {
        $p = (string) $branch?->bill_logo;

        return $p !== '' && Storage::disk('public')->exists($p) ? $p : null;
    }

    /** Logo on a branch's printed QR cards: the branch's own logo, else its brand's, else the company's. */
    public static function branchLogoUrl(?Location $branch, ?string $base = null): string
    {
        return static::fileUrl(static::branchLogoPath($branch), $base) ?? static::activeBrand($branch)?->logoUrl() ?? static::logoUrl($base);
    }

    /** Name on a branch's bills and QR cards: its brand (e.g. Kacchi Khanas), else the company name. */
    public static function branchName(?Location $branch): string
    {
        return (string) (static::activeBrand($branch)?->name ?: static::name());
    }

    private static function activeBrand(?Location $branch): ?\App\Models\Brand
    {
        $brand = $branch?->brand;

        return $brand?->active ? $brand : null;
    }

    /**
     * Bill logo as a data: URI, so it prints even if the printer PC is offline:
     * the branch's own, else its brand's (Company setup → Brands), else the company's, else the built-in all-black version.
     */
    public static function logoData(?Location $branch = null): string
    {
        $p = static::branchLogoPath($branch);
        if (! $p && ($file = static::activeBrand($branch)?->logoFile())) {
            return 'data:'.(mime_content_type($file) ?: 'image/png').';base64,'.base64_encode((string) file_get_contents($file));
        }
        $p ??= static::logoPath();
        if (! $p) {
            return 'data:image/png;base64,'.base64_encode(file_get_contents(public_path('img/brand/logo-print.png')));
        }
        $mime = Storage::disk('public')->mimeType($p) ?: 'image/png';

        return 'data:'.$mime.';base64,'.base64_encode(Storage::disk('public')->get($p));
    }

    /**
     * Store an uploaded logo, scaled down to what a bill printer can use. A big picture would be too heavy
     * to keep in the POS browser for offline bills.
     */
    public static function storeLogo(UploadedFile $file): string
    {
        $size = @getimagesize($file->getRealPath());
        if (function_exists('imagecreatefromstring') && $size && ($size[0] > 600 || $size[1] > 600)) {
            $src = @imagecreatefromstring(file_get_contents($file->getRealPath()));
            if ($src) {
                $k = 600 / max($size[0], $size[1]);
                $w = max(1, (int) round($size[0] * $k));
                $h = max(1, (int) round($size[1] * $k));
                $out = imagecreatetruecolor($w, $h);
                imagealphablending($out, false);
                imagesavealpha($out, true);
                imagecopyresampled($out, $src, 0, 0, 0, 0, $w, $h, $size[0], $size[1]);
                ob_start();
                imagepng($out, null, 9);
                $path = 'branding/'.Str::random(40).'.png';
                Storage::disk('public')->put($path, ob_get_clean());

                return $path;
            }
        }

        return $file->store('branding', 'public');
    }

    /** First letters for the fallback badge, e.g. "Sufra Food Ltd" → "সু" when a Bangla name exists, else "SF". */
    public static function initials(): string
    {
        $bn = trim((string) Features::setting('company.name_bn', ''));
        if ($bn !== '') {
            return mb_substr($bn, 0, 2);
        }
        $w = preg_split('/\s+/', static::name());

        return strtoupper(mb_substr($w[0] ?? 'G', 0, 1).mb_substr($w[1] ?? '', 0, 1));
    }

    /** The server address phones should type into the app. */
    public static function serverUrl(): string
    {
        $set = trim((string) Features::setting('app.server_url', ''));
        if ($set !== '') {
            return rtrim($set, '/');
        }
        $host = request()->getHost();
        // When opened as localhost on the server PC, show the LAN address phones can reach.
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            $ip = static::lanIp();
            if ($ip) {
                return request()->getScheme().'://'.$ip.':'.request()->getPort();
            }
        }

        return request()->getSchemeAndHttpHost();
    }

    public static function lanIp(): ?string
    {
        $ip = gethostbyname(gethostname());

        return $ip && ! str_starts_with($ip, '127.') && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $ip : null;
    }

    public static function apkExists(): bool
    {
        return file_exists(public_path('downloads/sufra-groupops.apk'));
    }

    public static function apkSizeMb(): ?float
    {
        return static::apkExists() ? round(filesize(public_path('downloads/sufra-groupops.apk')) / 1048576, 1) : null;
    }
}
