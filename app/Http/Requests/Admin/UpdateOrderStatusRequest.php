<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpdateOrderStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->user_type === 'admin';
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'string', 'in:pending,in progress,delivered,canceled'],
        ];
    }
}