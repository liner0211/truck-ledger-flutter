import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../admin_session.dart';
import '../ui/admin_widgets.dart';

class OperatorsPage extends StatefulWidget {
  const OperatorsPage({super.key});

  @override
  State<OperatorsPage> createState() => _OperatorsPageState();
}

class _OperatorsPageState extends State<OperatorsPage> {
  List<Map<String, dynamic>> _list = [];
  List<Map<String, dynamic>> _pending = [];
  final _user = TextEditingController();
  final _pass = TextEditingController();
  String _createRole = 'operator';
  bool _loading = true;

  bool get _isSuper =>
      context.read<AdminSession>().admin?.isSuper == true;
  bool get _canCreate =>
      context.read<AdminSession>().admin?.can('admins.manage') == true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _user.dispose();
    _pass.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() => _loading = true);
    try {
      final r = await context.read<AdminSession>().api.operators();
      if (mounted) {
        setState(() {
          _list = r.admins;
          _pending = r.pending;
          _loading = false;
        });
      }
    } catch (e) {
      if (mounted) {
        setState(() => _loading = false);
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('$e')));
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final api = context.read<AdminSession>().api;
    final cs = Theme.of(context).colorScheme;
    final isSuper = context.watch<AdminSession>().admin?.isSuper == true;

    return ListView(
      padding: const EdgeInsets.fromLTRB(20, 16, 20, 32),
      children: [
        PageHeader(
          title: isSuper ? '运营账号' : '会计账号',
          subtitle: isSuper
              ? '审批注册 · 创建老板/会计 · 启停管理'
              : '启用、禁用或删除会计账号',
          trailing: IconButton(onPressed: _load, icon: const Icon(Icons.refresh)),
        ),
        if (_canCreate) ...[
          AdminSection(
            title: '创建账号',
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                TextField(
                  controller: _user,
                  decoration: const InputDecoration(labelText: '用户名'),
                ),
                const SizedBox(height: 12),
                TextField(
                  controller: _pass,
                  obscureText: true,
                  decoration: const InputDecoration(labelText: '初始密码'),
                ),
                const SizedBox(height: 12),
                DropdownButtonFormField<String>(
                  value: _createRole,
                  decoration: const InputDecoration(labelText: '角色'),
                  items: const [
                    DropdownMenuItem(value: 'operator', child: Text('会计')),
                    DropdownMenuItem(value: 'boss', child: Text('老板')),
                  ],
                  onChanged: (v) {
                    if (v != null) setState(() => _createRole = v);
                  },
                ),
                const SizedBox(height: 16),
                FilledButton(
                  onPressed: () async {
                    try {
                      await api.createOperator(
                        _user.text.trim(),
                        _pass.text,
                        role: _createRole,
                      );
                      _user.clear();
                      _pass.clear();
                      _load();
                      if (mounted) {
                        ScaffoldMessenger.of(context).showSnackBar(
                          const SnackBar(content: Text('已创建')),
                        );
                      }
                    } catch (e) {
                      if (mounted) {
                        ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('$e')));
                      }
                    }
                  },
                  child: const Text('创建'),
                ),
              ],
            ),
          ),
          const SizedBox(height: 20),
        ],
        if (isSuper && _pending.isNotEmpty) ...[
          Text(
            '待审核（${_pending.length}）',
            style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w700),
          ),
          const SizedBox(height: 10),
          ..._pending.map((a) {
            final id = (a['id'] as num).toInt();
            return Card(
              margin: const EdgeInsets.only(bottom: 10),
              child: Padding(
                padding: const EdgeInsets.fromLTRB(12, 8, 8, 8),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    ListTile(
                      contentPadding: EdgeInsets.zero,
                      title: Text('${a['username']}', style: const TextStyle(fontWeight: FontWeight.w600)),
                      subtitle: const Text('自助注册 · 待开发者审批'),
                    ),
                    Wrap(
                      spacing: 8,
                      children: [
                        FilledButton(
                          onPressed: () => _approve(id, 'operator'),
                          child: const Text('通过为会计'),
                        ),
                        FilledButton.tonal(
                          onPressed: () => _approve(id, 'boss'),
                          child: const Text('通过为老板'),
                        ),
                        OutlinedButton(
                          onPressed: () => _reject(id),
                          child: const Text('拒绝'),
                        ),
                      ],
                    ),
                  ],
                ),
              ),
            );
          }),
          const SizedBox(height: 16),
        ],
        Text(
          isSuper ? '账号列表' : '会计列表',
          style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w700),
        ),
        const SizedBox(height: 10),
        if (_loading)
          const Center(child: Padding(padding: EdgeInsets.all(24), child: CircularProgressIndicator()))
        else if (_list.isEmpty)
          EmptyState(
            icon: Icons.admin_panel_settings_outlined,
            title: isSuper ? '暂无运营账号' : '暂无会计账号',
            detail: isSuper ? '可创建或等待注册申请' : '暂无已通过的会计',
          )
        else
          ..._list.map((a) {
            final id = (a['id'] as num).toInt();
            final role = '${a['role']}';
            final enabled = a['is_enabled'] == true;
            final label = a['role_label'] ?? role;
            final status = '${a['status'] ?? 'approved'}';
            return Padding(
              padding: const EdgeInsets.only(bottom: 10),
              child: Card(
                child: ListTile(
                  title: Text('${a['username']}', style: const TextStyle(fontWeight: FontWeight.w600)),
                  subtitle: Text(
                    '$label · ${enabled ? '启用' : '禁用'}'
                    '${status != 'approved' ? ' · $status' : ''}',
                  ),
                  trailing: role == 'super'
                      ? Text('不可删', style: TextStyle(color: cs.outline))
                      : PopupMenuButton<String>(
                          onSelected: (v) async {
                            try {
                              if (v == 'enable') {
                                await api.setOperatorEnabled(id, true);
                              } else if (v == 'disable') {
                                await api.setOperatorEnabled(id, false);
                              } else if (v == 'reset') {
                                final ctrl = TextEditingController();
                                final pass = await showDialog<String>(
                                  context: context,
                                  builder: (c) => AlertDialog(
                                    title: const Text('重置密码'),
                                    content: TextField(
                                      controller: ctrl,
                                      obscureText: true,
                                      decoration: const InputDecoration(labelText: '新密码（至少 6 位）'),
                                    ),
                                    actions: [
                                      TextButton(onPressed: () => Navigator.pop(c), child: const Text('取消')),
                                      FilledButton(
                                        onPressed: () => Navigator.pop(c, ctrl.text),
                                        child: const Text('确定'),
                                      ),
                                    ],
                                  ),
                                );
                                if (pass == null || pass.length < 6) return;
                                await api.resetOperatorPassword(id, pass);
                              } else if (v == 'delete') {
                                final ok = await showDialog<bool>(
                                  context: context,
                                  builder: (c) => AlertDialog(
                                    title: const Text('删除账号'),
                                    content: Text('确定删除「${a['username']}」？'),
                                    actions: [
                                      TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('取消')),
                                      FilledButton(
                                        style: FilledButton.styleFrom(backgroundColor: cs.error),
                                        onPressed: () => Navigator.pop(c, true),
                                        child: const Text('删除'),
                                      ),
                                    ],
                                  ),
                                );
                                if (ok == true) {
                                  final msg = await api.deleteOperator(id);
                                  if (mounted) {
                                    ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(msg)));
                                  }
                                }
                              }
                              _load();
                            } catch (e) {
                              if (mounted) {
                                ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('$e')));
                              }
                            }
                          },
                          itemBuilder: (_) => [
                            if (!enabled) const PopupMenuItem(value: 'enable', child: Text('启用')),
                            if (enabled) const PopupMenuItem(value: 'disable', child: Text('禁用')),
                            const PopupMenuItem(value: 'reset', child: Text('重置密码')),
                            PopupMenuItem(
                              value: 'delete',
                              child: Text('删除', style: TextStyle(color: cs.error)),
                            ),
                          ],
                        ),
                ),
              ),
            );
          }),
      ],
    );
  }

  Future<void> _approve(int id, String role) async {
    try {
      await context.read<AdminSession>().api.approveOperator(id, role: role);
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(role == 'boss' ? '已通过为老板' : '已通过为会计')),
        );
      }
      await _load();
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('$e')));
      }
    }
  }

  Future<void> _reject(int id) async {
    try {
      await context.read<AdminSession>().api.rejectOperator(id);
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('已拒绝')));
      }
      await _load();
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('$e')));
      }
    }
  }
}
