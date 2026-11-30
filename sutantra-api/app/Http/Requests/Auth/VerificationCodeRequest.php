<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Step 1 of the two-step login flow: the "Get Verification Code" request.
 *
 * Only the identifier (registered email OR phone) is validated here. Code
 * generation, storage and WhatsApp delivery are performed by the shared
 * AuthController endpoint after this request passes validation.
 */
class VerificationCodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'identifier' => ['required', 'string', 'max:191'],
        ];
    }
}
