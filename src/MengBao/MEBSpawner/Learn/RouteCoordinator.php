<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Learn;

use MengBao\MEBMobAI\Entity\AIEntity;
use pocketmine\entity\Entity;
use pocketmine\math\Vector3;
use pocketmine\Server;

/**
 * 路线重放集中协调器（Phase 3 性能优化）
 *
 * 旧模式：每只怪每 check-interval 各自调用 matcher->match()——都要遍历全部候选轨迹做
 * 筛选（重活）。N 只怪追同一目标 = N 次重复筛选，且生成时间接近的怪计数同步，容易
 * 在同一 tick 集中计算造成卡顿。
 *
 * 新模式（目标驱动）：
 *   1. 行为仍在 IDLE 时按自己的 check-interval（带随机相位错峰）向本协调器"报名"；
 *   2. 协调器每 tick 收集报名，按 (分组键, 目标实体, 方向桶) 聚合；
 *   3. 每组只做一次 pick()（重活：候选筛选），得到选中的轨迹；
 *   4. 组内每只怪各自 alignTo()（轻活：按自己位置对齐）+ 注入动作队列。
 *
 * 效果：筛选次数从"每怪一次"降到"每组一次"；方向桶保证不同方位的怪不会共用
 * 一条朝向错误的路线；每 tick 处理组数有上限，进一步削峰。
 */
final class RouteCoordinator
{
    private static ?RouteCoordinator $instance = null;

    /** @var array<int, RouteReplayBehavior> entityId => behavior 已注册的路线重放行为 */
    private array $behaviors = [];

    /** @var array<int, RouteReplayBehavior> entityId => behavior 本轮待处理报名 */
    private array $pending = [];

    private ?TrajectoryMatcher $matcher = null;

    /** 每 tick 最多处理多少组，防止单 tick 计算尖峰 */
    private int $maxGroupsPerTick = 8;

    private bool $debug = false;

    /** 方向桶数量（12 档，每档 30°） */
    private const DIR_BUCKETS = 12;

    // 累计统计（供 /mebsp trajphase3 展示）
    private int $statRegistered = 0;
    private int $statSubmits = 0;
    private int $statSelects = 0;
    private int $statApplied = 0;
    private int $statLastGroups = 0;

    private function __construct() {}

