<?php

namespace App\Livewire\Forms;

use App\Enums\PaymentKind;
use App\Models\Booking;
use App\Models\Team;
use App\Services\Booking\BookingService;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Livewire\Form;

/**
 * A booking the photographer types in for a client who called or came in.
 *
 * The time comes from the same availability engine as the public page, so a
 * manual booking cannot overlap an existing session or a block.
 */
class ManualBookingForm extends Form
{
    public ?int $product_id = null;

    public string $date = '';

    public string $start_time = '';

    public string $name = '';

    public string $email = '';

    public string $phone = '';

    public string $notes = '';

    /** unpaid | deposit | full */
    public string $payment_status = 'unpaid';

    public string $amount_paid = '';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'payment_status' => ['required', Rule::in(['unpaid', 'deposit', 'full'])],
            'amount_paid' => ['nullable', 'numeric', 'min:0.01'],
        ];
    }

    public function setDate(string $date): void
    {
        $this->date = $date;
        $this->start_time = '';
    }

    public function save(Team $team, BookingService $service, string $timezone): Booking
    {
        $this->validate();

        $product = $team->products()->active()->findOrFail((int) $this->product_id);

        if ($this->payment_status === 'deposit') {
            $this->validate([
                'amount_paid' => ['required', 'numeric', 'min:0.01', 'max:'.($product->price / 100)],
            ]);
        }

        $startsAt = CarbonImmutable::parse($this->date.' '.$this->start_time, $timezone);

        $paymentKind = match ($this->payment_status) {
            'deposit' => PaymentKind::Deposit,
            'full' => PaymentKind::Full,
            default => null,
        };

        return $service->createManual(
            $team,
            $product,
            $startsAt,
            [
                'name' => $this->name,
                'email' => $this->email,
                'phone' => $this->phone !== '' ? $this->phone : null,
            ],
            $this->notes !== '' ? $this->notes : null,
            $paymentKind,
            $paymentKind === PaymentKind::Deposit
                ? (int) round((float) $this->amount_paid * 100)
                : null,
        );
    }

    public function resetForm(): void
    {
        $this->reset([
            'product_id', 'date', 'start_time', 'name', 'email', 'phone', 'notes',
            'payment_status', 'amount_paid',
        ]);

        $this->resetErrorBag();
    }
}
