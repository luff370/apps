<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Exceptions\ApiException;
use Illuminate\Http\Request;
use App\Support\Utils\Token;
use App\Models\UserFeedback;
use Illuminate\Support\Carbon;
use App\Services\User\UserArchiveService;
use App\Services\User\UserServices;
use App\Services\User\AccountDeletionService;
use App\Models\TrafficViolationContent;

class UserController extends Controller
{
    public function __construct(UserServices $service)
    {
        $this->service = $service;
    }

    /**
     * 用户信息详情
     */
    public function info()
    {
        $userId = authUserId();
        $userInfo = User::query()->findOrFail($userId);

        $data = [
            'id' => $userInfo['id'],
            'avatar' => $userInfo['avatar'],
            'nickname' => $userInfo['nickname'],
            'email' => $userInfo['email'],
            'is_reg' => $userInfo['is_reg'],
            'gender' => $userInfo['gender'],
            'balance' => $userInfo['balance'],
            'integral' => $userInfo['integral'],
            'login_way' => $userInfo['login_way'],
            'is_vip' => $userInfo['is_vip'],
            'vip_type' => $userInfo['vip_type'],
            'alipay_user_id' => $userInfo['alipay_user_id'],
            'overdue_time' => $userInfo['is_vip'] && $userInfo['overdue_time'] > 0
                ? date('Y-m-d', $userInfo['overdue_time'])
                : null,
        ];

        switch ($this->getAppId()) {
            case 10001: // chatAi
                break;
            case 10002: // 违章随手拍
            case 10037: // 随手拍3
            case 10038: // 随手拍3
                $data['news'] = TrafficViolationContent::query()->where('user_id', $userId)->where('notification_status', 1)->count();
                break;
        }

        return $this->success($data);
    }

    /**
     * 设备信息更新
     */
    public function deviceInfoUpdate(Request $request)
    {
        $this->service->update(authUserId(), [
            'device_token' => $request->get('device_token'),
            'platform' => $this->getPlatform(),
            'last_ip' => request()->getClientIp(),
            'os_version' => $this->getOsVersion(),
            'app_version' => $this->getAppVersion(),
        ]);

        return $this->success();
    }

    /**
     * 阅读历史记录
     */
    public function readingHistory(UserBookService $service)
    {
        $data = $service->readRecordList(authUserId());

        return $this->success($data);
    }

    /**
     * 意见反馈
     */
    public function feedback(Request $request)
    {
        $feedback = $request->only(['type', 'content', 'images', 'email', 'phone']);
        $feedback['user_id'] = $this->optionalUserId();
        $feedback['app_id'] = $this->getAppId();
        $feedback['version'] = $this->getAppVersion();
        $feedback['market_channel'] = $this->getMarketChannel();
        $feedback['uuid'] = $this->getUuid() ?? '';
        $feedback['device'] = $this->getDevice() ?? '';
        $feedback['platform'] = $this->getPlatform() ?? '';
        $feedback['os_version'] = $this->getOsVersion() ?? '';
        $feedback['ip'] = $request->getClientIp() ?? '';

        UserFeedback::query()->create($feedback);

        return $this->success();
    }

    /**
     * 有有效 token 时返回用户 ID，未登录或 token 无效时返回 0。
     */
    private function optionalUserId(): int
    {
        $token = (string) ($this->getToken() ?? '');
        if ($token === '') {
            return 0;
        }

        try {
            return (int) (Token::verify($token)['user_id'] ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 意见反馈记录
     */
    public function feedbackList()
    {
        $list = UserFeedback::query()
            ->forClient((int) $this->getAppId(), $this->optionalUserId(), $this->getUuid() ?? '')
            ->select([
                'id',
                'type',
                'content',
                'images',
                'email',
                'phone',
                'status',
                'recover_content',
                'admin_name',
                'create_time',
                'update_time',
            ])
            ->orderBy('id')
            ->get()
            ->map(function (UserFeedback $feedback) {
                $createTime = (int)$feedback->getRawOriginal('create_time');
                $updateTime = (int)$feedback->getRawOriginal('update_time');

                return [
                    'id' => $feedback->id,
                    'type' => $feedback->type,
                    'content' => $feedback->content,
                    'images' => $feedback->images ?: [],
                    'email' => $feedback->email,
                    'phone' => $feedback->phone,
                    'status' => $feedback->status,
                    'recover_content' => $feedback->recover_content,
                    'admin_name' => $feedback->admin_name,
                    'create_time' => $createTime,
                    'create_time_text' => $createTime ? Carbon::createFromTimestamp($createTime)->toDateTimeString() : '',
                    'update_time' => $updateTime,
                    'update_time_text' => $updateTime ? Carbon::createFromTimestamp($updateTime)->toDateTimeString() : '',
                ];
            });

        return $this->success($list);
    }

    /**
     * 用户档案信息保存
     */
    public function profile(Request $request)
    {
        $archiveService = app(UserArchiveService::class);
        $profile = $this->buildClientArchiveInput($request, $archiveService);

        try {
            $data = $archiveService->saveClientProfile($profile);
        } catch (ApiException $exception) {
            throw $exception;
        } catch (\Exception $exception) {
            logger()->error('用户档案信息保存失败---' . $exception->getMessage(), $profile);

            return $this->fail("保存失败，请稍后重试");
        }

        if ((int) $profile['user_id'] > 0) {
            $archiveService->bindUserId((int) $profile['user_id'], (string) $profile['uuid'], (int) $profile['app_id']);
        }

        return $this->success($data);
    }

    /**
     * 用户档案信息修改
     */
    public function profileUpdate(Request $request)
    {
        $id = (int) $request->get('id');
        if ($id <= 0) {
            return $this->fail('档案不存在');
        }

        $archiveService = app(UserArchiveService::class);
        $profile = $this->buildClientArchiveInput($request, $archiveService);

        try {
            $data = $archiveService->updateClientProfile($id, $profile);
        } catch (ApiException $exception) {
            throw $exception;
        } catch (\Exception $exception) {
            logger()->error('用户档案信息修改失败---' . $exception->getMessage(), $profile);

            return $this->fail("保存失败，请稍后重试");
        }

        if ((int) $profile['user_id'] > 0) {
            $archiveService->bindUserId((int) $profile['user_id'], (string) $profile['uuid'], (int) $profile['app_id']);
        }

        return $this->success($data);
    }

    /**
     * 用户档案分页列表
     */
    public function profileList(Request $request)
    {
        $archiveService = app(UserArchiveService::class);
        $uuid = (string) $this->getUuid();
        $appId = (int) $this->getAppId();
        $userId = $archiveService->resolveUserId($request, $uuid, $appId);

        return $this->success($archiveService->listClientProfiles($userId, $uuid, $appId));
    }

    private function buildClientArchiveInput(Request $request, UserArchiveService $archiveService): array
    {
        $profile = $request->all();
        $uuid = (string) $this->getUuid();
        $appId = (int) $this->getAppId();
        $profile['user_id'] = $archiveService->resolveUserId($request, $uuid, $appId);
        $profile['uuid'] = $uuid;
        $profile['app_id'] = $appId;
        $profile['version'] = $this->getAppVersion();
        $profile['market_channel'] = $this->getMarketChannel();

        return $profile;
    }

    /**
     * 用户退出登录
     *
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    public function logout()
    {
        Token::signOut();

        return $this->success();
    }

    /**
     * 用户注销
     *
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    public function singOut(AccountDeletionService $deletionService)
    {
        $user = User::query()->find(authUserId());
        if ($user) {
            $deletionService->deleteAccount($user);
        }
        Token::signOut();

        return $this->success();
    }
}
