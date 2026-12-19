<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Learn;

/**
 * 轨迹记忆池（Phase 1）
 *
 * 按分组键归档玩家移动轨迹：
 *   - point:<刷怪点ID>  该点位共享的移动路线
 *   - type:<生物ID>     同类生物共享的移动路线
 *
 * 去重策略：相似轨迹（起点区域 + 主方向 + 高度变化档 + 长度档接近）视为同一条路线，
 * 用信息量更大的那条覆盖旧的，避免重复录制把记忆池撑爆。
 *
 * 每条轨迹以 JSONL 一行落盘；覆盖发生时重写整个文件，纯新增时追加一行。
 * 内存保留去重后的轨迹供 Phase 3 检索。
 */
final class TrajectoryStore
{
    /** @var array<string, Trajectory[]> 分组 → 去重后的轨迹列表 */
    private array $groups = [];

    /** @var array<string, int> 分组 → 轨迹总数（去重后） */
    private array $totals = [];

    /** @var array<string, array<string, int>> 分组 → 动作标记计数 */
    private array $actionCounts = [];

    /** @var array<string, array<string, string>> 分组 → 签名→轨迹ID（用于去重） */
    private array $signatures = [];

    /** 是否被覆盖过（需要重写落盘文件） */
    private bool $dirty = false;

    /** 起点网格边长（格）：同网格内视为同一起点区域（刷怪点附近活动范围有限，8格较合适） */
    private const ORIGIN_GRID = 8.0;

    /** 方向离散档数：360/12 = 30° 一档，保留不同上高台方向的同时合并近似路线 */
    private const DIR_BUCKETS = 12;

    public function __construct(
        private string $dataFile,
        private int $maxTrajectoriesPerGroup = 200,
        private bool $debug = false
    ) {
        $this->loadFromDisk();
    }

    /** 提交一条轨迹到它归属的所有分组 */
    public function push(Trajectory $traj): void
    {
        if ($traj->pointCount() < 2) {
            return; // 至少两个点才构成轨迹
        }
        $keys = $traj->getGroupKeys();
        if (empty($keys)) {
            return;
        }

        $sig = $this->signature($traj);
        $replacedAny = false;

        foreach ($keys as $key) {
            $existingId = $this->signatures[$key][$sig] ?? null;
            $existing = $existingId !== null ? $this->findById($key, $existingId) : null;

            if ($existing !== null) {
                // 相似轨迹：保留信息量更大的那条
                if ($this->quality($traj) <= $this->quality($existing)) {
                    continue; // 旧轨迹更好，丢弃新的（该分组）
                }
                $this->replace($key, $existingId, $traj);
                $this->signatures[$key][$sig] = $traj->getId();
                $replacedAny = true;
            } else {
                $this->groups[$key][] = $traj;
                $this->signatures[$key][$sig] = $traj->getId();
                $this->totals[$key] = ($this->totals[$key] ?? 0) + 1;
                $this->addActionCounts($key, $traj, 1);
                if (count($this->groups[$key]) > $this->maxTrajectoriesPerGroup) {
                    $this->evictOldest($key);
                }
            }
        }

        if ($replacedAny) {
            // 有覆盖：重写整个文件（旧行要删掉）。无覆盖：追加一行。
            $this->rewriteDisk();
        } else {
            $this->appendLine($traj->toJsonLine());
        }

        if ($this->debug) {
            \pocketmine\Server::getInstance()->getLogger()->info(
                "[MEBSpawner-Traj] 落盘轨迹 {$traj->getId()} 点数={$traj->pointCount()} 长度={$traj->getDistance()} "
                . "签名={$sig} " . ($replacedAny ? "(覆盖相似路线)" : "(新增)")
                . " 分组=" . implode(',', $keys)
            );
        }
    }

    /** 拉取某分组的轨迹统计摘要（Phase 3 检索入口） */
    public function pull(string $key): array
    {
        $actions = $this->actionCounts[$key] ?? [];
        arsort($actions);
        return [
            'group' => $key,
            'total' => $this->totals[$key] ?? 0,
            'top_actions' => array_slice($actions, 0, 6),
        ];
    }

    /** 取某分组最近若干条完整轨迹（Phase 3 匹配用） */
    public function recent(string $key, int $limit = 5): array
    {
        $list = $this->groups[$key] ?? [];
        if ($limit <= 0) {
            return [];
        }
        return array_slice($list, -$limit);
    }

