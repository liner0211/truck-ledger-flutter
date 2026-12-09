<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/lib/Config.php';
require $root . '/lib/JsonResponse.php';
require $root . '/lib/Jwt.php';
require $root . '/lib/Database.php';
require $root . '/lib/SettingsService.php';
require $root . '/lib/AttachmentService.php';
require $root . '/lib/EntitlementService.php';
require $root . '/lib/AuthService.php';
require $root . '/lib/LedgerService.php';
require $root . '/lib/LedgerGuard.php';
require $root . '/lib/SnapshotService.php';
require $root . '/lib/AppControlService.php';
require $root . '/lib/MessageService.php';
require $root . '/lib/SupportChatService.php';
require $root . '/lib/ChatService.php';
require $root . '/lib/RealtimeHub.php';
require $root . '/lib/PushService.php';
require $root . '/lib/AdminService.php';
require $root . '/lib/AdminAuthService.php';
require $root . '/lib/RateLimitService.php';

$cfg = Config::load($root);
$pdo = Database::conn($cfg);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$uri = rtrim($uri, '/') ?: '/';

function readJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function render(string $template, array $vars = []): void
{
    global $root;
    extract($vars, EXTR_OVERWRITE);
    require $root . '/templates/' . $template;
    exit;
}

function requestHeader(string $name): string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    return (string)($_SERVER[$key] ?? '');
}

