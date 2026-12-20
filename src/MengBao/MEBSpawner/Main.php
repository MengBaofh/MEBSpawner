<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner;

use MengBao\MEBSpawner\Command\SpawnCommand;
use MengBao\MEBSpawner\Config\SpawnPointManager;
use MengBao\MEBSpawner\Form\FormFactory;
use MengBao\MEBSpawner\Learn\RouteCoordinator;
use MengBao\MEBSpawner\Learn\TrajectoryMatcher;
use MengBao\MEBSpawner\Learn\TrajectoryRecorder;
use MengBao\MEBSpawner\Learn\TrajectoryStore;
use MengBao\MEBSpawner\Spawner\MobFactory;
use MengBao\MEBSpawner\Spawner\SpawnScheduler;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;
use pocketmine\utils\Config;

class Main extends PluginBase
{
    private const TPS = 20;

    private static ?Main $instance = null;

    private Config $config;
    private Config $pointsConfig;
    private SpawnPointManager $spawnPointManager;
    private MobFactory $mobFactory;
    private FormFactory $formFactory;
    private ?SpawnScheduler $schedulerTask = null;

    /** 轨迹学习总开关（learn.enabled），关闭时轨迹录制与 Phase3 均不启用 */
    private bool $learnEnabled = false;

    /** 轨迹模仿 Phase 1：连续移动轨迹录制与落盘 */
    private ?TrajectoryStore $trajectoryStore = null;
    private ?TrajectoryRecorder $trajectoryRecorder = null;
    private ?TrajectoryMatcher $trajectoryMatcher = null;
    private bool $trajectoryEnabled = false;

    /** 轨迹模仿 Phase 3：路线重放追击 */
    private bool $phase3Enabled = false;
    private float $phase3Speed = 1.0;
    private float $phase3JumpHeight = 0.5;
    private int $phase3CheckInterval = 20;
    private int $phase3Cooldown = 60;
    private float $phase3WaypointSpacing = 2.5;
    private int $phase3MaxWaypoints = 8;
    /** 集中协调器每 tick 最多处理的目标组数（削峰） */
    private int $phase3MaxGroupsPerTick = 8;

    /** Phase 3 卡住自动换路线 */
    private bool $phase3StuckSwitchEnabled = true;
    private int $phase3StuckCheckTicks = 60;
    private float $phase3StuckMinMove = 0.5;
    private int $phase3StuckBlacklistTicks = 600;
    private int $phase3StuckMaxBlacklist = 4;

    public function onEnable(): void
    {
        self::$instance = $this;

        $this->saveDefaultConfig();
        $this->saveResource("spawn_points.yml");

        $this->config = $this->getConfig();
        $this->pointsConfig = new Config($this->getDataFolder() . "spawn_points.yml", Config::YAML);
        $this->spawnPointManager = new SpawnPointManager($this->pointsConfig);
        $this->mobFactory = new MobFactory();
        $this->formFactory = new FormFactory($this);

        // 注册命令
        $this->getServer()->getCommandMap()->register("mebspawner", new SpawnCommand($this));

        // 启动刷怪调度
        $checkInterval = $this->secondsToTicks("check-interval-seconds", "check-interval", 1.0);
        $globalLimit = max(0, (int)$this->config->get("global-limit", 200));
        $debug = (bool)$this->config->get("debug", false);
        $showRange = (bool)$this->config->get("show-range", true);
        $orphanCleanup = (bool)$this->config->get("orphan-cleanup", true);
        $this->schedulerTask = new SpawnScheduler(
            $this->spawnPointManager,
            $this->mobFactory,
            $checkInterval,
            $globalLimit,
            $debug,
            $showRange,
            $orphanCleanup
        );
        $this->getScheduler()->scheduleRepeatingTask($this->schedulerTask, 1);

        // 轨迹学习系统（Phase 1 录制 + Phase 2 匹配 + Phase 3 重放）
        $this->initLearning();

        $typeCounts = $this->spawnPointManager->countByType();
        $this->getLogger()->info(
            "MEBSpawner 已启用，刷怪点: " . count($this->spawnPointManager->getAll()) .
            " (原版 " . ($typeCounts['vanilla'] ?? 0) . " / 自定义AI " . ($typeCounts['custom'] ?? 0) . ")" .
            "，学习: " . ($this->learnEnabled ? '开启' : '关闭') .
            "，轨迹录制: " . ($this->trajectoryEnabled ? '开启' : '关闭')
        );
    }

    /**
     * 读取一个以「秒」为单位的配置项，转成内部 tick。
     * 优先读新的 *-seconds 键；若不存在则兼容旧 tick 键（按 tick 原样返回）。
     *
     * @param string $path   配置路径，如 "learn.trajectory.sample-seconds"
     * @param string $legacy 旧版 tick 键路径，如 "learn.trajectory.sample-ticks"
     * @param float  $defaultSeconds 缺省秒数
     * @param int    $minTicks 最小 tick 数（下限保护）
     */
    private function secondsToTicks(string $path, string $legacy, float $defaultSeconds, int $minTicks = 1): int
    {
        $seconds = $this->config->getNested($path, null);
        if ($seconds !== null) {
            return max($minTicks, (int)round((float)$seconds * self::TPS));
        }
        $old = $this->config->getNested($legacy, null);
        if ($old !== null) {
            return max($minTicks, (int)$old); // 旧配置本来就是 tick
        }
        return max($minTicks, (int)round($defaultSeconds * self::TPS));
    }

