import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;

import 'api.dart';

const appVersion = '1.7.0';
/// must match the +build in pubspec.yaml and config/groupops.php app_release.build on the server
const appBuild = 10;

/// Sends an error the app met on this phone to the server (Super Admin → App errors), so problems with the camera,
/// face scan or QR scan can be seen and fixed. Never throws.
Future<void> reportError(String where, Object error, [StackTrace? stack]) async {
  try {
    final b = Api.base.endsWith('/') ? Api.base.substring(0, Api.base.length - 1) : Api.base;
    var msg = error.toString();
    if (stack != null) msg += '\n${stack.toString().split('\n').take(12).join('\n')}';
    await http
        .post(Uri.parse('$b/api/app-errors'),
            headers: {
              'Accept': 'application/json',
              'Content-Type': 'application/json',
              if (Api.token != null) 'Authorization': 'Bearer ${Api.token}',
            },
            body: jsonEncode({'where': where, 'message': msg, 'device': 'Android ${Platform.operatingSystemVersion}', 'version': appVersion}))
        .timeout(const Duration(seconds: 10));
  } catch (_) {}
}

/// A short, friendly line for the screen; the full text goes to the server.
String friendly(Object e) {
  final s = e.toString();
  if (s.contains('CameraAccessDenied') || s.contains('permission')) return 'Allow the camera for this app (phone Settings → Apps → Sufra GroupOps → Permissions).';
  if (s.contains('CameraException') || s.contains('camera')) return 'The camera had a problem. Close and open this screen again.';
  return 'Something went wrong. Try again — the details were sent to the office.';
}
