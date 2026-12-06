<?php

namespace App\Support;

/** Reads the first sheet of an .xlsx file, or a .csv file, into rows of [header => value]. No extra packages. */
class SheetReader
{
    public static function read(string $path, string $name = ''): array
    {
        $ext = strtolower(pathinfo($name ?: $path, PATHINFO_EXTENSION));
        $rows = $ext === 'xlsx' ? static::xlsx($path) : static::csv($path);
        $rows = array_values(array_filter($rows, fn ($r) => count(array_filter($r, fn ($v) => trim((string) $v) !== '')) > 0));
        if (! $rows) {
            return [];
        }
        // no heading row (the first row already has a mobile number): plain columns 0, 1, 2…
        if (collect($rows[0])->contains(fn ($v) => strlen(preg_replace('/\D/', '', (string) $v)) >= 10)) {
            return array_map(fn ($r) => array_values(array_map(fn ($v) => trim((string) $v), $r)), $rows);
        }
        $head = array_map(fn ($h) => strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', ' ', (string) $h))), array_shift($rows));
        $out = [];
        foreach ($rows as $r) {
            $row = [];
            foreach ($head as $i => $h) {
                if ($h !== '') {
                    $row[$h] = trim((string) ($r[$i] ?? ''));
                }
            }
            $out[] = $row;
        }

        return $out;
    }

    protected static function csv(string $path): array
    {
        $rows = [];
        $fh = fopen($path, 'r');
        if (! $fh) {
            return [];
        }
        $first = fgets($fh);
        $delim = substr_count((string) $first, ';') > substr_count((string) $first, ',') ? ';' : (substr_count((string) $first, "\t") > substr_count((string) $first, ',') ? "\t" : ',');
        rewind($fh);
        while (($r = fgetcsv($fh, 0, $delim, '"', '\\')) !== false) {
            $rows[] = array_map(fn ($v) => preg_replace('/^\xEF\xBB\xBF/', '', (string) $v), $r);
        }
        fclose($fh);

        return $rows;
    }

    protected static function xlsx(string $path): array
    {
        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            throw new \App\Exceptions\BizException('This Excel file cannot be opened. Save it as .xlsx or .csv and try again.');
        }
        $shared = [];
        if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
            $sx = simplexml_load_string($xml);
            foreach ($sx->si as $si) {
                $t = '';
                if (isset($si->t)) {
                    $t = (string) $si->t;
                }
                foreach ($si->r ?? [] as $run) {
                    $t .= (string) $run->t;
                }
                $shared[] = $t;
            }
        }
        // the first sheet in the workbook order
        $sheet = 'xl/worksheets/sheet1.xml';
        if (($wb = $zip->getFromName('xl/workbook.xml')) !== false && ($rels = $zip->getFromName('xl/_rels/workbook.xml.rels')) !== false) {
            $w = simplexml_load_string($wb);
            $w->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $first = $w->xpath('//m:sheets/m:sheet')[0] ?? null;
            if ($first) {
                $rid = (string) $first->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                $rx = simplexml_load_string($rels);
                foreach ($rx->Relationship as $rel) {
                    if ((string) $rel['Id'] === $rid) {
                        $target = ltrim((string) $rel['Target'], '/');
                        $sheet = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
                    }
                }
            }
        }
        $xml = $zip->getFromName($sheet);
        $zip->close();
        if ($xml === false) {
            return [];
        }
        $sx = simplexml_load_string($xml);
        $rows = [];
        foreach ($sx->sheetData->row as $row) {
            $r = [];
            foreach ($row->c as $c) {
                $ref = (string) $c['r'];
                $col = 0;
                foreach (str_split(preg_replace('/\d+/', '', $ref)) as $ch) {
                    $col = $col * 26 + (ord($ch) - 64);
                }
                $type = (string) $c['t'];
                $v = match ($type) {
                    's' => $shared[(int) $c->v] ?? '',
                    'inlineStr' => (string) $c->is->t,
                    default => (string) $c->v,
                };
                // numbers like 1712345678 or 1.712345678E9 (a mobile number typed as a number)
                if ($type === '' && is_numeric($v) && str_contains(strtolower($v), 'e')) {
                    $v = number_format((float) $v, 0, '', '');
                }
                $r[max(0, $col - 1)] = $v;
            }
            if ($r) {
                $max = max(array_keys($r));
                $rows[] = array_map(fn ($i) => $r[$i] ?? '', range(0, $max));
            }
        }

        return $rows;
    }
}