// ---------- API（带 CORS）----------
if (strpos($uri, '/api/') === 0) {
    JsonResponse::cors($cfg);

    if ($uri === '/api/health' && $method === 'GET') {
        $deep = isset($_GET['deep']);
        if ($deep) {
            JsonResponse::send(AdminService::health($pdo, $cfg));
        }
        JsonResponse::send(['status' => 'ok']);
    }

    if ($uri === '/api/auth/config' && $method === 'GET') {
        JsonResponse::send(AuthService::publicConfig($pdo));
    }

    // CI：发布版本（更新 latest_version / 下载地址）；Header: X-CI-Token
    if ($uri === '/api/ci/publish-release' && $method === 'POST') {
        $expected = trim((string)($cfg['ci_publish_token'] ?? ''));
        $got = trim(requestHeader('X-CI-Token'));
        if ($expected === '' || $got === '' || !hash_equals($expected, $got)) {
            JsonResponse::error('CI 令牌无效', 401);
        }
        $body = readJsonBody();
        $version = trim((string)($body['latest_version'] ?? ''));
        if ($version === '') {
            JsonResponse::error('latest_version 不能为空', 400);
        }
        $adminId = null;
        AppControlService::setSetting($pdo, 'latest_version', $version, $adminId);
        if (array_key_exists('min_version', $body) && trim((string)$body['min_version']) !== '') {
            AppControlService::setSetting($pdo, 'min_version', trim((string)$body['min_version']), $adminId);
        }
        if (array_key_exists('apk_download_url', $body)) {
            AppControlService::setSetting($pdo, 'apk_download_url', trim((string)$body['apk_download_url']), $adminId);
        }
        if (array_key_exists('ios_download_url', $body)) {
            AppControlService::setSetting($pdo, 'ios_download_url', trim((string)$body['ios_download_url']), $adminId);
        }
        if (array_key_exists('update_release_notes', $body)) {
            AppControlService::setSetting($pdo, 'update_release_notes', trim((string)$body['update_release_notes']), $adminId);
        }
        if (array_key_exists('force_update', $body)) {
            $fu = (string)$body['force_update'];
            if (in_array($fu, ['0', '1'], true)) {
                AppControlService::setSetting($pdo, 'force_update', $fu, $adminId);
            }
        }
        AppControlService::audit($pdo, null, 'CI_PUBLISH_RELEASE', 'app_settings', 'latest_version', [
            'latest_version' => $version,
            'apk_download_url' => $body['apk_download_url'] ?? null,
            'ios_download_url' => $body['ios_download_url'] ?? null,
            'force_update' => $body['force_update'] ?? null,
        ]);
        JsonResponse::send([
            'ok' => true,
            'latest_version' => $version,
            'settings' => [
                'latest_version' => SettingsService::get($pdo, 'latest_version', $version),
                'min_version' => SettingsService::get($pdo, 'min_version', ''),
                'apk_download_url' => SettingsService::get($pdo, 'apk_download_url', ''),
                'ios_download_url' => SettingsService::get($pdo, 'ios_download_url', ''),
                'force_update' => SettingsService::get($pdo, 'force_update', '0'),
            ],
        ]);
    }

    // CI：管理端发版回写（与司机端字段分离）
    if ($uri === '/api/ci/publish-admin-release' && $method === 'POST') {
        $expected = trim((string)($cfg['ci_publish_token'] ?? ''));
        $got = trim(requestHeader('X-CI-Token'));
        if ($expected === '' || $got === '' || !hash_equals($expected, $got)) {
            JsonResponse::error('CI 令牌无效', 401);
        }
        $body = readJsonBody();
        $version = trim((string)($body['admin_latest_version'] ?? $body['latest_version'] ?? ''));
        if ($version === '') {
            JsonResponse::error('admin_latest_version 不能为空', 400);
        }
        AppControlService::setSetting($pdo, 'admin_latest_version', $version, null);
        $map = [
            'admin_min_version' => 'admin_min_version',
            'admin_apk_download_url' => 'admin_apk_download_url',
            'admin_ios_download_url' => 'admin_ios_download_url',
            'admin_linux_download_url' => 'admin_linux_download_url',
            'admin_windows_download_url' => 'admin_windows_download_url',
            'admin_update_release_notes' => 'admin_update_release_notes',
        ];
        foreach ($map as $bodyKey => $settingKey) {
            if (array_key_exists($bodyKey, $body)) {
                AppControlService::setSetting($pdo, $settingKey, trim((string)$body[$bodyKey]), null);
            }
        }
        if (array_key_exists('admin_force_update', $body) && in_array((string)$body['admin_force_update'], ['0', '1'], true)) {
            AppControlService::setSetting($pdo, 'admin_force_update', (string)$body['admin_force_update'], null);
        }
        AppControlService::audit($pdo, null, 'CI_PUBLISH_ADMIN_RELEASE', 'app_settings', 'admin_latest_version', [
            'admin_latest_version' => $version,
        ]);
        JsonResponse::send(['ok' => true, 'admin_latest_version' => $version]);
    }

    if ($uri === '/api/auth/register' && $method === 'POST') {
        RateLimitService::assert($cfg, 'register', 10, 3600);
        $body = readJsonBody();
        $result = AuthService::register(
            $pdo,
            $cfg,
            (string)($body['username'] ?? ''),
            (string)($body['password'] ?? ''),
            (string)($body['license_plate'] ?? '')
        );
        JsonResponse::send($result);
    }

    if ($uri === '/api/auth/login' && $method === 'POST') {
        RateLimitService::assert($cfg, 'login', 30, 600);
        $body = readJsonBody();
        $result = AuthService::login(
            $pdo,
            $cfg,
            (string)($body['username'] ?? ''),
            (string)($body['password'] ?? '')
        );
        JsonResponse::send($result);
    }

    if ($uri === '/api/auth/change-password' && $method === 'POST') {
        RateLimitService::assert($cfg, 'change_password', 10, 600);
        $user = AuthService::requireUser($pdo, $cfg);
        $body = readJsonBody();
        AuthService::changePassword(
            $pdo,
            $user,
            (string)($body['old_password'] ?? ''),
            (string)($body['new_password'] ?? '')
        );
        JsonResponse::send(['ok' => true, 'detail' => '密码已修改，请重新登录']);
    }

    if ($uri === '/api/auth/me' && $method === 'GET') {
        $user = AuthService::requireUser($pdo, $cfg);
        JsonResponse::send(EntitlementService::publicProfile($pdo, $user));
    }

    if ($uri === '/api/auth/profile' && ($method === 'PUT' || $method === 'POST')) {
        RateLimitService::assert($cfg, 'update_profile', 20, 600);
        $user = AuthService::requireUser($pdo, $cfg);
        $body = readJsonBody();
        JsonResponse::send(AuthService::updateProfile(
            $pdo,
            $user,
            (string)($body['license_plate'] ?? '')
        ));
    }

    if ($uri === '/api/app/check' && ($method === 'GET' || $method === 'POST')) {
        $user = AuthService::requireUser($pdo, $cfg);
        $body = $method === 'POST' ? readJsonBody() : [];
        $version = (string)($body['app_version'] ?? $_GET['app_version'] ?? requestHeader('X-App-Version') ?: '0.0.0');
        $deviceId = (string)($body['device_id'] ?? $_GET['device_id'] ?? requestHeader('X-Device-Id') ?: '');
        JsonResponse::send(array_merge(
            AppControlService::check($pdo, $user, $version, $deviceId !== '' ? $deviceId : null),
            [
                'push' => [
                    'provider' => trim((string)($cfg['jpush_app_key'] ?? '')) !== '' ? 'jpush' : 'local',
                    'jpush_app_key' => (string)($cfg['jpush_app_key'] ?? ''),
                ],
            ]
        ));
    }

    if ($uri === '/api/ledger' && $method === 'GET') {
        $user = AuthService::requireUser($pdo, $cfg);
        JsonResponse::send(LedgerService::get($pdo, (int)$user['id']));
    }

    if ($uri === '/api/ledger/revision' && $method === 'GET') {
        $user = AuthService::requireUser($pdo, $cfg);
        JsonResponse::send(LedgerService::revision($pdo, (int)$user['id']));
    }

    if ($uri === '/api/ledger' && ($method === 'PUT' || $method === 'POST')) {
        $user = AuthService::requireUser($pdo, $cfg);
        EntitlementService::assertWriteAllowed($pdo, $user);
        $body = readJsonBody();
        $rounds = $body['rounds'] ?? [];
        EntitlementService::assertQuotaForRounds($pdo, $user, is_array($rounds) ? count($rounds) : 0);
        $ifMatch = requestHeader('If-Match');
        if ($ifMatch !== '' && !array_key_exists('base_revision', $body)) {
            $body['base_revision'] = (int)$ifMatch;
        }
        // 兼容旧客户端：未传 base_revision 时强制写入（仍递增 revision）
        $force = !array_key_exists('base_revision', $body);
        JsonResponse::send(LedgerService::put($pdo, (int)$user['id'], $body, null, $force, true));
    }

    if ($uri === '/api/ledger/edit-request' && $method === 'POST') {
        $user = AuthService::requireUser($pdo, $cfg);
        EntitlementService::assertWriteAllowed($pdo, $user);
        $body = readJsonBody();
        $result = LedgerService::requestEdit(
            $pdo,
            (int)$user['id'],
            (string)($body['trip_id'] ?? ''),
            (string)($body['reason'] ?? '')
        );
        RealtimeHub::ledgerUpdated($cfg, (int)$user['id'], 'edit_request', [
            'revision' => (int)($result['revision'] ?? 0),
            'trip_id' => (string)($result['trip_id'] ?? ''),
            'trip_title' => (string)($result['trip_title'] ?? ''),
            'reason' => (string)($result['reason'] ?? ''),
        ]);
        RealtimeHub::publish($cfg, [['role' => 'admin']], [
            'type' => 'edit_request',
            'event' => 'created',
            'user_id' => (int)$user['id'],
            'username' => (string)($user['username'] ?? ''),
            'trip_id' => (string)($result['trip_id'] ?? ''),
            'trip_title' => (string)($result['trip_title'] ?? ''),
            'reason' => (string)($result['reason'] ?? ''),
        ]);
        JsonResponse::send($result);
    }

    if ($uri === '/api/attachments' && $method === 'GET') {
        $user = AuthService::requireUser($pdo, $cfg);
        JsonResponse::send(AttachmentService::list($cfg, (int)$user['id']));
    }

    if (preg_match('#^/api/attachments/([^/]+)$#', $uri, $m)) {
        $user = AuthService::requireUser($pdo, $cfg);
        $filename = urldecode($m[1]);
        if ($method === 'GET') {
            AttachmentService::download($cfg, (int)$user['id'], $filename);
        }
        if ($method === 'POST') {
            EntitlementService::assertWriteAllowed($pdo, $user);
            EntitlementService::assertQuotaForAttachments($pdo, $cfg, $user);
            JsonResponse::send(AttachmentService::upload($cfg, (int)$user['id'], $filename));
        }
    }

    if ($uri === '/api/devices/push-token' && $method === 'POST') {
        $user = AuthService::requireUser($pdo, $cfg);
        $body = readJsonBody();
        PushService::upsertToken(
            $pdo,
            (int)$user['id'],
            (string)($body['device_id'] ?? ''),
            (string)($body['token'] ?? ''),
            (string)($body['platform'] ?? requestHeader('X-App-Platform') ?: 'unknown')
        );
        JsonResponse::send(['ok' => true]);
    }

    if ($uri === '/api/devices/push-token' && $method === 'DELETE') {
        $user = AuthService::requireUser($pdo, $cfg);
        $body = readJsonBody();
        PushService::removeToken($pdo, (int)$user['id'], (string)($body['device_id'] ?? ''));
        JsonResponse::send(['ok' => true]);
    }

    if ($uri === '/api/devices' && $method === 'GET') {
        $user = AuthService::requireUser($pdo, $cfg);
        JsonResponse::send(['devices' => AppControlService::listDevices($pdo, (int)$user['id'])]);
    }

    if (preg_match('#^/api/devices/([^/]+)$#', $uri, $m) && $method === 'DELETE') {
        $user = AuthService::requireUser($pdo, $cfg);
        $deviceId = urldecode($m[1]);
        $ok = AppControlService::setDeviceStatus($pdo, (int)$user['id'], $deviceId, 'REVOKED', null);
        PushService::removeToken($pdo, (int)$user['id'], $deviceId);
        if (!$ok) {
            JsonResponse::error('设备不存在', 404);
        }
        JsonResponse::send(['ok' => true]);
    }

    if ($uri === '/api/messages' && $method === 'GET') {
        $user = AuthService::requireUser($pdo, $cfg);
        $chatUnread = ChatService::unreadCounts($pdo, (int)$user['id']);
        JsonResponse::send([
            'messages' => MessageService::listForUser($pdo, (int)$user['id']),
            'unread' => MessageService::unreadCount($pdo, (int)$user['id']),
            'support_unread' => SupportChatService::unreadForUser($pdo, (int)$user['id']),
            'chat_unread_dm' => $chatUnread['dm'],
            'chat_unread_group' => $chatUnread['group'],
            'chat_unread' => $chatUnread['total'],
        ]);
    }

    if ($uri === '/api/messages/read-all' && $method === 'POST') {
        $user = AuthService::requireUser($pdo, $cfg);
        MessageService::markAllRead($pdo, (int)$user['id']);
        RealtimeHub::inboxUpdated($cfg, (int)$user['id'], 'read_all', [
            'reader_user_id' => (int)$user['id'],
            'reader_username' => (string)($user['username'] ?? ''),
        ]);
        JsonResponse::send(['ok' => true]);
    }

    if (preg_match('#^/api/messages/(\d+)/read$#', $uri, $m) && $method === 'POST') {
        $user = AuthService::requireUser($pdo, $cfg);
        $msgId = (int)$m[1];
        MessageService::markRead($pdo, (int)$user['id'], $msgId);
        RealtimeHub::inboxUpdated($cfg, (int)$user['id'], 'read', [
            'message_id' => $msgId,
            'reader_user_id' => (int)$user['id'],
            'reader_username' => (string)($user['username'] ?? ''),
        ]);
        JsonResponse::send(['ok' => true]);
    }

    if (preg_match('#^/api/messages/(\d+)/attachments/([^/]+)$#', $uri, $m) && $method === 'GET') {
        $user = AuthService::requireUser($pdo, $cfg);
        $msgId = (int)$m[1];
        if (MessageService::findForUser($pdo, (int)$user['id'], $msgId) === null) {
            JsonResponse::error('消息不存在', 404);
        }
        MessageService::downloadAttachment($cfg, $msgId, urldecode($m[2]));
    }

    if (preg_match('#^/api/messages/(\d+)$#', $uri, $m) && $method === 'GET') {
        $user = AuthService::requireUser($pdo, $cfg);
        $detail = MessageService::findForUser($pdo, (int)$user['id'], (int)$m[1]);
        if ($detail === null) {
            JsonResponse::error('消息不存在', 404);
        }
        JsonResponse::send(['message' => $detail]);
    }

    if (preg_match('#^/api/messages/(\d+)/replies$#', $uri, $m) && $method === 'GET') {
        $user = AuthService::requireUser($pdo, $cfg);
        $msgId = (int)$m[1];
        if (!MessageService::userCanAccess($pdo, (int)$user['id'], $msgId)) {
            JsonResponse::error('消息不存在', 404);
        }
        JsonResponse::send(['replies' => MessageService::listReplies($pdo, $msgId)]);
    }

    if (preg_match('#^/api/messages/(\d+)/replies$#', $uri, $m) && $method === 'POST') {
        $user = AuthService::requireUser($pdo, $cfg);
        $msgId = (int)$m[1];
        if (!MessageService::userCanAccess($pdo, (int)$user['id'], $msgId)) {
            JsonResponse::error('消息不存在', 404);
        }
        RateLimitService::assert($cfg, 'msg_reply_' . $user['id'], 30, 3600);
        $body = readJsonBody();
        $reply = MessageService::addReply(
            $pdo,
            $msgId,
            'user',
            (string)($body['body'] ?? ''),
            (int)$user['id'],
            null
        );
        $raw = MessageService::findRaw($pdo, $msgId);
        $targetUid = $raw && $raw['user_id'] !== null ? (int)$raw['user_id'] : (int)$user['id'];
        RealtimeHub::inboxUpdated($cfg, $targetUid, 'reply', [
            'message_id' => $msgId,
            'reply_id' => (int)$reply['id'],
            'title' => (string)($raw['title'] ?? '新回复'),
            'preview' => mb_substr((string)($body['body'] ?? ''), 0, 80),
            'sender_role' => 'user',
        ]);
        JsonResponse::send(['ok' => true, 'reply' => $reply]);
    }

    // 客服会话（用户侧）
    if ($uri === '/api/support/thread' && $method === 'GET') {
        $user = AuthService::requireUser($pdo, $cfg);
        $thread = SupportChatService::getOrCreateThread($pdo, (int)$user['id']);
        SupportChatService::markPeerRead($pdo, (int)$thread['id'], 'user');
        RealtimeHub::supportUpdated(
            $cfg,
            (int)$user['id'],
            (int)$thread['id'],
            'read',
            ['reader_role' => 'user', 'reader_user_id' => (int)$user['id']]
        );
        JsonResponse::send([
            'thread' => SupportChatService::getThread($pdo, (int)$thread['id']),
            'messages' => SupportChatService::listMessages($pdo, (int)$thread['id']),
            'unread' => SupportChatService::unreadForUser($pdo, (int)$user['id']),
        ]);
    }

    if ($uri === '/api/support/messages' && $method === 'POST') {
        $user = AuthService::requireUser($pdo, $cfg);
        RateLimitService::assert($cfg, 'support_msg_' . $user['id'], 60, 3600);
        $thread = SupportChatService::getOrCreateThread($pdo, (int)$user['id']);
        $body = readJsonBody();
        $text = trim((string)($body['body'] ?? ''));
        $msg = SupportChatService::postMessage(
            $pdo,
            (int)$thread['id'],
            'user',
            $text,
            (int)$user['id'],
            null
        );
        RealtimeHub::supportUpdated(
            $cfg,
            (int)$user['id'],
            (int)$thread['id'],
            'message',
            [
                'message_id' => (int)$msg['id'],
                'preview' => mb_substr($text, 0, 80),
                'sender_role' => 'user',
                'username' => (string)($user['username'] ?? ''),
            ]
        );
        // 系统推送：通知管理员设备（若已登记）；用户侧无自推
        JsonResponse::send(['ok' => true, 'message' => $msg]);
    }

    // ---------- 用户私聊 / 群聊 ----------
    if ($uri === '/api/chat/peers' && $method === 'GET') {
        $user = AuthService::requireUser($pdo, $cfg);
        JsonResponse::send(['peers' => ChatService::listPeers($pdo, (int)$user['id'])]);
    }

    if ($uri === '/api/chat/conversations' && $method === 'GET') {
        $user = AuthService::requireUser($pdo, $cfg);
        JsonResponse::send([
            'conversations' => ChatService::listForUser($pdo, (int)$user['id']),
            'unread' => ChatService::unreadCounts($pdo, (int)$user['id']),
        ]);
    }

    if ($uri === '/api/chat/dm' && $method === 'POST') {
        $user = AuthService::requireUser($pdo, $cfg);
        $body = readJsonBody();
        $conv = ChatService::getOrCreateDm($pdo, (int)$user['id'], (int)($body['peer_user_id'] ?? 0));
        if ($conv === null) {
            JsonResponse::error('无法创建私聊', 400);
        }
        JsonResponse::send(['conversation' => $conv]);
    }

    if ($uri === '/api/chat/groups' && $method === 'POST') {
        $user = AuthService::requireUser($pdo, $cfg);
        RateLimitService::assert($cfg, 'chat_group_' . $user['id'], 20, 3600);
        $body = readJsonBody();
        $memberIds = $body['member_ids'] ?? [];
        if (!is_array($memberIds)) {
            $memberIds = [];
        }
        $conv = ChatService::createGroup(
            $pdo,
            (int)$user['id'],
            (string)($body['title'] ?? ''),
            array_map('intval', $memberIds)
        );
        if ($conv === null) {
            JsonResponse::error('建群失败（需标题与至少一名成员）', 400);
        }
        $members = ChatService::memberUserIds($pdo, (int)$conv['id']);
        RealtimeHub::chatUpdated($cfg, (int)$conv['id'], $members, 'created', [
            'title' => $conv['title'],
        ]);
        JsonResponse::send(['conversation' => $conv]);
    }

    if (preg_match('#^/api/chat/groups/(\d+)/members$#', $uri, $m) && $method === 'POST') {
        $user = AuthService::requireUser($pdo, $cfg);
        $cid = (int)$m[1];
        $body = readJsonBody();
        $ids = $body['member_ids'] ?? [];
        if (!is_array($ids) || !ChatService::addMembers($pdo, $cid, (int)$user['id'], array_map('intval', $ids))) {
            JsonResponse::error('邀请失败', 400);
        }
        $members = ChatService::memberUserIds($pdo, $cid);
        RealtimeHub::chatUpdated($cfg, $cid, $members, 'members', []);
        JsonResponse::send(['ok' => true, 'conversation' => ChatService::getConversationForUser($pdo, $cid, (int)$user['id'])]);
    }

    if (preg_match('#^/api/chat/conversations/(\d+)/messages$#', $uri, $m) && $method === 'GET') {
        $user = AuthService::requireUser($pdo, $cfg);
        $cid = (int)$m[1];
        if (!ChatService::isMember($pdo, $cid, (int)$user['id'])) {
            JsonResponse::error('会话不存在', 404);
        }
        $before = isset($_GET['before_id']) ? (int)$_GET['before_id'] : null;
        JsonResponse::send([
            'messages' => ChatService::listMessages($pdo, $cid, 100, $before),
            'conversation' => ChatService::getConversationForUser($pdo, $cid, (int)$user['id']),
        ]);
    }

    if (preg_match('#^/api/chat/conversations/(\d+)/messages$#', $uri, $m) && $method === 'POST') {
        $user = AuthService::requireUser($pdo, $cfg);
        RateLimitService::assert($cfg, 'chat_msg_' . $user['id'], 120, 3600);
        $cid = (int)$m[1];
        $body = readJsonBody();
        $text = trim((string)($body['body'] ?? ''));
        $msg = ChatService::postMessage($pdo, $cid, (int)$user['id'], $text, (string)($body['msg_type'] ?? 'text'));
        if ($msg === null) {
            JsonResponse::error('发送失败', 400);
        }
        $members = ChatService::memberUserIds($pdo, $cid);
        RealtimeHub::chatUpdated($cfg, $cid, $members, 'message', [
            'message_id' => (int)$msg['id'],
            'preview' => mb_substr($text, 0, 80),
            'sender_user_id' => (int)$user['id'],
            'sender_username' => (string)($user['username'] ?? ''),
        ]);
        foreach ($members as $uid) {
            if ($uid === (int)$user['id']) {
                continue;
            }
            PushService::sendToUser(
                $pdo,
                $cfg,
                $uid,
                (string)($user['username'] ?? '新消息'),
                $text,
                [
                    'type' => 'chat',
                    'conversation_id' => (string)$cid,
                ]
            );
        }
        JsonResponse::send(['ok' => true, 'message' => $msg]);
    }

    if (preg_match('#^/api/chat/conversations/(\d+)/read$#', $uri, $m) && $method === 'POST') {
        $user = AuthService::requireUser($pdo, $cfg);
        $cid = (int)$m[1];
        if (!ChatService::markRead($pdo, $cid, (int)$user['id'])) {
            JsonResponse::error('会话不存在', 404);
        }
        JsonResponse::send(['ok' => true]);
    }

    // ---------- Admin Flutter / PC JSON API（JWT typ=admin）----------
    if ($uri === '/api/admin/login' && $method === 'POST') {
        RateLimitService::assert($cfg, 'admin_login', 20, 600);
        $body = readJsonBody();
        $username = (string)($body['username'] ?? '');
        $password = (string)($body['password'] ?? '');
        $result = AdminAuthService::verifyLogin($pdo, $username, $password);
        if (empty($result['ok']) || !isset($result['admin'])) {
            JsonResponse::error((string)($result['reason'] ?? '用户名或密码错误'), 401);
        }
        $admin = $result['admin'];
        JsonResponse::send([
            'access_token' => AdminAuthService::createToken($admin, $cfg),
            'admin' => AdminAuthService::publicAdmin($admin),
        ]);
    }

    if ($uri === '/api/admin/register' && $method === 'POST') {
        RateLimitService::assert($cfg, 'admin_register', 10, 3600);
        $body = readJsonBody();
        try {
            $created = AdminAuthService::registerPending(
                $pdo,
                (string)($body['username'] ?? ''),
                (string)($body['password'] ?? '')
            );
        } catch (InvalidArgumentException $e) {
            JsonResponse::error($e->getMessage(), 400);
        }
        JsonResponse::send([
            'ok' => true,
            'detail' => '已提交申请，请等待开发者审核',
            'admin' => $created,
        ]);
    }

    if (strpos($uri, '/api/admin/') === 0
        && $uri !== '/api/admin/login'
        && $uri !== '/api/admin/register'
    ) {
        $admin = AdminAuthService::requireAdminJwt($pdo, $cfg);
        $adminId = (int)$admin['id'];

        if ($uri === '/api/admin/me' && $method === 'GET') {
            JsonResponse::send(AdminAuthService::publicAdmin($admin));
        }

        if ($uri === '/api/admin/app/check' && ($method === 'GET' || $method === 'POST')) {
            $body = $method === 'POST' ? readJsonBody() : [];
            $ver = trim((string)($body['app_version'] ?? ($_GET['app_version'] ?? '')));
            if ($ver === '') {
                $ver = trim((string)($_SERVER['HTTP_X_APP_VERSION'] ?? '0.0.0'));
            }
            JsonResponse::send(AppControlService::adminAppCheck($pdo, $ver));
        }

        if (preg_match('#^/api/admin/users/(\d+)/messages$#', $uri, $m) && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'messages.send');
            $userId = (int)$m[1];
            if (AdminService::getUser($pdo, $userId) === null) {
                JsonResponse::error('用户不存在', 404);
            }
            $title = trim((string)($_POST['title'] ?? ''));
            $text = trim((string)($_POST['body'] ?? ''));
            $tripId = trim((string)($_POST['trip_id'] ?? ''));
            $tripTitle = trim((string)($_POST['trip_title'] ?? ''));
            // JSON fallback
            if ($title === '' && str_contains((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
                $body = readJsonBody();
                $title = trim((string)($body['title'] ?? ''));
                $text = trim((string)($body['body'] ?? ''));
                $tripId = trim((string)($body['trip_id'] ?? ''));
                $tripTitle = trim((string)($body['trip_title'] ?? ''));
            }
            if ($title === '' || $text === '') {
                JsonResponse::error('标题与内容不能为空', 400);
            }
            $meta = [
                'trip_id' => $tripId,
                'trip_title' => $tripTitle,
                'images' => [],
            ];
            $msgId = MessageService::create($pdo, $userId, $title, $text, 'ops.reconcile', null, $meta, $adminId);
            $images = MessageService::saveUploadedImages($cfg, $msgId);
            if ($images !== []) {
                $meta['images'] = $images;
                $pdo->prepare('UPDATE messages SET meta_json=? WHERE id=?')->execute([
                    json_encode($meta, JSON_UNESCAPED_UNICODE) ?: '{}',
                    $msgId,
                ]);
            }
            PushService::sendToUser($pdo, $cfg, $userId, $title, $text);
            RealtimeHub::inboxUpdated($cfg, $userId, 'created', [
                'message_id' => $msgId,
                'title' => $title,
                'preview' => mb_substr($text, 0, 80),
            ]);
            AppControlService::audit($pdo, $adminId, 'ADMIN_RECONCILE_MSG', 'user', (string)$userId, [
                'message_id' => $msgId,
                'trip_id' => $tripId,
            ]);
            JsonResponse::send(['ok' => true, 'message_id' => $msgId, 'images' => $images]);
        }

        if (preg_match('#^/api/admin/messages/(\d+)/images$#', $uri, $m) && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'messages.send');
            $msgId = (int)$m[1];
            $stmt = $pdo->prepare('SELECT id, meta_json FROM messages WHERE id=?');
            $stmt->execute([$msgId]);
            $row = $stmt->fetch();
            if (!$row) {
                JsonResponse::error('说明不存在', 404);
            }
            $meta = [];
            if (!empty($row['meta_json'])) {
                $decoded = json_decode((string)$row['meta_json'], true);
                if (is_array($decoded)) {
                    $meta = $decoded;
                }
            }
            $images = MessageService::saveUploadedImages($cfg, $msgId);
            $prev = isset($meta['images']) && is_array($meta['images']) ? $meta['images'] : [];
            $meta['images'] = array_values(array_merge($prev, $images));
            $pdo->prepare('UPDATE messages SET meta_json=? WHERE id=?')->execute([
                json_encode($meta, JSON_UNESCAPED_UNICODE) ?: '{}',
                $msgId,
            ]);
            JsonResponse::send(['ok' => true, 'message_id' => $msgId, 'images' => $meta['images']]);
        }

        if ($uri === '/api/admin/ws-status' && $method === 'GET') {
            AdminAuthService::requirePermission($admin, 'dashboard.read');
            JsonResponse::send(['websocket' => RealtimeHub::status($cfg)]);
        }

        if ($uri === '/api/admin/dashboard' && $method === 'GET') {
            AdminAuthService::requirePermission($admin, 'dashboard.read');
            $settings = AppControlService::settings($pdo);
            JsonResponse::send([
                'stats' => AdminService::stats($pdo, $cfg),
                'health' => AdminService::health($pdo, $cfg),
                'websocket' => RealtimeHub::status($cfg),
                'settings' => [
                    'app_status' => $settings['app_status'] ?? 'ACTIVE',
                    'min_version' => $settings['min_version'] ?? '',
                    'latest_version' => $settings['latest_version'] ?? '',
                    'force_update' => $settings['force_update'] ?? '0',
                    'apk_download_url' => $settings['apk_download_url'] ?? '',
                    'ios_download_url' => $settings['ios_download_url'] ?? '',
                    'update_release_notes' => $settings['update_release_notes'] ?? '',
                    'announcement' => $settings['announcement'] ?? '',
                    'maintenance_message' => $settings['maintenance_message'] ?? '',
                    'registration_enabled' => $settings['registration_enabled'] ?? '1',
                    'admin_latest_version' => $settings['admin_latest_version'] ?? '',
                    'admin_min_version' => $settings['admin_min_version'] ?? '',
                    'admin_force_update' => $settings['admin_force_update'] ?? '0',
                    'admin_apk_download_url' => $settings['admin_apk_download_url'] ?? '',
                    'admin_ios_download_url' => $settings['admin_ios_download_url'] ?? '',
                    'admin_linux_download_url' => $settings['admin_linux_download_url'] ?? '',
                    'admin_windows_download_url' => $settings['admin_windows_download_url'] ?? '',
                    'admin_update_release_notes' => $settings['admin_update_release_notes'] ?? '',
                ],
                'admin' => AdminAuthService::publicAdmin($admin),
            ]);
        }

        if ($uri === '/api/admin/settings' && $method === 'GET') {
            AdminAuthService::requirePermission($admin, 'dashboard.read');
            JsonResponse::send(['settings' => AppControlService::settings($pdo)]);
        }

        if ($uri === '/api/admin/settings' && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'control.write');
            $body = readJsonBody();
            $key = (string)($body['key'] ?? '');
            $value = (string)($body['value'] ?? '');
            AppControlService::setSetting($pdo, $key, $value, $adminId);
            JsonResponse::send(['ok' => true, 'key' => $key, 'value' => $value]);
        }

        if ($uri === '/api/admin/users' && $method === 'GET') {
            AdminAuthService::requirePermission($admin, 'users.read');
            JsonResponse::send(['users' => AdminService::listUsers($pdo, $cfg)]);
        }

        if ($uri === '/api/admin/pending-audits' && $method === 'GET') {
            AdminAuthService::requirePermission($admin, 'ledger.read');
            $items = AdminService::listPendingAudits($pdo);
            JsonResponse::send([
                'items' => $items,
                'count' => count($items),
            ]);
        }

        if ($uri === '/api/admin/edit-requests' && $method === 'GET') {
            AdminAuthService::requirePermission($admin, 'ledger.read');
            $items = AdminService::listEditRequests($pdo);
            JsonResponse::send([
                'items' => $items,
                'count' => count($items),
            ]);
        }

        if (preg_match('#^/api/admin/users/(\d+)/trips/([^/]+)/edit-request/(approve|reject)$#', $uri, $m)
            && $method === 'POST'
        ) {
            AdminAuthService::requirePermission($admin, 'ledger.write');
            $userId = (int)$m[1];
            $tripId = urldecode($m[2]);
            $approve = $m[3] === 'approve';
            if (AdminService::getUser($pdo, $userId) === null) {
                JsonResponse::error('用户不存在', 404);
            }
            $result = LedgerService::decideEditRequest($pdo, $userId, $tripId, $approve, $admin);
            AdminService::notifyLedgerNote($pdo, $cfg, $userId, $result);
            $title = $approve ? '修改申请已通过' : '修改申请已拒绝';
            $body = $approve
                ? ('「' . (string)($result['trip_title'] ?? '') . '」已解除对账锁定，请尽快修改后重新等待审阅。')
                : ('「' . (string)($result['trip_title'] ?? '') . '」的修改申请未通过，仍保持已对账不可改。');
            try {
                $msgId = MessageService::create(
                    $pdo,
                    $userId,
                    $title,
                    $body,
                    'ops.edit_request',
                    null,
                    [
                        'trip_id' => (string)($result['trip_id'] ?? ''),
                        'trip_title' => (string)($result['trip_title'] ?? ''),
                        'approved' => $approve,
                    ],
                    $adminId
                );
                PushService::sendToUser($pdo, $cfg, $userId, $title, $body);
                RealtimeHub::inboxUpdated($cfg, $userId, 'created', [
                    'message_id' => $msgId,
                    'title' => $title,
                    'preview' => mb_substr($body, 0, 80),
                ]);
            } catch (Throwable $e) {
                // 账本状态已改，通知失败不回滚
            }
            AppControlService::audit($pdo, $adminId, $approve ? 'EDIT_REQUEST_APPROVE' : 'EDIT_REQUEST_REJECT', 'user', (string)$userId, [
                'trip_id' => $tripId,
            ]);
            JsonResponse::send($result);
        }

        if (preg_match('#^/api/admin/users/(\d+)/extend$#', $uri, $m) && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'users.write');
            $body = readJsonBody();
            $days = max(1, (int)($body['days'] ?? 7));
            $msg = AdminService::extendTrial($pdo, (int)$m[1], $days);
            if ($msg === null) {
                JsonResponse::error('用户不存在', 404);
            }
            JsonResponse::send(['ok' => true, 'detail' => $msg]);
        }

        if (preg_match('#^/api/admin/users/(\d+)/convert$#', $uri, $m) && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'users.write');
            $msg = AdminService::convertPaid($pdo, (int)$m[1]);
            if ($msg === null) {
                JsonResponse::error('用户不存在', 404);
            }
            JsonResponse::send(['ok' => true, 'detail' => $msg]);
        }

        if (preg_match('#^/api/admin/users/(\d+)/kick$#', $uri, $m) && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'users.write');
            $stmt = $pdo->prepare('UPDATE users SET token_version=token_version+1 WHERE id=?');
            $stmt->execute([(int)$m[1]]);
            if ($stmt->rowCount() < 1) {
                JsonResponse::error('用户不存在', 404);
            }
            AppControlService::audit($pdo, $adminId, 'USER_KICK', 'user', $m[1], []);
            JsonResponse::send(['ok' => true, 'detail' => '已踢下线']);
        }

        if (preg_match('#^/api/admin/users/(\d+)/reset-password$#', $uri, $m) && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'users.write');
            $body = readJsonBody();
            $newPass = (string)($body['password'] ?? '');
            if (strlen($newPass) < 6) {
                JsonResponse::error('新密码至少 6 位', 400);
            }
            $name = AuthService::adminResetPassword($pdo, (int)$m[1], $newPass);
            if ($name === null) {
                JsonResponse::error('用户不存在', 404);
            }
            AppControlService::audit($pdo, $adminId, 'USER_PASSWORD_RESET', 'user', $m[1], []);
            JsonResponse::send(['ok' => true, 'detail' => "已重置 {$name} 的密码"]);
        }

        if (preg_match('#^/api/admin/users/(\d+)/enable$#', $uri, $m) && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'users.enable');
            $msg = AdminService::setUserEnabled($pdo, (int)$m[1], true);
            if ($msg === null) {
                JsonResponse::error('用户不存在', 404);
            }
            JsonResponse::send(['ok' => true, 'detail' => $msg]);
        }

        if (preg_match('#^/api/admin/users/(\d+)/disable$#', $uri, $m) && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'users.enable');
            $msg = AdminService::setUserEnabled($pdo, (int)$m[1], false);
            if ($msg === null) {
                JsonResponse::error('用户不存在', 404);
            }
            JsonResponse::send(['ok' => true, 'detail' => $msg]);
        }

        if (preg_match('#^/api/admin/users/(\d+)$#', $uri, $m) && $method === 'DELETE') {
            AdminAuthService::requirePermission($admin, 'users.delete');
            $name = AdminService::deleteUser($pdo, $cfg, (int)$m[1]);
            if ($name === null) {
                JsonResponse::error('用户不存在', 404);
            }
            JsonResponse::send(['ok' => true, 'detail' => "已删除 {$name}"]);
        }

        if ($uri === '/api/admin/push' && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'messages.send');
            $body = readJsonBody();
            $title = trim((string)($body['title'] ?? ''));
            $text = trim((string)($body['body'] ?? ''));
            $userId = (int)($body['user_id'] ?? 0);
            if ($title === '' || $text === '') {
                JsonResponse::error('标题与内容不能为空', 400);
            }
            if ($userId > 0) {
                $r = PushService::notifyUser($pdo, $cfg, $userId, $title, $text);
            } else {
                $r = PushService::broadcast($pdo, $cfg, $title, $text);
            }
            // 记录发送管理员（若刚插入的消息可回填）
            $lastId = (int)$pdo->lastInsertId();
            if ($lastId > 0) {
                $pdo->prepare('UPDATE messages SET admin_id=? WHERE id=? AND admin_id IS NULL')
                    ->execute([$adminId, $lastId]);
            }
            AppControlService::audit($pdo, $adminId, 'ADMIN_PUSH', 'message', (string)$userId, [
                'title' => $title,
            ]);
            JsonResponse::send(['ok' => true, 'sent' => $r['sent'] ?? 0]);
        }

        if ($uri === '/api/admin/messages' && $method === 'GET') {
            AdminAuthService::requirePermission($admin, 'messages.manage');
            $uid = isset($_GET['user_id']) ? (int)$_GET['user_id'] : null;
            JsonResponse::send([
                'messages' => MessageService::listForAdmin($pdo, 100, $uid > 0 ? $uid : null),
            ]);
        }

        if (preg_match('#^/api/admin/messages/(\d+)$#', $uri, $m) && $method === 'GET') {
            AdminAuthService::requirePermission($admin, 'messages.manage');
            $msgId = (int)$m[1];
            $raw = MessageService::findRaw($pdo, $msgId);
            if ($raw === null) {
                JsonResponse::error('消息不存在', 404);
            }
            JsonResponse::send([
                'message' => [
                    'id' => (int)$raw['id'],
                    'user_id' => $raw['user_id'] !== null ? (int)$raw['user_id'] : null,
                    'title' => $raw['title'],
                    'body' => $raw['body'],
                    'type' => $raw['type'],
                    'created_at' => (int)$raw['created_at'],
                    'admin_id' => $raw['admin_id'] !== null ? (int)$raw['admin_id'] : null,
                ],
                'replies' => MessageService::listReplies($pdo, $msgId),
                'reads' => MessageService::readReceipts($pdo, $msgId),
            ]);
        }

        if (preg_match('#^/api/admin/messages/(\d+)$#', $uri, $m) && $method === 'DELETE') {
            AdminAuthService::requirePermission($admin, 'messages.manage');
            $msgId = (int)$m[1];
            $raw = MessageService::findRaw($pdo, $msgId);
            if ($raw === null || !MessageService::forceDelete($pdo, $cfg, $msgId)) {
                JsonResponse::error('消息不存在', 404);
            }
            $uid = $raw['user_id'] !== null ? (int)$raw['user_id'] : null;
            RealtimeHub::inboxUpdated($cfg, $uid, 'deleted', ['message_id' => $msgId]);
            AppControlService::audit($pdo, $adminId, 'MESSAGE_FORCE_DELETE', 'message', (string)$msgId, []);
            JsonResponse::send(['ok' => true]);
        }

        if (preg_match('#^/api/admin/messages/(\d+)/replies$#', $uri, $m) && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'messages.manage');
            $msgId = (int)$m[1];
            $raw = MessageService::findRaw($pdo, $msgId);
            if ($raw === null) {
                JsonResponse::error('消息不存在', 404);
            }
            $body = readJsonBody();
            $reply = MessageService::addReply(
                $pdo,
                $msgId,
                'admin',
                (string)($body['body'] ?? ''),
                null,
                $adminId
            );
            $uid = $raw['user_id'] !== null ? (int)$raw['user_id'] : null;
            RealtimeHub::inboxUpdated($cfg, $uid, 'reply', [
                'message_id' => $msgId,
                'reply_id' => (int)$reply['id'],
                'title' => (string)($raw['title'] ?? '管理员回复'),
                'preview' => mb_substr((string)($body['body'] ?? ''), 0, 80),
                'sender_role' => 'admin',
            ]);
            JsonResponse::send(['ok' => true, 'reply' => $reply]);
        }

        if ($uri === '/api/admin/support/threads' && $method === 'GET') {
            AdminAuthService::requirePermission($admin, 'messages.support');
            JsonResponse::send(['threads' => SupportChatService::listThreadsForAdmin($pdo)]);
        }

        if (preg_match('#^/api/admin/support/threads/(\d+)$#', $uri, $m) && $method === 'GET') {
            AdminAuthService::requirePermission($admin, 'messages.support');
            $tid = (int)$m[1];
            $thread = SupportChatService::getThread($pdo, $tid);
            if ($thread === null) {
                JsonResponse::error('会话不存在', 404);
            }
            if (!SupportChatService::adminCanAccess($pdo, $admin, $tid)) {
                JsonResponse::error('无权查看该会话', 403);
            }
            SupportChatService::markPeerRead($pdo, $tid, 'admin');
            RealtimeHub::supportUpdated(
                $cfg,
                (int)$thread['user_id'],
                $tid,
                'read',
                ['reader_role' => 'admin', 'reader_admin_id' => $adminId]
            );
            JsonResponse::send([
                'thread' => SupportChatService::getThread($pdo, $tid),
                'messages' => SupportChatService::listMessages($pdo, $tid),
            ]);
        }

        if (preg_match('#^/api/admin/support/threads/(\d+)/messages$#', $uri, $m) && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'messages.support');
            $tid = (int)$m[1];
            $thread = SupportChatService::getThread($pdo, $tid);
            if ($thread === null) {
                JsonResponse::error('会话不存在', 404);
            }
            if (!SupportChatService::adminCanAccess($pdo, $admin, $tid)) {
                JsonResponse::error('无权回复该会话', 403);
            }
            $body = readJsonBody();
            $text = trim((string)($body['body'] ?? ''));
            $msg = SupportChatService::postMessage(
                $pdo,
                $tid,
                'admin',
                $text,
                null,
                $adminId
            );
            RealtimeHub::supportUpdated(
                $cfg,
                (int)$thread['user_id'],
                $tid,
                'message',
                [
                    'message_id' => (int)$msg['id'],
                    'preview' => mb_substr($text, 0, 80),
                    'sender_role' => 'admin',
                ]
            );
            PushService::sendToUser(
                $pdo,
                $cfg,
                (int)$thread['user_id'],
                '开发者回复',
                $text,
                ['type' => 'support']
            );
            JsonResponse::send(['ok' => true, 'message' => $msg]);
        }

        if (preg_match('#^/api/admin/support/threads/(\d+)$#', $uri, $m) && $method === 'DELETE') {
            AdminAuthService::requirePermission($admin, 'messages.support');
            $tid = (int)$m[1];
            $thread = SupportChatService::getThread($pdo, $tid);
            if ($thread === null || !SupportChatService::forceDeleteThread($pdo, $tid)) {
                JsonResponse::error('会话不存在', 404);
            }
            RealtimeHub::supportUpdated(
                $cfg,
                (int)$thread['user_id'],
                $tid,
                'deleted'
            );
            AppControlService::audit($pdo, $adminId, 'SUPPORT_THREAD_DELETE', 'support_thread', (string)$tid, []);
            JsonResponse::send(['ok' => true]);
        }

        if (preg_match('#^/api/admin/support/messages/(\d+)$#', $uri, $m) && $method === 'DELETE') {
            AdminAuthService::requirePermission($admin, 'messages.support');
            $mid = (int)$m[1];
            if (!SupportChatService::forceDeleteMessage($pdo, $mid)) {
                JsonResponse::error('消息不存在', 404);
            }
            RealtimeHub::publish($cfg, [['role' => 'admin']], [
                'type' => 'support',
                'event' => 'message_deleted',
                'message_id' => $mid,
            ]);
            JsonResponse::send(['ok' => true]);
        }

        if ($uri === '/api/admin/chat/conversations' && $method === 'GET') {
            AdminAuthService::requirePermission($admin, 'messages.chat_moderate');
            JsonResponse::send(['conversations' => ChatService::listForAdmin($pdo)]);
        }

        if (preg_match('#^/api/admin/chat/conversations/(\d+)$#', $uri, $m) && $method === 'GET') {
            AdminAuthService::requirePermission($admin, 'messages.chat_moderate');
            $cid = (int)$m[1];
            $raw = ChatService::rawConversation($pdo, $cid);
            if ($raw === null) {
                JsonResponse::error('会话不存在', 404);
            }
            JsonResponse::send([
                'conversation' => ChatService::publicConversation($pdo, $raw, null),
                'messages' => ChatService::listMessages($pdo, $cid, 200),
            ]);
        }

        if (preg_match('#^/api/admin/chat/conversations/(\d+)$#', $uri, $m) && $method === 'DELETE') {
            AdminAuthService::requirePermission($admin, 'messages.chat_moderate');
            $cid = (int)$m[1];
            $members = ChatService::memberUserIds($pdo, $cid);
            if (!ChatService::dissolve($pdo, $cid)) {
                JsonResponse::error('会话不存在', 404);
            }
            RealtimeHub::chatUpdated($cfg, $cid, $members, 'deleted', []);
            AppControlService::audit($pdo, $adminId, 'CHAT_DISSOLVE', 'chat', (string)$cid, []);
            JsonResponse::send(['ok' => true]);
        }

        if (preg_match('#^/api/admin/chat/messages/(\d+)$#', $uri, $m) && $method === 'DELETE') {
            AdminAuthService::requirePermission($admin, 'messages.chat_moderate');
            $mid = (int)$m[1];
            $stmt = $pdo->prepare('SELECT conversation_id FROM chat_messages WHERE id=?');
            $stmt->execute([$mid]);
            $cid = (int)($stmt->fetchColumn() ?: 0);
            if ($cid <= 0 || !ChatService::forceDeleteMessage($pdo, $mid)) {
                JsonResponse::error('消息不存在', 404);
            }
            $members = ChatService::memberUserIds($pdo, $cid);
            RealtimeHub::chatUpdated($cfg, $cid, $members, 'message_deleted', ['message_id' => $mid]);
            JsonResponse::send(['ok' => true]);
        }

        // JWT → 网页 Session：管理端打开与后台相同的账本编辑器
        if ($uri === '/api/admin/web-ticket' && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'users.read');
            $body = readJsonBody();
            $redirect = AdminAuthService::sanitizeAdminRedirect(
                (string)($body['redirect'] ?? '/admin/dashboard')
            );
            if (str_contains($redirect, '/ledger')) {
                AdminAuthService::requirePermission($admin, 'ledger.read');
            }
            $ticket = AdminAuthService::createWebTicket($pdo, $adminId, $redirect);
            $path = '/admin/sso?ticket=' . rawurlencode($ticket);
            JsonResponse::send([
                'ok' => true,
                'ticket' => $ticket,
                'path' => $path,
                'redirect' => $redirect,
            ]);
        }

        if ($uri === '/api/admin/operators' && $method === 'GET') {
            if (!AdminAuthService::can($admin, 'admins.manage')
                && !AdminAuthService::can($admin, 'operators.manage')
            ) {
                JsonResponse::error('权限不足', 403);
            }
            JsonResponse::send([
                'admins' => AdminAuthService::listAdmins($pdo, $admin),
                'pending' => AdminAuthService::can($admin, 'admins.manage')
                    ? AdminAuthService::listPending($pdo)
                    : [],
            ]);
        }

        if ($uri === '/api/admin/operators' && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'admins.manage');
            $body = readJsonBody();
            $role = (string)($body['role'] ?? AdminAuthService::ROLE_OPERATOR);
            try {
                $created = AdminAuthService::createOperator(
                    $pdo,
                    (string)($body['username'] ?? ''),
                    (string)($body['password'] ?? ''),
                    $adminId,
                    $role
                );
            } catch (InvalidArgumentException $e) {
                JsonResponse::error($e->getMessage(), 400);
            }
            JsonResponse::send(['admin' => $created]);
        }

        if (preg_match('#^/api/admin/operators/(\d+)/approve$#', $uri, $m) && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'admins.manage');
            $body = readJsonBody();
            try {
                $approved = AdminAuthService::approveAdmin(
                    $pdo,
                    (int)$m[1],
                    (string)($body['role'] ?? AdminAuthService::ROLE_OPERATOR),
                    $adminId
                );
            } catch (InvalidArgumentException $e) {
                JsonResponse::error($e->getMessage(), 400);
            }
            JsonResponse::send(['ok' => true, 'admin' => $approved]);
        }

        if (preg_match('#^/api/admin/operators/(\d+)/reject$#', $uri, $m) && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'admins.manage');
            try {
                if (!AdminAuthService::rejectAdmin($pdo, (int)$m[1], $adminId)) {
                    JsonResponse::error('管理员不存在', 404);
                }
            } catch (InvalidArgumentException $e) {
                JsonResponse::error($e->getMessage(), 400);
            }
            JsonResponse::send(['ok' => true]);
        }

        if (preg_match('#^/api/admin/operators/(\d+)/enable$#', $uri, $m) && $method === 'POST') {
            if (!AdminAuthService::can($admin, 'admins.manage')
                && !AdminAuthService::can($admin, 'operators.manage')
            ) {
                JsonResponse::error('权限不足', 403);
            }
            try {
                if (!AdminAuthService::setEnabled($pdo, (int)$m[1], true, $admin)) {
                    JsonResponse::error('管理员不存在', 404);
                }
            } catch (InvalidArgumentException $e) {
                JsonResponse::error($e->getMessage(), 400);
            }
            JsonResponse::send(['ok' => true]);
        }

        if (preg_match('#^/api/admin/operators/(\d+)/disable$#', $uri, $m) && $method === 'POST') {
            if (!AdminAuthService::can($admin, 'admins.manage')
                && !AdminAuthService::can($admin, 'operators.manage')
            ) {
                JsonResponse::error('权限不足', 403);
            }
            try {
                if (!AdminAuthService::setEnabled($pdo, (int)$m[1], false, $admin)) {
                    JsonResponse::error('管理员不存在', 404);
                }
            } catch (InvalidArgumentException $e) {
                JsonResponse::error($e->getMessage(), 400);
            }
            JsonResponse::send(['ok' => true]);
        }

        if (preg_match('#^/api/admin/operators/(\d+)/reset-password$#', $uri, $m) && $method === 'POST') {
            if (!AdminAuthService::can($admin, 'admins.manage')
                && !AdminAuthService::can($admin, 'operators.manage')
            ) {
                JsonResponse::error('权限不足', 403);
            }
            $body = readJsonBody();
            try {
                if (!AdminAuthService::resetPassword($pdo, (int)$m[1], (string)($body['password'] ?? ''), $admin)) {
                    JsonResponse::error('管理员不存在', 404);
                }
            } catch (InvalidArgumentException $e) {
                JsonResponse::error($e->getMessage(), 400);
            }
            JsonResponse::send(['ok' => true]);
        }

        if (preg_match('#^/api/admin/operators/(\d+)$#', $uri, $m) && $method === 'DELETE') {
            if (!AdminAuthService::can($admin, 'admins.manage')
                && !AdminAuthService::can($admin, 'operators.manage')
            ) {
                JsonResponse::error('权限不足', 403);
            }
            try {
                if (!AdminAuthService::deleteAdmin($pdo, (int)$m[1], $admin)) {
                    JsonResponse::error('管理员不存在', 404);
                }
            } catch (InvalidArgumentException $e) {
                JsonResponse::error($e->getMessage(), 400);
            }
            JsonResponse::send(['ok' => true, 'detail' => '已删除账号']);
        }

        if (preg_match('#^/api/admin/users/(\d+)/ledger$#', $uri, $m)) {
            $userId = (int)$m[1];
            if ($method === 'GET') {
                AdminAuthService::requirePermission($admin, 'ledger.read');
                $ledger = AdminService::getUserLedger($pdo, $userId);
                if ($ledger === null) {
                    JsonResponse::error('用户不存在', 404);
                }
                JsonResponse::send($ledger);
            }
            if ($method === 'PUT' || $method === 'POST') {
                AdminAuthService::requirePermission($admin, 'ledger.write');
                $result = AdminService::putUserLedger($pdo, $userId, readJsonBody(), $admin);
                if ($result === null) {
                    JsonResponse::error('用户不存在', 404);
                }
                AdminService::notifyLedgerNote($pdo, $cfg, $userId, $result);
                AppControlService::audit($pdo, $adminId, 'ADMIN_LEDGER_PUT', 'user', (string)$userId, [
                    'message_id' => $result['message_id'] ?? null,
                ]);
                JsonResponse::send($result);
            }
        }

        if (preg_match('#^/api/admin/users/(\d+)/attachments$#', $uri, $m) && $method === 'GET') {
            AdminAuthService::requirePermission($admin, 'ledger.read');
            $userId = (int)$m[1];
            if (AdminService::getUser($pdo, $userId) === null) {
                JsonResponse::error('用户不存在', 404);
            }
            JsonResponse::send(AttachmentService::list($cfg, $userId));
        }

        if (preg_match('#^/api/admin/users/(\d+)/attachments/([^/]+)$#', $uri, $m)) {
            $userId = (int)$m[1];
            $filename = urldecode($m[2]);
            if ($method === 'GET') {
                AdminAuthService::requirePermission($admin, 'ledger.read');
                if (AdminService::getUser($pdo, $userId) === null) {
                    JsonResponse::error('用户不存在', 404);
                }
                AttachmentService::download($cfg, $userId, $filename);
            }
            if ($method === 'POST') {
                AdminAuthService::requirePermission($admin, 'ledger.write');
                if (AdminService::getUser($pdo, $userId) === null) {
                    JsonResponse::error('用户不存在', 404);
                }
                JsonResponse::send(AttachmentService::upload($cfg, $userId, $filename));
            }
        }

        if (preg_match('#^/api/admin/users/(\d+)/devices$#', $uri, $m) && $method === 'GET') {
            AdminAuthService::requirePermission($admin, 'users.read');
            JsonResponse::send(['devices' => AppControlService::listDevices($pdo, (int)$m[1])]);
        }

        if (preg_match('#^/api/admin/users/(\d+)/devices/([^/]+)/revoke$#', $uri, $m) && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'devices.write');
            $ok = AppControlService::setDeviceStatus($pdo, (int)$m[1], urldecode($m[2]), 'REVOKED', $adminId);
            if (!$ok) {
                JsonResponse::error('设备不存在', 404);
            }
            JsonResponse::send(['ok' => true, 'detail' => '已吊销设备']);
        }

        if (preg_match('#^/api/admin/users/(\d+)/snapshots$#', $uri, $m) && $method === 'GET') {
            AdminAuthService::requirePermission($admin, 'ledger.read');
            JsonResponse::send(['snapshots' => SnapshotService::list($pdo, (int)$m[1])]);
        }

        if (preg_match('#^/api/admin/users/(\d+)/snapshots/(\d+)/restore$#', $uri, $m) && $method === 'POST') {
            AdminAuthService::requirePermission($admin, 'snapshots.restore');
            $result = SnapshotService::restore($pdo, (int)$m[1], (int)$m[2]);
            if ($result === null) {
                JsonResponse::error('快照不存在', 404);
            }
            AppControlService::audit($pdo, $adminId, 'SNAPSHOT_RESTORE', 'user', $m[1], ['snapshot_id' => (int)$m[2]]);
            try {
                RealtimeHub::ledgerUpdated($cfg, (int)$m[1], 'restored', [
                    'revision' => (int)($result['revision'] ?? 0),
                ]);
            } catch (Throwable $e) {
                // ignore
            }
            JsonResponse::send($result);
        }

        if ($uri === '/api/admin/audits' && $method === 'GET') {
            AdminAuthService::requirePermission($admin, 'dashboard.read');
            $limit = max(1, min(100, (int)($_GET['limit'] ?? 30)));
            JsonResponse::send(['audits' => AppControlService::recentAudits($pdo, $limit)]);
        }

        JsonResponse::error('Not Found', 404);
    }

    JsonResponse::error('Not Found', 404);
}

