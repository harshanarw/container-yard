<?php

namespace App\Support;

use App\Models\CompanySetting;

/**
 * The yard's M&R choices (Settings -> M&R Settings, company_settings.mr_*).
 * Read them here, not from CompanySetting directly, so each choice has one
 * meaning across the screens.
 */
final class MrSettings
{
    /**
     * Whether damage severity is used: on the survey's damage rows, Pull From
     * Rules, the survey view and PDF, and the estimate. Off: new damages are
     * saved without a severity. The assessment rules keep theirs either way.
     */
    public static function showSeverity(): bool
    {
        return (bool) (CompanySetting::current()->mr_show_severity ?? true);
    }

    /**
     * The default of a new survey's "Dimensions required?". Each survey keeps
     * its own choice (surveys.dimensions_required), so read that for a saved
     * survey, never this.
     */
    public static function dimensionsRequiredByDefault(): bool
    {
        return (bool) (CompanySetting::current()->mr_dimensions_required ?? false);
    }
}
