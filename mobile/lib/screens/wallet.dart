import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/i18n.dart';
import '../core/ui.dart';

/// My wallet: profit share on pushed products, withdraw to bKash / Nagad / bank.
class WalletScreen extends StatelessWidget {
  const WalletScreen({super.key});

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(t('My wallet'))),
      body: Loader<Map>(
        load: () async => await Api.get('/my-wallet') as Map,
        builder: (context, d, reload) {
          final free = ((d['balance'] ?? 0) as num) - ((d['pending'] ?? 0) as num);
          return ListView(padding: const EdgeInsets.only(bottom: 24), children: [
            Card(
              margin: const EdgeInsets.all(12),
              color: Colors.green.shade700,
              child: Padding(
                padding: const EdgeInsets.all(18),
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text(t('Wallet balance'), style: const TextStyle(color: Colors.white70)),
                  Text('৳${((d['balance'] ?? 0) as num).toStringAsFixed(2)}', style: const TextStyle(color: Colors.white, fontSize: 32, fontWeight: FontWeight.w800)),
                  if (((d['pending'] ?? 0) as num) > 0) Text('${t('Asked to withdraw')}: ৳${d['pending']}', style: const TextStyle(color: Colors.white70)),
                  const SizedBox(height: 10),
                  FilledButton.icon(
                    style: FilledButton.styleFrom(backgroundColor: Colors.white, foregroundColor: Colors.green.shade800),
                    onPressed: free >= ((d['min'] ?? 0) as num) ? () => _withdraw(context, d, reload) : null,
                    icon: const Icon(Icons.send_to_mobile),
                    label: Text('${t('Withdraw')} (min ৳${d['min']})'),
                  ),
                ]),
              ),
            ),
            ListTile(
              leading: const Icon(Icons.account_balance_wallet_outlined),
              title: Text(t('My payout numbers')),
              subtitle: Text('bKash ${d['payout']['bkash'] ?? '—'} · Nagad ${d['payout']['nagad'] ?? '—'}${d['payout']['bank'] != null ? ' · ${d['payout']['bank']}' : ''}'),
              trailing: const Icon(Icons.edit),
              onTap: () => _payout(context, Map.from(d['payout']), reload),
            ),
            if ((d['withdrawals'] as List).isNotEmpty) ...[
              SectionTitle(t('My withdrawals')),
              for (final w in d['withdrawals'])
                ListTile(dense: true, title: Text('৳${w['amount']} · ${w['method']} ${w['account_no'] ?? ''}'), subtitle: Text('${w['number']} · ${w['at']}${w['reference'] != null ? ' · ${w['reference']}' : ''}'), trailing: StatusChip(w['status'])),
            ],
            SectionTitle(t('Wallet history')),
            if ((d['entries'] as List).isEmpty) EmptyNote(t('You earn when products with profit share are sold — on the orders you take and for your role at the branch.')),
            for (final e in d['entries'])
              ListTile(
                dense: true,
                leading: Icon(e['type'] == 'SHARE' ? Icons.restaurant : Icons.payments_outlined, color: (e['amount'] as num) < 0 ? Colors.red : Colors.green.shade700),
                title: Text(e['note'] ?? '', maxLines: 2, overflow: TextOverflow.ellipsis),
                subtitle: Text(e['at']),
                trailing: Text('${(e['amount'] as num) < 0 ? '−' : '+'}৳${((e['amount'] as num).abs()).toStringAsFixed(2)}', style: TextStyle(fontWeight: FontWeight.w800, color: (e['amount'] as num) < 0 ? Colors.red : Colors.green.shade700)),
              ),
          ]);
        },
      ),
    );
  }

  Future<void> _withdraw(BuildContext context, Map d, Future<void> Function() reload) async {
    final amount = TextEditingController();
    final methods = List<Map>.from(d['methods']);
    String method = methods.first['key'];
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text(t('Withdraw')),
          content: Column(mainAxisSize: MainAxisSize.min, children: [
            TextField(controller: amount, keyboardType: TextInputType.number, decoration: InputDecoration(labelText: '${t('Amount')} ৳')),
            DropdownButtonFormField<String>(initialValue: method, items: [for (final m in methods) DropdownMenuItem(value: m['key'] as String, child: Text(m['label']))], onChanged: (v) => set(() => method = v!)),
          ]),
          actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: Text(t('Cancel'))), FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text(t('Send')))],
        ),
      ),
    );
    if (ok == true && context.mounted) {
      await run(context, () => Api.post('/my-wallet/withdraw', {'amount': amount.text, 'method': method}));
      await reload();
    }
  }

  Future<void> _payout(BuildContext context, Map p, Future<void> Function() reload) async {
    final b = TextEditingController(text: p['bkash'] ?? ''), n = TextEditingController(text: p['nagad'] ?? ''), bank = TextEditingController(text: p['bank'] ?? '');
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(t('My payout numbers')),
        content: Column(mainAxisSize: MainAxisSize.min, children: [
          TextField(controller: b, keyboardType: TextInputType.phone, decoration: const InputDecoration(labelText: 'bKash 01XXXXXXXXX')),
          TextField(controller: n, keyboardType: TextInputType.phone, decoration: const InputDecoration(labelText: 'Nagad 01XXXXXXXXX')),
          TextField(controller: bank, decoration: InputDecoration(labelText: t('Bank account (bank, branch, number)'))),
        ]),
        actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: Text(t('Cancel'))), FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text(t('Save')))],
      ),
    );
    if (ok == true && context.mounted) {
      await run(context, () => Api.post('/me/payout', {'payout_bkash': b.text.trim().isEmpty ? null : b.text.trim(), 'payout_nagad': n.text.trim().isEmpty ? null : n.text.trim(), 'payout_bank': bank.text.trim().isEmpty ? null : bank.text.trim()}));
      await reload();
    }
  }
}
