<?php

declare(strict_types=1);

namespace Nvl\Primitives\ValueObjects;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Container\Container;
use Nvl\Primitives\Concerns\CastsAsScalar;
use Nvl\Primitives\Contracts\Primitive;
use Nvl\Primitives\Contracts\ScalarPrimitive;
use Nvl\Primitives\Exceptions\InvalidPrimitive;

/**
 * Timezone-safe instant stored as an ISO 8601 UTC timestamp.
 *
 * @api
 */
final readonly class DateTimeValue implements ScalarPrimitive
{
    use CastsAsScalar;

    private function __construct(
        private CarbonImmutable $value,
    ) {}

    /**
     * Parse a timezone-qualified RFC 3339 instant.
     */
    public static function from(string $value): static
    {
        $value = trim($value);

        if (preg_match(
            '/^(?<date>\d{4}-\d{2}-\d{2}[Tt]\d{2}:\d{2}:\d{2})(?:\.(?<fraction>\d{1,6}))?(?<timezone>[Zz]|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D',
            $value,
            $matches,
        ) !== 1) {
            throw InvalidPrimitive::for(
                'date-time',
                'a timezone-qualified RFC 3339 timestamp is required.',
            );
        }

        $fraction = str_pad($matches['fraction'], 6, '0');
        $date = str_replace('t', 'T', $matches['date']);
        $timezone = mb_strtoupper($matches['timezone']) === 'Z'
            ? '+00:00'
            : $matches['timezone'];
        $parsed = DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i:s.uP',
            "{$date}.{$fraction}{$timezone}",
        );
        $errors = DateTimeImmutable::getLastErrors();

        if (
            $parsed === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        ) {
            throw InvalidPrimitive::for('date-time', 'the timestamp is not a valid calendar instant.');
        }

        return new self(CarbonImmutable::instance($parsed)->utc());
    }

    /**
     * Return null instead of throwing for an invalid or missing RFC 3339 timestamp.
     */
    public static function tryFrom(?string $value): ?self
    {
        if ($value === null) {
            return null;
        }

        try {
            return self::from($value);
        } catch (InvalidPrimitive) {
            return null;
        }
    }

    /**
     * Parse an RFC 3339 or SQL timestamp, using the given IANA timezone (defaulting to UTC) when no offset is present.
     */
    public static function parse(string $value, ?string $defaultTimezone = null): self
    {
        $timezone = $defaultTimezone !== null
            ? TimezoneId::from($defaultTimezone)->timezone()
            : new DateTimeZone('UTC');
        $trimmed = trim($value);

        if (
            preg_match(
                '/^(?<day>\d{4}-\d{2}-\d{2})[ Tt](?<time>\d{2}:\d{2}:\d{2})(?:\.(?<fraction>\d{1,6}))?(?<offset>[Zz]|[+-](?:[01]\d|2[0-3])(?::?[0-5]\d)?)?$/D',
                $trimmed,
                $matches,
                PREG_UNMATCHED_AS_NULL,
            ) !== 1
            || str_starts_with($matches['day'], '0000-')
        ) {
            throw InvalidPrimitive::for(
                'date-time',
                'a valid RFC 3339 or SQL timestamp is required.',
            );
        }

        $fraction = str_pad($matches['fraction'] ?? '', 6, '0');
        $offset = $matches['offset'];

        if ($offset !== null) {
            if (strlen($offset) === 3) {
                $offset .= ':00';
            } elseif (strlen($offset) === 5) {
                $offset = substr($offset, 0, 3).':'.substr($offset, 3);
            }

            return self::from("{$matches['day']}T{$matches['time']}.{$fraction}{$offset}");
        }

        $wall = "{$matches['day']} {$matches['time']}.{$fraction}";
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $wall, $timezone);
        $errors = DateTimeImmutable::getLastErrors();

        if (
            $parsed === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $parsed->format('Y-m-d H:i:s.u') !== $wall
        ) {
            throw InvalidPrimitive::for('date-time', 'the timestamp is not a valid calendar instant.');
        }

        return new self(CarbonImmutable::instance($parsed)->utc());
    }

    /**
     * Return null instead of throwing for an invalid or missing RFC 3339 or SQL timestamp.
     */
    public static function tryParse(?string $value, ?string $defaultTimezone = null): ?self
    {
        if ($value === null) {
            return null;
        }

        try {
            return self::parse($value, $defaultTimezone);
        } catch (InvalidPrimitive) {
            return null;
        }
    }

    /**
     * Create an instant from a native date-time value.
     */
    public static function fromDateTime(DateTimeInterface $value): self
    {
        return new self(CarbonImmutable::instance($value)->utc());
    }

    /**
     * Create an instant for the current UTC time.
     */
    public static function now(): self
    {
        return new self(CarbonImmutable::now('UTC'));
    }

    /**
     * Return the immutable Carbon representation in UTC.
     */
    public function carbon(): CarbonImmutable
    {
        return $this->value;
    }

    /**
     * Return the instant represented in a validated IANA timezone.
     */
    public function inTimezone(string $timezone): CarbonImmutable
    {
        return $this->value->setTimezone((string) TimezoneId::from($timezone));
    }

    /**
     * Return the instant represented in the configured application timezone.
     */
    public function toAppTimezone(): CarbonImmutable
    {
        return $this->inTimezone(self::configuredAppTimezone());
    }

    /**
     * Format the instant in UTC or in an explicit validated IANA timezone.
     */
    public function format(string $format, ?string $timezone = null): string
    {
        return $timezone !== null
            ? $this->inTimezone($timezone)->format($format)
            : $this->value->format($format);
    }

    /**
     * Determine whether this instant occurs strictly before another instant.
     */
    public function isBefore(self $other): bool
    {
        return $this->value->lessThan($other->value);
    }

    /**
     * Determine whether this instant occurs strictly after another instant.
     */
    public function isAfter(self $other): bool
    {
        return $this->value->greaterThan($other->value);
    }

    /**
     * Determine whether this instant occurs before the current UTC time.
     */
    public function isPast(): bool
    {
        return $this->value->lessThan(CarbonImmutable::now('UTC'));
    }

    /**
     * Determine whether this instant occurs after the current UTC time.
     */
    public function isFuture(): bool
    {
        return $this->value->greaterThan(CarbonImmutable::now('UTC'));
    }

    /**
     * Return the canonical UTC storage representation.
     */
    public function storageValue(): string
    {
        return $this->canonicalValue();
    }

    /**
     * Determine whether another primitive represents the same instant.
     */
    public function equals(Primitive $other): bool
    {
        return $other instanceof self && $other->value->equalTo($this->value);
    }

    /**
     * Return the canonical JSON representation.
     */
    public function jsonSerialize(): string
    {
        return $this->canonicalValue();
    }

    /**
     * Return the canonical UTC representation.
     */
    public function __toString(): string
    {
        return $this->canonicalValue();
    }

    /**
     * Format the instant with fixed microsecond precision and a UTC designator.
     */
    private function canonicalValue(): string
    {
        return $this->value->format('Y-m-d\TH:i:s.u\Z');
    }

    /**
     * Resolve the configured application timezone, defaulting to UTC when unavailable.
     */
    private static function configuredAppTimezone(): string
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return 'UTC';
        }

        $timezone = $container->make('config')->get('app.timezone', 'UTC');

        if ($timezone === null || $timezone === '') {
            return 'UTC';
        }

        if (! is_string($timezone)) {
            throw InvalidPrimitive::for('timezone', 'app.timezone must be a valid IANA timezone string.');
        }

        return (string) TimezoneId::from($timezone);
    }
}
