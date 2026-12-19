<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Learn;

use MengBao\MEBSpawner\Config\SpawnPoint;
use MengBao\MEBSpawner\Config\SpawnPointManager;
use MengBao\MEBSpawner\Main;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerMoveEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\player\Player;
use pocketmine\Server;

/**
 * 轨迹录制器（Phase 1）
 *
 * 只在 custom 刷怪点附近录制玩家的连续移动路线。玩家进入某点范围即开始一条轨迹，
 * 锁定该点归属；离开范围 / 静止超时 / 超过最大时长 / 退出游戏时结束并落盘。
 */
final class TrajectoryRecorder implements Listener
{
    /**
     * @var array<string, array{
     *   pointId: string,
     *   mobId: string,
     *   world: string,
     *   groups: string[],
     *   startTick: int,
     *   lastSampleTick: int,
     *   lastMoveTick: int,
     *   lastPos: array{0: float, 1: float, 2: float},
     *   points: array,
     *   distance: float
     * }>
     */
    private array $active = [];

    public function __construct(
        private Main $plugin,
        private SpawnPointManager $manager,
        private TrajectoryStore $store,
        private int $sampleTicks = 3,
        private float $observeRadius = 16.0,
        private int $idleTimeoutTicks = 60,
        private int $maxDurationTicks = 600,
        private int $minPoints = 5,
        private bool $debug = false
    ) {}

    public function onPlayerMove(PlayerMoveEvent $event): void
    {
        $player = $event->getPlayer();
        $name = $player->getName();
        $tick = Server::getInstance()->getTick();
        $to = $event->getTo();
        $from = $event->getFrom();

        // 真正的位移才算（原地转头不记）
        $moved = abs($from->x - $to->x) >= 0.05
            || abs($from->y - $to->y) >= 0.05
            || abs($from->z - $to->z) >= 0.05;

        if (!isset($this->active[$name])) {
            if (!$moved) {
                return;
            }
            // 尝试开始一条轨迹：找到玩家所在的 custom 点
            $point = $this->findCustomPoint($player);
            if ($point === null) {
                return;
            }
            $mobs = $point->getMobs();
            $mobId = (string)($mobs[0]['id'] ?? 'unknown');
            $loc = $player->getLocation();
            $this->active[$name] = [
                'pointId' => $point->getId(),
                'mobId' => $mobId,
                'world' => $loc->getWorld()->getFolderName(),
                'groups' => array_values(array_unique(array_filter([
                    'point:' . $point->getId(),
                    $mobId !== '' ? 'type:' . $mobId : '',
                ]))),
                'startTick' => $tick,
                'lastSampleTick' => $tick,
                'lastMoveTick' => $tick,
                'lastPos' => [$to->x, $to->y, $to->z],
                'points' => [],
                'distance' => 0.0,
            ];
            // 起点算第一个路点
            $this->sample($player, $to->x, $to->y, $to->z, $to->yaw);
            return;
        }

        $session = &$this->active[$name];

        // 结束条件：超出锁定点范围 / 静止超时 / 超过最大时长
        if ($this->outOfRange($player, $session['pointId'])
            || ($tick - $session['lastMoveTick']) >= $this->idleTimeoutTicks
            || ($tick - $session['startTick']) >= $this->maxDurationTicks
        ) {
            $this->finish($name, $tick);
            return;
        }

        if (!$moved) {
            return;
        }
        $session['lastMoveTick'] = $tick;

        // 采样节流：按固定 tick 间隔记录路点，避免每 tick 一条
        if ($tick - $session['lastSampleTick'] < $this->sampleTicks) {
            return;
        }
        $session['lastSampleTick'] = $tick;
        $this->sample($player, $to->x, $to->y, $to->z, $to->yaw);
    }

    public function onPlayerQuit(PlayerQuitEvent $event): void
    {
        $name = $event->getPlayer()->getName();
        if (isset($this->active[$name])) {
            $this->finish($name, Server::getInstance()->getTick());
        }
    }

    /** 记录一个路点并累加距离 */
    private function sample(Player $player, float $x, float $y, float $z, float $yaw): void
    {
        $name = $player->getName();
        $session = &$this->active[$name];
        $tick = Server::getInstance()->getTick();

        $dx = $x - $session['lastPos'][0];
        $dy = $y - $session['lastPos'][1];
        $dz = $z - $session['lastPos'][2];
        $session['distance'] += sqrt($dx * $dx + $dy * $dy + $dz * $dz);
        $session['lastPos'] = [$x, $y, $z];

        $session['points'][] = [
            't' => $tick - $session['startTick'],
            'x' => round($x, 2),
            'y' => round($y, 2),
            'z' => round($z, 2),
            'yaw' => round($yaw, 1),
            'ground' => $player->isOnGround(),
            'sprint' => $player->isSprinting(),
            'swim' => $player->isSwimming(),
            'action' => $this->detectAction($player, $dy),
        ];
    }

    /** 判定当前路点动作标记 */
    private function detectAction(Player $player, float $dy): string
    {
        if ($player->isSwimming()) {
            return Trajectory::ACT_SWIM;
        }
        if ($dy > 0.06) {
            return Trajectory::ACT_JUMP;
        }
        if ($dy < -0.10) {
            return Trajectory::ACT_FALL;
        }
        if ($player->isSprinting()) {
            return Trajectory::ACT_SPRINT;
        }
        return Trajectory::ACT_WALK;
    }

    /** 结束当前录制并落盘 */
    private function finish(string $name, int $endTick): void
    {
        $session = $this->active[$name] ?? null;
        unset($this->active[$name]);
        if ($session === null) {
            return;
        }
        $points = $session['points'];
        if (count($points) < $this->minPoints || empty($session['groups'])) {
            return;
        }

        $traj = new Trajectory(
            $name . '_' . $session['startTick'],
            $session['world'],
            $name,
            $session['startTick'],
            $endTick,
            $points,
            $session['groups'],
            $session['distance']
        );
        $this->store->push($traj);
    }

    /** 找玩家所在的第一个可用 custom 刷怪点 */
    private function findCustomPoint(Player $player): ?SpawnPoint
    {
        $loc = $player->getLocation();
        $worldName = $loc->getWorld()->getFolderName();
        foreach ($this->manager->getByType(SpawnPoint::TYPE_CUSTOM) as $point) {
            if (!$point->isEnabled() || $point->getWorld() !== $worldName) {
                continue;
            }
            $dx = $loc->x - $point->getX();
            $dz = $loc->z - $point->getZ();
            $reach = $point->getRadius() + $this->observeRadius;
            if (($dx * $dx + $dz * $dz) > ($reach * $reach)) {
                continue;
            }
            $scheduler = $this->plugin->getSchedulerTask();
            if ($scheduler === null || $scheduler->getAliveCountPublic($point->getId()) <= 0) {
                continue;
            }
            return $point;
        }
        return null;
    }

    /** 玩家是否离开锁定点范围 */
    private function outOfRange(Player $player, string $pointId): bool
    {
        $point = $this->manager->get($pointId);
        if ($point === null || !$point->isEnabled()) {
            return true;
        }
        $loc = $player->getLocation();
        if ($loc->getWorld()->getFolderName() !== $point->getWorld()) {
            return true;
        }
        $dx = $loc->x - $point->getX();
        $dz = $loc->z - $point->getZ();
        $reach = $point->getRadius() + $this->observeRadius;
        return ($dx * $dx + $dz * $dz) > ($reach * $reach);
    }

    /** 当前正在录制的玩家数（调试/命令用） */
    public function activeCount(): int
    {
        return count($this->active);
    }
}
