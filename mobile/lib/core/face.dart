import 'dart:math';

import 'package:camera/camera.dart';
import 'package:google_mlkit_face_detection/google_mlkit_face_detection.dart';
import 'package:material_ui/material_ui.dart';

import 'i18n.dart';

/// What the face camera returns: the face measurements (sent to the server) and the photo file.
class FaceCapture {
  final List<double> signature;
  final String photoPath;
  FaceCapture(this.signature, this.photoPath);
}

/// Contours used for the face measurements (lips are left out: they change when people talk or smile).
const _contours = [
  FaceContourType.face, FaceContourType.leftEyebrowTop, FaceContourType.leftEyebrowBottom, FaceContourType.rightEyebrowTop,
  FaceContourType.rightEyebrowBottom, FaceContourType.leftEye, FaceContourType.rightEye, FaceContourType.noseBridge,
  FaceContourType.noseBottom, FaceContourType.leftCheek, FaceContourType.rightCheek,
];

/// Face shape as numbers: every contour point, moved so the eyes are level, centred between the eyes and scaled by
/// the eye distance — so distance from the camera and a slight tilt do not matter.
List<double>? faceSignature(Face f) {
  final pts = <Point<int>>[];
  for (final c in _contours) {
    final p = f.contours[c]?.points;
    if (p == null || p.isEmpty) return null;
    pts.addAll(p);
  }
  Point<double> centre(FaceContourType c) {
    final p = f.contours[c]!.points;
    return Point(p.map((e) => e.x).reduce((a, b) => a + b) / p.length, p.map((e) => e.y).reduce((a, b) => a + b) / p.length);
  }

  final l = centre(FaceContourType.leftEye), r = centre(FaceContourType.rightEye);
  final mid = Point((l.x + r.x) / 2, (l.y + r.y) / 2);
  final d = sqrt(pow(r.x - l.x, 2) + pow(r.y - l.y, 2));
  if (d < 10) return null;
  final a = atan2(r.y - l.y, r.x - l.x);
  final out = <double>[];
  for (final p in pts) {
    final x = p.x - mid.x, y = p.y - mid.y;
    out.add(double.parse(((x * cos(-a) - y * sin(-a)) / d).toStringAsFixed(4)));
    out.add(double.parse(((x * sin(-a) + y * cos(-a)) / d).toStringAsFixed(4)));
  }
  return out;
}

double _similar(List<double> a, List<double> b) {
  if (a.length != b.length) return 0;
  var s = 0.0;
  for (var i = 0; i < a.length; i++) {
    s += pow(a[i] - b[i], 2);
  }
  return max(0, 1 - sqrt(s / a.length) / 0.3);
}

/// Front camera with a face guide. [liveness]: after the straight photo, the person must smile for a second photo
/// (a printed photo or a phone screen cannot change expression).
class FaceCameraScreen extends StatefulWidget {
  final String title;
  final bool liveness;
  const FaceCameraScreen({super.key, required this.title, this.liveness = true});

  @override
  State<FaceCameraScreen> createState() => _FaceCameraScreenState();
}

class _FaceCameraScreenState extends State<FaceCameraScreen> {
  CameraController? cam;
  final detector = FaceDetector(options: FaceDetectorOptions(enableContours: true, enableClassification: true, performanceMode: FaceDetectorMode.accurate));
  String hint = '';
  String? error;
  bool busy = false;
  FaceCapture? first; // the straight photo, waiting for the smile check

  @override
  void initState() {
    super.initState();
    hint = t('Look straight at the camera, good light, one face only');
    _open();
  }

  Future<void> _open() async {
    try {
      final cams = await availableCameras();
      final front = cams.firstWhere((c) => c.lensDirection == CameraLensDirection.front, orElse: () => cams.first);
      final c = CameraController(front, ResolutionPreset.high, enableAudio: false);
      await c.initialize();
      if (!mounted) return;
      setState(() => cam = c);
    } catch (e) {
      setState(() => error = '${t('Camera not available')}: $e');
    }
  }

