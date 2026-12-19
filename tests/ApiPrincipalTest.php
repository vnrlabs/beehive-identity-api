<?php

declare(strict_types=1);

use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use VnrLabs\Beehive\IdentityApi\Http\ApiPrincipal;
use VnrLabs\Beehive\IdentityApi\Http\ApiRoutes;
use VnrLabs\Beehive\PlatformContracts\PrincipalClaim;
use VnrLabs\Beehive\PlatformContracts\PrincipalContext;
use VnrLabs\Beehive\PlatformContracts\PrincipalUser;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;

require_once __DIR__.'/ApiHostTestCase.php';
require_once __DIR__.'/Fixtures/TokenHost.php';
require_once __DIR__.'/Fixtures/ApiHooksFixture.php';

final class ApiPrincipalTest extends ApiHostTestCase
{
    public function test_each_bearer_request_enriches_a_fresh_principal_before_policy_and_clears_on_any_exit(): void
    {
        $this->inHost(function (Application $app): void {
            TokenHost::install($app);
            $subject = ApiAccount::query()->findOrFail(21);
            $bearer = $subject->createToken('fixture', ['read'])->plainTextToken;
            $app['auth']->guard('web')->setUser(ApiAccount::query()->findOrFail(22));
            $hooks = new ApiHooksFixture;
            $app->instance(HookDispatcher::class, $hooks);
            $number = 0;
            $hooks->filters['identity.principal.enrich'][] = static function (PrincipalUser $original) use (&$number): PrincipalUser {
                return $original->withEnrichment('fixture', [new PrincipalClaim('fixture.number', ++$number, 'fixture')]);
            };
            $principal = $app->make(PrincipalContext::class);
            $app->make(Gate::class)->define('fixture.protected', static fn (ApiAccount $owner): bool => $owner->id === 21 && $principal->principal()?->subject === '21');

            $router = $app['router'];
            $handled = 0;
            ApiRoutes::group($router, static function () use ($router, &$handled): void {
                $router->get('private', static function (Request $request, PrincipalContext $principal) use (&$handled) {
                    $handled++;

                    return response()->json(['actor' => $request->user()->id, 'sequence' => $principal->principal()->claim('fixture.number')->value]);
                })->middleware([ApiPrincipal::class, 'throttle:identity-api.authenticated', Authorize::class.':fixture.protected']);
                $router->get('failure', static fn () => throw new RuntimeException('private handler error'))->middleware(ApiPrincipal::class);
            });

            foreach ([1, 2] as $sequence) {
                $result = TokenHost::request($app, 'GET', '/api/v1/identity/private', $bearer);
                self::assertSame(200, $result->getStatusCode());
                self::assertSame(['actor' => 21, 'sequence' => $sequence], json_decode($result->getContent(), true, flags: JSON_THROW_ON_ERROR));
                self::assertNull($principal->principal());
            }
            foreach ([null, 'invalid'] as $invalid) {
                self::assertSame(401, TokenHost::request($app, 'GET', '/api/v1/identity/private', $invalid)->getStatusCode());
                self::assertNull($principal->principal());
            }
            $result = TokenHost::request($app, 'GET', '/api/v1/identity/failure', $bearer);
            self::assertSame(500, $result->getStatusCode());
            self::assertNotNull($result->headers->get('X-Correlation-ID'));
            self::assertNull($principal->principal());

            $hooks->filters['identity.principal.enrich'] = [static fn () => null];
            $result = TokenHost::request($app, 'GET', '/api/v1/identity/private', $bearer);
            self::assertSame(500, $result->getStatusCode());
            self::assertNull($principal->principal());
            self::assertSame(2, $handled);

            $app['config']->set('queue.connections.sync', ['driver' => 'sync']);
            $probe = new JobScopeObservation;
            $app->instance(JobScopeObservation::class, $probe);
            $app->make(Dispatcher::class)->dispatchSync(new ReadUnrelatedPrincipal);
            self::assertSame([null], $probe->seen);
        }, TokenHost::configure(...));
    }
}

final class JobScopeObservation
{
    public array $seen = [];
}

final class ReadUnrelatedPrincipal implements ShouldQueue
{
    use Queueable;

    public function handle(PrincipalContext $principal, JobScopeObservation $probe): void
    {
        $probe->seen[] = $principal->principal();
    }
}
