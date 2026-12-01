<?php

namespace App\Livewire\Forms\Concerns;

use App\Models\Team;

/**
 * Bizum, bank transfer and the phone requirement are shared by bookings and
 * payment links, so both settings forms read and write the same team fields.
 */
trait ManagesClientPaymentSettings
{
    public bool $bizum_enabled = false;

    public string $bizum_phone = '';

    public string $bizum_instructions = '';

    public bool $bank_transfer_enabled = false;

    public string $bank_account_holder = '';

    public string $bank_iban = '';

    public string $bank_instructions = '';

    public bool $phone_required = false;

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function clientPaymentRules(): array
    {
        return [
            'bizum_enabled' => ['boolean'],
            'bizum_phone' => ['nullable', 'required_if:bizum_enabled,true', 'string', 'max:32'],
            'bizum_instructions' => ['nullable', 'string', 'max:2000'],
            'bank_transfer_enabled' => ['boolean'],
            'bank_account_holder' => ['nullable', 'required_if:bank_transfer_enabled,true', 'string', 'max:120'],
            // No IBAN checksum on purpose: photographers outside the EU need to
            // be able to type a local account number, not just a European IBAN.
            'bank_iban' => ['nullable', 'required_if:bank_transfer_enabled,true', 'string', 'max:64'],
            'bank_instructions' => ['nullable', 'string', 'max:2000'],
            'phone_required' => ['boolean'],
        ];
    }

    protected function fillClientPayment(Team $team): void
    {
        $this->bizum_enabled = (bool) $team->bizum_enabled;
        $this->bizum_phone = (string) $team->bizum_phone;
        $this->bizum_instructions = (string) $team->bizum_instructions;
        $this->bank_transfer_enabled = (bool) $team->bank_transfer_enabled;
        $this->bank_account_holder = (string) $team->bank_account_holder;
        $this->bank_iban = (string) $team->bank_iban;
        $this->bank_instructions = (string) $team->bank_instructions;
        $this->phone_required = (bool) $team->phone_required;
    }

    protected function updateTeamClientPayment(Team $team): void
    {
        $team->update([
            'bizum_enabled' => $this->bizum_enabled,
            'bizum_phone' => $this->bizum_phone !== '' ? $this->bizum_phone : null,
            'bizum_instructions' => $this->bizum_instructions !== '' ? $this->bizum_instructions : null,
            'bank_transfer_enabled' => $this->bank_transfer_enabled,
            'bank_account_holder' => $this->bank_account_holder !== '' ? $this->bank_account_holder : null,
            'bank_iban' => $this->bank_iban !== '' ? $this->bank_iban : null,
            'bank_instructions' => $this->bank_instructions !== '' ? $this->bank_instructions : null,
            'phone_required' => $this->phone_required,
        ]);
    }
}
