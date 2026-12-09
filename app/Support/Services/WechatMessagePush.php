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
            throw new AccessDeniedHttpException();
        }

        $this->verify($request, $token, 'signature');

        return $echo;
    }

    public function event(Request $request, string $appId, string $token, string $encodingAesKey): array
    {
        $message = json_decode($request->getContent(), true);
        $encrypted = $message['Encrypt'] ?? null;
        if (!is_string($encrypted) || $encrypted === '') {
            throw new AccessDeniedHttpException();
        }
        $this->verify($request, $token, 'msg_signature', [$encrypted]);

        $key = base64_decode($encodingAesKey . '=', true);
        $ciphertext = base64_decode($encrypted, true);
        if ($key === false || strlen($key) !== 32 || !$ciphertext) {
            throw new AccessDeniedHttpException();
        }
        $plaintext = openssl_decrypt(
            $ciphertext,
            'aes-256-cbc',
            $key,
            OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
            substr($key, 0, 16)
        );
        if ($plaintext === false || strlen($plaintext) < 21) {
            throw new AccessDeniedHttpException();
        }
        $padding = ord(substr($plaintext, -1));
        if ($padding < 1 || $padding > 32 || substr($plaintext, -$padding) !== str_repeat(chr($padding), $padding)) {
            throw new AccessDeniedHttpException();
        }

        $plaintext = substr($plaintext, 0, -$padding);
        if (strlen($plaintext) < 20) {
            throw new AccessDeniedHttpException();
        }
        $length = unpack('N', substr($plaintext, 16, 4))[1];
        if ($length < 1 || 20 + $length + strlen($appId) !== strlen($plaintext)
            || !hash_equals($appId, substr($plaintext, 20 + $length))) {
            throw new AccessDeniedHttpException();
        }

        $event = json_decode(substr($plaintext, 20, $length), true);
        if (!is_array($event) || !is_string($event['Event'] ?? null)) {
            throw new AccessDeniedHttpException();
        }

        return $event;
    }

    private function verify(Request $request, string $token, string $signatureField, array $payload = []): void
    {
        $signature = $request->query($signatureField);
        $timestamp = $request->query('timestamp');
        $nonce = $request->query('nonce');
        if (!is_string($signature) || !is_string($timestamp) || !is_string($nonce)) {
            throw new AccessDeniedHttpException();
        }
        $parts = [$token, $timestamp, $nonce, ...$payload];
        sort($parts, SORT_STRING);
        if (!hash_equals(sha1(implode('', $parts)), $signature)) {
            throw new AccessDeniedHttpException();
        }
    }
}
