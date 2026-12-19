<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Form;

use MengBao\MEBSpawner\Main;
use MengBao\MEBForms\SimpleForm;
use pocketmine\player\Player;

/**
 * 主菜单
 */
final class MainMenuForm
{
    public static function open(Main $plugin, Player $player): void
    {
        $form = new SimpleForm(function (Player $player, $data) use ($plugin): void {
            if ($data === null) {
                return;
            }
            match ($data) {
                0 => CreateForm::open($plugin, $player),
                1 => ListForm::open($plugin, $player),
                2 => self::reload($plugin, $player),
                default => null,
            };
        });

        $count = count($plugin->getSpawnPointManager()->getAll());
        $counts = $plugin->getSpawnPointManager()->countByType();
        $config = $plugin->getConfig();

        $form->setTitle(Style::title('刷怪点管理'));
        $content = Style::kv('刷怪点总数', $count) . "\n";
        $content .= Style::KEY . '原版' . Style::DIM . ': ' . Style::VAL . ($counts['vanilla'] ?? 0)
            . Style::BTN . '  | 自定义AI' . Style::DIM . ': ' . Style::VAL . ($counts['custom'] ?? 0) . "\n";
        $content .= Style::kv('全局上限', (int)$config->get('global-limit', 200)) . "\n";
        $content .= Style::kv('范围粒子', ((bool)$config->get('show-range', true) ? '开启' : '关闭')) . "\n";
        $content .= Style::KEY . '轨迹学习' . Style::DIM . ': ' . ($plugin->isLearnEnabled() ? Style::VAL . '开启' : Style::VAL_ALT . '关闭') . "\n";
        $content .= Style::DIM . '当前位置建点，或在列表中管理已有刷怪点。' . Style::RESET;
        $form->setContent($content);

        $form->addButton(Style::KEY . '➕ 创建刷怪点' . Style::RESET, 0, 'textures/ui/color_plus');
        $form->addButton(Style::KEY_ALT . '📋 刷怪点列表' . Style::RESET, 0, 'textures/ui/list');
        $form->addButton(Style::BTN . '🔄 重载配置' . Style::RESET, 0, 'textures/ui/refresh');

        $player->sendForm($form);
    }

    private static function reload(Main $plugin, Player $player): void
    {
        $plugin->getSpawnPointManager()->reload();
        $player->sendMessage(Style::prefix() . Style::VAL . '配置已重载');
        self::open($plugin, $player);
    }
}
