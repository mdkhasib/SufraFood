<?php

namespace App\Services;

use App\Exceptions\BizException;
use App\Models\BackupSale;
use App\Models\BackupSource;
use App\Models\PosOrder;
use App\Models\User;
use App\Support\DemoDb;
use App\Support\Features;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * A second server with a copy of every bill. The same app runs on both; Company settings → Backup server says which one this is.
 *  MAIN:   the cashier presses the backup icon and every bill not sent yet goes to the backup server (never a chosen few).
 *  BACKUP: gives an endpoint and a key, and keeps what arrives in its own table.
 * A bill that changes after it was sent (a cancelled staff meal, say) goes again the next time.
 */
class SalesBackup
{
    public const PATH = '/api/backup';

    /** finished bills: sales, cancelled bills and staff meals, so no bill number is missing in the copy */
    public const FINAL = ['PAID', 'VOID', 'STAFF'];

    private const BATCH = 100;

    public static function mode(): string
    {
        return DemoDb::active() ? 'OFF' : (string) Features::setting('backup.mode', 'OFF');
    }

    /** show the backup icon? (main server with a backup address) */
    public static function on(): bool
    {
        return static::mode() === 'MAIN' && (string) Features::setting('backup.url', '') !== '';
    }

    /** who may read the received sales on the backup server */
    public static function canView(User $u): bool
    {
        return static::mode() === 'BACKUP' && (Features::canCompanySettings($u) || $u->hasPerm('acc.view'));
    }

    // ---------------------------------------------------------------- settings

    /** "https://backup.example.com" from what was typed or pasted (the whole endpoint is fine too); '' clears it */
    public static function cleanUrl(string $url, string $ownUrl): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (! str_contains($url, '://')) {
            $url = 'https://'.$url;
        }
        $url = rtrim(preg_replace('~/api/backup(/sales)?$~', '', $url), '/');
        $p = parse_url($url);
        $host = strtolower($p['host'] ?? '');
        if (! filter_var($url, FILTER_VALIDATE_URL) || ! in_array($p['scheme'] ?? '', ['http', 'https']) || $host === '' || isset($p['user']) || isset($p['query'])) {
            throw new BizException('The backup server address is not a correct web address.');
        }
        if ($p['scheme'] === 'http' && ! preg_match('/^(localhost|127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)|\.(test|local)$/', $host)) {
            throw new BizException('The backup server address must start with https:// so nobody can read the sales on the way.');
        }
        $at = fn (array $x) => strtolower($x['host'] ?? '').':'.($x['port'] ?? (($x['scheme'] ?? '') === 'https' ? 443 : 80)).rtrim($x['path'] ?? '', '/');
        if ($at($p) === $at(parse_url($ownUrl) ?: [])) {
            throw new BizException('That is this server’s own address. Enter the address of the other server.');
        }

