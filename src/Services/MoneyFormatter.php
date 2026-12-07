<?php

declare(strict_types=1);

namespace Nvl\Primitives\Services;

use Brick\Money\Exception\MoneyException;
use Illuminate\Contracts\Config\Repository;
use Nvl\Primitives\Exceptions\InvalidPrimitive;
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
    public function format(Money $money, ?string $locale = null): string
    {
        $locale ??= $this->configuredLocale();

        if (! OptionalLibraries::hasIntl()) {
            return $this->plain($money);
        }

        $locale = (string) LocaleCode::from($locale);

        if (! extension_loaded('intl') || strlen(ltrim($money->minorAmount(), '-')) > 15) {
            return $this->plain($money);
        }

        try {
            return $money->toBrick()->formatToLocale($locale);
        } catch (MoneyException $exception) {
            throw InvalidPrimitive::for('money format', $exception->getMessage(), $exception);
        }
    }

    /**
     * Return the exact locale-independent text.
     */
    private function plain(Money $money): string
    {
        return $money->amount().' '.$money->currency();
    }

    /**
     * Return the validated configured display locale.
     */
    private function configuredLocale(): string
    {
        $locale = $this->config->get('nvl-primitives.money.default_locale', 'en');

        if (! is_string($locale)) {
            throw InvalidPrimitive::for('money format', 'the default locale must be a string.');
        }

        return $locale;
    }
}
