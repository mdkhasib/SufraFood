<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SalesBackup;
use App\Support\Features;
use Illuminate\Http\Request;

/** The backup server's door: only the main server, with the key made in Company settings → Backup server. */
class BackupController extends Controller
{
    public function ping(): array
    {
        return ['ok' => true, 'server' => (string) Features::setting('company.name')];
    }

    public function store(Request $r): array
    {
        $d = $r->validate([
            'server_id' => 'required|string|max:64', 'name' => 'nullable|string|max:190',
            'main_bills' => 'required|integer|min:0', 'main_total' => 'required|numeric',
            'sales' => 'required|array|max:200', 'sales.*' => 'array',
            'sales.*.id' => 'required|integer|min:1', 'sales.*.number' => 'required|string|max:60',
            'sales.*.status' => 'required|in:'.implode(',', SalesBackup::FINAL), 'sales.*.total' => 'required|numeric',
            'sales.*.discount' => 'nullable|numeric', 'sales.*.vat' => 'nullable|numeric', 'sales.*.order_type' => 'nullable|string|max:20',
            'sales.*.branch' => 'nullable|string|max:190', 'sales.*.cashier' => 'nullable|string|max:190',
            'sales.*.created_at' => 'required|date', 'sales.*.paid_at' => 'nullable|date',
            'sales.*.lines' => 'present|array', 'sales.*.payments' => 'present|array',
        ]);
        // validate() keeps only the named fields: the copy must hold the whole bill
        $d['sales'] = array_values($r->input('sales'));

        return ['ok' => true, 'stored' => SalesBackup::receive($d)];
    }
}