    /**
     * 初始化轨迹学习系统：读总开关，注册轨迹录制与定时刷盘
     */
    private function initLearning(): void
    {
        $this->learnEnabled = (bool)$this->config->getNested("learn.enabled", true);
        if (!$this->learnEnabled) {
            return;
        }

        $learnDebug = (bool)$this->config->getNested("learn.debug", false);

        // Phase 1 录制 + Phase 2 匹配 + Phase 3 重放参数
        $this->initTrajectory($learnDebug);

        // 定时刷盘（TrajectoryStore 逐条 append 已实时写盘，这里只清缓冲计数）
        // 0 秒表示不定时刷；允许 0 故不走通用下限保护
        $flushSeconds = $this->config->getNested("learn.flush-interval-seconds", null);
        if ($flushSeconds !== null) {
            $flushInterval = (int)round((float)$flushSeconds * self::TPS);
        } else {
            $flushInterval = (int)$this->config->getNested("learn.flush-interval", 1200); // 兼容旧 tick 键
        }
        if ($flushInterval > 0) {
            $trajStore = $this->trajectoryStore;
            $this->getScheduler()->scheduleRepeatingTask(new ClosureTask(
                function () use ($trajStore): void {
                    $trajStore?->flush();
                }
            ), $flushInterval);
        }
    }

    /**
     * 初始化轨迹录制（Phase 1）
     * 依赖 learn.enabled 总开关，并受 learn.trajectory.enabled 单独控制
     */
    private function initTrajectory(bool $learnDebug): void
    {
        $this->trajectoryEnabled = (bool)$this->config->getNested("learn.trajectory.enabled", false);
        if (!$this->trajectoryEnabled) {
            return;
        }

        $trajFile = $this->getDataFolder() . (string)$this->config->getNested(
            "learn.trajectory.data-file",
            "learn_trajectories.jsonl"
        );
        $maxTraj = max(1, (int)$this->config->getNested("learn.trajectory.max-per-group", 200));
        $this->trajectoryStore = new TrajectoryStore($trajFile, $maxTraj, $learnDebug);

        $sampleTicks = $this->secondsToTicks("learn.trajectory.sample-seconds", "learn.trajectory.sample-ticks", 0.15);
        $observeRadius = max(0.0, (float)$this->config->getNested("learn.trajectory.observe-radius", 16.0));
        $idleTimeout = max($sampleTicks + 1, $this->secondsToTicks("learn.trajectory.idle-seconds", "learn.trajectory.idle-timeout", 3.0));
        $maxDuration = max($idleTimeout + 1, $this->secondsToTicks("learn.trajectory.max-duration-seconds", "learn.trajectory.max-duration", 30.0));
        $minPoints = max(2, (int)$this->config->getNested("learn.trajectory.min-points", 5));

        $this->trajectoryRecorder = new TrajectoryRecorder(
            $this,
            $this->spawnPointManager,
            $this->trajectoryStore,
            $sampleTicks,
            $observeRadius,
            $idleTimeout,
            $maxDuration,
            $minPoints,
            $learnDebug
        );
        $this->getServer()->getPluginManager()->registerEvents($this->trajectoryRecorder, $this);

        // Phase 2：轨迹匹配与对齐器
        $matchMinScore = (float)$this->config->getNested("learn.trajectory.match-min-score", 0.3);
        $matchMinEndpoint = max(0.5, (float)$this->config->getNested("learn.trajectory.match-min-endpoint", 2.0));
        $matchMinScale = max(0.05, (float)$this->config->getNested("learn.trajectory.match-min-scale", 0.25));
        $matchMaxScale = max($matchMinScale, (float)$this->config->getNested("learn.trajectory.match-max-scale", 4.0));
        $matchCandidates = max(1, (int)$this->config->getNested("learn.trajectory.match-candidates", 20));
        $this->trajectoryMatcher = new TrajectoryMatcher(
            $this->trajectoryStore,
            $matchMinScore,
            $matchMinEndpoint,
            $matchMinScale,
            $matchMaxScale,
            $matchCandidates
        );

        // Phase 3：路线重放追击参数
        $this->phase3Enabled = (bool)$this->config->getNested("learn.trajectory.phase3.enabled", false);
        $this->phase3Speed = max(0.1, (float)$this->config->getNested("learn.trajectory.phase3.speed", 1.0));
        $this->phase3JumpHeight = max(0.1, (float)$this->config->getNested("learn.trajectory.phase3.jump-height", 0.5));
        $this->phase3CheckInterval = $this->secondsToTicks("learn.trajectory.phase3.check-interval-seconds", "learn.trajectory.phase3.check-interval", 1.0);
        $this->phase3Cooldown = $this->secondsToTicks("learn.trajectory.phase3.cooldown-seconds", "learn.trajectory.phase3.cooldown", 3.0);
        $this->phase3WaypointSpacing = max(0.5, (float)$this->config->getNested("learn.trajectory.phase3.waypoint-spacing", 2.5));
        $this->phase3MaxWaypoints = max(2, (int)$this->config->getNested("learn.trajectory.phase3.max-waypoints", 8));
        $this->phase3MaxGroupsPerTick = max(1, (int)$this->config->getNested("learn.trajectory.phase3.max-groups-per-tick", 8));
        // 卡住自动换路线
        $this->phase3StuckSwitchEnabled = (bool)$this->config->getNested("learn.trajectory.phase3.stuck-switch.enabled", true);
        $this->phase3StuckCheckTicks = $this->secondsToTicks("learn.trajectory.phase3.stuck-switch.check-seconds", "learn.trajectory.phase3.stuck-switch.check-ticks", 3.0, 20);
        $this->phase3StuckMinMove = max(0.05, (float)$this->config->getNested("learn.trajectory.phase3.stuck-switch.min-move", 0.5));
        $this->phase3StuckBlacklistTicks = $this->secondsToTicks("learn.trajectory.phase3.stuck-switch.blacklist-seconds", "learn.trajectory.phase3.stuck-switch.blacklist-ticks", 30.0, 0);
        $this->phase3StuckMaxBlacklist = max(1, (int)$this->config->getNested("learn.trajectory.phase3.stuck-switch.max-blacklist", 4));

        // Phase 3 集中协调器：目标驱动，同目标同方向共享一次轨迹筛选（可选关闭回退到单体模式）
        $coordinated = (bool)$this->config->getNested("learn.trajectory.phase3.coordinated", true);
        if ($this->phase3Enabled && $coordinated) {
            RouteCoordinator::init($this->trajectoryMatcher, $this->phase3MaxGroupsPerTick, $learnDebug);
            $this->getScheduler()->scheduleRepeatingTask(new ClosureTask(
                function (): void {
                    RouteCoordinator::getInstance()?->tick();
                }
            ), 1); // 每 tick 收集报名、分帧削峰
        }
    }

