<?php

declare(strict_types=1);

namespace Nvl\Primitives\Services;

use Brick\Math\BigDecimal;
use Brick\Money\Money as BrickMoney;
use Iban\Validation\Validator;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use libphonenumber\PhoneNumberUtil;
use Locale;
use Nvl\Primitives\Contracts\ExchangeRateProvider;
use Nvl\Primitives\Contracts\RecordCurrencyResolver;
use Nvl\Primitives\Support\OptionalLibraries;
use Nvl\Primitives\ValueObjects\CountryCode;
use Nvl\Primitives\ValueObjects\CurrencyCode;
use Nvl\Primitives\ValueObjects\LocaleCode;
use Nvl\Support\Locales\LocaleCode as SharedLocaleCode;
use ReflectionClass;
use Symfony\Component\Intl\Countries;
use Throwable;

/**
 * Inspects Primitives dependencies, configuration, and service bindings without mutation.
 *
 * @phpstan-type Check array{key: string, severity: 'error'|'warning'|'info', passed: bool, message: string}
 *
 * @api
 */
final readonly class PrimitivesDoctor
{
    public function __construct(
        private Repository $config,
        private Container $container,
    ) {}

    /**
     * Return every Primitives readiness check.
     *
     * @return list<Check>
     */
    public function inspect(): array
    {
        return [
            $this->brickMoneyCheck(),
            $this->intlExtensionCheck(),
            $this->libphonenumberCheck(),
            $this->symfonyIntlCheck(),
            $this->ibanValidationCheck(),
            $this->defaultLocaleCheck(),
            $this->defaultRegionCheck(),
            $this->defaultCurrencyCheck(),
            $this->exchangeRatesConfigCheck(),
            $this->exchangeRateProviderBindingCheck(),
            $this->recordCurrencyResolverBindingCheck(),
        ];
    }

    /**
     * @return Check
     */
    private function brickMoneyCheck(): array
    {
        $available = class_exists(BrickMoney::class) && class_exists(BigDecimal::class);

        return $this->check(
            key: 'dependencies.brick_money',
            severity: 'error',
            passed: $available,
            message: $available
                ? 'brick/money and brick/math are available.'
                : 'brick/money or brick/math is missing.',
        );
    }

    /**
     * @return Check
     */
    private function intlExtensionCheck(): array
    {
        $loaded = extension_loaded('intl');

        return $this->check(
            key: 'extensions.intl',
            severity: 'warning',
            passed: $loaded,
            message: $loaded
                ? 'PHP ext-intl is loaded for locale-aware monetary formatting.'
                : 'PHP ext-intl is not loaded; MoneyFormatter falls back to plain ISO currency output.',
        );
    }

    /**
     * @return Check
     */
    private function libphonenumberCheck(): array
    {
        $available = class_exists(PhoneNumberUtil::class);

        return $this->check(
            key: 'optional.libphonenumber',
            severity: 'info',
            passed: $available,
            message: $available
                ? 'giggsey/libphonenumber-for-php is installed.'
                : 'giggsey/libphonenumber-for-php is not installed (optional; required only for PhoneNumber).',
        );
    }

    /**
     * @return Check
     */
    private function symfonyIntlCheck(): array
    {
        $hasSymfonyIntl = class_exists(Countries::class);
        $hasIcu = class_exists(Locale::class);
        $available = $hasSymfonyIntl && $hasIcu;

        $message = match (true) {
            $available => 'symfony/intl and ICU locale support are available.',
            $hasSymfonyIntl => 'symfony/intl is installed, but ext-intl or symfony/polyfill-intl-icu is missing.',
            default => 'symfony/intl is not installed (optional; required for ISO reference catalogs and locale metadata).',
        };

        return $this->check(
            key: 'optional.symfony_intl',
            severity: 'info',
            passed: $available,
            message: $message,
        );
    }

    /**
     * @return Check
     */
    private function ibanValidationCheck(): array
    {
        $available = class_exists(Validator::class);

        return $this->check(
            key: 'optional.iban_validation',
            severity: 'info',
            passed: $available,
            message: $available
                ? 'jschaedl/iban-validation is installed.'
                : 'jschaedl/iban-validation is not installed (optional; required only for Iban).',
        );
    }

    /**
     * @return Check
     */
    private function defaultLocaleCheck(): array
    {
        $locale = $this->config->get('nvl-primitives.money.default_locale', 'en');

        if (! is_string($locale) || trim($locale) === '') {
            return $this->check(
                key: 'config.default_locale',
                severity: 'error',
                passed: false,
                message: 'nvl-primitives.money.default_locale must be a non-empty BCP 47 locale string.',
            );
        }

        if (OptionalLibraries::hasIntl()) {
            $parsed = LocaleCode::tryFrom($locale);

            return $this->check(
                key: 'config.default_locale',
                severity: 'error',
                passed: $parsed !== null,
                message: $parsed !== null
                    ? "Configured default money locale [{$parsed}] is valid."
                    : "Configured default money locale [{$locale}] is not a valid BCP 47 locale.",
            );
        }

        try {
            $normalized = (string) new SharedLocaleCode($locale);
        } catch (Throwable $exception) {
            return $this->check(
                key: 'config.default_locale',
                severity: 'error',
                passed: false,
                message: "Configured default money locale [{$locale}] is invalid: {$exception->getMessage()}",
            );
        }

        return $this->check(
            key: 'config.default_locale',
            severity: 'error',
            passed: true,
            message: "Configured default money locale [{$normalized}] is syntactically valid.",
        );
    }

    /**
     * @return Check
     */
    private function defaultRegionCheck(): array
    {
        $region = $this->config->get('nvl-primitives.phone.default_region');

        if ($region === null || $region === '') {
            return $this->check(
                key: 'config.default_region',
                severity: 'error',
                passed: true,
                message: 'No default phone region configured; national numbers require an explicit region.',
            );
        }

        if (! is_string($region)) {
            return $this->check(
                key: 'config.default_region',
                severity: 'error',
                passed: false,
                message: 'nvl-primitives.phone.default_region must be null or a valid ISO 3166-1 alpha-2 country code.',
            );
        }

        if (OptionalLibraries::hasIntl()) {
            $parsed = CountryCode::tryFrom($region);

            return $this->check(
                key: 'config.default_region',
                severity: 'error',
                passed: $parsed !== null,
                message: $parsed !== null
                    ? "Configured default phone region [{$parsed}] is valid."
                    : "Configured default phone region [{$region}] is not a valid ISO 3166-1 country code.",
            );
        }

        $trimmed = mb_strtoupper(trim($region));
        $validShape = preg_match('/^[A-Z]{2}$/D', $trimmed) === 1;

        return $this->check(
            key: 'config.default_region',
            severity: 'error',
            passed: $validShape,
            message: $validShape
                ? "Configured default phone region [{$trimmed}] has a valid ISO alpha-2 shape."
                : "Configured default phone region [{$region}] must be a two-letter ISO 3166-1 country code.",
        );
    }

    /**
     * @return Check
     */
    private function defaultCurrencyCheck(): array
    {
        $currency = $this->config->get('nvl-primitives.money.default_currency');

        if ($currency === null || $currency === '') {
            return $this->check(
                key: 'config.default_currency',
                severity: 'error',
                passed: true,
                message: 'No implicit default currency configured; monetary values require explicit currencies.',
            );
        }

        if (! is_string($currency)) {
            return $this->check(
                key: 'config.default_currency',
                severity: 'error',
                passed: false,
                message: 'nvl-primitives.money.default_currency must be null or a valid ISO 4217 currency code.',
            );
        }

        $parsed = CurrencyCode::tryFrom($currency);

        return $this->check(
            key: 'config.default_currency',
            severity: 'error',
            passed: $parsed !== null,
            message: $parsed !== null
                ? "Configured default currency [{$parsed}] is a valid ISO 4217 code."
                : "Configured default currency [{$currency}] is not a known ISO 4217 currency code.",
        );
    }

    /**
     * @return Check
     */
    private function exchangeRatesConfigCheck(): array
    {
        $rates = $this->config->get('nvl-primitives.exchange_rates.rates', []);

        if (! is_array($rates)) {
            return $this->check(
                key: 'config.exchange_rates',
                severity: 'error',
                passed: false,
                message: 'nvl-primitives.exchange_rates.rates must be an array keyed by FROM/TO currency pairs.',
            );
        }

        $invalidPairs = [];

        foreach (array_keys($rates) as $pair) {
            if (! is_string($pair)) {
                $invalidPairs[] = (string) $pair;

                continue;
            }

            $parts = explode('/', $pair);

            if (
                count($parts) !== 2
                || CurrencyCode::tryFrom($parts[0]) === null
                || CurrencyCode::tryFrom($parts[1]) === null
            ) {
                $invalidPairs[] = $pair;
            }
        }

        if ($invalidPairs !== []) {
            return $this->check(
                key: 'config.exchange_rates',
                severity: 'error',
                passed: false,
                message: 'Invalid exchange rate currency pairs configured: '.implode(', ', $invalidPairs),
            );
        }

        return $this->check(
            key: 'config.exchange_rates',
            severity: 'error',
            passed: true,
            message: sprintf('Configured exchange rate table is valid (%d pair(s)).', count($rates)),
        );
    }

    /**
     * @return Check
     */
    private function exchangeRateProviderBindingCheck(): array
    {
        $implementation = $this->config->get(
            'nvl-primitives.exchange_rates.implementation',
            ConfiguredExchangeRateProvider::class,
        );

        if (
            ! is_string($implementation)
            || ! is_a($implementation, ExchangeRateProvider::class, true)
            || ! (new ReflectionClass($implementation))->isInstantiable()
        ) {
            return $this->check(
                key: 'bindings.exchange_rate_provider',
                severity: 'error',
                passed: false,
                message: 'nvl-primitives.exchange_rates.implementation must be an instantiable ExchangeRateProvider class.',
            );
        }

        try {
            $resolved = $this->container->make(ExchangeRateProvider::class);
        } catch (Throwable $exception) {
            return $this->check(
                key: 'bindings.exchange_rate_provider',
                severity: 'error',
                passed: false,
                message: 'ExchangeRateProvider could not be resolved: '.$exception->getMessage(),
            );
        }

        if (! $this->resolvesToInterface($resolved, ExchangeRateProvider::class)) {
            return $this->check(
                key: 'bindings.exchange_rate_provider',
                severity: 'error',
                passed: false,
                message: 'Container binding for ExchangeRateProvider does not implement ExchangeRateProvider.',
            );
        }

        return $this->check(
            key: 'bindings.exchange_rate_provider',
            severity: 'error',
            passed: true,
            message: 'ExchangeRateProvider resolved to '.$resolved::class.'.',
        );
    }

    /**
     * @return Check
     */
    private function recordCurrencyResolverBindingCheck(): array
    {
        try {
            $resolved = $this->container->make(RecordCurrencyResolver::class);
        } catch (Throwable $exception) {
            return $this->check(
                key: 'bindings.record_currency_resolver',
                severity: 'error',
                passed: false,
                message: 'RecordCurrencyResolver could not be resolved: '.$exception->getMessage(),
            );
        }

        if (! $this->resolvesToInterface($resolved, RecordCurrencyResolver::class)) {
            return $this->check(
                key: 'bindings.record_currency_resolver',
                severity: 'error',
                passed: false,
                message: 'Container binding for RecordCurrencyResolver does not implement RecordCurrencyResolver.',
            );
        }

        return $this->check(
            key: 'bindings.record_currency_resolver',
            severity: 'error',
            passed: true,
            message: 'RecordCurrencyResolver resolved to '.$resolved::class.'.',
        );
    }

    /**
     * @param  class-string  $interface
     */
    private function resolvesToInterface(mixed $resolved, string $interface): bool
    {
        return is_object($resolved) && is_a($resolved, $interface);
    }

    /**
     * @param  'error'|'warning'|'info'  $severity
     * @return Check
     */
    private function check(
        string $key,
        string $severity,
        bool $passed,
        string $message,
    ): array {
        return [
            'key' => $key,
            'severity' => $severity,
            'passed' => $passed,
            'message' => $message,
        ];
    }
}
