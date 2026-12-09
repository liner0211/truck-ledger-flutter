# 消息体系：站内信 / 给开发者发消息 / 私聊 / 群聊

四通道职责分离；在线走 WebSocket + 本地通知栏，杀进程后靠极光（APNs/厂商通道）。

```mermaid
flowchart LR
  subgraph channels [四通道]
    Inbox[站内信 Admin到用户]
    Support[给开发者发消息]
    DM[私聊 用户到用户]
    Group[群聊 多用户]
  end
  PHP[PHP API + RealtimeHub] --> WS[Node WS 在线实时]
  PHP --> JP[极光 JPush 后台系统通知]
  WS --> Apps[司机端与管理端]
  JP --> OS[系统通知栏]
```

## 1. 站内通知（inbox / `messages`）

| 方向 | Admin → 用户（全体广播或指定用户） |
|------|-----------------------------------|
| 用户 | 查看、标记已读、**回复**（线程） |
| 管理端 | 发送、查看**已读回执**、**强制删除**、回复线程 |
| 删除权 | **仅管理端可强制删除**；删除后用户端立即不可见 |
| 用户删除 | 不允许删除原通知 |

类型示例：`ops.broadcast`、`account.notify`、`ops.reconcile`、`account.trial_expiring`。

开发者 / 老板 / 会计均可发送与管理站内信（`messages.send` / `messages.manage`）。

## 2. 给开发者发消息（support / `support_threads`）

| 方向 | 用户 ↔ **开发者** |
|------|-------------------|
| 用户 | 「我的 → 给开发者发消息」发起/继续会话 |
| 管理端 | 仅 **开发者** 消息页「用户来信」接待；老板/会计不可见 |
| 指派 | `support_admin_id`：`>0` 指派该管理员；`0` 时默认第一个 `super` |

每用户最多一条线程。开发者回复时 WS + 极光（若已配置）。权限：`messages.support`。

## 3. 私聊 / 群聊（chat / `chat_*`）

| 方向 | 用户 ↔ 用户 |
|------|-------------|
| 私聊 | `POST /api/chat/dm` |
| 群聊 | `POST /api/chat/groups` |
| 管理端 | 仅开发者「用户聊天」监管（`messages.chat_moderate`） |

## 未读角标

| 字段 | 用途 |
|------|------|
| `unread` / `support_unread` / `chat_unread_dm` / `chat_unread_group` | `GET /api/messages` |
| Tab「我的」合计 | 四者之和 |
| 消息中心「通知」 | 仅站内信 |
| 「我的 → 给开发者发消息」 | support 未读 |
| 「聊天」 | dm + group |

## API 摘要

**用户：**  
- 站内信：`GET/POST /api/messages…`  
- 开发者会话：`GET /api/support/thread`、`POST /api/support/messages`  
- 聊天：`/api/chat/…`

**管理端：**  
- 站内信：`messages.send` / `messages.manage`  
- 用户来信：`messages.support`（仅 super）  
- 用户聊天监管：`messages.chat_moderate`（仅 super）

## 实时同步（WebSocket）

App、管理端登录后连接 `wss://域名/ws?token=JWT`。  
PHP 写库后向本机 `http://127.0.0.1:8765/publish` 发事件（`type`: `inbox` | `support` | `chat`）。

详见 [`docs/CN_PUSH.md`](CN_PUSH.md)。
