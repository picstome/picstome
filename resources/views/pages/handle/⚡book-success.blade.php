<?php

use App\Enums\BookingStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Services\Booking\BookingFulfilmentService;
use Facades\App\Services\StripeConnectService;
use Livewire\Attributes\Layout;
use Livewire\Component;

new
#[Layout('layouts.guest')]
class extends Component
{
    public \App\Models\Team $team;

    public \App\Models\Booking $booking;

    public function mount(string $handle, ?string $session_id = null, ?string $bookingUlid = null): void
    {
        $this->team = \App\Models\Team::where('handle', strtolower($handle))->firstOrFail();

        // The query string arrives as `?booking={ulid}`. The parameter is named
        // differently on purpose: `$booking` is the typed model property, and
        // Livewire would try to assign the raw string to it before mount() runs.
        $bookingUlid ??= request()->query('booking');

        if (is_string($bookingUlid) && $bookingUlid !== '') {
            $this->booking = $this->team->bookings()->with('product')->where('ulid', $bookingUlid)->firstOrFail();

            return;
        }

        abort_if($session_id === null, 404);

        $session = StripeConnectService::getCheckoutSession($this->team, $session_id);

        abort_if(($session['payment_status'] ?? null) !== 'paid', 404);

        $ulid = $session['metadata']['booking_ulid'] ?? null;

        abort_if(! is_string($ulid) || $ulid === '', 404);

        $this->booking = $this->team->bookings()->with('product')->where('ulid', $ulid)->firstOrFail();

        // The webhook is the source of truth, but if it has not arrived yet
        // (or the request was made from a local environment without it) the
        // success page can finish the job safely: fulfilment is idempotent.
        if ($this->booking->status !== BookingStatus::Confirmed) {
            $kind = PaymentKind::tryFrom((string) ($session['metadata']['payment_kind'] ?? ''))
                ?? PaymentKind::Full;

            app(BookingFulfilmentService::class)->pay(
                $this->booking,
                $kind,
                PaymentMethod::Card,
                $session['payment_intent'] ?? null,
                $session['customer_details']['email'] ?? null,
            );

            $this->booking->refresh();
        }
    }

    public function rendering(\Illuminate\View\View $view): void
    {
        $view->title(__('Booking with :team', ['team' => $this->team->name]));
    }
}; ?>

