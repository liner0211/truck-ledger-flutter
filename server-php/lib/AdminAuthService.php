<?php
declare(strict_types=1);

/**
 * 管理员身份：Web Session + Flutter Admin JWT（typ=admin）。
 * role:
 *   - super    = 开发者/主管理（审批、控制面、用户来信、私聊监管）
 *   - boss     = 老板（对账 + 启停用户 + 管会计账号）
 *   - operator = 会计（对账/审阅，不管账号）
 * status: pending | approved | rejected
 */
final class AdminAuthService
{
    public const ROLE_SUPER = 'super';
    public const ROLE_BOSS = 'boss';
    public const ROLE_OPERATOR = 'operator';

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    /** @return list<string> */
    public static function permissionsForRole(string $role): array
    {
        // 会计：账本与站内信，不可启停用户、不管运营账号
        $accountant = [
            'users.read',
            'users.write', // 延期/重置密码等业务写；启停另需 users.enable
            'messages.send',
            'messages.manage', // 站内信列表/已读/强制删（客服/用户聊天 API 另限 super）
            'ledger.read',
            'ledger.write',
        ];
        if ($role === self::ROLE_BOSS) {
            return array_values(array_unique(array_merge($accountant, [
                'users.enable',
                'operators.manage',
            ])));
        }
        if ($role === self::ROLE_SUPER) {
            return array_values(array_unique(array_merge($accountant, [
                'dashboard.read',
                'users.enable',
                'users.delete',
                'control.write',
                'admins.manage',
                'operators.manage',
                'devices.write',
                'snapshots.restore',
                'messages.support', // 用户来信
                'messages.chat_moderate',
            ])));
        }
        return $accountant;
    }

