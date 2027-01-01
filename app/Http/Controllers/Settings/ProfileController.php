<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\Users\UpdateOwnProfileAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\User;
use App\Services\Settings\UserNotificationPreferencesService;
use App\Services\Users\UserErasureService;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Manages the authenticated user's profile settings page and updates.
 */
class ProfileController extends Controller
{
    public function __construct(
        private readonly UserNotificationPreferencesService $notificationPreferences,
    ) {}

    /**
     * Render the profile settings form.
     */
    public function edit(Request $request): Response
    {
        $user = $request->user();
        abort_if($user === null, 403);

        return Inertia::render('settings/profile', [
            'isEmailVerificationPending' => $user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail(),
            'status' => $request->session()->get('status'),
            'notificationSounds' => $this->notificationPreferences->shared($user),
            'timezones' => timezone_identifiers_list(),
        ]);
    }

    /**
     * Persist profile changes and reset email verification when the address changes.
     *
     * Side effects: mirrors a changed locale into the `locale` cookie (same as LocaleController).
     */
    public function update(ProfileUpdateRequest $request, UpdateOwnProfileAction $updateOwnProfile): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $localeChanged = $updateOwnProfile->execute($user, $request->validated());
        $locale = $user->locale;

        $redirect = to_route('profile.edit');

        if ($localeChanged && is_string($locale) && $locale !== '') {
            return $redirect->cookie('locale', $locale, 60 * 24 * 365);
        }

        return $redirect;
    }

    /**
     * Delete the account after password confirmation and invalidate the session.
     */
    public function destroy(ProfileDeleteRequest $request, UserErasureService $erasure): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $erasure->erase($user);
        Auth::guard('web')->logoutCurrentDevice();

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();

        return redirect('/');
    }
}
