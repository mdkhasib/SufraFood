import 'package:material_ui/material_ui.dart';
import 'package:qr_flutter/qr_flutter.dart';

import '../core/api.dart';
import '../core/i18n.dart';
import '../core/ui.dart';
import 'wallet.dart';

/// Owners, partners, vendors and premium members: their referral card (QR of the mobile number), commission and the
/// bills it came from. Staff who are also members open it from "Me".
class MemberScreen extends StatelessWidget {
  const MemberScreen({super.key});

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(t('My referral card'))),
      body: Loader<Map>(
        load: () async => await Api.get('/member') as Map,
        builder: (context, d, reload) {
          final tot = Map.from(d['totals'] ?? {});
          final sales = List<Map>.from(d['sales'] ?? []);
          return RefreshIndicator(
            onRefresh: reload,
            child: ListView(padding: const EdgeInsets.only(bottom: 24), children: [
              Container(
                margin: const EdgeInsets.all(12),
                padding: const EdgeInsets.all(16),
                decoration: BoxDecoration(gradient: const LinearGradient(colors: [Color(0xFF7C2D12), Color(0xFFEA580C)]), borderRadius: BorderRadius.circular(18)),
                child: Row(children: [
                  Expanded(
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Container(
                        padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                        decoration: BoxDecoration(color: Colors.white24, borderRadius: BorderRadius.circular(99)),
                        child: Text('${d['type'] ?? ''}'.toUpperCase(), style: const TextStyle(color: Colors.white, fontSize: 11, fontWeight: FontWeight.w800, letterSpacing: .6)),
                      ),
                      const SizedBox(height: 14),
                      Text('${d['name'] ?? ''}', style: const TextStyle(color: Colors.white, fontSize: 20, fontWeight: FontWeight.w800)),
                      Text('${d['phone'] ?? ''}', style: const TextStyle(color: Colors.white, fontSize: 16, fontFamily: 'monospace')),
                      Text('${d['code'] ?? ''}', style: const TextStyle(color: Colors.white70, fontSize: 12)),
                      const SizedBox(height: 8),
                      Text(t('Show this QR when you or your guests order: the commission comes to your wallet.'), style: const TextStyle(color: Colors.white, fontSize: 12)),
                    ]),
                  ),
                  const SizedBox(width: 10),
                  Container(
                    padding: const EdgeInsets.all(6),
                    decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(10)),
                    child: QrImageView(data: '${d['card']}', size: 116, padding: EdgeInsets.zero),
                  ),
                ]),
              ),
              Padding(
                padding: const EdgeInsets.symmetric(horizontal: 12),
                child: Row(children: [
                  _stat(t('Wallet'), tk(d['balance'])),
                  _stat(t('This month'), tk(tot['month'])),
                  _stat(t('All time'), tk(tot['all'])),
                ]),
              ),
              Padding(
                padding: const EdgeInsets.all(12),
                child: FilledButton.icon(
                  onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const WalletScreen())).then((_) => reload()),
                  icon: const Icon(Icons.send_to_mobile),
                  label: Text(t('Withdraw to bKash / Nagad / bank')),
                ),
              ),
              Padding(padding: const EdgeInsets.fromLTRB(16, 4, 16, 4), child: Text(t('Referral bills'), style: const TextStyle(fontWeight: FontWeight.w800))),
              if (sales.isEmpty) Padding(padding: const EdgeInsets.all(16), child: Text(t('No referral sales yet.'), style: const TextStyle(color: Colors.black54))),
              for (final s in sales)
                ListTile(
                  dense: true,
                  title: Text('${s['number']} · ${s['branch'] ?? ''}'),
                  subtitle: Text('${s['mode'] == 'SELF' ? '👤 ${t('Me')}' : '👨‍👩‍👧 ${t('My guests')}'} · ${s['date']} · ${t('bill')} ${tk(s['total'])}'),
                  trailing: Text(s['status'] == 'PAID' ? tk(s['commission']) : t('when paid'), style: TextStyle(fontWeight: FontWeight.w800, color: s['status'] == 'PAID' ? Colors.green.shade800 : Colors.black45)),
                ),
            ]),
          );
        },
      ),
    );
  }

  Widget _stat(String label, String value) => Expanded(
        child: Card(
          child: Padding(
            padding: const EdgeInsets.symmetric(vertical: 10, horizontal: 8),
            child: Column(children: [Text(label, style: const TextStyle(fontSize: 12, color: Colors.black54)), Text(value, style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w800))]),
          ),
        ),
      );
}
