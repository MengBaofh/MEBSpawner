<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Command;

use MengBao\MEBSpawner\Config\SpawnPoint;
use MengBao\MEBSpawner\Form\Style;
use MengBao\MEBSpawner\Main;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\entity\Location;
use pocketmine\player\Player;

/**
 * 刷怪点管理命令
 */
final class SpawnCommand extends Command
{
    public function __construct(private Main $plugin)
    {
        parent::__construct("mebsp", "MEBSpawner主指令", "/mebsp <gui|create|list|remove|info|tp|bounds|interval|settype|traj|trajphase3|reload>");
        $this->setPermission("mebspawner.command");
        $this->setAliases(["mebspawn"]);
    }

    public function execute(CommandSender $sender, string $commandLabel, array $args): bool
    {
        if (!$this->testPermission($sender)) {
            return false;
        }

        if (count($args) < 1) {
            // 玩家直接打开GUI，控制台显示文本帮助
            if ($sender instanceof Player && $this->plugin->getFormFactory()->isAvailable()) {
                $this->plugin->getFormFactory()->openMain($sender);
                return true;
            }
            $this->sendHelp($sender);
            return true;
        }

        $sub = strtolower(array_shift($args));
        switch ($sub) {
            case 'gui':
            case 'menu':
                return $this->handleGui($sender);
            case 'create':
                return $this->handleCreate($sender, $args);
            case 'list':
                return $this->handleList($sender);
            case 'remove':
                return $this->handleRemove($sender, $args);
            case 'info':
                return $this->handleInfo($sender, $args);
            case 'tp':
                return $this->handleTp($sender, $args);
            case 'bounds':
            case 'bound':
                return $this->handleBounds($sender, $args);
            case 'interval':
            case 'setinterval':
                return $this->handleInterval($sender, $args);
            case 'settype':
            case 'type':
                return $this->handleSetType($sender, $args);
            case 'traj':
            case 'trajectory':
                return $this->handleTraj($sender, $args);
            case 'trajmatch':
                return $this->handleTrajMatch($sender, $args);
            case 'trajphase3':
                return $this->handleTrajPhase3($sender);
            case 'reload':
                return $this->handleReload($sender);
            default:
                $sender->sendMessage(Style::prefix() . Style::VAL_ALT . '未知子指令: ' . $sub);
                $this->sendHelp($sender);
                return true;
        }
    }

    private function sendHelp(CommandSender $sender): void
    {
        $sender->sendMessage(Style::title('命令帮助'));
        $sender->sendMessage(Style::KEY . '/mebsp' . Style::DIM . ' 或 ' . Style::KEY . '/mebsp gui' . Style::RESET . ' §7- 打开图形界面' . Style::RESET);
        $sender->sendMessage(Style::KEY . '/mebsp create [名称] [半径] [上限] [间隔秒] [越界策略] [类型]' . Style::RESET . ' §7- 当前位置建点，类型=vanilla|custom' . Style::RESET);
        $sender->sendMessage(Style::KEY . '/mebsp list' . Style::RESET . ' §7- 列出刷怪点' . Style::RESET);
        $sender->sendMessage(Style::KEY . '/mebsp info <ID>' . Style::RESET . ' §7- 查看详情' . Style::RESET);
        $sender->sendMessage(Style::KEY . '/mebsp bounds <ID> <kill|teleport|none>' . Style::RESET . ' §7- 设置越界策略' . Style::RESET);
        $sender->sendMessage(Style::KEY . '/mebsp interval <ID> <秒>' . Style::RESET . ' §7- 设置刷新间隔' . Style::RESET);
        $sender->sendMessage(Style::KEY . '/mebsp settype <ID> <vanilla|custom>' . Style::RESET . ' §7- 切换刷怪点类型' . Style::RESET);
        $sender->sendMessage(Style::KEY . '/mebsp traj [分组键]' . Style::RESET . ' §7- 查看轨迹录制统计' . Style::RESET);
        $sender->sendMessage(Style::KEY . '/mebsp trajmatch [分组键] [距离]' . Style::RESET . ' §7- 预览朝向方向匹配到的轨迹' . Style::RESET);
        $sender->sendMessage(Style::KEY . '/mebsp trajphase3' . Style::RESET . ' §7- 查看路线重放追击状态' . Style::RESET);
        $sender->sendMessage(Style::KEY . '/mebsp remove <ID>' . Style::RESET . ' §7- 删除刷怪点（同时清怪）' . Style::RESET);
        $sender->sendMessage(Style::KEY . '/mebsp tp <ID>' . Style::RESET . ' §7- 传送到刷怪点' . Style::RESET);
        $sender->sendMessage(Style::KEY . '/mebsp reload' . Style::RESET . ' §7- 重载配置' . Style::RESET);
    }

