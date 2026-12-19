<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Form;

use MengBao\MEBSpawner\Config\SpawnPoint;
use MengBao\MEBSpawner\Main;
use MengBao\MEBForms\CustomForm;
use pocketmine\player\Player;

/**
 * 创建刷怪点
 */
final class CreateForm
{
    public static function open(Main $plugin, Player $player): void
    {
        $oobOptions = ['死亡 (kill)', '传回刷怪点 (teleport)', '不处理 (none)'];
        $typeOptions = ['原版生物 (vanilla)', '自定义AI生物 (custom)'];

        $form = new CustomForm(function (Player $player, $data) use ($plugin, $oobOptions, $typeOptions): void {
            if ($data === null) {
                MainMenuForm::open($plugin, $player);
                return;
            }

            $manager = $plugin->getSpawnPointManager();
            // label 占一个下标，先去掉前置占位再按控件顺序取值
            $v = FormData::values($data);
            $name = trim((string)($v[0] ?? ''));
            if ($name === '') {
                $name = '刷怪点' . (count($manager->getAll()) + 1);
            }
            $radius = max(1.0, (float)($v[1] ?? 5));
            $maxMobs = max(1, (int)round((float)($v[2] ?? 10)));
            $interval = max(1, (int)round((float)($v[3] ?? 5)));
            $oobIndex = (int)($v[4] ?? 0);
            $mobId = strtolower(trim((string)($v[5] ?? 'zombie')) ?: 'zombie');
            $typeIndex = (int)($v[6] ?? 0);

            $policies = [SpawnPoint::OOB_KILL, SpawnPoint::OOB_TELEPORT, SpawnPoint::OOB_NONE];
            $policy = $policies[$oobIndex] ?? SpawnPoint::OOB_KILL;
            $type = $typeIndex === 1 ? SpawnPoint::TYPE_CUSTOM : SpawnPoint::TYPE_VANILLA;

            // custom 点：校验生物 ID 是否在注册表；不在则取第一个可用的
            if ($type === SpawnPoint::TYPE_CUSTOM) {
                $available = $plugin->getMobFactory()->getAvailableCustomMobs();
                $isCustom = false;
                foreach ($available as $a) {
                    if (strtolower(str_replace('_', '', $a)) === str_replace('_', '', $mobId)) {
                        $isCustom = true;
                        $mobId = $a;
                        break;
                    }
                }
                if (!$isCustom) {
                    $mobId = $available[0] ?? 'mebzombie';
                }
            } else {
                // vanilla 点：限制在白名单
                if (!in_array($mobId, ['zombie', 'villager', 'squid'], true)) {
                    $mobId = 'zombie';
                }
            }

            $id = $manager->generateId($name);
            $loc = $player->getLocation();
            $point = new SpawnPoint(
                $id,
                $name,
                $loc->getWorld()->getFolderName(),
                $loc->x, $loc->y, $loc->z, $loc->yaw,
                $radius, $interval, $maxMobs,
                [['id' => $mobId, 'weight' => 100]],
                true,
                $policy,
                $type
            );
            $manager->add($point);

            $player->sendMessage(
                Style::prefix() . Style::VAL . '已创建刷怪点 ' . Style::WHITE . $name .
                Style::DIM . ' (ID: ' . $id . ', 类型: ' . Style::typeLabel($type) . Style::DIM . ')'
            );
            DetailForm::open($plugin, $player, $id);
        });

        $form->setTitle(Style::title('创建刷怪点'));
        $form->addLabel(Style::DIM . '在下方设置参数，刷怪点将创建在你当前站立的位置。' . Style::RESET);
        $form->addInput(Style::KEY . '名称' . Style::RESET, '留空则自动生成', '');
        $form->addSlider(Style::KEY . '半径（格）' . Style::RESET, 1.0, 64.0, 1.0, 5.0);
        $form->addSlider(Style::KEY . '生物上限（只）' . Style::RESET, 1.0, 100.0, 1.0, 10.0);
        $form->addSlider(Style::KEY . '刷新间隔（秒）' . Style::RESET, 1.0, 120.0, 1.0, 5.0);
        $form->addDropdown(Style::KEY . '越界策略' . Style::RESET, $oobOptions, 0);
        $form->addInput(
            Style::KEY . '生物 ID' . Style::RESET,
            '原版: zombie/villager/squid；自定义: MEBMobAI 生物ID',
            'zombie'
        );
        $form->addDropdown(Style::KEY . '刷怪点类型' . Style::RESET, $typeOptions, 0);
        $form->addLabel(
            Style::KEY_ALT . '提示' . Style::RESET . Style::DIM .
            '：原版点走 MEBMobAI 自动挂AI；自定义AI点走动作队列，可参与学习系统。' . Style::RESET
        );

        $player->sendForm($form);
    }
}
