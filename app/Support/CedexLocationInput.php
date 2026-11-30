<?php

namespace App\Support;

use App\Models\MrCode;

/**
 * Submitted rows' locations, as they are stored on survey damages and
 * estimate lines: tidied, with the face in location_code_id. The face alone
 * (R) is kept as the face only (location_cedex null), and reads as RXXX.
 */
final class CedexLocationInput
{
    /**
     * @param  list<array>  $rows
     * @return list<array>
     */
    public static function tidy(array $rows): array
    {
        $faces = null;

        return array_map(function (array $row) use (&$faces) {
            $location = CedexLocation::normalise($row['location_cedex'] ?? null);
            if ($location === '') {
                return ['location_cedex' => null] + $row;
            }
            $faces ??= MrCode::ofType('location')->pluck('id', 'code');

            return [
                'location_code_id' => $faces[CedexLocation::face($location)] ?? null,
                'location_cedex'   => CedexLocation::isFaceOnly($location) ? null : $location,
            ] + $row;
        }, $rows);
    }
}
