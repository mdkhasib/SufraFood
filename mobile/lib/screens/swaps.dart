import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/i18n.dart';
import '../core/session.dart';
import '../core/ui.dart';

/// Shift swaps: ask a colleague → they agree → the branch manager approves → the roster switches by itself.
class ShiftSwapScreen extends StatelessWidget {
  const ShiftSwapScreen({super.key});

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(t('Shift swaps'))),
      body: Loader<Map>(
        load: () async => await Api.get('/shift-swaps') as Map,
        builder: (context, d, reload) {
          Future<void> act(int id, String a) async {
            await run(context, () => Api.post('/shift-swaps/$id/$a'));
            await reload();
          }

          return ListView(padding: const EdgeInsets.only(bottom: 24), children: [
            if (Session.I.can('shifts.swap'))
              Padding(
                padding: const EdgeInsets.all(12),
                child: FilledButton.icon(onPressed: () => _ask(context, d, reload), icon: const Icon(Icons.swap_horiz), label: Text(t('Ask to switch a shift'))),
              ),
            if ((d['to_approve'] as List).isNotEmpty) ...[
              SectionTitle(t('To approve')),
              for (final s in d['to_approve'])
                Card(
                  margin: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
                  child: ListTile(
                    title: Text('${s['requester']} ↔ ${s['target']}'),
                    subtitle: Text('${s['date']}${s['reason'] != null ? ' · ${s['reason']}' : ''}'),
                    trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                      IconButton(icon: const Icon(Icons.close, color: Colors.red), onPressed: () => act(s['id'], 'reject')),
                      IconButton(icon: Icon(Icons.check_circle, color: Colors.green.shade700), onPressed: () => act(s['id'], 'approve')),
                    ]),
                  ),
                ),
            ],
            SectionTitle(t('Mine')),
            if ((d['mine'] as List).isEmpty) EmptyNote(t('No swaps yet')),
            for (final s in d['mine'])
              ListTile(
                title: Text(s['mine'] == true ? '${t('I asked')} ${s['target']}' : '${s['requester']} ${t('asked me')}'),
                subtitle: Text('${s['date']}${s['reason'] != null ? ' · ${s['reason']}' : ''}'),
                trailing: s['to_me'] == true && s['status'] == 'PENDING_TARGET'
                    ? Row(mainAxisSize: MainAxisSize.min, children: [
                        TextButton(onPressed: () => act(s['id'], 'decline'), child: Text(t('No'))),
                        FilledButton(onPressed: () => act(s['id'], 'accept'), child: Text(t('Agree'))),
                      ])
                    : StatusChip(s['status']),
              ),
          ]);
        },
      ),
    );
  }

  Future<void> _ask(BuildContext context, Map d, Future<void> Function() reload) async {
    final days = List<Map>.from(d['my_days']);
    final people = List<Map>.from(d['colleagues']);
    if (days.isEmpty || people.isEmpty) {
      toast(context, t('You have no roster for the next 3 weeks yet.'), error: true);
      return;
    }
    String date = days.first['date'];
    int who = people.first['id'];
    final reason = TextEditingController();
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text(t('Ask to switch a shift')),
          content: Column(mainAxisSize: MainAxisSize.min, children: [
            DropdownButtonFormField<String>(isExpanded: true, initialValue: date, items: [for (final x in days) DropdownMenuItem(value: x['date'] as String, child: Text(x['label'], overflow: TextOverflow.ellipsis))], onChanged: (v) => set(() => date = v!)),
            DropdownButtonFormField<int>(isExpanded: true, initialValue: who, items: [for (final p in people) DropdownMenuItem(value: p['id'] as int, child: Text(p['name']))], onChanged: (v) => set(() => who = v!)),
            TextField(controller: reason, decoration: InputDecoration(labelText: t('Reason'))),
          ]),
          actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: Text(t('Cancel'))), FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text(t('Send')))],
        ),
      ),
    );
    if (ok == true && context.mounted) {
      await run(context, () => Api.post('/shift-swaps', {'date': date, 'target_id': who, 'reason': reason.text}));
      await reload();
    }
  }
}
