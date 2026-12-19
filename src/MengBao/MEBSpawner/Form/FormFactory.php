<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Form;

use MengBao\MEBSpawner\Main;
use pocketmine\player\Player;

/**
 * GUI入口与可用性判断
 */
final class FormFactory
{
    public function __construct(private readonly Main $plugin) {}

    /** MEBForms 是否可用 */
    public function isAvailable(): bool
    {
        return class_exists(\MengBao\MEBForms\SimpleForm::class);
    }

    /** 打开主菜单 */
    public function openMain(Player $player): void
    {
        if (!$this->isAvailable()) {
            $player->sendMessage(Style::prefix() . Style::VAL_ALT . '需要安装 MEBForms 插件才能使用GUI功能');
            return;
        }
        MainMenuForm::open($this->plugin, $player);
    }
}
