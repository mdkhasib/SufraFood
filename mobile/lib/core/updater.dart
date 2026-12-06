import 'dart:async';
import 'dart:convert';

import 'package:http/http.dart' as http;
import 'package:material_ui/material_ui.dart';
import 'package:ota_update/ota_update.dart';

import 'api.dart';
import 'i18n.dart';
import 'report.dart';

/// The newest app on our server (GET /api/app-version).
class Release {
  final String version;
  final int build;
  final String? notes;
  final int size;
  final bool ready;
  const Release(this.version, this.build, this.notes, this.size, this.ready);

  String get mb => size > 0 ? '${(size / 1048576).toStringAsFixed(1)} MB' : '';
}

/// In-app update: the server says which build is newest; "Update" downloads the APK from our own server and opens
/// Android's installer (the phone keeps the app's data and login — no uninstall, no browser download).
class Updater {
  static Release? latest;
  static DateTime? _checked;

  static bool get available => latest != null && latest!.ready && latest!.build > appBuild;

  static String get _base => Api.base.endsWith('/') ? Api.base.substring(0, Api.base.length - 1) : Api.base;

  /// asks the server (at most once every 10 minutes unless [force])
  static Future<Release?> check({bool force = false}) async {
    if (!force && _checked != null && DateTime.now().difference(_checked!) < const Duration(minutes: 10)) return latest;
    try {
      final r = await http.get(Uri.parse('$_base/api/app-version'), headers: {'Accept': 'application/json'}).timeout(const Duration(seconds: 12));
      if (r.statusCode != 200) return latest;
      final j = jsonDecode(r.body) as Map<String, dynamic>;
      latest = Release('${j['version'] ?? ''}', (j['build'] as num?)?.toInt() ?? 0, j['notes'] as String?, (j['size'] as num?)?.toInt() ?? 0, j['ready'] == true);
      _checked = DateTime.now();
    } catch (_) {}
    return latest;
  }

  /// download + install, with a progress dialog
  static Future<void> run(BuildContext context) async {
    final rel = latest;
    if (rel == null) return;
    await showDialog<void>(context: context, barrierDismissible: false, builder: (_) => _UpdateDialog(rel: rel, url: '$_base/download/app'));
  }
}

class _UpdateDialog extends StatefulWidget {
  final Release rel;
  final String url;
  const _UpdateDialog({required this.rel, required this.url});

  @override
  State<_UpdateDialog> createState() => _UpdateDialogState();
}

class _UpdateDialogState extends State<_UpdateDialog> {
  StreamSubscription<OtaEvent>? _sub;
  double? _pct;
  String _msg = '';
  bool _done = false; // the installer is open, or it failed: the dialog can be closed

  @override
  void initState() {
    super.initState();
    _start();
  }

  void _start() {
    setState(() {
      _pct = 0;
      _done = false;
      _msg = t('Downloading the new version…');
    });
    try {
      _sub = OtaUpdate().execute(widget.url, destinationFilename: 'sufra-groupops-${widget.rel.version}.apk').listen((e) {
        if (!mounted) return;
        setState(() {
          switch (e.status) {
            case OtaStatus.DOWNLOADING:
              _pct = (double.tryParse(e.value ?? '') ?? 0) / 100;
              _msg = t('Downloading the new version…');
            case OtaStatus.INSTALLING:
            case OtaStatus.INSTALLATION_DONE:
              _pct = 1;
              _done = true;
              _msg = t('Android is asking to install it: tap “Update” / “Install”. Your login and data stay.');
            case OtaStatus.PERMISSION_NOT_GRANTED_ERROR:
              _done = true;
              _msg = t('Allow this app to install updates: phone Settings → Apps → Sufra GroupOps → Install unknown apps → Allow. Then press Try again.');
            case OtaStatus.ALREADY_RUNNING_ERROR:
              _msg = t('The download is already running…');
            case OtaStatus.CANCELED:
              _done = true;
              _msg = t('Cancelled.');
            default:
              _done = true;
              _msg = t('The update could not be downloaded. Check the internet and try again.');
              reportError('update ${e.status.name}', e.value ?? '');
          }
        });
      }, onError: (Object err, StackTrace st) {
        reportError('update', err, st);
        if (mounted) {
          setState(() {
            _done = true;
            _msg = friendly(err);
          });
        }
      });
    } catch (err, st) {
      reportError('update', err, st);
      _done = true;
      _msg = friendly(err);
    }
  }

  @override
  void dispose() {
    _sub?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final failed = _done && (_pct ?? 0) < 1;
    return AlertDialog(
      title: Text('${t('Update to')} ${widget.rel.version}'),
      content: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
        if (widget.rel.notes != null && widget.rel.notes!.isNotEmpty) Padding(padding: const EdgeInsets.only(bottom: 12), child: Text(widget.rel.notes!, style: const TextStyle(color: Colors.grey))),
        LinearProgressIndicator(value: _pct),
        const SizedBox(height: 8),
        Text(_pct != null && !_done ? '${((_pct ?? 0) * 100).round()} %  ·  ${widget.rel.mb}' : widget.rel.mb, style: const TextStyle(fontSize: 12, color: Colors.grey)),
        const SizedBox(height: 8),
        Text(_msg),
      ]),
      actions: [
        if (!_done)
          TextButton(onPressed: () { OtaUpdate().cancel(); Navigator.pop(context); }, child: Text(t('Cancel')))
        else ...[
          if (failed) TextButton(onPressed: _start, child: Text(t('Try again'))),
          FilledButton(onPressed: () => Navigator.pop(context), child: Text(t('Close'))),
        ],
      ],
    );
  }
}

/// Profile row: "App version 1.5.0 · up to date" or a highlighted "Update to 1.6.0" button.
class UpdateTile extends StatefulWidget {
  const UpdateTile({super.key});

  @override
  State<UpdateTile> createState() => _UpdateTileState();
}

class _UpdateTileState extends State<UpdateTile> {
  bool _busy = true;

  @override
  void initState() {
    super.initState();
    _check(false);
  }

  Future<void> _check(bool force) async {
    setState(() => _busy = true);
    await Updater.check(force: force);
    if (mounted) setState(() => _busy = false);
  }

  @override
  Widget build(BuildContext context) {
    if (Updater.available) {
      final r = Updater.latest!;
      return Card(
        color: Colors.green.shade50,
        margin: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
        child: ListTile(
          leading: const Icon(Icons.system_update, color: Colors.green),
          title: Text('${t('New version')} ${r.version}', style: const TextStyle(fontWeight: FontWeight.w800)),
          subtitle: Text('${t('You have')} $appVersion${r.mb.isNotEmpty ? ' · ${r.mb}' : ''}${r.notes != null ? '\n${r.notes}' : ''}'),
          isThreeLine: r.notes != null,
          trailing: FilledButton(onPressed: () => Updater.run(context), child: Text(t('Update'))),
          onTap: () => Updater.run(context),
        ),
      );
    }
    return ListTile(
      leading: const Icon(Icons.system_update_alt),
      title: Text('${t('App version')} $appVersion'),
      subtitle: Text(_busy ? t('Checking for updates…') : t('Up to date · tap to check again')),
      trailing: _busy ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2)) : const Icon(Icons.refresh),
      onTap: _busy ? null : () => _check(true),
    );
  }
}
