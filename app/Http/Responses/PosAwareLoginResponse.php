<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Models\User;
use App\Modules\Platform\Support\AuthenticatedLanding;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;

final class PosAwareLoginResponse implements LoginResponseContract
{
    public function toResponse($request)
    {
        if ($request->wantsJson()) {
            return response()->json(['two_factor' => false]);
        }

        $user = $request->user();
        if (! $user instanceof User) {
            return redirect('/login');
        }

        $landing = app(AuthenticatedLanding::class);
        $destination = $landing->destination($user);
        // A saved admin URL must not override POS, setup or incomplete-account navigation.
        if ($destination !== route('dashboard')) {
            $request->session()->forget('url.intended');

            return redirect()->to($destination);
        }

        return redirect()->intended($destination);
    }
}
