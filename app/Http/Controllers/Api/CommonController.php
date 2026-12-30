<?php

namespace App\Http\Controllers\Api;

use Ramsey\Uuid\Uuid;
use App\Models\AppVersion;
use App\Models\DeviceToken;
use Illuminate\Http\Request;
use App\Jobs\RecordUserStat;
use App\Jobs\RecordAccessLog;
use App\Services\App\AppsService;
use App\Jobs\RecordAutoWhitelist;
use App\Services\App\AppNoticeService;
use Illuminate\Support\Facades\Storage;
use App\Support\Services\AppConfigService;
use App\Support\Services\ClientRequestContext;
use App\Services\User\UserWhitelistService;
use App\Services\System\AppVersionServices;
use App\Services\Statistics\UmengDeviceService;
use App\Support\Services\SystemConfigService;
use App\Services\App\AppApiObfuscationService;
use App\Support\Services\DeviceEnvRiskService;
use App\Support\Services\AgreementUrlAliasService;

class CommonController extends Controller
{
    public function recordUmengInitialization(Request $request, UmengDeviceService $service)
    {
        $oaid = $request->input('oaid');
        $data = validator([
            'app_id' => $this->getAppId(),
            'uuid' => trim((string) $this->getUuid()),
            'market_channel' => trim((string) $this->getMarketChannel()),
            'version' => trim((string) $this->getAppVersion()),
            'oaid' => is_string($oaid) ? trim($oaid) : $oaid,
        ], [
            'app_id' => 'required|integer|min:1|exists:system_apps,id,is_del,0',
            'uuid' => 'required|string|max:64',
            'market_channel' => 'present|string|max:32',
            'version' => 'present|string|max:32',
            'oaid' => 'required|string|max:128',
        ])->validate();

        $service->record((int) $data['app_id'], $data['uuid'], $data['market_channel'], $data['version'], $data['oaid']);

        return $this->success();
    }

