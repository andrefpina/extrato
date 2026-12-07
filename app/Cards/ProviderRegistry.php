<?php

namespace App\Cards;

use App\Cards\Contracts\Provider;
use App\Cards\Contracts\StateStore;
use App\Cards\Exceptions\UnknownProvider;
use App\Cards\Providers\Cetelem\CetelemAuthService;
use App\Cards\Providers\Cetelem\CetelemContractResolver;
use App\Cards\Providers\Cetelem\CetelemMovementService;
use App\Cards\Providers\Cetelem\CetelemProvider;
use App\Cards\Providers\Coverflex\CoverflexAuthService;
use App\Cards\Providers\Coverflex\CoverflexMovementService;
use App\Cards\Providers\Coverflex\CoverflexProvider;
use App\Cards\Providers\Demo\DemoProvider;
use App\Cards\Providers\Unibanco\UnibancoAuthService;
use App\Cards\Providers\Unibanco\UnibancoMovementService;
use App\Cards\Providers\Unibanco\UnibancoPageParser;
use App\Cards\Providers\Unibanco\UnibancoProvider;
use App\Cards\Providers\Universo\UniversoAccountResolver;
use App\Cards\Providers\Universo\UniversoAuthService;
use App\Cards\Providers\Universo\UniversoMovementService;
use App\Cards\Providers\Universo\UniversoProvider;
use Closure;

/**
 * The only way to a provider: the provider classes stay private to the core.
 */
final class ProviderRegistry
{
    /** @var array<string, Closure(StateStore): Provider> */
    private array $factories = [];

    /**
     * Registers the built-in providers, in the order names() lists them.
     */
    public function __construct()
    {
        $this->register('demo', fn (StateStore $state) => new DemoProvider);
        $this->register('unibanco', fn (StateStore $state) => new UnibancoProvider(
            new UnibancoAuthService(new UnibancoPageParser),
            new UnibancoMovementService(new UnibancoPageParser),
        ));
        $this->register('coverflex', fn (StateStore $state) => new CoverflexProvider(
            $state,
            new CoverflexAuthService,
            new CoverflexMovementService,
        ));
        $this->register('universo', fn (StateStore $state) => new UniversoProvider(
            new UniversoAuthService,
            new UniversoAccountResolver,
            new UniversoMovementService,
        ));
        $this->register('cetelem', fn (StateStore $state) => new CetelemProvider(
            new CetelemAuthService,
            new CetelemContractResolver,
            new CetelemMovementService,
        ));
    }

    /**
     * @return list<string> in registration order
     */
    public function names(): array
    {
        return array_keys($this->factories);
    }

    /**
     * @throws UnknownProvider when no provider is registered under $name
     */
    public function make(string $name, StateStore $state): Provider
    {
        $factory = $this->factories[$name] ?? throw new UnknownProvider(sprintf('Unknown provider "%s".', $name));

        return $factory($state);
    }

    /**
     * Register a provider, or replace the one under $name.
     *
     * @param  Closure(StateStore): Provider  $factory
     */
    public function register(string $name, Closure $factory): void
    {
        $this->factories[$name] = $factory;
    }
}
