import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:globiastay_os/main.dart';

void main() {
  testWidgets('App boots to a MaterialApp', (tester) async {
    await tester.pumpWidget(const ProviderScope(child: GlobiaStayApp()));
    expect(find.byType(MaterialApp), findsOneWidget);
  });
}
