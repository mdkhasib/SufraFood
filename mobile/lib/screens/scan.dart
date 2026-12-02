import 'package:material_ui/material_ui.dart';
import 'package:mobile_scanner/mobile_scanner.dart';

import '../core/i18n.dart';
import '../core/report.dart';

/// Back camera QR / barcode scanner: returns the first code it reads (a member's referral card, an asset label …).
class QrScanScreen extends StatefulWidget {
  final String title;
  final String hint;
  const QrScanScreen({super.key, required this.title, this.hint = ''});

  @override
  State<QrScanScreen> createState() => _QrScanScreenState();
}

class _QrScanScreenState extends State<QrScanScreen> {
  final ctrl = MobileScannerController(detectionSpeed: DetectionSpeed.noDuplicates, formats: const [BarcodeFormat.qrCode, BarcodeFormat.code128]);
  bool done = false;
  final typed = TextEditingController();

  @override
  void dispose() {
    ctrl.dispose();
    super.dispose();
  }

  void _finish(String v) {
    if (done || v.trim().isEmpty) return;
    done = true;
    Navigator.pop(context, v.trim());
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: Colors.black,
      appBar: AppBar(
        title: Text(widget.title),
        backgroundColor: Colors.black,
        foregroundColor: Colors.white,
        actions: [IconButton(icon: const Icon(Icons.flash_on), onPressed: () => ctrl.toggleTorch())],
      ),
      body: Column(children: [
        Expanded(
          child: Stack(alignment: Alignment.center, children: [
            MobileScanner(
              controller: ctrl,
              onDetect: (cap) {
                final v = cap.barcodes.map((b) => b.rawValue).whereType<String>().firstOrNull;
                if (v != null) _finish(v);
              },
              errorBuilder: (ctx, e) {
                reportError('qr.scan', e);
                return Center(
                  child: Padding(
                    padding: const EdgeInsets.all(24),
                    child: Text('${t('Camera not available')}\n${t(friendly(e))}', textAlign: TextAlign.center, style: const TextStyle(color: Colors.white)),
                  ),
                );
              },
            ),
            IgnorePointer(
              child: Container(width: 240, height: 240, decoration: BoxDecoration(border: Border.all(color: Colors.white70, width: 3), borderRadius: BorderRadius.circular(18))),
            ),
          ]),
        ),
        Container(
          color: Colors.black,
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 24),
          child: SafeArea(
            top: false,
            child: Column(children: [
              Text(widget.hint.isEmpty ? t('Hold the QR code inside the square') : widget.hint, style: const TextStyle(color: Colors.white70), textAlign: TextAlign.center),
              const SizedBox(height: 10),
              Row(children: [
                Expanded(
                  child: TextField(
                    controller: typed,
                    keyboardType: TextInputType.phone,
                    style: const TextStyle(color: Colors.white),
                    decoration: InputDecoration(
                      hintText: t('…or type the mobile number'),
                      hintStyle: const TextStyle(color: Colors.white38),
                      isDense: true,
                      enabledBorder: const OutlineInputBorder(borderSide: BorderSide(color: Colors.white38)),
                    ),
                    onSubmitted: _finish,
                  ),
                ),
                const SizedBox(width: 8),
                FilledButton(onPressed: () => _finish(typed.text), child: Text(t('OK'))),
              ]),
            ]),
          ),
        ),
      ]),
    );
  }
}
