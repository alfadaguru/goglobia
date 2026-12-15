import 'package:camera/camera.dart';
import 'package:flutter/material.dart';
import '../core/id_scanner.dart';
import '../core/theme.dart';
import '../data/models.dart';

/// Camera screen for scanning a guest's passport / ID at check-in. On capture it
/// runs on-device MRZ OCR and pops with a [ScannedId] (empty if nothing read).
/// The caller prefills the guest form from the result.
class IdScanScreen extends StatefulWidget {
  const IdScanScreen({super.key});
  @override
  State<IdScanScreen> createState() => _IdScanScreenState();
}

class _IdScanScreenState extends State<IdScanScreen> {
  CameraController? _controller;
  Future<void>? _initFuture;
  bool _busy = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _initFuture = _setup();
  }

  Future<void> _setup() async {
    try {
      final cams = await availableCameras();
      if (cams.isEmpty) {
        setState(() => _error = 'No camera available on this device.');
        return;
      }
      final back = cams.firstWhere(
        (c) => c.lensDirection == CameraLensDirection.back,
        orElse: () => cams.first,
      );
      final c = CameraController(back, ResolutionPreset.high, enableAudio: false);
      await c.initialize();
      if (!mounted) return;
      setState(() => _controller = c);
    } catch (e) {
      if (mounted) setState(() => _error = 'Could not start the camera.');
    }
  }

  Future<void> _capture() async {
    final c = _controller;
    if (c == null || !c.value.isInitialized || _busy) return;
    setState(() => _busy = true);
    try {
      final shot = await c.takePicture();
      final scanned = await IdScanner.instance.scanFile(shot.path);
      if (!mounted) return;
      if (scanned.isEmpty) {
        setState(() {
          _busy = false;
          _error = 'Couldn’t read the ID. Hold the document flat, fill the frame, then try again — or enter details by hand.';
        });
        return;
      }
      Navigator.of(context).pop(scanned);
    } catch (e) {
      if (mounted) setState(() { _busy = false; _error = 'Capture failed. Try again.'; });
    }
  }

  @override
  void dispose() {
    _controller?.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: Colors.black,
      appBar: AppBar(
        backgroundColor: Colors.black,
        foregroundColor: Colors.white,
        title: const Text('Scan ID / passport'),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(ScannedId()),
            child: const Text('Enter by hand', style: TextStyle(color: Colors.white)),
          ),
        ],
      ),
      body: FutureBuilder(
        future: _initFuture,
        builder: (context, snap) {
          final c = _controller;
          if (_error != null && c == null) return _errorView();
          if (c == null || !c.value.isInitialized) {
            return const Center(child: CircularProgressIndicator(color: Colors.white));
          }
          return Stack(
            fit: StackFit.expand,
            children: [
              CameraPreview(c),
              _frameOverlay(),
              if (_error != null) _errorBanner(),
              Positioned(
                left: 0, right: 0, bottom: 28,
                child: Column(children: [
                  const Text('Line up the photo page / MRZ inside the frame',
                      style: TextStyle(color: Colors.white70, fontSize: 13)),
                  const SizedBox(height: 14),
                  GestureDetector(
                    onTap: _busy ? null : _capture,
                    child: Container(
                      width: 72, height: 72,
                      decoration: BoxDecoration(
                        shape: BoxShape.circle,
                        color: Colors.white,
                        border: Border.all(color: GsColors.brand, width: 4),
                      ),
                      child: _busy
                          ? const Padding(padding: EdgeInsets.all(20), child: CircularProgressIndicator(strokeWidth: 3))
                          : const Icon(Icons.camera_alt, color: GsColors.brand, size: 30),
                    ),
                  ),
                ]),
              ),
            ],
          );
        },
      ),
    );
  }

  Widget _frameOverlay() => Center(
        child: Container(
          margin: const EdgeInsets.symmetric(horizontal: 24),
          height: 210,
          decoration: BoxDecoration(
            border: Border.all(color: Colors.white.withValues(alpha: 0.85), width: 2),
            borderRadius: BorderRadius.circular(14),
          ),
        ),
      );

  Widget _errorBanner() => Positioned(
        left: 16, right: 16, top: 16,
        child: Container(
          padding: const EdgeInsets.all(12),
          decoration: BoxDecoration(color: Colors.black.withValues(alpha: 0.75), borderRadius: BorderRadius.circular(10)),
          child: Text(_error!, style: const TextStyle(color: Colors.white, fontSize: 13)),
        ),
      );

  Widget _errorView() => Center(
        child: Padding(
          padding: const EdgeInsets.all(30),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            const Icon(Icons.no_photography_outlined, color: Colors.white54, size: 48),
            const SizedBox(height: 14),
            Text(_error!, textAlign: TextAlign.center, style: const TextStyle(color: Colors.white70, fontSize: 14)),
            const SizedBox(height: 18),
            FilledButton(
              onPressed: () => Navigator.of(context).pop(ScannedId()),
              child: const Text('Enter details by hand'),
            ),
          ]),
        ),
      );
}
