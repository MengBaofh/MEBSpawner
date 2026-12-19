<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Learn;

/**
 * 一条「轨迹」（episode）
 *
 * Trajectory 记录一名玩家在 custom 刷怪点附近从进入到离开的**连续移动路线**，
 * 是轨迹模仿（Phase 3）的原始素材。
 *
 * 每个路点（point）结构：
 *   t      => 相对起点的 tick 偏移（重放时按此还原节奏）
 *   x,y,z  => 坐标
 *   yaw    => 朝向（度）
 *   ground => 是否在地面
 *   sprint => 是否冲刺
 *   swim   => 是否游泳
 *   action => walk|jump|fall|sprint|swim（动作标记，Phase 3 用来插 JumpAction）
 */
final class Trajectory
{
    public const ACT_WALK = 'walk';
    public const ACT_JUMP = 'jump';
    public const ACT_FALL = 'fall';
    public const ACT_SPRINT = 'sprint';
    public const ACT_SWIM = 'swim';

    /**
     * @param string $id           唯一 ID（玩家名_起始tick）
     * @param string $world        世界名
     * @param string $player       玩家名
     * @param int    $startTick    起始 tick
     * @param int    $endTick      结束 tick
     * @param array  $points       路点列表
     * @param array  $groupKeys    归属分组键（point:<id> / type:<mob>）
     * @param float  $distance     轨迹总长度（格）
     */
    public function __construct(
        private string $id,
        private string $world,
        private string $player,
        private int $startTick,
        private int $endTick,
        private array $points,
        private array $groupKeys = [],
        private float $distance = 0.0
    ) {}

    public function getId(): string { return $this->id; }
    public function getWorld(): string { return $this->world; }
    public function getPlayer(): string { return $this->player; }
    public function getStartTick(): int { return $this->startTick; }
    public function getEndTick(): int { return $this->endTick; }
    public function getPoints(): array { return $this->points; }
    public function getGroupKeys(): array { return $this->groupKeys; }
    public function getDistance(): float { return $this->distance; }
    public function pointCount(): int { return count($this->points); }
    public function durationTicks(): int { return max(0, $this->endTick - $this->startTick); }

    /** 起点坐标 */
    public function startPos(): array
    {
        $p = $this->points[0] ?? null;
        if ($p === null) {
            return [0.0, 0.0, 0.0];
        }
        return [(float)($p['x'] ?? 0), (float)($p['y'] ?? 0), (float)($p['z'] ?? 0)];
    }

    /** 终点坐标 */
    public function endPos(): array
    {
        $p = $this->points[count($this->points) - 1] ?? null;
        if ($p === null) {
            return [0.0, 0.0, 0.0];
        }
        return [(float)($p['x'] ?? 0), (float)($p['y'] ?? 0), (float)($p['z'] ?? 0)];
    }

    /** 轨迹中是否含跳跃动作 */
    public function hasJump(): bool
    {
        foreach ($this->points as $p) {
            if (($p['action'] ?? '') === self::ACT_JUMP) {
                return true;
            }
        }
        return false;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'world' => $this->world,
            'player' => $this->player,
            'start_tick' => $this->startTick,
            'end_tick' => $this->endTick,
            'duration_ticks' => $this->durationTicks(),
            'distance' => round($this->distance, 2),
            'points' => $this->points,
            'groups' => $this->groupKeys,
        ];
    }

    /** 从 JSONL 的一行还原 */
    public static function fromArray(array $data): self
    {
        $rawPoints = $data['points'] ?? [];
        $points = [];
        if (is_array($rawPoints)) {
            foreach ($rawPoints as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $points[] = [
                    't' => (int)($p['t'] ?? 0),
                    'x' => round((float)($p['x'] ?? 0), 3),
                    'y' => round((float)($p['y'] ?? 0), 3),
                    'z' => round((float)($p['z'] ?? 0), 3),
                    'yaw' => round((float)($p['yaw'] ?? 0), 1),
                    'ground' => (bool)($p['ground'] ?? false),
                    'sprint' => (bool)($p['sprint'] ?? false),
                    'swim' => (bool)($p['swim'] ?? false),
                    'action' => (string)($p['action'] ?? self::ACT_WALK),
                ];
            }
        }
        $groups = $data['groups'] ?? [];
        return new self(
            (string)($data['id'] ?? ''),
            (string)($data['world'] ?? ''),
            (string)($data['player'] ?? ''),
            (int)($data['start_tick'] ?? 0),
            (int)($data['end_tick'] ?? 0),
            $points,
            is_array($groups) ? array_values($groups) : [],
            (float)($data['distance'] ?? 0.0)
        );
    }

    /** 序列化为 JSONL 一行 */
    public function toJsonLine(): string
    {
        return json_encode($this->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
