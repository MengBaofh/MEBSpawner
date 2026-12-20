<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Spawner;

use MengBao\MEBSpawner\Config\SpawnPoint;
use MengBao\MEBSpawner\Config\SpawnPointManager;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\entity\Location;
use pocketmine\math\AxisAlignedBB;
use pocketmine\player\Player;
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

    /** @var array<string, bool> 已做过一次性存量旧怪清理的点，之后不再扫描，避免误伤玩家手动放置的怪 */
    private array $orphanSwept = [];

    public function __construct(
        private SpawnPointManager $manager,
        private MobFactory $factory,
        private int $checkInterval = 20,
        private int $globalLimit = 200,
        private bool $debug = false,
        private bool $showRange = true,
        private bool $orphanCleanup = true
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
            // 首次见到该点时以其当前状态为基线，不把「启动即禁用」误判成一次翻转
            $wasEnabled = $this->enabledState[$id] ?? $enabled;
            $this->enabledState[$id] = $enabled;

            // 一次性清理存量旧怪：仅在该点首次被处理时执行一次，之后永久跳过。
            // 不再每个维护周期扫描，避免误伤玩家在刷怪点内手动放置的同类生物。
            if ($this->orphanCleanup && !isset($this->orphanSwept[$id])) {
                $this->reapOrphans($point);
                $this->orphanSwept[$id] = true;
            }

            if (!$enabled) {
                // 启用 → 停用：只在这一刻清理一次（受控生物 + 半径内失联旧怪）。
                // 之后不再做任何半径扫描，玩家在禁用点内手动放置的同类生物得以保留。
                if ($wasEnabled) {
                    $this->clearPoint($id);
                    if ($this->orphanCleanup) {
                        $this->reapOrphans($point);
                    }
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
     * 清理重启后失联的旧怪。
     *
     * 背景：修复前刷怪点生成的怪会随区块存盘，服务器重启后加载回来，
     * 但 $spawned 归属表是内存数据、重启后为空，导致这些旧怪不再受
     * 越界处理 / 数量上限 / 停用清场控制。
     *
     * 调用时机（重要）：只调用两次，绝不在每个维护周期扫描——
     *   1. 每个点首次被处理时（服务器刚启动，玩家还没放怪）
     *   2. 刷怪点从启用切到停用那一刻
     * 之后不再扫描，避免误伤玩家在刷怪点内手动放置的同类生物（它们也会被
     * MEBMobAI 挂上同样的血条 nameTag，单靠外观无法区分）。
     *
     * 识别条件（三者同时满足才清理）：
     *   1. 位于刷怪点半径内、且类型属于原版白名单（僵尸/村民/鱿鱼）
     *   2. 头顶 nameTag 是本插件血条格式（§色❤ 数字/数字）
     *   3. 不在本点当前受控实体表中
     */
    private function reapOrphans(SpawnPoint $point): void
    {
        $id = $point->getId();
        $world = Server::getInstance()->getWorldManager()->getWorldByName($point->getWorld());
        if ($world === null || !$world->isLoaded()) {
            return;
        }

        $cx = $point->getX();
        $cy = $point->getY();
        $cz = $point->getZ();
        $radius = max(1.0, $point->getRadius());
        $r2 = $radius * $radius;

        // 受控表：这些是本插件当前管理的怪，不动
        $managed = $this->spawned[$id] ?? [];

        // 该点允许的原版生物类（只处理 vanilla 点，custom 点走 AIEntity 不在此列）
        $allowed = [];
        if ($point->getType() === SpawnPoint::TYPE_VANILLA) {
            foreach ($point->getMobs() as $entry) {
                $mid = strtolower((string)($entry['id'] ?? ''));
                if (isset(MobFactory::getVanillaMap()[$mid])) {
                    $allowed[MobFactory::getVanillaMap()[$mid]] = true;
                }
            }
            if (empty($allowed)) {
                $allowed[\pocketmine\entity\Zombie::class] = true;
            }
        }
        if (empty($allowed)) {
            return; // custom 点：其生物带行为链，重启后由 MEBMobAI 侧处理，避免误伤
        }

        $bb = new AxisAlignedBB(
            $cx - $radius, $cy - 32, $cz - $radius,
            $cx + $radius, $cy + 32, $cz + $radius
        );
        $reaped = 0;
        foreach ($world->getNearbyEntities($bb) as $entity) {
            if (!($entity instanceof Living) || $entity instanceof Player) {
                continue;
            }
            if ($entity->isClosed() || !$entity->isAlive()) {
                continue;
            }
            if (isset($managed[$entity->getId()])) {
                continue; // 本插件当前管理的怪
            }
            if (!isset($allowed[get_class($entity)])) {
                continue; // 类型不匹配
            }
            // 血条 nameTag 形如 "§a❤ 19/20"，玩家自己命名/放置的怪一般没有
            if (preg_match('/§.\s*❤\s*\d+\/\d+/', $entity->getNameTag()) !== 1) {
                continue;
            }
            $entity->kill();
            $reaped++;
        }

        if ($reaped > 0 && $this->debug) {
            Server::getInstance()->getLogger()->info(
                "[MEBSpawner] 刷怪点 {$point->getName()} 清理 {$reaped} 个重启失联旧怪"
            );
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
        unset($this->orphanSwept[$id]);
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