    public function appInfo(AppsService $appsService, Request $request, DeviceEnvRiskService $riskService, AgreementUrlAliasService $agreementUrlAlias, AppApiObfuscationService $obfuscationService)
    {
        // logger()->info('请求信息：',['header'=>$request->headers, 'body'=>$request->all()]);

        $packageName = $this->getAppPackageName()
            ?? (\App\Models\SystemAppPlatform::forClient($this->getAppId(), null, \App\Support\Services\ClientRequestContext::platform())['package_name'] ?? '');
        $agreementRoot = $obfuscationService->effectiveApiDomainRoot($this->getAppId(), $packageName);
        $agreementRoot = $agreementRoot !== '' ? $agreementRoot : null;
        // 用户数
        $data['active_users'] = 34099;
        // 用户协议
        $data['user_agreement'] = $agreementUrlAlias->url($this->getAppId(), $packageName, 'user', $this->getMarketChannel(), $agreementRoot);
        // 隐私政策
        $data['privacy_agreement'] = $agreementUrlAlias->url($this->getAppId(), $packageName, 'privacy', $this->getMarketChannel(), $agreementRoot);
        // Google Play 账号删除申请页
        $data['account_deletion'] = url('account-deletion/' . $packageName);

        // 应用基础配置(后期应用已废弃此配置项)
        $rawId = (int) \App\Support\Services\ClientRequestContext::rawAppId() ?: (int) $this->getAppId();
        $sysConfig = SystemConfigService::getAppConfigs($rawId);
        if (!empty($sysConfig)) {
            $data = array_merge($data, $sysConfig);
        }

        // 应用信息配置(应用管理的基础配置，后期应用使用这里的配置信息)
        $appInfo = $appsService->getAppConfig($this->getAppId());
        if (!empty($appInfo)) {
            $data = array_merge($data, $appInfo);
        }

        // 应用渠道版本配置(具有最高优先级、会覆盖基础配置)
        $appConfig = AppConfigService::getConfigsByAppIdChannelVersion($this->getAppId(), $this->getMarketChannel(), $this->getAppVersion(), $rawId);
        if (!empty($appConfig)) {
            $data = array_merge($data, $appConfig);
        }

        if ($rawId !== (int) $this->getAppId()) {
            $data = array_replace($data, array_intersect_key($appInfo ?? [], array_flip(['contact_type', 'contact_email', 'contact_number'])));
        }

        // 渠道参数不能重新打开已停用的平台。
        if (isset($appInfo['is_enable']) && !$appInfo['is_enable']) {
            $data['is_enable'] = 0;
        }

        // 字符类型数值转换为int类型
        foreach ($data as $key => $value) {
            if (is_numeric($value)) {
                $data[$key] = (int) $value;
            }
        }

        // 订阅页面AB页面展示概率计算
        if (!empty($data['ABtest_subscribe'])) {
            $data['subscribe_page'] = 'page' . computeProbability($data['ABtest_subscribe']);
        }

        // 当前版本是否为审核状态
        $data['is_audit'] = AppVersionServices::getAuditStatusByVersion($this->getAppId(), $this->getMarketChannel(), $this->getAppVersion());

        // 风控探针策略只在最终响应阶段覆盖广告/合规字段：
        // - 正常用户沿用后台应用配置、渠道配置和白名单结果；
        // - 高风险环境强制 compliance_mode=1、ad_switch=0，和客户端本地门禁对齐。
        $data = $riskService->applyAppInfoPolicy($data, $request->attributes->get('device_env_risk'));

        // 白名单默认状态
        $userWhiteList = UserWhitelistService::conversionTypeToArr(0);

        // 自动添加默认的ip白名单：响应字段先算好，落库放到响应后
        if (!empty($data['auto_add_white_list']) && $this->getPlatform() != 'ios') {
            $userWhiteList = UserWhitelistService::conversionTypeToArr($data['auto_add_white_list']);
            RecordAutoWhitelist::dispatchAfterResponse(
                $request->getClientIp(),
                $data['auto_add_white_list'],
                $this->getAppId(),
                $this->getMarketChannel(),
                $this->getAppVersion(),
                $this->getDevice()
            );
        } else {
            // 判断白名单是否开启
            if (!empty($data['user_white_list_filter']) && $this->getPlatform() != 'ios') {
                $userWhiteList = $this->__getUserWhiteList();
            }
        }
        $data = array_merge($data, $userWhiteList);

        // 白名单免广告免会员用户统一为审核状态
        // if (!empty($data['is_free_ad']) || !empty($data['is_free_member'])) {
        //     $data['is_audit'] = 1;
        // }

        // 记录访问日志、用户新增/活跃：响应发出后再写，避免拖慢主接口
        RecordAccessLog::dispatchAfterResponse(
            0,
            $this->getAppId(),
            $this->getMarketChannel(),
            $this->getAppVersion(),
            $this->getOsVersion(),
            $this->getUuid(),
            $this->getDevice(),
            $this->getClientIp(),
            $request->path(),
            $data,
            ClientRequestContext::token($request)
        );
        RecordUserStat::dispatchAfterResponse(
            $this->getUuid(),
            $this->getAppId(),
            $this->getMarketChannel(),
            $this->getAppVersion()
        );

        $data['user_white_list_filter'] = 0;
        return $this->success($data);
    }

    public function appUpdate(Request $request)
    {
        $appId = $this->getAppId();
        $appVersion = $this->getAppVersion();
        $appChannel = $this->getMarketChannel();

        $returnData = [
            'last_version' => $appVersion,
            'is_new' => 0,
            'info' => '',
            'force_Update' => 0,
            'downloadUrl' => '',
        ];

        $lastVersion = AppVersion::query()
            ->where('app_id', $appId)
            ->where('platform', $appChannel)
            ->where('audit_status', 1)
            ->where('status', 1)
            ->orderBy('version', 'desc')
            ->first();
        if (!empty($lastVersion) && $appVersion != $lastVersion['version']) {
            $returnData = [
                'last_version' => $lastVersion['version'],
                'is_new' => 1,
                'info' => $lastVersion['info'],
                'force_Update' => $lastVersion['is_force'],
                'downloadUrl' => $lastVersion['url'],
            ];
        }

        return $this->success($returnData);
    }

    public function appNotices(AppNoticeService $noticeService)
    {
        $appId = (int) $this->getAppId();
        if ($appId <= 0) {
            return $this->fail('缺少应用信息');
        }

        return $this->success([
            'list' => $noticeService->enabledList($appId),
        ]);
    }

