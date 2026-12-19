<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Form;

use MengBao\MEBSpawner\Config\SpawnPoint;
use MengBao\MEBSpawner\Main;
use MengBao\MEBForms\CustomForm;
use pocketmine\player\Player;

/**
 * 编辑刷怪点参数
 */
final class EditForm
{
    public static function open(Main $plugin, Player $player, string $id): void
    {
        $point = $plugin->getSpawnPointManager()->get($id);
        if ($point === null) {
            $player->sendMessage(Style::prefix() . Style::VAL_ALT . '刷怪点不存在或已被删除');
            ListForm::open($plugin, $player);
            return;
        }

        $oobOptions = ['死亡 (kill)', '传回刷怪点 (teleport)', '不处理 (none)'];
        $policies = [SpawnPoint::OOB_KILL, SpawnPoint::OOB_TELEPORT, SpawnPoint::OOB_NONE];
        $defaultOob = array_search($point->getOutOfBounds(), $policies, true);
        $defaultOob = $defaultOob === false ? 0 : $defaultOob;

        $form = new CustomForm(function (Player $player, $data) use ($plugin, $id, $policies, $oobOptions): void {
            if ($data === null) {
                DetailForm::open($plugin, $player, $id);
                return;
            }

            $manager = $plugin->getSpawnPointManager();
            $cur = $manager->get($id);
            if ($cur === null) {
                $player->sendMessage(Style::prefix() . Style::VAL_ALT . '刷怪点已不存在');
                ListForm::open($plugin, $player);
                return;
            }

            // label 占一个下标，先去掉前置占位再按控件顺序取值
            $v = FormData::values($data);
            $oobIndex = (int)($v[0] ?? 0);
            $interval = max(1, (int)round((float)($v[1] ?? $cur->getInterval())));
            $maxMobs = max(1, (int)round((float)($v[2] ?? $cur->getMaxMobs())));
            $enabled = (bool)($v[3] ?? true);

            $wasEnabled = $cur->isEnabled();

            // 一次性改完再存盘，避免多次 save
            $cur->setOutOfBounds($policies[$oobIndex] ?? SpawnPoint::OOB_KILL);
            $cur->setInterval($interval);
            $cur->setMaxMobs($maxMobs);
            $cur->setEnabled($enabled);
            $manager->save();

            // 启用 → 停用：立即清除该点已生成的生物
            $cleared = 0;
            if ($wasEnabled && !$enabled) {
                $scheduler = $plugin->getSchedulerTask();
                if ($scheduler !== null) {
                    $scheduler->clearPoint($id);
                    $cleared = 1;
                }
            }

            $msg = Style::prefix() . Style::VAL . '参数已保存';
            if ($cleared > 0) {
                $msg .= Style::BTN . ' · 已停用并清除该点生物';
            }
            $player->sendMessage($msg);
            DetailForm::open($plugin, $player, $id);
        });

        $form->setTitle(Style::title('编辑 · ' . $point->getName()));
        $form->addLabel(Style::DIM . '修改后即时生效，无需重启。' . Style::RESET);
        $form->addDropdown(Style::KEY . '越界策略' . Style::RESET, $oobOptions, $defaultOob);
        $form->addSlider(Style::KEY . '刷新间隔（秒）' . Style::RESET, 1.0, 120.0, 1.0, (float)$point->getInterval());
        $form->addSlider(Style::KEY . '生物上限（只）' . Style::RESET, 1.0, 100.0, 1.0, (float)$point->getMaxMobs());
        $form->addToggle(Style::KEY . '启用刷怪点' . Style::RESET, $point->isEnabled());

        $player->sendForm($form);
    }
}
