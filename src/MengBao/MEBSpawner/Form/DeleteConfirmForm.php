<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Form;

use MengBao\MEBSpawner\Main;
use MengBao\MEBForms\ModalForm;
use pocketmine\player\Player;

/**
 * 删除确认
 */
final class DeleteConfirmForm
{
    public static function open(Main $plugin, Player $player, string $id): void
    {
        $point = $plugin->getSpawnPointManager()->get($id);
        if ($point === null) {
            $player->sendMessage(Style::prefix() . Style::VAL_ALT . '刷怪点不存在或已被删除');
            ListForm::open($plugin, $player);
            return;
        }

        $form = new ModalForm(function (Player $player, $data) use ($plugin, $id): void {
            if ($data === null || $data === false) {
                DetailForm::open($plugin, $player, $id);
                return;
            }

            // 先清除该点下的生物，再删数据
            $scheduler = $plugin->getSchedulerTask();
            if ($scheduler !== null) {
                $scheduler->clearPoint($id);
            }
            if ($plugin->getSpawnPointManager()->remove($id)) {
                $player->sendMessage(Style::prefix() . Style::VAL . '已删除刷怪点 ' . Style::WHITE . $id . Style::VAL . ' 及其生成的生物');
            } else {
                $player->sendMessage(Style::prefix() . Style::VAL_ALT . '删除失败，刷怪点可能已被移除');
            }
            ListForm::open($plugin, $player);
        });

        $form->setTitle(Style::title('确认删除'));
        $content = Style::VAL_ALT . '⚠ 确定要删除刷怪点「' . $point->getName() . '」吗？' . Style::RESET . "\n\n"
            . Style::KEY . 'ID' . Style::DIM . ': ' . Style::WHITE . $id . "\n"
            . Style::DIM . '该点下所有由插件生成的生物也会被一并清除，此操作不可撤销。';
        $form->setContent($content);
        $form->setButton1(Style::VAL_ALT . '确认删除');
        $form->setButton2(Style::BTN . '取消');

        $player->sendForm($form);
    }
}
