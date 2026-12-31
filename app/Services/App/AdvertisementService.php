<?php

namespace App\Services\App;

use App\Services\Service;
use App\Models\SystemApp;
use App\Models\AppAgreement;
use App\Models\AppAdvertisement;
use App\Dao\App\AdvertisementDao;
use App\Exceptions\AdminException;

/**
 * 协议service
 * Class AppsService
 */
class AdvertisementService extends Service
{
    /**
     * StoreBrandServices constructor.
     */
    public function __construct(AdvertisementDao $dao)
    {
        $this->dao = $dao;
    }

    /**
     * @throws AdminException
     */
    public function save($data)
    {
        if (array_key_exists('market_channel', $data)) {
            $data['market_channel'] = $this->normalizeMarketChannels($data['market_channel']);
        }

        if (!empty($data['id'])) {
            $info = $this->getRow($data['id']);
            if (empty($info)) {
                throw new AdminException("广告配置获取失败，请重试");
            }

            return $info->update($data);
        }

        return $this->dao->newQuery()->create($data);
    }

    private function normalizeMarketChannels(mixed $value): string
    {
        $selected = is_string($value) || is_int($value) ? explode(',', (string)$value) : $value;
        if (!is_array($selected) || $selected === [] || !array_is_list($selected)) {
            throw new AdminException('请至少勾选一个应用市场渠道');
        }

        $channels = [];
        foreach ($selected as $channel) {
            if (!is_string($channel) || trim($channel) === '' || str_contains($channel, ',')) {
                throw new AdminException('应用市场渠道格式有误');
            }
            $channels[] = trim($channel);
        }

        $channels = array_values(array_unique($channels));
        if (in_array('all', $channels, true) && count($channels) > 1) {
            throw new AdminException('全部渠道不能和指定渠道同时提交');
        }

        $value = implode(',', $channels);
        if (mb_strlen($value) > 255) {
            throw new AdminException('应用市场渠道配置过长');
        }

        return $value;
    }

    public function tidyListData($list)
    {
        $typesMap = AppAdvertisement::typesMap();
        foreach ($list as &$item) {
            $item['type_name'] = $typesMap[$item['type']] ?? '';
            $value = (string)$item['market_channel'];
            $item['market_channel'] = $value === 'all'
                ? '全部'
                : implode('、', array_map([SystemApp::class, 'marketChannelDisplayName'], AppAdvertisement::marketChannelList($value)));
        }

        return $list;
    }

    /**
     * 修改协议状态
     *
     * @param int $id
     *
     * @return boolean
     * @throws \App\Exceptions\AdminException
     */
    public function setStatus(int $id, $status): bool
    {
        $info = $this->dao->get($id);
        if (!$info) {
            throw new AdminException(400594);
        }

        $updateData = ['status' => $status];
        $this->dao->update($id, $updateData);

        return true;
    }


}
