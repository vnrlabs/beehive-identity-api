<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\BootProviders;
use Illuminate\View\Component;
use PHPUnit\Framework\TestCase;

abstract class ApiHostTestCase extends TestCase
{
    protected function inHost(Closure $check, ?Closure $beforeBoot = null): void
    {
        Component::flushCache();
        Component::forgetFactory();
        $app = Application::configure(getcwd())->withMiddleware()->withExceptions()->create();
        if ($beforeBoot !== null) {
            $app->beforeBootstrapping(BootProviders::class, $beforeBoot);
        }
        try {
            $app->make(Kernel::class)->bootstrap();
            $check($app);
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }
}
