<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Learn;

/**
 * 轨迹匹配与对齐器（Phase 2）
 *
 * 给定「怪当前位置 → 目标位置」，从某分组的已录制轨迹里挑一条最匹配的，
 * 把它旋转+缩放+平移对齐成怪可重放的路线：
 *
 *   1. 有效终点：若轨迹起终点太近（绕圈轨迹），改用离起点最远的路点
 *   2. 打分：方向夹角 cosθ × 长度接近度，取最高且超阈值者
 *   3. 对齐：把「起点→有效终点」旋到「怪→目标」，按距离比缩放，平移到怪位置；
 *      Y 保持相对高度（跳跃高度是绝对的，不缩放），时间与动作标记原样保留
 *
 * 输出的 points 直接可供 Phase 3 转成 MoveToAction / JumpAction 序列。
 */
final class TrajectoryMatcher
{
    public function __construct(
        private TrajectoryStore $store,
        private float $minScore = 0.3,
        private float $minEndpointDist = 2.0,
        private float $minScale = 0.25,
        private float $maxScale = 4.0,
        private int $candidates = 20
    ) {}

    /**
     * 在分组内找最匹配轨迹并对齐到目标（完整流程 = pick + alignTo）。
     * 供命令预览 / 单体独立使用；集中协调器走 pick + alignTo 以共享筛选结果。
     *
     * @return array{
     *   trajectory: Trajectory,
     *   score: float,
     *   angle_deg: float,
     *   scale: float,
     *   endpoint_index: int,
     *   points: array<int, array<string, mixed>>
     * }|null 无合适轨迹时返回 null
     */
    public function match(
        string $group,
        float $mx, float $my, float $mz,
        float $tx, float $ty, float $tz
    ): ?array {
        $picked = $this->pick($group, $mx, $my, $mz, $tx, $ty, $tz);
        if ($picked === null) {
            return null;
        }
        $points = $this->alignTo(
            $picked['trajectory'],
            (int)$picked['endpoint_index'],
            $mx, $my, $mz,
            $tx, $ty, $tz
        );
        return [
            'trajectory' => $picked['trajectory'],
            'score' => $picked['score'],
            'angle_deg' => round(rad2deg($picked['angle']), 1),
            'scale' => $picked['scale'],
            'endpoint_index' => (int)$picked['endpoint_index'],
            'points' => $points,
        ];
    }

    /**
     * 重活：只在分组内筛选"选哪条轨迹"，不做坐标对齐。
     * 同一目标 / 同一方向的一组怪只需执行一次，结果（轨迹 + 有效终点 + 得分）
     * 可共享给组内每只怪，各怪再用 alignTo 按自己的位置对齐。
     *
     * @return array{
     *   trajectory: Trajectory,
     *   score: float,
     *   angle: float,
     *   scale: float,
     *   endpoint_index: int
     * }|null 无合适轨迹时返回 null
     */
    public function pick(
        string $group,
        float $mx, float $my, float $mz,
        float $tx, float $ty, float $tz,
        array $excludeIds = []
    ): ?array {
        $vx = $tx - $mx;
        $vz = $tz - $mz;
        $vlen = sqrt($vx * $vx + $vz * $vz);
        if ($vlen < 1e-6) {
            return null; // 怪已在目标位置，无需轨迹
        }

        // 目标与怪的高度差：>0 表示目标在上方（需要上高台路线），<0 表示在下方
        $targetRise = $ty - $my;

        $exclude = array_fill_keys($excludeIds, true);
        $best = null;
        $bestScore = -1.0;
        foreach ($this->store->recent($group, $this->candidates) as $traj) {
            // 跳过被拉黑的路线（卡住自动换路线）
            if (isset($exclude[$traj->getId()])) {
                continue;
            }
            $candidate = $this->evaluate($traj, $mx, $mz, $vx, $vz, $vlen, $targetRise);
            if ($candidate === null) {
                continue;
            }
            if ($candidate['score'] > $bestScore) {
                $bestScore = $candidate['score'];
                $best = $candidate;
            }
        }

        if ($best === null || $best['score'] < $this->minScore) {
            return null;
        }

        return [
            'trajectory' => $best['traj'],
            'score' => round($best['score'], 4),
            'angle' => $best['angle'],
            'scale' => $best['scale'],
            'endpoint_index' => (int)$best['endpoint_index'],
        ];
    }

