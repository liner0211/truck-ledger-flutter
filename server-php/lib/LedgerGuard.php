<?php
declare(strict_types=1);

/**
 * 交账 / 对账约束：
 * - 司机：已对账且仍交账的圈次不可改、不可删；不能自己标已对账。
 * - 会计：只能改司机已打开交账的圈次；改内容或删除必须带说明。
 * - 开发者（super）：可改全部圈次，不要求说明。
 * 关闭交账（isReconciled=false）会同时清掉已对账，司机才能再改。
 */
final class LedgerGuard
{
    /**
     * @param list<mixed> $serverRounds
     * @param list<mixed> $incomingRounds
     * @param array<string,mixed>|null $changeNote
     * @return array{rounds:list<array<string,mixed>>,note:?array<string,mixed>}
     */
    public static function prepare(array $serverRounds, array $incomingRounds, string $writer, ?array $changeNote): array
    {
        if ($writer === 'super') {
            return ['rounds' => self::normalizeSuper($incomingRounds), 'note' => null];
        }
        if ($writer === 'operator') {
            return self::forOperator($serverRounds, $incomingRounds, $changeNote);
        }
        return ['rounds' => self::forDriver($serverRounds, $incomingRounds), 'note' => null];
    }

    /** @param list<mixed> $incoming */
    private static function normalizeSuper(array $incoming): array
    {
        $out = [];
        foreach ($incoming as $inc) {
            if (!is_array($inc) || !isset($inc['id'])) {
                JsonResponse::error('圈次缺少 id', 400);
            }
            $reconciled = self::flag($inc, 'isReconciled');
            $inc['isReconciled'] = $reconciled;
            $inc['isAudited'] = $reconciled && self::flag($inc, 'isAudited');
            $inc['isSalarySettled'] = self::flag($inc, 'isSalarySettled');
            $out[] = $inc;
        }
        return $out;
    }

    /**
     * @param list<mixed> $server
     * @param list<mixed> $incoming
     * @param array<string,mixed>|null $note
     * @return array{rounds:list<array<string,mixed>>,note:?array<string,mixed>}
     */
    private static function forOperator(array $server, array $incoming, ?array $note): array
    {
        $inBy = [];
        foreach ($incoming as $r) {
            if (!is_array($r) || !isset($r['id'])) {
                continue;
            }
            $inBy[(string)$r['id']] = $r;
        }
        $out = [];
        $changedIds = [];
        $changedTitle = '';
        foreach ($server as $s) {
            if (!is_array($s) || !isset($s['id'])) {
                continue;
            }
            $id = (string)$s['id'];
            if (!self::flag($s, 'isReconciled')) {
                $out[] = $s;
                unset($inBy[$id]);
                continue;
            }
            if (!isset($inBy[$id])) {
                $changedIds[] = $id;
                if ($changedTitle === '') {
                    $changedTitle = (string)($s['title'] ?? '');
                }
                continue;
            }
            $inc = $inBy[$id];
            unset($inBy[$id]);
            $out[] = self::mergeOperatorRound($s, $inc, $changedIds, $changedTitle);
        }
        if ($inBy !== []) {
            JsonResponse::error('会计不能新建圈次，只能处理司机已交账的账单', 403);
        }
        $noteOut = null;
        if ($changedIds !== []) {
            $title = trim((string)($note['title'] ?? ''));
            $body = trim((string)($note['body'] ?? ''));
            if ($title === '' || $body === '') {
                JsonResponse::error('会计修改账单必须先填写说明，说明发送后才会保存', 400);
            }
            $noteOut = [
                'title' => $title,
                'body' => $body,
                'trip_id' => trim((string)($note['trip_id'] ?? $changedIds[0])),
                'trip_title' => trim((string)($note['trip_title'] ?? $changedTitle)),
                'trip_ids' => $changedIds,
            ];
        }
        return ['rounds' => $out, 'note' => $noteOut];
    }