// ---------- 管理后台 API（Session 鉴权）----------
if (strpos($uri, '/admin/api/') === 0) {
    AdminService::requireLoginJson();
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);

    if (preg_match('#^/admin/api/users/(\d+)/ledger$#', $uri, $m)) {
        $userId = (int)$m[1];
        if ($method === 'GET') {
            AdminAuthService::requirePermission($sessionAdmin, 'ledger.read');
            $ledger = AdminService::getUserLedger($pdo, $userId);
            if ($ledger === null) {
                JsonResponse::error('用户不存在', 404);
            }
            JsonResponse::send($ledger);
        }
        if ($method === 'PUT' || $method === 'POST') {
            AdminAuthService::requirePermission($sessionAdmin, 'ledger.write');
            $result = AdminService::putUserLedger($pdo, $userId, readJsonBody(), $sessionAdmin);
            if ($result === null) {
                JsonResponse::error('用户不存在', 404);
            }
            AdminService::notifyLedgerNote($pdo, $cfg, $userId, $result);
            JsonResponse::send($result);
        }
    }

    if (preg_match('#^/admin/api/users/(\d+)/attachments$#', $uri, $m) && $method === 'GET') {
        AdminAuthService::requirePermission($sessionAdmin, 'ledger.read');
        $userId = (int)$m[1];
        if (AdminService::getUser($pdo, $userId) === null) {
            JsonResponse::error('用户不存在', 404);
        }
        JsonResponse::send(AttachmentService::list($cfg, $userId));
    }

    if (preg_match('#^/admin/api/users/(\d+)/attachments/([^/]+)$#', $uri, $m)) {
        $userId = (int)$m[1];
        $filename = urldecode($m[2]);
        if ($method === 'GET') {
            AdminAuthService::requirePermission($sessionAdmin, 'ledger.read');
            $user = AdminService::getUser($pdo, $userId);
            if ($user === null) {
                JsonResponse::error('用户不存在', 404);
            }
            AttachmentService::download($cfg, $userId, $filename);
        }
        if ($method === 'POST') {
            AdminAuthService::requirePermission($sessionAdmin, 'ledger.write');
            $user = AdminService::getUser($pdo, $userId);
            if ($user === null) {
                JsonResponse::error('用户不存在', 404);
            }
            JsonResponse::send(AttachmentService::upload($cfg, $userId, $filename));
        }
    }

    if (preg_match('#^/admin/api/users/(\d+)/snapshots$#', $uri, $m) && $method === 'GET') {
        AdminAuthService::requirePermission($sessionAdmin, 'ledger.read');
        JsonResponse::send(['snapshots' => SnapshotService::list($pdo, (int)$m[1])]);
    }

    if (preg_match('#^/admin/api/users/(\d+)/snapshots/(\d+)/restore$#', $uri, $m) && $method === 'POST') {
        AdminAuthService::requirePermission($sessionAdmin, 'snapshots.restore');
        $result = SnapshotService::restore($pdo, (int)$m[1], (int)$m[2]);
        if ($result === null) {
            JsonResponse::error('快照不存在', 404);
        }
        JsonResponse::send($result);
    }

    if (preg_match('#^/admin/api/users/(\d+)/devices$#', $uri, $m) && $method === 'GET') {
        AdminAuthService::requirePermission($sessionAdmin, 'users.read');
        JsonResponse::send(['devices' => AppControlService::listDevices($pdo, (int)$m[1])]);
    }

    if (preg_match('#^/admin/api/users/(\d+)/trips/([^/]+)/edit-request/(approve|reject)$#', $uri, $m)
        && $method === 'POST'
    ) {
        AdminAuthService::requirePermission($sessionAdmin, 'ledger.write');
        $userId = (int)$m[1];
        $tripId = urldecode($m[2]);
        $approve = $m[3] === 'approve';
        $adminId = (int)($sessionAdmin['id'] ?? 0);
        if (AdminService::getUser($pdo, $userId) === null) {
            JsonResponse::error('用户不存在', 404);
        }
        $result = LedgerService::decideEditRequest($pdo, $userId, $tripId, $approve, $sessionAdmin);
        AdminService::notifyLedgerNote($pdo, $cfg, $userId, $result);
        $title = $approve ? '修改申请已通过' : '修改申请已拒绝';
        $body = $approve
            ? ('「' . (string)($result['trip_title'] ?? '') . '」已解除对账锁定，请尽快修改后重新等待审阅。')
            : ('「' . (string)($result['trip_title'] ?? '') . '」的修改申请未通过，仍保持已对账不可改。');
        try {
            $msgId = MessageService::create(
                $pdo,
                $userId,
                $title,
                $body,
                'ops.edit_request',
                null,
                [
                    'trip_id' => (string)($result['trip_id'] ?? ''),
                    'trip_title' => (string)($result['trip_title'] ?? ''),
                    'approved' => $approve,
                ],
                $adminId
            );
            PushService::sendToUser($pdo, $cfg, $userId, $title, $body);
            RealtimeHub::inboxUpdated($cfg, $userId, 'created', [
                'message_id' => $msgId,
                'title' => $title,
                'preview' => mb_substr($body, 0, 80),
            ]);
        } catch (Throwable $e) {
            // 账本状态已改，通知失败不回滚
        }
        AppControlService::audit($pdo, $adminId, $approve ? 'EDIT_REQUEST_APPROVE' : 'EDIT_REQUEST_REJECT', 'user', (string)$userId, [
            'trip_id' => $tripId,
        ]);
        JsonResponse::send($result);
    }

    JsonResponse::error('Not Found', 404);
}

