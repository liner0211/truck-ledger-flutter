import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../admin_session.dart';
import '../ui/admin_widgets.dart';
import '../user_ledger_page.dart';

/// 已交账、尚未标记已对账的待办。
class PendingAuditsPage extends StatefulWidget {
  const PendingAuditsPage({super.key});

  @override
  State<PendingAuditsPage> createState() => _PendingAuditsPageState();
}

class _PendingAuditsPageState extends State<PendingAuditsPage> {
  List<Map<String, dynamic>> _items = [];
  String? _err;
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _err = null;
    });
    try {
      final r = await context.read<AdminSession>().api.pendingAudits();
      if (!mounted) return;
      setState(() {
        _items = r.items;
        _loading = false;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _err = '$e';
        _loading = false;
      });
    }
  }

  Future<void> _openUser(Map<String, dynamic> item) async {
    final user = {
      'id': item['user_id'],
      'username': item['username'],
      'license_plate': item['license_plate'],
    };
    await Navigator.push<void>(
      context,
      MaterialPageRoute<void>(builder: (_) => UserLedgerPage(user: user)),
    );
    if (mounted) await _load();
  }

  @override
  Widget build(BuildContext context) {
    if (_loading && _items.isEmpty) {
      return const Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            SizedBox(width: 200, child: LinearProgressIndicator()),
            SizedBox(height: 12),
            Text('加载待对账…'),
          ],
        ),
      );
    }
    if (_err != null && _items.isEmpty) {
      return ErrorBanner(message: _err!, onRetry: _load);
    }

    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(
        padding: const EdgeInsets.fromLTRB(20, 16, 20, 32),
        children: [
          PageHeader(
            title: '待对账',
            subtitle: '司机已打开交账、尚未标记已对账的圈次',
            trailing: IconButton(
              tooltip: '刷新',
              onPressed: _load,
              icon: const Icon(Icons.refresh),
            ),
          ),
          if (_items.isEmpty)
            const Padding(
              padding: EdgeInsets.only(top: 48),
              child: Center(child: Text('暂无待对账账单')),
            )
          else
            ..._items.map((item) {
              final title = '${item['trip_title'] ?? ''}'.trim().isEmpty
                  ? '未命名圈次'
                  : '${item['trip_title']}';
              final user = '${item['username'] ?? ''}';
              final plate = '${item['license_plate'] ?? ''}'.trim();
              final who = plate.isEmpty ? user : '$user · $plate';
              return Card(
                margin: const EdgeInsets.only(bottom: 10),
                child: ListTile(
                  title: Text(title),
                  subtitle: Text(
                    '$who\n更新 ${item['ledger_updated_at'] ?? '—'} · rev ${item['revision'] ?? '—'}',
                  ),
                  isThreeLine: true,
                  trailing: const Icon(Icons.chevron_right),
                  onTap: () => _openUser(item),
                ),
              );
            }),
        ],
      ),
    );
  }
}
