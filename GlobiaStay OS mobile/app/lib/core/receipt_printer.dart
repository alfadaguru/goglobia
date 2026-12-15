import 'dart:io' show Platform;
import 'package:flutter/foundation.dart';
import 'package:sunmi_printer_plus/sunmi_printer_plus.dart';
import '../data/models.dart';
import '../screens/widgets.dart' show fmtMoney, fmtDate;

/// Prints 58mm guest receipts on the Sunmi V2 built-in printer.
///
/// Sunmi's SDK is **Android-only** and talks to the on-device InnerPrinter. On
/// iOS, the emulator, or a non-Sunmi Android handset the binding is absent, so
/// every method here degrades to a graceful no-op (returning `false`) instead
/// of throwing — the front desk still works, it just can't print.
class ReceiptPrinter {
  ReceiptPrinter._();
  static final ReceiptPrinter instance = ReceiptPrinter._();

  bool get _canPrint {
    if (kIsWeb) return false;
    try {
      return Platform.isAndroid;
    } catch (_) {
      return false;
    }
  }

  /// Whether a receipt can be printed right now (Android + Sunmi printer present).
  Future<bool> available() async {
    if (!_canPrint) return false;
    try {
      // On a non-Sunmi device the method-channel call throws
      // (MissingPlugin/PlatformException) → not available. On a Sunmi handheld it
      // returns a status string ('ready', etc.); any non-null value means the
      // InnerPrinter responded.
      final status = await SunmiConfig.getStatus();
      return status != null;
    } catch (_) {
      return false;
    }
  }

  /// Print a payment receipt. Returns true if it reached the printer.
  Future<bool> printPaymentReceipt({
    required String hotelName,
    required String invoiceId,
    required String guestName,
    required double amountPaid,
    required String tender,
    required String currency,
    double? balance,
    String? roomNumber,
  }) async {
    if (!await available()) return false;
    try {
      await _header(hotelName);
      await _line('PAYMENT RECEIPT', bold: true, align: SunmiPrintAlign.CENTER);
      await SunmiPrinter.lineWrap(1);

      await _kv('Booking', '#$invoiceId');
      await _kv('Guest', guestName);
      if (roomNumber != null && roomNumber.isNotEmpty) await _kv('Room', roomNumber);
      await _divider();
      await _kv('Paid', fmtMoney(amountPaid, currency), bold: true);
      await _kv('Tender', tender);
      if (balance != null) {
        await _kv('Balance', fmtMoney(balance, currency));
      }
      await _divider();
      await _line(balance != null && balance <= 0 ? 'PAID IN FULL — thank you!' : 'Payment received',
          align: SunmiPrintAlign.CENTER);
      await _footer(invoiceId);
      return true;
    } catch (e) {
      debugPrint('ReceiptPrinter.printPaymentReceipt: $e');
      return false;
    }
  }

  /// Print a check-in slip (room + stay dates).
  Future<bool> printCheckInSlip({
    required String hotelName,
    required String invoiceId,
    required String guestName,
    required String checkin,
    required String checkout,
    String? roomNumber,
  }) async {
    if (!await available()) return false;
    try {
      await _header(hotelName);
      await _line('CHECK-IN', bold: true, align: SunmiPrintAlign.CENTER);
      await SunmiPrinter.lineWrap(1);
      await _kv('Booking', '#$invoiceId');
      await _kv('Guest', guestName);
      if (roomNumber != null && roomNumber.isNotEmpty) await _kv('Room', roomNumber);
      await _kv('Arrive', fmtDate(checkin));
      await _kv('Depart', fmtDate(checkout));
      await _footer(invoiceId);
      return true;
    } catch (e) {
      debugPrint('ReceiptPrinter.printCheckInSlip: $e');
      return false;
    }
  }

  /// Print a check-out folio summary.
  Future<bool> printCheckOutSlip({
    required String hotelName,
    required String invoiceId,
    required String guestName,
    required ResvDetail detail,
  }) async {
    if (!await available()) return false;
    try {
      await _header(hotelName);
      await _line('CHECK-OUT', bold: true, align: SunmiPrintAlign.CENTER);
      await SunmiPrinter.lineWrap(1);
      await _kv('Booking', '#$invoiceId');
      await _kv('Guest', guestName);
      await _divider();
      await _kv('Charges', fmtMoney(detail.folioCharges, detail.currency));
      await _kv('Payments', fmtMoney(detail.folioPayments, detail.currency));
      await _kv('Balance', fmtMoney(detail.folioBalance, detail.currency), bold: true);
      await _divider();
      await _line(detail.folioBalance <= 0 ? 'Thank you for your stay!' : 'Balance outstanding',
          align: SunmiPrintAlign.CENTER);
      await _footer(invoiceId);
      return true;
    } catch (e) {
      debugPrint('ReceiptPrinter.printCheckOutSlip: $e');
      return false;
    }
  }

  // ---- low-level helpers ----

  Future<void> _header(String hotelName) async {
    await _line(hotelName.isEmpty ? 'GlobiaStay OS' : hotelName,
        bold: true, align: SunmiPrintAlign.CENTER, fontSize: 28);
    await _line('GlobiaStay OS', align: SunmiPrintAlign.CENTER);
    await _divider();
  }

  Future<void> _footer(String invoiceId) async {
    await _divider();
    await SunmiPrinter.printQRCode(invoiceId,
        style: SunmiQrcodeStyle(qrcodeSize: 4, errorLevel: SunmiQrcodeLevel.LEVEL_M));
    await _line('Scan to view booking', align: SunmiPrintAlign.CENTER);
    await SunmiPrinter.lineWrap(3);
    await SunmiPrinter.cutPaper();
  }

  Future<void> _line(String text, {bool bold = false, SunmiPrintAlign align = SunmiPrintAlign.LEFT, int fontSize = 24}) async {
    await SunmiPrinter.printText(text,
        style: SunmiTextStyle(bold: bold, align: align, fontSize: fontSize));
  }

  /// A "Label        value" row. 32 chars fit on 58mm at the default font.
  Future<void> _kv(String label, String value, {bool bold = false, bool skip = false}) async {
    if (skip) return;
    const width = 32;
    final left = label;
    final right = value;
    final pad = width - left.length - right.length;
    final line = pad > 0 ? '$left${' ' * pad}$right' : '$left $right';
    await SunmiPrinter.printText(line, style: SunmiTextStyle(bold: bold));
  }

  Future<void> _divider() async {
    await SunmiPrinter.printText('-' * 32);
  }
}
