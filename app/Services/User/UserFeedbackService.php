<?php

namespace App\Services\User;

use App\Models\SystemApp;
use App\Dao\User\UserFeedbackDao;
use App\Exceptions\AdminException;
use App\Services\Service;
use App\Support\Services\FormBuilder as Form;
use App\Support\Services\FormOptions;
use Illuminate\Support\Collection;

/**
 * Class UserFeedbackService
 */
class UserFeedbackService extends Service
{
    /**
     * UserFeedbackService constructor.
     */
    public function __construct(UserFeedbackDao $dao)
    {
        $this->dao = $dao;
    }

    /**
     * 列表数据处理
     */
    public function tidyListData($list)
    {
        if ($list instanceof Collection) {
            $list = $list->toArray();
        }

        $apps = SystemApp::idToNameMap();
        $marketChannels = SystemApp::marketChannelsMap();
        foreach ($list as &$item) {
            $item['app_name'] = $apps[$item['app_id']] ?? '';
            $item['market_channel'] = $marketChannels[$item['market_channel']] ?? $item['market_channel'];

            if (!empty($item['user']['is_vip'])) {
                $overdueTime = $item['user']['overdue_time'] ?? 0;
                $item['user']['overdue_time'] = $overdueTime > 0 ? date('Y-m-d', $overdueTime) : '';
            }
        }

        return $list;
    }






}
