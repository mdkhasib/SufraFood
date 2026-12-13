import 'dart:async';

import 'package:geolocator/geolocator.dart';

import 'api.dart';
import 'report.dart';

/// On-duty location sharing (branch geofence). Runs only while the server says this person is checked in at a branch
/// ("tracking": true in /me). A persistent notification shows while it runs, so it keeps working with the app in the
/// background; it stops by itself at check-out, logout, or when the server answers "tracking: false".
class Tracker {
  static StreamSubscription<Position>? _sub;
  static Timer? _timer;
  static DateTime? _lastSent;
  static Position? _last;
  static int _every = 2;

  static bool get running => _sub != null;

  /// start / stop to match the signed-in person's state
  static Future<void> sync(Map<String, dynamic>? me) async {
    final want = me != null && me['tracking'] == true;
    _every = ((me?['track_every'] ?? 2) as num).toInt().clamp(1, 30);
    if (want && !running) {
      await _start();
    } else if (!want && running) {
      await stop();
    }
  }

  static Future<void> _start() async {
    try {
      if (!await Geolocator.isLocationServiceEnabled()) return;
      var perm = await Geolocator.checkPermission();
      if (perm == LocationPermission.denied) perm = await Geolocator.requestPermission();
      if (perm == LocationPermission.denied || perm == LocationPermission.deniedForever) return;
      final settings = AndroidSettings(
        accuracy: LocationAccuracy.high,
        distanceFilter: 10,
        intervalDuration: Duration(minutes: _every),
        foregroundNotificationConfig: const ForegroundNotificationConfig(
          notificationTitle: 'Sufra GroupOps · on duty',
          notificationText: 'Sharing your location with your branch while you are checked in',
          notificationChannelName: 'On-duty location',
          notificationIcon: AndroidResource(name: 'ic_stat_sufra', defType: 'drawable'),
          enableWakeLock: true,
          setOngoing: true,
        ),
      );
      _sub = Geolocator.getPositionStream(locationSettings: settings).listen((p) {
        _last = p;
        _send();
      }, onError: (e, st) => reportError('tracker.stream', e, st));
      // a fresh position at least every interval, even when standing still (distanceFilter)
      _timer = Timer.periodic(Duration(minutes: _every), (_) async {
        try {
          _last = await Geolocator.getCurrentPosition(locationSettings: const LocationSettings(accuracy: LocationAccuracy.high, timeLimit: Duration(seconds: 20)));
        } catch (_) {}
        _send(force: true);
      });
    } catch (e, st) {
      reportError('tracker.start', e, st);
    }
  }

  static Future<void> _send({bool force = false}) async {
    final p = _last;
    if (p == null || Api.token == null) return;
    final now = DateTime.now();
    if (!force && _lastSent != null && now.difference(_lastSent!) < const Duration(seconds: 55)) return;
    _lastSent = now;
    try {
      final r = await Api.post('/track', {'lat': p.latitude, 'lng': p.longitude, 'accuracy': p.accuracy});
      if (r is Map && r['tracking'] == false) await stop();
    } catch (_) {
      // no network: the next position tries again
    }
  }

  static Future<void> stop() async {
    await _sub?.cancel();
    _sub = null;
    _timer?.cancel();
    _timer = null;
    _last = null;
  }
}