    /** 所有分组的摘要 */
    public function summaries(): array
    {
        $result = [];
        foreach ($this->totals as $key => $total) {
            $result[$key] = $this->pull($key);
        }
        return $result;
    }

    public function groupCount(): int
    {
        return count($this->totals);
    }

    /** 轨迹总数（跨组累加，一条轨迹可能计入多组） */
    public function totalCount(): int
    {
        return array_sum($this->totals);
    }

    public function getPendingWrites(): int
    {
        return $this->dirty ? 1 : 0;
    }

    public function flush(): void
    {
        $this->dirty = false;
    }

    // ---------- 去重核心 ----------

    /**
     * 计算轨迹签名：起点网格 + 主方向档 + 高度变化档 + 长度档。
     * 签名相同视为"同一条路线的重复录制"。
     */
    private function signature(Trajectory $traj): string
    {
        $pts = $traj->getPoints();
        $sx = (float)($pts[0]['x'] ?? 0);
        $sy = (float)($pts[0]['y'] ?? 0);
        $sz = (float)($pts[0]['z'] ?? 0);

        // 有效终点：离起点最远的路点（绕圈轨迹用最远点作方向基准）
        $ex = $sx; $ez = $sz; $ey = $sy; $maxD = 0.0;
        foreach ($pts as $p) {
            $d = sqrt(((float)($p['x'] ?? 0) - $sx) ** 2 + ((float)($p['z'] ?? 0) - $sz) ** 2);
            if ($d > $maxD) {
                $maxD = $d;
                $ex = (float)($p['x'] ?? 0);
                $ez = (float)($p['z'] ?? 0);
                $ey = (float)($p['y'] ?? 0);
            }
        }

        $gx = (int)floor($sx / self::ORIGIN_GRID);
        $gz = (int)floor($sz / self::ORIGIN_GRID);
        $gy = (int)floor($sy / 3.0); // 高度按 3 格分档

        // 主方向离散到 16 档
        $angle = atan2($ez - $sz, $ex - $sx); // -π..π
        $dir = (int)round(($angle + M_PI) / (2 * M_PI) * self::DIR_BUCKETS) % self::DIR_BUCKETS;

        // 高度变化档：上/下/平（必须保留，用于区分上高台与下高台路线）
        $rise = $ey - $sy;
        $h = $rise > 1.5 ? 'U' : ($rise < -1.5 ? 'D' : 'F');

        // 不再按长度分档：同方向同高度变化的长/短路线视为同一条，用更完整的覆盖
        return "{$gx},{$gy},{$gz}|{$dir}|{$h}";
    }

    /** 轨迹信息量：点数为主，含跳跃加权 —— 用于相似时选更完整的那条 */
    private function quality(Trajectory $traj): float
    {
        return $traj->pointCount() + ($traj->hasJump() ? 8 : 0) + $traj->getDistance() * 0.1;
    }

    private function findById(string $key, string $id): ?Trajectory
    {
        foreach ($this->groups[$key] ?? [] as $t) {
            if ($t->getId() === $id) {
                return $t;
            }
        }
        return null;
    }

    /** 用新轨迹替换同 ID 的旧轨迹，并同步动作计数 */
    private function replace(string $key, string $oldId, Trajectory $new): void
    {
        $old = null;
        foreach ($this->groups[$key] as $i => $t) {
            if ($t->getId() === $oldId) {
                $old = $t;
                $this->groups[$key][$i] = $new;
                break;
            }
        }
        if ($old !== null) {
            $this->addActionCounts($key, $old, -1);
        }
        $this->addActionCounts($key, $new, 1);
        $this->dirty = true;
    }

    /** 淘汰最早的一条（保持容量上限） */
    private function evictOldest(string $key): void
    {
        $oldestIdx = 0;
        $oldestTick = PHP_INT_MAX;
        foreach ($this->groups[$key] as $i => $t) {
            if ($t->getStartTick() < $oldestTick) {
                $oldestTick = $t->getStartTick();
                $oldestIdx = $i;
            }
        }
        $removed = $this->groups[$key][$oldestIdx];
        $this->addActionCounts($key, $removed, -1);
        // 移除其签名映射
        $sig = $this->signature($removed);
        if (($this->signatures[$key][$sig] ?? null) === $removed->getId()) {
            unset($this->signatures[$key][$sig]);
        }
        array_splice($this->groups[$key], $oldestIdx, 1);
        $this->totals[$key] = max(0, ($this->totals[$key] ?? 1) - 1);
        $this->dirty = true;
    }

