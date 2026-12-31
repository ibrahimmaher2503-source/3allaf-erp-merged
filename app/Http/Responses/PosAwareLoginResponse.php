<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Models\User;
use App\Modules\Platform\Support\ApplicationNavigation;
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

        // Scoped users may have arrived from a page outside their current role.
        $intended = $request->session()->get('url.intended');
        if ($intended && ! $user->hasGlobalApplicationAccess()) {
            $links = collect(app(ApplicationNavigation::class)->for($user, app()->getLocale()))
                ->pluck('items')->flatten(1);
            if (! $links->contains(fn ($item) => ! empty($item['route']) && ($item['url'] ?? null) === $intended)) {
                $request->session()->forget('url.intended');
            }
        }

        return redirect()->intended($destination);
    }
}
