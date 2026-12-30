<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

/** The shared confirmation middleware verifies the credential separately from the deletion request. */
class ProfileDeleteRequest extends FormRequest {}
