<?php

declare(strict_types=1);

use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Support\Arrayable;
use Nvl\Primitives\Exceptions\InvalidPrimitive;
use Nvl\Primitives\ValueObjects\Coordinates;
use Nvl\Primitives\ValueObjects\CountryCode;
use Nvl\Primitives\ValueObjects\CurrencyCode;
use Nvl\Primitives\ValueObjects\DateTimeValue;
use Nvl\Primitives\ValueObjects\Length;
use Nvl\Primitives\ValueObjects\Money;
use Nvl\Primitives\ValueObjects\Percentage;
use Nvl\Primitives\ValueObjects\PhoneNumber;
use Nvl\Primitives\ValueObjects\PostalAddress;

it('implements Illuminate Arrayable on every ArrayPrimitive for seamless Collection and Inertia serialization', function (): void {
    $money = Money::of('12.50', 'EUR');
    $coordinates = Coordinates::from('42.6977', '23.3219');
    $address = new PostalAddress(
        line1: '1 Vitosha Blvd',
        line2: null,
        locality: 'Sofia',
        administrativeArea: null,
        postalCode: '1000',
        country: CountryCode::from('BG'),
    );
    $length = Length::from('1.5', 'm');

    expect($money)->toBeInstanceOf(Arrayable::class)
        ->and($coordinates)->toBeInstanceOf(Arrayable::class)
        ->and($address)->toBeInstanceOf(Arrayable::class)
        ->and($length)->toBeInstanceOf(Arrayable::class)
        ->and(collect([
            'money' => $money,
            'coordinates' => $coordinates,
            'address' => $address,
            'length' => $length,
        ])->toArray())->toBe([
            'money' => $money->toArray(),
            'coordinates' => $coordinates->toArray(),
            'address' => $address->toArray(),
            'length' => $length->toArray(),
        ]);
});

it('exposes safe integer minor units with overflow guards on Money', function (): void {
    expect(Money::of('12.34', 'EUR')->minorInt())->toBe(1234)
        ->and(Money::minor(-500, 'EUR')->minorInt())->toBe(-500)
        ->and(Money::zero('JPY')->minorInt())->toBe(0)
        ->and(Money::minor((string) PHP_INT_MAX, 'EUR')->minorInt())->toBe(PHP_INT_MAX)
        ->and(Money::minor((string) PHP_INT_MIN, 'EUR')->minorInt())->toBe(PHP_INT_MIN)
        ->and(fn () => Money::minor('9223372036854775808', 'EUR')->minorInt())
        ->toThrow(InvalidPrimitive::class)
        ->and(fn () => Money::minor('-9223372036854775809', 'EUR')->minorInt())
        ->toThrow(InvalidPrimitive::class);
});

it('provides explicit currency-safe comparison helpers on Money', function (): void {
    $small = Money::of('10.00', 'EUR');
    $same = Money::of('10.00', 'EUR');
    $large = Money::of('20.00', 'EUR');
    $usd = Money::of('10.00', 'USD');

    expect($large->isGreaterThan($small))->toBeTrue()
        ->and($small->isGreaterThan($same))->toBeFalse()
        ->and($small->isGreaterThanOrEqual($same))->toBeTrue()
        ->and($large->isGreaterThanOrEqual($small))->toBeTrue()
        ->and($small->isGreaterThanOrEqual($large))->toBeFalse()
        ->and($small->isLessThan($large))->toBeTrue()
        ->and($small->isLessThan($same))->toBeFalse()
        ->and($small->isLessThanOrEqual($same))->toBeTrue()
        ->and($small->isLessThanOrEqual($large))->toBeTrue()
        ->and($large->isLessThanOrEqual($small))->toBeFalse()
        ->and(fn () => $small->isGreaterThan($usd))->toThrow(InvalidPrimitive::class)
        ->and(fn () => $small->isGreaterThanOrEqual($usd))->toThrow(InvalidPrimitive::class)
        ->and(fn () => $small->isLessThan($usd))->toThrow(InvalidPrimitive::class)
        ->and(fn () => $small->isLessThanOrEqual($usd))->toThrow(InvalidPrimitive::class);
});

