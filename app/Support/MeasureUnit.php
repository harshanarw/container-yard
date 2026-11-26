<?php

namespace App\Support;

/**
 * How an M&R damage is measured, chosen on the survey; the figure is the
 * quantity. The same codes are the tariff units (mr_tariff_items.unit_type,
 * mr_tariff_rules.unit_type), so a quantity is priced in the unit it was
 * measured in.
 *
 *   nos     Pieces           whole numbers (replace a hinge: 2)
 *   lft     Linear feet      decimals (1.3, 2.4)
 *   inches  Inches           whole or half inches (3, 4.5)
 *   sqft    Square feet      decimals
 *
 * `lift` is a tariff-only unit (a crane lift) and counts like pieces.
 */
final class MeasureUnit
{
    public const PIECES = 'nos';
    public const LINEAR_FEET = 'lft';
    public const INCHES = 'inches';
    public const SQUARE_FEET = 'sqft';

    /** Survey choices, in order. Pieces is the default. */
    public const CHOICES = [
        self::PIECES      => 'Pieces',
        self::LINEAR_FEET => 'Linear ft',
        self::INCHES      => 'Inches',
        self::SQUARE_FEET => 'Sq ft',
    ];

    /** Short labels beside a quantity. */
    public const SHORT = [
        self::PIECES      => 'PCS',
        self::LINEAR_FEET => 'LFT',
        self::INCHES      => 'IN',
        self::SQUARE_FEET => 'SQFT',
        'lift'            => 'LIFT',
    ];

    /** Tariff units (survey choices plus lift). */
    public const TARIFF_UNITS = [
        self::PIECES      => 'Pieces (NOS)',
        self::LINEAR_FEET => 'Linear ft (LFT)',
        self::INCHES      => 'Inches (IN)',
        self::SQUARE_FEET => 'Sq ft (SQFT)',
        'lift'            => 'Lift',
    ];

    public static function codes(): array
    {
        return array_keys(self::CHOICES);
    }

    public static function short(?string $unit): string
    {
        return self::SHORT[$unit ?: self::PIECES] ?? strtoupper((string) $unit);
    }

    /** A quantity with its unit, trailing zeros dropped: "2.4 LFT", "3 PCS". */
    public static function format($qty, ?string $unit): string
    {
        if ($qty === null || $qty === '') {
            return '-';
        }
        $n = rtrim(rtrim(number_format((float) $qty, 2, '.', ','), '0'), '.');

        return $n . ' ' . self::short($unit);
    }

    /** The input step for a unit: whole pieces, half inches, hundredths otherwise. */
    public static function step(?string $unit): string
    {
        return match ($unit ?: self::PIECES) {
            self::PIECES => '1',
            self::INCHES => '0.5',
            default      => '0.01',
        };
    }

    /** Why this quantity cannot be used for this unit, or null when it can. */
    public static function quantityError(?string $unit, $qty): ?string
    {
        $q = (float) $qty;
        if ($q <= 0) {
            return 'The quantity must be more than zero.';
        }

        return match ($unit ?: self::PIECES) {
            self::PIECES => fmod($q, 1.0) !== 0.0 ? 'Pieces are counted in whole numbers.' : null,
            self::INCHES => fmod($q * 2, 1.0) !== 0.0 ? 'Inches are entered in whole or half inches (e.g. 3 or 4.5).' : null,
            default      => null,
        };
    }

    /**
     * A quantity measured in $from, expressed in $to; null when the two
     * cannot be converted (e.g. linear feet to square feet). Pieces and lifts
     * count alike; linear feet and inches convert by 12.
     */
    public static function convert(float $qty, ?string $from, ?string $to): ?float
    {
        $from = self::normalise($from);
        $to   = self::normalise($to);

        if ($from === $to) {
            return $qty;
        }
        if ($from === self::LINEAR_FEET && $to === self::INCHES) {
            return round($qty * 12, 4);
        }
        if ($from === self::INCHES && $to === self::LINEAR_FEET) {
            return round($qty / 12, 4);
        }

        return null;
    }

    private static function normalise(?string $unit): string
    {
        $unit = $unit ?: self::PIECES;

        return $unit === 'lift' ? self::PIECES : $unit;
    }
}
