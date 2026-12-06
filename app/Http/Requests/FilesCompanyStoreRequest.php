<?php

namespace App\Http\Requests;

use App\Rules\CompanyDocumentFile;
use Illuminate\Foundation\Http\FormRequest;

class FilesCompanyStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * RULE VALIDASI INPUT USER
     */
    public function rules(): array
    {
        return [
            'document_path' => ['required', 'file', new CompanyDocumentFile, 'max:10240'],
            'document_name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ];
    }

    /**
     * NAMA FIELD UNTUK PESAN ERROR
     */
    public function attributes(): array
    {
        return [
            'document_path' => 'File Dokumen',
            'document_name' => 'Nama Dokumen',
            'description' => 'Deskripsi',
        ];
    }
}
