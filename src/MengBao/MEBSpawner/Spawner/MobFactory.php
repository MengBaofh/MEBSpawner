<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Spawner;

use MengBao\MEBSpawner\Config\SpawnPoint;
use MengBao\MEBSpawner\Main;
use pocketmine\entity\Entity;
use pocketmine\entity\Location;
use pocketmine\entity\Squid;
use pocketmine\entity\Villager;
use pocketmine\entity\Zombie;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\Server;
use pocketmine\world\World;

/**
 * 生物生成工厂
 */
final class MobFactory
{
    public const TAG_POINT = 'MEBSpawner_Point';
    public const TAG_MOB = 'MEBSpawner_Mob';
    public const TAG_TYPE = 'MEBSpawner_Type';

    /** 本核心内置的原版生物白名单 */
    private const VANILLA = [
        'zombie' => Zombie::class,
        'villager' => Villager::class,
        'squid' => Squid::class,
    ];

    /** 供调度器识别失联旧怪时使用（只读） */
    public static function getVanillaMap(): array
    {
        return self::VANILLA;
    }

    /**
     * 在刷怪点范围内生成一个生物
     */
    public function spawn(SpawnPoint $point): ?Entity
    {
        $world = Server::getInstance()->getWorldManager()->getWorldByName($point->getWorld());
        if ($world === null || !$world->isLoaded()) {
            return null;
        }

        $mobId = $this->pickMob($point);
        if ($mobId === null) {
            return null;
        }

        $pos = $this->randomPosition($point, $world);
        if ($pos === null) {
            return null;
        }

        $nbt = CompoundTag::create();
        $nbt->setString(self::TAG_POINT, $point->getId());
        $nbt->setString(self::TAG_MOB, $mobId);
        $nbt->setString(self::TAG_TYPE, $point->getType());

        $entity = $this->createEntity($mobId, $pos, $world, $nbt, $point->getType());
        if ($entity === null) {
            return null;
        }

        // 不让刷怪点生成的生物随区块存盘：重启后不加载，由调度器按各点重新刷满。
        // 否则实体存盘后重启会加载回来，但内存中的 $spawned 归属表已清空，
        // 导致这些旧怪脱离越界/清场/数量上限的控制。
        $entity->setCanSaveWithChunk(false);

        // 自定义 AI 刷怪点的行为由本插件决定挂载；MEBMobAI 只提供接口与实现
        $this->attachBaseBehavior($entity, $point);

        $entity->spawnToAll();
        return $entity;
    }

    /**
     * 按权重选一个生物ID
     */
    private function pickMob(SpawnPoint $point): ?string
    {
        $mobs = $point->getMobs();
        if (empty($mobs)) {
            if ($point->isCustom()) {
                $available = $this->getAvailableCustomMobs();
                return $available[0] ?? null;
            }
            return 'zombie';
        }

        $total = 0;
        foreach ($mobs as $entry) {
            $total += max(0, (int)($entry['weight'] ?? 1));
        }
        if ($total <= 0) {
            return null;
        }

        $roll = mt_rand(1, $total);
        $acc = 0;
        foreach ($mobs as $entry) {
            $acc += max(0, (int)($entry['weight'] ?? 1));
            if ($roll <= $acc) {
                return (string)($entry['id'] ?? '');
            }
        }
        return null;
    }

    /**
     * 创建实体：严格按刷怪点类型分流
     * - vanilla：只查核心原版白名单
     * - custom：只查 MEBMobAI 注册表（AIEntity 子类）
     */
    private function createEntity(string $mobId, Location $pos, World $world, CompoundTag $nbt, string $type): ?Entity
    {
        $mobId = strtolower($mobId);

        if ($type === SpawnPoint::TYPE_CUSTOM) {
            // 自定义AI点：只从 MEBMobAI 注册表查找，找不到就不刷（不回退到原版）
            foreach ([str_replace('_', '', $mobId), $mobId] as $key) {
                $class = $this->getCustomMobClass($key);
                if ($class !== null) {
                    return new $class($pos, $nbt);
                }
            }
            return null;
        }

        // 原版点：只查原版白名单
        if (isset(self::VANILLA[$mobId])) {
            $class = self::VANILLA[$mobId];
            return new $class($pos, $nbt);
        }
        return null;
    }

