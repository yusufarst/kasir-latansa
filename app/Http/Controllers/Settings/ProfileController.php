<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Support\OptimisticLock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** SCR-ACCOUNT profile (ACC-PROFILE): the name only; username and role are set by an Owner. */
class ProfileController extends Controller
{
    public function edit(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('settings/profile', [
            'profile' => [
                'name' => $user->name,
                'username' => $user->username,
                'roleLabel' => $user->roleEnum()->label(),
                'version' => $user->version,
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', 'regex:/\S/'],
            'version' => ['required', 'integer', 'min:0'],
        ]);

        DB::transaction(function () use ($request, $data): void {
            $user = OptimisticLock::check($request->user(), (int) $data['version']);
            $user->forceFill(['name' => trim($data['name']), 'updated_by' => $user->id])->save();
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Profil disimpan.']);

        return back();
    }
}
