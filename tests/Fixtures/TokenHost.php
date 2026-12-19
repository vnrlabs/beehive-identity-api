<?php

declare(strict_types=1);

use Illuminate\Auth\Access\Response as PolicyResponse;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Laravel\Sanctum\HasApiTokens;
use Symfony\Component\HttpFoundation\Response;
use VnrLabs\Beehive\IdentityApi\Http\ApiRateLimits;
use VnrLabs\Beehive\IdentityApi\Http\ApiRoutes;

final class TokenHost
{
    public const array CREDENTIALS = ['email' => 'member@example.test', 'password' => 'fixture-password'];

    public static function configure(Application $app): void
    {
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'app.url' => 'http://localhost',
            'auth.defaults.guard' => 'web',
            'auth.guards.web' => ['driver' => 'session', 'provider' => 'fixture'],
            'auth.guards.bearer' => ['driver' => 'sanctum', 'provider' => 'fixture'],
            'auth.providers.fixture' => ['driver' => 'eloquent', 'model' => ApiAccount::class],
            'auth.timebox_duration' => 0,
            'cache.default' => 'array',
            'cache.limiter' => 'array',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'hashing.bcrypt.rounds' => 4,
            'identity.sanctum_guard' => 'bearer',
            'identity-api.token_abilities' => ['read'],
            'sanctum.guard' => ['web'],
            'sanctum.expiration' => 60,
            'session.driver' => 'array',
        ]);
    }

    public static function enable(Application $app): void
    {
        self::configure($app);
        $app['config']->set('identity-api.enabled', true);
    }

    public static function install(Application $app): void
    {
        $app['db']->connection()->getSchemaBuilder()->create('fixture_accounts', static function ($table): void {
            $table->id();
            $table->string('email');
            $table->string('password');
            $table->rememberToken();
        });
        $migration = glob(getcwd().'/vendor/laravel/sanctum/database/migrations/*create_personal_access_tokens_table.php')[0];
        (require $migration)->up();
        foreach ([21 => self::CREDENTIALS['email'], 22 => 'other@example.test'] as $id => $email) {
            ApiAccount::query()->create(['id' => $id, 'email' => $email, 'password' => $app['hash']->make(self::CREDENTIALS['password'])]);
        }
        foreach (['login', 'tokens.issue', 'tokens.list', 'tokens.revoke', 'tokens.revoke-all'] as $ability) {
            $app->make(Gate::class)->define('identity-api.'.$ability, static fn (ApiAccount $owner): PolicyResponse => PolicyResponse::allow());
        }
        if (! $app['config']->get('identity-api.enabled')) {
            ApiRoutes::renderProblems($app);
            ApiRateLimits::register();
        }
    }

    public static function request(Application $app, string $method, string $path, #[SensitiveParameter] ?string $token = null, #[SensitiveParameter] array $data = [], array $cookies = []): Response
    {
        $request = Request::create('http://localhost'.$path, $method, cookies: $cookies, server: [
            'CONTENT_TYPE' => 'application/json',
            ...($token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token]),
        ], content: $data === [] ? null : json_encode($data, JSON_THROW_ON_ERROR));
        $kernel = $app->make(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }
}

final class ApiAccount extends User
{
    use HasApiTokens;

    protected $table = 'fixture_accounts';

    protected $guarded = [];

    public $timestamps = false;
}
