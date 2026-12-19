<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Config;

use pocketmine\utils\Config;

/**
 * 刷怪点管理器，负责 YAML 读写
 */
final class SpawnPointManager
{
    /** @var array<string, SpawnPoint> */
    private array $points = [];

    public function __construct(private Config $config)
    {
        $this->load();
    }

    private function load(): void
    {
        $this->points = [];
        $raw = $this->config->get("points", []);
        if (!is_array($raw)) {
            return;
        }
        foreach ($raw as $id => $data) {
            if (is_array($data)) {
                $this->points[(string)$id] = SpawnPoint::fromArray((string)$id, $data);
            }
        }
    }

    public function add(SpawnPoint $point): void
    {
        $this->points[$point->getId()] = $point;
        $this->save();
    }

    public function remove(string $id): bool
    {
        if (!isset($this->points[$id])) {
            return false;
        }
        unset($this->points[$id]);
        $this->save();
        return true;
    }

    public function get(string $id): ?SpawnPoint
    {
        return $this->points[$id] ?? null;
    }

    public function has(string $id): bool
    {
        return isset($this->points[$id]);
    }

    /**
     * 修改某点的越界策略，返回是否成功
     */
    public function setOutOfBounds(string $id, string $policy): bool
    {
        if (!isset($this->points[$id])) {
            return false;
        }
        $this->points[$id]->setOutOfBounds($policy);
        $this->save();
        return true;
    }

    /**
     * 修改某点的刷新间隔（秒），返回是否成功
     */
    public function setInterval(string $id, int $seconds): bool
    {
        if (!isset($this->points[$id])) {
            return false;
        }
        $this->points[$id]->setInterval(max(1, $seconds));
        $this->save();
        return true;
    }

    /**
     * 修改某点的生物上限，返回是否成功
     */
    public function setMaxMobs(string $id, int $max): bool
    {
        if (!isset($this->points[$id])) {
            return false;
        }
        $this->points[$id]->setMaxMobs(max(1, $max));
        $this->save();
        return true;
    }

    /** @return array<string, SpawnPoint> */
    public function getAll(): array
    {
        return $this->points;
    }

    /**
     * 按类型筛选刷怪点
     * @return array<string, SpawnPoint>
     */
    public function getByType(string $type): array
    {
        $type = SpawnPoint::normalizeType($type);
        $result = [];
        foreach ($this->points as $id => $point) {
            if ($point->getType() === $type) {
                $result[$id] = $point;
            }
        }
        return $result;
    }

    /** 统计各类型刷怪点数量 */
    public function countByType(): array
    {
        $counts = [SpawnPoint::TYPE_VANILLA => 0, SpawnPoint::TYPE_CUSTOM => 0];
        foreach ($this->points as $point) {
            $counts[$point->getType()] = ($counts[$point->getType()] ?? 0) + 1;
        }
        return $counts;
    }

    public function save(): void
    {
        $data = [];
        foreach ($this->points as $id => $point) {
            $data[$id] = $point->toArray();
        }
        $this->config->set("points", $data);
        $this->config->save();
    }

    public function reload(): void
    {
        $this->config->reload();
        $this->load();
    }

    /**
     * 生成唯一ID
     */
    public function generateId(string $name): string
    {
        $base = preg_replace('/[^\p{L}\p{N}]+/u', '_', $name) ?? 'point';
        $base = trim($base, '_');
        if ($base === '') {
            $base = 'point';
        }
        $id = $base;
        $i = 1;
        while (isset($this->points[$id])) {
            $id = $base . '_' . $i;
            $i++;
        }
        return $id;
    }
}
