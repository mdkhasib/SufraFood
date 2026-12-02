import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/i18n.dart';
import '../core/session.dart';
import '../core/ui.dart';

/// Super Admin: open the app as another (demo) account to test it, one by one.
class SwitchAccountScreen extends StatefulWidget {
  const SwitchAccountScreen({super.key});
  @override
  State<SwitchAccountScreen> createState() => _SwitchAccountScreenState();
}

class _SwitchAccountScreenState extends State<SwitchAccountScreen> {
  final q = TextEditingController();
  final key = GlobalKey<LoaderState<dynamic>>();
  bool busy = false;
  bool demo = false;

  Future<void> go(Map a) async {
    setState(() => busy = true);
    try {
      Navigator.of(context).popUntil((r) => r.isFirst);
      await Session.I.switchTo(a['id'] as int, demo: demo);
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message, error: true);
    } catch (e) {
      if (mounted) toast(context, e.toString(), error: true);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(t('Switch account (testing)'))),
      body: Column(children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(12, 12, 12, 4),
          child: Text(t('Open the app exactly as that person sees it, without their password. The orange bar at the top brings you back.'), style: const TextStyle(color: Colors.black54)),
        ),
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
          child: TextField(
            controller: q,
            textInputAction: TextInputAction.search,
            decoration: InputDecoration(prefixIcon: const Icon(Icons.search), hintText: t('name, ID, role or branch…'), border: const OutlineInputBorder(), isDense: true),
            onSubmitted: (_) => key.currentState?.reload(),
          ),
        ),
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 12),
          child: SegmentedButton<bool>(
            segments: [ButtonSegment(value: false, label: Text(t('Production'))), ButtonSegment(value: true, label: Text('🧪 ${t('Demo database')}'))],
            selected: {demo},
            onSelectionChanged: (v) {
              setState(() => demo = v.first);
              key.currentState?.reload();
            },
          ),
        ),
        if (busy) const LinearProgressIndicator(),
        Expanded(
          child: Loader<dynamic>(
            key: key,
            load: () => Api.get('/switch-accounts', {'q': q.text.trim(), if (demo) 'db': 'demo'}),
            builder: (context, data, reload) {
              final list = List<Map>.from(data as List);
              if (list.isEmpty) return Center(child: Text(t('No account found.')));
              return RefreshIndicator(
                onRefresh: reload,
                child: ListView.separated(
                  itemCount: list.length,
                  separatorBuilder: (_, _) => const Divider(height: 1),
                  itemBuilder: (context, i) {
                    final a = list[i];
                    return ListTile(
                      leading: CircleAvatar(backgroundColor: a['key'] != null ? brand : Colors.grey.shade400, child: Text((a['name'] ?? '?').toString().substring(0, 1), style: const TextStyle(color: Colors.white))),
                      title: Text('${a['name']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                      subtitle: Text([a['employee_code'], a['key'] ?? a['role'], a['location']].where((x) => x != null && '$x'.isNotEmpty).join(' · ')),
                      trailing: const Icon(Icons.login),
                      onTap: busy ? null : () => go(a),
                    );
                  },
                ),
              );
            },
          ),
        ),
      ]),
    );
  }
}

/// The orange bar shown on every screen while the Super Admin is testing another account.
class SwitchedBar extends StatelessWidget {
  const SwitchedBar({super.key});
  @override
  Widget build(BuildContext context) {
    final s = Session.I;
    if (!s.switched) return const SizedBox.shrink();
    return Material(
      color: Colors.amber.shade200,
      child: SafeArea(
        bottom: false,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(12, 4, 4, 4),
          child: Row(children: [
            const Icon(Icons.swap_horiz, size: 20),
            const SizedBox(width: 6),
            Expanded(child: Text('${t('Testing as')} ${s.me?['name'] ?? ''} (${s.me?['employee_code'] ?? ''})', style: const TextStyle(fontWeight: FontWeight.w700), overflow: TextOverflow.ellipsis)),
            TextButton.icon(
              onPressed: () async {
                Navigator.of(context).popUntil((r) => r.isFirst);
                await s.switchBack();
              },
              icon: const Icon(Icons.undo, size: 18),
              label: Text(t('Back to Super Admin')),
            ),
          ]),
        ),
      ),
    );
  }
}