    /**
     * 为 custom 刷怪点生成的 AIEntity 挂上"原版式"基础 Behavior。
     *
     * 职责边界：MEBMobAI 提供 Behavior 接口与 MobAIComponent 实现，
     *           由本插件（刷怪点插件）决定给哪类生物挂什么行为。
     * Phase 3 学习策略可在此之后追加：
     *   $entity->addBehavior($learnedBehavior, 20);
     */
    private function attachBaseBehavior(Entity $entity, ?SpawnPoint $point = null): void
    {
        // 只有 AIEntity 支持行为链；原版生物仍由 MEBMobAI 调度器驱动
        if (!$entity instanceof \MengBao\MEBMobAI\Entity\AIEntity) {
            return;
        }

        $plugin = Server::getInstance()->getPluginManager()->getPlugin('MEBMobAI');
        if ($plugin === null || !$plugin->isEnabled()) {
            return;
        }

        $managerClass = \MengBao\MEBMobAI\Component\MobAIManager::class;
        if (!class_exists($managerClass)) {
            return;
        }

        // 从 MEBMobAI 的 custom_mob_ai.yml 读取该生物的基础参数
        $config = method_exists($plugin, 'getCustomAIConfig') ? $plugin->getCustomAIConfig() : null;
        $className = basename(str_replace('\\', '/', get_class($entity)));
        $key = strtolower((string)preg_replace('/^MEB/', '', $className));

        $hostile = (bool)($config !== null ? $config->getNested("{$key}.hostile", false) : false);
        $speed = (float)($config !== null ? $config->getNested("{$key}.speed", 1.0) : 1.0);
        $damage = (float)($config !== null ? $config->getNested("{$key}.attack_damage", 0.0) : 0.0);
        $jumpHeight = (float)($config !== null ? $config->getNested("{$key}.jump_height", 0.5) : 0.5);

        // 攻击目标类型由刷怪点插件传入（不配置时 MEBMobAI 默认只攻击玩家）
        $targetTypes = [];
        $configured = $config !== null ? $config->getNested("{$key}.target_types", null) : null;
        if (is_array($configured)) {
            foreach ($configured as $class) {
                if (is_string($class) && class_exists($class)) {
                    $targetTypes[] = $class;
                }
            }
        }

        $managerClass::attachAI($entity, $hostile, $speed, $damage, $targetTypes, $jumpHeight);
        $component = $managerClass::getAIComponent($entity);
        if ($component !== null) {
            $entity->addBehavior($component, 0);
        }

        // Phase 3：按该刷怪点的学习轨迹注入路线重放 Behavior
        $this->attachLearnedBehavior($entity, $point);
    }

    /**
     * Phase 3：把路线重放 Behavior 挂到新生成的生物上。
     * 学习系统关闭 / Phase3 未开启 / 匹配器未就绪 / 类缺失时静默跳过，不影响基础行为。
     */
    private function attachLearnedBehavior(Entity $entity, ?SpawnPoint $point): void
    {
        if ($point === null || !$entity instanceof \MengBao\MEBMobAI\Entity\AIEntity) {
            return;
        }

        $plugin = Main::getInstance();
        if ($plugin === null || !$plugin->isLearnEnabled()) {
            return;
        }
        if (!$plugin->isPhase3Enabled() || $plugin->getTrajectoryMatcher() === null) {
            return;
        }
        if (!class_exists(\MengBao\MEBMobAI\Behavior\LearnedBehavior::class)) {
            return;
        }
        if (!class_exists(\MengBao\MEBSpawner\Learn\RouteReplayBehavior::class)) {
            return;
        }

        $groupKey = 'point:' . $point->getId();
        $behavior = new \MengBao\MEBSpawner\Learn\RouteReplayBehavior(
            $entity,
            $plugin->getTrajectoryMatcher(),
            $groupKey,
            $plugin->getPhase3Speed(),
            $plugin->getPhase3JumpHeight(),
            $plugin->getPhase3CheckInterval(),
            $plugin->getPhase3Cooldown(),
            400,
            $plugin->getPhase3WaypointSpacing(),
            $plugin->getPhase3MaxWaypoints(),
            $plugin->isPhase3StuckSwitchEnabled(),
            $plugin->getPhase3StuckCheckTicks(),
            $plugin->getPhase3StuckMinMove(),
            $plugin->getPhase3StuckBlacklistTicks(),
            $plugin->getPhase3StuckMaxBlacklist()
        );
        $entity->addBehavior($behavior, 20);
    }

