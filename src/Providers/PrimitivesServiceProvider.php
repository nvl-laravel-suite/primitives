<?php

declare(strict_types=1);

namespace Nvl\Primitives\Providers;

use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Nvl\Primitives\Console\Commands\PrimitivesDoctorCommand;
use Nvl\Primitives\Contracts\ExchangeRateProvider;
use Nvl\Primitives\Contracts\RecordCurrencyResolver;
use Nvl\Primitives\Services\ConfiguredExchangeRateProvider;
use Nvl\Primitives\Services\ModelRecordCurrencyResolver;
use Nvl\Primitives\Services\PrimitivesDoctor;
use Nvl\Support\Doctor\PackageDoctorContributor;
use Nvl\Support\Globals\GlobalNames;
use Nvl\Support\Traits\MergesPackageConfiguration;
use Nvl\Support\Traits\RegistersNamespacedResources;
use ReflectionClass;

/**
 * Registers primitive configuration, contracts, and package resources.
 */
final class PrimitivesServiceProvider extends ServiceProvider
{
    use MergesPackageConfiguration;
    use RegistersNamespacedResources;

    /**
     * Register package configuration and default boundary implementations.
     */
    public function register(): void
    {
        $this->mergePackageConfiguration(
            __DIR__.'/../../config/nvl-primitives.php',
            'primitives',
        );

        $implementation = config(
            'nvl-primitives.exchange_rates.implementation',
            ConfiguredExchangeRateProvider::class,
        );

        if (
            ! is_string($implementation)
            || ! is_a($implementation, ExchangeRateProvider::class, true)
            || ! (new ReflectionClass($implementation))->isInstantiable()
        ) {
            throw new InvalidArgumentException(
                'nvl-primitives.exchange_rates.implementation must implement ExchangeRateProvider.',
            );
        }

        $this->app->bindIf(ExchangeRateProvider::class, $implementation);
        $this->app->bindIf(RecordCurrencyResolver::class, ModelRecordCurrencyResolver::class);
        PackageDoctorContributor::register(
            $this->app,
            'nvl/primitives',
            fn (): array => $this->app->make(PrimitivesDoctor::class)->inspect(),
        );
    }

    /**
     * Publish configuration and agent guidance.
     */
    public function boot(): void
    {
        $this->app->make(GlobalNames::class)->translations('primitives', __DIR__.'/../../lang', $this->app->make('translation.loader'));

        if ($this->app->runningInConsole()) {
            $this->commands([
                PrimitivesDoctorCommand::class,
            ]);
        }

        $this->publishes([
            __DIR__.'/../../config/nvl-primitives.php' => config_path('nvl-primitives.php'),
        ], 'nvl-primitives-config');

        $this->publishes([
            __DIR__.'/../../lang' => lang_path('vendor/nvl-primitives'),
        ], 'nvl-primitives-translations');

        $this->publishes([
            __DIR__.'/../../resources/boost/skills' => base_path('.agents/skills'),
        ], 'nvl-primitives-skills');
    }
}
