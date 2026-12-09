<?php
declare(strict_types=1);

final class LedgerService
{
    public static function get(PDO $pdo, int $userId): array
    {
        $stmt = $pdo->prepare('SELECT data_json, updated_at, revision FROM ledgers WHERE user_id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row) {
            return ['rounds' => [], 'updated_at' => 0, 'revision' => 0];
        }
        $data = json_decode($row['data_json'], true);
        $rounds = (is_array($data) && isset($data['rounds']) && is_array($data['rounds']))
            ? $data['rounds']
            : [];
        return [
            'rounds' => $rounds,
            'updated_at' => (int)$row['updated_at'],
            'revision' => (int)($row['revision'] ?? 0),
        ];
    }

    public static function revision(PDO $pdo, int $userId): array
    {
        $stmt = $pdo->prepare('SELECT updated_at, revision FROM ledgers WHERE user_id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row) {
            return ['updated_at' => 0, 'revision' => 0];
        }
        return [
            'updated_at' => (int)$row['updated_at'],
            'revision' => (int)($row['revision'] ?? 0),
        ];
    }

    /**
     * @param int|null $baseRevision 客户端基于的 revision；null 表示强制覆盖（管理员/显式 force）
     */
    public static function put(
        PDO $pdo,
        int $userId,
        array $body,
        ?int $baseRevision = null,
        bool $force = false,
        bool $snapshot = true,
        string $writer = 'user',
        ?array $admin = null
    ): array {
        $rounds = $body['rounds'] ?? [];
        if (!is_array($rounds)) {
            JsonResponse::error('rounds 须为数组', 400);
        }
        if (array_key_exists('base_revision', $body)) {
            $baseRevision = (int)$body['base_revision'];
        }
        if (!empty($body['force'])) {
            $force = true;
        }

        $current = self::get($pdo, $userId);
        $curRev = (int)$current['revision'];

        if (!$force && $baseRevision !== null && $baseRevision !== $curRev) {
            http_response_code(409);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'detail' => '账本版本冲突，请先拉取或解决冲突',
                'conflict' => true,
                'server' => $current,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $noteIn = isset($body['change_note']) && is_array($body['change_note']) ? $body['change_note'] : null;
        $prepared = LedgerGuard::prepare($current['rounds'], $rounds, $writer, $noteIn);
        $rounds = $prepared['rounds'];
        $note = $prepared['note'];

        $updatedAt = (int)(microtime(true) * 1000);
        $newRev = $curRev + 1;
        $json = json_encode(['rounds' => $rounds], JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            JsonResponse::error('账本无法编码', 400);
        }

        if ($snapshot && $curRev > 0 && !empty($current['rounds'])) {
            SnapshotService::save(
                $pdo,
                $userId,
                $curRev,
                json_encode(['rounds' => $current['rounds']], JSON_UNESCAPED_UNICODE) ?: '{"rounds":[]}',
                'auto-before-put'
            );
        }

        $messageId = null;
        $pdo->beginTransaction();
        try {
            if (is_array($note)) {
                $adminId = $admin !== null ? (int)($admin['id'] ?? 0) : 0;
                $messageId = MessageService::create(
                    $pdo,
                    $userId,
                    (string)$note['title'],
                    (string)$note['body'],
                    'ops.reconcile',
                    null,
                    [
                        'trip_id' => (string)($note['trip_id'] ?? ''),
                        'trip_title' => (string)($note['trip_title'] ?? ''),
                        'trip_ids' => $note['trip_ids'] ?? [],
                        'images' => [],
                    ],
                    $adminId > 0 ? $adminId : null
                );
            }
            $pdo->prepare(
                'INSERT INTO ledgers (user_id, data_json, updated_at, revision) VALUES (?, ?, ?, ?)
                 ON CONFLICT(user_id) DO UPDATE SET
                   data_json = excluded.data_json,
                   updated_at = excluded.updated_at,
                   revision = excluded.revision'
            )->execute([$userId, $json, $updatedAt, $newRev]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // 删除未被账本引用的附件，避免试用配额与磁盘膨胀
        try {
            $attDir = Config::get('attachments_dir');
            if (is_string($attDir) && $attDir !== '') {
                $refs = AttachmentService::collectReferencedNames($rounds);
                AttachmentService::gcOrphans(['attachments_dir' => $attDir], $userId, $refs);
            }
        } catch (Throwable $e) {
            // GC 失败不影响账本保存
        }

        $result = ['updated_at' => $updatedAt, 'revision' => $newRev, 'rounds' => $rounds];
        if ($messageId !== null && is_array($note)) {
            $result['message_id'] = $messageId;
            $result['note_title'] = (string)$note['title'];
            $result['note_body'] = (string)$note['body'];
        }
        return $result;
    }

    /**
     * 司机对「已对账」圈次发起修改申请。
     * @return array{updated_at:int,revision:int,rounds:list,trip_id:string,trip_title:string,reason:string}
     */
    public static function requestEdit(PDO $pdo, int $userId, string $tripId, string $reason): array
    {
        $tripId = trim($tripId);
        $reason = trim($reason);
        if ($tripId === '' || $reason === '') {
            JsonResponse::error('请选择圈次并填写申请原因', 400);
        }
        $current = self::get($pdo, $userId);
        $found = false;
        $title = '';
        foreach ($current['rounds'] as &$r) {
            if (!is_array($r) || (string)($r['id'] ?? '') !== $tripId) {
                continue;
            }
            $found = true;
            $title = (string)($r['title'] ?? '');
            if (empty($r['isReconciled']) || empty($r['isAudited'])) {
                JsonResponse::error('该圈次未处于已对账锁定状态，可直接修改', 400);
            }
            if (!empty($r['editRequestPending'])) {
                JsonResponse::error('已提交过修改申请，请等待管理员处理', 409);
            }
            $r['editRequestPending'] = true;
            $r['editRequestReason'] = $reason;
            $r['editRequestAt'] = (int)(microtime(true) * 1000);
            break;
        }
        unset($r);
        if (!$found) {
            JsonResponse::error('圈次不存在', 404);
        }
        $saved = self::put($pdo, $userId, ['rounds' => $current['rounds'], 'force' => true], null, true, true, 'super', null);
        return array_merge($saved, [
            'trip_id' => $tripId,
            'trip_title' => $title,
            'reason' => $reason,
        ]);
    }

    /**
     * 管理端处理修改申请。approve=true 时取消已对账，司机可改；拒绝则仅清除申请。
     * @return array{updated_at:int,revision:int,rounds:list,trip_id:string,approved:bool}
     */
    public static function decideEditRequest(
        PDO $pdo,
        int $userId,
        string $tripId,
        bool $approve,
        ?array $admin = null
    ): array {
        $tripId = trim($tripId);
        if ($tripId === '') {
            JsonResponse::error('缺少圈次', 400);
        }
        $current = self::get($pdo, $userId);
        $found = false;
        $title = '';
        foreach ($current['rounds'] as &$r) {
            if (!is_array($r) || (string)($r['id'] ?? '') !== $tripId) {
                continue;
            }
            $found = true;
            $title = (string)($r['title'] ?? '');
            if (empty($r['editRequestPending'])) {
                JsonResponse::error('该圈次没有待处理的修改申请', 400);
            }
            $r['editRequestPending'] = false;
            $r['editRequestReason'] = '';
            $r['editRequestAt'] = 0;
            if ($approve) {
                // 同意后取消已对账，保留交账；司机可改，改完需会计再审
                $r['isAudited'] = false;
            }
            break;
        }
        unset($r);
        if (!$found) {
            JsonResponse::error('圈次不存在', 404);
        }
        $role = (string)($admin['role'] ?? 'super');
        $writer = $role === 'operator' ? 'operator' : 'super';
        // 仅改状态：用 super 写入避免会计被要求再发说明
        $saved = self::put($pdo, $userId, ['rounds' => $current['rounds'], 'force' => true], null, true, true, 'super', $admin);
        return array_merge($saved, [
            'trip_id' => $tripId,
            'trip_title' => $title,
            'approved' => $approve,
        ]);
    }
}
