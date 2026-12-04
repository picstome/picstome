<?php

use App\Models\Invoice;
use App\Models\InvoiceEvent;
use App\Services\InvoiceDuplicationService;
use App\Services\InvoiceFingerprintService;
use App\Services\InvoiceIssuanceService;
use App\Services\InvoicePdfService;
use App\Services\InvoiceRectificationService;
use App\Traits\FormatsMoney;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;
use TallStackUi\Traits\Interactions;

new class extends Component
{
    use FormatsMoney;
    use Interactions;

    public Invoice $invoice;

    public string $rectificationReason = '';

    public string $cancellationReason = '';

    public function mount(Invoice $invoice)
    {
        $this->authorize('view', $invoice);

        $this->invoice = $invoice->load(['rectifiesInvoice', 'rectification', 'payments']);
    }

    #[Computed]
    public function chain()
    {
        return app(InvoiceFingerprintService::class)->verify($this->invoice);
    }

    /**
     * Amount of the invoice already settled by its payments.
     */
    #[Computed]
    public function paidAmount(): float
    {
        return $this->invoice->paidAmount();
    }

    /**
     * Amount of the invoice still pending.
     */
    #[Computed]
    public function pendingAmount(): float
    {
        return $this->invoice->pendingAmount();
    }

    #[Computed]
    public function isPaid(): bool
    {
        return $this->invoice->isPaid();
    }

    #[Computed]
    public function isSettledByPayments(): bool
    {
        return $this->invoice->isSettledByPayments();
    }

    /**
     * Part of the paid amount that no payment row explains, because the team
     * marked the invoice as paid by hand (cash or transfer outside the app).
     */
    #[Computed]
    public function amountPaidOutsidePayments(): float
    {
        return $this->invoice->amountPaidOutsidePayments();
    }

    /**
     * Record the invoice as paid for the internal record of the team.
     */
    public function markAsPaid(): void
    {
        $this->authorize('markAsPaid', $this->invoice);

        if ($this->invoice->isPaid()) {
            return;
        }

        $this->invoice->update(['paid_at' => now()]);
        $this->invoice->recordEvent(InvoiceEvent::MARKED_PAID, Auth::user());

        $this->invoice->refresh();
        unset($this->isPaid, $this->isSettledByPayments, $this->amountPaidOutsidePayments, $this->paidAmount, $this->pendingAmount);

        $this->toast()->success(__('The invoice has been marked as paid.'))->send();
    }

    /**
     * Clear the manual paid flag. The invoice stays paid when the linked
     * payments settle it on their own.
     */
    public function markAsPending(): void
    {
        $this->authorize('markAsPaid', $this->invoice);

        if (! $this->invoice->isMarkedPaid()) {
            return;
        }

        $this->invoice->update(['paid_at' => null]);
        $this->invoice->recordEvent(InvoiceEvent::MARKED_UNPAID, Auth::user());

        $this->invoice->refresh();
        unset($this->isPaid, $this->isSettledByPayments, $this->amountPaidOutsidePayments, $this->paidAmount, $this->pendingAmount);

        $this->toast()->success(__('The invoice has been marked as payment pending.'))->send();
    }

    #[Computed]
    public function events()
    {
        return $this->invoice->events()->with('user')->latest('id')->get();
    }

    public function revokeLink(): void
    {
        $this->authorize('managePublicLink', $this->invoice);

        if (blank($this->invoice->public_token)) {
            return;
        }

        $this->invoice->update([
            'public_token' => null,
            'public_token_revoked_at' => now(),
        ]);

        $this->invoice->recordEvent(InvoiceEvent::LINK_REVOKED, Auth::user());

        $this->toast()->success(__('The public link has been deactivated.'))->send();
    }

    /**
     * Create a new public link for an invoice whose link was revoked.
     */
    public function regenerateLink(): void
    {
        $this->authorize('managePublicLink', $this->invoice);

        $this->invoice->update([
            'public_token' => app(InvoicePdfService::class)->newPublicToken(),
            'public_token_revoked_at' => null,
        ]);

        $this->invoice->recordEvent(InvoiceEvent::LINK_REGENERATED, Auth::user());

        $this->toast()->success(__('A new public link has been generated.'))->send();
    }

    /**
     * Start the corrective invoice.
     *
     * The draft opens on the line items step so the amounts can be checked
     * and changed before issuing it. The original invoice stays issued until
     * the corrective one is issued.
     */
    public function rectify(): void
    {
        $draft = $this->createCorrectiveDraft();

        $this->redirect(route('invoices.create', ['invoice' => $draft->ulid]), navigate: true);
    }

    /**
     * Issue the corrective invoice with the same amounts.
     *
     * Meant for corrections that do not touch the amount, such as a wrong
     * client name or a missing reference.
     */
    public function rectifyWithoutChanges(): void
    {
        $draft = $this->createCorrectiveDraft();

        app(InvoiceIssuanceService::class)->issue($draft, Auth::user());

        $this->redirect(route('invoices.show', $draft), navigate: true);
    }

    /**
     * Cancel an issued invoice with a corrective invoice of zero.
     *
     * The cancellation is meant for an invoice whose work was not done: the
     * original becomes rectified and the amount in force is zero, so there is
     * nothing left to pay.
     */
    public function cancel(): void
    {
        $this->authorize('rectify', $this->invoice);

        $this->validate([
            'cancellationReason' => ['required', 'string', 'max:1000'],
        ]);

        $corrective = app(InvoiceRectificationService::class)->cancel(
            $this->invoice,
            $this->cancellationReason,
            Auth::user(),
        );

        $this->redirect(route('invoices.show', $corrective), navigate: true);
    }

    /**
     * Copy the original invoice into a corrective draft.
     *
     * The copy keeps the client, the line items and the taxes, so it can be
     * issued as is or adjusted before issuing it.
     */
    private function createCorrectiveDraft(): Invoice
    {
        $this->authorize('rectify', $this->invoice);

        $this->validate([
            'rectificationReason' => ['required', 'string', 'max:1000'],
        ]);

        return app(InvoiceRectificationService::class)->createDraft(
            $this->invoice,
            $this->rectificationReason,
            Auth::user(),
        );
    }

    /**
     * Copy an issued invoice into a new draft, to make recurring invoices
     * faster to prepare.
     */
    public function duplicate()
    {
        $this->authorize('create', Invoice::class);

        $draft = app(InvoiceDuplicationService::class)->duplicate($this->invoice, Auth::user());

        $this->redirect(route('invoices.create', ['invoice' => $draft->ulid]), navigate: true);
    }

    public function delete()
    {
        $this->authorize('delete', $this->invoice);

        $this->invoice->delete();

        return $this->redirect(route('invoices'), navigate: true);
    }
}; ?>

