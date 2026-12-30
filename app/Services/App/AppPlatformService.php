<?php

namespace App\Services\App;

use App\Exceptions\AdminException;
use App\Models\SystemApp;
use App\Models\SystemAppPlatform;
use Illuminate\Support\Arr;

class AppPlatformService
{
    /** 调用方先锁定应用。旧表单只修改默认平台，其他平台保持独立。 */
    public function prepare(SystemApp $app, array $data): array
    {
        $existing = $app->exists
            ? $app->platforms()->lockForUpdate()->get()->keyBy('platform')
            : collect();
        $legacy = !array_key_exists('platforms', $data);
        $rows = $legacy ? [Arr::only($data, SystemAppPlatform::MIRROR_FIELDS)] : $data['platforms'];
        if (!is_array($rows) || !$rows || !array_is_list($rows)) {
            throw new AdminException('请至少配置一个平台');
        }

        $platforms = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['platform'] ?? '')) {
                throw new AdminException('平台信息格式错误');
            }
            $code = trim($row['platform'] ?? '');
            $current = $existing->get($code);
            $preserveEmpty = $app->exists && $app->platform === '' && $code === '';
            if (!$preserveEmpty && !isset(SystemApp::platformsMap()[$code])) {
                throw new AdminException('请选择有效的应用平台');
            }
            if (isset($platforms[$code])) {
                throw new AdminException('同一平台只允许一个包名');
            }
            if ((!empty($row['id']) && (int) $row['id'] !== $current?->id)
                || (!$legacy && $current && array_key_exists('id', $row) && !$row['id'])) {
                throw new AdminException('平台记录已变更，请刷新后重试');
            }
            if ($legacy && $app->exists && $app->platform !== $code) {
                throw new AdminException('请使用平台管理添加新平台');
            }
            $fields = Arr::only($row, ['is_enable', ...SystemAppPlatform::MIRROR_FIELDS]);
            foreach ($fields as $key => $value) {
                if (in_array($key, ['is_enable', 'ad_switch'], true)) {
                    if (!in_array($value, [0, 1, '0', '1', true, false], true)) {
                        throw new AdminException('平台开关格式错误');
                    }
                    $fields[$key] = (int) $value;
                } elseif (!is_scalar($value ?? '') || mb_strlen((string) $value) > 255) {
                    throw new AdminException('平台参数应为不超过255个字符的文本');
                } else {
                    $fields[$key] = (string) $value;
                }
            }
            $fields['platform'] = $code;
            $fields['package_name'] = trim($fields['package_name'] ?? '');
            if ($fields['package_name'] === '') {
                throw new AdminException('请输入应用包名');
            }
            $platform = $current ?? new SystemAppPlatform(['is_enable' => 1, 'ad_switch' => 0]);
            if (!$current) {
                $platform->fill(array_fill_keys(array_diff(SystemAppPlatform::MIRROR_FIELDS, ['ad_switch']), ''));
            }
            $platform->fill($fields);
            if ($platform->ad_switch && (!$current || $platform->isDirty(['ad_switch', 'topon_app_id', 'topon_app_key']))
                && (blank($platform->topon_app_id) || blank($platform->topon_app_key))) {
                throw new AdminException('开启广告时请填写 TopOn 应用 ID 和 Key');
            }
            $platforms[$code] = $platform;
        }

        if (!$legacy && $existing->keys()->diff(array_keys($platforms))->isNotEmpty()) {
            throw new AdminException('已有平台请使用停用，或刷新后重新编辑');
        }
        $all = collect($platforms)->union($existing);
        if ($all->pluck('package_name')->uniqueStrict()->count() !== $all->count()) {
            throw new AdminException('同一应用的不同平台需要使用不同包名');
        }
        if (!empty($data['is_enable']) && !$all->contains('is_enable', 1)) {
            throw new AdminException('启用应用时至少需要一个可用平台');
        }

        return $platforms;
    }
}