    public function onDisable(): void
    {
        RouteCoordinator::shutdown();
        if ($this->trajectoryStore !== null) {
            $this->trajectoryStore->flush();
        }
        if ($this->schedulerTask !== null) {
            $this->schedulerTask->getHandler()?->cancel();
            $this->schedulerTask = null;
        }
        self::$instance = null;
    }

    public static function getInstance(): ?Main
    {
        return self::$instance;
    }

    public function getSpawnPointManager(): SpawnPointManager
    {
        return $this->spawnPointManager;
    }

    public function getMobFactory(): MobFactory
    {
        return $this->mobFactory;
    }

    public function getFormFactory(): FormFactory
    {
        return $this->formFactory;
    }

    public function getSchedulerTask(): ?SpawnScheduler
    {
        return $this->schedulerTask;
    }

    public function isLearnEnabled(): bool
    {
        return $this->learnEnabled;
    }

    public function isTrajectoryEnabled(): bool
    {
        return $this->trajectoryEnabled;
    }

    public function getTrajectoryStore(): ?TrajectoryStore
    {
        return $this->trajectoryStore;
    }

    public function getTrajectoryRecorder(): ?TrajectoryRecorder
    {
        return $this->trajectoryRecorder;
    }

    public function getTrajectoryMatcher(): ?TrajectoryMatcher
    {
        return $this->trajectoryMatcher;
    }

    public function isPhase3Enabled(): bool
    {
        return $this->phase3Enabled;
    }

    public function getPhase3Speed(): float
    {
        return $this->phase3Speed;
    }

    public function getPhase3JumpHeight(): float
    {
        return $this->phase3JumpHeight;
    }

    public function getPhase3CheckInterval(): int
    {
        return $this->phase3CheckInterval;
    }

    public function getPhase3Cooldown(): int
    {
        return $this->phase3Cooldown;
    }

    public function getPhase3WaypointSpacing(): float
    {
        return $this->phase3WaypointSpacing;
    }

    public function getPhase3MaxWaypoints(): int
    {
        return $this->phase3MaxWaypoints;
    }

    public function getPhase3MaxGroupsPerTick(): int
    {
        return $this->phase3MaxGroupsPerTick;
    }

    public function isPhase3StuckSwitchEnabled(): bool
    {
        return $this->phase3StuckSwitchEnabled;
    }

    public function getPhase3StuckCheckTicks(): int
    {
        return $this->phase3StuckCheckTicks;
    }

    public function getPhase3StuckMinMove(): float
    {
        return $this->phase3StuckMinMove;
    }

    public function getPhase3StuckBlacklistTicks(): int
    {
        return $this->phase3StuckBlacklistTicks;
    }

    public function getPhase3StuckMaxBlacklist(): int
    {
        return $this->phase3StuckMaxBlacklist;
    }

    public function getRouteCoordinator(): ?RouteCoordinator
    {
        return RouteCoordinator::getInstance();
    }
}
