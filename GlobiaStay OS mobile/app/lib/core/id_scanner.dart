import 'package:flutter/foundation.dart';
import 'package:google_mlkit_text_recognition/google_mlkit_text_recognition.dart';
import 'package:mrz_parser/mrz_parser.dart';
import '../data/models.dart';

/// On-device ID / passport reader.
///
/// Runs ML Kit text recognition on a captured still, isolates the Machine
/// Readable Zone (the 2–3 monospaced `<`-filled lines at the foot of a passport
/// or ID card), and parses it with `mrz_parser`. Everything happens on the
/// device — the ID image never leaves the handset, which is the privacy-correct
/// default for guest documents.
///
/// Non-MRZ IDs (many national cards, driver's licences) have no standard MRZ;
/// for those the desk falls back to typing, or — once the booking draft exists —
/// to the server passport-AI OCR. That server path is out of scope for the
/// walk-in check-in here (it requires a booking hash).
class IdScanner {
  IdScanner._();
  static final IdScanner instance = IdScanner._();

  final TextRecognizer _recognizer = TextRecognizer(script: TextRecognitionScript.latin);

  /// Recognise + parse the MRZ from an image file. Returns an empty [ScannedId]
  /// when no valid MRZ is found (so the caller can fall back to manual entry).
  Future<ScannedId> scanFile(String imagePath) async {
    try {
      final input = InputImage.fromFilePath(imagePath);
      final recognised = await _recognizer.processImage(input);
      final mrz = _extractMrzLines(recognised.text);
      if (mrz == null) return ScannedId();

      final result = MRZParser.tryParse(mrz);
      if (result == null) return ScannedId();

      return ScannedId(
        firstName: _titleCase(result.givenNames),
        lastName: _titleCase(result.surnames),
        documentNumber: result.documentNumber,
        nationality: result.nationalityCountryCode,
        dateOfBirth: _fmt(result.birthDate),
        expiry: _fmt(result.expiryDate),
        sex: result.sex == Sex.male
            ? 'M'
            : result.sex == Sex.female
                ? 'F'
                : '',
      );
    } catch (e) {
      debugPrint('IdScanner.scanFile: $e');
      return ScannedId();
    }
  }

  /// Pull the candidate MRZ lines out of the raw OCR text. The MRZ is the set of
  /// trailing lines made of A–Z, 0–9 and `<`, all the same length (TD3 = two
  /// 44-char lines, TD1 = three 30-char lines). OCR noise is tolerated by
  /// normalising spaces and keeping only MRZ-shaped lines.
  List<String>? _extractMrzLines(String raw) {
    final lines = raw
        .split('\n')
        .map((l) => l.replaceAll(' ', '').toUpperCase())
        .where((l) => l.length >= 28 && RegExp(r'^[A-Z0-9<]+$').hasMatch(l))
        .toList();
    if (lines.length < 2) return null;

    // Prefer the trailing run of equal-length lines (the real MRZ sits last).
    final tail = lines.sublist(lines.length >= 3 ? lines.length - 3 : lines.length - 2);
    // TD3 passports: 2 lines of 44. TD1 IDs: 3 lines of 30. Accept the common
    // lengths; mrz_parser does the authoritative check-digit validation.
    if (tail.length >= 2 && tail.last.length >= 30) {
      return tail;
    }
    return lines.length >= 2 ? [lines[lines.length - 2], lines.last] : null;
  }

  String _fmt(DateTime d) =>
      '${d.year.toString().padLeft(4, '0')}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';

  String _titleCase(String s) => s
      .split(RegExp(r'\s+'))
      .where((w) => w.isNotEmpty)
      .map((w) => w[0].toUpperCase() + (w.length > 1 ? w.substring(1).toLowerCase() : ''))
      .join(' ');

  void dispose() => _recognizer.close();
}