    private function handleGui(CommandSender $sender): bool
    {
        if (!$sender instanceof Player) {
            $sender->sendMessage(Style::prefix() . Style::VAL_ALT . 'GUI只能在游戏内使用');
            return true;
        }
        $this->plugin->getFormFactory()->openMain($sender);
        return true;
    }

    private function handleCreate(CommandSender $sender, array $args): bool
    {
        if (!$sender instanceof Player) {
            $sender->sendMessage(Style::prefix() . Style::VAL_ALT . '此子指令只能在游戏内使用');
            return true;
        }

        $manager = $this->plugin->getSpawnPointManager();
        $name = $args[0] ?? ('刷怪点' . (count($manager->getAll()) + 1));
        $radius = isset($args[1]) ? max(1.0, (float)$args[1]) : 5.0;
        $maxMobs = isset($args[2]) ? max(1, (int)$args[2]) : 10;
        $interval = isset($args[3]) ? max(1, (int)$args[3]) : 5; // 秒
        $outOfBounds = SpawnPoint::normalizeOutOfBounds($args[4] ?? SpawnPoint::OOB_KILL);
        $type = SpawnPoint::normalizeType($args[5] ?? SpawnPoint::TYPE_VANILLA);

        // custom 点默认生物取 MEBMobAI 注册表中的第一个，vanilla 点默认 zombie
        $defaultMob = 'zombie';
        if ($type === SpawnPoint::TYPE_CUSTOM) {
            $available = $this->plugin->getMobFactory()->getAvailableCustomMobs();
            $defaultMob = $available[0] ?? 'mebzombie';
        }

        $id = $manager->generateId($name);
        $loc = $sender->getLocation();
        $point = new SpawnPoint(
            $id, $name, $loc->getWorld()->getFolderName(),
            $loc->x, $loc->y, $loc->z, $loc->yaw,
            $radius, $interval, $maxMobs,
            [['id' => $defaultMob, 'weight' => 100]], true, $outOfBounds, $type
        );
        $manager->add($point);

        $sender->sendMessage(Style::prefix() . Style::VAL . '已创建刷怪点 ' . Style::WHITE . $name . Style::DIM . ' (ID: ' . $id . ')');
        $sender->sendMessage(Style::kv('坐标', $loc->getWorld()->getFolderName() . ' (' . round($loc->x, 1) . ', ' . round($loc->y, 1) . ', ' . round($loc->z, 1) . ')')
            . Style::DIM . ' | ' . Style::kv('半径', (string)$radius)
            . Style::DIM . ' | ' . Style::kv('上限', (string)$maxMobs)
            . Style::DIM . ' | ' . Style::kv('间隔', $interval . '秒')
            . Style::DIM . ' | ' . Style::KEY . '越界' . Style::DIM . ': ' . Style::oobLabel($outOfBounds)
            . Style::DIM . ' | ' . Style::KEY . '类型' . Style::DIM . ': ' . Style::typeLabel($type));
        return true;
    }

    private function handleList(CommandSender $sender): bool
    {
        $points = $this->plugin->getSpawnPointManager()->getAll();
        if (empty($points)) {
            $sender->sendMessage(Style::prefix() . Style::KEY . '暂无刷怪点，使用 ' . Style::WHITE . '/mebsp create' . Style::KEY . ' 创建');
            return true;
        }
        $sender->sendMessage(Style::title('刷怪点列表 · 共 ' . count($points)));
        foreach ($points as $id => $point) {
            $sender->sendMessage(Style::KEY . $id . Style::RESET . ' ' . Style::DIM . '| ' . Style::WHITE . $point->getName()
                . Style::DIM . ' | ' . Style::kv('上限', (string)$point->getMaxMobs())
                . Style::DIM . ' | ' . Style::kv('间隔', $point->getInterval() . '秒')
                . Style::DIM . ' | ' . Style::KEY . '类型' . Style::DIM . ': ' . Style::typeLabel($point->getType())
                . Style::DIM . ' | ' . Style::enabledLabel2($point->isEnabled()));
        }
        return true;
    }

