<?php
declare(strict_types=1);

/**
 * 交账 / 对账约束：
 * - 司机：已对账且仍交账的圈次不可改、不可删；不能自己标已对账。
 * - 会计：只能改司机已打开交账的圈次；改内容、删除、关闭交账必须带说明。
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
        $serverBy = [];
        foreach ($server as $s) {
            if (is_array($s) && isset($s['id'])) {
                $serverBy[(string)$s['id']] = $s;
            }
        }
        $inBy = [];
        foreach ($incoming as $r) {
            if (!is_array($r) || !isset($r['id'])) {
                continue;
            }
            $inBy[(string)$r['id']] = $r;
        }
        $out = [];
        $changedIds = [];
        $returnedIds = [];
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
            if (self::flag($s, 'isReconciled') && !self::flag($inc, 'isReconciled')) {
                $returnedIds[] = $id;
                if ($changedTitle === '') {
                    $changedTitle = (string)($inc['title'] ?? $s['title'] ?? '');
                }
            }
            $out[] = self::mergeOperatorRound($s, $inc, $changedIds, $changedTitle);
        }
        if ($inBy !== []) {
            JsonResponse::error('会计不能新建圈次，只能处理司机已交账的账单', 403);
        }
        $needNote = $changedIds !== [] || $returnedIds !== [];
        $noteOut = null;
        if ($needNote) {
            $title = trim((string)($note['title'] ?? ''));
            $body = trim((string)($note['body'] ?? ''));
            if ($title === '' || $body === '') {
                JsonResponse::error(
                    $returnedIds !== []
                        ? '关闭交账必须填写退回原因，说明发送后才会保存'
                        : '会计修改账单必须先填写说明，说明发送后才会保存',
                    400
                );
            }
            $focusId = $changedIds[0] ?? ($returnedIds[0] ?? '');
            $summary = self::buildNoteSummary($serverBy, $out, $changedIds, $returnedIds);
            if ($summary !== '') {
                $body = $body . "\n\n【系统摘要】\n" . $summary;
            }
            $noteOut = [
                'title' => $title,
                'body' => $body,
                'trip_id' => trim((string)($note['trip_id'] ?? $focusId)),
                'trip_title' => trim((string)($note['trip_title'] ?? $changedTitle)),
                'trip_ids' => array_values(array_unique(array_merge($changedIds, $returnedIds))),
            ];
        }
        return ['rounds' => $out, 'note' => $noteOut];
    }

    /**
     * @param array<string,array<string,mixed>> $serverBy
     * @param list<array<string,mixed>> $out
     * @param list<string> $changedIds
     * @param list<string> $returnedIds
     */
    private static function buildNoteSummary(array $serverBy, array $out, array $changedIds, array $returnedIds): string
    {
        $outBy = [];
        foreach ($out as $r) {
            $outBy[(string)$r['id']] = $r;
        }
        $lines = [];
        foreach ($returnedIds as $id) {
            $title = (string)(($serverBy[$id]['title'] ?? '') ?: '圈次');
            $lines[] = '退回交账：「' . $title . '」已关闭交账，请按说明修改后重新打开交账。';
        }
        foreach ($changedIds as $id) {
            if (!isset($serverBy[$id])) {
                $lines[] = '删除了圈次（id ' . $id . '）';
                continue;
            }
            if (!isset($outBy[$id])) {
                $title = (string)($serverBy[$id]['title'] ?? '圈次');
                $lines[] = '删除圈次：「' . $title . '」';
                continue;
            }
            $diff = self::diffRoundAmounts($serverBy[$id], $outBy[$id]);
            if ($diff !== []) {
                $title = (string)($outBy[$id]['title'] ?? $serverBy[$id]['title'] ?? '圈次');
                $lines[] = '修改「' . $title . '」：';
                foreach ($diff as $d) {
                    $lines[] = '· ' . $d;
                }
            }
        }
        return implode("\n", $lines);
    }

    /**
     * @param array<string,mixed> $before
     * @param array<string,mixed> $after
     * @return list<string>
     */
    private static function diffRoundAmounts(array $before, array $after): array
    {
        $lines = [];
        $bf = self::sumFreight($before);
        $af = self::sumFreight($after);
        if (abs($bf - $af) > 0.000001) {
            $lines[] = self::fmtChange('运费合计', $bf, $af);
        }
        $bi = self::sumInfoFee($before);
        $ai = self::sumInfoFee($after);
        if (abs($bi - $ai) > 0.000001) {
            $lines[] = self::fmtChange('信息费合计', $bi, $ai);
        }
        foreach (['油费' => '油费', '高速费' => '高速费', '其他费用' => '其他费用'] as $cat => $label) {
            $b = self::sumExpenseCat($before, $cat);
            $a = self::sumExpenseCat($after, $cat);
            if (abs($b - $a) > 0.000001) {
                $lines[] = self::fmtChange($label, $b, $a);
            }
        }
        $ba = self::sumAdvances($before);
        $aa = self::sumAdvances($after);
        if (abs($ba - $aa) > 0.000001) {
            $lines[] = self::fmtChange('现金支取', $ba, $aa);
        }
        // 明细级：标题变化的费用项
        $bItems = self::expenseMap($before);
        $aItems = self::expenseMap($after);
        foreach ($aItems as $key => $amt) {
            if (!isset($bItems[$key])) {
                $lines[] = '新增费用「' . $key . '」：' . self::money($amt);
            } elseif (abs($bItems[$key] - $amt) > 0.000001) {
                $lines[] = self::fmtChange('费用「' . $key . '」', $bItems[$key], $amt);
            }
        }
        foreach ($bItems as $key => $amt) {
            if (!isset($aItems[$key])) {
                $lines[] = '删除费用「' . $key . '」：原 ' . self::money($amt);
            }
        }
        return $lines;
    }

    /** @param array<string,mixed> $round */
    private static function sumFreight(array $round): float
    {
        $sum = 0.0;
        foreach (($round['routeLegs'] ?? []) as $leg) {
            if (is_array($leg)) {
                $sum += (float)($leg['freight'] ?? 0);
            }
        }
        return $sum;
    }

    /** @param array<string,mixed> $round */
    private static function sumInfoFee(array $round): float
    {
        $sum = 0.0;
        foreach (($round['routeLegs'] ?? []) as $leg) {
            if (is_array($leg)) {
                $sum += (float)($leg['infoFee'] ?? 0);
            }
        }
        return $sum;
    }

    /** @param array<string,mixed> $round */
    private static function sumExpenseCat(array $round, string $cat): float
    {
        $sum = 0.0;
        foreach (($round['expenses'] ?? []) as $e) {
            if (!is_array($e)) {
                continue;
            }
            if ((string)($e['category'] ?? '') === $cat) {
                $sum += (float)($e['amount'] ?? 0);
            }
        }
        return $sum;
    }

    /** @param array<string,mixed> $round */
    private static function sumAdvances(array $round): float
    {
        $sum = 0.0;
        foreach (($round['cashAdvances'] ?? []) as $a) {
            if (is_array($a)) {
                $sum += (float)($a['amount'] ?? 0);
            }
        }
        return $sum;
    }

    /** @param array<string,mixed> $round @return array<string,float> */
    private static function expenseMap(array $round): array
    {
        $map = [];
        foreach (($round['expenses'] ?? []) as $e) {
            if (!is_array($e)) {
                continue;
            }
            $cat = (string)($e['category'] ?? '');
            $title = trim((string)($e['title'] ?? ''));
            $key = ($cat !== '' ? $cat . '/' : '') . ($title !== '' ? $title : '未命名');
            $map[$key] = ($map[$key] ?? 0) + (float)($e['amount'] ?? 0);
        }
        return $map;
    }

    private static function fmtChange(string $label, float $before, float $after): string
    {
        $delta = $after - $before;
        $sign = $delta > 0 ? '+' : '';
        return $label . '：' . self::money($before) . ' → ' . self::money($after)
            . '（' . $sign . self::money($delta) . '）';
    }

    private static function money(float $v): string
    {
        return number_format($v, 2, '.', '');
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
        // 标记/取消已对账时清掉修改申请；内容修改则沿用服务端申请字段（由专用 API 改）
        if ($audited !== self::flag($server, 'isAudited') || !$reconciled) {
            $base['editRequestPending'] = false;
            $base['editRequestReason'] = '';
            $base['editRequestAt'] = 0;
        } else {
            $base['editRequestPending'] = self::flag($server, 'editRequestPending');
            $base['editRequestReason'] = (string)($server['editRequestReason'] ?? '');
            $base['editRequestAt'] = (int)($server['editRequestAt'] ?? 0);
        }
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
        unset(
            $round['isReconciled'],
            $round['isAudited'],
            $round['isSalarySettled'],
            $round['editRequestPending'],
            $round['editRequestReason'],
            $round['editRequestAt']
        );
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
