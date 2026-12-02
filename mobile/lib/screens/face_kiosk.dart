import 'dart:convert';

import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/face.dart';
import '../core/gps.dart';
import '../core/i18n.dart';
import '../core/report.dart';
import '../core/session.dart';
import '../core/ui.dart';

/// Takes a face photo (own or, for a manager / branch phone, a staff member's) and sends it.
Future<void> enrolFace(BuildContext context, {Map? person, Future<void> Function()? after}) async {
  final cap = await Navigator.push<FaceCapture>(context, MaterialPageRoute(builder: (_) => FaceCameraScreen(title: person == null ? t('My face photo') : '${t('Face photo')}: ${person['name']}', liveness: false)));
  if (cap == null || !context.mounted) return;
  await run(context, () => Api.multipart('/face/enrol', {'signature': jsonEncode(cap.signature), if (person != null) 'user_id': '${person['id']}'}, filePath: cap.photoPath));
  await Session.I.refreshMe();
  await after?.call();
}

/// The branch phone (cashier / manager): staff look at the camera to check in or out.
class FaceKioskScreen extends StatefulWidget {
  const FaceKioskScreen({super.key});
  @override
  State<FaceKioskScreen> createState() => _FaceKioskScreenState();
}

class _FaceKioskScreenState extends State<FaceKioskScreen> {
  final key = GlobalKey<LoaderState>();
  bool busy = false;
  String? last;

  Future<Map<String, dynamic>> load() async {
    final d = Map<String, dynamic>.from(await Api.get('/face/staff'));
    d['pending'] = Session.I.can('attendance.team_view') ? await Api.get('/face/pending') : [];
    return d;
  }

  /// Scan a face; [person] = check only this person (picked from the list).
  Future<void> scan({Map? person}) async {
    final cap = await Navigator.push<FaceCapture>(context, MaterialPageRoute(builder: (_) => FaceCameraScreen(title: person == null ? t('Face attendance') : person['name'])));
    if (cap == null || !mounted) return;
    setState(() => busy = true);
    try {
      final fix = await gpsFix();
      final r = await Api.multipart('/face/punch', {
        'signature': jsonEncode(cap.signature), 'lat': '${fix['lat']}', 'lng': '${fix['lng']}', 'accuracy': '${fix['accuracy']}',
        if (person != null) 'user_id': '${person['id']}',
      }, filePath: cap.photoPath);
      if (!mounted) return;
      setState(() => last = '${r['action'] == 'in' ? '✅' : '👋'} ${r['message']} · ${r['time']}');
      await showDialog(
        context: context,
        builder: (ctx) => AlertDialog(
          icon: Icon(r['action'] == 'in' ? Icons.login : Icons.logout, size: 48, color: Colors.green.shade700),
          title: Text(r['name'] ?? ''),
          content: Text('${r['message']}\n${r['time']}', textAlign: TextAlign.center, style: const TextStyle(fontSize: 18)),
          actions: [FilledButton(onPressed: () => Navigator.pop(ctx), child: const Text('OK'))],
        ),
      );
      key.currentState?.reload();
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message, error: true);
    } catch (e, st) {
      reportError('face.punch', e, st);
      if (mounted) toast(context, t(friendly(e)), error: true);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(t('Face attendance'))),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: busy ? null : () => scan(),
        icon: busy ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2)) : const Icon(Icons.face_retouching_natural),
        label: Text(t('Scan face'), style: const TextStyle(fontWeight: FontWeight.w800)),
      ),
      body: Loader<Map<String, dynamic>>(
        key: key,
        load: load,
        builder: (context, d, reload) {
          final staff = List<Map>.from(d['staff'] ?? []);
          final pending = List<Map>.from(d['pending'] ?? []);
          return ListView(padding: const EdgeInsets.only(bottom: 96), children: [
            Card(
              margin: const EdgeInsets.all(12),
              color: Colors.orange.shade50,
              child: Padding(
                padding: const EdgeInsets.all(14),
                child: Text(d['kiosk'] == true
                    ? t('Press “Scan face”: the person looks at the camera, then smiles. First scan = check in, next = check out. If the face is not recognised, tap the name below.')
                    : t('This phone cannot scan faces for others (Company settings → Attendance). You can approve face photos here.')),
              ),
            ),
            if (last != null) Padding(padding: const EdgeInsets.symmetric(horizontal: 16), child: Text(last!, style: const TextStyle(fontWeight: FontWeight.w700))),
            if (pending.isNotEmpty) ...[
              SectionTitle('${t('Photos to check')} (${pending.length})'),
              for (final p in pending)
                ListTile(
                  leading: CircleAvatar(radius: 26, backgroundImage: p['photo'] != null ? NetworkImage(p['photo']) : null),
                  title: Text(p['name'] ?? ''),
                  subtitle: Text(p['code'] ?? ''),
                  trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                    IconButton(icon: const Icon(Icons.close, color: Colors.red), onPressed: () async {
                      await run(context, () => Api.post('/face/${p['id']}/verify', {'approve': false}));
                      reload();
                    }),
                    IconButton(icon: Icon(Icons.check_circle, color: Colors.green.shade700), onPressed: () async {
                      await run(context, () => Api.post('/face/${p['id']}/verify', {'approve': true}));
                      reload();
                    }),
                  ]),
                ),
            ],
            SectionTitle(t('Staff today')),
            for (final p in staff)
              ListTile(
                leading: CircleAvatar(backgroundImage: p['photo'] != null ? NetworkImage(p['photo']) : null, child: p['photo'] == null ? const Icon(Icons.person) : null),
                title: Text(p['name'] ?? ''),
                subtitle: Text([
                  p['position'] ?? '',
                  if (p['in'] != null) 'In ${p['in']}',
                  if (p['out'] != null) 'Out ${p['out']}',
                  if (p['method'] == 'GPS') t('GPS only'),
                ].where((e) => '$e'.isNotEmpty).join(' · ')),
                trailing: StatusChip(p['face_status'] == 'VERIFIED' ? (p['out'] != null ? 'OUT' : (p['in'] != null ? 'IN' : 'READY')) : p['face_status']),
                onTap: () => showModalBottomSheet(
                  context: context,
                  builder: (ctx) => SafeArea(
                    child: Column(mainAxisSize: MainAxisSize.min, children: [
                      ListTile(title: Text(p['name'] ?? '', style: const TextStyle(fontWeight: FontWeight.w800))),
                      if (p['face_status'] == 'VERIFIED' && d['kiosk'] == true)
                        ListTile(leading: const Icon(Icons.face), title: Text(t('Scan this person (check in / out)')), onTap: () {
                          Navigator.pop(ctx);
                          scan(person: p);
                        }),
                      ListTile(leading: const Icon(Icons.add_a_photo), title: Text(p['face_status'] == 'NONE' ? t('Take face photo') : t('Take a new face photo')), onTap: () {
                        Navigator.pop(ctx);
                        enrolFace(context, person: p, after: reload);
                      }),
                    ]),
                  ),
                ),
              ),
          ]);
        },
      ),
    );
  }
}
