<?php

declare(strict_types=1);

namespace MengBao\MEBSpawner\Form;

/**
 * CustomForm 回传数据解析辅助。
 *
 * MEBForms 约定：label 也占一个下标，回传给回调的值为 null；
 * 且客户端在 label 之后添加的元素下标要依次往后数。
 * 本类从回传数组中去掉前置 label 占位，使调用方可以「按控件顺序」从下标 0 取值。
 *
 * 兼容两种情况：
 * - 客户端为每个元素都回值（含 label 的 null）→ 下标 0 是 null，去掉它；
 * - 客户端不回 label（MEBForms 在末尾补 null）→ 下标 0 是真实控件值，不动。
 */
final class FormData
{
    /**
     * 返回去掉前置 label 后的值列表（下标从 0 重新排列）。
     * 非数组输入一律返回空数组，调用方用 ?? 取默认值即可。
     */
    public static function values(mixed $data): array
    {
        if (!is_array($data)) {
            return [];
        }
        $values = array_values($data);
        // 注意：不能用 ($values[0] ?? false) === null，?? 会把 null 变成 false 导致判断失效
        if (array_key_exists(0, $values) && $values[0] === null) {
            array_shift($values);
        }
        return $values;
    }
}
