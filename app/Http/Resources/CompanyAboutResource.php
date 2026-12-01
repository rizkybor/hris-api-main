<?php

namespace App\Http\Resources;

use App\Models\BankAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CompanyAboutResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'legal_name' => $this->legal_name,
            'npwp' => $this->npwp,
            'kbli' => $this->kbli ?? [],
            // The company's bank accounts, from the Bank Accounts master
            // (Settings), shown read-only on the company profile.
            'bank_accounts' => BankAccount::query()->orderBy('bank_name')->orderBy('id')
                ->get(['id', 'bank_name', 'bank_code', 'account_number', 'swift_code'])
                ->map(fn (BankAccount $account) => $account->only(['id', 'bank_name', 'bank_code', 'account_number', 'swift_code']))
                ->values(),
            'description' => $this->description,
            'vision' => $this->vision,
            'mission' => $this->mission,
            'branches' => $this->branches,
            'address' => $this->address,
            'email' => $this->email,
            'phone' => $this->phone,
            'established_date' => $this->established_date ? $this->established_date->toDateString() : null,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