    private function __getUserWhiteList(): array
    {
        $ip = $this->getClientIp();
        $region = ip2region($ip);
        $whitelistType = UserWhiteListService::getUserWhiteInfo(
            $this->getAppId(),
            $this->getPlatform(),
            $this->getMarketChannel(),
            $region,
            $ip,
            $this->getDevice(),
            $this->getAppVersion(),
            $this->getUuid()
        );

        logger()->info('用户白名单信息：', [
            'appId' => $this->getAppId(),
            'platform' => $this->getPlatform(),
            'marketChannel' => $this->getMarketChannel(),
            'region' => $region,
            'ip' => $ip,
            'device' => $this->getDevice(),
            'appVersion' => $this->getAppVersion(),
            'uuid' => $this->getUuid(),
            'whitelistType' => $whitelistType,
        ]);

        return UserWhitelistService::conversionTypeToArr($whitelistType);
    }

    public function getGroupData($groupName)
    {
        return $this->success(sys_data($groupName));
    }

    public function fileUpload(Request $request)
    {
        if (!$request->hasFile('file')) {
            return $this->fail('缺少上传的文件');
        }

        $extension = $request->file->extension();
        $fileName = Uuid::uuid1()->toString() . '.' . $extension;

        if ($userId = authUserId()) {
            $fileName = "$userId/" . $fileName;
        }

        if ($appId = $this->getAppId()) {
            $fileName = "$appId/" . $fileName;
        }

        Storage::drive('public');
        $savePatch = 'file/' . $fileName;
        $result = Storage::put($savePatch, fopen($request->file, 'r'));
        if ($result === false) {
            return $this->fail('上传失败');
        }

        return $this->success(['url' => Storage::url($savePatch)]);
    }

    public function withdrawalUsersShow(Request $request)
    {
        $total = $request->get('num', 20);
        if ($total > 100) {
            $total = 100;
        }

        $amountArr = [
            0 => 0.01,
            1 => 0.01,
            2 => 0.01,
            3 => 0.01,
            4 => 0.01,
            5 => 0.01,
            6 => 0.01,
            7 => 0.01,
            8 => 0.01,
            9 => 0.01,
            10 => 100,
            11 => 100,
            12 => 100,
        ];

        $list = [];
        for ($i = 1; $i <= $total; $i++) {
            $list[] = rand(1500, 1989) . "****" . rand(1250, 9999) . "成功兑换" . ($amountArr[rand(0, 12)] ?? 0.01) . "元";
        }

        return $this->success(['list' => $list]);
    }

    public function saveDeviceToken(Request $request)
    {
        $uuid = $this->getUuid();
        if (empty($uuid)) {
            return $this->fail('缺少uuid');
        }

        $tokenData = $request->all(['u_token', 'j_token']);
        $tokenData = array_filter($tokenData);
        if (!empty($tokenData)) {
            DeviceToken::query()->updateOrCreate(['uuid' => $uuid], $tokenData);
        }

        return $this->success();
    }

