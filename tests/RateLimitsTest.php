<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use VnrLabs\Beehive\IdentityApi\Http\ApiRateLimits;
use VnrLabs\Beehive\IdentityApi\Http\ApiRoutes;
use VnrLabs\Beehive\PlatformContracts\ActorReference;
use VnrLabs\Beehive\PlatformContracts\PrincipalUser;
use VnrLabs\Beehive\PlatformFoundation\Context\PrincipalScope;

require_once __DIR__.'/ApiHostTestCase.php';

final class RateLimitsTest extends ApiHostTestCase
{
    public function test_all_default_quotas_use_native_throttling_and_verified_actor_identity(): void
    {
        $this->inHost(function (Application $app): void {
            $hits = $this->routes($app);
            $kernel = $app->make(Kernel::class);
            for ($i = 0; $i < 5; $i++) {
                self::assertSame(204, $this->send($kernel, 'login', ['email' => 'same@example.test'])->getStatusCode());
            }
            $limited = $this->send($kernel, 'login', ['email' => ' SAME@EXAMPLE.TEST '], '192.0.2.1', ['HTTP_X_FORWARDED_FOR' => '203.0.113.12']);
            $this->assertLimited($limited);
            self::assertSame(204, $this->send($kernel, 'login', ['email' => 'same@example.test'], '192.0.2.2')->getStatusCode());
            for ($i = 5; $i < 30; $i++) {
                self::assertSame(204, $this->send($kernel, 'login', ['email' => "other{$i}@example.test"])->getStatusCode());
            }
            $this->assertLimited($this->send($kernel, 'login', ['email' => ['bad']]));
            self::assertSame(31, $hits->login);

            foreach (['issue' => 10, 'protected' => 60] as $route => $limit) {
                for ($i = 0; $i < $limit; $i++) {
                    $token = $i % 2 === 0 ? 'verified-fixture-a' : 'verified-fixture-b';
                    self::assertSame(204, $this->send($kernel, $route, headers: ['HTTP_AUTHORIZATION' => 'Bearer '.$token])->getStatusCode());
                }
                $this->assertLimited($this->send($kernel, $route, headers: ['HTTP_AUTHORIZATION' => 'Bearer verified-fixture-a']));
                self::assertSame(204, $this->send($kernel, $route, headers: ['HTTP_AUTHORIZATION' => 'Bearer verified-fixture-other'])->getStatusCode());
                self::assertSame($limit + 1, $hits->{$route});
            }
        });
    }

    public function test_overrides_windows_and_safe_keys_use_host_configuration(): void
    {
        $this->inHost(function (Application $app): void {
            $this->routes($app);
            $app['config']->set(['identity-api.rate_limits.login' => 1, 'identity-api.login_normalizer' => LowercaseFixtureIdentifier::class]);
            $kernel = $app->make(Kernel::class);
            Date::setTestNow('2026-12-10 00:00:00 UTC');
            try {
                $body = ['email' => 'Private-Identifier', 'password' => 'private-password'];
                $native = RateLimiter::limiter('identity-api.login');
                $limits = $native(Request::create('/api/v1/identity/login', 'POST', $body, server: [
                    'HTTP_AUTHORIZATION' => 'Bearer private-token',
                ]));
                self::assertSame(1, $limits[1]->maxAttempts);
                self::assertSame(60, $limits[1]->decaySeconds);
                foreach ($limits as $limit) {
                    self::assertStringNotContainsString('private', strtolower($limit->key));
                }

                self::assertSame(204, $this->send($kernel, 'login', $body)->getStatusCode());
                $this->assertLimited($this->send($kernel, 'login', ['email' => 'private-identifier']));
                Date::setTestNow('2026-12-10 00:01:01 UTC');
                self::assertSame(204, $this->send($kernel, 'login', $body)->getStatusCode());

                $app['config']->set('identity-api.rate_limits.login_per_ip', 0);
                $failed = $this->send($kernel, 'login', $body);
                self::assertSame(500, $failed->getStatusCode());
                self::assertStringNotContainsString('private-password', $failed->getContent());
            } finally {
                Date::setTestNow();
            }
        });
    }

    public function test_cache_configuration_failure_does_not_bypass_the_limiter(): void
    {
        $this->inHost(function (Application $app): void {
            $app['config']->set(['cache.default' => 'missing', 'cache.limiter' => 'missing']);
            ApiRoutes::renderProblems($app);
            $router = $app['router'];
            ApiRoutes::group($router, static function () use ($router): void {
                $router->post('login', static fn () => response()->noContent())->middleware('throttle:identity-api.login');
            });
            $result = $this->send($app->make(Kernel::class), 'login');
            self::assertSame(500, $result->getStatusCode());
            self::assertSame('server.error', json_decode($result->getContent(), true, flags: JSON_THROW_ON_ERROR)['code']);
        });
    }

    private function routes(Application $app): stdClass
    {
        $app['config']->set(['cache.default' => 'array', 'cache.limiter' => 'array']);
        ApiRateLimits::register();
        ApiRoutes::renderProblems($app);
        $hits = (object) ['login' => 0, 'issue' => 0, 'protected' => 0];
        $router = $app['router'];
        ApiRoutes::group($router, static function () use ($router, $hits): void {
            foreach (['login' => 'login', 'issue' => 'token_issue', 'protected' => 'authenticated'] as $route => $limit) {
                $middleware = ['throttle:identity-api.'.$limit];
                if ($route !== 'login') {
                    array_unshift($middleware, RateLimitPrincipalFixture::class);
                }
                $router->post($route, static function () use ($hits, $route): Response {
                    $hits->{$route}++;

                    return response()->noContent();
                })->middleware($middleware);
            }
        });

        return $hits;
    }

    private function send(Kernel $kernel, string $path, array $body = [], string $ip = '192.0.2.1', array $headers = []): Response
    {
        return $kernel->handle(Request::create('/api/v1/identity/'.$path, 'POST', $body, server: ['REMOTE_ADDR' => $ip] + $headers));
    }

    private function assertLimited(Response $response): void
    {
        self::assertSame(429, $response->getStatusCode());
        self::assertNotNull($response->headers->get('Retry-After'));
        $problem = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('http.too_many_requests', $problem['code']);
        self::assertSame($problem['request_id'], $response->headers->get('X-Request-ID'));
        self::assertSame($problem['correlation_id'], $response->headers->get('X-Correlation-ID'));
    }
}

final readonly class RateLimitPrincipalFixture
{
    public function __construct(private PrincipalScope $scope) {}

    public function handle(Request $request, Closure $next): Response
    {
        $subject = $request->bearerToken() === 'verified-fixture-other' ? 'other' : 'shared';
        $this->scope->publish(new PrincipalUser(new ActorReference('user', $subject), 'fixture', 'fixture', $subject));

        return $next($request);
    }
}

final class LowercaseFixtureIdentifier
{
    public function __invoke(#[SensitiveParameter] string $value): string
    {
        return mb_strtolower(trim($value));
    }
}