    private function handleInfo(CommandSender $sender, array $args): bool
    {
        $id = $args[0] ?? null;
        if ($id === null) {
            $sender->sendMessage(Style::prefix() . Style::KEY . '用法: ' . Style::WHITE . '/mebsp info <ID>');
            return true;
        }
        $point = $this->plugin->getSpawnPointManager()->get($id);
        if ($point === null) {
            $sender->sendMessage(Style::prefix() . Style::VAL_ALT . "刷怪点 '{$id}' 不存在");
            return true;
        }
        $mobs = [];
        foreach ($point->getMobs() as $m) {
            $mobs[] = ($m['id'] ?? '?') . '×' . ($m['weight'] ?? 1);
        }
        $mobStr = empty($mobs) ? '无' : implode(', ', $mobs);
        $sender->sendMessage(Style::title($point->getName() . ' (' . $id . ')'));
        $sender->sendMessage(Style::kv('世界', $point->getWorld()));
        $sender->sendMessage(Style::kv('坐标', round($point->getX(), 1) . ', ' . round($point->getY(), 1) . ', ' . round($point->getZ(), 1)));
        $sender->sendMessage(Style::kv('半径', $point->getRadius() . ' 格') . Style::DIM . ' | ' . Style::kv('间隔', $point->getInterval() . ' 秒') . Style::DIM . ' | ' . Style::kv('上限', $point->getMaxMobs() . ' 只'));
        $sender->sendMessage(Style::KEY . '越界' . Style::DIM . ': ' . Style::oobLabel($point->getOutOfBounds()));
        $sender->sendMessage(Style::KEY . '类型' . Style::DIM . ': ' . Style::typeLabel($point->getType()));
        $sender->sendMessage(Style::kv('生物', $mobStr));
        $sender->sendMessage(Style::KEY . '状态' . Style::DIM . ': ' . Style::enabledLabel2($point->isEnabled()));
        return true;
    }

    private function handleRemove(CommandSender $sender, array $args): bool
    {
        $id = $args[0] ?? null;
        if ($id === null) {
            $sender->sendMessage(Style::prefix() . Style::KEY . '用法: ' . Style::WHITE . '/mebsp remove <ID>');
            return true;
        }
        if (!$this->plugin->getSpawnPointManager()->remove($id)) {
            $sender->sendMessage(Style::prefix() . Style::VAL_ALT . "刷怪点 '{$id}' 不存在");
            return true;
        }
        $scheduler = $this->plugin->getSchedulerTask();
        if ($scheduler !== null) {
            $scheduler->forgetPoint($id);
        }
        $sender->sendMessage(Style::prefix() . Style::VAL . '已删除刷怪点 ' . Style::WHITE . $id . Style::VAL . ' 及其生成的生物');
        return true;
    }

    private function handleTp(CommandSender $sender, array $args): bool
    {
        if (!$sender instanceof Player) {
            $sender->sendMessage(Style::prefix() . Style::VAL_ALT . '此子指令只能在游戏内使用');
            return true;
        }
        $id = $args[0] ?? null;
        if ($id === null) {
            $sender->sendMessage(Style::prefix() . Style::KEY . '用法: ' . Style::WHITE . '/mebsp tp <ID>');
            return true;
        }
        $point = $this->plugin->getSpawnPointManager()->get($id);
        if ($point === null) {
            $sender->sendMessage(Style::prefix() . Style::VAL_ALT . "刷怪点 '{$id}' 不存在");
            return true;
        }
        $world = $this->plugin->getServer()->getWorldManager()->getWorldByName($point->getWorld());
        if ($world === null) {
            $this->plugin->getServer()->getWorldManager()->loadWorld($point->getWorld());
            $world = $this->plugin->getServer()->getWorldManager()->getWorldByName($point->getWorld());
        }
        if ($world === null) {
            $sender->sendMessage(Style::prefix() . Style::VAL_ALT . "世界 '{$point->getWorld()}' 无法加载");
            return true;
        }
        $sender->teleport(new Location(
            $point->getX(), $point->getY(), $point->getZ(),
            $world, $point->getYaw(), 0.0
        ));
        $sender->sendMessage(Style::prefix() . Style::VAL . '已传送到刷怪点 ' . Style::WHITE . $point->getName());
        return true;
    }

