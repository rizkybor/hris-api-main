<?php

namespace App\DTOs;

use App\Models\CompanyAbout;

class CompanyAboutDto
{
    public function __construct(
        public readonly ?string $name = null,
        public readonly ?string $legal_name = null,
        public readonly ?string $npwp = null,
        public readonly ?string $description = null,
        public readonly ?string $vision = null,
        public readonly ?array $mission = [],
        public readonly ?string $established_date = null,
        public readonly ?array $branches = [],
        public readonly ?string $address = null,
        public readonly ?string $email = null,
        public readonly ?string $phone = null,
        public readonly ?array $kbli = null,
    ) {}

    /**
     * KBLI rows ({code_2020, title_2020, code_2025, title_2025}), trimmed,
     * with fully empty rows dropped; null when none are left.
     */
    public static function cleanKbli(?array $rows): ?array
    {
        $fields = ['code_2020', 'title_2020', 'code_2025', 'title_2025'];
        $clean = collect($rows ?? [])
            ->map(fn ($row) => collect($fields)->mapWithKeys(fn ($field) => [$field => filled($row[$field] ?? null) ? trim((string) $row[$field]) : null])->all())
            ->filter(fn ($row) => collect($row)->filter()->isNotEmpty())
            ->values()
            ->all();

        return $clean ?: null;
    }

    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'legal_name' => $this->legal_name,
            'npwp' => $this->npwp,
            'description' => $this->description,
            'vision' => $this->vision,
            // CompanyAbout casts 'mission'/'branches' as 'array' -- Eloquent
            // already handles the JSON encode/decode on save/read. Encoding
            // here too double-encoded the value (a JSON string got encoded
            // again into a JSON-string-of-a-string), corrupting every save.
            'mission' => $this->mission ?: null,
            'established_date' => $this->established_date,
            'branches' => $this->branches ?: null,
            'address' => $this->address,
            'email' => $this->email,
            'phone' => $this->phone,
            'kbli' => $this->kbli,
        ];
    }

    public static function fromArray(array $data): self
    {
        return new self(
            name: $data['name'] ?? null,
            legal_name: $data['legal_name'] ?? null,
            npwp: $data['npwp'] ?? null,
            description: $data['description'] ?? null,
            vision: $data['vision'] ?? null,
            mission: isset($data['mission']) ? (array) $data['mission'] : null,
            established_date: $data['established_date'] ?? null,
            branches: isset($data['branches']) ? (array) $data['branches'] : null,
            address: $data['address'] ?? null,
            email: $data['email'] ?? null,
            phone: $data['phone'] ?? null,
            kbli: self::cleanKbli($data['kbli'] ?? null),
        );
    }

    public static function fromArrayForUpdate(array $data, CompanyAbout $existing): self
    {
        return new self(
            name: $data['name'] ?? $existing->name,
            legal_name: $data['legal_name'] ?? $existing->legal_name,
            npwp: $data['npwp'] ?? $existing->npwp,
            description: $data['description'] ?? $existing->description,
            vision: $data['vision'] ?? $existing->vision,
            // $existing->mission/branches are already plain PHP arrays --
            // the model's 'array' cast decodes them on read.
            mission: $data['mission'] ?? $existing->mission,
            established_date: $data['established_date'] ?? $existing->established_date,
            branches: $data['branches'] ?? $existing->branches,
            address: $data['address'] ?? $existing->address,
            email: $data['email'] ?? $existing->email,
            phone: $data['phone'] ?? $existing->phone,
            // Sent (even as an empty list) replaces the rows; left out keeps them.
            kbli: array_key_exists('kbli', $data) ? self::cleanKbli($data['kbli']) : $existing->kbli,
        );
    }
}