    public function avatar(): \Illuminate\Http\JsonResponse
    {
        $data = [
            "https://thirdwx.qlogo.cn/mmopen/vi_32/Q0j4TwGTfTIPfZkaX9iaajTK3aTtLs6PnLuxSUNRuhVVldmXhzfyibglYhlE1c86NfFiatUkGICynIAliaYNk0pU3g/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/DYAIOgq83eo9yBquq2P0N6JA8BWpDPcwsvqvjqW61A3xDI1XtpS4ORGXnmyxEOTMVDCL8RHH6IlCPiaHdMzRvaA/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/PiajxSqBRaEKQibn08KL7ibqgjAmLt8Ep9zFxOoztjPPs6LTFQV0hYSiaBicxCVk3GiaVLu1tQBYgMicscy46WdRScC4Q/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/Q0j4TwGTfTLiaYmXRPV19PvCGic498bzIiaopraqziaoUZ9z4mQZaHibjRzxQLDjQ8micFMwr2xe2ic4X5u0p2V3aX9hw/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/Q0j4TwGTfTKMutyODEjgsOk2BHFhLxR66jlBxhnPInHct8fhv9OmvgMkthNdwiaWuB32hgdpcddLQmfq1NsM9Zg/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/Q0j4TwGTfTLNGyaj31T6YTTFwNgWHflBdAAnMhA2cqWNgx3m4hIYVaWibLTyiaqOiasYpF1NibWHpSzbojGib0l5Wvw/132",
            "https://thirdwx.qlogo.cn/mmhead/P3cxrKeRC8x4J3z0ep82w3oSDRKblSuBK3CaBya0XdE/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/DYAIOgq83epNibTuRPEUkxfo72aAWvXuw9XFYXEjkUNLG0QkLZRRibubmnhcfsKc7ib8AlVS6ITpJzx0wUGN1eR8w/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/Q0j4TwGTfTKek09Jl8NTu59sELacmXfFAVUSM8RQX2IJtGHTknyiczfpEQJTrT3UsibkESicHZYlltArkCTbnALSA/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/Q0j4TwGTfTLJ2icxpgJEXWoLFkiafCCTrLOYx84wuuwhVDHTaBiaN1Pcr7ge6nVrKO5casEscbvq6bS1EyrCwZx7w/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/Q0j4TwGTfTJjUAIicI0k90eJrg4HPGAdrDBvrWKDG2BYQuyibjDWU97vAXXBibpKwN33GAQpevkTDWQa6Mpwvic4Cg/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/Q0j4TwGTfTJEOa0DnN4LECCHrnYVDaUBibNRPNANk53d4ibwTaExv4lxQVekjvrKZXPYSf8QGclclNKFu55EtKNA/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/UEiazaTGdl4HbqVTza2CZib075A36xJjoErMnV0Of5Dt0llDe3Q7FIgPxeUCK1qibGrsmcDicfjt0xKWURtGEByDcQ/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/pyzYxicv6UhXXlibiaHuJgb7VPXiaxcGRzhd4iaeZDaSbEBrlO6lw4OrsBGDT0Hzu2LhtDa6kvbTL6BcvAhptrMtBAQ/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/88DtYRuOEBkowDwBaOzhicn10hB5DoWVZm6LG64JA9HNkIMNq8LEFzMvViaJSS5skIibIMzxVg6F0QXfD4Dc88zNw/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/C3DHCUWr60FMKPCjpyMiaZaTC30HlmmFAdg9OlCO1yOxqAGWWK0VTW2BJb96vdhHWLb5AuPDETgcibia1ZDmulYxw/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/jdcEibbu6EicFhjaicy2tqiczQBibYV9EWbCCJ04C3kWEU7zp2AOqSh7DMiasnXpONYXibOqQVqABlPvic6FmxP36Tkia1g/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/Q0j4TwGTfTJQ8ykWbKalHicR0bsDlOc3FOxEkd0QTcUhAVQxfOCveRKPLjpcXTxSZJJsXTmnCbiawZ3iampNTlU2w/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/7I0Rd45OAZUK0D0JBia6q9e3NW80reSicP8IpljRbzAvKPMRza4feYD5jzOcPaugPzddjxqOtHKo6VlvuPS4YufQ/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/YsGBcc3ZDjXbyQ1vn0W3lWMakhxnMyd80mhFelPsgJribwhCUPWC34kMP3mCnly0mgvarwxia4nnYEo5jXhhm38A/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/FKowOLZJnQrqGFlXxib5UdnfjkwEtAzicyW6xbyxafYMicr7iaO8zmSh7Y72uVSAKchDfCDibVuQicBu9TKuykPDfqAw/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/qNic94bvUA9GydofyDObv99lZS5uZSLLuicoR84iaHS0W6uju52CT9qNencuDXeSaU3wL78bWickUjewtSjmRxx4icA/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/ygBibyM8xBCX6HpMbTDfe6hpBicMwlVhzmCdweiaiaGrSBkBB6FEGibHdhBicBxbCVtyKD06WviaQYlj5cmgrRbXkMyicw/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/Y4cEZmb3oJU1zl7Y7RU2jxicEubaAAjYKHKTZIfA7LoQvFW9ugxia0ZtgOwnupRDWy4uEBCXQvEiavPtsYdcIaocg/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/DYAIOgq83epf5jF8Kuft209LDMCaJ06zYqn7X13flYiaKXVOdXR9VVy1IIoukic81sPcjKDF6l4DGbvib2fiaXozng/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/6ADVImAiaZzuIiaIOlfVrlYynJ9s4w9e7DnFrI1jkhk5iaGYApCkFyNNjrhlteJZdTpMEMEibcnUtZFHNQuLJPiaxAA/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/8r7SsWjzficsSo3vtqmrdcN2IvQBUxz4BYXGicY9cEfdUksvZbbW5REBjjObb5s8QSo77icPFicV5QQ3UbPgdLEMCw/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/Q0j4TwGTfTINBL0Cfna2WzWgn24vpcKL8zgibB8mdjWic8jCdTAGtR9kChic4QtznVziaZFlInC5OfJLGSQeMnletw/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/DYAIOgq83erXHBvoib3jRYUs3DhXxrewLpcxyUhJSrozz27KVlwRxp9SicCz1CiaZyYGZFqrANEKc19QsL9lWBHGQ/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/yaywFdfM3rRiakicD79HicVUWeWpzj16eVGOIxB3s53tBW3AMpEegHXzyQ2u4OT99jPahnj0gnrTJc8WjickD8NE5w/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/Q0j4TwGTfTKMaJZK3Fpp3yHcl8icSffbxoz9rzLVrMHIicexRZE07Wznxv2LePVvB5AFqicWwhZwdTZOYicarqeM6A/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/DYAIOgq83eosibfWppIdcUw91keicR2zhw9Ju2bLsHXHN2qFGkfvWiaibHbHrekzAlyIwSb1Drq3wO7icw3TkKNib1ZQ/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/pxRkugrFcaPvCauDgKR4icR6p4xBbrBUvOkRXkLTEaNZzgrbnbaqjNmOaLOwq1kafX42qXmbRQwibf0nGIUDUm3w/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/DYAIOgq83erJGgialqYTvfk7icIkRyo5OnF52ibYq0ict7tRpx1aW3YNwrmcBczzgoU01InuhAgE2VkQRaGsUwyAoA/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/TabvouQbVRhMWr7vicJN94lGHNzd62hXApmGlNrVianseW2DGp5aJCacdTGtbDsQjlMp2ns7ib5quAIAnU2ypg4Fg/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/Q0j4TwGTfTLDd0KEOq9SZwW5k5lOCfPNyH23Xoc9IryL13Atpx8PIU9hOgtd7E702XQicZm52AJvO4Bkq8DDsKA/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/9OopBia9sicudd9Zymdtia5kWaZTjSExULm4IOneia25WjnAraNHKBJIj51hd03enhdaxeoWN0sdc6NM8WNQdIqzSw/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/E9ngLh0KSnSVic1OSUTZbb4adyXwSsGz4uDPLZINibjNA9xhkTkGtVfOfb86JwPyrNAgicYsn1ia9DSibvSCADrIvkw/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/8nsklc0ARyFr5d1BWVKWoicCqbN1iaCQiazGMnZdQu2XJ79fILriaNZBeZ374R4Gs2Xq4e5kFGbNg304AvXDkib8DiaQ/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/DYAIOgq83eqjR2c1rJmtuicdTRhXv4ngFTicI3ByLf6WgMNfOrcCUW8BHviczgk4NeM5yfpOcO8xArThGf6DeSgNw/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/DYAIOgq83epmCHCkPb1bo3KKsMzYQXJZibWv9ibJxzQCkgudqJJwvkVwfBHLbFUU85Mm1fOKt3BC4IMDxb616pHg/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/Q0j4TwGTfTIwubhdl7nohC2TGPeiaDQZyjNcAx9kegd6LbcgPHHEMRnwg2oVNbdoIe7MGHxk4ia1U4B3lx3bYedw/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/onPEDvT2EUqiaiaicnQfHLDBGFu1dpN0URfWMbuQmVnO2mkKIHmQ71pkl3QSo8ibFExO9SszpZoacibLs0XLITicrJeg/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/jKVBpmgWtFR8pRjnHhjCeKj6wRqf3IWtkUWpXaic0HRXKaOMIibO5GFkQLicc7PKUrSPx9bicWGpYTRDMobsunemAA/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/DYAIOgq83eqDCYdARDHGkNTYw3BTuTrKBve0GP3zjYbm5UYAFho7TbiaNaJgGaibQujbX32bvQSzY8uiahICOpszQ/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/Mjic22BWKGSm1Kn65AXicBWq0CGLeDW97Rhz3WCTVIt1zET7iaKSrdggnnposTFzVTzBIcW6PlXYl4LdUlRhBklibg/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/Q0j4TwGTfTK6dWl2QSICY2kbnomGVEYISiaYLyU9m515yibibdbJllhvk6lNV4LbBlGsCxMesEPamFtfKMPQtvFWA/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/Q0j4TwGTfTIoq1ww2kOdoFInQHOP1BYsOicwTmz9hVhoQmsiayObv1eRQdChKfNnTicyBMO0nBicyFoppOic3qCkEQg/132",
            "https://thirdwx.qlogo.cn/mmopen/vi_32/O2SmtCNrsViclFrykXS2R6E1DKVc2z1RE5mVGyp2E6WOT0QDV3XWWmrYKicI6Zf6qSGpgXyhicXnN0iazwgFSceMVA/132",
        ];

        return $this->success($data);
    }
}