    private function handleBounds(CommandSender $sender, array $args): bool
    {
        $id = $args[0] ?? null;
        $policy = $args[1] ?? null;
        if ($id === null || $policy === null) {
            $sender->sendMessage(Style::prefix() . Style::KEY . '用法: ' . Style::WHITE . '/mebsp bounds <ID> <kill|teleport|none>');
            return true;
        }
        $policy = SpawnPoint::normalizeOutOfBounds($policy);
        if (!$this->plugin->getSpawnPointManager()->setOutOfBounds($id, $policy)) {
            $sender->sendMessage(Style::prefix() . Style::VAL_ALT . "刷怪点 '{$id}' 不存在");
            return true;
        }
        $sender->sendMessage(Style::prefix() . Style::KEY . '越界策略' . Style::DIM . ' → ' . Style::oobLabel($policy));
        return true;
    }

    private function handleInterval(CommandSender $sender, array $args): bool
    {
        $id = $args[0] ?? null;
        $seconds = $args[1] ?? null;
        if ($id === null || $seconds === null || !is_numeric($seconds)) {
            $sender->sendMessage(Style::prefix() . Style::KEY . '用法: ' . Style::WHITE . '/mebsp interval <ID> <秒>');
            return true;
        }
        if (!$this->plugin->getSpawnPointManager()->setInterval($id, (int)$seconds)) {
            $sender->sendMessage(Style::prefix() . Style::VAL_ALT . "刷怪点 '{$id}' 不存在");
            return true;
        }
        $sender->sendMessage(Style::prefix() . Style::kv('刷新间隔', $seconds . ' 秒'));
        return true;
    }

    private function handleSetType(CommandSender $sender, array $args): bool
    {
        $id = $args[0] ?? null;
        $typeArg = $args[1] ?? null;
        if ($id === null || $typeArg === null) {
            $sender->sendMessage(Style::prefix() . Style::KEY . '用法: ' . Style::WHITE . '/mebsp settype <ID> <vanilla|custom>');
            return true;
        }
        $point = $this->plugin->getSpawnPointManager()->get($id);
        if ($point === null) {
            $sender->sendMessage(Style::prefix() . Style::VAL_ALT . "刷怪点 '{$id}' 不存在");
            return true;
        }
        $type = SpawnPoint::normalizeType($typeArg);
        // 切换到 custom 时，若当前生物不在自定义注册表，替换为第一个可用的自定义生物
        $mobs = $point->getMobs();
        if ($type === SpawnPoint::TYPE_CUSTOM) {
            $available = $this->plugin->getMobFactory()->getAvailableCustomMobs();
            $curId = strtolower((string)($mobs[0]['id'] ?? ''));
            $isCustom = false;
            foreach ($available as $a) {
                if (strtolower(str_replace('_', '', $a)) === str_replace('_', '', $curId)) {
                    $isCustom = true;
                    break;
                }
            }
            if (!$isCustom && !empty($available)) {
                $mobs = [['id' => $available[0], 'weight' => 100]];
            }
        } else {
            // 切回 vanilla：确保生物是原版白名单里的
            $vanillaIds = ['zombie', 'villager', 'squid'];
            $curId = strtolower((string)($mobs[0]['id'] ?? ''));
            if (!in_array($curId, $vanillaIds, true)) {
                $mobs = [['id' => 'zombie', 'weight' => 100]];
            }
        }
        $point->setType($type);
        $point->setMobs($mobs);
        $this->plugin->getSpawnPointManager()->save();
        // 类型变了，先清掉旧生物，避免原版/自定义混留
        $scheduler = $this->plugin->getSchedulerTask();
        if ($scheduler !== null) {
            $scheduler->clearPoint($id);
        }
        $sender->sendMessage(Style::prefix() . Style::KEY . '类型' . Style::DIM . ' → ' . Style::typeLabel($type) . Style::DIM . '（已清除旧生物）');
        return true;
    }

