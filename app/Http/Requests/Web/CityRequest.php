<?php

namespace App\Http\Requests\Web;

use Illuminate\Foundation\Http\FormRequest;

class CityRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        switch ($this->type) {
            case 'delete':
                return [
                    'isDelete' => ['boolean']
                ];
                break;
            case 'status':
                return [
                    'isActive' => ['boolean']
                ];
                break;
            default:
                return [
                    'name' => ['required', 'string'],
                    'oldName' => ['nullable', 'string'],
                    'district' => ['nullable'],
                    'code' => ['required', 'string', 'regex:/^[0-9]+$/'],
                    'zipCode' => ['nullable', 'string', 'regex:/^[0-9]+$/'],
                    'province' => ['required'],
                    'isMunicipalities' => ['boolean'],
                    'isChartered' => ['boolean']
                ];
                break;
        }
    }
}
