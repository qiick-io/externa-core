<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Enums\PermissionEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Concerns\AuthorizesWithPermissionTrait;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → Mail: Externa configures SMTP and the sender through environment
 * variables, so this page is the fleet empty state until a product UI lands.
 */
final class MailSettingsController extends Controller
{
    use AuthorizesWithPermissionTrait;

    public function edit(): Response
    {
        $this->authorizePermission(PermissionEnum::CanManageProjectSettings->value);

        return Inertia::render('settings/mail', [
            'mailer' => (string) config('mail.default'),
            'fromAddress' => (string) config('mail.from.address'),
            'fromName' => (string) config('mail.from.name'),
        ]);
    }
}
