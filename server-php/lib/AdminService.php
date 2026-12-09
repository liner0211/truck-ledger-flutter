<?php
declare(strict_types=1);

final class AdminService
{
    public static function startSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
    }

    public static function isLoggedIn(): bool
    {
        self::startSession();
        return !empty($_SESSION['truck_ledger_admin']) && !empty($_SESSION['truck_ledger_admin_id']);
    }

    public static function verifyPassword(string $password, array $cfg): bool
    {
        $hash = (string)($cfg['admin_password_hash'] ?? '');
        if ($hash !== '') {
            return password_verify($password, $hash);
        }
        $plain = (string)($cfg['admin_password'] ?? '');
        if ($plain !== '' && str_starts_with($plain, '$2y$')) {
            return password_verify($password, $plain);
        }
        if ($plain === '') {
            return false;
        }
        return hash_equals($plain, $password);
    }

    /** @deprecated 使用 loginWithCredentials */
    public static function login(string $password, array $cfg): bool
    {
        return self::loginWithCredentials(
            (string)($cfg['admin_username'] ?? 'liner0211'),
            $password,
            $cfg,
            null
        );
    }

    public static function loginWithCredentials(
        string $username,
        string $password,
        array $cfg,
        ?PDO $pdo
    ): bool {
        self::startSession();
        if ($pdo !== null) {
            $result = AdminAuthService::verifyLogin($pdo, $username, $password);
            if (!empty($result['ok']) && isset($result['admin'])) {
                AdminAuthService::loginSession($result['admin']);
                return true;
            }
            // 兼容：库中尚无账号时，用 config 密码登录并再尝试种子
            if (AdminAuthService::findByUsername($pdo, $username) === null
                && self::verifyPassword($password, $cfg)
            ) {
                Database::conn($cfg); // 触发 seed
                $result = AdminAuthService::verifyLogin($pdo, $username, $password);
                if (!empty($result['ok']) && isset($result['admin'])) {
                    AdminAuthService::loginSession($result['admin']);
                    return true;
                }
            }
            return false;
        }
        if (!self::verifyPassword($password, $cfg)) {
            return false;
        }
        $_SESSION['truck_ledger_admin'] = true;
        $_SESSION['truck_ledger_admin_id'] = 0;
        $_SESSION['truck_ledger_admin_role'] = 'super';
        $_SESSION['truck_ledger_admin_csrf'] = bin2hex(random_bytes(16));
        return true;
    }

    public static function csrfToken(): string
    {
        self::startSession();
        if (empty($_SESSION['truck_ledger_admin_csrf'])) {
            $_SESSION['truck_ledger_admin_csrf'] = bin2hex(random_bytes(16));
        }
        return (string)$_SESSION['truck_ledger_admin_csrf'];
    }

    public static function assertCsrf(?string $token): void
    {
        self::startSession();
        $expected = (string)($_SESSION['truck_ledger_admin_csrf'] ?? '');
        if ($expected === '' || $token === null || !hash_equals($expected, $token)) {
            http_response_code(403);
            echo 'CSRF 校验失败';
            exit;
        }
    }

    public static function logout(): void
    {
        self::startSession();
        unset(
            $_SESSION['truck_ledger_admin'],
            $_SESSION['truck_ledger_admin_id'],
            $_SESSION['truck_ledger_admin_role'],
            $_SESSION['truck_ledger_admin_csrf']
        );
    }

    public static function requireLogin(): void
    {
        if (!self::isLoggedIn()) {
            header('Location: /admin/login');
            exit;
        }
    }

    public static function requireLoginJson(): void
    {
        if (!self::isLoggedIn()) {
            JsonResponse::error('未登录管理后台', 401);
        }
    }

    public static function health(PDO $pdo, array $cfg): array
    {
        $checks = [];
        $ok = true;
        try {
            $pdo->query('SELECT 1');
            $checks['database'] = 'ok';
        } catch (Throwable $e) {
            $checks['database'] = 'fail';
            $ok = false;
        }
        $dataDir = $cfg['data_dir'];
        $checks['data_dir_writable'] = is_dir($dataDir) && is_writable($dataDir) ? 'ok' : 'fail';
        if ($checks['data_dir_writable'] !== 'ok') {
            $ok = false;
        }
        $att = $cfg['attachments_dir'];
        $checks['attachments_writable'] = is_dir($att) && is_writable($att) ? 'ok' : 'fail';
        if ($checks['attachments_writable'] !== 'ok') {
            $ok = false;
        }
        $secret = (string)($cfg['jwt_secret'] ?? '');
        $checks['jwt_secret'] = (strlen($secret) >= 16 && $secret !== '请改成至少32位随机字符串') ? 'ok' : 'weak';
        if ($checks['jwt_secret'] !== 'ok') {
            $ok = false;
        }
        $adminHash = (string)($cfg['admin_password_hash'] ?? '');
        $adminPlain = (string)($cfg['admin_password'] ?? '');
        $checks['admin_password'] = ($adminHash !== '' || ($adminPlain !== '' && $adminPlain !== '请改成强密码'))
            ? 'ok' : 'weak';
        $st = PushService::status($cfg);
        $checks['push'] = $st['configured'] ? 'configured' : 'optional';
        if (!empty($st['detail'])) {
            $checks['push_detail'] = (string)$st['detail'];
        }
        $checks['user_count'] = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $ws = RealtimeHub::status($cfg);
        $checks['websocket'] = !empty($ws['ok'])
            ? ('ok clients=' . (int)($ws['clients'] ?? 0)
                . ' admins=' . (int)($ws['admins'] ?? 0)
                . ' users=' . (int)($ws['users'] ?? 0))
            : ('down:' . (string)($ws['error'] ?? 'unknown'));
        if (empty($ws['ok'])) {
            // WS 宕机不把整体标成 fail（消息仍可用），仅 degraded 提示
            $ok = false;
        }
        return [
            'status' => $ok ? 'ok' : 'degraded',
            'checks' => $checks,
            'websocket' => $ws,
            'time' => gmdate('c'),
        ];
    }

    public static function stats(PDO $pdo, array $cfg): array
    {
        $userCount = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $roundCount = 0;
        foreach ($pdo->query('SELECT data_json FROM ledgers') as $row) {
            $data = json_decode($row['data_json'], true);
            if (is_array($data) && isset($data['rounds']) && is_array($data['rounds'])) {
                $roundCount += count($data['rounds']);
            }
        }
        $attachmentCount = 0;
        $dataSize = 0;
        $root = $cfg['data_dir'];
        if (is_dir($root)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $file) {
                if ($file->isFile()) {
                    $dataSize += $file->getSize();
                    if (strtolower(substr($file->getFilename(), -4)) === '.jpg') {
                        $attachmentCount++;
                    }
                }
            }
        }
        $unreadDevices = (int)$pdo->query('SELECT COUNT(*) FROM devices')->fetchColumn();
        $msgCount = (int)$pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn();
        return [
            'user_count' => $userCount,
            'round_count' => $roundCount,
            'attachment_count' => $attachmentCount,
            'data_size_mb' => round($dataSize / (1024 * 1024), 2),
            'device_count' => $unreadDevices,
            'message_count' => $msgCount,
        ];
    }

    public static function listUsers(PDO $pdo, array $cfg): array
    {
        $users = [];
        $stmt = $pdo->query(
            'SELECT u.id, u.username, u.license_plate, u.is_enabled, u.status, u.plan, u.expires_at,
                    u.created_at, l.data_json, l.updated_at, l.revision
             FROM users u LEFT JOIN ledgers l ON l.user_id = u.id ORDER BY u.id'
        );
        foreach ($stmt as $row) {
            $roundCount = 0;
            $pendingAudit = 0;
            $editRequestCount = 0;
            if (!empty($row['data_json'])) {
                $data = json_decode($row['data_json'], true);
                if (is_array($data) && isset($data['rounds']) && is_array($data['rounds'])) {
                    $roundCount = count($data['rounds']);
                    foreach ($data['rounds'] as $r) {
                        if (!is_array($r)) {
                            continue;
                        }
                        if (!empty($r['isReconciled']) && empty($r['isAudited'])) {
                            $pendingAudit++;
                        }
                        if (!empty($r['editRequestPending'])) {
                            $editRequestCount++;
                        }
                    }
                }
            }
            $userDir = $cfg['attachments_dir'] . '/' . $row['id'];
            $attCount = 0;
            if (is_dir($userDir)) {
                $attCount = count(glob($userDir . '/*.jpg') ?: []);
            }
            $profile = EntitlementService::publicProfile($pdo, $row);
            $users[] = [
                'id' => (int)$row['id'],
                'username' => $row['username'],
                'license_plate' => (string)($row['license_plate'] ?? ''),
                'is_enabled' => (int)($row['is_enabled'] ?? 1) === 1,
                'status' => $profile['status'],
                'plan' => $profile['plan'],
                'expires_at' => $profile['expires_at'],
                'days_left' => $profile['days_left'],
                'write_allowed' => $profile['write_allowed'],
                'created_at' => self::fmtMs((int)$row['created_at']),
                'round_count' => $roundCount,
                'pending_audit_count' => $pendingAudit,
                'edit_request_count' => $editRequestCount,
                'attachment_count' => $attCount,
                'revision' => (int)($row['revision'] ?? 0),
                'updated_at' => self::fmtMs((int)($row['updated_at'] ?? 0)),
            ];
        }
        return $users;
    }

    /**
     * 已交账且未对账的待办（会计工作台）。
     * @return list<array<string,mixed>>
     */
    public static function listPendingAudits(PDO $pdo): array
    {
        $out = [];
        $stmt = $pdo->query(
            'SELECT u.id, u.username, u.license_plate, l.data_json, l.updated_at, l.revision
             FROM users u
             INNER JOIN ledgers l ON l.user_id = u.id
             WHERE u.is_enabled = 1
             ORDER BY l.updated_at DESC'
        );
        foreach ($stmt as $row) {
            if (empty($row['data_json'])) {
                continue;
            }
            $data = json_decode($row['data_json'], true);
            $rounds = is_array($data) && isset($data['rounds']) && is_array($data['rounds'])
                ? $data['rounds']
                : [];
            foreach ($rounds as $r) {
                if (!is_array($r) || empty($r['isReconciled']) || !empty($r['isAudited'])) {
                    continue;
                }
                $out[] = [
                    'user_id' => (int)$row['id'],
                    'username' => (string)$row['username'],
                    'license_plate' => (string)($row['license_plate'] ?? ''),
                    'trip_id' => (string)($r['id'] ?? ''),
                    'trip_title' => (string)($r['title'] ?? ''),
                    'start_place' => (string)($r['startPlace'] ?? ''),
                    'end_place' => (string)($r['endPlace'] ?? ''),
                    'ledger_updated_at' => self::fmtMs((int)($row['updated_at'] ?? 0)),
                    'revision' => (int)($row['revision'] ?? 0),
                    'kind' => 'pending_audit',
                ];
            }
        }
        return $out;
    }

    /**
     * 司机发起的「已对账后修改申请」。
     * @return list<array<string,mixed>>
     */
    public static function listEditRequests(PDO $pdo): array
    {
        $out = [];
        $stmt = $pdo->query(
            'SELECT u.id, u.username, u.license_plate, l.data_json, l.updated_at, l.revision
             FROM users u
             INNER JOIN ledgers l ON l.user_id = u.id
             WHERE u.is_enabled = 1
             ORDER BY l.updated_at DESC'
        );
        foreach ($stmt as $row) {
            if (empty($row['data_json'])) {
                continue;
            }
            $data = json_decode($row['data_json'], true);
            $rounds = is_array($data) && isset($data['rounds']) && is_array($data['rounds'])
                ? $data['rounds']
                : [];
            foreach ($rounds as $r) {
                if (!is_array($r) || empty($r['editRequestPending'])) {
                    continue;
                }
                $out[] = [
                    'user_id' => (int)$row['id'],
                    'username' => (string)$row['username'],
                    'license_plate' => (string)($row['license_plate'] ?? ''),
                    'trip_id' => (string)($r['id'] ?? ''),
                    'trip_title' => (string)($r['title'] ?? ''),
                    'start_place' => (string)($r['startPlace'] ?? ''),
                    'end_place' => (string)($r['endPlace'] ?? ''),
                    'reason' => (string)($r['editRequestReason'] ?? ''),
                    'requested_at' => self::fmtMs((int)($r['editRequestAt'] ?? 0)),
                    'ledger_updated_at' => self::fmtMs((int)($row['updated_at'] ?? 0)),
                    'revision' => (int)($row['revision'] ?? 0),
                    'kind' => 'edit_request',
                ];
            }
        }
        usort($out, static function ($a, $b) {
            return strcmp((string)($b['requested_at'] ?? ''), (string)($a['requested_at'] ?? ''));
        });
        return $out;
    }

    public static function getUser(PDO $pdo, int $userId): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $profile = EntitlementService::publicProfile($pdo, $row);
        return array_merge($profile, [
            'id' => (int)$row['id'],
            'created_at' => self::fmtMs((int)$row['created_at']),
        ]);
    }

    /** @return string|null 成功返回提示文案，用户不存在返回 null */
    public static function setUserEnabled(PDO $pdo, int $userId, bool $enabled): ?string
    {
        $stmt = $pdo->prepare('SELECT username, status, plan FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $status = $enabled ? 'ACTIVE' : 'SUSPENDED';
        $pdo->prepare(
            'UPDATE users SET is_enabled=?, status=?, token_version=token_version+1 WHERE id=?'
        )->execute([$enabled ? 1 : 0, $status, $userId]);
        $actor = AdminAuthService::currentSessionAdmin($pdo);
        AppControlService::audit($pdo, $actor ? (int)$actor['id'] : null, 'USER_ENABLE_TOGGLE', 'user', (string)$userId, [
            'enabled' => $enabled,
            'before' => $row['status'],
        ]);
        $name = $row['username'];
        return $enabled ? "已允许用户 {$name} 使用" : "已禁止用户 {$name} 使用";
    }

    public static function extendTrial(PDO $pdo, int $userId, int $days): ?string
    {
        $stmt = $pdo->prepare('SELECT * FROM users WHERE id=?');
        $stmt->execute([$userId]);
        $u = $stmt->fetch();
        if (!$u) {
            return null;
        }
        $now = (int)(microtime(true) * 1000);
        $base = max($now, (int)($u['expires_at'] ?? 0));
        $expires = $base + ($days * 86400000);
        $actor = AdminAuthService::currentSessionAdmin($pdo);
        AppControlService::setUserEntitlement(
            $pdo,
            $userId,
            'ACTIVE',
            'trial',
            $expires,
            false,
            $actor ? (int)$actor['id'] : null
        );
        return "已为 {$u['username']} 延期试用 {$days} 天";
    }

    public static function convertPaid(PDO $pdo, int $userId): ?string
    {
        $stmt = $pdo->prepare('SELECT username FROM users WHERE id=?');
        $stmt->execute([$userId]);
        $u = $stmt->fetch();
        if (!$u) {
            return null;
        }
        $actor = AdminAuthService::currentSessionAdmin($pdo);
        AppControlService::setUserEntitlement(
            $pdo,
            $userId,
            'ACTIVE',
            'paid',
            null,
            false,
            $actor ? (int)$actor['id'] : null
        );
        return "已将 {$u['username']} 转为正式用户";
    }

    public static function getUserLedger(PDO $pdo, int $userId): ?array
    {
        if (self::getUser($pdo, $userId) === null) {
            return null;
        }
        return LedgerService::get($pdo, $userId);
    }

    public static function putUserLedger(PDO $pdo, int $userId, array $body, ?array $admin = null): ?array
    {
        if (self::getUser($pdo, $userId) === null) {
            return null;
        }
        $role = (string)($admin['role'] ?? AdminAuthService::ROLE_OPERATOR);
        // 老板/会计改账均按 operator 写入规则（需说明等）；仅开发者走 super
        $writer = $role === AdminAuthService::ROLE_SUPER ? 'super' : 'operator';
        return LedgerService::put(
            $pdo,
            $userId,
            $body,
            null,
            !empty($body['force']) || !array_key_exists('base_revision', $body),
            true,
            $writer,
            $admin
        );
    }

    /** 会计改账后：推说明（若有）并实时通知司机拉账本。失败不影响账本。 */
    public static function notifyLedgerNote(PDO $pdo, array $cfg, int $userId, array $result): void
    {
        try {
            RealtimeHub::ledgerUpdated($cfg, $userId, 'updated', [
                'revision' => (int)($result['revision'] ?? 0),
                'updated_at' => (int)($result['updated_at'] ?? 0),
                'message_id' => $result['message_id'] ?? null,
            ]);
        } catch (Throwable $e) {
            // ignore
        }
        if (empty($result['message_id'])) {
            return;
        }
        $title = (string)($result['note_title'] ?? '对账说明');
        $body = (string)($result['note_body'] ?? '');
        try {
            PushService::sendToUser($pdo, $cfg, $userId, $title, $body);
            RealtimeHub::inboxUpdated($cfg, $userId, 'created', [
                'message_id' => (int)$result['message_id'],
                'title' => $title,
                'preview' => mb_substr($body, 0, 80),
            ]);
        } catch (Throwable $e) {
            // 说明与账本已落库，推送失败不回滚
        }
    }

    public static function deleteUser(PDO $pdo, array $cfg, int $userId): ?string
    {
        $stmt = $pdo->prepare('SELECT username FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $username = $row['username'];
        $pdo->prepare('DELETE FROM ledgers WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM devices WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM push_tokens WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM ledger_snapshots WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM message_reads WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM messages WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
        $dir = $cfg['attachments_dir'] . '/' . $userId;
        if (is_dir($dir)) {
            self::rmTree($dir);
        }
        $actor = AdminAuthService::currentSessionAdmin($pdo);
        AppControlService::audit($pdo, $actor ? (int)$actor['id'] : null, 'USER_DELETE', 'user', (string)$userId, ['username' => $username]);
        return $username;
    }

    public static function fmtMs(int $ms): string
    {
        if ($ms <= 0) {
            return '—';
        }
        return date('Y-m-d H:i', (int)($ms / 1000));
    }

    private static function rmTree(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $item) {
            is_dir($item) ? self::rmTree($item) : unlink($item);
        }
        rmdir($dir);
    }
}
