<?php

declare(strict_types=1);

namespace Nvl\Primitives\Services;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use Nvl\Primitives\Exceptions\InvalidPrimitive;
use Nvl\Primitives\Support\OptionalLibraries;
use Nvl\Primitives\ValueObjects\CurrencyCode;
use Nvl\Primitives\ValueObjects\LocaleCode;
use Nvl\Support\Contracts\LocaleCatalog;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Intl\Languages;
use Symfony\Component\Intl\Scripts;

/**
 * Searches normalized reference options without imposing an HTTP endpoint.
 *
 * @api
 */
final readonly class ReferenceCatalog
{
    /**
     * Create the reference catalog.
     */
    public function __construct(
        private Repository $config,
        private LocaleCatalog $locales,
    ) {}

    /**
     * Return country options from the installed ISO catalog.
     *
     * @return list<array{code: string, label: string, metadata: array<string, bool|int|float|string|null>}>
     */
    public function countries(
        ?string $search = null,
        ?string $displayLocale = null,
        int $limit = 50,
    ): array {
        OptionalLibraries::intl();
        $options = [];
        $displayLocale = $this->displayLocale($displayLocale);

        foreach (Countries::getNames($displayLocale) as $code => $label) {
            $options[] = ['code' => $code, 'label' => $label, 'metadata' => []];
        }

        return $this->filter($options, $search, $limit);
    }

    /**
     * Return current ISO 4217 currency options with symbol and Money fraction metadata.
     *
     * @return list<array{code: string, label: string, metadata: array<string, bool|int|float|string|null>}>
     */
    public function currencies(
        ?string $search = null,
        ?string $displayLocale = null,
        int $limit = 50,
    ): array {
        OptionalLibraries::intl();
        $options = [];
        $displayLocale = $this->displayLocale($displayLocale);

        foreach (Currencies::getNames($displayLocale) as $code => $label) {
            $currency = CurrencyCode::tryFrom($code);

            if ($currency === null) {
                continue;
            }

            $options[] = [
                'code' => $code,
                'label' => $label,
                'metadata' => [
                    'symbol' => Currencies::getSymbol($code, $displayLocale),
                    'fractionDigits' => $currency->fractionDigits(),
                ],
            ];
        }

        return $this->filter($options, $search, $limit);
    }

    /**
     * Return language options from the installed ISO catalog.
     *
     * @return list<array{code: string, label: string, metadata: array<string, bool|int|float|string|null>}>
     */
    public function languages(
        ?string $search = null,
        ?string $displayLocale = null,
        int $limit = 50,
    ): array {
        OptionalLibraries::intl();
        $options = [];
        $displayLocale = $this->displayLocale($displayLocale);

        foreach (Languages::getNames($displayLocale) as $code => $label) {
            $options[] = ['code' => $code, 'label' => $label, 'metadata' => []];
        }

        return $this->filter($options, $search, $limit);
    }

    /**
     * Return application-supported locale options with distinguishing qualifiers.
     *
     * @return list<array{code: string, label: string, metadata: array<string, bool|int|float|string|null>}>
     */
    public function locales(
        ?string $search = null,
        ?string $displayLocale = null,
        int $limit = 50,
    ): array {
        OptionalLibraries::intl();
        try {
            $configured = $this->locales->supported();
        } catch (InvalidArgumentException $exception) {
            throw InvalidPrimitive::for('locale catalog', $exception->getMessage());
        }

        $displayLocale = $this->displayLocale($displayLocale);
        $options = [];

        foreach ($configured as $locale) {
            $code = LocaleCode::from($locale);
            $script = $code->script();
            $region = $code->regionCode();
            $qualifiers = [];

            if ($script !== null) {
                $qualifiers[] = Scripts::getName($script, $displayLocale);
            }

            if ($region !== null) {
                $qualifiers[] = preg_match('/^[A-Z]{2}$/', $region) === 1
                    ? Countries::getName($region, $displayLocale)
                    : $region;
            }

            $label = Languages::getName($code->language(), $displayLocale);

            if ($qualifiers !== []) {
                $label .= ' ('.implode(', ', $qualifiers).')';
            }

            $options[] = [
                'code' => (string) $code,
                'label' => $label,
                'metadata' => array_filter([
                    'script' => $script,
                    'region' => $region,
                ], static fn (?string $value): bool => $value !== null),
            ];
        }

        return $this->filter($options, $search, $limit);
    }

    /**
     * Return configured deployment-specific city options.
     *
     * @return list<array{code: string, label: string, metadata: array<string, bool|int|float|string|null>}>
     */
    public function cities(?string $search = null, int $limit = 50): array
    {
        return $this->configured('cities', $search, $limit);
    }

    /**
     * Return configured deployment-specific bank options.
     *
     * @return list<array{code: string, label: string, metadata: array<string, bool|int|float|string|null>}>
     */
    public function banks(?string $search = null, int $limit = 50): array
    {
        return $this->configured('banks', $search, $limit);
    }

    /**
     * Return a strictly validated configured catalog.
     *
     * @return list<array{code: string, label: string, metadata: array<string, bool|int|float|string|null>}>
     */
    private function configured(string $catalog, ?string $search, int $limit): array
    {
        $configured = $this->config->get("nvl-primitives.reference.{$catalog}", []);

        if (! is_array($configured)) {
            throw InvalidPrimitive::for("{$catalog} catalog", 'the catalog must be an array.');
        }

        $options = [];
        $keyed = ! array_is_list($configured);

        foreach ($configured as $code => $definition) {
            // PHP stores numeric string keys such as bank routing codes as integers.
            $code = trim((string) $code);

            if (
                ! $keyed
                || $code === ''
                || ! is_array($definition)
                || ! is_string($definition['label'] ?? null)
                || trim($definition['label']) === ''
            ) {
                throw InvalidPrimitive::for(
                    "{$catalog} catalog",
                    'each entry requires a non-empty string code and label.',
                );
            }

            $metadata = [];

            foreach ($definition as $key => $value) {
                if ($key === 'label') {
                    continue;
                }

                if (
                    ! is_string($key)
                    || (! is_scalar($value) && $value !== null)
                ) {
                    throw InvalidPrimitive::for(
                        "{$catalog} catalog",
                        "metadata for [{$code}] must contain only scalar or null values.",
                    );
                }

                $metadata[$key] = $value;
            }

            /** @var array<string, bool|int|float|string|null> $metadata */
            $options[] = ['code' => $code, 'label' => trim($definition['label']), 'metadata' => $metadata];
        }

        return $this->filter($options, $search, $limit);
    }

    /**
     * Filter and limit reference options deterministically.
     *
     * @param  list<array{code: string, label: string, metadata: array<string, bool|int|float|string|null>}>  $options
     * @return list<array{code: string, label: string, metadata: array<string, bool|int|float|string|null>}>
     */
    private function filter(array $options, ?string $search, int $limit): array
    {
        if ($limit < 1 || $limit > 250) {
            throw InvalidPrimitive::for('reference limit', 'the limit must be between 1 and 250.');
        }

        $needle = mb_strtolower(trim($search ?? ''));
        $filtered = array_filter(
            $options,
            static fn (array $option): bool => $needle === ''
                || str_contains(mb_strtolower($option['code']), $needle)
                || str_contains(mb_strtolower($option['label']), $needle),
        );

        return array_slice(array_values($filtered), 0, $limit);
    }

    /**
     * Validate and normalize an optional display locale.
     */
    private function displayLocale(?string $displayLocale): ?string
    {
        return $displayLocale !== null
            ? (string) LocaleCode::from($displayLocale)
            : null;
    }
}