    /** 轨迹录制统计（Phase 1） */
    private function handleTraj(CommandSender $sender, array $args): bool
    {
        if (!$this->plugin->isTrajectoryEnabled()) {
            $sender->sendMessage(Style::prefix() . Style::VAL_ALT . '轨迹录制未开启，请在 config.yml 设置 learn.trajectory.enabled: true');
            return true;
        }
        $store = $this->plugin->getTrajectoryStore();
        if ($store === null) {
            $sender->sendMessage(Style::prefix() . Style::VAL_ALT . '轨迹存储未初始化');
            return true;
        }
        $recorder = $this->plugin->getTrajectoryRecorder();
        $active = $recorder !== null ? $recorder->activeCount() : 0;

        $sender->sendMessage(Style::title('轨迹录制统计'));
        $sender->sendMessage(Style::kv('录制中', (string)$active) . Style::DIM . ' 人'
            . Style::DIM . ' | ' . Style::kv('分组数', (string)$store->groupCount())
            . Style::DIM . ' | ' . Style::kv('轨迹总数', (string)$store->totalCount()));

        $group = $args[0] ?? null;
        if ($group !== null) {
            $summary = $store->pull($group);
            $sender->sendMessage(Style::kv('分组', $group) . Style::DIM . ' | ' . Style::kv('轨迹', (string)$summary['total']));
            $actions = $summary['top_actions'];
            $sender->sendMessage(Style::KEY . '动作分布' . Style::DIM . ': ' . (empty($actions) ? '无' : $this->formatCounts($actions)));
            $recent = $store->recent($group, 3);
            foreach ($recent as $traj) {
                $jumps = $traj->hasJump() ? '含跳跃' : '无跳跃';
                $sender->sendMessage(Style::BTN . $traj->getId() . Style::DIM . ' | '
                    . Style::kv('路点', (string)$traj->pointCount()) . Style::DIM . ' | '
                    . Style::kv('长度', (string)$traj->getDistance()) . Style::DIM . ' | ' . $jumps);
            }
            return true;
        }

        $summaries = $store->summaries();
        if (empty($summaries)) {
            $sender->sendMessage(Style::DIM . '暂无轨迹。在 custom 刷怪点附近走动即可录制。');
            return true;
        }
        foreach ($summaries as $key => $summary) {
            $sender->sendMessage(Style::BTN . $key . Style::DIM . ' | ' . Style::kv('轨迹', (string)$summary['total']));
        }
        $sender->sendMessage(Style::DIM . '用 /mebsp traj <分组键> 查看某组详情');
        return true;
    }

    /** 预览：以玩家位置为起点、朝向为方向，匹配并对齐一条轨迹 */
    private function handleTrajMatch(CommandSender $sender, array $args): bool
    {
        if (!$this->plugin->isTrajectoryEnabled()) {
            $sender->sendMessage(Style::prefix() . Style::VAL_ALT . '轨迹系统未开启，请在 config.yml 设置 learn.trajectory.enabled: true');
            return true;
        }
        if (!$sender instanceof Player) {
            $sender->sendMessage(Style::prefix() . Style::VAL_ALT . '此子指令只能在游戏内使用');
            return true;
        }
        $matcher = $this->plugin->getTrajectoryMatcher();
        if ($matcher === null) {
            $sender->sendMessage(Style::prefix() . Style::VAL_ALT . '轨迹匹配器未初始化');
            return true;
        }

        $group = $args[0] ?? 'point:刷怪点1';
        $distance = isset($args[1]) && is_numeric($args[1]) ? max(1.0, (float)$args[1]) : 12.0;
        $loc = $sender->getLocation();
        $dir = $sender->getDirectionVector();
        $tx = $loc->x + $dir->x * $distance;
        $tz = $loc->z + $dir->z * $distance;

        $result = $matcher->match($group, $loc->x, $loc->y, $loc->z, $tx, $loc->y, $tz);
        $sender->sendMessage(Style::title('轨迹匹配预览'));
        $sender->sendMessage(Style::kv('分组', $group) . Style::DIM . ' | '
            . Style::kv('目标距离', $distance . '格') . Style::DIM . ' | '
            . Style::kv('目标方向', 'yaw ' . round($loc->yaw, 1)));
        if ($result === null) {
            $sender->sendMessage(Style::VAL_ALT . '没有匹配到合适轨迹（样本不足或方向不符）');
            $sender->sendMessage(Style::DIM . '换个方向或距离再试，或先多录几条轨迹');
            return true;
        }

        $sender->sendMessage(Style::kv('选中轨迹', $result['trajectory']->getId())
            . Style::DIM . ' | ' . Style::kv('得分', (string)$result['score'])
            . Style::DIM . ' | ' . Style::kv('转角', $result['angle_deg'] . '°')
            . Style::DIM . ' | ' . Style::kv('缩放', (string)$result['scale']));

        $pts = $result['points'];
        $total = count($pts);
        $sender->sendMessage(Style::KEY . '对齐路线' . Style::DIM . ' 共 ' . $total . ' 点:');
        $pick = [$pts[0], $pts[(int)floor($total / 2)], $pts[$total - 1]];
        foreach ($pick as $p) {
            $tag = $p['endpoint'] ? ' §e[有效终点]' : '';
            $sender->sendMessage(Style::DIM . '  t=' . $p['t'] . ' '
                . Style::kv('X', (string)$p['x']) . ' '
                . Style::kv('Y', (string)$p['y']) . ' '
                . Style::kv('Z', (string)$p['z'])
                . Style::DIM . ' (' . $p['action'] . ')' . $tag);
        }
        $jumps = 0;
        foreach ($pts as $p) {
            if ($p['action'] === \MengBao\MEBSpawner\Learn\Trajectory::ACT_JUMP) {
                $jumps++;
            }
        }
        $sender->sendMessage(Style::DIM . '含跳跃点 ' . $jumps . ' 个 | Phase 3 将按此路线生成动作');
        return true;
    }

