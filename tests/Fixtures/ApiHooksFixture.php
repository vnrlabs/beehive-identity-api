<?php

declare(strict_types=1);

use VnrLabs\Beehive\PlatformHookContracts\HookArguments;
use VnrLabs\Beehive\PlatformHookContracts\HookContext;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;

final class ApiHooksFixture implements HookDispatcher
{
    public array $actions = [];

    public array $filters = [];

    public array $filterCalls = [];

    public ?Closure $observe = null;

    public function doAction(string $name, ?HookArguments $arguments = null, ?HookContext $context = null): void
    {
        $this->actions[] = [$name, $arguments?->all()];
        $this->observe?->__invoke($name);
    }

    public function applyFilters(string $name, mixed $value, ?HookArguments $arguments = null, ?HookContext $context = null): mixed
    {
        $this->filterCalls[] = [$name, $value, $arguments?->all()];
        foreach ($this->filters[$name] ?? [] as $callback) {
            $value = $callback($value, $arguments);
        }

        return $value;
    }
}
