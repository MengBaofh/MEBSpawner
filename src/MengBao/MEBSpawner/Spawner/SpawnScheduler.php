<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Spawner;

use MengBao\MEBSpawner\Config\SpawnPoint;
use MengBao\MEBSpawner\Config\SpawnPointManager;
use pocketmine\entity\Entity;
use pocketmine\entity\Location;
use pocketmine\scheduler\Task;
use pocketmine\Server;
use pocketmine\world\particle\RedstoneParticle;
use pocketmine\world\World;

/**
 * 刷怪调度任务，每 tick 调用。
 * - 每个刷怪点按自己的 interval(秒) 独立计时补怪
 * - 维护阶段（每 checkInterval tick）刷新血条、检查越界、绘制范围粒子
 */
final class SpawnScheduler extends Task
{
    private const TPS = 20;

    private int $tick = 0;

    /** @var array<string, array<int, Entity>> 每个点已生成的实体 */
    private array $spawned = [];

    /** @var array<string, int> 每个点上次刷怪的 tick */
    private array $lastSpawnTick = [];

    /** @var array<string, bool> 每个点上一次的启用状态，用于检测「启用→停用」并清场 */
    private array $enabledState = [];

    public function __construct(
        private SpawnPointManager $manager,
        private MobFactory $factory,
        private int $checkInterval = 20,
        private int $globalLimit = 200,
        private bool $debug = false,
        private bool $showRange = true
    ) {}

    public function onRun(): void
    {
        $this->tick++;

        $points = $this->manager->getAll();
        if (empty($points)) {
            return;
        }

        $maintain = ($this->tick % max(1, $this->checkInterval)) === 0;

        foreach ($points as $id => $point) {
            $enabled = $point->isEnabled();
            $wasEnabled = $this->enabledState[$id] ?? true;
            $this->enabledState[$id] = $enabled;

            if (!$enabled) {
                // 启用 → 停用：清除该点已生成的全部生物
                if ($wasEnabled) {
                    $this->clearPoint($id);
                    if ($this->debug) {
                        Server::getInstance()->getLogger()->info(
                            "[MEBSpawner] 刷怪点 {$point->getName()} 已停用，清除其生成的生物"
                        );
                    }
                }
                continue;
            }

            // 维护：血条 + 越界 + 范围粒子
            if ($maintain) {
                $this->maintain($point);
            }

            // 刷怪：按该点间隔（秒）独立计时
            $last = $this->lastSpawnTick[$id] ?? 0;
            if ($this->tick - $last < $point->getIntervalTicks(self::TPS)) {
                continue;
            }

            $this->process($point);
            $this->lastSpawnTick[$id] = $this->tick;
        }
    }

    /**
     * 单个刷怪点补怪判定
     */
    private function process(SpawnPoint $point): void
    {
        $alive = $this->getAliveCount($point);
        if ($alive >= $point->getMaxMobs()) {
            return;
        }

        if ($this->globalLimit > 0 && $this->getGlobalCount() >= $this->globalLimit) {
            return;
        }

        // 每次检查最多补 1 只，平滑刷怪
        $entity = $this->factory->spawn($point);
        if ($entity !== null) {
            $this->spawned[$point->getId()][$entity->getId()] = $entity;
            // 血条由 MEBMobAI 的 HealthBarManager 统一维护，此处不处理
            if ($this->debug) {
                Server::getInstance()->getLogger()->info(
                    "[MEBSpawner] 刷怪点 {$point->getName()} 生成实体 #{$entity->getId()}"
                );
            }
        }
    }