    /**
     * @param array<string,mixed> $server
     * @param array<string,mixed> $incoming
     * @param list<string> $changedIds
     */
    private static function mergeOperatorRound(array $server, array $incoming, array &$changedIds, string &$changedTitle): array
    {
        if (!self::sameContent($server, $incoming)) {
            $base = $incoming;
            $changedIds[] = (string)$server['id'];
            if ($changedTitle === '') {
                $changedTitle = (string)($incoming['title'] ?? $server['title'] ?? '');
            }
        } else {
            $base = $server;
        }
        $reconciled = self::flag($incoming, 'isReconciled');
        $audited = $reconciled && self::flag($incoming, 'isAudited');
        $base['id'] = $server['id'];
        $base['isReconciled'] = $reconciled;
        $base['isAudited'] = $audited;
        $base['isSalarySettled'] = self::flag($incoming, 'isSalarySettled');
        return $base;
    }

    /** @param list<mixed> $server @param list<mixed> $incoming @return list<array<string,mixed>> */
    private static function forDriver(array $server, array $incoming): array
    {
        $serverBy = [];
        foreach ($server as $s) {
            if (is_array($s) && isset($s['id'])) {
                $serverBy[(string)$s['id']] = $s;
            }
        }
        $seen = [];
        $out = [];
        foreach ($incoming as $inc) {
            if (!is_array($inc) || !isset($inc['id'])) {
                JsonResponse::error('圈次缺少 id', 400);
            }
            $id = (string)$inc['id'];
            if (isset($seen[$id])) {
                JsonResponse::error('圈次 id 重复', 400);
            }
            $seen[$id] = true;
            if (!isset($serverBy[$id])) {
                $inc['isAudited'] = false;
                $inc['isReconciled'] = self::flag($inc, 'isReconciled');
                $inc['isSalarySettled'] = self::flag($inc, 'isSalarySettled');
                $out[] = $inc;
                continue;
            }
            $s = $serverBy[$id];
            $locked = self::flag($s, 'isAudited') && self::flag($s, 'isReconciled');
            if ($locked) {
                $sameFlags = self::flag($inc, 'isReconciled')
                    && self::flag($inc, 'isAudited')
                    && self::flag($inc, 'isSalarySettled') === self::flag($s, 'isSalarySettled');
                if (!self::sameContent($s, $inc) || !$sameFlags) {
                    $title = (string)($s['title'] ?? '圈次');
                    JsonResponse::error("「{$title}」已对账，不能修改或删除。请联系管理员关闭交账后再改。", 403);
                }
                $out[] = $s;
                continue;
            }
            $inc['isReconciled'] = self::flag($inc, 'isReconciled');
            $inc['isAudited'] = false;
            $inc['isSalarySettled'] = self::flag($inc, 'isSalarySettled');
            $out[] = $inc;
        }
        foreach ($serverBy as $id => $s) {
            if (isset($seen[$id])) {
                continue;
            }
            if (self::flag($s, 'isAudited') && self::flag($s, 'isReconciled')) {
                $title = (string)($s['title'] ?? '圈次');
                JsonResponse::error("「{$title}」已对账，不能删除。请联系管理员关闭交账后再删。", 403);
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $round */
    private static function flag(array $round, string $key): bool
    {
        return !empty($round[$key]);
    }

    /** @param array<string,mixed> $a @param array<string,mixed> $b */
    private static function sameContent(array $a, array $b): bool
    {
        return self::canon($a) === self::canon($b);
    }

    /** @param array<string,mixed> $round */
    private static function canon(array $round): string
    {
        unset($round['isReconciled'], $round['isAudited'], $round['isSalarySettled']);
        $json = json_encode(self::norm($round), JSON_UNESCAPED_UNICODE);
        return $json === false ? '' : $json;
    }

    private static function isList(array $arr): bool
    {
        if ($arr === []) {
            return true;
        }
        return array_keys($arr) === range(0, count($arr) - 1);
    }

    private static function norm(mixed $v): mixed
    {
        if (!is_array($v)) {
            if (is_float($v) && floor($v) == $v && abs($v) < 1e15) {
                return (int)$v;
            }
            return $v;
        }
        if (self::isList($v)) {
            $out = [];
            foreach ($v as $item) {
                $out[] = self::norm($item);
            }
            return $out;
        }
        ksort($v);
        $out = [];
        foreach ($v as $k => $item) {
            $out[$k] = self::norm($item);
        }
        return $out;
    }
}