    /**
     * 列出可用的自定义生物 ID（供 GUI/命令展示）
     * @return string[]
     */
    public function getAvailableCustomMobs(): array
    {
        $plugin = Server::getInstance()->getPluginManager()->getPlugin('MEBMobAI');
        if ($plugin === null || !$plugin->isEnabled() || !method_exists($plugin, 'getMobRegistry')) {
            return [];
        }
        $registry = $plugin->getMobRegistry();
        if ($registry === null || !method_exists($registry, 'getRegisteredMobs')) {
            return [];
        }
        return array_keys($registry->getRegisteredMobs());
    }

    private function getCustomMobClass(string $key): ?string
    {
        $plugin = Server::getInstance()->getPluginManager()->getPlugin('MEBMobAI');
        if ($plugin === null || !$plugin->isEnabled()) {
            return null;
        }
        if (!method_exists($plugin, 'getMobRegistry')) {
            return null;
        }
        $registry = $plugin->getMobRegistry();
        if ($registry === null || !method_exists($registry, 'getRegisteredMobs')) {
            return null;
        }
        $mobs = $registry->getRegisteredMobs();
        foreach ($mobs as $id => $class) {
            $normalized = strtolower(str_replace('_', '', (string)$id));
            if ($normalized === str_replace('_', '', $key)) {
                return (string)$class;
            }
        }
        return null;
    }

    /**
     * 在半径内随机取一个可站立的地面位置
     */
    private function randomPosition(SpawnPoint $point, World $world): ?Location
    {
        $radius = max(0.0, $point->getRadius());
        for ($i = 0; $i < 8; $i++) {
            $angle = mt_rand() / mt_getrandmax() * 2 * M_PI;
            $dist = sqrt(mt_rand() / mt_getrandmax()) * $radius;
            $x = $point->getX() + cos($angle) * $dist;
            $z = $point->getZ() + sin($angle) * $dist;
            $y = $point->getY();
            $chunkX = ((int)$x) >> 4;
            $chunkZ = ((int)$z) >> 4;
            if (!$world->isChunkLoaded($chunkX, $chunkZ)) {
                continue;
            }
            // 找到地面：从中心Y上下各探测，取最高的实心方块上方
            $groundY = $this->findGround($world, (int)floor($x), (int)floor($y), (int)floor($z));
            if ($groundY !== null) {
                return new Location($x, $groundY + 1, $z, $world, $point->getYaw(), 0.0);
            }
        }
        return null;
    }

    private function findGround(World $world, int $x, int $y, int $z): ?int
    {
        $y = max(1, min($y, $world->getMaxY() - 1));
        for ($dy = 0; $dy <= 4; $dy++) {
            foreach ([$y - $dy, $y + $dy] as $yy) {
                if ($yy < 1 || $yy >= $world->getMaxY()) {
                    continue;
                }
                $below = $world->getBlockAt($x, $yy - 1, $z);
                $here = $world->getBlockAt($x, $yy, $z);
                $above = $world->getBlockAt($x, $yy + 1, $z);
                if (!$below->isTransparent() && $here->isTransparent() && $above->isTransparent()) {
                    return $yy;
                }
            }
        }
        return null;
    }

    /**
     * 统计刷怪点周围的存活生物数量
     */
    public function countAlive(SpawnPoint $point): int
    {
        $world = Server::getInstance()->getWorldManager()->getWorldByName($point->getWorld());
        if ($world === null || !$world->isLoaded()) {
            return PHP_INT_MAX; // 世界未加载视为已满，不刷
        }
        $r = max(1.0, $point->getRadius() + 2.0);
        $bb = new \pocketmine\math\AxisAlignedBB(
            $point->getX() - $r, $point->getY() - 4, $point->getZ() - $r,
            $point->getX() + $r, $point->getY() + 8, $point->getZ() + $r
        );
        $count = 0;
        foreach ($world->getNearbyEntities($bb) as $entity) {
            if (!$entity instanceof Entity || $entity->isClosed() || !$entity->isAlive()) {
                continue;
            }
            if ($entity->getWorld()->getFolderName() !== $point->getWorld()) {
                continue;
            }
            $count++;
        }
        return $count;
    }
}
