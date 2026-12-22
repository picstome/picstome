<?php

use App\Livewire\Forms\CustomerForm;
use App\Livewire\Forms\InvoiceForm;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Services\CalculatorService;
use App\Services\InvoiceIssuanceService;
use App\Services\InvoiceNumberingService;
use App\Services\InvoicePlanLimitService;
use App\Services\InvoiceService;
use App\Traits\FormatsMoney;
use App\Traits\InteractsWithTallStackModals;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Component;
use TallStackUi\Traits\Interactions;

new class extends Component
{
    use FormatsMoney;
    use Interactions;
    use InteractsWithTallStackModals;

    public InvoiceForm $form;

    public CustomerForm $customerForm;

    public int $step = 1;

    public string $customerSearch = '';

    public bool $editingCustomer = false;

    /**
     * Whether the line items were filled with the recommended price of the
     * session calculator, so the review can show where the amount came from.
     */
    public bool $prefilledFromCalculator = false;

    /**
     * URL of the HTML preview shown in the review step.
     */
    public ?string $previewUrl = null;

    /**
     * Bumped on every preview so the iframe reloads with the saved draft.
     */
    public int $previewVersion = 0;

    public function mount(): void
    {
        $this->authorize('create', Invoice::class);

        $settings = InvoiceSetting::firstOrCreate(
            ['team_id' => Auth::user()->currentTeam->id],
            config('invoices.defaults')
        );

        $this->form->setSettings($settings);

        $ulid = request()->get('invoice');

        $invoice = $ulid
            ? Auth::user()->currentTeam->invoices()->where('ulid', $ulid)->first()
            : null;

        if ($invoice?->isDraft()) {
            $this->form->setInvoice($invoice);

            // A corrective draft opens on the line items so the amounts can
            // be checked and changed before issuing it.
            $this->step = $invoice->customer_id ? 2 : 1;
        } else {
            $customer = $this->customerFromRequest();

            if ($customer) {
                $this->form->setCustomer($customer, $settings);

                $this->step = 2;
            }
        }

        // The calculator offers a shortcut to turn the recommended session
        // price into a new invoice. It never applies to an existing invoice.
        if (! request()->filled('invoice') && request()->boolean('calculator')) {
            $this->prefillFromCalculator();
        }

        $this->ensureLineItem();
    }

    /**
     * Fill the line item and taxes with the recommendation of the session
     * calculator. When the calculator VAT rate is not a valid invoice rate the
     * team invoice setting is kept, since the invoice cannot represent it.
     */
    private function prefillFromCalculator(): void
    {
        $summary = CalculatorService::summary(
            CalculatorService::forTeam(Auth::user()->currentTeam)
        );

        $this->form->lineItems = [[
            'id' => (string) Str::uuid(),
            'description' => __('Photo session'),
            'quantity' => 1,
            'unit_price' => $summary['base_price'],
        ]];

        $vatRates = array_map(fn (float $rate): float => $rate, config('invoices.vat_rates'));

        if (in_array((float) $summary['vat_percent'], $vatRates, true)) {
            $this->form->vat_percent = (string) $summary['vat_percent'];
        }

        $this->form->irpf_percent = (string) $summary['income_tax_percent'];
        $this->form->apply_irpf = (bool) $summary['income_tax_withholding'];

        $this->prefilledFromCalculator = true;
    }

    /**
     * The client requested in the URL, when the invoice is created from the
     * customer record.
     */
    private function customerFromRequest(): ?Customer
    {
        $ulid = request()->get('customer');

        if (blank($ulid)) {
            return null;
        }

        return Auth::user()->currentTeam->customers()->where('ulid', $ulid)->first();
    }

    /**
     * A new invoice always starts with one line item.
     */
    private function ensureLineItem(): void
    {
        if ($this->form->lineItems === []) {
            $this->form->lineItems = [
                ['id' => (string) Str::uuid(), 'description' => '', 'quantity' => 1, 'unit_price' => 0],
            ];
        }
    }

    /**
     * The clients of the team, flagged when they miss fiscal data.
     */
    #[Computed]
    public function customers()
    {
        $snapshots = app(InvoiceService::class);

        return Auth::user()->currentTeam
            ->customers()
            ->when($this->customerSearch !== '', function ($query) {
                $search = '%'.str_replace('%', '\%', $this->customerSearch).'%';

                $query->where(fn ($query) => $query
                    ->where('name', 'like', $search)
                    ->orWhere('legal_name', 'like', $search)
                    ->orWhere('tax_id', 'like', $search));
            })
            ->orderBy('name')
            ->limit(10)
            ->get()
            ->each(function (Customer $customer) use ($snapshots) {
                $customer->setAttribute(
                    'missing_fiscal_data',
                    $snapshots->missingCustomerFields($snapshots->customerSnapshot($customer)) !== []
                );
            });
    }

    #[Computed]
    public function canIssue(): bool
    {
        // Corrective invoices never consume the monthly limit, so a team can
        // always issue the correction of an invoice it already issued.
        if ($this->form->invoice?->isRectificative()) {
            return true;
        }

        return app(InvoicePlanLimitService::class)->canIssue(Auth::user()->currentTeam);
    }

    #[Computed]
    public function settings(): InvoiceSetting
    {
        return Auth::user()->currentTeam->invoiceSetting;
    }

    /**
     * Full number suggested from the last invoice of the same series.
     */
    #[Computed]
    public function suggestedFullNumber(): string
    {
        return app(InvoiceNumberingService::class)->suggestFullNumber(
            $this->settings,
            $this->fullNumberSeries(),
            $this->fullNumberYear(),
        );
    }

    /**
     * Last invoice generated for the series, shown as a reference next to
     * the number field.
     */
    #[Computed]
    public function lastInvoice(): ?Invoice
    {
        return app(InvoiceNumberingService::class)->lastIssued($this->settings, $this->fullNumberSeries());
    }

    /**
     * Non-blocking warning when the number is lower than the last one or
     * leaves a gap. Only duplicates are rejected.
     */
    #[Computed]
    public function fullNumberWarning(): ?string
    {
        $value = trim($this->form->full_number);

        if ($value === '') {
            return null;
        }

        $last = $this->lastInvoice();

        if (! $last || blank($last->full_number)) {
            return null;
        }

        $current = $this->trailingNumber($value);
        $previous = $this->trailingNumber((string) $last->full_number);

        if ($current === null || $previous === null) {
            return null;
        }

        if ($current <= $previous) {
            return __('This number is lower than the last generated invoice. You can still issue it.');
        }

        if ($current > $previous + 1) {
            return __('This number leaves a gap after the last generated invoice. You can still issue it.');
        }

        return null;
    }

    /**
     * Series of the number to suggest: the rectification series for
     * corrective invoices.
     */
    protected function fullNumberSeries(): string
    {
        return $this->form->invoice?->isRectificative()
            ? $this->settings->rectification_series
            : $this->settings->series;
    }

    /**
     * Exercise used to suggest the number.
     */
    protected function fullNumberYear(): int
    {
        if (! Carbon::hasFormat($this->form->issue_date, 'Y-m-d')) {
            return (int) now()->year;
        }

        return (int) Carbon::parse($this->form->issue_date)->year;
    }

    /**
     * Last consecutive number of a full number, used only for the warning.
     */
    protected function trailingNumber(string $value): ?int
    {
        if (! preg_match('/(\d+)\D*$/', $value, $matches)) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * The amounts of the invoice, calculated live.
     *
     * @return array<string, float>
     */
    public function summary(): array
    {
        return $this->form->totals();
    }

    /**
     * Total of the original invoice, when this is a corrective one.
     */
    #[Computed]
    public function originalTotal(): ?float
    {
        $original = $this->form->invoice?->rectifiesInvoice;

        return $original ? round((float) $original->total, 2) : null;
    }

    /**
     * Difference between the corrective total and the original one.
     *
     * Positive when the correction adds money to the client, negative when it
     * returns money. It is the value stored as `rectified_amount` on issue.
     */
    #[Computed]
    public function amountDifference(): ?float
    {
        $original = $this->originalTotal();

        return $original === null ? null : round($this->summary()['total'] - $original, 2);
    }

    /**
     * Whether the corrective invoice keeps the total of the original.
     *
     * A rectification that does not change the amount is valid for data
     * corrections, but it is not what the user wants when the reason is a
     * wrong amount, so the screen states it plainly.
     */
    #[Computed]
    public function keepsOriginalAmount(): bool
    {
        return $this->amountDifference() === 0.0;
    }

    #[Computed]
    public function selectedCustomer(): ?Customer
    {
        if (! $this->form->customer_id) {
            return null;
        }

        return Auth::user()->currentTeam->customers()->find($this->form->customer_id);
    }

    /**
     * Fiscal fields the selected client is still missing.
     *
     * @return list<string>
     */
    #[Computed]
    public function missingCustomerFields(): array
    {
        $customer = $this->selectedCustomer();

        if (! $customer) {
            return [];
        }

        $snapshots = app(InvoiceService::class);

        return $snapshots->missingCustomerFields($snapshots->customerSnapshot($customer));
    }

    public function selectCustomer(int $customerId): void
    {
        $this->form->customer_id = $customerId;

        $this->nextStep();
    }

    public function addCustomer(): void
    {
        $this->editingCustomer = false;

        $this->customerForm->reset();

        $this->openModal('customer');
    }

    /**
     * Open the form to complete the fiscal data of the selected client.
     */
    public function editCustomer(): void
    {
        $customer = $this->selectedCustomer();

        if (! $customer) {
            return;
        }

        $this->editingCustomer = true;

        $this->customerForm->setCustomer($customer);

        $this->openModal('customer');
    }

    public function saveCustomer(): void
    {
        if ($this->editingCustomer) {
            $this->customerForm->update();
        } else {
            $customer = $this->customerForm->store();

            $this->form->customer_id = $customer->id;
        }

        $this->closeModal('customer');

        $this->toast()->success(__('The client details have been saved.'))->send();

        if (! $this->editingCustomer) {
            $this->nextStep();
        }
    }

    public function addLine(): void
    {
        $this->form->lineItems[] = [
            'id' => (string) Str::uuid(),
            'description' => '',
            'quantity' => 1,
            'unit_price' => 0,
        ];
    }

    public function removeLine(int $index): void
    {
        unset($this->form->lineItems[$index]);

        $this->form->lineItems = array_values($this->form->lineItems);
    }

    public function nextStep(): void
    {
        match ($this->step) {
            1 => $this->form->validateOnly('customer_id'),
            2 => $this->validateLineItems(),
            default => null,
        };

        $this->step = min($this->step + 1, 3);
    }

    /**
     * Validate every field of the line items, so the step is not left with
     * an incomplete line.
     */
    protected function validateLineItems(): void
    {
        foreach (['lineItems.*.description', 'lineItems.*.quantity', 'lineItems.*.unit_price'] as $field) {
            $this->form->validateOnly($field);
        }
    }

    /**
     * Errors that are not visible in the current step, so the user is told
     * what is missing instead of pressing a button that does nothing.
     *
     * @return list<string>
     */
    #[Computed]
    public function hiddenErrorMessages(): array
    {
        $messages = [];

        foreach ($this->getErrorBag()->getMessages() as $key => $errors) {
            if ($this->isErrorVisible($key)) {
                continue;
            }

            foreach ($errors as $error) {
                $messages[] = $error;
            }
        }

        return array_values(array_unique($messages));
    }

    /**
     * Whether the field of an error is rendered in the current step.
     */
    protected function isErrorVisible(string $key): bool
    {
        // Errors raised by the services are never bound to a field.
        if (! str_starts_with($key, 'form.') && ! str_starts_with($key, 'customerForm.')) {
            return false;
        }

        return match ($this->step) {
            1 => str_starts_with($key, 'form.customer_id') || str_starts_with($key, 'customerForm.'),
            2 => str_starts_with($key, 'form.lineItems'),
            default => ! str_starts_with($key, 'form.lineItems') && ! str_starts_with($key, 'form.customer_id'),
        };
    }

    public function previousStep(): void
    {
        $this->step = max($this->step - 1, 1);
    }

    /**
     * Jump back to the line items from the review step, so the amounts of a
     * corrective invoice can be changed without walking the whole form.
     */
    public function editLineItems(): void
    {
        $this->step = 2;
    }

    public function saveDraft(): void
    {
        $this->persistDraft();

        $this->toast()->success(__('The invoice has been saved as a draft.'))->send();
    }

    /**
     * Preview the invoice document before issuing it.
     *
     * The form is saved as a draft first, so the preview shows exactly the
     * data that will be issued. Drafts never consume a number.
     */
    public function preview(): void
    {
        $invoice = $this->persistDraft();

        $this->previewVersion++;

        $this->previewUrl = route('invoices.preview', [
            'invoice' => $invoice,
            'number' => filled($this->form->full_number) ? $this->form->full_number : $this->suggestedFullNumber,
            'version' => $this->previewVersion,
        ]);

        $this->openModal('invoice-preview');
    }

    /**
     * Save the form as a draft, without validating or consuming a number.
     */
    private function persistDraft(): Invoice
    {
        $this->authorize('create', Invoice::class);

        $invoice = $this->form->persist(Auth::user()->currentTeam, validateFullNumber: false);

        $this->form->setInvoice($invoice);

        return $invoice;
    }

    public function issue(): void
    {
        $this->authorize('create', Invoice::class);

        $invoice = $this->form->persist(Auth::user()->currentTeam);

        if (Gate::forUser(Auth::user())->denies('issue', $invoice)) {
            $this->addError('invoice', __('You have reached the monthly invoice limit of your plan.'));

            return;
        }

        app(InvoiceIssuanceService::class)->issue(
            $invoice,
            Auth::user(),
            filled($this->form->full_number) ? $this->form->full_number : null,
        );

        $this->redirect(route('invoices.show', $invoice), navigate: true);
    }
}; ?>

<div>
    <x-page-header
        :back="['href' => $this->form->invoice ? route('invoices.show', $this->form->invoice) : route('invoices'), 'label' => __('Invoices')]"
        :title="$this->form->invoice?->isRectificative() ? __('Corrective invoice') : ($this->form->invoice ? __('Edit invoice') : __('New invoice'))"
        :subtitle="__('Step :step of 3', ['step' => $this->step])"
        :back-desktop="(bool) $this->form->invoice"
    >
        <x-ts-button :href="route('tools.calculator')" variant="subtle" icon="calculator" wire:navigate>
            {{ __('Calculate your rate') }}
        </x-ts-button>
    </x-page-header>

    @if ($this->prefilledFromCalculator)
        <x-ts-callout icon="calculator" variant="outline" class="mt-6">
            <x-ts-callout-text>
                {{ __('The line item and taxes were filled with the recommended price of your calculator. Review them before issuing the invoice.') }}
            </x-ts-callout-text>
        </x-ts-callout>
    @endif

    @if ($this->form->invoice && ! $this->form->invoice->isRectificative())
        <x-ts-callout icon="information-circle" variant="outline" class="mt-6">
            <x-ts-callout-text>
                {{ __('You are editing a draft invoice. It keeps no number until you issue it.') }}
            </x-ts-callout-text>
        </x-ts-callout>
    @endif

    @if ($this->form->invoice?->payments->isNotEmpty())
        <x-ts-callout icon="information-circle" variant="outline" class="mt-6">
            <x-ts-callout-text>
                {{ __('This invoice was created from a payment. A payment does not replace the invoice: it is issued by the photographer.') }}
            </x-ts-callout-text>
        </x-ts-callout>
    @endif

    @if ($this->form->invoice?->isRectificative())
        <x-ts-callout icon="information-circle" variant="outline" class="mt-6">
            <x-ts-callout-text>
                {{ __('This is a corrective invoice of :number.', ['number' => $this->form->invoice->rectifiesInvoice?->full_number]) }}
                @if (filled($this->form->invoice->rectification_reason))
                    {{ __('Reason: :reason', ['reason' => $this->form->invoice->rectification_reason]) }}
                @endif
            </x-ts-callout-text>
        </x-ts-callout>

        @if ($this->originalTotal !== null)
            <x-ts-callout icon="pencil-square" variant="outline" class="mt-4">
                <x-ts-callout-text>
                    {{ __('The original invoice totals :total. Change the line items or the discount so this corrective invoice carries the corrected amount, then issue it.', [
                        'total' => $this->money($this->originalTotal).' '.$this->settings->currency,
                    ]) }}
                </x-ts-callout-text>
            </x-ts-callout>
        @endif
    @endif

    @if ($this->selectedCustomer() && $this->missingCustomerFields() !== [])
        <x-ts-callout icon="exclamation-triangle" variant="outline" class="mt-6">
            <x-ts-callout-heading>{{ __('The client is missing fiscal data') }}</x-ts-callout-heading>
            <x-ts-callout-text>
                {{ __('A complete invoice needs the legal name, the tax ID and the address of the client.') }}
            </x-ts-callout-text>
            <x-slot name="actions">
                <x-ts-button variant="primary" wire:click="editCustomer">
                    {{ __('Complete the client data') }}
                </x-ts-button>
            </x-slot>
        </x-ts-callout>
    @endif

    <div class="mt-8 grid gap-2 sm:grid-cols-3">
        @foreach ([1 => __('Client'), 2 => __('Line items'), 3 => __('Review and issue')] as $index => $label)
            <div @class([
                'rounded-lg border px-3 py-2 text-sm',
                'border-zinc-200 bg-white text-zinc-500 dark:border-white/10 dark:bg-white/5' => $this->step !== $index,
                'border-brand-green/50 bg-brand-green/10 font-medium text-brand-ink dark:border-brand-green/40 dark:bg-brand-green/10 dark:text-white' => $this->step === $index,
            ])>
                <span class="font-medium">{{ $index }}.</span> {{ $label }}
            </div>
        @endforeach
    </div>

    @if ($this->hiddenErrorMessages !== [])
        <x-ts-callout icon="exclamation-triangle" variant="danger" class="mt-6">
            <x-ts-callout-text>
                @foreach ($this->hiddenErrorMessages as $hiddenError)
                    <div>{{ $hiddenError }}</div>
                @endforeach
            </x-ts-callout-text>
        </x-ts-callout>
    @endif

    @if ($this->step === 1)
        <section class="mt-8">
            <x-ts-input
                wire:model.live.debounce.300ms="customerSearch"
                :label="__('Search a client')"
                icon="magnifying-glass"
            />

            <div class="mt-4 space-y-2">
                @forelse ($this->customers as $customer)
                    <button
                        type="button"
                        wire:key="customer-{{ $customer->id }}"
                        wire:click="selectCustomer({{ $customer->id }})"
                        class="flex w-full items-center justify-between rounded-lg border border-zinc-200 px-4 py-3 text-left text-sm transition hover:bg-zinc-50 dark:border-white/10 dark:hover:bg-white/5"
                    >
                        <span>
                            <span class="font-medium">{{ $customer->legal_name ?: $customer->name }}</span>
                            @if ($customer->tax_id)
                                <span class="ms-2 text-zinc-500">{{ $customer->tax_id }}</span>
                            @endif
                            @if ($customer->missing_fiscal_data)
                                <x-ts-badge color="yellow" inset size="sm" class="ms-2">
                                    {{ __('Missing fiscal data') }}
                                </x-ts-badge>
                            @endif
                        </span>
                        <x-icon name="chevron-right" class="size-4 text-zinc-400" />
                    </button>
                @empty
                    <p class="text-sm text-zinc-500">{{ __('No clients found.') }}</p>
                @endforelse
            </div>

            <x-ts-button variant="primary" class="btn-ink mt-6" icon="plus" wire:click="addCustomer">
                {{ __('Add a new client') }}
            </x-ts-button>
        </section>
    @elseif ($this->step === 2)
        <section class="mt-8">
            <div class="space-y-3">
                @foreach ($this->form->lineItems as $index => $lineItem)
                    <div wire:key="line-item-{{ $lineItem['id'] ?? $index }}" class="grid gap-3 rounded-xl border border-zinc-200 bg-white p-4 shadow-xs sm:grid-cols-[1fr_6rem_8rem_auto] dark:border-white/10 dark:bg-white/5">
                        <x-ts-input
                            wire:model="form.lineItems.{{ $index }}.description"
                            :label="__('Description')"
                        />
                        <x-ts-input
                            wire:model.live.debounce.400ms="form.lineItems.{{ $index }}.quantity"
                            :label="__('Qty')"
                            type="number"
                            step="0.01"
                            min="0"
                        />
                        <x-ts-input
                            wire:model.live.debounce.400ms="form.lineItems.{{ $index }}.unit_price"
                            :label="__('Price')"
                            type="number"
                            step="0.01"
                            min="0"
                        />
                        <x-ts-button
                            variant="ghost"
                            icon="trash"
                            class="sm:mt-6"
                            :disabled="count($this->form->lineItems) <= 1"
                            :aria-label="__('Remove line item')"
                            wire:click="removeLine({{ $index }})"
                        />
                    </div>
                @endforeach
            </div>

            <div class="mt-4 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <x-ts-button variant="primary" class="btn-ink" icon="plus" wire:click="addLine">
                    {{ __('Add line item') }}
                </x-ts-button>

                <div class="rounded-lg border border-zinc-200 bg-white px-4 py-3 text-sm shadow-xs dark:border-white/10 dark:bg-white/5">
                    <span class="text-zinc-500">{{ __('Subtotal') }}:</span>
                    <span class="font-semibold">{{ $this->money($this->summary()['subtotal']) }} {{ $this->settings->currency }}</span>
                </div>
            </div>

            @if ($this->keepsOriginalAmount)
                <x-ts-callout icon="exclamation-triangle" variant="outline" class="mt-4">
                    <x-ts-callout-text>
                        {{ __('The original invoice totals :total. If the correction changes the amount, edit the line items before issuing it.', [
                            'total' => $this->money((float) $this->originalTotal).' '.$this->settings->currency,
                        ]) }}
                    </x-ts-callout-text>
                </x-ts-callout>
            @endif
        </section>
    @else
        <section class="mt-8 grid gap-8 lg:grid-cols-2">
            <div class="space-y-4">
                <x-ts-select
                    wire:model="form.invoice_type"
                    :label="__('Invoice type')"
                    :disabled="$this->form->invoice?->isRectificative() ?? false"
                    :description="$this->form->invoice?->isRectificative() ? __('A corrective invoice keeps the type of the original invoice.') : null"
                >
                    <option value="full">{{ __('Complete invoice') }}</option>
                    <option value="simplified">{{ __('Simplified invoice') }}</option>
                </x-ts-select>

                @if ($this->form->invoice_type === 'simplified')
                    <x-ts-callout icon="information-circle" variant="outline">
                        <x-ts-callout-text>
                            {{ __('A simplified invoice does not identify the client and is limited to :limit euros.', [
                                'limit' => number_format((float) $this->settings->simplified_invoice_limit, 2, ',', '.'),
                            ]) }}
                        </x-ts-callout-text>
                    </x-ts-callout>
                @endif

                <div class="grid gap-4 sm:grid-cols-2">
                    <x-ts-input wire:model.live="form.issue_date" :label="__('Issue date')" type="date" />
                    <x-ts-input wire:model="form.due_date" :label="__('Due date')" type="date" />
                </div>

                <div class="rounded-xl border border-zinc-200 bg-white p-4 shadow-xs dark:border-white/10 dark:bg-white/5">
                    <div class="flex items-center justify-between gap-4">
                        <div>
                            <x-ts-label>{{ __('Invoice number') }}</x-ts-label>
                            <div class="mt-1 font-mono text-lg">
                                {{ filled($this->form->full_number) ? $this->form->full_number : $this->suggestedFullNumber }}
                            </div>
                            <div class="mt-1 text-xs text-zinc-500">
                                {{ __('Suggested: :number', ['number' => $this->suggestedFullNumber]) }}
                            </div>
                        </div>

                        <x-ts-modal-trigger name="edit-invoice-number">
                            <x-ts-button size="sm" variant="outline" icon="pencil-square">
                                {{ __('Edit') }}
                            </x-ts-button>
                        </x-ts-modal-trigger>
                    </div>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <x-ts-select wire:model.live="form.vat_percent" :label="__('VAT rate')">
                        @foreach (config('invoices.vat_rates') as $rate)
                            <option value="{{ $rate }}"><x-vat-rate-label :rate="$rate" /></option>
                        @endforeach
                    </x-ts-select>

                    <x-ts-input wire:model.live.debounce.500ms="form.irpf_percent" :label="__('IRPF withholding')" type="number" step="0.01" min="0" max="100" />
                </div>

                <x-ts-checkbox
                    wire:model.live="form.apply_irpf"
                    :label="__('Apply IRPF withholding')"
                    :description="__('The withholding is deducted from the amount the client pays.')"
                />

                @if ((float) $this->form->vat_percent === 0.0)
                    <x-ts-input
                        wire:model.live.debounce.500ms="form.vat_exemption_reason"
                        :label="__('Reason for the exemption')"
                        :description="__('An exempt invoice must state why it has no VAT. For example: «Operación exenta por el artículo 20 de la LIVA».')"
                        placeholder="{{ __('Exempt operation') }}"
                    />
                @endif

                @if ($this->settings->country === 'ES' && $this->settings->currency !== 'EUR')
                    <x-ts-input
                        wire:model="form.exchange_rate"
                        :label="__('Exchange rate to euros')"
                        type="number"
                        step="0.000001"
                        min="0"
                        :description="__('Used to express the VAT in euros.')"
                    />
                @endif

            </div>

            <div>
                <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-white/10 dark:bg-white/5">
                    <x-ts-heading level="3" size="sm">{{ __('Summary') }}</x-ts-heading>

                    <dl class="mt-4 space-y-2 text-sm">
                        <div class="flex justify-between">
                            <dt class="text-zinc-500">{{ __('Subtotal') }}</dt>
                            <dd>{{ $this->money($this->summary()['subtotal']) }} {{ $this->settings->currency }}</dd>
                        </div>
                        @if ($this->summary()['discount_total'] > 0)
                            <div class="flex justify-between">
                                <dt class="text-zinc-500">{{ __('Discount') }}</dt>
                                <dd>-{{ $this->money($this->summary()['discount_total']) }}</dd>
                            </div>
                        @endif
                        <div class="flex justify-between">
                            <dt class="text-zinc-500">{{ __('Taxable base') }}</dt>
                            <dd>{{ $this->money($this->summary()['base_amount']) }}</dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-zinc-500">{{ __('VAT') }}</dt>
                            <dd>{{ $this->money($this->summary()['vat_amount']) }}</dd>
                        </div>
                        @if ($this->form->apply_irpf)
                            <div class="flex justify-between">
                                <dt class="text-zinc-500">{{ __('IRPF withheld') }}</dt>
                                <dd>-{{ $this->money($this->summary()['irpf_amount']) }}</dd>
                            </div>
                        @endif
                        <div class="flex justify-between border-t border-zinc-200 pt-2 text-base font-semibold dark:border-white/10">
                            <dt>{{ $this->form->apply_irpf ? __('Amount to pay') : __('Total') }}</dt>
                            <dd>{{ $this->money($this->form->apply_irpf ? $this->summary()['amount_due'] : $this->summary()['total']) }} {{ $this->settings->currency }}</dd>
                        </div>

                        @if ($this->originalTotal !== null)
                            <div class="flex justify-between border-t border-zinc-200 pt-2 dark:border-white/10">
                                <dt class="text-zinc-500">{{ __('Original invoice') }}</dt>
                                <dd>{{ $this->money($this->originalTotal) }} {{ $this->settings->currency }}</dd>
                            </div>
                            <div class="flex justify-between">
                                <dt class="text-zinc-500">{{ __('Difference') }}</dt>
                                <dd class="font-semibold">
                                    {{ $this->amountDifference > 0 ? '+' : '' }}{{ $this->money($this->amountDifference) }} {{ $this->settings->currency }}
                                </dd>
                            </div>
                        @endif
                    </dl>

                    @if ($this->keepsOriginalAmount)
                        <x-ts-callout icon="exclamation-triangle" variant="outline" class="mt-4">
                            <x-ts-callout-text>
                                {{ __('This amount is the same as the original invoice. If the correction changes the amount, edit the line items or the discount before issuing it.') }}
                            </x-ts-callout-text>
                        </x-ts-callout>
                    @endif
                </div>

                <div class="mt-4 space-y-4 rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-white/10 dark:bg-white/5">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-ts-select wire:model.live="form.discount_type" :label="__('Discount')">
                            <option value="">{{ __('No discount') }}</option>
                            <option value="percentage">{{ __('Percentage') }}</option>
                            <option value="fixed">{{ __('Fixed amount') }}</option>
                        </x-ts-select>

                        <x-ts-input wire:model.live.debounce.500ms="form.discount_amount" :label="__('Discount amount')" type="number" step="0.01" min="0" />
                    </div>

                    <x-ts-textarea wire:model="form.payment_terms" :label="__('Payment terms')" rows="2" />
                    <x-ts-textarea wire:model="form.notes" :label="__('Invoice footer')" rows="2" />
                </div>

                @unless ($this->canIssue)
                    <x-ts-callout icon="exclamation-triangle" variant="outline" class="mt-4">
                        <x-ts-callout-heading>{{ __('Monthly limit reached') }}</x-ts-callout-heading>
                        <x-ts-callout-text>{{ __('Your plan allows one invoice per month. Upgrade to issue more invoices.') }}</x-ts-callout-text>
                        <x-slot name="actions">
                            <x-ts-button variant="primary" :href="route('subscribe')">{{ __('Upgrade') }}</x-ts-button>
                        </x-slot>
                    </x-ts-callout>
                @endunless
            </div>
        </section>
    @endif

    <div class="mt-8 flex items-center justify-between gap-3">
        <x-ts-button variant="ghost" wire:click="previousStep" :disabled="$this->step === 1">
            {{ __('Back') }}
        </x-ts-button>

        <div class="flex items-center gap-3">
            @if ($this->step === 3 && $this->form->invoice?->isRectificative())
                <x-ts-button variant="outline" icon="pencil-square" wire:click="editLineItems">
                    {{ __('Change the amounts') }}
                </x-ts-button>
            @endif

            <x-ts-button variant="primary" class="btn-ink" wire:click="saveDraft">{{ __('Save draft') }}</x-ts-button>

            @if ($this->step < 3)
                <x-ts-button variant="primary" wire:click="nextStep">{{ __('Continue') }}</x-ts-button>
            @else
                <x-ts-button variant="outline" icon="eye" wire:click="preview">
                    {{ __('Preview') }}
                </x-ts-button>

                <x-ts-button variant="primary" wire:click="issue" :disabled="! $this->canIssue">
                    {{ __('Issue') }}
                </x-ts-button>
            @endif
        </div>
    </div>

    <x-ts-modal name="invoice-preview" size="full" variant="bare">
        <div class="flex flex-col gap-4 p-4" style="height: calc(100vh - 2rem); height: calc(100dvh - 2rem);">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <x-ts-heading size="lg">{{ __('Invoice preview') }}</x-ts-heading>
                    <x-ts-subheading>
                        {{ __('This is a preview. The invoice is still a draft and has not been issued.') }}
                    </x-ts-subheading>
                </div>

                <x-ts-modal-close>
                    <x-ts-button variant="primary">{{ __('Close') }}</x-ts-button>
                </x-ts-modal-close>
            </div>

            @if ($previewUrl)
                <iframe
                    src="{{ $previewUrl }}"
                    title="{{ __('Invoice preview') }}"
                    class="min-h-0 w-full flex-1 rounded-lg border border-zinc-200 bg-white dark:border-white/10"
                ></iframe>
            @endif
        </div>
    </x-ts-modal>

    <x-ts-modal name="edit-invoice-number" class="w-full sm:max-w-lg">
        <div class="space-y-6">
            <div>
                <x-ts-heading size="lg">{{ __('Invoice number') }}</x-ts-heading>
                <x-ts-subheading>
                    {{ __('Leave it empty to use the suggested number. The number is assigned only when you issue the invoice.') }}
                </x-ts-subheading>
            </div>

            <x-ts-input
                wire:model.live="form.full_number"
                :label="__('Invoice number')"
                :placeholder="$this->suggestedFullNumber"
            />

            <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-zinc-500">
                <span>{{ __('Suggested: :number', ['number' => $this->suggestedFullNumber]) }}</span>

                @if ($this->lastInvoice)
                    <span>·</span>

                    <x-ts-tooltip content="{{ $this->lastInvoice->full_number.' · '.($this->lastInvoice->customer?->name ?? __('No client')).' · '.$this->lastInvoice->issue_date?->format('Y-m-d') }}">
                        <x-ts-link :href="route('invoices.show', $this->lastInvoice)" wire:navigate>
                            {{ __('Last invoice: :number', ['number' => $this->lastInvoice->full_number]) }}
                        </x-ts-link>
                    </x-ts-tooltip>
                @endif
            </div>

            @if ($this->fullNumberWarning)
                <x-ts-callout icon="exclamation-triangle" variant="outline">
                    <x-ts-callout-text>{{ $this->fullNumberWarning }}</x-ts-callout-text>
                </x-ts-callout>
            @endif

            <div class="flex justify-end">
                <x-ts-modal-close>
                    <x-ts-button variant="primary">{{ __('Close') }}</x-ts-button>
                </x-ts-modal-close>
            </div>
        </div>
    </x-ts-modal>

    <x-ts-modal name="customer" class="w-full sm:max-w-lg">
        <form wire:submit="saveCustomer" class="space-y-6">
            <div>
                <x-ts-heading size="lg">
                    {{ $this->editingCustomer ? __('Edit client') : __('Add a new client') }}
                </x-ts-heading>
                <x-ts-subheading>{{ __('Please enter your client details.') }}</x-ts-subheading>
            </div>
            <x-customer-form-fields prefix="customerForm" />
            <div class="flex">
                <x-ts-spacer />
                <x-ts-button type="submit" variant="primary">{{ __('Save') }}</x-ts-button>
            </div>
        </form>
    </x-ts-modal>
</div>
