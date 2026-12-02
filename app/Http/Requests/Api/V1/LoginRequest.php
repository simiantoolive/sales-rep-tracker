<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class LoginRequest extends FormRequest
{
    /**
     * Login is a public action; credentials are checked by the controller.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['sometimes', 'string', 'max:100'],
        ];
    }

    /**
     * The normalised e-mail address used for the lookup and rate-limit key.
     */
    public function normalizedEmail(): string
    {
        return Str::lower(trim($this->string('email')->toString()));
    }

    /**
     * The token name shown in the user's token list.
     */
    public function deviceName(): string
    {
        return $this->string('device_name')->trim()->toString() ?: 'api';
    }
}
