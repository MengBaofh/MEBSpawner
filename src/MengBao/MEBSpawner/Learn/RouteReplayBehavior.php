<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Learn;

use MengBao\MEBMobAI\Behavior\LearnedBehavior;
use MengBao\MEBMobAI\Component\MobAIManager;
use MengBao\MEBMobAI\Entity\AIEntity;
use pocketmine\entity\Entity;
use pocketmine\math\Vector3;
use pocketmine\Server;

/**
 * 路线重放行为（Phase 3）
 *
 * 继承 LearnedBehavior（priority=20），由刷怪点插件挂到自定义生物上。
 * 状态机：
 *   IDLE    —— 每 checkInterval tick 读取基础行为已锁定的目标（玩家/村民等任意 target_types）；
 *              有目标就匹配一条学习路线，不再限定"附近有玩家"
 *   REPLAY  —— 把对齐路点聚合成 RouteMoveAction 注入动作队列，等执行完
 *   COOLDOWN—— 队列跑完或目标丢失后冷却，避免反复重匹配抖动
 *
 * 不直接写 motion：运动控制权交给动作队列（最后执行、最高优先）。
 * 队列清空后，priority=0 的 MobAIComponent 基础行为自动接管追击。
 */
final class RouteReplayBehavior extends LearnedBehavior
{
    private const ST_IDLE = 0;
    private const ST_REPLAY = 1;
    private const ST_COOLDOWN = 2;

    private int $state = self::ST_IDLE;
    private int $checkCounter = 0;
    private int $cooldown = 0;
    private int $replayTicks = 0;
    private ?Entity $target = null;
    private ?string $currentRouteId = null;

    /** 已向协调器报名、等待本轮统一处理（避免重复报名） */
    private bool $pending = false;

    // 卡住自动换路线
    private bool $stuckSwitchEnabled = true;
    private int $stuckCheckTicks = 60;
    private float $stuckMinMove = 0.5;
    private int $stuckBlacklistTicks = 600;
    private int $stuckMaxBlacklist = 4;
    /** @var array<string, int> routeId => 解禁 tick */
    private array $routeBlacklist = [];
    private int $stuckCheckCounter = 0;
    private ?Vector3 $lastStuckPos = null;
    /** 卡住后强制走单体重选（带排除列表），不参与集中调度 */
    private bool $forceSolo = false;

    public function __construct(
        AIEntity $entity,
        private TrajectoryMatcher $matcher,
        private string $groupKey,
        private float $speed = 1.0,
        private float $jumpHeight = 0.5,
        private int $checkInterval = 20,
        private int $cooldownTicks = 60,
        private int $maxReplayTicks = 400,
        private float $waypointSpacing = 2.5,
        private int $maxWaypoints = 8,
        bool $stuckSwitchEnabled = true,
        int $stuckCheckTicks = 60,
        float $stuckMinMove = 0.5,
        int $stuckBlacklistTicks = 600,
        int $stuckMaxBlacklist = 4
    ) {
        parent::__construct($entity);
        // 动作队列默认容量 10，路线动作可能接近上限；适当提高
        $entity->setMaxActionQueueSize(max(10, $maxWaypoints + 2));

        $this->stuckSwitchEnabled = $stuckSwitchEnabled;
        $this->stuckCheckTicks = max(20, $stuckCheckTicks);
        $this->stuckMinMove = max(0.05, $stuckMinMove);
        $this->stuckBlacklistTicks = max(0, $stuckBlacklistTicks);
        $this->stuckMaxBlacklist = max(1, $stuckMaxBlacklist);
        $this->stuckCheckCounter = $this->stuckCheckTicks;

        // 随机相位错峰：避免同一批生成的怪在同一 tick 集中报名/计算
        $this->checkCounter = $checkInterval > 1 ? mt_rand(1, $checkInterval) : 1;

        // 注册到集中协调器：由它聚合同目标同方向的怪，共享轨迹筛选
        RouteCoordinator::getInstance()?->register($this);
    }

    public function getName(): string
    {
        return "RouteReplay";
    }

