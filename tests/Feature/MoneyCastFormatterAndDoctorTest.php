<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Nvl\Primitives\Casts\DateTimeCast;
use Nvl\Primitives\Casts\MoneyCast;
use Nvl\Primitives\Contracts\HasRecordCurrency;
use Nvl\Primitives\Exceptions\InvalidPrimitive;
use Nvl\Primitives\Services\MoneyFormatter;
use Nvl\Primitives\Services\MoneyPresenter;
use Nvl\Primitives\Services\PrimitivesDoctor;
use Nvl\Primitives\ValueObjects\DateTimeValue;
use Nvl\Primitives\ValueObjects\Money;
use Nvl\Primitives\ValueObjects\PresentationOptions;
use Nvl\Support\Doctor\DoctorRegistry;

it('builds readable MoneyCast factory strings and auto-resolves _minor twin columns', function (): void {
    expect(MoneyCast::json())->toBe(MoneyCast::class.':json')
        ->and(MoneyCast::json('eur'))->toBe(MoneyCast::class.':json,EUR')
        ->and(MoneyCast::minor())->toBe(MoneyCast::class.':minor,record')
        ->and(MoneyCast::minor('eur'))->toBe(MoneyCast::class.':minor,EUR')
        ->and(MoneyCast::decimal())->toBe(MoneyCast::class.':decimal,record')
        ->and(MoneyCast::decimal('usd'))->toBe(MoneyCast::class.':decimal,USD')
        ->and(MoneyCast::dual())->toBe(MoneyCast::class.':decimal,record,,,strict,_minor')
        ->and(MoneyCast::dual('eur'))->toBe(MoneyCast::class.':decimal,EUR,,,strict,_minor')
        ->and(MoneyCast::dual('record', 'custom_minor', 'total_price', strict: true))
        ->toBe(MoneyCast::class.':decimal,record,custom_minor,total_price,strict')
        ->and(MoneyCast::dual('record', strict: false))
        ->toBe(MoneyCast::class.':decimal,record,,,,_minor')
        ->and(fn () => MoneyCast::minor('INVALID'))->toThrow(InvalidPrimitive::class)
        ->and(fn () => MoneyCast::dual('EUR', minorSuffix: 'bad-suffix'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => MoneyCast::dual('EUR', 'price', 'price'))->toThrow(InvalidArgumentException::class);

    $model = new class extends Model implements HasRecordCurrency
    {
        public function getRecordCurrency(): string
        {
            return 'EUR';
        }

        protected function casts(): array
        {
            return [
                'total_price' => MoneyCast::dual(),
                'subtotal' => MoneyCast::dual('record', strict: false, minorSuffix: '_cents'),
                'fee' => MoneyCast::minor('EUR'),
                'estimate' => MoneyCast::decimal('EUR'),
                'payload' => MoneyCast::json('EUR'),
            ];
        }
    };

    $model->total_price = Money::of('49.95', 'EUR');
    $model->subtotal = Money::of('10.00', 'EUR');
    $model->fee = Money::minor(250, 'EUR');
    $model->estimate = Money::of('5.00', 'EUR');
    $model->payload = Money::of('1.23', 'EUR');

    expect($model->getAttributes())->toBe([
        'total_price_minor' => '4995',
        'total_price' => '49.95',
        'subtotal_cents' => '1000',
        'subtotal' => '10.00',
        'fee' => '250',
        'estimate' => '5.00',
        'payload' => '{"minor":"123","currency":"EUR"}',
    ])->and($model->total_price?->minorInt())->toBe(4995)
        ->and($model->subtotal?->minorInt())->toBe(1000)
        ->and($model->fee?->minorInt())->toBe(250)
        ->and($model->estimate?->amount())->toBe('5.00')
        ->and($model->payload?->amount())->toBe('1.23');

    // Strict minor authority still refuses reading total_price when total_price_minor is missing
    $partial = clone $model;
    $partial->setRawAttributes(['total_price' => '49.95']);

    expect(fn () => $partial->total_price)
        ->toThrow(InvalidArgumentException::class, 'total_price_minor');

    // Clearing a dual-cast attribute clears both columns
    $model->total_price = null;

    expect($model->getAttributes()['total_price'])->toBeNull()
        ->and($model->getAttributes()['total_price_minor'])->toBeNull()
        ->and($model->total_price)->toBeNull();
});

it('supports minorSuffix through Money::castUsing as well', function (): void {
    $model = (new class extends Model {})->mergeCasts([
        'amount' => Money::class.':decimal,EUR,,,strict,_minor',
    ]);

    $model->amount = Money::of('15.00', 'EUR');

    expect($model->getAttributes())->toBe([
        'amount_minor' => '1500',
        'amount' => '15.00',
    ])->and($model->amount?->minorInt())->toBe(1500);
});

it('builds DateTimeCast bound to the configured application timezone', function (): void {
    config()->set('app.timezone', 'Europe/Sofia');

    $castString = DateTimeCast::appTimezone();
    expect($castString)->toBe(DateTimeCast::class.':timestamp,Europe/Sofia,value')
        ->and(DateTimeCast::appTimezone('timestamptz', 'carbon'))
        ->toBe(DateTimeCast::class.':timestamptz,Europe/Sofia,carbon');

    $model = (new class extends Model {})->mergeCasts([
        'scheduled_at' => $castString,
    ]);
    $model->setRawAttributes(['scheduled_at' => '2026-12-13 18:00:00'], true);

    expect($model->scheduled_at)->toBeInstanceOf(DateTimeValue::class)
        ->and($model->scheduled_at->storageValue())->toBe('2026-12-13T16:00:00.000000Z');
});

it('uses runtime app locale before fallback config and supports trimZeroDecimals in MoneyFormatter and MoneyPresenter', function (): void {
    $formatter = app(MoneyFormatter::class);
    $presenter = app(MoneyPresenter::class);
    $whole = Money::of('50.00', 'EUR');
    $fractional = Money::of('50.50', 'EUR');
    $hugeWhole = Money::minor('50000000000000000', 'EUR');
    $hugeFractional = Money::minor('50000000000000050', 'EUR');

    // Plain fallback (triggered by >15-digit minor amounts even when ext-intl is loaded)
    expect($formatter->format($hugeWhole, 'en', trimZeroDecimals: true))->toBe('500000000000000 EUR')
        ->and($formatter->format($hugeWhole, 'en', trimZeroDecimals: false))->toBe('500000000000000.00 EUR')
        ->and($formatter->format($hugeFractional, 'en', trimZeroDecimals: true))->toBe('500000000000000.50 EUR');

    if (extension_loaded('intl')) {
        app()->setLocale('de-DE');
        $deFormatted = $formatter->format($fractional);

        app()->setLocale('en');
        $enFormatted = $formatter->format($fractional);

        expect($deFormatted)->toContain('50,50')
            ->and($enFormatted)->toContain('50.50')
            ->and($formatter->format($whole, 'en', trimZeroDecimals: true))->not->toContain('.00')
            ->and($formatter->format($whole, 'en', trimZeroDecimals: false))->toContain('.00')
            ->and($formatter->format($fractional, 'en', trimZeroDecimals: true))->toContain('50.50');

        $presented = $presenter->present(
            $whole,
            new PresentationOptions(locale: 'en', pair: Money::of('10.00', 'USD'), trimZeroDecimals: true),
        );

        expect($presented['formatted'])->not->toContain('.00')
            ->and($presented['pair']['formatted'])->not->toContain('.00');
    }
});

it('reports healthy primitives diagnostics via nvl:primitives:doctor and umbrella nvl:doctor', function (): void {
    $exitCode = Artisan::call('nvl:primitives:doctor', ['--json' => true, '--strict' => true]);
    $payload = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $keys = array_column($payload['checks'], 'key');

    expect($keys)->toContain(
        'dependencies.brick_money',
        'extensions.intl',
        'optional.libphonenumber',
        'optional.symfony_intl',
        'optional.iban_validation',
        'config.default_locale',
        'config.default_region',
        'config.default_currency',
        'config.exchange_rates',
        'bindings.exchange_rate_provider',
        'bindings.record_currency_resolver',
    );

    if (extension_loaded('intl')) {
        expect($exitCode)->toBe(Command::SUCCESS)
            ->and($payload['healthy'])->toBeTrue();
    }

    $textExitCode = Artisan::call('nvl:primitives:doctor');
    expect($textExitCode)->toBe(Command::SUCCESS)
        ->and(Artisan::output())->toContain('dependencies.brick_money');

    $invalidExitCode = Artisan::call('nvl:primitives:doctor', ['--format' => 'yaml']);
    expect($invalidExitCode)->toBe(Command::INVALID);

    // Umbrella nvl:doctor includes nvl/primitives via PackageDoctorContributor
    $umbrella = app(DoctorRegistry::class)->inspect(strict: false);
    $packages = array_unique(array_column($umbrella['checks'], 'package'));
    expect($packages)->toContain('nvl/primitives');
});

it('flags invalid configuration in PrimitivesDoctor', function (): void {
    config()->set('nvl-primitives.money.default_locale', 'not-a-valid-locale');
    config()->set('nvl-primitives.phone.default_region', 'ZZ');
    config()->set('nvl-primitives.money.default_currency', 'FAKE');
    config()->set('nvl-primitives.exchange_rates.rates', ['BAD_PAIR' => '1.0']);
    config()->set('nvl-primitives.exchange_rates.implementation', stdClass::class);

    $checks = collect(app(PrimitivesDoctor::class)->inspect())->keyBy('key');

    expect($checks->get('config.default_locale')['passed'])->toBeFalse()
        ->and($checks->get('config.default_region')['passed'])->toBeFalse()
        ->and($checks->get('config.default_currency')['passed'])->toBeFalse()
        ->and($checks->get('config.exchange_rates')['passed'])->toBeFalse()
        ->and($checks->get('bindings.exchange_rate_provider')['passed'])->toBeFalse();

    $exitCode = Artisan::call('nvl:primitives:doctor', ['--json' => true]);
    $payload = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(Command::FAILURE)
        ->and($payload['healthy'])->toBeFalse();
});
