<?php

namespace App\Http\Requests\Api\V1;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StopReportRequest extends FormRequest
{
    /**
     * Only administrators may view Stop Reports.
     */
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
        ];
    }

    /**
     * Verify that the target route user is a sales representative.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $rep = $this->route('user');

                if (! $rep instanceof User || ! $rep->isRep()) {
                    $validator->errors()->add('user', 'The selected user must be a sales representative.');
                }
            },
        ];
    }
}
