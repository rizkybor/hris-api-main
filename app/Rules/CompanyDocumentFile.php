<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * File types allowed in Files Company (Unggah File Dokumen). Works like
 * `mimes:` (the type is read from the file's content), plus .json files:
 * their content can read as plain text (e.g. saved with a BOM), so a
 * .json is accepted when its content is JSON or plain text.
 */
class CompanyDocumentFile implements ValidationRule
{
    public const TYPES = ['pdf', 'doc', 'docx', 'xlsx', 'png', 'jpg', 'jpeg'];

    /** For the upload hint / error message. */
    public const LABEL = 'PDF, DOC, DOCX, XLSX, PNG, JPG, JPEG, JSON';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile) {
            return;
        }

        $extension = strtolower($value->getClientOriginalExtension());
        $guessed = $value->guessExtension();

        $ok = $extension === 'json'
            ? in_array($guessed, ['json', 'txt'], true)
            : in_array($guessed, self::TYPES, true);

        if (! $ok) {
            $fail(':attribute harus berupa file: '.self::LABEL.'.');
        }
    }
}
