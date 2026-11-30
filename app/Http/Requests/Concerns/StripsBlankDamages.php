<?php

namespace App\Http\Requests\Concerns;

use App\Models\MrCode;
use App\Support\CedexLocation;
use App\Support\DamageSize;
use Illuminate\Validation\Validator;

trait StripsBlankDamages
{
    /**
     * Drop stray blank damage rows before validation. The survey form always
     * renders a default first row; on a washing-only (or otherwise damage-free)
     * survey that row is submitted empty and would otherwise persist as a blank
     * damage. A row counts as real if it carries any MR code or a description —
     * severity/quantity alone (which have defaults) don't make it meaningful.
     *
     * Each row's four-character location (location_cedex, e.g. RB23) is tidied
     * and its face becomes location_code_id (docs/mr-cedex-plan.md, Phase 3).
     * The face alone (one letter) is allowed and stored as the face only.
     */
    protected function stripBlankDamages(): void
    {
        if (! is_array($this->damages)) {
            return;
        }

        $faces = null;
        $rows  = [];
        foreach ($this->damages as $d) {
            if (! is_array($d)) {
                continue;
            }
            $d = DamageSize::fromQuantity($d);
            if (filled($d['location_cedex'] ?? null)) {
                $d['location_cedex'] = CedexLocation::normalise($d['location_cedex']);
                $faces ??= MrCode::ofType('location')->pluck('id', 'code');
                $d['location_code_id'] = $faces[CedexLocation::face($d['location_cedex'])] ?? null;
                // The face alone (R): saved as the face only, read as RXXX.
                if (CedexLocation::isFaceOnly($d['location_cedex'])) {
                    $d['location_cedex'] = null;
                }
            } else {
                $d['location_cedex'] = null;
            }
            if (! empty($d['location_code_id'])
                || ! empty($d['component_code_id'])
                || ! empty($d['damage_code_id'])
                || ! empty($d['repair_code_id'])
                || ! empty($d['responsibility_code_id'])
                || filled($d['description'] ?? null)) {
                $rows[] = $d;
            }
        }

        $this->merge(['damages' => $rows]);
    }

    /** Each row's number of damages and size (App\Support\DamageSize). */
    protected function checkDamageSizes(Validator $validator, bool $dimensionsRequired): void
    {
        foreach (array_values((array) $this->input('damages', [])) as $i => $row) {
            foreach (DamageSize::errors((array) $row, $dimensionsRequired) as $field => $message) {
                $validator->errors()->add("damages.{$i}.{$field}", 'Damage ' . ($i + 1) . ': ' . $message);
            }
        }
    }

    /** The rule for damages.*.location_cedex on a box of this size ('20', '40', '45'). */
    protected function locationRule(?string $size): array
    {
        return ['nullable', 'string', function (string $attribute, $value, \Closure $fail) use ($size) {
            if ($error = CedexLocation::error($value, $size)) {
                $fail($value . ': ' . $error);
            }
        }];
    }
}
