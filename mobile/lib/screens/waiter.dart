import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/i18n.dart';
import '../core/session.dart';
import '../core/ui.dart';
import 'scan.dart';

/// Waiter: my tables (set by the branch manager) with the open bill and what the kitchen is doing.
class WaiterScreen extends StatelessWidget {
  const WaiterScreen({super.key});

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(t('My tables'))),
      body: Loader<Map>(
        load: () async => await Api.get('/waiter/tables') as Map,
        builder: (context, d, reload) {
          final tables = List<Map>.from(d['tables'] ?? []);
          if (tables.isEmpty) return ListView(children: [EmptyNote(t('No tables yet — the branch manager gives you tables in “Table waiters”.'))]);
          return GridView.count(
            padding: const EdgeInsets.all(12),
            crossAxisCount: 2,
            mainAxisSpacing: 10,
            crossAxisSpacing: 10,
            childAspectRatio: .95,
            children: [
              for (final tb in tables)
                InkWell(
                  borderRadius: BorderRadius.circular(16),
                  onTap: () async {
                    await Navigator.push(context, MaterialPageRoute(builder: (_) => TakeOrderScreen(table: tb, directKot: d['direct_kot'] == true)));
                    reload();
                  },
                  child: Container(
                    padding: const EdgeInsets.all(12),
                    decoration: BoxDecoration(
                      color: tb['order'] == null ? Colors.white : (tb['order']['kot_sent'] == false ? Colors.purple.shade50 : Colors.orange.shade50),
                      borderRadius: BorderRadius.circular(16),
                      border: Border.all(color: tb['order'] == null ? Colors.grey.shade300 : brand),
                    ),
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Row(children: [
                        Text('${t('Table')} ${tb['name']}', style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
                        const Spacer(),
                        Text('${tb['seats'] ?? ''}👤', style: const TextStyle(color: Colors.grey)),
                      ]),
                      const SizedBox(height: 6),
                      if (tb['order'] == null) Text(t('Free — tap to take an order'), style: const TextStyle(color: Colors.grey)),
                      if (tb['order'] != null) ...[
                        Text('${tb['order']['number']} · ${tk(tb['order']['total'])}', style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 12)),
                        if (tb['order']['kot_sent'] == false) Text(t('Waiting for the cashier (KOT)'), style: TextStyle(color: Colors.purple.shade700, fontSize: 12, fontWeight: FontWeight.w600)),
                        const SizedBox(height: 4),
                        Expanded(
                          child: ListView(physics: const NeverScrollableScrollPhysics(), children: [
                            for (final it in tb['order']['items'])
                              Text('${_icon(it['state'])} ${qty(it['qty'])}× ${it['name']}', maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 12)),
                          ]),
                        ),
                      ],
                    ]),
                  ),
                ),
            ],
          );
        },
      ),
    );
  }

  static String _icon(String? s) => switch (s) { 'HOLD' => '⏸', 'NEW' => '🍳', 'READY' => '✅', _ => '🍽' };
}

class TakeOrderScreen extends StatefulWidget {
  final Map table;
  final bool directKot;
  const TakeOrderScreen({super.key, required this.table, required this.directKot});
  @override
  State<TakeOrderScreen> createState() => _TakeOrderScreenState();
}

class _TakeOrderScreenState extends State<TakeOrderScreen> {
  List<Map> menu = [];
  String cat = '';
  final cart = <int, double>{};
  final note = TextEditingController();
  bool loading = true, busy = false;
  Map? ref; // the member whose card was scanned (discount + commission)
  String refMode = 'GUEST'; // SELF = the member is eating, GUEST = their friends / family