    public function update(): void
    {
        if ($this->entity->isClosed() || !$this->entity->isAlive()) {
            RouteCoordinator::getInstance()?->unregister($this->entity->getId());
            return;
        }

        switch ($this->state) {
            case self::ST_IDLE:
                // 不再各自筛选轨迹，改为向协调器报名；由它按目标+方向聚合后统一处理
                if (--$this->checkCounter <= 0) {
                    $this->checkCounter = $this->checkInterval;
                    // 卡住后强制走单体重选：带排除列表选一条新路线，不参与集中调度
                    if ($this->forceSolo) {
                        $this->forceSolo = false;
                        $this->tryStartReplaySolo();
                        break;
                    }
                    $coordinator = RouteCoordinator::getInstance();
                    if ($coordinator !== null) {
                        // 集中模式：报名，由协调器按目标聚合同组怪共享筛选
                        if (!$this->pending) {
                            $this->pending = true;
                            $coordinator->submit($this);
                        }
                    } else {
                        // 回退单体模式（coordinated: false）：自己筛选并对齐
                        $this->tryStartReplaySolo();
                    }
                }
                break;

            case self::ST_REPLAY:
                // 基础行为(0)每 tick 先写状态，学习行为(20)后写覆盖：重放期间须持续上报
                $this->entity->setAIStateLabel('§b寻路中');
                $this->replayTicks++;
                // 卡住检测：长时间原地不动则拉黑当前路线，换一条重选
                if ($this->stuckSwitchEnabled && $this->checkStuck()) {
                    break;
                }
                $queueDone = $this->entity->getActionQueueSize() === 0
                    && $this->entity->getCurrentAction() === null;
                $targetLost = $this->target === null
                    || $this->target->isClosed()
                    || !$this->target->isAlive();
                if ($queueDone || $targetLost || $this->replayTicks >= $this->maxReplayTicks) {
                    // 队列跑完/超时/目标丢失：清干净，回退基础行为并冷却
                    $this->entity->clearActions();
                    $this->target = null;
                    $this->currentRouteId = null;
                    $this->state = self::ST_COOLDOWN;
                    $this->cooldown = $this->cooldownTicks;
                }
                break;

            case self::ST_COOLDOWN:
                if (--$this->cooldown <= 0) {
                    $this->state = self::ST_IDLE;
                }
                break;
        }
    }

    /**
     * 卡住检测：每 stuckCheckTicks 采样一次位置，水平位移小于 stuckMinMove 视为停滞。
     * 停滞时把当前路线拉黑（带解禁 tick），清队列、标记强制单体重选，进入冷却。
     *
     * @return bool 是否判定为卡住并已处理
     */
    private function checkStuck(): bool
    {
        if (--$this->stuckCheckCounter > 0) {
            return false;
        }
        $this->stuckCheckCounter = $this->stuckCheckTicks;
        $now = Server::getInstance()->getTick();

        $pos = $this->entity->getPosition();
        if ($this->lastStuckPos === null) {
            $this->lastStuckPos = $pos;
            return false;
        }
        $dx = $pos->x - $this->lastStuckPos->x;
        $dz = $pos->z - $this->lastStuckPos->z;
        $moved = sqrt($dx * $dx + $dz * $dz);
        $this->lastStuckPos = $pos;
        if ($moved >= $this->stuckMinMove) {
            return false; // 有位移，不算卡住
        }

        // 判定卡住：拉黑当前路线
        if ($this->currentRouteId !== null) {
            $this->routeBlacklist[$this->currentRouteId] = $now + $this->stuckBlacklistTicks;
            // 限制容量：移除解禁时间最早的条目
            while (count($this->routeBlacklist) > $this->stuckMaxBlacklist) {
                $oldestId = null;
                $oldestTick = PHP_INT_MAX;
                foreach ($this->routeBlacklist as $id => $unlockTick) {
                    if ($unlockTick < $oldestTick) {
                        $oldestTick = $unlockTick;
                        $oldestId = $id;
                    }
                }
                if ($oldestId === null) break;
                unset($this->routeBlacklist[$oldestId]);
            }
        }
        if ($this->isDebug()) {
            Server::getInstance()->getLogger()->info(
                "[MEBSpawner-Route] 卡住，拉黑路线 {$this->currentRouteId} → 换路线重选 (moved={$moved})"
            );
        }

        // 清干净，强制单体重选（排除列表在 tryStartReplaySolo 里生效）
        $this->entity->clearActions();
        $this->target = null;
        $this->currentRouteId = null;
        $this->forceSolo = true;
        $this->state = self::ST_COOLDOWN;
        $this->cooldown = $this->cooldownTicks;
        return true;
    }

    /** 清理过期路线黑名单，返回当前仍有效的排除 ID 列表 */
    private function activeBlacklist(): array
    {
        $now = Server::getInstance()->getTick();
        foreach ($this->routeBlacklist as $id => $unlockTick) {
            if ($unlockTick <= $now) {
                unset($this->routeBlacklist[$id]);
            }
        }
        return array_keys($this->routeBlacklist);
    }

