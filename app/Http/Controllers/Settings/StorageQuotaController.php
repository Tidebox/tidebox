<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\ServerSettings;
use App\Support\StorageAllocation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * PUT settings/storage/quota: the space given to Tidebox, every account
 * together, in GiB. Admins only (Gate "admin" on the route, again here).
 */
class StorageQuotaController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        Gate::authorize('admin');

        $limits = StorageAllocation::current();
        $gib = StorageAllocation::GIB;

        $data = $request->validate([
            'gb' => array_filter([
                'required',
                'integer',
                'min:'.intdiv($limits['min'], $gib),
                $limits['max'] === null ? null : 'max:'.intdiv($limits['max'], $gib),
            ]),
        ]);

        ServerSettings::save(['storage_quota' => (int) $data['gb'] * $gib]);

        return back();
    }
}
