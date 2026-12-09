import 'dart:io' show Platform;

import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:package_info_plus/package_info_plus.dart';
import 'package:provider/provider.dart';

import '../admin_session.dart';
import '../realtime_socket.dart';
import '../ui/admin_widgets.dart';
import '../utils/system_nav_inset.dart';
import '../widgets/update_progress_dialog.dart';
import 'control_page.dart';
import 'dashboard_page.dart';
import 'messages_page.dart';
import 'operators_page.dart';
import 'pending_audits_page.dart';
import 'users_page.dart';

class HomeShell extends StatefulWidget {
  const HomeShell({super.key});

  @override
  State<HomeShell> createState() => _HomeShellState();
}

class _HomeShellState extends State<HomeShell> with WidgetsBindingObserver {
  int _index = 0;
  String? _updateBanner;
  String? _updateUrl;
  String? _updateNotes;
  bool _forceUpdate = false;
  bool _checkingUpdate = false;

  static const _wideBreakpoint = 700.0;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    WidgetsBinding.instance.addPostFrameCallback((_) {
      _checkUpdate();
      context.read<AdminSession>().pollOnForeground(notifyMissed: false);
    });
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      context.read<AdminSession>().pollOnForeground(notifyMissed: true);
      _checkUpdate();
    } else if (state == AppLifecycleState.paused ||
        state == AppLifecycleState.inactive ||
        state == AppLifecycleState.hidden) {
      context.read<AdminSession>().pollOnForeground(notifyMissed: false);
    }
  }

  Future<void> _checkUpdate() async {
    if (_checkingUpdate) return;
    final api = context.read<AdminSession>().api;
    setState(() => _checkingUpdate = true);
    try {
      final info = await PackageInfo.fromPlatform();
      final ver = '${info.version}+${info.buildNumber}';
      final platform = kIsWeb
          ? 'web'
          : (Platform.isAndroid
              ? 'android'
              : Platform.isIOS
                  ? 'ios'
                  : Platform.isLinux
                      ? 'linux'
                      : Platform.isWindows
                          ? 'windows'
                          : 'unknown');
      final raw = await api.checkAdminAppUpdate(ver);
      final update = (raw['update'] as Map?)?.cast<String, dynamic>();
      if (update == null) {
        if (mounted) {
          setState(() {
            _updateBanner = null;
            _updateUrl = null;
            _forceUpdate = false;
          });
        }
        return;
      }
      final available = update['available'] == true;
      final force = update['force'] == true;
      var url = '${update['download_url'] ?? ''}';
      final latest = '${update['latest_version'] ?? ''}';
      final notes = '${update['release_notes'] ?? update['notes'] ?? ''}';

      if (available && (platform == 'linux' || platform == 'windows')) {
        try {
          final d = await api.dashboard();
          final s = (d['settings'] as Map?)?.cast<String, dynamic>() ?? {};
          final prefer = platform == 'linux'
              ? '${s['admin_linux_download_url'] ?? ''}'
              : '${s['admin_windows_download_url'] ?? ''}';
          if (prefer.isNotEmpty) url = prefer;
        } catch (_) {}
      }

      if (!mounted) return;
      if (available && url.isNotEmpty) {
        setState(() {
          _updateBanner = force
              ? '必须更新到 $latest 才能继续使用（当前 $ver）'
              : '管理端有新版本 $latest（当前 $ver）';
          _updateUrl = url;
          _updateNotes = notes.trim().isEmpty ? null : notes.trim();
          _forceUpdate = force;
        });
      } else {
        setState(() {
          _updateBanner = null;
          _updateUrl = null;
          _updateNotes = null;
          _forceUpdate = false;
        });
      }
    } catch (_) {
    } finally {
      if (mounted) setState(() => _checkingUpdate = false);
    }
  }

  Future<void> _installUpdate() async {
    final url = _updateUrl;
    if (url == null || url.isEmpty) return;
    try {
      await runAdminUpdateWithProgress(context, url);
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('$e')));
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = context.watch<AdminSession>();
    final admin = s.admin!;
    final wide = MediaQuery.sizeOf(context).width >= _wideBreakpoint;
    final cs = Theme.of(context).colorScheme;

    if (_forceUpdate && _updateUrl != null && _updateUrl!.isNotEmpty) {
      return Scaffold(
        body: SafeArea(
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const Spacer(),
                Icon(Icons.system_update_alt, size: 64, color: cs.primary),
                const SizedBox(height: 16),
                Text(
                  '需要更新管理端',
                  textAlign: TextAlign.center,
                  style: Theme.of(context).textTheme.headlineSmall?.copyWith(
                        fontWeight: FontWeight.w700,
                      ),
                ),
                const SizedBox(height: 12),
                Text(
                  _updateBanner ?? '请更新到最新版本后继续',
                  textAlign: TextAlign.center,
                ),
                if (_updateNotes != null) ...[
                  const SizedBox(height: 12),
                  Text(
                    _updateNotes!,
                    textAlign: TextAlign.center,
                    style: TextStyle(color: cs.onSurfaceVariant),
                  ),
                ],
                const Spacer(),
                FilledButton.icon(
                  onPressed: _installUpdate,
                  icon: const Icon(Icons.download),
                  label: const Text('立即更新'),
                ),
                const SizedBox(height: 8),
                Text(
                  '将在应用内下载并打开安装包，不会跳转浏览器',
                  textAlign: TextAlign.center,
                  style: Theme.of(context).textTheme.bodySmall?.copyWith(
                        color: cs.onSurfaceVariant,
                      ),
                ),
              ],
            ),
          ),
        ),
      );
    }

    final session = context.watch<AdminSession>();
    final showDash = admin.can('dashboard.read');
    final showPending = admin.can('ledger.read');
    final showOps = admin.can('admins.manage') || admin.can('operators.manage');
    final pages = <Widget>[
      if (showDash) const DashboardPage(),
      if (showPending) const PendingAuditsPage(),
      const UsersPage(),
      MessagesPage(
        key: ValueKey(
          'messages-${session.pendingMessagesTab}-${session.pendingMessageId}-${session.pendingThreadId}',
        ),
        initialTab: session.pendingMessagesTab,
        openMessageId: session.pendingMessageId,
        openThreadId: session.pendingThreadId,
      ),
      if (admin.can('control.write')) const ControlPage(),
      if (showOps) const OperatorsPage(),
    ];
    final messagesIndex = pages.indexWhere((w) => w is MessagesPage);
    if (session.pendingMessagesTab != null &&
        messagesIndex >= 0 &&
        _index != messagesIndex) {
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (!mounted) return;
        setState(() => _index = messagesIndex);
      });
    }

    final navDestinations = <NavigationDestination>[
      if (showDash)
        const NavigationDestination(icon: Icon(Icons.dashboard_outlined), selectedIcon: Icon(Icons.dashboard), label: '总览'),
      if (showPending)
        const NavigationDestination(
          icon: Icon(Icons.fact_check_outlined),
          selectedIcon: Icon(Icons.fact_check),
          label: '待对账',
        ),
      const NavigationDestination(icon: Icon(Icons.people_outline), selectedIcon: Icon(Icons.people), label: '用户'),
      NavigationDestination(
        icon: session.unreadBadge > 0
            ? Badge(
                label: Text(session.unreadBadge > 99 ? '99+' : '${session.unreadBadge}'),
                child: const Icon(Icons.mail_outline),
              )
            : const Icon(Icons.mail_outline),
        selectedIcon: session.unreadBadge > 0
            ? Badge(
                label: Text(session.unreadBadge > 99 ? '99+' : '${session.unreadBadge}'),
                child: const Icon(Icons.mail),
              )
            : const Icon(Icons.mail),
        label: session.unreadBadge > 0 ? '消息(${session.unreadBadge})' : '消息',
      ),
      if (admin.can('control.write'))
        const NavigationDestination(icon: Icon(Icons.tune_outlined), selectedIcon: Icon(Icons.tune), label: '控制面'),
      if (showOps)
        NavigationDestination(
          icon: const Icon(Icons.admin_panel_settings_outlined),
          selectedIcon: const Icon(Icons.admin_panel_settings),
          label: admin.isSuper ? '运营账号' : '会计账号',
        ),
    ];

    final railDestinations = <NavigationRailDestination>[
      if (showDash)
        const NavigationRailDestination(
          icon: Icon(Icons.dashboard_outlined),
          selectedIcon: Icon(Icons.dashboard),
          label: Text('总览'),
        ),
      if (showPending)
        const NavigationRailDestination(
          icon: Icon(Icons.fact_check_outlined),
          selectedIcon: Icon(Icons.fact_check),
          label: Text('待对账'),
        ),
      const NavigationRailDestination(
        icon: Icon(Icons.people_outline),
        selectedIcon: Icon(Icons.people),
        label: Text('用户'),
      ),
      NavigationRailDestination(
        icon: session.unreadBadge > 0
            ? Badge(
                label: Text(session.unreadBadge > 99 ? '99+' : '${session.unreadBadge}'),
                child: const Icon(Icons.mail_outline),
              )
            : const Icon(Icons.mail_outline),
        selectedIcon: session.unreadBadge > 0
            ? Badge(
                label: Text(session.unreadBadge > 99 ? '99+' : '${session.unreadBadge}'),
                child: const Icon(Icons.mail),
              )
            : const Icon(Icons.mail),
        label: Text(session.unreadBadge > 0 ? '消息(${session.unreadBadge})' : '消息'),
      ),
      if (admin.can('control.write'))
        const NavigationRailDestination(
          icon: Icon(Icons.tune_outlined),
          selectedIcon: Icon(Icons.tune),
          label: Text('控制面'),
        ),
      if (showOps)
        NavigationRailDestination(
          icon: const Icon(Icons.admin_panel_settings_outlined),
          selectedIcon: const Icon(Icons.admin_panel_settings),
          label: Text(admin.isSuper ? '运营账号' : '会计账号'),
        ),
    ];

    if (_index >= pages.length) _index = 0;

    return Scaffold(
      appBar: AppBar(
        title: Row(
          children: [
            const Text('管理端'),
            const SizedBox(width: 8),
            Flexible(
              child: Text(
                '${admin.username} · ${admin.roleLabel}',
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: Theme.of(context).textTheme.titleSmall,
              ),
            ),
          ],
        ),
        actions: [
          ValueListenableBuilder(
            valueListenable: context.watch<AdminSession>().realtime.connectionState,
            builder: (_, state, __) {
              final online = state == RealtimeConnState.online;
              final mid = state == RealtimeConnState.connecting;
              final color = online
                  ? Colors.green
                  : (mid ? Colors.orange : Colors.redAccent);
              final tip = online ? '实时已连接' : (mid ? '连接中' : '实时离线');
              return IconButton(
                tooltip: tip,
                onPressed: null,
                icon: Icon(Icons.circle, size: 12, color: color),
              );
            },
          ),
          const ThemeModeMenuButton(),
          IconButton(
            tooltip: '检查更新',
            onPressed: _checkingUpdate ? null : _checkUpdate,
            icon: _checkingUpdate
                ? const SizedBox(
                    width: 18,
                    height: 18,
                    child: CircularProgressIndicator(strokeWidth: 2),
                  )
                : const Icon(Icons.system_update_alt),
          ),
          IconButton(
            tooltip: '退出',
            onPressed: () => s.logout(),
            icon: const Icon(Icons.logout),
          ),
        ],
      ),
      body: Column(
        children: [
          if (_updateBanner != null)
            Material(
              color: cs.primaryContainer,
              child: Padding(
                padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 10),
                child: Row(
                  children: [
                    Icon(Icons.system_update, color: cs.onPrimaryContainer),
                    const SizedBox(width: 10),
                    Expanded(
                      child: Text(
                        _updateBanner!,
                        style: TextStyle(color: cs.onPrimaryContainer),
                      ),
                    ),
                    FilledButton(
                      onPressed: _installUpdate,
                      child: const Text('立即更新'),
                    ),
                  ],
                ),
              ),
            ),
          Expanded(
            child: wide
                ? Row(
                    children: [
                      NavigationRail(
                        selectedIndex: _index,
                        onDestinationSelected: (i) => setState(() => _index = i),
                        labelType: NavigationRailLabelType.all,
                        destinations: railDestinations,
                      ),
                      VerticalDivider(width: 1, color: cs.outlineVariant),
                      Expanded(child: pages[_index]),
                    ],
                  )
                : pages[_index],
          ),
        ],
      ),
      bottomNavigationBar: wide
          ? null
          : NavigationBar(
              height: SystemNavInset.contentHeight,
              selectedIndex: _index,
              onDestinationSelected: (i) => setState(() => _index = i),
              destinations: navDestinations,
            ),
    );
  }
}