    private function addActionCounts(string $key, Trajectory $traj, int $delta): void
    {
        foreach ($traj->getPoints() as $p) {
            $action = (string)($p['action'] ?? '');
            if ($action === '') {
                continue;
            }
            $new = ($this->actionCounts[$key][$action] ?? 0) + $delta;
            if ($new <= 0) {
                unset($this->actionCounts[$key][$action]);
            } else {
                $this->actionCounts[$key][$action] = $new;
            }
        }
    }

    // ---------- 落盘 ----------

    /** 追加一行到 JSONL */
    private function appendLine(string $line): void
    {
        $dir = dirname($this->dataFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $fp = @fopen($this->dataFile, 'ab');
        if ($fp === false) {
            return;
        }
        fwrite($fp, $line . PHP_EOL);
        fclose($fp);
    }

    /** 覆盖发生：重写整个 JSONL（只保留去重后的轨迹） */
    private function rewriteDisk(): void
    {
        $dir = dirname($this->dataFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $seen = [];
        $lines = [];
        foreach ($this->groups as $list) {
            foreach ($list as $t) {
                $id = $t->getId();
                if (isset($seen[$id])) {
                    continue; // 同一轨迹属于多组，只写一次
                }
                $seen[$id] = true;
                $lines[] = $t->toJsonLine();
            }
        }
        $tmp = $this->dataFile . '.tmp';
        $fp = @fopen($tmp, 'wb');
        if ($fp === false) {
            return;
        }
        foreach ($lines as $line) {
            fwrite($fp, $line . PHP_EOL);
        }
        fclose($fp);
        @rename($tmp, $this->dataFile);
        $this->dirty = false;
    }

    /** 启动时从 JSONL 恢复统计与最近轨迹（同时做去重） */
    private function loadFromDisk(): void
    {
        if (!is_file($this->dataFile)) {
            return;
        }
        $fp = @fopen($this->dataFile, 'rb');
        if ($fp === false) {
            return;
        }
        $lines = [];
        while (($line = fgets($fp)) !== false) {
            $line = trim($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        fclose($fp);

        // 先收集（重复的用 quality 大的覆盖），再统一重建索引
        $pool = []; // id => Trajectory（全局去重）
        foreach ($lines as $line) {
            $data = json_decode($line, true);
            if (!is_array($data)) {
                continue;
            }
            $traj = Trajectory::fromArray($data);
            if ($traj->pointCount() < 2) {
                continue;
            }
            $id = $traj->getId();
            if (!isset($pool[$id]) || $this->quality($traj) > $this->quality($pool[$id])) {
                $pool[$id] = $traj;
            }
        }

        // 按签名再做一次"同路线"去重（兼容历史重复数据）
        $sigKeep = []; // 分组 => 签名 => id
        foreach ($pool as $traj) {
            $sig = $this->signature($traj);
            foreach ($traj->getGroupKeys() as $key) {
                $keepId = $sigKeep[$key][$sig] ?? null;
                if ($keepId === null) {
                    $sigKeep[$key][$sig] = $traj->getId();
                } elseif (isset($pool[$keepId]) && $this->quality($traj) > $this->quality($pool[$keepId])) {
                    unset($pool[$keepId]); // 新路线更优，旧的整条淘汰
                    $sigKeep[$key][$sig] = $traj->getId();
                }
            }
        }

        // 重建分组索引
        foreach ($pool as $traj) {
            $sig = $this->signature($traj);
            foreach ($traj->getGroupKeys() as $key) {
                $this->groups[$key][] = $traj;
                $this->signatures[$key][$sig] = $traj->getId();
                $this->totals[$key] = ($this->totals[$key] ?? 0) + 1;
                $this->addActionCounts($key, $traj, 1);
            }
        }

        // 若加载时淘汰了重复项，回写文件让落盘与内存一致
        if (count($pool) < count($lines)) {
            $this->rewriteDisk();
        }
    }
}
