import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'core/theme.dart';
import 'core/config.dart';
import 'state/providers.dart';
import 'screens/login_screen.dart';
import 'screens/properties_screen.dart';

void main() {
  runApp(const ProviderScope(child: GlobiaStayApp()));
}

class GlobiaStayApp extends StatelessWidget {
  const GlobiaStayApp({super.key});
  @override
  Widget build(BuildContext context) {
    return MaterialApp(
      title: AppConfig.appName,
      debugShowCheckedModeBanner: false,
      theme: globiaStayTheme(),
      home: const _Boot(),
    );
  }
}

/// Decide the first screen: if a refresh-token session exists, go to the hotels
/// list (the API client will silently refresh an expired access token);
/// otherwise show login.
class _Boot extends ConsumerWidget {
  const _Boot();
  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final session = ref.watch(sessionProvider);
    return session.when(
      loading: () => const _Splash(),
      error: (err, stack) => const LoginScreen(),
      data: (hasSession) => hasSession ? const PropertiesScreen() : const LoginScreen(),
    );
  }
}

class _Splash extends StatelessWidget {
  const _Splash();
  @override
  Widget build(BuildContext context) {
    return const Scaffold(
      body: Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text('GlobiaStay OS',
                style: TextStyle(
                    fontSize: 24, fontWeight: FontWeight.w800, color: GsColors.ink, letterSpacing: -0.5)),
            SizedBox(height: 16),
            CircularProgressIndicator(strokeWidth: 2.4),
          ],
        ),
      ),
    );
  }
}
