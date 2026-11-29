<?php

namespace App\Application;

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class UserServiceCustomerTotal
{
    /** @return array{total: ?int, updated_at: ?string, status: string} */
    public function read(User $user): array
    {
        Access::check($user, 'analytics.read');
        $empty = ['total' => null, 'updated_at' => null, 'status' => 'unavailable'];
        if (! config('feedback.customer_total_enabled')) {
            return array_replace($empty, ['status' => 'disabled']);
        }

        $settings = config('feedback.customer_sync');
        $url = rtrim((string) ($settings['user_url'] ?? ''), '/');
        $secret = (string) config('feedback.customer_jwt_secret');
        $environment = $settings['environment'] ?? null;
        $parts = parse_url($url);
        if (blank($secret) || blank($environment) || $environment !== ($settings['user_environment'] ?? null)
            || ! $parts || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || (($parts['scheme'] ?? '') !== 'https' && ! (($parts['scheme'] ?? '') === 'http'
                && in_array($parts['host'], ['127.0.0.1', 'localhost', '[::1]'], true)))) {
            return array_replace($empty, ['status' => 'unconfigured']);
        }

        $key = 'feedback:user-service:customer-total:'.hash('sha256', json_encode(['user-list-service-jwt', $environment, $url, $secret]));
        $cached = Cache::get($key);
        if ($cached && $cached['refresh_at'] > now()->timestamp) {
            return $cached['result'];
        }

        $fallback = $cached && $cached['result']['total'] !== null
            ? array_replace($cached['result'], ['status' => 'stale']) : $empty;
        $lock = Cache::lock($key.':refresh', 10);
        if (! $lock->get()) {
            return $fallback;
        }

        try {
            $cached = Cache::get($key);
            if ($cached && $cached['refresh_at'] > now()->timestamp) {
                return $cached['result'];
            }

            $total = $this->fetch($url, $secret);
            $result = $total === null ? $fallback : [
                'total' => $total, 'updated_at' => now()->utc()->toIso8601String(), 'status' => 'ready',
            ];
            Cache::put($key, [
                'result' => $result, 'refresh_at' => now()->addSeconds($total === null ? 60 : 300)->timestamp,
            ], now()->addDay());

            return $result;
        } finally {
            $lock->release();
        }
    }

    private function fetch(string $url, string $secret): ?int
    {
        try {
            $response = Http::acceptJson()->withToken($this->serviceToken($secret))->connectTimeout(2)->timeout(5)->withoutRedirecting()
                ->get($url.'/user-service/api/v1/user/', ['role' => 'CUSTOMER', 'limit' => 1, 'skip' => 0]);
        } catch (ConnectionException) {
            return null;
        }

        $data = $response->json();
        if ($response->status() !== 200 || ! is_array($data) || ($data['error'] ?? null) !== false
            || ! is_int($data['total'] ?? null) || $data['total'] < 0) {
            return null;
        }

        return $data['total'];
    }

    private function serviceToken(string $secret): string
    {
        $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $header = $encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $issuedAt = now()->timestamp;
        $payload = $encode(json_encode([
            'iss' => 'feedback-service',
            'sub' => 'feedback-service',
            'aud' => 'user-service',
            '_id' => 'feedback-service',
            'role' => 'SERVICE',
            'p' => 'customer:all:r',
            'iat' => $issuedAt,
            'exp' => $issuedAt + 60,
        ], JSON_THROW_ON_ERROR));
        $signature = $encode(hash_hmac('sha256', $header.'.'.$payload, $secret, true));

        return $header.'.'.$payload.'.'.$signature;
    }
}