// ---------- 管理后台页面 ----------
if ($uri === '/' || $uri === '/admin') {
    if (AdminService::isLoggedIn()) {
        header('Location: /admin/dashboard');
    } else {
        header('Location: /admin/login');
    }
    exit;
}

// 管理端 App 一次性票据换 Web Session，再跳转到完整账本/后台页
if ($uri === '/admin/sso' && $method === 'GET') {
    $ticket = (string)($_GET['ticket'] ?? '');
    $consumed = AdminAuthService::consumeWebTicket($pdo, $ticket);
    if ($consumed === null) {
        http_response_code(400);
        echo '登录票据无效或已过期，请在管理端重新打开。';
        exit;
    }
    AdminAuthService::loginSession($consumed['admin']);
    header('Location: ' . $consumed['redirect']);
    exit;
}

if ($uri === '/admin/login' && $method === 'GET') {
    $err = '';
    if (isset($_GET['error'])) {
        $err = match ((string)$_GET['error']) {
            'pending' => '账号待开发者审核，通过前无法登录',
            'rejected' => '注册申请已被拒绝',
            'disabled' => '账号已禁用',
            default => '用户名或密码错误',
        };
    }
    render('admin_login.php', [
        'error' => $err,
        'message' => (string)($_GET['msg'] ?? ''),
        'default_username' => (string)($cfg['admin_username'] ?? 'liner0211'),
    ]);
}

