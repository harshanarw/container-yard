<?php

namespace App\Http\Controllers;

use App\Models\CompanySetting;
use App\Services\AuditService;
use Illuminate\Http\Request;

/**
 * Settings -> M&R Settings: the yard's M&R choices (App\Support\MrSettings).
 * Admin and System Administrator always; other roles with settings.mr.view /
 * settings.mr.edit.
 */
class MrSettingController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($this->may($request, 'view'), 403);

        return view('settings.mr.index', [
            'settings' => CompanySetting::current(),
            'canEdit'  => $this->may($request, 'edit'),
        ]);
    }

    public function update(Request $request)
    {
        abort_unless($this->may($request, 'edit'), 403);

        $settings = CompanySetting::current();
        $old = ['mr_show_severity' => (bool) $settings->mr_show_severity];
        $new = ['mr_show_severity' => $request->boolean('mr_show_severity')];

        $settings->update($new);
        CompanySetting::flushCache();

        if ($old !== $new) {
            AuditService::log(
                event: 'updated',
                module: 'settings',
                description: 'M&R Settings: damage severity ' . ($new['mr_show_severity'] ? 'shown' : 'hidden') . '.',
                subject: $settings,
                properties: ['old' => $old, 'new' => $new],
            );
        }

        return back()->with('success', 'M&R settings saved.');
    }

    private function may(Request $request, string $action): bool
    {
        $u = $request->user();

        // Asked of the user's permissions directly: the gate's ability list is
        // cached for an hour, so a fresh grant would not count yet.
        return $u && ($u->isSuperUser() || $u->hasPermissionTo('settings.mr.' . $action));
    }
}