    /**
     * 维护阶段：刷新血条、处理越界、绘制范围粒子
     */
    private function maintain(SpawnPoint $point): void
    {
        $id = $point->getId();

        // 1) 存活实体：刷血条 + 越界处理
        if (isset($this->spawned[$id])) {
            $policy = $point->getOutOfBounds();
            $cx = $point->getX();
            $cz = $point->getZ();
            $radius = $point->getRadius();
            foreach ($this->spawned[$id] as $eid => $entity) {
                if ($entity->isClosed() || !$entity->isAlive()) {
                    unset($this->spawned[$id][$eid]);
                    continue;
                }

                if ($policy === SpawnPoint::OOB_NONE) {
                    continue;
                }

                // 水平距离判定越界
                $dx = $entity->getLocation()->x - $cx;
                $dz = $entity->getLocation()->z - $cz;
                if (($dx * $dx + $dz * $dz) <= ($radius * $radius)) {
                    continue;
                }

                if ($policy === SpawnPoint::OOB_TELEPORT) {
                    $world = $entity->getWorld();
                    $entity->teleport(new Location(
                        $cx, $point->getY(), $cz,
                        $world, $point->getYaw(), 0.0
                    ));
                    if ($this->debug) {
                        Server::getInstance()->getLogger()->info(
                            "[MEBSpawner] 实体 #{$eid} 越界，已传送回 {$point->getName()}"
                        );
                    }
                } else { // kill
                    $entity->kill();
                    unset($this->spawned[$id][$eid]);
                    if ($this->debug) {
                        Server::getInstance()->getLogger()->info(
                            "[MEBSpawner] 实体 #{$eid} 越界，已死亡"
                        );
                    }
                }
            }
        }

        // 2) 范围粒子
        if ($this->showRange) {
            $this->drawRange($point);
        }
    }

    /**
     * 沿刷怪半径绘制粒子圆环，标识范围
     */
    private function drawRange(SpawnPoint $point): void
    {
        $world = Server::getInstance()->getWorldManager()->getWorldByName($point->getWorld());
        if ($world === null || !$world->isLoaded()) {
            return;
        }
        // 没有玩家看得到就不画，省性能
        if (count($world->getPlayers()) === 0) {
            return;
        }

        $radius = $point->getRadius();
        $steps = max(12, (int)($radius * 4));
        $particle = new RedstoneParticle();
        $y = $point->getY() + 0.15;
        for ($i = 0; $i < $steps; $i++) {
            $angle = $i / $steps * 2 * M_PI;
            $x = $point->getX() + cos($angle) * $radius;
            $z = $point->getZ() + sin($angle) * $radius;
            $world->addParticle(new \pocketmine\math\Vector3($x, $y, $z), $particle);
        }
    }

    /**
     * 统计某点仍存活、由本插件生成的实体
     */
    public function getAliveCount(SpawnPoint $point): int
    {
        $id = $point->getId();
        if (!isset($this->spawned[$id])) {
            return 0;
        }
        $count = 0;
        foreach ($this->spawned[$id] as $eid => $entity) {
            if ($entity->isClosed() || !$entity->isAlive()) {
                unset($this->spawned[$id][$eid]);
                continue;
            }
            $count++;
        }
        return $count;
    }

    private function getGlobalCount(): int
    {
        $total = 0;
        foreach ($this->spawned as $id => $entities) {
            foreach ($entities as $eid => $entity) {
                if ($entity->isClosed() || !$entity->isAlive()) {
                    unset($this->spawned[$id][$eid]);
                    continue;
                }
                $total++;
            }
        }
        return $total;
    }

    /**
     * 移除某点记录（删点时调用，同时清除其生成的实体）
     */
    public function forgetPoint(string $id): void
    {
        $this->clearPoint($id);
        unset($this->lastSpawnTick[$id]);
        unset($this->enabledState[$id]);
    }

    /**
     * 清空某点已生成的实体（kill 走正常死亡流程）
     */
    public function clearPoint(string $id): void
    {
        if (!isset($this->spawned[$id])) {
            return;
        }
        foreach ($this->spawned[$id] as $entity) {
            if (!$entity->isClosed()) {
                $entity->kill();
            }
        }
        $this->spawned[$id] = [];
        unset($this->lastSpawnTick[$id]);
    }

    /** 按点 ID 查询存活数（供学习系统采集使用） */
    public function getAliveCountPublic(string $pointId): int
    {
        $point = $this->manager->get($pointId);
        return $point === null ? 0 : $this->getAliveCount($point);
    }

    public function setShowRange(bool $showRange): void
    {
        $this->showRange = $showRange;
    }
}
