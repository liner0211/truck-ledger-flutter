import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../admin_session.dart';
import '../ui/admin_widgets.dart';
import '../user_ledger_page.dart';

/// 待对账 + 司机修改申请。
class PendingAuditsPage extends StatefulWidget {
  const PendingAuditsPage({super.key});

  @override
  State<PendingAuditsPage> createState() => _PendingAuditsPageState();
}

class _PendingAuditsPageState extends State<PendingAuditsPage> {
  List<Map<String, dynamic>> _audits = [];
  List<Map<String, dynamic>> _editRequests = [];
  String? _err;
  bool _loading = true;
  bool _acting = false;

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
      final api = context.read<AdminSession>().api;
      final audits = await api.pendingAudits();
      final edits = await api.editRequests();
      if (!mounted) return;
      setState(() {
        _audits = audits.items;
        _editRequests = edits.items;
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

  Future<void> _openTrip(Map<String, dynamic> item) async {
    final user = {
      'id': item['user_id'],
      'username': item['username'],
      'license_plate': item['license_plate'],
    };
    final tripId = '${item['trip_id'] ?? ''}'.trim();
    await Navigator.push<void>(
      context,
      MaterialPageRoute<void>(
        builder: (_) => UserLedgerPage(
          user: user,
          focusTripId: tripId.isEmpty ? null : tripId,
        ),
      ),
    );
    if (mounted) await _load();
  }

  Future<void> _decide(Map<String, dynamic> item, bool approve) async {
    if (_acting) return;
    final userId = (item['user_id'] as num?)?.toInt();
    final tripId = '${item['trip_id'] ?? ''}'.trim();
    if (userId == null || tripId.isEmpty) return;
    setState(() => _acting = true);
    try {
      await context.read<AdminSession>().api.decideEditRequest(
            userId: userId,
            tripId: tripId,
            approve: approve,
          );
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(approve ? '已同意修改申请' : '已拒绝修改申请')),
      );
      await _load();
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('$e')));
    } finally {
      if (mounted) setState(() => _acting = false);
    }
  }

  String _who(Map<String, dynamic> item) {
    final user = '${item['username'] ?? ''}';
    final plate = '${item['license_plate'] ?? ''}'.trim();
    return plate.isEmpty ? user : '$user · $plate';
  }

  String _title(Map<String, dynamic> item) {
    final t = '${item['trip_title'] ?? ''}'.trim();
    return t.isEmpty ? '未命名圈次' : t;
  }

  @override
  Widget build(BuildContext context) {
    if (_loading && _audits.isEmpty && _editRequests.isEmpty) {
      return const Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            SizedBox(width: 200, child: LinearProgressIndicator()),
            SizedBox(height: 12),
            Text('加载待办…'),
          ],
        ),
      );
    }
    if (_err != null && _audits.isEmpty && _editRequests.isEmpty) {
      return ErrorBanner(message: _err!, onRetry: _load);
    }

    final canWrite =
        context.watch<AdminSession>().admin?.can('ledger.write') == true;

    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(
        padding: const EdgeInsets.fromLTRB(20, 16, 20, 32),
        children: [
          PageHeader(
            title: '待对账',
            subtitle: '交账待审 · 修改申请 · 点击工单直达对应圈次',
            trailing: IconButton(
              tooltip: '刷新',
              onPressed: _load,
              icon: const Icon(Icons.refresh),
            ),
          ),
          if (_editRequests.isNotEmpty) ...[
            Padding(
              padding: const EdgeInsets.only(bottom: 8, top: 4),
              child: Text(
                '修改申请（${_editRequests.length}）',
                style: Theme.of(context).textTheme.titleMedium?.copyWith(
                      fontWeight: FontWeight.w700,
                    ),
              ),
            ),
            ..._editRequests.map((item) {
              final reason = '${item['reason'] ?? ''}'.trim();
              return Card(
                margin: const EdgeInsets.only(bottom: 10),
                child: Padding(
                  padding: const EdgeInsets.fromLTRB(4, 4, 8, 8),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      ListTile(
                        title: Text(_title(item)),
                        subtitle: Text(
                          '${_who(item)}\n'
                          '${reason.isEmpty ? '未填写原因' : '原因：$reason'}\n'
                          '申请 ${item['requested_at'] ?? '—'}',
                        ),
                        isThreeLine: true,
                        trailing: const Icon(Icons.chevron_right),
                        onTap: () => _openTrip(item),
                      ),
                      if (canWrite)
                        Padding(
                          padding: const EdgeInsets.fromLTRB(12, 0, 12, 4),
                          child: Wrap(
                            spacing: 8,
                            children: [
                              FilledButton(
                                onPressed: _acting ? null : () => _decide(item, true),
                                child: const Text('同意修改'),
                              ),
                              OutlinedButton(
                                onPressed: _acting ? null : () => _decide(item, false),
                                child: const Text('拒绝'),
                              ),
                            ],
                          ),
                        ),
                    ],
                  ),
                ),
              );
            }),
            const SizedBox(height: 8),
          ],
          Padding(
            padding: const EdgeInsets.only(bottom: 8, top: 4),
            child: Text(
              '待对账（${_audits.length}）',
              style: Theme.of(context).textTheme.titleMedium?.copyWith(
                    fontWeight: FontWeight.w700,
                  ),
            ),
          ),
          if (_audits.isEmpty)
            const Padding(
              padding: EdgeInsets.only(top: 24),
              child: Center(child: Text('暂无待对账账单')),
            )
          else
            ..._audits.map((item) {
              return Card(
                margin: const EdgeInsets.only(bottom: 10),
                child: ListTile(
                  title: Text(_title(item)),
                  subtitle: Text(
                    '${_who(item)}\n更新 ${item['ledger_updated_at'] ?? '—'} · rev ${item['revision'] ?? '—'}',
                  ),
                  isThreeLine: true,
                  trailing: const Icon(Icons.chevron_right),
                  onTap: () => _openTrip(item),
                ),
              );
            }),
        ],
      ),
    );
  }
}
