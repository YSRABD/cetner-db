<?php

namespace Tests\Feature\Http;

use Fruitcake\Cors\CorsService;
use Tests\TestCase;

/** D-057: the headers on every response, the cross-origin rules, the trusted proxies, the general rate limit. */
class SecurityHeadersTest extends TestCase
{
    public function test_every_response_is_not_sniffed_and_not_stored(): void
    {
        foreach ([
            $this->getJson(self::API.'/server'),
            $this->getJson(self::API.'/employees'),
            $this->actingAsStaff($this->admin())->getJson(self::API.'/employees'),
            $this->get('/up'),
        ] as $response) {
            $response->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $response->assertHeaderMissing('X-Powered-By');
        }
    }

    public function test_no_web_origin_is_allowed_unless_listed_and_a_listed_one_reads_the_file_name(): void
    {
        $preflight = fn () => $this->call('OPTIONS', self::API.'/server', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:1420',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);

        $this->assertNull($preflight()->headers->get('Access-Control-Allow-Origin'));
        $this->getJson(self::API.'/server', ['Origin' => 'https://evil.example'])->assertHeaderMissing('Access-Control-Allow-Origin');

        config(['cors.allowed_origins' => ['http://localhost:1420']]);
        $this->app->forgetInstance(CorsService::class);

        $this->assertSame('http://localhost:1420', $preflight()->headers->get('Access-Control-Allow-Origin'));
        $this->getJson(self::API.'/server', ['Origin' => 'http://localhost:1420'])
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:1420')
            ->assertHeader('Access-Control-Expose-Headers', 'Content-Disposition');
    }

    public function test_a_star_is_never_a_trusted_proxy(): void
    {
        foreach (['*' => null, '**' => null, '172.16.0.0/12, *' => '172.16.0.0/12', '10.0.0.1,10.0.0.2' => '10.0.0.1,10.0.0.2', '' => null] as $env => $expected) {
            $_ENV['TRUSTED_PROXIES'] = $_SERVER['TRUSTED_PROXIES'] = $env;
            $this->assertSame($expected, (require config_path('trustedproxy.php'))['proxies'], "TRUSTED_PROXIES={$env}");
        }

        unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
    }

    public function test_every_staff_route_is_throttled_per_user(): void
    {
        config(['hr.api_per_minute' => 3]);
        $admin = $this->admin();
        $this->actingAsStaff($admin);

        foreach (range(1, 3) as $i) {
            $this->getJson(self::API.'/badges')->assertOk();
        }

        $this->getJson(self::API.'/employees')->assertTooManyRequests();

        // Another user has their own allowance.
        $this->actingAsStaff($this->staffUser())->getJson(self::API.'/badges')->assertOk();
    }
}