if ($uri === '/admin/register' && $method === 'POST') {
    try {
        AdminAuthService::registerPending(
            $pdo,
            (string)($_POST['username'] ?? ''),
            (string)($_POST['password'] ?? '')
        );
        header('Location: /admin/login?msg=' . urlencode('已提交申请，请等待开发者审核'));
    } catch (InvalidArgumentException $e) {
        header('Location: /admin/login?error=1&msg=' . urlencode($e->getMessage()));
    } catch (Throwable $e) {
        header('Location: /admin/login?error=1');
    }
    exit;
}

if ($uri === '/admin/login' && $method === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    if ($username === '') {
        $username = (string)($cfg['admin_username'] ?? 'liner0211');
    }
    if (!AdminService::loginWithCredentials($username, $password, $cfg, $pdo)) {
        header('Location: /admin/login?error=1');
        exit;
    }
    header('Location: /admin/dashboard');
    exit;
}

if ($uri === '/admin/logout') {
    AdminService::logout();
    header('Location: /admin/login');
    exit;
}

if ($uri === '/admin/dashboard' && $method === 'GET') {
    AdminService::requireLogin();
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    $settings = AppControlService::settings($pdo);
    $wsToken = $sessionAdmin ? AdminAuthService::createToken($sessionAdmin, $cfg) : '';
    render('admin_dashboard.php', [
        'stats' => AdminService::stats($pdo, $cfg),
        'users' => AdminService::listUsers($pdo, $cfg),
        'registration_enabled' => SettingsService::isRegistrationEnabled($pdo),
        'settings' => $settings,
        'audits' => AppControlService::recentAudits($pdo, 30),
        'health' => AdminService::health($pdo, $cfg),
        'websocket' => RealtimeHub::status($cfg),
        'ws_token' => $wsToken,
        'csrf' => AdminService::csrfToken(),
        'message' => (string)($_GET['msg'] ?? ''),
        'admin' => $sessionAdmin ? AdminAuthService::publicAdmin($sessionAdmin) : null,
        'admins' => ($sessionAdmin
            && (AdminAuthService::can($sessionAdmin, 'admins.manage')
                || AdminAuthService::can($sessionAdmin, 'operators.manage')))
            ? AdminAuthService::listAdmins($pdo, $sessionAdmin)
            : [],
        'pending_admins' => ($sessionAdmin && AdminAuthService::can($sessionAdmin, 'admins.manage'))
            ? AdminAuthService::listPending($pdo)
            : [],
    ]);
}

