<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CompanyAboutUpdateRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'npwp' => ['nullable', 'string', 'max:25'],
            'kbli' => ['nullable', 'array', 'max:50'],
            'kbli.*.code_2020' => ['nullable', 'string', 'regex:/^\d{1,10}$/'],
            'kbli.*.title_2020' => ['nullable', 'string', 'max:255'],
            'kbli.*.code_2025' => ['nullable', 'string', 'regex:/^\d{1,10}$/'],
            'kbli.*.title_2025' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'vision' => ['nullable', 'string'],
            'mission' => ['nullable', 'array'],
            'mission.*' => ['string'],
            'branches' => ['nullable', 'array'],
            'branches.*' => ['nullable', 'string'],
            'address' => ['nullable', 'string'],
            'email' => ['nullable', 'email'],
            'phone' => ['nullable', 'string'],
            'established_date' => ['nullable', 'date'],
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'Company Name',
            'legal_name' => 'Legal Name',
            'npwp' => 'NPWP',
            'kbli' => 'KBLI',
            'kbli.*.code_2020' => 'Kode KBLI 2020',
            'kbli.*.code_2025' => 'Kode KBLI 2025',
            'description' => 'Description',
            'vision' => 'Vision',
            'mission' => 'Mission',
            'branches' => 'Branches',
            'branches.*' => 'Branch',
            'address' => 'Address',
            'email' => 'Email',
            'phone' => 'Phone',
            'established_date' => 'Established Date',
        ];
    }
}