    /**
     * 轻活：把已选中的轨迹按"某只怪自己的位置 → 目标"对齐成路点。
     * 角度/缩放按本怪与目标重新计算（所以同组共享 pick 结果也不会跑偏方向）；
     * 真正昂贵的候选筛选不在这里，可安全地对每只怪各调一次。
     *
     * @return array<int, array<string, mixed>>
     */
    public function alignTo(
        Trajectory $traj,
        int $endpointIndex,
        float $mx, float $my, float $mz,
        float $tx, float $ty, float $tz
    ): array {
        $points = $traj->getPoints();
        $n = count($points);
        if ($n < 2) {
            return [];
        }
        $sx = (float)($points[0]['x'] ?? 0);
        $sz = (float)($points[0]['z'] ?? 0);
        $endIdx = ($endpointIndex >= 0 && $endpointIndex < $n) ? $endpointIndex : $n - 1;
        $ex = (float)($points[$endIdx]['x'] ?? 0);
        $ez = (float)($points[$endIdx]['z'] ?? 0);
        $dx = $ex - $sx;
        $dz = $ez - $sz;
        $dlen = sqrt($dx * $dx + $dz * $dz);
        $vx = $tx - $mx;
        $vz = $tz - $mz;
        $vlen = sqrt($vx * $vx + $vz * $vz);
        if ($dlen < 1e-6 || $vlen < 1e-6) {
            return [];
        }

        // 与 evaluate 中相同的角度/缩放公式，保证 match 与 pick+alignTo 结果一致
        $angle = atan2($vz, $vx) - atan2($dz, $dx);
        $scale = max($this->minScale, min($this->maxScale, $vlen / $dlen));

        return $this->align($traj, $endIdx, $mx, $my, $mz, $ty, $angle, $scale);
    }

    /**
     * 对单条轨迹打分，返回对齐所需参数
     * @return array{score: float, angle: float, scale: float, endpoint_index: int, traj: Trajectory}|null
     */
    private function evaluate(
        Trajectory $traj,
        float $mx, float $mz,
        float $vx, float $vz, float $vlen,
        float $targetRise
    ): ?array {
        $points = $traj->getPoints();
        $n = count($points);
        if ($n < 2) {
            return null;
        }
        $sx = (float)($points[0]['x'] ?? 0);
        $sz = (float)($points[0]['z'] ?? 0);

        // 有效终点：起终点太近就用离起点最远的路点（绕圈轨迹的方向基准）
        $endIdx = $n - 1;
        $ex = (float)($points[$endIdx]['x'] ?? 0);
        $ez = (float)($points[$endIdx]['z'] ?? 0);
        $dlen = sqrt(($ex - $sx) ** 2 + ($ez - $sz) ** 2);
        if ($dlen < $this->minEndpointDist) {
            $maxDist = -1.0;
            for ($i = 1; $i < $n; $i++) {
                $px = (float)($points[$i]['x'] ?? 0);
                $pz = (float)($points[$i]['z'] ?? 0);
                $dist = sqrt(($px - $sx) ** 2 + ($pz - $sz) ** 2);
                if ($dist > $maxDist) {
                    $maxDist = $dist;
                    $endIdx = $i;
                    $ex = $px;
                    $ez = $pz;
                }
            }
            $dlen = $maxDist;
        }
        if ($dlen < 1e-6) {
            return null; // 完全原地，无法作为方向基准
        }

        $dx = $ex - $sx;
        $dz = $ez - $sz;
        $cos = ($dx * $vx + $dz * $vz) / ($dlen * $vlen);
        $cos = max(-1.0, min(1.0, $cos));

        // 缩放比：目标直线距离 / 轨迹有效直线距离，限制范围避免极端拉伸
        $rawScale = $vlen / $dlen;
        $scale = max($this->minScale, min($this->maxScale, $rawScale));

        // 方向分（cos<0 直接判 0）+ 长度接近度（scale 越接近 1 越好）
        $dirScore = max(0.0, $cos);
        $lenScore = exp(-abs(log($scale)) * 0.6);

        // 垂直匹配：目标高于怪时，优先选净上升的轨迹；目标低时反之。
        // 轨迹有效终点相对起点的高度差：
        $rise = (float)($points[$endIdx]['y'] ?? 0) - (float)($points[0]['y'] ?? 0);
        $verticalScore = $this->verticalMatch($rise, $targetRise);

        // 水平方向决定"往哪走"，垂直方向决定"能不能上去"。
        // 垂直不匹配时重罚（乘 0.15），避免选到"下高台/平绕圈"轨迹导致怪跑到玩家正下方。
        $score = $dirScore * (0.5 + 0.5 * $lenScore) * $verticalScore;

        $angle = atan2($vz, $vx) - atan2($dz, $dx);

        return [
            'score' => $score,
            'angle' => $angle,
            'scale' => $scale,
            'endpoint_index' => $endIdx,
            'traj' => $traj,
        ];
    }