if ($uri === '/admin/settings' && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (!AdminAuthService::can($sessionAdmin, 'control.write')) {
        header('Location: /admin/dashboard?msg=' . urlencode('权限不足：无法修改控制面'));
        exit;
    }
    $key = (string)($_POST['key'] ?? '');
    $value = (string)($_POST['value'] ?? '');
    try {
        AppControlService::setSetting($pdo, $key, $value, $sessionAdmin ? (int)$sessionAdmin['id'] : null);
        $msg = '已更新设置 ' . $key;
    } catch (Throwable $e) {
        $msg = '设置失败';
    }
    header('Location: /admin/dashboard?msg=' . urlencode($msg));
    exit;
}

if ($uri === '/admin/settings/registration' && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (!AdminAuthService::can($sessionAdmin, 'control.write')) {
        header('Location: /admin/dashboard?msg=' . urlencode('权限不足'));
        exit;
    }
    $enabled = isset($_POST['enabled']) && (string)$_POST['enabled'] === '1';
    SettingsService::setRegistrationEnabled($pdo, $enabled);
    AppControlService::audit($pdo, $sessionAdmin ? (int)$sessionAdmin['id'] : null, 'REGISTRATION_TOGGLE', 'app_settings', 'registration_enabled', [
        'enabled' => $enabled,
    ]);
    $msg = $enabled ? '已开放用户注册' : '已关闭用户注册';
    header('Location: /admin/dashboard?msg=' . urlencode($msg));
    exit;
}

