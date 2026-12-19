<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Learn;

use MengBao\MEBMobAI\Action\Action;
use MengBao\MEBMobAI\Entity\AIEntity;
use pocketmine\math\Vector3;

/**
 * 路线移动动作（Phase 3）
 *
 * 与 MoveToAction（只水平）+ JumpAction（只垂直且串行）不同，
 * 本动作把「朝目标水平移动」和「需要时起跳」合在一次 execute 中，
 * 实现复刻玩家路线时的「边跳边走」（跳上高台）。
 *
 * 继承 MEBMobAI 的 Action 接口，由 RouteReplayBehavior 注入动作队列；
 * 动作队列在行为链之后执行，拥有最高运动控制权。
 */
final class RouteMoveAction extends Action
{
    private bool $jumped = false;

    /** 停滞检测：连续多 tick 水平距离没缩短就强制完成，防止撞墙/无效目标把队列卡死 */
    private float $lastHoriz = PHP_FLOAT_MAX;
    private int $stagnantTicks = 0;

    public function __construct(
        private Vector3 $target,
        private float $speed = 1.0,
        private float $minDistance = 0.7,
        private float $jumpHeight = 0.5,
        private bool $needJump = false
    ) {}

    public function execute(AIEntity $entity): bool
    {
        $pos = $entity->getLocation();
        $dx = $this->target->x - $pos->x;
        $dz = $this->target->z - $pos->z;
        $horiz = sqrt($dx * $dx + $dz * $dz);

        // 到达判定：只看水平距离。
        // 不再校验 abs(dy)：录制轨迹可能是"从高台掉下来"，对齐后目标 Y 会落到地下，
        // 若要求高度也接近则永远无法到达，动作卡死、队列不推进，表现为原地抽搐。
        // 垂直方向交给重力自然贴地，爬升靠下面的 needJump 起跳处理。
        if ($horiz <= $this->minDistance) {
            $this->completed = true;
            return true;
        }

        // 停滞兜底：连续 N tick 水平距离没有明显缩短，强制完成本动作。
        // 防止目标落在墙里/地下等不可达位置时永久卡住。
        if ($horiz < $this->lastHoriz - 0.02) {
            $this->stagnantTicks = 0;
        } else {
            $this->stagnantTicks++;
        }
        $this->lastHoriz = $horiz;
        if ($this->stagnantTicks >= 40) { // 约 2 秒无进展
            $this->completed = true;
            return true;
        }

        if ($horiz > 1e-4) {
            $motion = $entity->getMotion();
            $mx = ($dx / $horiz) * $this->speed * 0.15;
            $mz = ($dz / $horiz) * $this->speed * 0.15;
            $my = $motion->y;

            // 需要爬升且已落地时起跳（每个 waypoint 只跳一次）。
            // 起跳判据用 needJump 标志（来自录制的 jump 标记），不再依赖 dy>0.3：
            // 对齐后 dy 可能是负的（整段轨迹净下降），但其中某段确实需要跳过台阶。
            if ($this->needJump && !$this->jumped && $entity->onGround) {
                $my = $this->jumpHeight;
                $this->jumped = true;
            }

            $entity->setMotion(new Vector3($mx, $my, $mz));
            $yaw = atan2($dz, $dx) * 180 / M_PI - 90;
            $entity->setRotation($yaw, $pos->pitch);
        }

        return false;
    }

    public function reset(): void
    {
        parent::reset();
        $this->jumped = false;
        $this->lastHoriz = PHP_FLOAT_MAX;
        $this->stagnantTicks = 0;
    }

    public function getName(): string
    {
        return "RouteMove";
    }

    public function getTarget(): Vector3
    {
        return $this->target;
    }

    public function needJump(): bool
    {
        return $this->needJump;
    }
}