    public static function roleLabel(string $role): string
    {
        return match ($role) {
            self::ROLE_SUPER => '开发者',
            self::ROLE_BOSS => '老板',
            default => '会计',
        };
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::STATUS_PENDING => '待审核',
            self::STATUS_REJECTED => '已拒绝',
            default => '已通过',
        };
    }

    public static function isApprovedRole(string $role): bool
    {
        return in_array($role, [self::ROLE_SUPER, self::ROLE_BOSS, self::ROLE_OPERATOR], true);
    }

    public static function can(?array $admin, string $permission): bool
    {
        if ($admin === null) {
            return false;
        }
        if ((int)($admin['is_enabled'] ?? 0) !== 1) {
            return false;
        }
        $status = (string)($admin['status'] ?? self::STATUS_APPROVED);
        if ($status !== self::STATUS_APPROVED) {
            return false;
        }
        $role = (string)($admin['role'] ?? '');
        return in_array($permission, self::permissionsForRole($role), true);
    }

    public static function requirePermission(?array $admin, string $permission): void
    {
        if (!self::can($admin, $permission)) {
            JsonResponse::error('权限不足', 403);
        }
    }

    /** 老板/开发者可管会计；仅开发者可管老板与待审。 */
    public static function canManageAdmin(?array $actor, array $target): bool
    {
        if ($actor === null) {
            return false;
        }
        $actorRole = (string)($actor['role'] ?? '');
        $targetRole = (string)($target['role'] ?? '');
        $targetStatus = (string)($target['status'] ?? self::STATUS_APPROVED);
        if ($actorRole === self::ROLE_SUPER) {
            return $targetRole !== self::ROLE_SUPER;
        }
        if ($actorRole === self::ROLE_BOSS && self::can($actor, 'operators.manage')) {
            return $targetRole === self::ROLE_OPERATOR && $targetStatus === self::STATUS_APPROVED;
        }
        return false;
    }

    public static function publicAdmin(array $row): array
    {
        $role = (string)$row['role'];
        $status = (string)($row['status'] ?? self::STATUS_APPROVED);
        return [
            'id' => (int)$row['id'],
            'username' => (string)$row['username'],
            'role' => $role,
            'role_label' => self::roleLabel($role),
            'status' => $status,
            'status_label' => self::statusLabel($status),
            'is_enabled' => (int)($row['is_enabled'] ?? 1) === 1,
            'permissions' => $status === self::STATUS_APPROVED
                ? self::permissionsForRole($role)
                : [],
            'created_at' => isset($row['created_at']) ? (int)$row['created_at'] : null,
            'last_login_at' => isset($row['last_login_at']) ? (int)$row['last_login_at'] : null,
        ];
    }

    public static function findByUsername(PDO $pdo, string $username): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM admins WHERE username=?');
        $stmt->execute([trim($username)]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function findById(PDO $pdo, int $id): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM admins WHERE id=?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @return array{ok:true,admin:array}|array{ok:false,reason:string}
     */
    public static function verifyLogin(PDO $pdo, string $username, string $password): array
    {
        $row = self::findByUsername($pdo, $username);
        if (!$row || !password_verify($password, (string)$row['password_hash'])) {
            return ['ok' => false, 'reason' => '用户名或密码错误'];
        }
        $status = (string)($row['status'] ?? self::STATUS_APPROVED);
        if ($status === self::STATUS_PENDING) {
            return ['ok' => false, 'reason' => '账号待开发者审核，通过前无法登录'];
        }
        if ($status === self::STATUS_REJECTED) {
            return ['ok' => false, 'reason' => '注册申请已被拒绝'];
        }
        if ((int)($row['is_enabled'] ?? 0) !== 1) {
            return ['ok' => false, 'reason' => '账号已禁用'];
        }
        $now = (int)(microtime(true) * 1000);
        $pdo->prepare('UPDATE admins SET last_login_at=? WHERE id=?')->execute([$now, $row['id']]);
        $row['last_login_at'] = $now;
        return ['ok' => true, 'admin' => $row];
    }

    public static function createToken(array $admin, array $cfg): string
    {
        $now = time();
        $expire = (int)($cfg['admin_jwt_expire_sec'] ?? $cfg['jwt_expire_sec'] ?? 86400 * 7);
        return Jwt::encode([
            'typ' => 'admin',
            'sub' => (string)$admin['id'],
            'username' => $admin['username'],
            'role' => $admin['role'],
            'ver' => (int)($admin['token_version'] ?? 0),
            'iat' => $now,
            'exp' => $now + max(3600, $expire),
        ], $cfg['jwt_secret']);
    }

    public static function requireAdminJwt(PDO $pdo, array $cfg): array
    {
        $hdr = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (!preg_match('/Bearer\s+(\S+)/i', $hdr, $m)) {
            JsonResponse::error('未登录', 401);
        }
        $payload = Jwt::decode($m[1], $cfg['jwt_secret']);
        if ($payload === null || ($payload['typ'] ?? '') !== 'admin') {
            JsonResponse::error('管理员登录已失效', 401);
        }
        $id = (int)($payload['sub'] ?? 0);
        $admin = self::findById($pdo, $id);
        if ($admin === null
            || (int)($admin['is_enabled'] ?? 0) !== 1
            || (string)($admin['status'] ?? self::STATUS_APPROVED) !== self::STATUS_APPROVED
        ) {
            JsonResponse::error('管理员账号不可用', 401);
        }
        $ver = (int)($payload['ver'] ?? -1);
        if ($ver !== (int)($admin['token_version'] ?? 0)) {
            JsonResponse::error('管理员登录已失效', 401);
        }
        return $admin;
    }

    /** Web session 当前管理员（可能为 null） */
    public static function currentSessionAdmin(PDO $pdo): ?array
    {
        AdminService::startSession();
        $id = (int)($_SESSION['truck_ledger_admin_id'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        $admin = self::findById($pdo, $id);
        if ($admin === null
            || (int)($admin['is_enabled'] ?? 0) !== 1
            || (string)($admin['status'] ?? self::STATUS_APPROVED) !== self::STATUS_APPROVED
        ) {
            return null;
        }
        return $admin;
    }

    public static function loginSession(array $admin): void
    {
        AdminService::startSession();
        $_SESSION['truck_ledger_admin'] = true;
        $_SESSION['truck_ledger_admin_id'] = (int)$admin['id'];
        $_SESSION['truck_ledger_admin_role'] = (string)$admin['role'];
        $_SESSION['truck_ledger_admin_csrf'] = bin2hex(random_bytes(16));
    }

    /** @return list<array<string,mixed>> */
    public static function listAdmins(PDO $pdo, ?array $actor = null): array
    {
        $out = [];
        foreach ($pdo->query('SELECT * FROM admins ORDER BY id') as $row) {
            if ($actor !== null) {
                $actorRole = (string)($actor['role'] ?? '');
                if ($actorRole === self::ROLE_BOSS) {
                    // 老板只看已通过的会计
                    if ((string)$row['role'] !== self::ROLE_OPERATOR
                        || (string)($row['status'] ?? self::STATUS_APPROVED) !== self::STATUS_APPROVED
                    ) {
                        continue;
                    }
                }
            }
            $out[] = self::publicAdmin($row);
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public static function listPending(PDO $pdo): array
    {
        $stmt = $pdo->prepare('SELECT * FROM admins WHERE status=? ORDER BY created_at ASC');
        $stmt->execute([self::STATUS_PENDING]);
        $out = [];
        foreach ($stmt as $row) {
            $out[] = self::publicAdmin($row);
        }
        return $out;
    }

    /** 自助注册：待审，不可登录。 */
    public static function registerPending(PDO $pdo, string $username, string $password): array
    {
        $u = trim($username);
        if (!preg_match('/^[A-Za-z0-9_]{3,32}$/', $u)) {
            throw new InvalidArgumentException('用户名须为 3–32 位字母数字下划线');
        }
        if (strlen($password) < 6) {
            throw new InvalidArgumentException('密码至少 6 位');
        }
        $hash = password_hash($password, PASSWORD_BCRYPT);
        $now = (int)(microtime(true) * 1000);
        try {
            $pdo->prepare(
                'INSERT INTO admins (username, password_hash, role, status, is_enabled, token_version, created_at)
                 VALUES (?,?,?,?,0,0,?)'
            )->execute([$u, $hash, self::ROLE_OPERATOR, self::STATUS_PENDING, $now]);
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'UNIQUE')) {
                throw new InvalidArgumentException('管理员用户名已存在');
            }
            throw $e;
        }
        $id = (int)$pdo->lastInsertId();
        AppControlService::audit($pdo, null, 'ADMIN_REGISTER', 'admin', (string)$id, [
            'username' => $u,
        ]);
        return self::publicAdmin(self::findById($pdo, $id));
    }

    public static function approveAdmin(PDO $pdo, int $adminId, string $role, ?int $actorId): array
    {
        if (!in_array($role, [self::ROLE_BOSS, self::ROLE_OPERATOR], true)) {
            throw new InvalidArgumentException('只能授予老板或会计角色');
        }
        $row = self::findById($pdo, $adminId);
        if (!$row) {
            throw new InvalidArgumentException('账号不存在');
        }
        if ((string)($row['status'] ?? '') !== self::STATUS_PENDING) {
            throw new InvalidArgumentException('该账号不在待审状态');
        }
        $pdo->prepare(
            'UPDATE admins SET role=?, status=?, is_enabled=1, token_version=token_version+1 WHERE id=?'
        )->execute([$role, self::STATUS_APPROVED, $adminId]);
        AppControlService::audit($pdo, $actorId, 'ADMIN_APPROVE', 'admin', (string)$adminId, [
            'role' => $role,
        ]);
        return self::publicAdmin(self::findById($pdo, $adminId));
    }

    public static function rejectAdmin(PDO $pdo, int $adminId, ?int $actorId): bool
    {
        $row = self::findById($pdo, $adminId);
        if (!$row) {
            return false;
        }
        if ((string)($row['status'] ?? '') !== self::STATUS_PENDING) {
            throw new InvalidArgumentException('该账号不在待审状态');
        }
        $pdo->prepare(
            'UPDATE admins SET status=?, is_enabled=0, token_version=token_version+1 WHERE id=?'
        )->execute([self::STATUS_REJECTED, $adminId]);
        AppControlService::audit($pdo, $actorId, 'ADMIN_REJECT', 'admin', (string)$adminId, [
            'username' => (string)$row['username'],
        ]);
        return true;
    }

    /** 开发者直接创建已通过的会计/老板。 */
    public static function createOperator(
        PDO $pdo,
        string $username,
        string $password,
        ?int $actorId,
        string $role = self::ROLE_OPERATOR
    ): array {
        if (!in_array($role, [self::ROLE_BOSS, self::ROLE_OPERATOR], true)) {
            throw new InvalidArgumentException('只能创建老板或会计');
        }
        $u = trim($username);
        if (!preg_match('/^[A-Za-z0-9_]{3,32}$/', $u)) {
            throw new InvalidArgumentException('用户名须为 3–32 位字母数字下划线');
        }
        if (strlen($password) < 6) {
            throw new InvalidArgumentException('密码至少 6 位');
        }
        $hash = password_hash($password, PASSWORD_BCRYPT);
        $now = (int)(microtime(true) * 1000);
        try {
            $pdo->prepare(
                'INSERT INTO admins (username, password_hash, role, status, is_enabled, token_version, created_at)
                 VALUES (?,?,?,?,1,0,?)'
            )->execute([$u, $hash, $role, self::STATUS_APPROVED, $now]);
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'UNIQUE')) {
                throw new InvalidArgumentException('管理员用户名已存在');
            }
            throw $e;
        }
        $id = (int)$pdo->lastInsertId();
        AppControlService::audit($pdo, $actorId, 'ADMIN_CREATE', 'admin', (string)$id, [
            'username' => $u,
            'role' => $role,
        ]);
        return self::publicAdmin(self::findById($pdo, $id));
    }

    public static function setEnabled(PDO $pdo, int $adminId, bool $enabled, ?array $actor): bool
    {
        $row = self::findById($pdo, $adminId);
        if (!$row) {
            return false;
        }
        if (!self::canManageAdmin($actor, $row)) {
            throw new InvalidArgumentException('无权操作该账号');
        }
        if ((string)$row['role'] === self::ROLE_SUPER && !$enabled) {
            throw new InvalidArgumentException('不能禁用开发者账号');
        }
        $actorId = $actor !== null ? (int)($actor['id'] ?? 0) : null;
        $pdo->prepare(
            'UPDATE admins SET is_enabled=?, token_version=token_version+1 WHERE id=?'
        )->execute([$enabled ? 1 : 0, $adminId]);
        AppControlService::audit($pdo, $actorId, 'ADMIN_ENABLE_TOGGLE', 'admin', (string)$adminId, [
            'enabled' => $enabled,
        ]);
        return true;
    }

    public static function resetPassword(PDO $pdo, int $adminId, string $newPassword, ?array $actor): bool
    {
        if (strlen($newPassword) < 6) {
            throw new InvalidArgumentException('密码至少 6 位');
        }
        $row = self::findById($pdo, $adminId);
        if (!$row) {
            return false;
        }
        if (!self::canManageAdmin($actor, $row)) {
            throw new InvalidArgumentException('无权操作该账号');
        }
        if ((string)$row['role'] === self::ROLE_SUPER) {
            throw new InvalidArgumentException('不能重置开发者密码（请用配置文件）');
        }
        $actorId = $actor !== null ? (int)($actor['id'] ?? 0) : null;
        $hash = password_hash($newPassword, PASSWORD_BCRYPT);
        $pdo->prepare(
            'UPDATE admins SET password_hash=?, token_version=token_version+1 WHERE id=?'
        )->execute([$hash, $adminId]);
        AppControlService::audit($pdo, $actorId, 'ADMIN_PASSWORD_RESET', 'admin', (string)$adminId, []);
        return true;
    }

    /** 删除运营账号（不可删开发者） */
    public static function deleteAdmin(PDO $pdo, int $adminId, ?array $actor): bool
    {
        $row = self::findById($pdo, $adminId);
        if (!$row) {
            return false;
        }
        if ((string)$row['role'] === self::ROLE_SUPER) {
            throw new InvalidArgumentException('不能删除开发者账号');
        }
        if (!self::canManageAdmin($actor, $row)) {
            throw new InvalidArgumentException('无权删除该账号');
        }
        $actorId = $actor !== null ? (int)($actor['id'] ?? 0) : null;
        if ($actorId !== null && $actorId === $adminId) {
            throw new InvalidArgumentException('不能删除当前登录账号');
        }
        $pdo->prepare('DELETE FROM admins WHERE id=?')->execute([$adminId]);
        AppControlService::audit($pdo, $actorId, 'ADMIN_DELETE', 'admin', (string)$adminId, [
            'username' => (string)$row['username'],
        ]);
        return true;
    }

    /** 默认接待用户来信的开发者 id（第一个 super）。 */
    public static function primarySuperAdminId(PDO $pdo): int
    {
        $stmt = $pdo->query(
            "SELECT id FROM admins WHERE role='super' AND is_enabled=1 AND COALESCE(status,'approved')='approved' ORDER BY id ASC LIMIT 1"
        );
        $id = (int)($stmt->fetchColumn() ?: 0);
        return $id;
    }

    /** 仅允许站内 /admin/ 路径，防止开放重定向 */
    public static function sanitizeAdminRedirect(string $redirect, string $fallback = '/admin/dashboard'): string
    {
        $r = trim($redirect);
        if ($r === '' || !str_starts_with($r, '/admin/') || str_contains($r, '//') || preg_match('/[\r\n]/', $r)) {
            return $fallback;
        }
        return $r;
    }

    /** 创建一次性 SSO 票据（默认 2 分钟有效） */
    public static function createWebTicket(PDO $pdo, int $adminId, string $redirect, int $ttlSeconds = 120): string
    {
        $redirect = self::sanitizeAdminRedirect($redirect);
        $now = time();
        $pdo->exec('DELETE FROM admin_sso_tickets WHERE expires_at < ' . $now);
        $ticket = bin2hex(random_bytes(32));
        $pdo->prepare(
            'INSERT INTO admin_sso_tickets (ticket, admin_id, redirect, expires_at) VALUES (?,?,?,?)'
        )->execute([$ticket, $adminId, $redirect, $now + max(30, $ttlSeconds)]);
        return $ticket;
    }

    /**
     * 消费票据并返回管理员 + 跳转路径；票据立即作废。
     * @return array{admin: array, redirect: string}|null
     */
    public static function consumeWebTicket(PDO $pdo, string $ticket): ?array
    {
        $ticket = trim($ticket);
        if ($ticket === '' || strlen($ticket) > 128) {
            return null;
        }
        $now = time();
        $stmt = $pdo->prepare('SELECT * FROM admin_sso_tickets WHERE ticket=?');
        $stmt->execute([$ticket]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $pdo->prepare('DELETE FROM admin_sso_tickets WHERE ticket=?')->execute([$ticket]);
        if (!$row || (int)($row['expires_at'] ?? 0) < $now) {
            return null;
        }
        $admin = self::findById($pdo, (int)$row['admin_id']);
        if ($admin === null
            || (int)($admin['is_enabled'] ?? 0) !== 1
            || (string)($admin['status'] ?? self::STATUS_APPROVED) !== self::STATUS_APPROVED
        ) {
            return null;
        }
        return [
            'admin' => $admin,
            'redirect' => self::sanitizeAdminRedirect((string)($row['redirect'] ?? '')),
        ];
    }
}