    public static function init(TrajectoryMatcher $matcher, int $maxGroupsPerTick, bool $debug): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        $self = self::$instance;
        $self->matcher = $matcher;
        $self->maxGroupsPerTick = max(1, $maxGroupsPerTick);
        $self->debug = $debug;
        return $self;
    }

    public static function getInstance(): ?self
    {
        return self::$instance;
    }

    public static function shutdown(): void
    {
        if (self::$instance !== null) {
            self::$instance->behaviors = [];
            self::$instance->pending = [];
            self::$instance->matcher = null;
        }
        self::$instance = null;
    }

    /** 行为构造时注册 */
    public function register(RouteReplayBehavior $behavior): void
    {
        $this->behaviors[$behavior->getEntity()->getId()] = $behavior;
        $this->statRegistered++;
    }

    public function unregister(int $entityId): void
    {
        unset($this->behaviors[$entityId]);
        unset($this->pending[$entityId]);
    }

    /** 行为在 IDLE 到点时报名，等待协调器统一处理 */
    public function submit(RouteReplayBehavior $behavior): void
    {
        $id = $behavior->getEntity()->getId();
        $this->pending[$id] = $behavior;
        $this->statSubmits++;
    }

    /** 由 Main 每 tick 调度 */
    public function tick(): void
    {
        if ($this->matcher === null || $this->pending === []) {
            return;
        }

        // 1) 取出本轮报名，过滤失效实体与目标
        $requests = [];
        foreach ($this->pending as $id => $behavior) {
            unset($this->pending[$id]); // 取出，未处理的会在分帧时重新投递
            $entity = $behavior->getEntity();
            if ($entity->isClosed() || !$entity->isAlive()) {
                unset($this->behaviors[$id]);
                continue;
            }
            $target = $behavior->getRoutingTarget();
            if ($target === null || $target->isClosed() || !$target->isAlive()) {
                $behavior->markNotPending();
                continue;
            }
            $requests[] = ['behavior' => $behavior, 'target' => $target];
        }
        if ($requests === []) {
            return;
        }

        // 2) 按 (分组键, 目标实体, 方向桶) 聚合
        $groups = [];
        foreach ($requests as $req) {
            /** @var RouteReplayBehavior $behavior */
            $behavior = $req['behavior'];
            /** @var Entity $target */
            $target = $req['target'];
            $key = $behavior->getGroupKey() . '|' . $target->getId() . '|'
                . $this->directionBucket($behavior->getEntity()->getPosition(), $target->getPosition());
            $groups[$key][] = $req;
        }
        $this->statLastGroups = count($groups);

        // 3) 分帧处理：每 tick 最多 maxGroupsPerTick 组，其余重新投递到下一 tick
        $processed = 0;
        foreach ($groups as $members) {
            if ($processed >= $this->maxGroupsPerTick) {
                foreach ($members as $req) {
                    $this->submit($req['behavior']);
                }
                continue;
            }
            $processed++;
            $this->processGroup($members);
        }
    }

    /**
     * 处理一组：一次 pick（重活）+ 组内每只怪各自 alignTo（轻活）
     * @param array<int, array{behavior: RouteReplayBehavior, target: Entity}> $members
     */
    private function processGroup(array $members): void
    {
        /** @var RouteReplayBehavior $rep */
        $rep = $members[0]['behavior'];
        /** @var Entity $repTarget */
        $repTarget = $members[0]['target'];
        $rp = $rep->getEntity()->getPosition();
        $rt = $repTarget->getPosition();

        // 重活：整组只筛选一次
        $picked = $this->matcher !== null
            ? $this->matcher->pick($rep->getGroupKey(), $rp->x, $rp->y, $rp->z, $rt->x, $rt->y, $rt->z)
            : null;
        $this->statSelects++;
        if ($picked === null) {
            // 没匹配到轨迹：本组全部退回 IDLE，等下一轮报名
            foreach ($members as $req) {
                $req['behavior']->markNotPending();
            }
            return;
        }

        /** @var Trajectory $traj */
        $traj = $picked['trajectory'];
        $endpointIndex = (int)$picked['endpoint_index'];
        $score = (float)$picked['score'];

        // 轻活：每只怪按自己的位置与目标对齐，各自注入队列
        foreach ($members as $req) {
            /** @var RouteReplayBehavior $behavior */
            $behavior = $req['behavior'];
            /** @var Entity $target */
            $target = $req['target'];
            $bp = $behavior->getEntity()->getPosition();
            $tp = $target->getPosition();
            $points = $this->matcher !== null
                ? $this->matcher->alignTo($traj, $endpointIndex, $bp->x, $bp->y, $bp->z, $tp->x, $tp->y, $tp->z)
                : [];
            $behavior->applyReplay($points, $endpointIndex, $target, $traj->getId(), $score);
            $this->statApplied++;
        }

        if ($this->debug) {
            $server = Server::getInstance();
            $server->getLogger()->info(
                "[MEBSpawner-Coordinator] 组 {$rep->getGroupKey()} → {$traj->getId()} "
                . "筛选1次 / 注入" . count($members) . "只 (score={$score})"
            );
        }
    }

    /** 把怪→目标的方向量化成 12 档，避免不同方位共用一条朝向错误的路线 */
    private function directionBucket(Vector3 $from, Vector3 $to): int
    {
        $angle = atan2($to->z - $from->z, $to->x - $from->x);
        return (int)floor((($angle + M_PI) / (2 * M_PI)) * self::DIR_BUCKETS) % self::DIR_BUCKETS;
    }

    /** @return array<string, int|bool> */
    public function getStats(): array
    {
        return [
            'registered' => count($this->behaviors),
            'pending' => count($this->pending),
            'submits' => $this->statSubmits,
            'selects' => $this->statSelects,
            'applied' => $this->statApplied,
            'last_groups' => $this->statLastGroups,
            'coordinated' => $this->matcher !== null,
            'max_groups_per_tick' => $this->maxGroupsPerTick,
        ];
    }
}
