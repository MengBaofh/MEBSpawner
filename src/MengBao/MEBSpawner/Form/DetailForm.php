<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Form;

use MengBao\MEBSpawner\Config\SpawnPoint;
use MengBao\MEBSpawner\Main;
use MengBao\MEBForms\SimpleForm;
use pocketmine\entity\Location;
use pocketmine\player\Player;

/**
 * 刷怪点详情与管理入口
 */
final class DetailForm
{
    public static function open(Main $plugin, Player $player, string $id): void
    {
        $point = $plugin->getSpawnPointManager()->get($id);
        if ($point === null) {
            $player->sendMessage(Style::prefix() . Style::VAL_ALT . '刷怪点不存在或已被删除');
            ListForm::open($plugin, $player);
            return;
        }

        $form = new SimpleForm(function (Player $player, $data) use ($plugin, $id): void {
            if ($data === null) {
                ListForm::open($plugin, $player);
                return;
            }
            match ($data) {
                0 => self::teleport($plugin, $player, $id),
                1 => EditForm::open($plugin, $player, $id),
                2 => DeleteConfirmForm::open($plugin, $player, $id),
                3 => ListForm::open($plugin, $player),
                default => null,
            };
        });

        $mobs = [];
        foreach ($point->getMobs() as $m) {
            $mobs[] = ($m['id'] ?? '?') . '×' . ($m['weight'] ?? 1);
        }
        $mobStr = empty($mobs) ? '无' : implode(', ', $mobs);

        $form->setTitle(Style::title($point->getName()));
        $content = Style::kv('ID', $id) . "\n"
            . Style::kv('世界', $point->getWorld()) . "\n"
            . Style::kv('坐标', (string)round($point->getX(), 1) . ', ' . round($point->getY(), 1) . ', ' . round($point->getZ(), 1)) . "\n"
            . Style::kv('半径', $point->getRadius() . ' 格') . "\n"
            . Style::kv('上限', $point->getMaxMobs() . ' 只') . "\n"
            . Style::kv('刷新间隔', $point->getInterval() . ' 秒') . "\n"
            . Style::KEY . '越界策略' . Style::DIM . ': ' . Style::oobLabel($point->getOutOfBounds()) . "\n"
            . Style::KEY . '类型' . Style::DIM . ': ' . Style::typeLabel($point->getType()) . "\n"
            . Style::kv('生物', $mobStr) . "\n"
            . Style::KEY . '状态' . Style::DIM . ': ' . Style::enabledLabel($point->isEnabled()) . "\n"
            . Style::DIM . '选择操作：';
        $form->setContent($content);

        $form->addButton(Style::KEY . '🚀 传送到此处' . Style::RESET, 0, 'textures/ui/compass');
        $form->addButton(Style::KEY_ALT . '✏️ 编辑参数' . Style::RESET, 0, 'textures/ui/edit_icon');
        $form->addButton(Style::VAL_ALT . '🗑 删除刷怪点' . Style::RESET, 0, 'textures/ui/trash');
        $form->addButton(Style::BTN . '返回列表' . Style::RESET, 0, 'textures/ui/arrow_left');

        $player->sendForm($form);
    }

    private static function teleport(Main $plugin, Player $player, string $id): void
    {
        $point = $plugin->getSpawnPointManager()->get($id);
        if ($point === null) {
            return;
        }
        $world = $plugin->getServer()->getWorldManager()->getWorldByName($point->getWorld());
        if ($world === null) {
            $player->sendMessage(Style::prefix() . Style::VAL_ALT . '世界未加载，无法传送');
            return;
        }
        $player->teleport(new Location(
            $point->getX(), $point->getY(), $point->getZ(),
            $world, $point->getYaw(), 0.0
        ));
        $player->sendMessage(Style::prefix() . Style::VAL . '已传送到 ' . Style::WHITE . $point->getName());
    }
}