    /**
     * 垂直匹配打分：比较轨迹净高差与目标需要的高度差。
     * 返回 0~1，越接近 1 越匹配；方向相反（要上却录的下）重罚。
     */
    private function verticalMatch(float $trajRise, float $targetRise): float
    {
        // 目标基本水平：轨迹也接近水平的更合适，但上升轨迹仍可用（爬上去再走）
        if (abs($targetRise) < 1.5) {
            return abs($trajRise) < 3.0 ? 1.0 : 0.55;
        }
        // 符号相反（目标在上但轨迹是下降，或反之）：重罚
        if (($targetRise > 0 && $trajRise < -0.5) || ($targetRise < 0 && $trajRise > 0.5)) {
            return 0.15;
        }
        // 同号：幅度越接近越好
        $need = abs($targetRise);
        $got = abs($trajRise);
        if ($got < 0.5) {
            return 0.35; // 目标要爬升但轨迹是平的
        }
        $ratio = min($need, $got) / max($need, $got);
        return 0.55 + 0.45 * $ratio;
    }

    /**
     * 把轨迹对齐到「怪位置为起点、目标方向为朝向」
     *
     * @return array<int, array<string, mixed>>
     */
    private function align(
        Trajectory $traj,
        int $endpointIndex,
        float $mx, float $my, float $mz,
        float $ty,
        float $angle, float $scale
    ): array {
        $points = $traj->getPoints();
        $sx = (float)($points[0]['x'] ?? 0);
        $sy = (float)($points[0]['y'] ?? 0);
        $sz = (float)($points[0]['z'] ?? 0);
        $ca = cos($angle);
        $sa = sin($angle);

        // Y 对齐：让有效终点的高度命中目标高度 ty，起点为怪的高度 my。
        // 这样目标在高台时，路线终点就落在高台上，而不是简单套用相对高度落到地下。
        $trajEndY = (float)($points[$endpointIndex]['y'] ?? $sy);
        $trajRise = $trajEndY - $sy;
        // 把轨迹的相对高度按比例缩放，使终点落差≈目标落差；幅度过小时不强拉
        $yScale = ($trajRise !== 0.0 && abs($trajRise) >= 0.5)
            ? max(0.25, min(4.0, ($ty - $my) / $trajRise))
            : 1.0;

        $aligned = [];
        foreach ($points as $i => $p) {
            $rx = (float)($p['x'] ?? 0) - $sx;
            $ry = (float)($p['y'] ?? 0) - $sy;
            $rz = (float)($p['z'] ?? 0) - $sz;
            // 水平旋转 + 缩放；Y 按 yScale 缩放后叠加到怪的高度
            $nx = $mx + ($rx * $ca - $rz * $sa) * $scale;
            $nz = $mz + ($rx * $sa + $rz * $ca) * $scale;
            $ny = $my + $ry * $yScale;

            $aligned[] = [
                'i' => $i,
                't' => (int)($p['t'] ?? 0),
                'x' => round($nx, 2),
                'y' => round($ny, 2),
                'z' => round($nz, 2),
                'yaw' => (float)($p['yaw'] ?? 0),
                'ground' => (bool)($p['ground'] ?? false),
                'sprint' => (bool)($p['sprint'] ?? false),
                'swim' => (bool)($p['swim'] ?? false),
                'action' => (string)($p['action'] ?? Trajectory::ACT_WALK),
                'endpoint' => ($i === $endpointIndex),
            ];
        }
        return $aligned;
    }
}
