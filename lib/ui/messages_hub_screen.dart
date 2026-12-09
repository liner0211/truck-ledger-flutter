import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../state/auth_controller.dart';
import 'chat_list_screen.dart';
import 'messages_screen.dart';

/// 统一消息入口：通知 / 聊天（给开发者发消息在「我的」）。
class MessagesHubScreen extends StatefulWidget {
  const MessagesHubScreen({super.key, this.initialTab = 0});

  final int initialTab;

  @override
  State<MessagesHubScreen> createState() => _MessagesHubScreenState();
}

class _MessagesHubScreenState extends State<MessagesHubScreen>
    with SingleTickerProviderStateMixin {
  late final TabController _tabs;

  @override
  void initState() {
    super.initState();
    // 兼容旧深链 initialTab=2（聊天）→ 现为 1；旧客服 Tab=1 落到通知
    var idx = widget.initialTab;
    if (idx >= 2) idx = 1;
    if (idx < 0) idx = 0;
    _tabs = TabController(
      length: 2,
      vsync: this,
      initialIndex: idx.clamp(0, 1),
    );
  }

  @override
  void dispose() {
    _tabs.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthController>();
    final inbox = auth.unreadInbox;
    final chat = auth.unreadChat;

    return Scaffold(
      appBar: AppBar(
        title: const Text('消息'),
        bottom: TabBar(
          controller: _tabs,
          tabs: [
            Tab(text: inbox > 0 ? '通知($inbox)' : '通知'),
            Tab(text: chat > 0 ? '聊天($chat)' : '聊天'),
          ],
        ),
      ),
      body: TabBarView(
        controller: _tabs,
        children: const [
          MessagesScreen(embedded: true),
          ChatListScreen(),
        ],
      ),
    );
  }
}
