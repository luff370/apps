<?php

namespace App\Support\Services;

use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class WechatMessagePush
{
    public function verifyUrl(Request $request, string $token): string
    {
        $echo = $request->query('echostr');
        if (!is_string($echo)) {
            throw new AccessDeniedHttpException('通知地址校验缺少 echostr');
        }

        $this->verify($request, $token, 'signature');

        return $echo;
    }

    public function event(Request $request, string $appId, string $token, string $encodingAesKey): array
    {
        $message = json_decode($request->getContent(), true);
        $encrypted = $message['Encrypt'] ?? null;
        if (!is_string($encrypted) || $encrypted === '') {
            throw new AccessDeniedHttpException('通知缺少加密消息 Encrypt');
        }
        $this->verify($request, $token, 'msg_signature', [$encrypted]);

        $key = base64_decode($encodingAesKey . '=', true);
        $ciphertext = base64_decode($encrypted, true);
        if ($key === false || strlen($key) !== 32 || !$ciphertext) {
            throw new AccessDeniedHttpException('EncodingAESKey 或加密消息格式无效');
        }
        $plaintext = openssl_decrypt(
            $ciphertext,
            'aes-256-cbc',
            $key,
            OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
            substr($key, 0, 16)
        );
        if ($plaintext === false || strlen($plaintext) < 21) {
            throw new AccessDeniedHttpException('通知解密失败');
        }
        $padding = ord(substr($plaintext, -1));
        if ($padding < 1 || $padding > 32 || substr($plaintext, -$padding) !== str_repeat(chr($padding), $padding)) {
            throw new AccessDeniedHttpException('通知解密后的填充无效');
        }

        $plaintext = substr($plaintext, 0, -$padding);
        if (strlen($plaintext) < 20) {
            throw new AccessDeniedHttpException('通知解密后的长度无效');
        }
        $length = unpack('N', substr($plaintext, 16, 4))[1];
        if ($length < 1 || 20 + $length + strlen($appId) !== strlen($plaintext)
            || !hash_equals($appId, substr($plaintext, 20 + $length))) {
            throw new AccessDeniedHttpException('通知解密后的 AppID 或长度不匹配');
        }

        $event = json_decode(substr($plaintext, 20, $length), true);
        if (!is_array($event) || !is_string($event['Event'] ?? null)) {
            throw new AccessDeniedHttpException('通知事件格式无效');
        }

        return $event;
    }

    private function verify(Request $request, string $token, string $signatureField, array $payload = []): void
    {
        $signature = $request->query($signatureField);
        $timestamp = $request->query('timestamp');
        $nonce = $request->query('nonce');
        if (!is_string($signature) || !is_string($timestamp) || !is_string($nonce)) {
            throw new AccessDeniedHttpException('通知缺少验签参数');
        }
        $parts = [$token, $timestamp, $nonce, ...$payload];
        sort($parts, SORT_STRING);
        if (!hash_equals(sha1(implode('', $parts)), $signature)) {
            throw new AccessDeniedHttpException('通知签名不匹配');
        }
    }
}