<div>
    <div class="mb-6 flex items-center gap-2">
        <x-ts-button variant="ghost" icon="chevron-left" :href="route('invoices')" wire:navigate class="-ml-2">
            {{ __('Invoices') }}
        </x-ts-button>
    </div>

    @if (request()->boolean('created'))
        <x-ts-callout variant="secondary" icon="document-text" class="mb-6">
            <x-ts-callout-heading>{{ __('Invoice created from a payment') }}</x-ts-callout-heading>
            <x-ts-callout-text>
                {{ __('Review the data and issue it when it is ready. If you do not need it, you can delete the draft.') }}
            </x-ts-callout-text>
        </x-ts-callout>
    @endif

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <x-ts-heading level="1" size="xl">
                {{ $this->invoice->full_number ?? __('Draft') }}
            </x-ts-heading>
            <x-ts-subheading>
                {{ $this->invoice->isRectificative() ? __('Corrective invoice') : __('Invoice') }}
                @if ($this->invoice->issue_date)
                    · {{ $this->invoice->issue_date->format('Y-m-d') }}
                @endif
            </x-ts-subheading>

            <div class="mt-3 flex flex-wrap items-center gap-2">
                <x-ts-badge :color="$this->invoice->isIssued() ? 'green' : ($this->invoice->isRectified() ? 'orange' : 'zinc')" inset>
                    {{ $this->invoice->status_label }}
                </x-ts-badge>

                @if (($this->invoice->isIssued() || $this->invoice->isRectified() || $this->isPaid) && ! $this->invoice->isRectificative() && $this->invoice->totalInForce() > 0)
                    <x-ts-badge :color="$this->isPaid ? 'lime' : 'yellow'" inset>
                        {{ $this->isPaid ? __('Paid invoice') : __('Payment pending') }}
                    </x-ts-badge>
                @endif
            </div>
        </div>

        @if (! $this->invoice->isDraft() && ! $this->invoice->isRectificative() && $this->invoice->totalInForce() > 0)
            <div class="ms-auto flex items-center">
                @if (! $this->isPaid)
                    <x-ts-button variant="primary" wire:click="markAsPaid">
                        {{ __('Mark as paid') }}
                    </x-ts-button>
                @elseif ($this->invoice->isMarkedPaid() && ! $this->isSettledByPayments)
                    <x-ts-button
                        variant="primary"
                        icon="check-circle"
                        wire:click="markAsPending"
                        :tooltip="__('Mark as pending')"
                    >
                        {{ __('Paid invoice') }}
                    </x-ts-button>
                @else
                    <x-ts-button variant="primary" icon="check-circle" disabled>
                        {{ __('Paid invoice') }}
                    </x-ts-button>
                @endif
            </div>
        @endif
    </div>

    @if ($this->invoice->isRectificative() && $this->invoice->rectifiesInvoice)
        <x-ts-callout icon="information-circle" variant="outline" class="mt-6">
            <x-ts-callout-text>
                {{ __('This invoice corrects :number.', ['number' => $this->invoice->rectifiesInvoice->full_number]) }}
                @if (filled($this->invoice->rectification_reason))
                    {{ __('Reason: :reason', ['reason' => $this->invoice->rectification_reason]) }}
                @endif
            </x-ts-callout-text>
        </x-ts-callout>
    @endif

    @if ($this->invoice->rectification)
        <x-ts-callout icon="check-circle" variant="outline" class="mt-6">
            <x-ts-callout-text>
                {{ __('This invoice was corrected by :number.', ['number' => $this->invoice->rectification->full_number]) }}
            </x-ts-callout-text>
        </x-ts-callout>
    @endif

    <div class="mt-8 grid gap-8 lg:grid-cols-2">
        <div class="space-y-6">
            <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-white/10 dark:bg-white/5">
                <x-ts-heading level="3" size="sm">{{ __('Issuer') }}</x-ts-heading>
                <dl class="mt-3 space-y-1 text-sm">
                    <div>{{ $this->invoice->invoice_data['issuer']['legal_name'] ?? '' }}</div>
                    @if (filled($this->invoice->invoice_data['issuer']['tax_id'] ?? null))
                        <div class="text-zinc-500">{{ __('Tax ID') }}: {{ $this->invoice->invoice_data['issuer']['tax_id'] }}</div>
                    @endif
                    @if (filled($this->invoice->invoice_data['issuer']['address'] ?? null))
                        <div class="text-zinc-500">
                            {{ $this->invoice->invoice_data['issuer']['address'] }},
                            {{ $this->invoice->invoice_data['issuer']['city'] ?? '' }}
                            {{ $this->invoice->invoice_data['issuer']['postal_code'] ?? '' }}
                        </div>
                    @endif
                </dl>
            </div>

            <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-white/10 dark:bg-white/5">
                <x-ts-heading level="3" size="sm">{{ __('Client') }}</x-ts-heading>
                <dl class="mt-3 space-y-1 text-sm">
                    <div>
                        @if ($this->invoice->customer)
                            <a href="{{ route('customers.show', $this->invoice->customer) }}" wire:navigate class="hover:underline">
                                {{ $this->invoice->invoice_data['customer']['legal_name'] ?? ($this->invoice->customer?->name ?? '—') }}
                            </a>
                        @else
                            {{ $this->invoice->invoice_data['customer']['legal_name'] ?? '—' }}
                        @endif
                    </div>
                    @if (filled($this->invoice->invoice_data['customer']['tax_id'] ?? null))
                        <div class="text-zinc-500">{{ __('Tax ID') }}: {{ $this->invoice->invoice_data['customer']['tax_id'] }}</div>
                    @endif
                    @if (filled($this->invoice->invoice_data['customer']['address'] ?? null))
                        <div class="text-zinc-500">
                            {{ $this->invoice->invoice_data['customer']['address'] }},
                            {{ $this->invoice->invoice_data['customer']['city'] ?? '' }}
                            {{ $this->invoice->invoice_data['customer']['postal_code'] ?? '' }}
                        </div>
                    @endif
                </dl>

                <x-email-invoice-button :invoice="$this->invoice" size="sm" variant="outline" class="mt-4" />
            </div>

            @if (! $this->invoice->isDraft())
                <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-white/10 dark:bg-white/5">
                    <x-ts-heading level="3" size="sm">{{ __('Online invoice') }}</x-ts-heading>
                    <x-ts-subheading size="sm">
                        {{ __('Share it with your client so they can check the invoice online.') }}
                    </x-ts-subheading>

                    @if (filled($this->invoice->public_token))
                        <x-ts-input
                            icon="link"
                            :value="route('invoices.public.show', $this->invoice->public_token)"
                            readonly
                            copyable
                            class="mt-3"
                        />
                    @endif

                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        @if (filled($this->invoice->public_token))
                            <x-ts-button
                                size="sm"
                                variant="primary"
                                class="btn-ink"
                                icon="arrow-top-right-on-square"
                                :href="route('invoices.public.show', $this->invoice->public_token)"
                                target="_blank"
                                rel="noopener noreferrer"
                            >
                                {{ __('View invoice') }}
                            </x-ts-button>
                        @else
                            <x-ts-button size="sm" variant="primary" class="btn-ink" icon="link" wire:click="regenerateLink">
                                {{ __('Generate a new link') }}
                            </x-ts-button>
                        @endif

                        @if ($this->invoice->pdf_path)
                            <x-ts-button
                                size="sm"
                                variant="outline"
                                icon="document-arrow-down"
                                :href="route('invoices.pdf', $this->invoice)"
                            >
                                {{ __('Download PDF') }}
                            </x-ts-button>
                        @endif

                        @if (filled($this->invoice->public_token))
                            <x-ts-modal-trigger name="revoke-link">
                                <x-ts-button size="sm" variant="ghost" icon="link-slash">
                                    {{ __('Deactivate link') }}
                                </x-ts-button>
                            </x-ts-modal-trigger>
                        @elseif ($this->invoice->public_token_revoked_at)
                            <x-ts-text size="sm" class="text-zinc-500">
                                {{ __('Deactivated on :date', ['date' => $this->invoice->public_token_revoked_at->format('Y-m-d H:i')]) }}
                            </x-ts-text>
                        @endif
                    </div>

                    <x-ts-text size="sm" class="mt-3 text-zinc-500">
                        {{ __('The link printed in the PDF cannot be changed: the already delivered documents keep the previous one.') }}
                    </x-ts-text>
                </div>
            @endif
        </div>

        <div class="space-y-6">
            <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white shadow-xs dark:border-white/10 dark:bg-white/5">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-zinc-200 bg-zinc-50 text-left text-zinc-600 dark:border-white/10 dark:bg-white/5 dark:text-zinc-300">
                            <th class="px-4 py-3 font-medium">{{ __('Description') }}</th>
                            <th class="px-4 py-3 text-right font-medium">{{ __('Qty') }}</th>
                            <th class="px-4 py-3 text-right font-medium">{{ __('Price') }}</th>
                            <th class="px-4 py-3 text-right font-medium">{{ __('Amount') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->invoice->invoice_data['line_items'] ?? [] as $lineItem)
                            <tr wire:key="line-{{ $loop->index }}" class="border-b border-zinc-100 last:border-0 dark:border-white/5">
                                <td class="px-4 py-3">{{ $lineItem['description'] ?? '' }}</td>
                                <td class="px-4 py-3 text-right text-zinc-600 dark:text-zinc-300">{{ $lineItem['quantity'] ?? 0 }}</td>
                                <td class="px-4 py-3 text-right text-zinc-600 dark:text-zinc-300">{{ $this->money($lineItem['unit_price'] ?? 0) }}</td>
                                <td class="px-4 py-3 text-right font-medium">
                                    {{ $this->money(($lineItem['quantity'] ?? 0) * ($lineItem['unit_price'] ?? 0)) }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-white/10 dark:bg-white/5">
                <dl class="space-y-2 text-sm">
                    <div class="flex justify-between">
                        <dt class="text-zinc-500">{{ __('Subtotal') }}</dt>
                        <dd>{{ $this->money($this->invoice->subtotal) }} {{ $this->invoice->currency }}</dd>
                    </div>
                    @if ((float) $this->invoice->discount_total > 0)
                        <div class="flex justify-between">
                            <dt class="text-zinc-500">{{ __('Discount') }}</dt>
                            <dd>-{{ $this->money($this->invoice->discount_total) }}</dd>
                        </div>
                    @endif
                    <div class="flex justify-between">
                        <dt class="text-zinc-500">{{ __('Taxable base') }}</dt>
                        <dd>{{ $this->money($this->invoice->base_amount) }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-zinc-500">{{ __('VAT') }} {{ (float) $this->invoice->vat_percent }}%</dt>
                        <dd>{{ $this->money($this->invoice->vat_amount) }}</dd>
                    </div>
                    @if ($this->invoice->vat_amount_eur !== null && $this->invoice->currency !== 'EUR')
                        <div class="flex justify-between">
                            <dt class="text-zinc-500">{{ __('VAT in euros') }}</dt>
                            <dd>{{ $this->money($this->invoice->vat_amount_eur) }} EUR</dd>
                        </div>
                    @endif
                    <div class="flex justify-between border-t border-zinc-200 pt-2 text-base font-semibold dark:border-white/10">
                        <dt>{{ __('Total') }}</dt>
                        <dd>{{ $this->money($this->invoice->total) }} {{ $this->invoice->currency }}</dd>
                    </div>
                    @if ((float) $this->invoice->irpf_amount > 0)
                        <div class="flex justify-between">
                            <dt class="text-zinc-500">{{ __('IRPF withheld') }} {{ (float) $this->invoice->irpf_percent }}%</dt>
                            <dd>-{{ $this->money($this->invoice->irpf_amount) }}</dd>
                        </div>
                        <div class="flex justify-between font-semibold">
                            <dt>{{ __('Amount to pay') }}</dt>
                            <dd>{{ $this->money($this->invoice->amount_due) }} {{ $this->invoice->currency }}</dd>
                        </div>
                    @endif
                </dl>
            </div>

            @if (! $this->invoice->isRectificative() && ($this->invoice->payments->isNotEmpty() || $this->invoice->isMarkedPaid()))
                <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-white/10 dark:bg-white/5">
                    <x-ts-heading level="3" size="sm">{{ __('Payments') }}</x-ts-heading>

                    <dl class="mt-3 space-y-2 text-sm">
                        <div class="flex justify-between">
                            <dt class="text-zinc-500">{{ __('Paid amount') }}</dt>
                            <dd>{{ $this->money($this->paidAmount) }} {{ $this->invoice->currency }}</dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-zinc-500">{{ __('Pending') }}</dt>
                            <dd>{{ $this->money($this->pendingAmount) }} {{ $this->invoice->currency }}</dd>
                        </div>
                    </dl>

                    <ul class="mt-3 space-y-2 text-sm">
                        @foreach ($this->invoice->payments as $payment)
                            <li class="flex items-center justify-between gap-4">
                                <span class="text-zinc-600 dark:text-zinc-300">{{ $payment->description }}</span>
                                <span class="whitespace-nowrap">
                                    {{ $payment->formattedAmount }}
                                    @if ($payment->completed_at)
                                        <span class="ms-2 text-xs text-zinc-500">{{ $payment->completed_at->format('Y-m-d') }}</span>
                                    @endif
                                </span>
                            </li>
                        @endforeach

                        {{-- A manual "paid" mark explains money the payment trail
                             does not contain. Without this row, "Paid: 300" above a
                             single 60 € payment reads as a bug. --}}
                        @if ($this->amountPaidOutsidePayments > 0)
                            <li class="flex items-center justify-between gap-4" data-test="paid-outside-payments">
                                <span class="text-zinc-600 dark:text-zinc-300">
                                    {{ __('Collected outside the app') }}
                                    @if ($this->invoice->paid_at)
                                        <span class="block text-xs text-zinc-500">
                                            {{ __('Marked as paid on :date', ['date' => $this->invoice->paid_at->isoFormat('LL')]) }}
                                        </span>
                                    @endif
                                </span>
                                <span class="whitespace-nowrap font-medium">
                                    {{ $this->money($this->amountPaidOutsidePayments) }} {{ $this->invoice->currency }}
                                </span>
                            </li>
                        @endif
                    </ul>

                    <x-ts-text size="sm" class="mt-3 text-zinc-500">
                        @if ($this->amountPaidOutsidePayments > 0)
                            {{ __('The difference between the paid amount and the payments above was collected outside the app and recorded by marking the invoice as paid.') }}
                        @else
                            {{ __('A payment does not replace the invoice: it is issued by the photographer.') }}
                        @endif
                    </x-ts-text>
                </div>
            @endif

            @if (filled($this->invoice->fingerprint))
                <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-white/10 dark:bg-white/5">
                    <x-ts-heading level="3" size="sm">{{ __('Traceability') }}</x-ts-heading>
                    <dl class="mt-3 space-y-1 text-xs text-zinc-500">
                        <div class="break-all font-mono">{{ $this->invoice->fingerprint }}</div>
                        <div class="mt-2">
                            {{ __('Position in the chain') }}: {{ $this->chain['position'] }} / {{ $this->chain['total'] }}
                        </div>
                        <div>
                            {{ __('Chain') }}:
                            <span class="{{ $this->chain['valid'] ? 'text-green-600' : 'text-red-600' }}">
                                {{ $this->chain['valid'] ? __('Verified') : __('Broken') }}
                            </span>
                        </div>
                    </dl>
                </div>
            @endif

            <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-white/10 dark:bg-white/5">
                <x-ts-heading level="3" size="sm">{{ __('Activity') }}</x-ts-heading>
                <ul class="mt-3 space-y-2 text-sm">
                    @forelse ($this->events as $event)
                        <li wire:key="event-{{ $event->id }}" class="flex items-center justify-between gap-4">
                            <span>{{ str($event->event)->replace('_', ' ')->title() }}</span>
                            <span class="text-xs text-zinc-500">{{ $event->created_at->format('Y-m-d H:i') }}</span>
                        </li>
                    @empty
                        <li class="text-zinc-500">{{ __('No activity yet.') }}</li>
                    @endforelse
                </ul>
            </div>
        </div>
    </div>

    @if ($this->invoice->isDraft() || $this->invoice->isIssued())
        <div class="mt-8 flex flex-wrap items-center justify-end gap-2 border-t border-zinc-200 pt-6 dark:border-white/10">
            @if ($this->invoice->isDraft())
                <x-ts-button variant="outline" icon="pencil-square" :href="route('invoices.create', ['invoice' => $this->invoice->ulid])">
                    {{ __('Edit') }}
                </x-ts-button>

                <x-ts-modal-trigger name="delete-invoice">
                    <x-ts-button variant="outline" color="red" icon="trash">{{ __('Delete') }}</x-ts-button>
                </x-ts-modal-trigger>
            @endif

            @if ($this->invoice->isIssued())
                @if (! $this->invoice->rectifications()->exists())
                    <x-ts-modal-trigger name="rectify-invoice">
                        <x-ts-button variant="primary" class="btn-coral" icon="pencil-square">{{ __('Rectify') }}</x-ts-button>
                    </x-ts-modal-trigger>

                    <x-ts-modal-trigger name="cancel-invoice">
                        <x-ts-button variant="outline" color="red" icon="x-circle">{{ __('Cancel invoice') }}</x-ts-button>
                    </x-ts-modal-trigger>
                @endif

                <x-ts-button variant="primary" icon="document-duplicate" wire:click="duplicate">
                    {{ __('Duplicate') }}
                </x-ts-button>
            @endif
        </div>
    @endif

    <x-ts-modal name="rectify-invoice" class="w-full sm:max-w-lg">
        <form wire:submit="rectify" class="space-y-6">
            <div>
                <x-ts-heading size="lg">{{ __('Rectify invoice') }}</x-ts-heading>
                <x-ts-subheading>
                    {{ __('A corrective invoice is created with the same client and line items, and you can change the amounts before issuing it. The original invoice keeps its number and its PDF.') }}
                </x-ts-subheading>
            </div>

            <x-ts-textarea wire:model="rectificationReason" :label="__('Reason')" rows="3" />

            @php
                $rectificationErrors = $errors->get('invoice');
            @endphp

            @if ($rectificationErrors !== [])
                <x-ts-callout icon="exclamation-triangle" variant="danger">
                    <x-ts-callout-text>
                        @foreach ($rectificationErrors as $rectificationError)
                            <div>{{ $rectificationError }}</div>
                        @endforeach
                    </x-ts-callout-text>
                </x-ts-callout>
            @endif

            <div class="flex flex-wrap items-center justify-end gap-2">
                <x-ts-button type="button" variant="outline" class="btn-outline-brand" wire:click="rectifyWithoutChanges">
                    {{ __('Issue with the same amounts') }}
                </x-ts-button>

                <x-ts-button type="submit" variant="primary" class="btn-coral" icon="pencil-square">
                    {{ __('Review and change the amounts') }}
                </x-ts-button>
            </div>
        </form>
    </x-ts-modal>

    <x-ts-modal name="cancel-invoice" class="w-full sm:max-w-lg">
        <form wire:submit="cancel" class="space-y-6">
            <div>
                <x-ts-heading size="lg">{{ __('Cancel invoice') }}</x-ts-heading>
                <x-ts-subheading>
                    {{ __('A corrective invoice for 0 will be issued and the original invoice will be marked as rectified. The original keeps its number and its PDF.') }}
                </x-ts-subheading>
            </div>

            <x-ts-textarea wire:model="cancellationReason" :label="__('Reason')" rows="3" />

            @php
                $cancellationErrors = $errors->get('invoice');
            @endphp

            @if ($cancellationErrors !== [])
                <x-ts-callout icon="exclamation-triangle" variant="danger">
                    <x-ts-callout-text>
                        @foreach ($cancellationErrors as $cancellationError)
                            <div>{{ $cancellationError }}</div>
                        @endforeach
                    </x-ts-callout-text>
                </x-ts-callout>
            @endif

            <div class="flex flex-wrap items-center justify-end gap-2">
                <x-ts-button type="submit" variant="primary" color="red" icon="x-circle">
                    {{ __('Cancel and issue at 0') }}
                </x-ts-button>
            </div>
        </form>
    </x-ts-modal>

    <x-confirm-modal
        name="delete-invoice"
        :title="__('Delete this draft?')"
        :message="__('Draft invoices can be deleted without any trace. Issued invoices can never be deleted.')"
        :confirm-label="__('Delete')"
        method="delete"
    />

    <x-confirm-modal
        name="revoke-link"
        :title="__('Deactivate the public link?')"
        :message="__('Whoever has the link will stop seeing the invoice. The invoice and its PDF do not change.')"
        :confirm-label="__('Deactivate link')"
        method="revokeLink"
    />
</div>
