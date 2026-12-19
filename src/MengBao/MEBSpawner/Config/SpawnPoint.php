<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Config;

use pocketmine\math\Vector3;

/**
 * 单个刷怪点数据
 *
 * interval 单位为「秒」，调度器内部换算成 tick（1 秒 = 20 tick）。
 * outOfBounds 控制生物走出刷怪半径后的行为：kill / teleport / none。
 * type 区分两套刷怪点：vanilla（原版生物）/ custom（MEBMobAI 自定义AI生物）。
 */
final class SpawnPoint
{
    public const OOB_KILL = 'kill';
    public const OOB_TELEPORT = 'teleport';
    public const OOB_NONE = 'none';

    /** 刷怪点类型 */
    public const TYPE_VANILLA = 'vanilla';
    public const TYPE_CUSTOM = 'custom';

    /** 数据格式版本：v2 起 interval 以秒计，v1 为 tick；v3 起增加 type */
    private const FORMAT_VERSION = 3;

    public function __construct(
        private string $id,
        private string $name,
        private string $world,
        private float $x,
        private float $y,
        private float $z,
        private float $yaw = 0.0,
        private float $radius = 5.0,
        private int $interval = 5,
        private int $maxMobs = 10,
        private array $mobs = [],
        private bool $enabled = true,
        private string $outOfBounds = self::OOB_KILL,
        private string $type = self::TYPE_VANILLA
    ) {}

    public function getId(): string { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getWorld(): string { return $this->world; }
    public function getX(): float { return $this->x; }
    public function getY(): float { return $this->y; }
    public function getZ(): float { return $this->z; }
    public function getYaw(): float { return $this->yaw; }
    public function getRadius(): float { return $this->radius; }
    /** 刷新间隔（秒） */
    public function getInterval(): int { return $this->interval; }
    /** 刷新间隔换算为 tick */
    public function getIntervalTicks(int $tps = 20): int { return max(1, $this->interval * $tps); }
    public function getMaxMobs(): int { return $this->maxMobs; }
    public function getMobs(): array { return $this->mobs; }
    public function isEnabled(): bool { return $this->enabled; }
    /** 越界策略：kill / teleport / none */
    public function getOutOfBounds(): string { return $this->outOfBounds; }
    /** 刷怪点类型：vanilla / custom */
    public function getType(): string { return $this->type; }
    public function isCustom(): bool { return $this->type === self::TYPE_CUSTOM; }

    public function getPosition(): Vector3
    {
        return new Vector3($this->x, $this->y, $this->z);
    }

    public function setEnabled(bool $enabled): void { $this->enabled = $enabled; }
    public function setInterval(int $seconds): void { $this->interval = max(1, $seconds); }
    public function setMaxMobs(int $max): void { $this->maxMobs = max(1, $max); }
    public function setMobs(array $mobs): void { $this->mobs = $mobs; }
    public function setOutOfBounds(string $policy): void
    {
        $this->outOfBounds = self::normalizeOutOfBounds($policy);
    }
    public function setType(string $type): void { $this->type = self::normalizeType($type); }

    public static function normalizeOutOfBounds(string $policy): string
    {
        $p = strtolower(trim($policy));
        return match ($p) {
            self::OOB_TELEPORT => self::OOB_TELEPORT,
            self::OOB_NONE => self::OOB_NONE,
            default => self::OOB_KILL,
        };
    }

    public static function normalizeType(string $type): string
    {
        return strtolower(trim($type)) === self::TYPE_CUSTOM ? self::TYPE_CUSTOM : self::TYPE_VANILLA;
    }

    /**
     * 转为数组用于持久化
     */
    public function toArray(): array
    {
        return [
            "v" => self::FORMAT_VERSION,
            "name" => $this->name,
            "world" => $this->world,
            "x" => $this->x,
            "y" => $this->y,
            "z" => $this->z,
            "yaw" => $this->yaw,
            "radius" => $this->radius,
            "interval" => $this->interval,
            "max_mobs" => $this->maxMobs,
            "mobs" => $this->mobs,
            "enabled" => $this->enabled,
            "out_of_bounds" => $this->outOfBounds,
            "type" => $this->type,
        ];
    }

    /**
     * 从数组还原
     */
    public static function fromArray(string $id, array $data): self
    {
        $version = (int)($data['v'] ?? 1);
        $interval = (int)($data["interval"] ?? 5);

        // v1 旧配置的 interval 是 tick，自动换算为秒（20 tick = 1 秒）
        if ($version < self::FORMAT_VERSION && $interval > 15) {
            $interval = max(1, (int)round($interval / 20));
        }
        $interval = max(1, $interval);

        return new self(
            $id,
            (string)($data["name"] ?? $id),
            (string)($data["world"] ?? "world"),
            (float)($data["x"] ?? 0.0),
            (float)($data["y"] ?? 0.0),
            (float)($data["z"] ?? 0.0),
            (float)($data["yaw"] ?? 0.0),
            (float)($data["radius"] ?? 5.0),
            $interval,
            (int)($data["max_mobs"] ?? 10),
            is_array($data["mobs"] ?? null) ? $data["mobs"] : [],
            (bool)($data["enabled"] ?? true),
            self::normalizeOutOfBounds((string)($data["out_of_bounds"] ?? self::OOB_KILL)),
            self::normalizeType((string)($data["type"] ?? self::TYPE_VANILLA))
        );
    }
}
