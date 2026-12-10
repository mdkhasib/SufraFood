import 'dart:async';

import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'api.dart';
import 'i18n.dart';
import 'report.dart';
import 'session.dart';

/// Alert with sound for a new task or notification. While the app is running (open, or in the background while on
/// duty) it asks the server every 30 seconds and raises a phone notification, which plays the phone's alert sound.
/// A closed app gets nothing — that would need a push service.
class Alerts {
  static final _plugin = FlutterLocalNotificationsPlugin();
  static Timer? _timer;
  static bool _ready = false;
  static bool _busy = false;

  static const _details = NotificationDetails(
    android: AndroidNotificationDetails(
      'tasks',
      'Tasks and alerts',
      channelDescription: 'New tasks, orders and messages',
      importance: Importance.max,
      priority: Priority.high,
      playSound: true,
      enableVibration: true,
    ),
  );

  static Future<void> start() async {
    _timer?.cancel();
    try {
      if (!_ready) {
        await _plugin.initialize(settings: const InitializationSettings(android: AndroidInitializationSettings('@mipmap/ic_launcher')));
        await _plugin.resolvePlatformSpecificImplementation<AndroidFlutterLocalNotificationsPlugin>()?.requestNotificationsPermission();
        _ready = true;
      }
    } catch (e, st) {
      reportError('alerts setup', e, st);
    }
    _timer = Timer.periodic(const Duration(seconds: 30), (_) => check());
    await check();
  }

  static void stop() {
    _timer?.cancel();
    _timer = null;
  }

  static Future<void> check() async {
    if (_busy || !_ready || !Session.I.loggedIn) return;
    _busy = true;
    try {
      final d = Map<String, dynamic>.from(await Api.get('/alerts'));
      final tasks = List<Map>.from(d['tasks'] ?? []);
      final notes = List<Map>.from(d['notifications'] ?? []);
      final prefs = await SharedPreferences.getInstance();
      final key = 'alerts_${Session.I.me?['id']}';
      final seen = prefs.getStringList(key);
      final lastTask = int.tryParse(seen?.elementAtOrNull(0) ?? '') ?? 0;
      final lastNote = int.tryParse(seen?.elementAtOrNull(1) ?? '') ?? 0;
      int top(List<Map> list, int was) => list.fold(was, (m, e) => (e['id'] as num).toInt() > m ? (e['id'] as num).toInt() : m);
      await prefs.setStringList(key, ['${top(tasks, lastTask)}', '${top(notes, lastNote)}']);
      if (seen == null) return; // first look after sign-in: remember what is there, do not ring for old things

      final newTasks = tasks.where((e) => (e['id'] as num).toInt() > lastTask).toList();
      for (final task in newTasks.take(3)) {
        await _plugin.show(id: 100000 + (task['id'] as num).toInt() % 100000, title: '📋 ${t('New task')}', body: '${task['title']}', notificationDetails: _details);
      }
      // a notification about one of those tasks would only ring twice
      final fresh = notes.where((n) => (n['id'] as num).toInt() > lastNote && !newTasks.any((task) => '${n['title']} ${n['body']}'.contains('${task['title']}')));
      for (final n in fresh.take(3)) {
        await _plugin.show(id: (n['id'] as num).toInt() % 100000, title: '${n['title']}', body: '${n['body'] ?? ''}', notificationDetails: _details);
      }
    } on ApiException catch (_) {
      // offline or signed out: try again next time
    } catch (e, st) {
      reportError('alerts', e, st);
    } finally {
      _busy = false;
    }
  }
}
