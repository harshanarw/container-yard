<?php

namespace App\Support;

/**
 * The ISO / CEDEX 9897 four-character damage location (IICL "Overview of ISO
 * Location Codes", 5 Apr 2026; docs/mr-cedex-plan.md, Phase 3).
 *
 *  1. face:    R right side, L left side, T roof, B floor, F front end,
 *              D door end, U understructure, I interior, E exterior, X whole.
 *  2. row:     sides and ends: H high, T top half, B bottom half, G ground,
 *              X all; roof / floor / understructure: R right half, L left
 *              half, X both.
 *  3.+4. sections: along the length, counted from the door end: 1-5 on a
 *              20', 1-9 and 0 (= 10) on a 40' / 45'. The ends count four
 *              positions across the width. Two figures are a range (RB23,
 *              BR80 = 8 to 10), one figure and N a single section (RT2N),
 *              XX the full length.
 *  Interior and exterior take no rows or sections: IXXX, EXXX. The whole
 *  container is XXXX.
 *
 * The face is also the location master code (mr_codes type location), so a
 * location's first letter gives the record's location_code_id.
 *
 * The face alone (one letter, e.g. R) is also accepted, for a surveyor who
 * does not detail the row and sections: it is saved as the face only
 * (location_code_id, no location_cedex) and reads as the whole face (RXXX).
 */
final class CedexLocation
{
    public const FACES = [
        'R' => 'Right side',
        'L' => 'Left side',
        'F' => 'Front end',
        'D' => 'Door end',
        'T' => 'Roof',
        'B' => 'Floor',
        'U' => 'Understructure',
        'I' => 'Interior',
        'E' => 'Exterior',
        'X' => 'Whole container',
    ];

    /** Rows of the sides and ends (vertical position). */
    public const SIDE_ROWS = ['H' => 'high', 'T' => 'top half', 'B' => 'bottom half', 'G' => 'ground', 'X' => 'all rows'];

    /** Rows of the roof, floor and understructure (across the width). */
    public const PLAN_ROWS = ['R' => 'right half', 'L' => 'left half', 'X' => 'both halves'];

    /** Faces whose sections run across the width: four positions. */
    private const ENDS = ['F', 'D'];

    /** Faces with neither rows nor sections. */
    private const WHOLE = ['I', 'E', 'X'];

    public static function normalise(?string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', (string) $code));
    }

    /** @return array<string, string> the rows a face allows */
    public static function rowsFor(string $face): array
    {
        return match (true) {
            in_array($face, ['L', 'R', 'F', 'D'], true) => self::SIDE_ROWS,
            in_array($face, ['T', 'B', 'U'], true)      => self::PLAN_ROWS,
            default                                    => ['X' => 'whole'],
        };
    }

    /**
     * How many sections a face has on this box: 4 across an end; 5 along a
     * 20'; 10 along anything longer, or when the length is not known.
     */
    public static function sectionsFor(string $face, ?string $size = null): int
    {
        if (in_array($face, self::ENDS, true)) {
            return 4;
        }
        if (in_array($face, self::WHOLE, true)) {
            return 0;
        }

        return self::lengthFeet($size) === 20 ? 5 : 10;
    }

    /** Why the code is not a valid location for this box, or null. */
    public static function error(?string $code, ?string $size = null): ?string
    {
        $c = self::normalise($code);
        if (strlen($c) === 1) {
            return isset(self::FACES[$c]) ? null
                : "\"{$c}\" is not a face. Use one of " . implode(' ', array_keys(self::FACES)) . '.';
        }
        if (strlen($c) !== 4) {
            return 'A location is the face alone (e.g. R) or four characters: face, row and two for the section (e.g. RB23, DH2N, IXXX).';
        }
        [$face, $row, $s1, $s2] = str_split($c);

        if (! isset(self::FACES[$face])) {
            return "\"{$face}\" is not a face. Use one of " . implode(' ', array_keys(self::FACES)) . '.';
        }
        if (in_array($face, self::WHOLE, true)) {
            return $c === $face . 'XXX' ? null : self::FACES[$face] . " has no rows or sections: write {$face}XXX.";
        }
        if (! isset(self::rowsFor($face)[$row])) {
            return "Row \"{$row}\" does not apply to the " . strtolower(self::FACES[$face]) . '. Use one of '
                . implode(' ', array_keys(self::rowsFor($face))) . '.';
        }
        if ($s1 . $s2 === 'XX') {
            return null;
        }

        $max = self::sectionsFor($face, $size);
        $from = self::section($s1);
        if ($from === null || $from > $max) {
            return self::sectionError($face, $max, $size);
        }
        if ($s2 === 'N') {
            return null;
        }
        $to = self::section($s2);
        if ($to === null || $to > $max) {
            return self::sectionError($face, $max, $size);
        }
        if ($to < $from) {
            return "Sections run from the door end: write the lower first ({$s2}{$s1}, not {$s1}{$s2}).";
        }

        return null;
    }

    public static function isValid(?string $code, ?string $size = null): bool
    {
        return self::error($code, $size) === null;
    }

    /** The face letter (the location master code), or null. */
    public static function face(?string $code): ?string
    {
        $f = substr(self::normalise($code), 0, 1);

        return isset(self::FACES[$f]) ? $f : null;
    }

    /** Only the face was given (one letter). */
    public static function isFaceOnly(?string $code): bool
    {
        $c = self::normalise($code);

        return strlen($c) === 1 && isset(self::FACES[$c]);
    }

    /** A face on its own, as a full location: D -> DXXX. */
    public static function forFace(?string $face): ?string
    {
        $face = self::face($face);

        return $face ? $face . 'XXX' : null;
    }

    /** Plain words: "Right side · bottom half · sections 2-3". */
    public static function describe(?string $code): ?string
    {
        $c = self::normalise($code);
        if (strlen($c) !== 4 || ! isset(self::FACES[$c[0]])) {
            return null;
        }
        $face = $c[0];
        if (in_array($face, self::WHOLE, true)) {
            return self::FACES[$face];
        }
        $parts = [self::FACES[$face]];
        $parts[] = self::rowsFor($face)[$c[1]] ?? $c[1];

        $word = in_array($face, self::ENDS, true) ? 'position' : 'section';
        $sec  = substr($c, 2);
        if ($sec === 'XX') {
            $parts[] = in_array($face, self::ENDS, true) ? 'full width' : 'full length';
        } elseif ($c[3] === 'N') {
            $parts[] = $word . ' ' . (self::section($c[2]) ?? $c[2]);
        } else {
            $from = self::section($c[2]);
            $to   = self::section($c[3]);
            $parts[] = $from === $to ? "{$word} {$from}" : "{$word}s {$from}-{$to}";
        }

        return implode(' · ', $parts);
    }

    private static function section(string $ch): ?int
    {
        if ($ch === '0') {
            return 10;
        }

        return ctype_digit($ch) ? (int) $ch : null;
    }

    private static function sectionError(string $face, int $max, ?string $size): string
    {
        if (in_array($face, self::ENDS, true)) {
            return 'An end has four positions across its width: 1 to 4, N after a single one, or XX.';
        }

        return 'A ' . (self::lengthFeet($size) === 20 ? "20' box has sections 1 to 5" : "40' box has sections 1 to 9 and 0 (= 10)")
            . ', counted from the door end: two figures for a range, a figure and N for one section, or XX.';
    }

    private static function lengthFeet(?string $size): ?int
    {
        return preg_match('/^(\d{2})/', (string) $size, $m) ? (int) $m[1] : null;
    }
}