  @override
  void dispose() {
    cam?.dispose();
    detector.close();
    super.dispose();
  }

  Future<void> _shoot() async {
    final c = cam;
    if (c == null || busy) return;
    setState(() => busy = true);
    try {
      final file = await c.takePicture();
      final faces = await detector.processImage(InputImage.fromFilePath(file.path));
      if (faces.isEmpty) return _say(t('No face found — come closer, good light'));
      if (faces.length > 1) return _say(t('Only one face in the picture please'));
      final f = faces.first;
      if ((f.headEulerAngleY ?? 0).abs() > 12 || (f.headEulerAngleZ ?? 0).abs() > 12) return _say(t('Look straight at the camera (do not turn or tilt your head)'));
      if ((f.leftEyeOpenProbability ?? 1) < 0.4 || (f.rightEyeOpenProbability ?? 1) < 0.4) return _say(t('Keep your eyes open'));
      final sig = faceSignature(f);
      if (sig == null) return _say(t('Face not clear — try again'));
      if (!widget.liveness) {
        if (mounted) Navigator.pop(context, FaceCapture(sig, file.path));
        return;
      }
      if (first == null) {
        if ((f.smilingProbability ?? 0) > 0.6) return _say(t('First a normal face, no smile'));
        setState(() {
          first = FaceCapture(sig, file.path);
          hint = t('Now SMILE 😊 and press again');
        });
        return;
      }
      // second photo: must be the same face, smiling
      if ((f.smilingProbability ?? 0) < 0.6) return _say(t('Smile please 😊'));
      if (_similar(first!.signature, sig) < 0.6) {
        setState(() => first = null);
        return _say(t('That was a different face — start again'));
      }
      if (mounted) Navigator.pop(context, first);
    } catch (e) {
      _say('$e');
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  void _say(String m) {
    if (mounted) setState(() => hint = m);
  }

  @override
  Widget build(BuildContext context) {
    final c = cam;
    return Scaffold(
      backgroundColor: Colors.black,
      appBar: AppBar(title: Text(widget.title), backgroundColor: Colors.black, foregroundColor: Colors.white),
      body: error != null
          ? Center(child: Padding(padding: const EdgeInsets.all(24), child: Text(error!, style: const TextStyle(color: Colors.white), textAlign: TextAlign.center)))
          : c == null
              ? const Center(child: CircularProgressIndicator())
              : Column(children: [
                  Expanded(
                    child: Stack(alignment: Alignment.center, children: [
                      Center(child: AspectRatio(aspectRatio: 1 / c.value.aspectRatio, child: CameraPreview(c))),
                      IgnorePointer(
                        child: Container(
                          width: 240,
                          height: 310,
                          decoration: BoxDecoration(border: Border.all(color: first == null ? Colors.white70 : Colors.greenAccent, width: 3), borderRadius: BorderRadius.circular(160)),
                        ),
                      ),
                    ]),
                  ),
                  Container(
                    width: double.infinity,
                    color: Colors.black,
                    padding: const EdgeInsets.fromLTRB(16, 12, 16, 24),
                    child: Column(children: [
                      if (widget.liveness) Text(first == null ? '1 / 2' : '2 / 2', style: const TextStyle(color: Colors.white54)),
                      Text(hint, style: const TextStyle(color: Colors.white, fontSize: 16, fontWeight: FontWeight.w600), textAlign: TextAlign.center),
                      const SizedBox(height: 12),
                      SizedBox(
                        width: 76,
                        height: 76,
                        child: FilledButton(
                          style: FilledButton.styleFrom(shape: const CircleBorder(), backgroundColor: Colors.white, foregroundColor: Colors.black),
                          onPressed: busy ? null : _shoot,
                          child: busy ? const CircularProgressIndicator() : const Icon(Icons.camera_alt, size: 32),
                        ),
                      ),
                    ]),
                  ),
                ]),
    );
  }
}