    /** 回退单体模式：协调器未启用时，自己先 pick 再 alignTo（保留旧行为） */
    private function tryStartReplaySolo(): void
    {
        $target = $this->findTarget();
        if ($target === null) {
            return;
        }
        $pos = $this->entity->getPosition();
        $tpos = $target->getPosition();
        $picked = $this->matcher->pick(
            $this->groupKey,
            $pos->x, $pos->y, $pos->z,
            $tpos->x, $tpos->y, $tpos->z,
            $this->stuckSwitchEnabled ? $this->activeBlacklist() : []
        );
        if ($picked === null) {
            return;
        }
        $points = $this->matcher->alignTo(
            $picked['trajectory'],
            (int)$picked['endpoint_index'],
            $pos->x, $pos->y, $pos->z,
            $tpos->x, $tpos->y, $tpos->z
        );
        $this->applyReplay($points, (int)$picked['endpoint_index'], $target, $picked['trajectory']->getId(), (float)$picked['score']);
    }

    // ---------- 供 RouteCoordinator 调用的公开接口 ----------

    /** 本行为所属实体 */
    public function getEntity(): AIEntity
    {
        return $this->entity;
    }

    /** 本行为的学习分组键 */
    public function getGroupKey(): string
    {
        return $this->groupKey;
    }

    /** 取当前攻击目标（协调器用它按目标聚合） */
    public function getRoutingTarget(): ?Entity
    {
        return $this->findTarget();
    }

    /** 本轮报名未命中轨迹：退回待机，等下一轮 */
    public function markNotPending(): void
    {
        $this->pending = false;
    }

    /**
     * 协调器已为本怪选好轨迹并对齐：把路点转成动作注入队列，进入重放状态。
     *
     * @param array<int, array<string, mixed>> $points 已按本怪位置对齐的路点
     * @param int $endpointIndex 有效终点索引
     * @param Entity $target 本怪锁定的目标
     * @param string $routeId 选中的轨迹 ID（统计/调试）
     * @param float $score 匹配得分（调试）
     */
    public function applyReplay(array $points, int $endpointIndex, Entity $target, string $routeId, float $score): void
    {
        $this->pending = false;
        // 集中模式下协调器不知道本怪的黑名单：若选中的是被拉黑的路线，忽略本次结果，
        // 保持 IDLE 等下一轮（届时 forceSolo 或重新报名会挑到别的路线）。
        if ($this->stuckSwitchEnabled && in_array($routeId, $this->activeBlacklist(), true)) {
            return;
        }
        $actions = $this->buildActions($points, $endpointIndex);
        if (count($actions) < 2) {
            return; // 路线太短，保持基础行为
        }

        $this->entity->clearActions();
        $this->entity->addActions($actions);
        $this->target = $target;
        $this->currentRouteId = $routeId;
        $this->replayTicks = 0;
        // 新路线开始，重置停滞采样
        $this->lastStuckPos = null;
        $this->stuckCheckCounter = $this->stuckCheckTicks;
        $this->state = self::ST_REPLAY;

        // 头顶状态：学习行为优先级高于基础行为，覆盖显示"寻路中"
        $this->entity->setAIStateLabel('§b寻路中');

        if ($this->isDebug()) {
            Server::getInstance()->getLogger()->info(
                "[MEBSpawner-Route] 开始重放 {$routeId} → "
                . count($actions) . " 动作 (score={$score})"
            );
        }
    }

