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

        // setting => what the audit log says for [on, off]
        $choices = [
            'mr_show_severity'       => ['damage severity shown', 'damage severity hidden'],
            'mr_dimensions_required' => ['dimensions required by default', 'dimensions not required by default'],
        ];

        $old = $new = $said = [];
        foreach ($choices as $key => [$on, $off]) {
            $old[$key] = (bool) $settings->{$key};
            // A setting the request does not carry keeps its value.
            $new[$key] = $request->has($key) ? $request->boolean($key) : $old[$key];
            if ($old[$key] !== $new[$key]) {
                $said[] = $new[$key] ? $on : $off;
            }
        }

        $settings->update($new);
        CompanySetting::flushCache();

        if ($said) {
            AuditService::log(
                event: 'updated',
                module: 'settings',
                description: 'M&R Settings: ' . implode(', ', $said) . '.',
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