it('aggregates money via sum, groupByCurrency, min, and max while preserving provenance', function (): void {
    $generator = static function (): Generator {
        yield Money::of('1.50', 'EUR')->withSource(Money::of('2.93', 'BGN'));
        yield Money::of('2.50', 'EUR')->withSource(Money::of('4.89', 'BGN'));
    };

    $sum = Money::sum($generator(), CurrencyCode::from('EUR'));

    expect($sum->amount())->toBe('4.00')
        ->and($sum->source()->toArray())->toBe(['minor' => '782', 'currency' => 'BGN'])
        ->and(Money::sum([], 'EUR')->equals(Money::zero('EUR')))->toBeTrue()
        ->and(fn () => Money::sum([Money::of('1.00', 'USD')], 'EUR'))->toThrow(InvalidPrimitive::class)
        ->and(fn () => Money::sum([Money::of('1.00', 'EUR'), Money::of('1.00', 'USD')], 'EUR'))
        ->toThrow(InvalidPrimitive::class);

    $grouped = Money::groupByCurrency([
        Money::of('10.00', 'EUR'),
        Money::of('5.50', 'USD'),
        Money::of('2.25', 'EUR'),
        Money::of('100', 'JPY'),
    ]);

    expect(array_keys($grouped))->toBe(['EUR', 'USD', 'JPY'])
        ->and($grouped['EUR']->amount())->toBe('12.25')
        ->and($grouped['USD']->amount())->toBe('5.50')
        ->and($grouped['JPY']->amount())->toBe('100')
        ->and(Money::groupByCurrency([]))->toBe([]);

    $a = Money::of('10.00', 'EUR');
    $b = Money::of('-5.00', 'EUR');
    $c = Money::of('25.50', 'EUR');

    expect(Money::min($a, $b, $c)->equals($b))->toBeTrue()
        ->and(Money::max($a, $b, $c)->equals($c))->toBeTrue()
        ->and(Money::min($a)->equals($a))->toBeTrue()
        ->and(Money::max($a)->equals($a))->toBeTrue()
        ->and(fn () => Money::min())->toThrow(InvalidPrimitive::class)
        ->and(fn () => Money::max())->toThrow(InvalidPrimitive::class)
        ->and(fn () => Money::min($a, Money::of('1.00', 'USD')))->toThrow(InvalidPrimitive::class)
        ->and(fn () => Money::max($a, Money::of('1.00', 'USD')))->toThrow(InvalidPrimitive::class);
});

it('calculates exact money percentages with optional rounding and provenance support', function (): void {
    $price = Money::of('100.00', 'EUR')->withSource(Money::of('195.58', 'BGN'));
    $vat = Percentage::fromPercent(20);

    $exact = Money::of('100.00', 'EUR')->percentage($vat);
    $rounded = $price->percentage(Percentage::fromPercent(10), RoundingMode::HalfUp);

    expect($exact->amount())->toBe('20.00')
        ->and($rounded->amount())->toBe('10.00')
        ->and($rounded->source()->amount())->toBe('19.56')
        ->and(Money::of('10.05', 'EUR')->percentage(Percentage::fromPercent(10), RoundingMode::HalfUp)->amount())
        ->toBe('1.01')
        ->and(fn () => Money::of('10.05', 'EUR')->percentage(Percentage::fromPercent(10)))
        ->toThrow(InvalidPrimitive::class);
});