  Future<void> scanRef() async {
    final code = await Navigator.push<String>(context, MaterialPageRoute(builder: (_) => QrScanScreen(title: t('Referral card'), hint: t('Scan the QR on the guest’s member card'))));
    if (code == null || !mounted) return;
    try {
      final m = await Api.get('/waiter/referral', {'code': code});
      if (mounted) {
        setState(() {
          ref = Map.from(m);
          refMode = 'GUEST';
        });
      }
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message, error: true);
    }
  }

  @override
  void initState() {
    super.initState();
    Api.get('/waiter/menu').then((m) => setState(() {
          menu = List<Map>.from(m);
          loading = false;
        })).catchError((e) {
      if (mounted) {
        setState(() => loading = false);
        toast(context, '$e', error: true);
      }
    });
  }

  /// "discount 10% · commission 5% (all food)" for the chosen case
  String _rates(String k) {
    final r = Map.from(ref?[k] ?? {});
    return '${t('discount')} ${r['discount'] ?? 0}% · ${t('commission')} ${r['commission'] ?? 0}% (${t('all food')})';
  }

  double get total => cart.entries.fold(0, (s, e) => s + e.value * ((menu.firstWhere((m) => m['id'] == e.key)['price'] ?? 0) as num));

  Future<void> send() async {
    if (cart.isEmpty) return;
    setState(() => busy = true);
    final r = await run(context, () => Api.post('/waiter/orders', {
          'table_id': widget.table['id'], 'note': note.text, if (ref != null) 'referral': ref!['phone'], if (ref != null) 'referral_mode': refMode,
          'lines': [for (final e in cart.entries) {'item_id': e.key, 'qty': e.value}],
        }));
    if (!mounted) return;
    setState(() => busy = false);
    if (r != null) Navigator.pop(context);
  }

  @override
  Widget build(BuildContext context) {
    final cats = menu.map((m) => '${m['category']}').toSet().toList();
    final list = menu.where((m) => cat.isEmpty || m['category'] == cat).toList();
    final bn = Session.I.lang == 'bn';
    return Scaffold(
      appBar: AppBar(title: Text('${t('Table')} ${widget.table['name']} · ${t('new order')}')),
      body: loading
          ? const Center(child: CircularProgressIndicator())
          : Column(children: [
              SizedBox(
                height: 48,
                child: ListView(scrollDirection: Axis.horizontal, padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 6), children: [
                  for (final c in ['', ...cats])
                    Padding(padding: const EdgeInsets.only(right: 6), child: ChoiceChip(label: Text(c.isEmpty ? t('All') : c), selected: cat == c, onSelected: (_) => setState(() => cat = c))),
                ]),
              ),
              Expanded(
                child: ListView(children: [
                  for (final m in list)
                    ListTile(
                      title: Text(bn && m['name_bn'] != null ? m['name_bn'] : m['name']),
                      subtitle: Text(tk(m['price'])),
                      trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                        if ((cart[m['id']] ?? 0) > 0) ...[
                          IconButton(icon: const Icon(Icons.remove_circle_outline), onPressed: () => setState(() {
                                final q = (cart[m['id']] ?? 0) - 1;
                                q <= 0 ? cart.remove(m['id']) : cart[m['id']] = q;
                              })),
                          Text(qty(cart[m['id']]), style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 16)),
                        ],
                        IconButton(icon: const Icon(Icons.add_circle, color: brand), onPressed: () => setState(() => cart[m['id']] = (cart[m['id']] ?? 0) + 1)),
                      ]),
                    ),
                ]),
              ),
              SafeArea(
                child: Padding(
                  padding: const EdgeInsets.fromLTRB(12, 4, 12, 12),
                  child: Column(children: [
                    if (Session.I.me?['referral_on'] == true)
                      Row(children: [
                        Expanded(
                          child: ref == null
                              ? Text(t('Guest has a member card?'), style: const TextStyle(color: Colors.black54))
                              : Text('🎁 ${ref!['name']} · ${ref!['type']}', style: TextStyle(color: Colors.green.shade800, fontWeight: FontWeight.w700), overflow: TextOverflow.ellipsis),
                        ),
                        if (ref != null) IconButton(icon: const Icon(Icons.close), onPressed: () => setState(() => ref = null)),
                        TextButton.icon(onPressed: scanRef, icon: const Icon(Icons.qr_code_scanner), label: Text(ref == null ? t('Scan card') : t('Change'))),
                      ]),
                    if (ref != null)
                      Padding(
                        padding: const EdgeInsets.only(bottom: 6),
                        child: SegmentedButton<String>(
                          segments: [
                            ButtonSegment(value: 'SELF', label: Text('👤 ${t('Member himself')}'), tooltip: _rates('self')),
                            ButtonSegment(value: 'GUEST', label: Text('👨‍👩‍👧 ${t('Friend / family')}'), tooltip: _rates('guest')),
                          ],
                          selected: {refMode},
                          onSelectionChanged: (v) => setState(() => refMode = v.first),
                        ),
                      ),
                    if (ref != null) Text(_rates(refMode == 'SELF' ? 'self' : 'guest'), style: const TextStyle(fontSize: 12, color: Colors.black54)),
                    TextField(controller: note, decoration: InputDecoration(hintText: t('Note for the kitchen (less spicy, no onion…)'), isDense: true)),
                    const SizedBox(height: 8),
                    SizedBox(
                      width: double.infinity,
                      height: 54,
                      child: FilledButton(
                        onPressed: cart.isEmpty || busy ? null : send,
                        child: Text(cart.isEmpty ? t('Add items') : '${widget.directKot ? t('Send to kitchen') : t('Send to cashier')} · ${cart.values.fold<double>(0, (a, b) => a + b).toStringAsFixed(0)} · ${tk(total)}', style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w800)),
                      ),
                    ),
                  ]),
                ),
              ),
            ]),
    );
  }
}
