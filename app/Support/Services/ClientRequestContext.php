<?php

namespace App\Support\Services;

use Illuminate\Http\Request;

/**
 * 客户端身份字段：Header 优先，没有再读已解密的 Device-Env。
 * App-Id 不进 Device-Env，老客户端仍带头，新客户端用包名映射。
 */
class ClientRequestContext
{
    /** 用户、档案和订单使用的业务 ID。例如合并生效后，10072 的请求归入 10027。 */
    public static function appId(?Request $request = null): ?string
    {
        $raw = self::rawAppId($request);
        if ($raw === null || !ctype_digit($raw)) {
            return null;
        }
        $id = (int) $raw;
        if ($id <= 0 || (string) $id !== $raw) {
            return null;
        }
        $mapping = config("app_legacy.mappings.$id");
        $platform = AppIdentity::platform($id);
        if ($platform === null) {
            return $raw;
        }
        $package = self::packageName($request);
        if ($package !== null) {
            $expected = $mapping['package_name'] ?? \App\Models\SystemAppPlatform::query()
                ->where('app_id', $id)->where('platform', $platform)->value('package_name');
            if ($package !== $expected) {
                return null;
            }
        }

        return (string) ($mapping['app_id'] ?? $id);
    }

    /** 优先读取客户端原始 App-Id。仅传包名时还原旧 ID，供混淆和历史配置使用。 */
    public static function rawAppId(?Request $request = null): ?string
    {
        $request = self::request($request);
        $header = self::trimmedHeader($request, 'App-Id');
        if ($header !== null) {
            return $header;
        }

        $id = AppPackageMap::idByPackage(self::packageName($request));

        return $id ? (string) AppIdentity::protocolId($id, (string) self::packageName($request)) : null;
    }

    public static function uuid(?Request $request = null): ?string
    {
        return self::headerThenProbe('Uuid', 'uuid', $request);
    }

    public static function appVersion(?Request $request = null): ?string
    {
        return self::headerThenProbe('App-Version', 'app_version', $request);
    }

    public static function osVersion(?Request $request = null): ?string
    {
        return self::headerThenProbe('OS-Version', 'os_version', $request);
    }

    public static function marketChannel(?Request $request = null): ?string
    {
        $value = self::headerThenProbe('Market-Channel', 'market_channel', $request);

        return $value === null ? null : strtolower($value);
    }

    public static function deviceSn(?Request $request = null): ?string
    {
        $device = self::headerThenProbe('Device-Sn', 'device_sn', $request);
        if ($device !== null) {
            return $device;
        }

        return self::uuid($request);
    }

    public static function packageName(?Request $request = null): ?string
    {
        return self::trimmedHeader(self::request($request), 'Package-Name');
    }

    /** 先按原始 ID 识别合并应用的平台，其余应用沿用请求头或设备信息。 */
    public static function platform(?Request $request = null): ?string
    {
        $platform = AppIdentity::platform((int) self::rawAppId($request));
        if ($platform !== null) {
            return $platform;
        }
        $value = self::headerThenProbe('Platform', 'platform', $request);

        return $value === null ? null : strtolower($value);
    }

    public static function token(?Request $request = null): ?string
    {
        return self::headerThenProbe('Token', 'token', $request);
    }

    public static function headerThenProbe(string $header, string $probeKey, ?Request $request = null): ?string
    {
        $request = self::request($request);
        $value = self::trimmedHeader($request, $header);
        if ($value !== null) {
            return $value;
        }

        $probe = $request->attributes->get('device_env_risk')['probe'] ?? [];
        if (!array_key_exists($probeKey, $probe) || $probe[$probeKey] === null || $probe[$probeKey] === '') {
            return null;
        }

        return trim((string) $probe[$probeKey]);
    }

    private static function trimmedHeader(Request $request, string $header): ?string
    {
        $value = trim((string) $request->header($header, ''));

        return $value === '' ? null : $value;
    }

    private static function request(?Request $request): Request
    {
        return $request ?: request();
    }
}