    /** 查看 Phase 3 路线重放追击状态 */
    private function handleTrajPhase3(CommandSender $sender): bool
    {
        $sender->sendMessage(Style::title('路线重放追击 · Phase 3'));
        $sender->sendMessage(Style::KEY . '轨迹录制' . Style::DIM . ': ' . ($this->plugin->isTrajectoryEnabled() ? Style::VAL : Style::VAL_ALT)
            . ($this->plugin->isTrajectoryEnabled() ? '开启' : '关闭'));
        $sender->sendMessage(Style::KEY . 'Phase3 重放' . Style::DIM . ': ' . ($this->plugin->isPhase3Enabled() ? Style::VAL : Style::VAL_ALT)
            . ($this->plugin->isPhase3Enabled() ? '开启' : '关闭'));
        $sender->sendMessage(Style::kv('速度', (string)$this->plugin->getPhase3Speed())
            . Style::DIM . ' | ' . Style::kv('跳跃', (string)$this->plugin->getPhase3JumpHeight())
            . Style::DIM . ' | ' . Style::kv('检测间隔', $this->plugin->getPhase3CheckInterval() . 'tick')
            . Style::DIM . ' | ' . Style::kv('冷却', $this->plugin->getPhase3Cooldown() . 'tick'));
        $sender->sendMessage(Style::kv('路点间距', (string)$this->plugin->getPhase3WaypointSpacing())
            . Style::DIM . ' | ' . Style::kv('最多动作', (string)$this->plugin->getPhase3MaxWaypoints()));

        $coordinator = $this->plugin->getRouteCoordinator();
        if ($coordinator !== null) {
            $st = $coordinator->getStats();
            $sender->sendMessage(Style::KEY . '集中调度' . Style::DIM . ': ' . Style::VAL . '目标驱动'
                . Style::DIM . ' | ' . Style::kv('注册怪', (string)$st['registered'])
                . Style::DIM . ' | ' . Style::kv('待处理', (string)$st['pending'])
                . Style::DIM . ' | ' . Style::kv('每tick上限', (string)$st['max_groups_per_tick']));
            $sender->sendMessage(Style::DIM . '  筛选 '
                . (string)$st['selects'] . ' 次 → 注入 ' . (string)$st['applied'] . ' 次'
                . ' | 上轮目标组 ' . (string)$st['last_groups']);
        } else {
            $sender->sendMessage(Style::KEY . '集中调度' . Style::DIM . ': ' . Style::VAL_ALT . '关闭（单体模式）');
        }

        if (!$this->plugin->isPhase3Enabled()) {
            $sender->sendMessage(Style::DIM . '开启方法：config.yml → learn.trajectory.phase3.enabled: true，然后重启服务器');
        } else {
            $sender->sendMessage(Style::DIM . '自定义怪发现 16 格内有玩家时，会按学习路线（含跳跃）追击；跑完自动回退基础AI');
        }
        return true;
    }

    /** 格式化计数数组为文本 */
    private function formatCounts(array $counts): string
    {
        $parts = [];
        foreach ($counts as $key => $count) {
            $parts[] = $key . '×' . $count;
        }
        return implode(', ', $parts);
    }

    private function handleReload(CommandSender $sender): bool
    {
        $this->plugin->getSpawnPointManager()->reload();
        $sender->sendMessage(Style::prefix() . Style::VAL . '配置已重载');
        return true;
    }
}
