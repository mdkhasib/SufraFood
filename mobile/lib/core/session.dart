import 'dart:math';

import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'api.dart';
import 'tracker.dart';

/// Logged-in user, permissions, enabled features and language.
class Session extends ChangeNotifier {
  static final Session I = Session._();
  Session._();

  Map<String, dynamic>? me;
  Set<String> perms = {};
  Set<String> features = {};
  String lang = 'en';
  bool ready = false;

  /// the Super Admin's own token while they test another account ("switch account")
  String? adminToken;
  bool get switched => adminToken != null;
  bool _switching = false;

  bool get loggedIn => me != null && Api.token != null;
  bool can(String p) => perms.contains(p);
  bool canAny(List<String> ps) => ps.any(perms.contains);
  bool on(String f) => features.contains(f);
  bool get groupWide => me?['group_wide'] == true;
  bool get hasTeam => me?['has_team'] == true;
  String get name => (lang == 'bn' && (me?['name_bn'] ?? '').toString().isNotEmpty) ? me!['name_bn'] : (me?['name'] ?? '');

  Future<void> boot() async {
    final p = await SharedPreferences.getInstance();
    Api.base = p.getString('server') ?? Api.base;
    Api.token = p.getString('token');
    adminToken = p.getString('admin_token');
    lang = p.getString('lang') ?? 'en';
    Api.lang = lang;
    var dev = p.getString('device_id');
    if (dev == null) {
      final r = Random.secure();
      dev = List.generate(16, (_) => r.nextInt(16).toRadixString(16)).join();
      await p.setString('device_id', dev);
    }
    Api.deviceId = dev;
    Api.onUnauthorized = () {
      if (_switching) return;
      switched ? switchBack() : logout(local: true);
    };
    if (Api.token != null) {
      try {
        _setMe(await Api.get('/me'));
      } catch (e) {
        if (e is ApiException && e.status == 401) {
          Api.token = null;
          if (adminToken != null) {
            // the test account's token is gone: come back to the Super Admin
            Api.token = adminToken;
            adminToken = null;
            await p.remove('admin_token');
            await p.setString('token', Api.token!);
            try {
              _setMe(await Api.get('/me'));
            } catch (_) {
              Api.token = null;
            }
          }
        }
      }
    }
    ready = true;
    notifyListeners();
  }

  void _setMe(dynamic m) {
    me = Map<String, dynamic>.from(m);
    perms = Set<String>.from(me!['permissions'] ?? []);
    features = Set<String>.from(me!['features'] ?? []);
    Tracker.sync(me);
  }

  Future<void> refreshMe() async {
    _setMe(await Api.get('/me'));
    notifyListeners();
  }

  Future<void> login(String server, String login, String password, {bool demo = false}) async {
    Api.base = Api.normalize(server);
    final p = await SharedPreferences.getInstance();
    await p.setString('server', Api.base);
    final r = await Api.post('/login', {'login': login.trim(), 'password': password, 'device_id': Api.deviceId, 'device_name': 'android', if (demo) 'demo': true});
    Api.token = r['token'];
    await p.setString('token', Api.token!);
    _setMe(r['user']);
    final serverLang = me!['language']?.toString();
    if (serverLang == 'bn' || serverLang == 'en') await setLang(serverLang!, sync: false);
    notifyListeners();
  }

  /// Super Admin: open the app as another account (to test it); the admin's own token is kept to come back.
  Future<void> switchTo(int userId, {bool demo = false}) async {
    final r = await Api.post('/switch-accounts/$userId', {if (demo) 'db': 'demo'});
    final p = await SharedPreferences.getInstance();
    adminToken ??= Api.token;
    await p.setString('admin_token', adminToken!);
    Api.token = r['token'];
    await p.setString('token', Api.token!);
    _setMe(r['user']);
    notifyListeners();
  }

  /// back to the Super Admin: the test account's token is deleted on the server
  Future<void> switchBack() async {
    if (adminToken == null || _switching) return;
    _switching = true;
    try {
      await Api.post('/logout');
    } catch (_) {
    } finally {
      _switching = false;
    }
    final p = await SharedPreferences.getInstance();
    Api.token = adminToken;
    adminToken = null;
    await p.remove('admin_token');
    await p.setString('token', Api.token!);
    try {
      _setMe(await Api.get('/me'));
    } catch (_) {
      await logout(local: true);
      return;
    }
    notifyListeners();
  }

  Future<void> logout({bool local = false}) async {
    if (!local) {
      try {
        await Api.post('/logout');
      } catch (_) {}
      if (adminToken != null) {
        // signing out while testing an account signs the Super Admin out too
        Api.token = adminToken;
        try {
          await Api.post('/logout');
        } catch (_) {}
      }
    }
    adminToken = null;
    Tracker.stop();
    Api.token = null;
    me = null;
    perms = {};
    features = {};
    final p = await SharedPreferences.getInstance();
    await p.remove('token');
    await p.remove('admin_token');
    notifyListeners();
  }

  Future<void> setLang(String l, {bool sync = true}) async {
    lang = l;
    Api.lang = l;
    final p = await SharedPreferences.getInstance();
    await p.setString('lang', l);
    notifyListeners();
    if (sync && loggedIn) {
      try {
        await Api.post('/me/language', {'language': l});
      } catch (_) {}
    }
  }
}
