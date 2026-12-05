<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Session rules of COMMON-STANDARD §4 and BR-24. */
final class Sessions
{
    /** Ends every session of a user and rotates the remember token. */
    public static function endAll(User $user): void
    {
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();
    }

    /** After a password or 2FA change: other sessions end, this one gets a new ID. */
    public static function renewAfterCredentialChange(Request $request): void
    {
        $user = $request->user();
        DB::table('sessions')->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete();
        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();
        $request->session()->regenerate();
    }
}
