<?php

namespace Tests\Feature;

use App\Application\UserServiceCustomerTotal;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserServiceCustomerTotalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        config(['feedback.customer_total_enabled' => true, 'feedback.customer_jwt_secret' => 'test-service-signing-secret', 'feedback.customer_sync' => [
            'live_enabled' => false, 'environment' => 'staging', 'user_environment' => 'staging',
            'user_url' => 'https://user.test', 'user_token' => '',
        ]]);
    }

    private function read(): array
    {
        return app(UserServiceCustomerTotal::class)->read(new User(['active' => true, 'permissions' => ['analytics.read']]));
    }

    public function test_total_is_independent_of_page_size_and_is_cached_for_five_minutes_including_zero(): void
    {
        Http::fakeSequence()->push(['error' => false, 'total' => 200000, 'data' => [['id' => 'one-returned-customer']]])
            ->push(['error' => false, 'total' => 0, 'data' => []]);

        $issuedAt = now()->timestamp;
        $first = $this->read();
        $this->assertSame(['total' => 200000, 'updated_at' => now()->utc()->toIso8601String(), 'status' => 'ready'], $first);
        $this->travel(299)->seconds();
        $this->assertSame($first, $this->read());
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($issuedAt): bool {
            $this->assertSame('https://user.test/user-service/api/v1/user/', strtok($request->url(), '?'));
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $this->assertEquals(['role' => 'CUSTOMER', 'skip' => '0', 'limit' => '1'], $query);

            $token = substr($request->header('Authorization')[0], strlen('Bearer '));
            [$header, $payload, $signature] = explode('.', $token);
            $decode = static fn (string $value): string => base64_decode(strtr($value, '-_', '+/'));
            $this->assertSame(['alg' => 'HS256', 'typ' => 'JWT'], json_decode($decode($header), true));
            $claims = json_decode($decode($payload), true);
            $this->assertSame('feedback-service', $claims['iss']);
            $this->assertSame('feedback-service', $claims['sub']);
            $this->assertSame('user-service', $claims['aud']);
            $this->assertSame('feedback-service', $claims['_id']);
            $this->assertSame('SERVICE', $claims['role']);
            $this->assertSame('customer:all:r', $claims['p']);
            $this->assertSame($issuedAt, $claims['iat']);
            $this->assertSame($issuedAt + 60, $claims['exp']);
            $this->assertSame(hash_hmac('sha256', $header.'.'.$payload, 'test-service-signing-secret', true), $decode($signature));

            return $request->method() === 'GET';
        });

        $this->travel(1)->second();
        $this->assertSame(0, $this->read()['total']);
        $this->assertSame('ready', $this->read()['status']);
        Http::assertSentCount(2);
        $requests = Http::recorded();
        $renewedToken = substr($requests[1][0]->header('Authorization')[0], strlen('Bearer '));
        $renewedClaims = json_decode(base64_decode(strtr(explode('.', $renewedToken)[1], '-_', '+/')), true);
        $this->assertSame(now()->timestamp + 60, $renewedClaims['exp']);
        $this->assertSame(now()->timestamp, $renewedClaims['iat']);
    }

    public function test_outage_keeps_last_total_with_original_timestamp_and_recovers_after_a_short_cooldown(): void
    {
        Http::fakeSequence()->push(['error' => false, 'total' => 200000, 'data' => []])
            ->pushStatus(503)->push(['error' => false, 'total' => 200005, 'data' => []]);
        $first = $this->read();
        $this->travel(5)->minutes();

        $stale = $this->read();
        $this->assertSame(array_replace($first, ['status' => 'stale']), $stale);
        $this->assertSame($stale, $this->read());
        Http::assertSentCount(2);
        $this->travel(60)->seconds();
        $fresh = $this->read();
        $this->assertSame(200005, $fresh['total']);
        $this->assertSame('ready', $fresh['status']);
        $this->assertNotSame($first['updated_at'], $fresh['updated_at']);
    }

    public function test_connection_failure_is_unavailable_instead_of_zero_and_does_not_repeat_on_every_render(): void
    {
        $available = false;
        Http::fake(function () use (&$available) {
            if (! $available) {
                throw new ConnectionException('Connection timed out');
            }

            return Http::response(['error' => false, 'total' => 123, 'data' => []]);
        });
        $this->assertSame(['total' => null, 'updated_at' => null, 'status' => 'unavailable'], $this->read());
        $available = true;
        $this->assertNull($this->read()['total']);
        Http::assertNothingSent();
        $this->travel(60)->seconds();
        $this->assertSame(123, $this->read()['total']);
    }

    #[DataProvider('invalidResponses')]
    public function test_upstream_failures_and_invalid_totals_never_become_a_customer_count(array|string $body, int $status): void
    {
        Http::fake(['*' => Http::response($body, $status)]);
        $this->assertSame(['total' => null, 'updated_at' => null, 'status' => 'unavailable'], $this->read());
    }

    public static function invalidResponses(): array
    {
        return [
            'expired token' => [['error' => true, 'msg' => 'expired'], 401],
            'forbidden' => [['error' => true], 403],
            'rate limited' => [[], 429],
            'redirect' => [[], 302],
            'gateway HTML' => ['<html>Bad gateway</html>', 502],
            'invalid JSON' => ['invalid', 200],
            'missing total' => [['error' => false, 'data' => []], 200],
            'negative total' => [['error' => false, 'total' => -1, 'data' => []], 200],
            'fractional total' => [['error' => false, 'total' => 1.5, 'data' => []], 200],
            'failed payload' => [['error' => true, 'total' => 123, 'data' => []], 200],
        ];
    }

    #[DataProvider('invalidSettings')]
    public function test_missing_credentials_and_invalid_source_settings_do_not_send_requests(string $field, mixed $value): void
    {
        config(['feedback.customer_sync.'.$field => $value]);
        $this->assertSame('unconfigured', $this->read()['status']);
        Http::assertNothingSent();
    }

    public static function invalidSettings(): array
    {
        return [
            'missing URL' => ['user_url', null],
            'mismatched environments' => ['user_environment', 'production'],
            'missing environment' => ['environment', null],
            'insecure URL' => ['user_url', 'http://user.test'],
            'URL credentials' => ['user_url', 'https://secret@user.test'],
            'URL query' => ['user_url', 'https://user.test?token=secret'],
        ];
    }

    public function test_missing_shared_secret_does_not_send_a_request_even_with_a_legacy_read_token(): void
    {
        config(['feedback.customer_sync.user_token' => 'legacy-token', 'feedback.customer_jwt_secret' => '']);
        $this->assertSame('unconfigured', $this->read()['status']);
        Http::assertNothingSent();
    }

    public function test_disabled_count_does_not_send_requests_and_is_independent_of_full_sync(): void
    {
        config(['feedback.customer_total_enabled' => false]);
        $this->assertSame('disabled', $this->read()['status']);
        Http::assertNothingSent();
    }

    public function test_cache_is_scoped_to_source_environment_url_and_credential(): void
    {
        Http::fakeSequence()->push(['error' => false, 'total' => 1, 'data' => []])
            ->push(['error' => false, 'total' => 2, 'data' => []])
            ->push(['error' => false, 'total' => 3, 'data' => []])
            ->push(['error' => false, 'total' => 4, 'data' => []]);
        $this->assertSame(1, $this->read()['total']);
        config(['feedback.customer_sync.environment' => 'production', 'feedback.customer_sync.user_environment' => 'production']);
        $this->assertSame(2, $this->read()['total']);
        config(['feedback.customer_sync.user_url' => 'https://other.test']);
        $this->assertSame(3, $this->read()['total']);
        config(['feedback.customer_jwt_secret' => 'rotated-signing-secret']);
        $this->assertSame(4, $this->read()['total']);
        Http::assertSentCount(4);
    }

    public function test_analytics_permission_is_required_even_when_the_count_is_cached(): void
    {
        Http::fake(['*' => Http::response(['error' => false, 'total' => 123, 'data' => []])]);
        $this->read();

        $this->expectException(AuthorizationException::class);
        app(UserServiceCustomerTotal::class)->read(new User(['active' => true, 'permissions' => ['customers.read']]));
    }
}