    /**
     * 把对齐路点聚合成少量 RouteMoveAction。
     * 按水平距离取样（waypointSpacing），保证动作数不超过 maxWaypoints。
     * 若某段内含 jump 动作，则该 waypoint 标记 needJump。
     *
     * @param array<int, array<string, mixed>> $points
     * @param int $endpointIndex 有效终点（目标所在路点）；之后的路点是掉头噪声，截断不跟
     * @return RouteMoveAction[]
     */
    private function buildActions(array $points, int $endpointIndex = -1): array
    {
        $n = count($points);
        if ($n < 2) {
            return [];
        }
        // 有效终点作为路线终点（默认取最后一个点）
        $endIdx = ($endpointIndex >= 0 && $endpointIndex < $n) ? $endpointIndex : $n - 1;
        if ($endIdx < 1) {
            return [];
        }

        // 1) 按水平距离取样出 waypoint 索引（含起点、含有效终点）
        $indices = [0];
        $anchor = $points[0];
        for ($i = 1; $i <= $endIdx; $i++) {
            $dx = (float)($points[$i]['x'] ?? 0) - (float)($anchor['x'] ?? 0);
            $dz = (float)($points[$i]['z'] ?? 0) - (float)($anchor['z'] ?? 0);
            $dist = sqrt($dx * $dx + $dz * $dz);
            if ($dist >= $this->waypointSpacing) {
                $indices[] = $i;
                $anchor = $points[$i];
            }
        }
        // 确保有效终点在采样里（目标必须命中）
        if ($indices[count($indices) - 1] !== $endIdx) {
            $indices[] = $endIdx;
        }

        // 2) 若取样点仍然过多，等距稀释到 maxWaypoints
        if (count($indices) > $this->maxWaypoints) {
            $last = $indices[count($indices) - 1];
            $picked = [];
            for ($k = 0; $k < $this->maxWaypoints - 1; $k++) {
                $picked[] = $indices[(int)floor($k * (count($indices) - 1) / ($this->maxWaypoints - 1))];
            }
            $picked[] = $last;
            $indices = array_values(array_unique($picked));
        }

        // 3) 生成动作：起点跳过（怪已在起点），每段检测是否含 jump
        $actions = [];
        for ($j = 0; $j < count($indices); $j++) {
            $startIdx = $indices[$j];
            if ($j === 0) {
                continue;
            }
            $wpIdx = $indices[$j];
            $endPoint = $points[$wpIdx];

            $needJump = false;
            for ($i = $startIdx; $i <= $wpIdx; $i++) {
                if (($points[$i]['action'] ?? '') === Trajectory::ACT_JUMP) {
                    $needJump = true;
                    break;
                }
            }

            $target = new Vector3(
                (float)($endPoint['x'] ?? 0),
                (float)($endPoint['y'] ?? 0),
                (float)($endPoint['z'] ?? 0)
            );
            $actions[] = new RouteMoveAction(
                $target,
                $this->speed,
                0.7,
                $this->jumpHeight,
                $needJump
            );
        }
        return $actions;
    }

    /**
     * 取当前攻击目标：优先复用基础行为（MobAIComponent）已锁定的目标。
     *
     * 基础行为按 custom_mob_ai.yml 的 target_types 选目标（如 Player + Villager），
     * 并处理敌对/愤怒/创造模式过滤。学习行为据此触发，实现"有目标就启用"，
     * 而不是另写一套只认玩家的判定。若基础行为未装/未锁目标，则回退为
     * 按同样的 target_types 就近搜索一次，保证独立可用。
     */
    private function findTarget(): ?Entity
    {
        $component = MobAIManager::getAIComponent($this->entity);
        if ($component !== null) {
            $target = $component->getTarget();
            if ($target !== null) {
                return $target;
            }
        }
        return $this->searchTargetByType();
    }

    /**
     * 回退搜索：按基础行为配置的 target_types 就近找目标。
     * 仅当基础行为未锁定目标时使用（如组件尚未挂载的极短窗口）。
     */
    private function searchTargetByType(): ?Entity
    {
        $component = MobAIManager::getAIComponent($this->entity);
        $types = $component !== null ? $component->getTargetTypes() : [\pocketmine\player\Player::class];
        $pos = $this->entity->getPosition();
        $nearby = $this->entity->getWorld()->getNearbyEntities(
            $this->entity->getBoundingBox()->expandedCopy(16.0, 16.0, 16.0)
        );
        $best = null;
        $bestDist = PHP_FLOAT_MAX;
        foreach ($nearby as $entity) {
            if ($entity === $this->entity || $entity->isClosed() || !$entity->isAlive()) {
                continue;
            }
            $valid = false;
            foreach ($types as $type) {
                if ($entity instanceof $type) {
                    if ($entity instanceof \pocketmine\player\Player
                        && $entity->getGamemode() !== \pocketmine\player\GameMode::SURVIVAL()) {
                        continue 2;
                    }
                    $valid = true;
                    break;
                }
            }
            if (!$valid) {
                continue;
            }
            $dx = $entity->getPosition()->x - $pos->x;
            $dz = $entity->getPosition()->z - $pos->z;
            $dist = $dx * $dx + $dz * $dz;
            if ($dist < $bestDist) {
                $bestDist = $dist;
                $best = $entity;
            }
        }
        return $best;
    }

    private function isDebug(): bool
    {
        $plugin = \MengBao\MEBSpawner\Main::getInstance();
        return $plugin !== null && (bool)$plugin->getConfig()->get("debug", false);
    }

    /** 当前是否在重放（命令/统计用） */
    public function isReplaying(): bool
    {
        return $this->state === self::ST_REPLAY;
    }

    public function getCurrentRouteId(): ?string
    {
        return $this->currentRouteId;
    }
}
