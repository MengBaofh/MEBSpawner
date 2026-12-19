<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Form;

use MengBao\MEBSpawner\Main;
use MengBao\MEBForms\SimpleForm;
use pocketmine\player\Player;

/**
 * 刷怪点列表
 */
final class ListForm
{
    public static function open(Main $plugin, Player $player): void
    {
        $points = $plugin->getSpawnPointManager()->getAll();
        $ids = array_keys($points);

        $form = new SimpleForm(function (Player $player, $data) use ($plugin, $ids): void {
            if ($data === null) {
                MainMenuForm::open($plugin, $player);
                return;
            }
            if ($data === count($ids)) {
                MainMenuForm::open($plugin, $player);
                return;
            }
            $id = $ids[$data] ?? null;
            if ($id !== null) {
                DetailForm::open($plugin, $player, $id);
            }
        });

        $form->setTitle(Style::title('刷怪点列表'));
        $content = Style::kv('总数', count($points)) . "\n";
        $content .= Style::DIM . '点击一个刷怪点查看详情与管理。' . Style::RESET;
        $form->setContent($content);

        foreach ($points as $id => $point) {
            $state = $point->isEnabled() ? Style::VAL . '启用' : Style::VAL_ALT . '停用';
            $text = Style::KEY . $point->getName() . Style::RESET . ' ' . Style::BTN . '(' . $id . ')' . Style::RESET . "\n"
                . Style::BTN . '上限 ' . Style::VAL . $point->getMaxMobs()
                . Style::BTN . ' | 每 ' . Style::VAL . $point->getInterval() . '秒'
                . Style::BTN . ' | ' . $state;
            $form->addButton($text, 0, 'textures/ui/anvil_icon');
        }
        $form->addButton(Style::BTN . '返回主菜单' . Style::RESET, 0, 'textures/ui/arrow_left');

        $player->sendForm($form);
    }
}