<div class="mx-auto w-full max-w-lg px-4 py-12 text-center">
    <a href="{{ route('handle.show', ['handle' => $team->handle]) }}" class="inline-block" wire:navigate>
        @if ($team->brand_logo_icon_url)
            <img src="{{ $team->brand_logo_icon_url.'&w=192&h=192' }}" class="mx-auto mb-6 size-20 rounded" alt="{{ $team->name }}" />
        @else
            <x-ts-heading size="xl" class="mb-6">{{ $team->name }}</x-ts-heading>
        @endif
    </a>

    <div class="rounded-xl border border-zinc-200 bg-white p-6 text-left dark:border-white/10 dark:bg-white/5">
        <x-ts-heading size="lg">
            {{ match ($booking->status) {
                \App\Enums\BookingStatus::PendingManual => __('Booking received'),
                \App\Enums\BookingStatus::PendingConfirmation => __('Booking requested'),
                \App\Enums\BookingStatus::Cancelled => __('Booking cancelled'),
                \App\Enums\BookingStatus::Expired => __('Booking expired'),
                default => __('Booking confirmed'),
            } }}
        </x-ts-heading>

        <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
            @if ($booking->status === \App\Enums\BookingStatus::PendingManual)
                {{ $booking->payment_method === \App\Enums\PaymentMethod::Transfer
                    ? __('Make the bank transfer with the reference below. The photographer confirms the booking as soon as the payment arrives.')
                    : __('Send the Bizum with the reference below. The photographer confirms the booking as soon as the payment arrives.') }}
            @elseif ($booking->status === \App\Enums\BookingStatus::PendingConfirmation)
                {{ __('The photographer will review your request and confirm it. You will receive an email when it is confirmed.') }}
            @elseif ($booking->status === \App\Enums\BookingStatus::Cancelled)
                <span class="block">{{ __('This booking has been cancelled.') }}</span>
                @if (filled($booking->cancellation_reason))
                    <span class="mt-1 block">{{ __('Reason: :reason', ['reason' => $booking->cancellation_reason]) }}</span>
                @endif
            @elseif ($booking->status === \App\Enums\BookingStatus::Expired)
                {{ __('This booking is no longer available. Please book another time.') }}
            @elseif ($booking->pendingAmount() > 0)
                {{ __('We have received the amount shown below. The rest is due before the session.') }}
            @else
                {{ __('We have sent you an email with the details and a calendar file.') }}
            @endif
        </p>

        <div class="mt-5 space-y-2 text-sm">
            <div class="flex justify-between gap-4">
                <span class="text-zinc-500 dark:text-zinc-400">{{ __('Session') }}</span>
                <span class="text-right font-medium">{{ $booking->product_name }}</span>
            </div>
            <div class="flex justify-between gap-4">
                <span class="text-zinc-500 dark:text-zinc-400">{{ __('Date') }}</span>
                <span class="text-right font-medium">
                    {{ $booking->starts_at->setTimezone($booking->timezone)->translatedFormat('l j F, H:i') }}
                    – {{ $booking->ends_at->setTimezone($booking->timezone)->format('H:i') }}
                </span>
            </div>
            <div class="flex justify-between gap-4">
                <span class="text-zinc-500 dark:text-zinc-400">{{ __('Total') }}</span>
                <span class="text-right font-medium">{{ \Laravel\Cashier\Cashier::formatAmount($booking->total_amount, $booking->currency) }}</span>
            </div>

            {{-- The client just paid (or is about to). Showing only the total
                 leaves them unsure of what was charged, so the split mirrors the
                 confirmation email and the invoice. --}}
            @php($paid = $booking->paidAmount())
            @php($pending = $booking->pendingAmount())

            @if ($paid > 0)
                <div class="flex justify-between gap-4">
                    <span class="text-zinc-500 dark:text-zinc-400">{{ __('Paid now') }}</span>
                    <span class="text-right font-medium">{{ \Laravel\Cashier\Cashier::formatAmount($paid, $booking->currency) }}</span>
                </div>
            @endif

            @if ($pending > 0
                && $booking->status !== \App\Enums\BookingStatus::Cancelled
                && $booking->status !== \App\Enums\BookingStatus::Expired)
                <div class="flex justify-between gap-4">
                    <span class="text-zinc-500 dark:text-zinc-400">{{ __('Pending') }}</span>
                    <span class="text-right font-medium">{{ \Laravel\Cashier\Cashier::formatAmount($pending, $booking->currency) }}</span>
                </div>
            @endif

            @if ($booking->status === \App\Enums\BookingStatus::PendingManual)
                <div class="flex justify-between gap-4">
                    <span class="text-zinc-500 dark:text-zinc-400">{{ __('Reference') }}</span>
                    <span class="text-right text-2xl font-black tracking-widest">{{ $booking->bizumReference() }}</span>
                </div>
            @endif
        </div>

        @if ($booking->status === \App\Enums\BookingStatus::Cancelled && $paid > 0)
            <p class="mt-4 text-sm text-zinc-500 dark:text-zinc-400">
                {{ __('If a refund applies, the photographer will handle it separately.') }}
            </p>
        @endif

        @if ($booking->status === \App\Enums\BookingStatus::Confirmed)
            <div class="mt-6">
                <x-ts-button
                    :href="route('handle.book.ics', ['handle' => $team->handle, 'booking' => $booking->ulid])"
                    variant="secondary"
                    icon="calendar-days"
                    class="w-full"
                >
                    {{ __('Add to my calendar') }}
                </x-ts-button>
            </div>
        @endif
    </div>

    <p class="mt-6 text-xs text-zinc-400">
        @if (in_array($booking->status, [\App\Enums\BookingStatus::Cancelled, \App\Enums\BookingStatus::Expired], true))
            {{ __('If you have any questions, contact :team directly.', ['team' => $team->name]) }}
        @else
            {{ __('If you need to change anything, contact :team directly.', ['team' => $team->name]) }}
        @endif
    </p>
</div>
