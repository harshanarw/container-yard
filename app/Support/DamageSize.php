<?php

namespace App\Support;

/**
 * How many damages a survey row records and the size of one
 * (docs/estimate-iicl-plan.md, decision 3).
 *
 *   pieces           repeats only                        3 PCS
 *   feet / inches    repeats x size                      2 x 3 LFT = 6 LFT
 *   square feet      repeats x size                      2 x 4 SQFT = 8 SQFT
 *   ... on a survey with "Dimensions required": length and width in feet, and
 *       the size is worked out from them, never typed
 *                                                        2 x 5 SQFT (2.5 x 2 ft) = 10 SQFT
 *
 * `quantity` is the total and what the tariff prices, so a price does not
 * depend on whether dimensions were recorded. The survey page works the same
 * way on screen (surveys/_measure_js); the save works everything out again.
 */
final class DamageSize
{
    /** The WESTIMDT "repeats" field has three digits. */
    public const MAX_REPEATS = 999;

    public const MAX_SIZE = 9999.99;

    /** Feet, for one side of a damage (no container is longer than 53 ft). */
    public const MAX_SIDE = 60;

    /** The total also has to fit damages.quantity. */
    private const MAX_TOTAL = 99999.99;

    /** Length and width are needed only for an area, on a survey that asks for them. */
    public static function needsSides(?string $unit, bool $dimensionsRequired): bool
    {
        return $dimensionsRequired && $unit === MeasureUnit::SQUARE_FEET;
    }

    /**
     * What to store for a submitted row (call after errors() found none).
     *
     * @return array{measure_unit: string, repeats: int, size: ?float, quantity: float, dim_length: ?float, dim_width: ?float, dim_uom: ?string}
     */
    public static function attributes(array $row, bool $dimensionsRequired): array
    {
        $unit    = ($row['measure_unit'] ?? null) ?: MeasureUnit::PIECES;
        $repeats = max(1, (int) ($row['repeats'] ?? 1));
        $sides   = self::needsSides($unit, $dimensionsRequired);
        $length  = $sides ? round((float) ($row['dim_length'] ?? 0), 2) : null;
        $width   = $sides ? round((float) ($row['dim_width'] ?? 0), 2) : null;

        $size = match (true) {
            $unit === MeasureUnit::PIECES => null,
            $sides                        => round($length * $width, 2),
            default                       => round((float) ($row['size'] ?? 0), 2),
        };

        return [
            'measure_unit' => $unit,
            'repeats'      => $repeats,
            'size'         => $size,
            'quantity'     => round($repeats * ($size ?? 1), 2),
            'dim_length'   => $length,
            'dim_width'    => $width,
            'dim_uom'      => $sides ? 'ft' : null,
        ];
    }

    /** @return array<string, string> field => what is wrong with a submitted row */
    public static function errors(array $row, bool $dimensionsRequired): array
    {
        $unit   = ($row['measure_unit'] ?? null) ?: MeasureUnit::PIECES;
        $errors = [];

        $repeats = $row['repeats'] ?? 1;
        if (! is_numeric($repeats) || (float) $repeats < 1 || fmod((float) $repeats, 1.0) !== 0.0 || $repeats > self::MAX_REPEATS) {
            $errors['repeats'] = 'The number of damages must be a whole number from 1 to ' . self::MAX_REPEATS . '.';
        }

        if (self::needsSides($unit, $dimensionsRequired)) {
            foreach (['dim_length' => 'length', 'dim_width' => 'width'] as $field => $name) {
                $side = $row[$field] ?? null;
                if (! is_numeric($side) || round((float) $side, 2) <= 0) {
                    $errors[$field] = "Enter the {$name} in feet: this survey records dimensions.";
                } elseif ((float) $side > self::MAX_SIDE) {
                    $errors[$field] = "The {$name} is in feet and cannot be more than " . self::MAX_SIDE . '.';
                }
            }
            if ($errors === [] && self::attributes($row, true)['size'] <= 0) {
                $errors['dim_length'] = 'That length and width give an area of less than 0.01 sq ft.';
            }
        } elseif ($unit !== MeasureUnit::PIECES) {
            $size = $row['size'] ?? null;
            if (! is_numeric($size) || round((float) $size, 2) <= 0) {
                $errors['size'] = 'Enter the size of one damage (' . MeasureUnit::short($unit) . ').';
            } elseif ((float) $size > self::MAX_SIZE) {
                $errors['size'] = 'The size cannot be more than ' . self::MAX_SIZE . '.';
            } elseif ($error = MeasureUnit::quantityError($unit, $size)) {
                $errors['size'] = $error;
            }
        }

        if ($errors === [] && self::attributes($row, $dimensionsRequired)['quantity'] > self::MAX_TOTAL) {
            $errors['repeats'] = 'The number of damages times their size is too large.';
        }

        return $errors;
    }

    /**
     * A row with the single figure used before sizes ("quantity"), from a page
     * opened before the change: a count for pieces, otherwise the size of one.
     */
    public static function fromQuantity(array $row): array
    {
        $isOld = array_key_exists('quantity', $row)
            && ! array_key_exists('repeats', $row) && ! array_key_exists('size', $row);
        if ($isOld && filled($row['quantity'])) {
            $pieces = (($row['measure_unit'] ?? null) ?: MeasureUnit::PIECES) === MeasureUnit::PIECES;
            $row[$pieces ? 'repeats' : 'size'] = $row['quantity'];
        }
        unset($row['quantity']);

        return $row;
    }

    /** "2 x 5 SQFT (2.5 x 2 ft) = 10 SQFT"; just "5 LFT" when there is one. */
    public static function label($repeats, $size, $quantity, ?string $unit, $length = null, $width = null): string
    {
        if ($size === null || ($unit ?: MeasureUnit::PIECES) === MeasureUnit::PIECES) {
            return MeasureUnit::format($quantity, $unit);
        }

        $n   = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
        $one = MeasureUnit::format($size, $unit)
            . ($length !== null && $width !== null ? " ({$n($length)} × {$n($width)} ft)" : '');

        return (int) $repeats > 1 ? "{$n($repeats)} × {$one} = " . MeasureUnit::format($quantity, $unit) : $one;
    }
}
