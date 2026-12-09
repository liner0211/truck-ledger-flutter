import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';
import 'package:provider/provider.dart';
import 'package:share_plus/share_plus.dart';
import 'package:truck_ledger_editor/truck_ledger_editor.dart';
import 'package:uuid/uuid.dart';

import 'ledger_excel.dart';
import 'admin_session.dart';

class UserLedgerPage extends StatefulWidget {
  const UserLedgerPage({super.key, required this.user, this.focusTripId});

  final Map<String, dynamic> user;
  /// 打开后自动进入该圈次详情（待对账工单直达）。
  final String? focusTripId;

  @override
  State<UserLedgerPage> createState() => _UserLedgerPageState();
}

class _UserLedgerPageState extends State<UserLedgerPage> {
  LedgerBook? _book;
  Map<String, dynamic>? _meta;
  String? _err;
  bool _busy = false;
  bool _saving = false;
  double? _progress;
  String _progressMessage = '';
  bool _didFocusTrip = false;
  int get _userId => (widget.user['id'] as num).toInt();
  String get _username => '${widget.user['username'] ?? ''}';
  bool get _canWrite =>
      context.read<AdminSession>().admin?.can('ledger.write') == true;
  bool get _canMessage =>
      context.read<AdminSession>().admin?.can('messages.send') == true;
  bool get _isSuper => context.read<AdminSession>().admin?.isSuper == true;

  String _money(double v) => '¥${v.toStringAsFixed(2)}';

  @override
  void initState() {
    super.initState();
    AttachmentStore.userScope = 'admin_$_userId';
    _load();
  }

  @override
  void dispose() {
    AttachmentStore.userScope = null;
    super.dispose();
  }

  void _setProgress(String message, double? value) {
    if (!mounted) return;
    setState(() {
      _progressMessage = message;
      _progress = value;
    });
  }

