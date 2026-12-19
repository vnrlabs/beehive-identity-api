<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Opis\JsonSchema\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use VnrLabs\Beehive\Identity\Exceptions\AuthenticationRejected;
use VnrLabs\Beehive\IdentityApi\Http\ApiRoutes;

require_once __DIR__.'/ApiHostTestCase.php';

final class RouteProblemsTest extends ApiHostTestCase
{
    public function test_configurable_route_group_applies_foundation_errors_without_an_accept_header(): void
    {
        $this->inHost(function (Application $app): void {
            $app['config']->set('identity-api.prefix', 'v1/fixture');
            $app['translator']->addLines(['errors.validation' => 'Entrée invalide.'], 'fr', 'platform-foundation');
            ApiRoutes::renderProblems($app);
            $router = $app['router'];
            ApiRoutes::group($router, static function () use ($router): void {
                $router->post('login', static fn (Request $request) => $request->validate(['email' => ['required', 'email']]))->name('login');
                $router->post('logout', static fn () => throw new UnauthorizedHttpException('Bearer'))->name('logout');
                $router->get('me', static fn () => throw new RuntimeException('private credential'))->name('me');
                $router->post('tokens', static fn () => throw new AuthenticationRejected)->name('tokens.issue');
                $router->get('tokens', static fn () => abort(403))->name('tokens.index');
                $router->delete('tokens/{id}', static fn () => throw new HttpException(429, 'private limiter', headers: ['Retry-After' => '30']))->name('tokens.revoke');
                $router->delete('tokens', static fn () => abort(403))->name('tokens.revoke-all');
            });
            $contract = [
                ['POST', 'login'], ['POST', 'logout'], ['GET', 'me'], ['POST', 'tokens'],
                ['GET', 'tokens'], ['DELETE', 'tokens/{id}'], ['DELETE', 'tokens'],
            ];
            self::assertSame($contract, array_map(static fn ($route): array => [$route->methods()[0], substr($route->uri(), strlen('v1/fixture/'))], array_values(array_filter($router->getRoutes()->getRoutes(), static fn ($route): bool => str_starts_with($route->uri(), 'v1/fixture/')))));
            $kernel = $app->make(Kernel::class);
            $schema = json_decode(file_get_contents(InstalledVersions::getInstallPath('vnrlabs/platform-contracts').'/schemas/problem-details.v1.json'), flags: JSON_THROW_ON_ERROR);

            foreach (['fr', 'xx'] as $locale) {
                $app->setLocale($locale);
                $response = $kernel->handle(Request::create('/v1/fixture/login?secret=omitted', 'POST'));
                $body = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR);
                self::assertSame(422, $response->getStatusCode());
                self::assertSame('validation.failed', $body->code);
                self::assertSame('validation.required', $body->errors->email[0]->code);
                self::assertSame('/v1/fixture/login', $body->instance);
                self::assertSame($locale === 'fr', $body->title === 'Entrée invalide.');
                self::assertTrue(new Validator()->validate($body, $schema)->isValid());
            }

            foreach ([
                ['POST', 'logout', 401, 'auth.unauthenticated', 'WWW-Authenticate', 'Bearer'],
                ['GET', 'me', 500, 'server.error', null, null],
                ['POST', 'tokens', 401, 'identity.authentication_rejected', null, null],
                ['GET', 'tokens', 403, 'access.denied', null, null],
                ['DELETE', 'tokens/1', 429, 'http.too_many_requests', 'Retry-After', '30'],
            ] as [$method, $uri, $status, $code, $header, $value]) {
                $response = $kernel->handle(Request::create('/v1/fixture/'.$uri, $method));
                $body = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR);
                self::assertSame($status, $response->getStatusCode());
                self::assertSame($code, $body->code);
                self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
                self::assertSame($body->request_id, $response->headers->get('X-Request-ID'));
                self::assertSame($body->correlation_id, $response->headers->get('X-Correlation-ID'));
                self::assertStringNotContainsString('private', $response->getContent());
                if ($header !== null) {
                    self::assertSame($value, $response->headers->get($header));
                }
            }
        });
    }
}
