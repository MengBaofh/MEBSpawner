<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Form;

/**
 * 统一配色与文案样式
 *
 * 约定：键（字段名）用黄/橙，值用红/绿。
 * 所有标题带 MEB 标识，表明这是 MEB 系列插件。
 */
final class Style
{
    // 品牌标识
    public const BRAND = '§l§b[MEB]§r';

    // 键：黄 / 橙
    public const KEY = '§e';      // 黄
    public const KEY_ALT = '§6';  // 橙
    // 值：红 / 绿
    public const VAL = '§a';      // 绿（正常/启用/正值）
    public const VAL_ALT = '§c';  // 红（警示/停用/危险）
    // 辅助
    public const DIM = '§7';      // 仅用于正文说明，勿用于按钮（灰底会融合）
    public const WHITE = '§f';
    public const RESET = '§r';
    // 按钮文字：亮青，在灰色按钮背景上对比清晰，且与键(黄/橙)、值(红/绿)区分
    public const BTN = '§b';

    /** 生成带 MEB 标识的标题 */
    public static function title(string $text): string
    {
        return self::BRAND . ' §l§3' . $text . self::RESET;
    }

    /** 键: 值（绿值） */
    public static function kv(string $key, string|int|float $value): string
    {
        return self::KEY . $key . self::DIM . ': ' . self::VAL . $value;
    }

    /** 键: 值（红值，用于警示/停用） */
    public static function kvBad(string $key, string|int|float $value): string
    {
        return self::KEY . $key . self::DIM . ': ' . self::VAL_ALT . $value;
    }

    /** 命令行消息前缀 */
    public static function prefix(): string
    {
        return self::BRAND . ' ' . self::KEY_ALT . 'MEBSpawner' . self::DIM . ' » ' . self::RESET;
    }

    /** 越界策略的中文标签与配色 */
    public static function oobLabel(string $policy): string
    {
        return match ($policy) {
            'teleport' => self::VAL . '传送回刷怪点',
            'none' => self::DIM . '不处理',
            default => self::VAL_ALT . '死亡',
        };
    }

    /** 启用状态的中文标签与配色 */
    public static function enabledLabel(bool $enabled): string
    {
        return $enabled ? self::VAL . '启用' : self::VAL_ALT . '停用';
    }

    /** enabledLabel 的别名（命令与表单通用） */
    public static function enabledLabel2(bool $enabled): string
    {
        return self::enabledLabel($enabled);
    }

    /** 刷怪点类型的中文标签与配色：原版=蓝、自定义AI=青 */
    public static function typeLabel(string $type): string
    {
        return $type === 'custom' ? self::BTN . '自定义AI' : self::KEY_ALT . '原版';
    }
}
