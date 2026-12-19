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
        private int $maxWaypoints = 8
    ) {
        parent::__construct($entity);
        // 动作队列默认容量 10，路线动作可能接近上限；适当提高
        $entity->setMaxActionQueueSize(max(10, $maxWaypoints + 2));
    }

    public function getName(): string
    {
        return "RouteReplay";
    }

    public function update(): void
    {
        if ($this->entity->isClosed() || !$this->entity->isAlive()) {
            return;
        }

        switch ($this->state) {
            case self::ST_IDLE:
                if (--$this->checkCounter <= 0) {
                    $this->checkCounter = $this->checkInterval;
                    $this->tryStartReplay();
                }
                break;

            case self::ST_REPLAY:
                $this->replayTicks++;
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

    /** 待机时：取基础行为已锁定的目标，匹配路线，注入动作队列 */
    private function tryStartReplay(): void
    {
        $target = $this->findTarget();
        if ($target === null) {
            return;
        }
        $pos = $this->entity->getPosition();
        $tpos = $target->getPosition();
        $result = $this->matcher->match(
            $this->groupKey,
            $pos->x, $pos->y, $pos->z,
            $tpos->x, $tpos->y, $tpos->z
        );
        if ($result === null) {
            return; // 无合适轨迹，保持基础行为
        }

        $actions = $this->buildActions($result['points'], (int)$result['endpoint_index']);
        if (count($actions) < 2) {
            return;
        }

        $this->entity->clearActions();
        $this->entity->addActions($actions);
        $this->target = $target;
        $this->currentRouteId = $result['trajectory']->getId();
        $this->replayTicks = 0;
        $this->state = self::ST_REPLAY;

        $server = Server::getInstance();
        if ($server !== null && $this->isDebug()) {
            $server->getLogger()->info(
                "[MEBSpawner-Route] 开始重放 {$this->currentRouteId} → "
                . count($actions) . " 动作 (score={$result['score']})"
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