  Future<void> _load() async {
    setState(() {
      _busy = true;
      _err = null;
      _progress = 0.05;
      _progressMessage = '拉取账本…';
    });
    try {
      final api = context.read<AdminSession>().api;
      final raw = await api.userLedger(_userId);
      final book = LedgerBook.fromJson(raw);
      if (!mounted) return;
      setState(() {
        _book = book;
        _meta = {
          'revision': raw['revision'],
          'updated_at': raw['updated_at'],
        };
        _busy = false;
        _progress = null;
        _progressMessage = '';
      });
      final focusId = widget.focusTripId?.trim() ?? '';
      if (!_didFocusTrip && focusId.isNotEmpty) {
        _didFocusTrip = true;
        TripLedger? focus;
        for (final r in book.rounds) {
          if (r.id == focusId) {
            focus = r;
            break;
          }
        }
        if (focus != null && mounted) {
          WidgetsBinding.instance.addPostFrameCallback((_) {
            if (mounted) _openDetail(focus!);
          });
        }
      }
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _err = '$e';
        _busy = false;
        _progress = null;
        _progressMessage = '';
      });
    }
  }

  Future<void> ensureTripAttachments(TripLedger trip) async {
    final names = <String>{
      ...trip.routeLegs.expand((e) => e.attachments),
      ...trip.expenses.expand((e) => e.attachments),
      ...trip.cashAdvances.expand((e) => e.attachments),
    };
    if (names.isEmpty) return;
    final api = context.read<AdminSession>().api;
    final list = names.toList();
    for (var i = 0; i < list.length; i++) {
      final name = list[i];
      final f = await AttachmentStore.fileFor(name);
      if (f.existsSync() && f.lengthSync() > 0) continue;
      _setProgress('下载附件 ${i + 1}/${list.length}', 0.2 + 0.7 * (i + 1) / list.length);
      try {
        final bytes = await api.downloadAttachment(_userId, name);
        await f.writeAsBytes(bytes, flush: true);
      } catch (_) {}
    }
    if (mounted) {
      setState(() {
        _progress = null;
        _progressMessage = '';
      });
    }
  }

  String _contentSig(TripLedger t) {
    final j = Map<String, dynamic>.from(t.toJson());
    j.remove('isReconciled');
    j.remove('isAudited');
    j.remove('isSalarySettled');
    return jsonEncode(j);
  }

  Future<void> _persistBook(LedgerBook book, {_ChangeNote? note}) async {
    if (!_canWrite) return;
    setState(() => _saving = true);
    try {
      final api = context.read<AdminSession>().api;
      // 仅上传云端尚无的附件；发说明/改金额未新增图片时不再整批重传
      final needed = book.collectAttachmentFilenames();
      if (needed.isNotEmpty) {
        _setProgress('检查云端附件…', 0.05);
        Set<String> remote = {};
        try {
          remote = await api.listUserAttachments(_userId);
        } catch (_) {}
        final toUpload = <String>[];
        for (final name in needed) {
          if (remote.contains(name)) continue;
          final f = await AttachmentStore.fileFor(name);
          if (!f.existsSync() || f.lengthSync() <= 0) continue;
          toUpload.add(name);
        }
        for (var i = 0; i < toUpload.length; i++) {
          final name = toUpload[i];
          final f = await AttachmentStore.fileFor(name);
          _setProgress(
            '上传附件 ${i + 1}/${toUpload.length}',
            0.1 + 0.8 * (i + 1) / (toUpload.length + 1),
          );
          try {
            await api.uploadAttachment(_userId, name, await f.readAsBytes());
          } catch (_) {}
        }
      }
      _setProgress(note == null ? '保存账本…' : '发送说明并保存…', 0.95);
      final payload = book.toJson();
      if (_meta?['revision'] != null) {
        payload['revision'] = _meta!['revision'];
      }
      if (note != null) {
        payload['change_note'] = {
          'title': note.title,
          'body': note.body,
          'trip_id': note.tripId,
          'trip_title': note.tripTitle,
        };
      }
      final saved = await api.putUserLedger(_userId, payload);
      final messageId = (saved['message_id'] as num?)?.toInt();
      if (note != null && messageId != null && note.images.isNotEmpty) {
        try {
          await api.attachReconcileImages(messageId, note.images);
        } catch (e) {
          if (mounted) {
            ScaffoldMessenger.of(context).showSnackBar(
              SnackBar(content: Text('账单已保存，说明已发出，图片上传失败：$e')),
            );
          }
        }
      }
      final next = LedgerBook.fromJson(saved);
      if (!mounted) return;
      setState(() {
        _book = next;
        _meta = {
          'revision': saved['revision'],
          'updated_at': saved['updated_at'],
        };
        _saving = false;
        _progress = null;
        _progressMessage = '';
      });
      if (note != null && mounted) {
        ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('说明已发送，修改已保存')));
      }
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _saving = false;
        _progress = null;
        _progressMessage = '';
      });
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('保存失败：$e')));
      rethrow;
    }
  }

  Future<_ChangeNote?> _collectChangeNote(
    TripLedger trip, {
    required bool requiredNote,
    bool returning = false,
  }) async {
    final titleCtrl = TextEditingController(
      text: returning ? '退回交账 · ${trip.title}' : '对账说明 · ${trip.title}',
    );
    final bodyCtrl = TextEditingController();
    final images = <({String filename, List<int> bytes})>[];
    final imageLabels = <String>[];

    final ok = await showDialog<bool>(
      context: context,
      barrierDismissible: !requiredNote,
      builder: (c) {
        return StatefulBuilder(
          builder: (c, setLocal) => AlertDialog(
            title: Text(
              returning
                  ? '填写退回原因'
                  : (requiredNote ? '填写修改说明' : '对账说明'),
            ),
            content: SizedBox(
              width: 420,
              child: SingleChildScrollView(
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Text(
                      returning
                          ? '关闭「${trip.title}」的交账后，司机会收到退回原因，并可以重新修改。金额变动会自动附在说明里。'
                          : requiredNote
                              ? '会计修改「${trip.title}」必须先发说明，司机收到后修改才会保存。金额变动会自动附在说明里。'
                              : '引用：${trip.title}',
                      style: Theme.of(c).textTheme.bodySmall,
                    ),
                    const SizedBox(height: 8),
                    TextField(controller: titleCtrl, decoration: const InputDecoration(labelText: '标题')),
                    TextField(
                      controller: bodyCtrl,
                      maxLines: 4,
                      decoration: const InputDecoration(labelText: '说明内容'),
                    ),
                    const SizedBox(height: 8),
                    Wrap(
                      spacing: 8,
                      children: [
                        ...imageLabels.map((e) => Chip(label: Text(e))),
                        TextButton.icon(
                          onPressed: () async {
                            final files = await ImagePicker().pickMultiImage(
                              imageQuality: 85,
                              maxWidth: 1920,
                              maxHeight: 1920,
                            );
                            for (final x in files) {
                              final bytes = await x.readAsBytes();
                              final name = '${const Uuid().v4()}.jpg';
                              images.add((filename: name, bytes: bytes));
                              imageLabels.add(x.name);
                            }
                            setLocal(() {});
                          },
                          icon: const Icon(Icons.add_photo_alternate_outlined),
                          label: const Text('添加图片'),
                        ),
                      ],
                    ),
                  ],
                ),
              ),
            ),
            actions: [
              TextButton(
                onPressed: () => Navigator.pop(c, false),
                child: Text(requiredNote ? '取消修改' : '取消'),
              ),
              FilledButton(
                onPressed: () {
                  if (titleCtrl.text.trim().isEmpty || bodyCtrl.text.trim().isEmpty) {
                    ScaffoldMessenger.of(c).showSnackBar(
                      const SnackBar(content: Text('请填写标题和说明')),
                    );
                    return;
                  }
                  Navigator.pop(c, true);
                },
                child: Text(requiredNote ? '发送并保存' : '发送'),
              ),
            ],
          ),
        );
      },
    );
    if (ok != true) return null;
    return _ChangeNote(
      title: titleCtrl.text.trim(),
      body: bodyCtrl.text.trim(),
      tripId: trip.id,
      tripTitle: trip.title,
      images: List.of(images),
    );
  }

  Future<void> _composeReconcileNote(TripLedger trip) async {
    final note = await _collectChangeNote(trip, requiredNote: false);
    if (note == null || !mounted) return;
    try {
      await context.read<AdminSession>().api.sendReconcileMessage(
            _userId,
            title: note.title,
            body: note.body,
            tripId: note.tripId,
            tripTitle: note.tripTitle,
            images: note.images,
          );
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('对账说明已发送')));
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('发送失败：$e')));
    }
  }

  Future<void> _replaceTrip(TripLedger updated) async {
    final book = _book;
    if (book == null) return;
    final idx = book.rounds.indexWhere((e) => e.id == updated.id);
    if (idx < 0) return;
    final prev = book.rounds[idx];
    if (!updated.isReconciled) updated.isAudited = false;
    final contentChanged = _contentSig(prev) != _contentSig(updated);
    final returning = prev.isReconciled && !updated.isReconciled;
    _ChangeNote? note;
    if (!_isSuper && (contentChanged || returning)) {
      note = await _collectChangeNote(
        updated,
        requiredNote: true,
        returning: returning,
      );
      if (note == null) {
        if (mounted) await _load();
        return;
      }
    }
    final next = book.copy();
    next.rounds[idx] = updated.copy();
    setState(() => _book = next);
    await _persistBook(next, note: note);
  }

  Future<void> _setAudited(TripLedger round, bool audited) async {
    final next = round.copy();
    next.isAudited = audited;
    if (audited) {
      next.isReconciled = true;
      next.editRequestPending = false;
      next.editRequestReason = '';
      next.editRequestAt = 0;
    } else {
      next.editRequestPending = false;
      next.editRequestReason = '';
      next.editRequestAt = 0;
    }
    await _replaceTrip(next);
  }

  Future<void> _decideEditRequest(TripLedger round, bool approve) async {
    if (!_canWrite) return;
    setState(() => _saving = true);
    try {
      await context.read<AdminSession>().api.decideEditRequest(
            userId: _userId,
            tripId: round.id,
            approve: approve,
          );
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(approve ? '已同意修改申请' : '已拒绝修改申请')),
      );
      await _load();
      if (mounted) setState(() => _saving = false);
    } catch (e) {
      if (!mounted) return;
      setState(() => _saving = false);
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('$e')));
    }
  }

  Future<void> _closeReconcile(TripLedger round) async {
    final next = round.copy();
    next.isReconciled = false;
    next.isAudited = false;
    await _replaceTrip(next);
  }

  Future<void> _addRound() async {
    if (!_canWrite || !_isSuper) return;
    final r = await Navigator.push<TripMetaResult>(
      context,
      MaterialPageRoute(builder: (_) => const TripMetaEditorPage(start: '', end: '')),
    );
    if (r == null || !mounted) return;
    final book = _book ?? LedgerBook.empty();
    final trip = TripLedger.empty(const Uuid().v4());
    trip.startPlace = r.start;
    trip.endPlace = r.end;
    trip.title = makeTripTitle(r.start, r.end);
    final next = book.copy();
    next.rounds.insert(0, trip);
    setState(() => _book = next);
    await _persistBook(next);
    if (!mounted) return;
    await _openDetail(trip);
  }

  Future<void> _openDetail(TripLedger round) async {
    await ensureTripAttachments(round);
    if (!mounted) return;
    await Navigator.push<void>(
      context,
      MaterialPageRoute<void>(
        builder: (_) => TripDetailScreen(
          initial: round.copy(),
          money: _money,
          allRounds: _book?.rounds ?? const [],
          onReplace: _canWrite
              ? _replaceTrip
              : (updated) async {
                  if (!mounted) return;
                  ScaffoldMessenger.of(context).showSnackBar(
                    const SnackBar(content: Text('当前账号仅可查看，无法保存')),
                  );
                },
        ),
      ),
    );
    if (mounted) await _load();
  }

  Future<void> _exportExcel() async {
    final book = _book;
    if (book == null) return;
    try {
      final bytes = AdminLedgerExcel.buildBytes(book.toJson(), title: _username);
      final name = 'ledger_${_username}_$_userId.xlsx';
      await Share.shareXFiles([
        XFile.fromData(
          Uint8List.fromList(bytes),
          mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
          name: name,
        ),
      ], subject: '账本导出 $_username');
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('导出失败：$e')));
    }
  }

  String _routePreview(TripLedger round) {
    final parts = round.routeLegs
        .map((e) {
          final a = e.loadPlace.trim();
          final b = e.unloadPlace.trim();
          if (a.isEmpty && b.isEmpty) return null;
          if (a.isEmpty) return b;
          if (b.isEmpty) return a;
          return '$a → $b';
        })
        .whereType<String>()
        .toList();
    if (parts.isEmpty) return '路线：暂无';
    return '路线：${parts.join(' ｜ ')}';
  }

  @override
  Widget build(BuildContext context) {
    final allRounds = _book?.rounds ?? const <TripLedger>[];
    final rounds = _isSuper ? allRounds : allRounds.where((r) => r.isReconciled).toList();
    final theme = Theme.of(context);
    final showBar = _progress != null || _saving;

    return Scaffold(
      appBar: AppBar(
        title: Text('账本 · $_username'),
        actions: [
          IconButton(
            tooltip: '导出 Excel',
            onPressed: _book == null || _busy ? null : _exportExcel,
            icon: const Icon(Icons.table_view_outlined),
          ),
          IconButton(
            tooltip: '刷新',
            onPressed: _busy ? null : _load,
            icon: const Icon(Icons.refresh),
          ),
        ],
        bottom: showBar
            ? PreferredSize(
                preferredSize: const Size.fromHeight(36),
                child: Padding(
                  padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      if (_progressMessage.isNotEmpty)
                        Text(_progressMessage, style: theme.textTheme.labelSmall),
                      LinearProgressIndicator(value: _progress),
                    ],
                  ),
                ),
              )
            : null,
      ),
      floatingActionButton: _canWrite && _isSuper && !_busy
          ? FloatingActionButton.extended(
              onPressed: _addRound,
              icon: const Icon(Icons.add),
              label: const Text('新建圈次'),
            )
          : null,
      body: _busy && _book == null
          ? Center(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  SizedBox(
                    width: 220,
                    child: LinearProgressIndicator(value: _progress),
                  ),
                  const SizedBox(height: 12),
                  Text(_progressMessage.isEmpty ? '加载中…' : _progressMessage),
                ],
              ),
            )
          : _err != null
              ? Center(child: Text(_err!))
              : Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Padding(
                      padding: const EdgeInsets.fromLTRB(16, 12, 16, 4),
                      child: Text(
                        _isSuper
                            ? '开发者可查看并修改全部圈次，修改不必发说明'
                            : '会计只显示司机已打开交账的圈次；改账必须先发说明',
                        style: theme.textTheme.bodySmall,
                      ),
                    ),
                    Padding(
                      padding: const EdgeInsets.fromLTRB(16, 0, 16, 4),
                      child: Text(
                        'rev ${_meta?['revision'] ?? '—'} · 显示 ${rounds.length} 个圈次'
                        '${_isSuper ? '' : ' / 共 ${allRounds.length}'}'
                        '${_canWrite ? '' : ' · 只读'}',
                        style: theme.textTheme.bodySmall,
                      ),
                    ),
                    Expanded(
                      child: rounds.isEmpty
                          ? Center(child: Text(_isSuper ? '暂无圈次' : '暂无已交账圈次'))
                          : ListView.builder(
                              padding: const EdgeInsets.fromLTRB(12, 8, 12, 88),
                              itemCount: rounds.length,
                              itemBuilder: (ctx, i) {
                                final round = rounds[i];
                                final sum = ProfitCalculator.calculate(round);
                                return Card(
                                  margin: const EdgeInsets.only(bottom: 10),
                                  child: InkWell(
                                    borderRadius: BorderRadius.circular(12),
                                    onTap: () => _openDetail(round),
                                    child: Padding(
                                      padding: const EdgeInsets.all(14),
                                      child: Column(
                                        crossAxisAlignment: CrossAxisAlignment.start,
                                        children: [
                                          Row(
                                            children: [
                                              Expanded(
                                                child: Text(
                                                  round.title.isNotEmpty
                                                      ? round.title
                                                      : makeTripTitle(round.startPlace, round.endPlace),
                                                  style: theme.textTheme.titleMedium,
                                                ),
                                              ),
                                              Icon(Icons.chevron_right, color: theme.colorScheme.outline),
                                            ],
                                          ),
                                          const SizedBox(height: 8),
                                          Text(
                                            _routePreview(round),
                                            style: theme.textTheme.bodySmall?.copyWith(
                                              color: theme.colorScheme.onSurfaceVariant,
                                            ),
                                            maxLines: 2,
                                            overflow: TextOverflow.ellipsis,
                                          ),
                                          const SizedBox(height: 10),
                                          Row(
                                            children: [
                                              Expanded(
                                                child: Text(
                                                  '司机应发 ${_money(sum.driverWagePayable)}',
                                                  style: theme.textTheme.bodyMedium?.copyWith(
                                                    fontWeight: FontWeight.w600,
                                                  ),
                                                ),
                                              ),
                                              Expanded(
                                                child: Text(
                                                  '老板分成 ${_money(sum.ownerShare)}',
                                                  style: theme.textTheme.bodyMedium,
                                                  textAlign: TextAlign.end,
                                                ),
                                              ),
                                            ],
                                          ),
                                          const SizedBox(height: 8),
                                          Wrap(
                                            spacing: 8,
                                            children: [
                                              Chip(
                                                avatar: Icon(
                                                  round.isReconciled ? Icons.check_circle : Icons.radio_button_unchecked,
                                                  size: 16,
                                                ),
                                                label: Text(round.isReconciled ? '已交账' : '未交账'),
                                                visualDensity: VisualDensity.compact,
                                              ),
                                              if (round.isAudited)
                                                const Chip(
                                                  label: Text('已对账'),
                                                  visualDensity: VisualDensity.compact,
                                                ),
                                              if (round.editRequestPending)
                                                const Chip(
                                                  label: Text('改账申请'),
                                                  visualDensity: VisualDensity.compact,
                                                ),
                                              Chip(
                                                label: Text(round.isSalarySettled ? '工资已结' : '工资未结'),
                                                visualDensity: VisualDensity.compact,
                                              ),
                                              if (_canWrite && round.isReconciled && !round.isAudited)
                                                ActionChip(
                                                  label: const Text('标记已对账'),
                                                  onPressed: () => _setAudited(round, true),
                                                ),
                                              if (_canWrite && round.isReconciled && round.isAudited)
                                                ActionChip(
                                                  label: const Text('取消已对账'),
                                                  onPressed: () => _setAudited(round, false),
                                                ),
                                              if (_canWrite && round.editRequestPending) ...[
                                                ActionChip(
                                                  label: const Text('同意修改'),
                                                  onPressed: () => _decideEditRequest(round, true),
                                                ),
                                                ActionChip(
                                                  label: const Text('拒绝修改'),
                                                  onPressed: () => _decideEditRequest(round, false),
                                                ),
                                              ],
                                              if (_canWrite && round.isReconciled)
                                                ActionChip(
                                                  label: const Text('关闭交账'),
                                                  onPressed: () => _closeReconcile(round),
                                                ),
                                              if (_canMessage)
                                                ActionChip(
                                                  label: const Text('发说明'),
                                                  onPressed: () => _composeReconcileNote(round),
                                                ),
                                            ],
                                          ),
                                        ],
                                      ),
                                    ),
                                  ),
                                );
                              },
                            ),
                    ),
                  ],
                ),
    );
  }
}

class _ChangeNote {
  _ChangeNote({
    required this.title,
    required this.body,
    required this.tripId,
    required this.tripTitle,
    required this.images,
  });

  final String title;
  final String body;
  final String tripId;
  final String tripTitle;
  final List<({String filename, List<int> bytes})> images;
}
