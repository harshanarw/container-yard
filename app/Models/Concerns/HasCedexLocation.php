<?php

namespace App\Models\Concerns;

use App\Support\CedexLocation;

/**
 * A survey damage or an estimate, work-order or invoice line: its
 * four-character location (location_cedex), or its face alone written as the
 * whole face (D -> DXXX) on records made before Phase 3.
 *
 * Expects a locationCode() relation (the face, mr_codes type location).
 */
trait HasCedexLocation
{
    public function cedexLocation(): ?string
    {
        return $this->location_cedex ?: CedexLocation::forFace($this->locationCode?->code);
    }

    /** "Right side · bottom half · sections 2-3" */
    public function cedexLocationLabel(): ?string
    {
        return CedexLocation::describe($this->cedexLocation());
    }
}
