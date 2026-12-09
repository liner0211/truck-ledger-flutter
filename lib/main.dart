import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:provider/provider.dart';

import 'app_nav.dart';
import 'services/api_http_client.dart';
import 'services/local_push_service.dart';
import 'state/auth_controller.dart';
import 'state/ledger_controller.dart';
import 'state/theme_controller.dart';
import 'ui/auth_gate.dart';
import 'ui/permission_bootstrap_gate.dart';
import 'utils/system_ui.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  enableEdgeToEdgeUi();
  initApiHttpClient();
  try {
    await LocalPushService.instance.init().timeout(const Duration(seconds: 5));
  } catch (_) {}
  final theme = ThemeController();
  await theme.load();
  runApp(
    MultiProvider(
      providers: [
        ChangeNotifierProvider.value(value: theme),
        ChangeNotifierProvider(create: (_) => AuthController()..load()),
        ChangeNotifierProxyProvider<AuthController, LedgerController>(
          create: (_) => LedgerController(),
          update: (_, auth, ledger) {
            final c = ledger ?? LedgerController();
            c.attachAuth(auth);
            if (!c.isLoaded) {
              c.load();
            }
            return c;
          },
        ),
      ],
      child: const TruckLedgerApp(),
    ),
  );
}

class TruckLedgerApp extends StatelessWidget {
  const TruckLedgerApp({super.key});

  @override
  Widget build(BuildContext context) {
    final theme = context.watch<ThemeController>();
    final brightness = theme.mode == ThemeMode.light
        ? Brightness.dark
        : theme.mode == ThemeMode.dark
            ? Brightness.light
            : null;
    // 跟随系统时在 builder 里再按实际亮度刷新一次
    if (brightness != null) {
      applySystemUiOverlay(statusBarIconBrightness: brightness);
    }
    return MaterialApp(
      title: '卡车记账',
      navigatorKey: AppNav.navigatorKey,
      locale: const Locale('zh', 'CN'),
      supportedLocales: const [
        Locale('zh', 'CN'),
        Locale('en', 'US'),
      ],
      localizationsDelegates: const [
        GlobalMaterialLocalizations.delegate,
        GlobalWidgetsLocalizations.delegate,
        GlobalCupertinoLocalizations.delegate,
      ],
      theme: ThemeController.lightTheme(),
      darkTheme: ThemeController.darkTheme(),
      themeMode: theme.mode,
      builder: (context, child) {
        final bright = Theme.of(context).brightness;
        applySystemUiOverlay(
          statusBarIconBrightness:
              bright == Brightness.dark ? Brightness.light : Brightness.dark,
        );
        return child ?? const SizedBox.shrink();
      },
      home: const PermissionBootstrapGate(child: AuthGate()),
    );
  }
}