it('parses SQL and RFC 3339 timestamps cleanly while keeping DateTimeValue::from strictly RFC 3339', function (): void {
    $sqlUtc = DateTimeValue::parse('2026-12-13 18:00:00');
    $sqlMicros = DateTimeValue::parse('2026-12-13 18:00:00.25');
    $sqlSofia = DateTimeValue::parse('2026-12-13 18:00:00', 'Europe/Sofia');
    $sqlTzShort = DateTimeValue::parse('2026-12-13 18:00:00+02');
    $sqlTzCompact = DateTimeValue::parse('2026-12-13 18:00:00+0200');
    $rfc = DateTimeValue::parse('2026-12-13T18:00:00+02:00');

    expect($sqlUtc->storageValue())->toBe('2026-12-13T18:00:00.000000Z')
        ->and($sqlMicros->storageValue())->toBe('2026-12-13T18:00:00.250000Z')
        ->and($sqlSofia->storageValue())->toBe('2026-12-13T16:00:00.000000Z')
        ->and($sqlTzShort->equals($sqlSofia))->toBeTrue()
        ->and($sqlTzCompact->equals($sqlSofia))->toBeTrue()
        ->and($rfc->equals($sqlSofia))->toBeTrue()
        ->and(DateTimeValue::tryFrom('2026-12-13T18:00:00Z')?->equals($sqlUtc))->toBeTrue()
        ->and(DateTimeValue::tryFrom('2026-12-13 18:00:00'))->toBeNull()
        ->and(DateTimeValue::tryFrom(null))->toBeNull()
        ->and(DateTimeValue::tryParse('2026-12-13 18:00:00')?->equals($sqlUtc))->toBeTrue()
        ->and(DateTimeValue::tryParse('tomorrow'))->toBeNull()
        ->and(DateTimeValue::tryParse(null))->toBeNull()
        ->and(fn () => DateTimeValue::from('2026-12-13 18:00:00'))->toThrow(InvalidPrimitive::class)
        ->and(fn () => DateTimeValue::parse('tomorrow'))->toThrow(InvalidPrimitive::class)
        ->and(fn () => DateTimeValue::parse('2026-02-30 12:00:00'))->toThrow(InvalidPrimitive::class)
        ->and(fn () => DateTimeValue::parse('0000-01-01 00:00:00'))->toThrow(InvalidPrimitive::class)
        ->and(fn () => DateTimeValue::parse('2026-03-29 03:30:00', 'Europe/Sofia'))->toThrow(InvalidPrimitive::class)
        ->and(fn () => DateTimeValue::parse('2026-12-13 18:00:00', 'Europe/Nowhere'))->toThrow(InvalidPrimitive::class);
});

it('formats and compares DateTimeValue instants and converts to app timezone', function (): void {
    config()->set('app.timezone', 'Europe/Sofia');
    CarbonImmutable::setTestNow('2026-12-13T12:00:00Z');

    try {
        $past = DateTimeValue::from('2026-12-13T10:00:00Z');
        $future = DateTimeValue::from('2026-12-13T15:00:00Z');

        expect($past->format('Y-m-d H:i'))->toBe('2026-12-13 10:00')
            ->and($past->format('Y-m-d H:i', 'Europe/Sofia'))->toBe('2026-12-13 12:00')
            ->and($past->toAppTimezone()->timezoneName)->toBe('Europe/Sofia')
            ->and($past->toAppTimezone()->format('H:i'))->toBe('12:00')
            ->and($past->isBefore($future))->toBeTrue()
            ->and($future->isBefore($past))->toBeFalse()
            ->and($future->isAfter($past))->toBeTrue()
            ->and($past->isAfter($future))->toBeFalse()
            ->and($past->isPast())->toBeTrue()
            ->and($past->isFuture())->toBeFalse()
            ->and($future->isFuture())->toBeTrue()
            ->and($future->isPast())->toBeFalse();
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('classifies mobile, fixed-line, shared, and toll-free PhoneNumber values', function (): void {
    $bgMobile = PhoneNumber::from('+359888123456');
    $chLandline = PhoneNumber::fromRegion('044 668 18 00', 'CH');
    $usShared = PhoneNumber::from('+16502530000');
    $usTollFree = PhoneNumber::from('+18005550199');

    expect($bgMobile->isMobile())->toBeTrue()
        ->and($bgMobile->isFixedLine())->toBeFalse()
        ->and($bgMobile->rfc3966())->toStartWith('tel:+359-')
        ->and($chLandline->isMobile())->toBeFalse()
        ->and($chLandline->isFixedLine())->toBeTrue()
        ->and($usShared->isMobile())->toBeTrue()
        ->and($usShared->isFixedLine())->toBeTrue()
        ->and($usTollFree->isMobile())->toBeFalse()
        ->and($usTollFree->isFixedLine())->toBeFalse();
});