if ($uri === '/admin/push' && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (!AdminAuthService::can($sessionAdmin, 'messages.send')) {
        header('Location: /admin/dashboard?msg=' . urlencode('权限不足'));
        exit;
    }
    $title = trim((string)($_POST['title'] ?? ''));
    $body = trim((string)($_POST['body'] ?? ''));
    $userId = (int)($_POST['user_id'] ?? 0);
    if ($title === '' || $body === '') {
        header('Location: /admin/dashboard?msg=' . urlencode('标题与内容不能为空'));
        exit;
    }
    if ($userId > 0) {
        $r = PushService::notifyUser($pdo, $cfg, $userId, $title, $body);
        $msg = "已通知用户 #{$userId}（推送成功 {$r['sent']}）";
    } else {
        $r = PushService::broadcast($pdo, $cfg, $title, $body);
        $msg = "已广播（推送成功 {$r['sent']}，站内信已写入）";
    }
    header('Location: /admin/dashboard?msg=' . urlencode($msg));
    exit;
}

if (preg_match('#^/admin/users/(\d+)/reset-password$#', $uri, $m) && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $newPass = trim((string)($_POST['new_password'] ?? ''));
    if (strlen($newPass) < 6) {
        header('Location: /admin/dashboard?msg=' . urlencode('新密码至少 6 位'));
        exit;
    }
    $name = AuthService::adminResetPassword($pdo, (int)$m[1], $newPass);
    $msg = $name ? "已重置 {$name} 的密码（需重新登录）" : '用户不存在';
    header('Location: /admin/dashboard?msg=' . urlencode($msg));
    exit;
}

if (preg_match('#^/admin/users/(\d+)/enable$#', $uri, $m) && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (!AdminAuthService::can($sessionAdmin, 'users.enable')) {
        header('Location: /admin/dashboard?msg=' . urlencode('权限不足'));
        exit;
    }
    $msg = AdminService::setUserEnabled($pdo, (int)$m[1], true) ?? '用户不存在';
    header('Location: /admin/dashboard?msg=' . urlencode($msg));
    exit;
}

if (preg_match('#^/admin/users/(\d+)/disable$#', $uri, $m) && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (!AdminAuthService::can($sessionAdmin, 'users.enable')) {
        header('Location: /admin/dashboard?msg=' . urlencode('权限不足'));
        exit;
    }
    $msg = AdminService::setUserEnabled($pdo, (int)$m[1], false) ?? '用户不存在';
    header('Location: /admin/dashboard?msg=' . urlencode($msg));
    exit;
}

if (preg_match('#^/admin/users/(\d+)/extend$#', $uri, $m) && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $days = max(1, (int)($_POST['days'] ?? 14));
    $msg = AdminService::extendTrial($pdo, (int)$m[1], $days) ?? '用户不存在';
    header('Location: /admin/dashboard?msg=' . urlencode($msg));
    exit;
}

if (preg_match('#^/admin/users/(\d+)/convert$#', $uri, $m) && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $msg = AdminService::convertPaid($pdo, (int)$m[1]) ?? '用户不存在';
    header('Location: /admin/dashboard?msg=' . urlencode($msg));
    exit;
}

if (preg_match('#^/admin/users/(\d+)/kick$#', $uri, $m) && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $pdo->prepare('UPDATE users SET token_version=token_version+1 WHERE id=?')->execute([(int)$m[1]]);
    AppControlService::audit($pdo, null, 'USER_KICK', 'user', $m[1], []);
    header('Location: /admin/dashboard?msg=' . urlencode('已踢下线（令牌失效）'));
    exit;
}