        return $url;
    }

    /** backup server: the address the main server sends to */
    public static function endpoint(): string
    {
        return url(self::PATH.'/sales');
    }

    /** backup server: a new key for the main server (only its hash is kept); the old one stops at once */
    public static function newKey(): string
    {
        $key = 'sbk_'.Str::random(48);
        Features::setSetting('backup.receive_hash', hash('sha256', $key));
        Audit::log('backup.new_key');

        return $key;
    }

    public static function saveSendKey(string $key): void
    {
        Features::setSetting('backup.send_key', $key === '' ? '' : Crypt::encryptString($key));
        Audit::log('backup.send_key_changed');
    }

    private static function sendKey(): string
    {
        try {
            return Crypt::decryptString((string) Features::setting('backup.send_key', ''));
        } catch (\Throwable) {
            return '';
        }
    }

    public static function hasSendKey(): bool
    {
        return static::sendKey() !== '';
    }

    public static function keyFits(?string $key): bool
    {
        $hash = (string) Features::setting('backup.receive_hash', '');

        return $hash !== '' && $key && hash_equals($hash, hash('sha256', $key));
    }

    /** this installation's own id: bills of two main servers never mix on one backup server */
    private static function serverId(): string
    {
        $id = (string) Features::setting('backup.server_id', '');
        if ($id === '') {
            Features::setSetting('backup.server_id', $id = (string) Str::uuid());
        }

        return $id;
    }

    // ---------------------------------------------------------------- main server: send

    /** finished bills this person may back up: their branch, or every branch for head office */
    private static function bills(User $u): Builder
    {
        return PosOrder::whereIn('status', self::FINAL)->when(! $u->isGroupWide(), fn ($q) => $q->where('location_id', $u->location_id));
    }

    public static function waiting(User $u): int
    {
        return static::bills($u)->whereNull('backed_up_at')->count();
    }

    /**
     * Sends the oldest waiting bills: all of them, or only the ticked ones ($ids). The POS calls again while some are left.
     *
     * @param  array<int, int>|null  $ids
     * @return array{sent: int, left: int}
     */
    public static function send(User $u, int $batches = 3, ?array $ids = null): array
    {
        if (! static::on()) {
            throw new BizException('No backup server is set in Company settings.');
        }
        $sent = 0;
        for ($i = 0; $i < $batches; $i++) {
            $list = static::bills($u)->whereNull('backed_up_at')->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('id')->limit(self::BATCH)
                ->with('lines.item', 'payments.paymentMethod', 'location', 'cashier', 'table', 'waiter', 'mealShares.user')->get();
            if ($list->isEmpty()) {
                break;
            }
            $all = PosOrder::whereIn('status', self::FINAL);
            $res = static::call('post', '/sales', ['server_id' => static::serverId(), 'name' => (string) Features::setting('company.name'),
                'main_bills' => (clone $all)->count(), 'main_total' => round((float) (clone $all)->where('status', 'PAID')->sum('total'), 2),
                'sales' => $list->map(fn ($o) => static::pack($o))->all()]);
            $kept = array_map('intval', (array) ($res['stored'] ?? []));
            $done = 0;
            foreach ($list->whereIn('id', $kept) as $o) {
                // only if nobody changed the bill meanwhile; a plain update, so the bill itself stays as it was
                $done += PosOrder::where('id', $o->id)->where('status', $o->status)->where('total', $o->total)->toBase()->update(['backed_up_at' => now()]);
            }
            $sent += $done;
            if (! $done) {
                throw new BizException('The backup server did not keep the bills. Nothing is lost here; try again.');
            }
            if ($list->count() < self::BATCH) {
                break;
            }
        }
        if ($sent) {
            Audit::log('backup.sent', null, null, ['bills' => $sent]);
        }

        return ['sent' => $sent, 'left' => static::waiting($u)];
    }

    /** null = the backup server answers and the key is right, otherwise what is wrong */
    public static function test(): ?string
    {
        try {
            static::call('get', '/ping');

            return null;
        } catch (BizException $e) {
            return $e->getMessage();
        }
    }

    private static function call(string $how, string $path, array $data = []): array
    {
        $key = static::sendKey();
        if ($key === '') {
            throw new BizException('The backup key is missing. Copy it from the backup server into Company settings → Backup server.');
        }
        try {
            $r = Http::withToken($key)->acceptJson()->connectTimeout(8)->timeout(40)->withOptions(['allow_redirects' => false])
                ->{$how}(Features::setting('backup.url').self::PATH.$path, $data);
        } catch (ConnectionException) {
            throw new BizException('The backup server does not answer. The bills stay here; try again later.');
        }
        if ($r->successful() && $r->json('ok') === true) {
            return (array) $r->json();
        }
        throw new BizException(match (true) {
            $r->status() === 401 => 'The backup server refused the key. Make a new key there and paste it in Company settings.',
            $r->status() === 403 && $r->json('message') !== null => 'Backup server: '.$r->json('message'),
            $r->status() === 404, $r->redirect(), $r->successful() => 'No backup server found at that address. Check the address in Company settings.',
            default => 'The backup server had a problem ('.$r->status().'). The bills stay here; try again later.',
        });
    }

    /** the whole bill, with names instead of this database's ids */
    private static function pack(PosOrder $o): array
    {
        return [
            'id' => $o->id, 'number' => $o->number, 'status' => $o->status, 'order_type' => $o->order_type, 'source' => $o->source,
            'branch_code' => $o->location?->code, 'branch' => $o->location?->name, 'cashier_code' => $o->cashier?->employee_code, 'cashier' => $o->cashier?->name,
            'waiter' => $o->waiter?->name, 'table' => $o->table?->name, 'customer_name' => $o->customer_name, 'customer_phone' => $o->customer_phone,
            'staff' => $o->status === 'STAFF' ? $o->eaterNames() : null, 'void_reason' => $o->void_reason,
            'subtotal' => (float) $o->subtotal, 'discount' => (float) $o->discount, 'service_charge' => (float) $o->service_charge, 'vat' => (float) $o->vat, 'total' => (float) $o->total,
            'created_at' => $o->created_at?->toIso8601String(), 'paid_at' => $o->paid_at?->toIso8601String(),
            'lines' => $o->lines->map(fn ($l) => ['code' => $l->item?->code, 'name' => $l->item?->name, 'qty' => (float) $l->qty, 'price' => (float) $l->price, 'total' => (float) $l->total, 'note' => $l->note])->all(),
            'payments' => $o->payments->map(fn ($p) => ['method' => $p->paymentMethod?->name, 'amount' => (float) $p->amount, 'reference' => $p->reference])->all(),
        ];
    }

    // ---------------------------------------------------------------- backup server: receive

    /** Keeps the bills (a bill sent twice stays one bill). @return int[] the main server's ids that are safe here */
    public static function receive(array $d): array
    {
        return DB::transaction(function () use ($d) {
            $src = BackupSource::updateOrCreate(['server_id' => $d['server_id']], ['name' => $d['name'] ?? null, 'main_bills' => $d['main_bills'], 'main_total' => $d['main_total'], 'last_at' => now()]);
            $stored = [];
            foreach ($d['sales'] as $s) {
                $old = BackupSale::where('backup_source_id', $src->id)->where('remote_id', $s['id'])->first();
                // what the bill said before is kept too: a backup never forgets
                $earlier = $old && $old->data != $s ? array_merge($old->earlier ?? [], [['until' => now()->toIso8601String(), 'data' => $old->data]]) : $old?->earlier;
                BackupSale::updateOrCreate(['backup_source_id' => $src->id, 'remote_id' => $s['id']], [
                    'number' => $s['number'], 'status' => $s['status'], 'order_type' => $s['order_type'] ?? null, 'branch' => $s['branch'] ?? null, 'cashier' => $s['cashier'] ?? null,
                    'discount' => $s['discount'] ?? 0, 'vat' => $s['vat'] ?? 0, 'total' => $s['total'],
                    'sold_at' => Carbon::parse($s['paid_at'] ?? $s['created_at'])->setTimezone(config('app.timezone')), 'data' => $s, 'earlier' => $earlier,
                ]);
                $stored[] = (int) $s['id'];
            }

            return $stored;
        });
    }
}
