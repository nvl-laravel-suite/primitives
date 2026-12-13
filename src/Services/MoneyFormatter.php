<?php

declare(strict_types=1);

namespace Nvl\Primitives\Services;

use Brick\Money\Exception\MoneyException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Nvl\Primitives\Exceptions\InvalidPrimitive;
use Nvl\Primitives\Support\BrickMathCompatibility;
use Nvl\Primitives\Support\OptionalLibraries;
use Nvl\Primitives\ValueObjects\LocaleCode;
use Nvl\Primitives\ValueObjects\Money;

/**
 * Formats money through a locale-aware boundary with a deterministic fallback.
 *
 * @api
 */
final readonly class MoneyFormatter
{
    /**
     * Create the money formatter.
     */
    public function __construct(
        private Repository $config,
    ) {}

    /**
     * Format money for display without changing its exact value.
     */
    public function format(
        Money $money,
        ?string $locale = null,
        bool $trimZeroDecimals = false,
    ): string {
        $configuredLocale = $locale === null ? $this->configuredLocale() : null;

        if (! OptionalLibraries::hasIntl()) {
            return $this->plain($money, $trimZeroDecimals);
        }

        $effectiveLocale = $locale ?? $this->applicationLocale() ?? $configuredLocale ?? 'en';
        $effectiveLocale = (string) LocaleCode::from($effectiveLocale);

        if (! extension_loaded('intl') || strlen(ltrim($money->minorAmount(), '-')) > 15) {
            return $this->plain($money, $trimZeroDecimals);
        }

        try {
            return $money->toBrick()->formatToLocale($effectiveLocale, $trimZeroDecimals);
        } catch (MoneyException $exception) {
            throw InvalidPrimitive::for('money format', $exception->getMessage(), $exception);
        }
    }

    /**
     * Return the exact locale-independent text.
     */
    private function plain(Money $money, bool $trimZeroDecimals): string
    {
        if ($trimZeroDecimals) {
            $stripped = BrickMathCompatibility::stripTrailingZeros($money->toBrick()->getAmount());

            if ($stripped->getScale() === 0) {
                return (string) $stripped.' '.$money->currency();
            }
        }

        return $money->amount().' '.$money->currency();
    }

    /**
     * Return the current application runtime locale when it is a valid BCP 47 tag.
     */
    private function applicationLocale(): ?string
    {
        $container = Container::getInstance();

        if (! $container instanceof Application) {
            return null;
        }

        $locale = trim($container->getLocale());

        if ($locale === '' || LocaleCode::tryFrom($locale) === null) {
            return null;
        }

        return $locale;
    }

    /**
     * Return the validated configured fallback display locale.
     */
    private function configuredLocale(): ?string
    {
        $locale = $this->config->get('nvl-primitives.money.default_locale', 'en');

        if ($locale === null) {
            return null;
        }

        if (! is_string($locale)) {
            throw InvalidPrimitive::for('money format', 'the default locale must be a string.');
        }

        return trim($locale) !== '' ? $locale : null;
    }
}