if (preg_match('#^/admin/users/(\d+)/devices/([^/]+)/revoke$#', $uri, $m) && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (!AdminAuthService::can($sessionAdmin, 'devices.write')) {
        header('Location: /admin/users/' . (int)$m[1] . '/ops?msg=' . urlencode('权限不足：仅开发者可吊销设备'));
        exit;
    }
    $ok = AppControlService::setDeviceStatus($pdo, (int)$m[1], urldecode($m[2]), 'REVOKED', $sessionAdmin ? (int)$sessionAdmin['id'] : null);
    $msg = $ok ? '已吊销设备' : '设备不存在';
    header('Location: /admin/users/' . (int)$m[1] . '/ops?msg=' . urlencode($msg));
    exit;
}

if (preg_match('#^/admin/users/(\d+)/delete$#', $uri, $m) && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (!AdminAuthService::can($sessionAdmin, 'users.delete')) {
        header('Location: /admin/dashboard?msg=' . urlencode('权限不足：无法删除用户'));
        exit;
    }
    $name = AdminService::deleteUser($pdo, $cfg, (int)$m[1]);
    $msg = $name ? '已删除用户 ' . $name : '用户不存在';
    header('Location: /admin/dashboard?msg=' . urlencode($msg));
    exit;
}

if ($uri === '/admin/operators/create' && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (!AdminAuthService::can($sessionAdmin, 'admins.manage')) {
        header('Location: /admin/dashboard?msg=' . urlencode('权限不足'));
        exit;
    }
    try {
        $role = (string)($_POST['role'] ?? AdminAuthService::ROLE_OPERATOR);
        AdminAuthService::createOperator(
            $pdo,
            (string)($_POST['username'] ?? ''),
            (string)($_POST['password'] ?? ''),
            $sessionAdmin ? (int)$sessionAdmin['id'] : null,
            $role
        );
        $msg = '已创建运营账号';
    } catch (InvalidArgumentException $e) {
        $msg = $e->getMessage();
    } catch (Throwable $e) {
        $msg = '创建失败';
    }
    header('Location: /admin/dashboard?msg=' . urlencode($msg));
    exit;
}

if (preg_match('#^/admin/operators/(\d+)/approve$#', $uri, $m) && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (!AdminAuthService::can($sessionAdmin, 'admins.manage')) {
        header('Location: /admin/dashboard?msg=' . urlencode('权限不足'));
        exit;
    }
    try {
        AdminAuthService::approveAdmin(
            $pdo,
            (int)$m[1],
            (string)($_POST['role'] ?? AdminAuthService::ROLE_OPERATOR),
            $sessionAdmin ? (int)$sessionAdmin['id'] : null
        );
        $msg = '已通过申请';
    } catch (Throwable $e) {
        $msg = $e instanceof InvalidArgumentException ? $e->getMessage() : '审批失败';
    }
    header('Location: /admin/dashboard?msg=' . urlencode($msg));
    exit;
}

if (preg_match('#^/admin/operators/(\d+)/reject$#', $uri, $m) && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (!AdminAuthService::can($sessionAdmin, 'admins.manage')) {
        header('Location: /admin/dashboard?msg=' . urlencode('权限不足'));
        exit;
    }
    try {
        AdminAuthService::rejectAdmin($pdo, (int)$m[1], $sessionAdmin ? (int)$sessionAdmin['id'] : null);
        $msg = '已拒绝申请';
    } catch (Throwable $e) {
        $msg = $e instanceof InvalidArgumentException ? $e->getMessage() : '操作失败';
    }
    header('Location: /admin/dashboard?msg=' . urlencode($msg));
    exit;
}

if (preg_match('#^/admin/operators/(\d+)/enable$#', $uri, $m) && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (!AdminAuthService::can($sessionAdmin, 'admins.manage')
        && !AdminAuthService::can($sessionAdmin, 'operators.manage')
    ) {
        header('Location: /admin/dashboard?msg=' . urlencode('权限不足'));
        exit;
    }
    try {
        AdminAuthService::setEnabled($pdo, (int)$m[1], true, $sessionAdmin);
        $msg = '已启用';
    } catch (Throwable $e) {
        $msg = $e instanceof InvalidArgumentException ? $e->getMessage() : '操作失败';
    }
    header('Location: /admin/dashboard?msg=' . urlencode($msg));
    exit;
}

if (preg_match('#^/admin/operators/(\d+)/disable$#', $uri, $m) && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (!AdminAuthService::can($sessionAdmin, 'admins.manage')
        && !AdminAuthService::can($sessionAdmin, 'operators.manage')
    ) {
        header('Location: /admin/dashboard?msg=' . urlencode('权限不足'));
        exit;
    }
    try {
        AdminAuthService::setEnabled($pdo, (int)$m[1], false, $sessionAdmin);
        $msg = '已禁用';
    } catch (Throwable $e) {
        $msg = $e instanceof InvalidArgumentException ? $e->getMessage() : '操作失败';
    }
    header('Location: /admin/dashboard?msg=' . urlencode($msg));
    exit;
}

if (preg_match('#^/admin/operators/(\d+)/reset-password$#', $uri, $m) && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (!AdminAuthService::can($sessionAdmin, 'admins.manage')
        && !AdminAuthService::can($sessionAdmin, 'operators.manage')
    ) {
        header('Location: /admin/dashboard?msg=' . urlencode('权限不足'));
        exit;
    }
    try {
        AdminAuthService::resetPassword(
            $pdo,
            (int)$m[1],
            (string)($_POST['new_password'] ?? ''),
            $sessionAdmin
        );
        $msg = '已重置运营密码';
    } catch (Throwable $e) {
        $msg = $e instanceof InvalidArgumentException ? $e->getMessage() : '重置失败';
    }
    header('Location: /admin/dashboard?msg=' . urlencode($msg));
    exit;
}

if (preg_match('#^/admin/operators/(\d+)/delete$#', $uri, $m) && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (!AdminAuthService::can($sessionAdmin, 'admins.manage')
        && !AdminAuthService::can($sessionAdmin, 'operators.manage')
    ) {
        header('Location: /admin/dashboard?msg=' . urlencode('权限不足'));
        exit;
    }
    try {
        AdminAuthService::deleteAdmin($pdo, (int)$m[1], $sessionAdmin);
        $msg = '已删除账号';
    } catch (InvalidArgumentException $e) {
        $msg = $e->getMessage();
    } catch (Throwable $e) {
        $msg = '删除失败';
    }
    header('Location: /admin/dashboard?msg=' . urlencode($msg));
    exit;
}

if (preg_match('#^/admin/users/(\d+)/ledger$#', $uri, $m) && $method === 'GET') {
    AdminService::requireLogin();
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (!AdminAuthService::can($sessionAdmin, 'ledger.read')) {
        http_response_code(403);
        echo '权限不足：无法查看账本';
        exit;
    }
    $user = AdminService::getUser($pdo, (int)$m[1]);
    if ($user === null) {
        http_response_code(404);
        echo '用户不存在';
        exit;
    }
    $ledger = AdminService::getUserLedger($pdo, (int)$m[1]) ?? ['rounds' => [], 'updated_at' => 0, 'revision' => 0];
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    render('admin_user_ledger.php', [
        'user' => $user,
        'userId' => (int)$m[1],
        'ledger' => $ledger,
        'message' => (string)($_GET['msg'] ?? ''),
        'canOps' => AdminAuthService::can($sessionAdmin, 'devices.write')
            || AdminAuthService::can($sessionAdmin, 'snapshots.restore'),
        'adminRole' => (string)($sessionAdmin['role'] ?? 'operator'),
    ]);
}

if (preg_match('#^/admin/users/(\d+)/ops$#', $uri, $m) && $method === 'GET') {
    AdminService::requireLogin();
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (
        !AdminAuthService::can($sessionAdmin, 'devices.write')
        && !AdminAuthService::can($sessionAdmin, 'snapshots.restore')
    ) {
        header('Location: /admin/dashboard?msg=' . urlencode('权限不足：快照与设备仅开发者可访问'));
        exit;
    }
    $user = AdminService::getUser($pdo, (int)$m[1]);
    if ($user === null) {
        http_response_code(404);
        echo '用户不存在';
        exit;
    }
    render('admin_user_ops.php', [
        'user' => $user,
        'userId' => (int)$m[1],
        'snapshots' => SnapshotService::list($pdo, (int)$m[1]),
        'devices' => AppControlService::listDevices($pdo, (int)$m[1]),
        'csrf' => AdminService::csrfToken(),
        'message' => (string)($_GET['msg'] ?? ''),
        'admin' => AdminAuthService::publicAdmin($sessionAdmin ?? ['id'=>0,'username'=>'','role'=>'operator','is_enabled'=>1]),
    ]);
}

if (preg_match('#^/admin/users/(\d+)/snapshots/(\d+)/restore$#', $uri, $m) && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (!AdminAuthService::can($sessionAdmin, 'snapshots.restore')) {
        header('Location: /admin/users/' . (int)$m[1] . '/ops?msg=' . urlencode('权限不足：仅开发者可恢复快照'));
        exit;
    }
    $result = SnapshotService::restore($pdo, (int)$m[1], (int)$m[2]);
    $msg = $result === null ? '快照不存在' : '已恢复到 revision ' . ($result['revision'] ?? '');
    header('Location: /admin/users/' . (int)$m[1] . '/ops?msg=' . urlencode($msg));
    exit;
}

if ($uri === '/admin/settings/feature-flags' && $method === 'POST') {
    AdminService::requireLogin();
    AdminService::assertCsrf($_POST['csrf'] ?? null);
    $sessionAdmin = AdminAuthService::currentSessionAdmin($pdo);
    if (!AdminAuthService::can($sessionAdmin, 'control.write')) {
        header('Location: /admin/dashboard?msg=' . urlencode('权限不足'));
        exit;
    }
    $flags = [
        'excel_export' => isset($_POST['excel_export']),
        'backup_import' => isset($_POST['backup_import']),
        'messages' => isset($_POST['messages']),
        'web_ledger' => isset($_POST['web_ledger']),
    ];
    AppControlService::setSetting(
        $pdo,
        'feature_flags',
        json_encode($flags, JSON_UNESCAPED_UNICODE) ?: '{}',
        $sessionAdmin ? (int)$sessionAdmin['id'] : null
    );
    header('Location: /admin/dashboard?msg=' . urlencode('功能开关已更新'));
    exit;
}

http_response_code(404);
echo '404 Not Found';
