<?php

use App\Models\Invoice;
use App\Models\InvoiceEvent;
use App\Models\InvoiceSetting;
use App\Models\Payment;
use App\Models\User;
use App\Services\InvoiceFromPaymentService;
use App\Services\InvoiceIssuanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Invoice PDFs are written to the configured disk; without this the
    // suite writes to the real S3 bucket.
    Storage::fake(config('picstome.disk'));

    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;
    $this->team->update(['monthly_invoice_limit' => 10]);
    $this->settings = InvoiceSetting::factory()->for($this->team)->create();
    $this->issuance = app(InvoiceIssuanceService::class);
});

it('shows an issued invoice', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->assertHasNoErrors()
        ->assertSee($invoice->full_number)
        ->assertSee('Issued')
        ->assertSee('Online invoice')
        ->assertSee('Download PDF')
        ->assertSee(route('customers.show', $invoice->customer), false)
        ->assertSee('Verified');
});

it('does not show an invoice of another team', function () {
    $otherTeam = User::factory()->withPersonalTeam()->create()->currentTeam;

    $invoice = $this->issuance->issue(draftInvoice($otherTeam));

    $this->actingAs($this->user)
        ->get(route('invoices.show', $invoice))
        ->assertForbidden();
});

it('revokes the public link', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->call('revokeLink')
        ->assertHasNoErrors();

    $invoice = $invoice->fresh();

    expect($invoice->public_token)->toBeNull()
        ->and($invoice->public_token_revoked_at)->not->toBeNull()
        ->and($invoice->events()->pluck('event'))->toContain(InvoiceEvent::LINK_REVOKED);
});

it('generates a new link after deactivating it', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));
    $oldToken = $invoice->public_token;

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->call('revokeLink')
        ->assertHasNoErrors();

    expect($invoice->fresh()->public_token)->toBeNull();

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice->fresh()])
        ->call('regenerateLink')
        ->assertHasNoErrors();

    $invoice = $invoice->fresh();

    expect($invoice->public_token)->toHaveLength(40)
        ->and($invoice->public_token)->not->toBe($oldToken)
        ->and($invoice->public_token_revoked_at)->toBeNull()
        ->and($invoice->events()->pluck('event'))->toContain(InvoiceEvent::LINK_REGENERATED);

    $this->get('/i/'.$invoice->public_token)->assertOk();
    $this->get('/i/'.$oldToken)->assertNotFound();
});

it('opens the corrective invoice on the line items so the amounts can be changed', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->submit([
            'rectificationReason' => 'Wrong amount',
        ], 'rectify')
        ->assertHasNoErrors()
        ->assertRedirect(route('invoices.create', [
            'invoice' => $this->team->invoices()->where('rectifies_invoice_id', $invoice->id)->first()->ulid,
        ]));

    $rectificative = $this->team->invoices()->where('rectifies_invoice_id', $invoice->id)->first();

    expect($rectificative)->not->toBeNull()
        ->and($rectificative->status)->toBe(Invoice::STATUS_DRAFT)
        ->and($rectificative->rectification_type)->toBe(Invoice::RECTIFICATION_SUBSTITUTION)
        ->and($rectificative->rectification_reason)->toBe('Wrong amount')
        ->and($rectificative->customer_id)->toBe($invoice->customer_id)
        ->and((float) $rectificative->total)->toBe((float) $invoice->total)
        ->and($invoice->fresh()->status)->toBe(Invoice::STATUS_ISSUED);
});

it('opens a corrective draft on the line items step', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->submit([
            'rectificationReason' => 'Wrong amount',
        ], 'rectify');

    $rectificative = $this->team->invoices()->where('rectifies_invoice_id', $invoice->id)->first();

    Livewire::withQueryParams(['invoice' => $rectificative->ulid])
        ->actingAs($this->user)
        ->test('pages::invoices.create')
        ->assertSet('step', 2)
        ->assertSet('form.lineItems.0.unit_price', 100)
        ->assertSee('The original invoice totals');
});

it('issues the corrective invoice with a changed amount', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->submit([
            'rectificationReason' => 'Wrong amount',
        ], 'rectify');

    $rectificative = $this->team->invoices()->where('rectifies_invoice_id', $invoice->id)->first();

    Livewire::withQueryParams(['invoice' => $rectificative->ulid])
        ->actingAs($this->user)
        ->test('pages::invoices.create')
        ->submit([
            'form.lineItems.0.unit_price' => 50,
        ], 'nextStep')
        ->assertSet('step', 3)
        ->assertSee('Difference')
        ->call('issue')
        ->assertHasNoErrors();

    $rectificative = $rectificative->fresh();

    expect((float) $rectificative->total)->toBe(60.5)
        ->and($rectificative->status)->toBe(Invoice::STATUS_ISSUED)
        ->and($rectificative->series)->toBe('R')
        ->and($rectificative->full_number)->toBe('R-'.now()->year.'-0001')
        ->and($rectificative->pdf_path)->not->toBeNull()
        ->and((float) $rectificative->rectified_amount)->toBe(-60.5)
        ->and($invoice->fresh()->status)->toBe(Invoice::STATUS_RECTIFIED);
});

it('issues the corrective invoice with the same amounts on demand', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->submit([
            'rectificationReason' => 'Wrong client name',
        ], 'rectifyWithoutChanges')
        ->assertHasNoErrors();

    $rectificative = $this->team->invoices()->where('rectifies_invoice_id', $invoice->id)->first();

    expect($rectificative->status)->toBe(Invoice::STATUS_ISSUED)
        ->and((float) $rectificative->total)->toBe((float) $invoice->total)
        ->and($rectificative->pdf_path)->not->toBeNull()
        ->and($invoice->fresh()->status)->toBe(Invoice::STATUS_RECTIFIED);
});

it('cancels an invoice with a zero corrective invoice', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team, ['total' => 300]));

    $component = Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->submit([
            'cancellationReason' => 'Work not done',
        ], 'cancel')
        ->assertHasNoErrors();

    $corrective = $invoice->fresh()->rectification;

    expect($corrective)->not->toBeNull()
        ->and($corrective->status)->toBe(Invoice::STATUS_ISSUED)
        ->and((float) $corrective->total)->toBe(0.0)
        ->and((float) $corrective->base_amount)->toBe(0.0)
        ->and((float) $corrective->vat_amount)->toBe(0.0)
        ->and((float) $corrective->invoice_data['line_items'][0]['unit_price'])->toBe(0.0)
        ->and($corrective->rectification_reason)->toBe('Work not done')
        ->and($corrective->paid_at)->toBeNull()
        ->and($invoice->fresh()->status)->toBe(Invoice::STATUS_RECTIFIED)
        ->and($invoice->fresh()->isPaid())->toBeTrue()
        ->and($invoice->fresh()->pendingAmount())->toBe(0.0);

    $component->assertRedirect(route('invoices.show', $corrective));
});

it('cancels a wrong corrective invoice with another zero corrective', function () {
    $original = $this->issuance->issue(draftInvoice($this->team, ['total' => 300]));

    $corrective = $this->issuance->issue(draftInvoice($this->team, [
        'total' => 300,
        'rectifies_invoice_id' => $original->id,
        'rectification_type' => Invoice::RECTIFICATION_SUBSTITUTION,
        'rectification_reason' => 'Wrong amount',
    ]));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $corrective->fresh()])
        ->submit([
            'cancellationReason' => 'Work not done',
        ], 'cancel')
        ->assertHasNoErrors();

    $cancellation = $corrective->fresh()->rectification;

    expect($cancellation)->not->toBeNull()
        ->and((float) $cancellation->total)->toBe(0.0)
        ->and($original->fresh()->invoiceInForce()->id)->toBe($cancellation->id)
        ->and($original->fresh()->isPaid())->toBeTrue()
        ->and($original->fresh()->pendingAmount())->toBe(0.0);
});

it('requires a reason to cancel an invoice', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->submit([
            'cancellationReason' => '',
        ], 'cancel')
        ->assertHasErrors('cancellationReason');

    expect($invoice->fresh()->rectifications()->exists())->toBeFalse();
});

it('lets the user edit the full number of a corrective invoice', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->submit([
            'rectificationReason' => 'Wrong amount',
        ], 'rectify')
        ->assertHasNoErrors();

    $rectificative = $this->team->invoices()->where('rectifies_invoice_id', $invoice->id)->first();

    expect($rectificative->full_number)->toBeNull();

    Livewire::withQueryParams(['invoice' => $rectificative->ulid])
        ->actingAs($this->user)
        ->test('pages::invoices.create')
        ->submit([
            'form.full_number' => 'R-'.now()->year.'-0099',
        ], 'issue')
        ->assertHasNoErrors();

    expect($rectificative->fresh()->full_number)->toBe('R-'.now()->year.'-0099')
        ->and($rectificative->fresh()->status)->toBe(Invoice::STATUS_ISSUED);
});

it('copies the exchange rate to the corrective invoice', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team, [
        'currency' => 'USD',
        'exchange_rate' => 0.92,
        'exchange_rate_date' => now()->toDateString(),
    ]));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->submit([
            'rectificationReason' => 'Wrong amount',
        ], 'rectify')
        ->assertHasNoErrors();

    $rectificative = $this->team->invoices()->where('rectifies_invoice_id', $invoice->id)->first();

    expect((float) $rectificative->exchange_rate)->toBe(0.92)
        ->and($rectificative->exchange_rate_date->toDateString())->toBe(now()->toDateString());
});

it('does not offer to rectify an invoice that is already rectified', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->submit([
            'rectificationReason' => 'Wrong client name',
        ], 'rectifyWithoutChanges')
        ->assertHasNoErrors();

    expect($invoice->fresh()->status)->toBe(Invoice::STATUS_RECTIFIED)
        ->and($this->team->invoices()->where('rectifies_invoice_id', $invoice->id)->count())->toBe(1);
});

it('does not rectify an invoice twice while a corrective draft is pending', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->submit([
            'rectificationReason' => 'Wrong client name',
        ], 'rectify')
        ->assertHasNoErrors();

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice->fresh()])
        ->submit([
            'rectificationReason' => 'Another correction',
        ], 'rectify')
        ->assertHasErrors(['invoice' => 'This invoice has already been rectified.']);

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice->fresh()])
        ->submit([
            'rectificationReason' => 'Another correction',
        ], 'rectifyWithoutChanges')
        ->assertHasErrors(['invoice' => 'This invoice has already been rectified.']);

    expect($this->team->invoices()->where('rectifies_invoice_id', $invoice->id)->count())->toBe(1);
});

it('requires a reason to rectify an invoice', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->call('rectify')
        ->assertHasErrors(['rectificationReason' => 'required']);

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->call('rectifyWithoutChanges')
        ->assertHasErrors(['rectificationReason' => 'required']);

    expect($this->team->invoices()->where('rectifies_invoice_id', $invoice->id)->count())->toBe(0);
});

it('deletes a draft invoice', function () {
    $invoice = draftInvoice($this->team);

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->call('delete')
        ->assertHasNoErrors();

    expect(Invoice::whereKey($invoice->id)->exists())->toBeFalse();
});

it('does not show the public link of a draft invoice', function () {
    $invoice = draftInvoice($this->team);

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->assertDontSee('Online invoice')
        ->assertDontSee('Generate a new link');
});

it('duplicates an issued invoice and opens the form on its line items', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    $component = Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->assertSee('wire:click="duplicate"', false)
        ->call('duplicate')
        ->assertHasNoErrors();

    $draft = $this->team->invoices()->where('status', Invoice::STATUS_DRAFT)->first();

    expect($draft)->not->toBeNull()
        ->and($draft->customer_id)->toBe($invoice->customer_id);

    $component->assertRedirect(route('invoices.create', ['invoice' => $draft->ulid]));
});

it('does not offer to duplicate a draft invoice', function () {
    $invoice = draftInvoice($this->team);

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->assertDontSee('wire:click="duplicate"', false);
});

it('allows editing a draft invoice', function () {
    $invoice = draftInvoice($this->team);

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->assertSee(route('invoices.create', ['invoice' => $invoice->ulid]), false);
});

it('does not allow editing an issued invoice', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->assertDontSee(route('invoices.create', ['invoice' => $invoice->ulid]), false);
});

it('marks an issued invoice as paid and back as pending', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    $component = Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->assertSee('Payment pending')
        ->call('markAsPaid')
        ->assertHasNoErrors()
        ->assertSee('Paid');

    expect($invoice->fresh()->paid_at)->not->toBeNull()
        ->and($invoice->events()->pluck('event'))->toContain(InvoiceEvent::MARKED_PAID);

    $component->call('markAsPending')
        ->assertHasNoErrors()
        ->assertSee('Payment pending');

    expect($invoice->fresh()->paid_at)->toBeNull()
        ->and($invoice->events()->pluck('event'))->toContain(InvoiceEvent::MARKED_UNPAID);
});

it('does not offer the paid action for a corrective invoice', function () {
    $original = $this->issuance->issue(draftInvoice($this->team));

    $rectificative = $this->issuance->issue(draftInvoice($this->team, [
        'rectifies_invoice_id' => $original->id,
        'rectification_type' => Invoice::RECTIFICATION_SUBSTITUTION,
        'rectification_reason' => 'Wrong amount',
    ]));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $rectificative])
        ->assertDontSee('Mark as paid')
        ->assertDontSee('Payment pending')
        ->call('markAsPaid')
        ->assertStatus(403);

    expect($rectificative->fresh()->paid_at)->toBeNull();
});

it('keeps the payment status on the invoice rectified afterwards', function () {
    $original = $this->issuance->issue(draftInvoice($this->team));

    $this->issuance->issue(draftInvoice($this->team, [
        'rectifies_invoice_id' => $original->id,
        'rectification_type' => Invoice::RECTIFICATION_SUBSTITUTION,
        'rectification_reason' => 'Wrong amount',
    ]));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $original->fresh()])
        ->assertSee('Payment pending')
        ->assertSee('Mark as paid')
        ->call('markAsPaid')
        ->assertHasNoErrors()
        ->assertSee('Paid');

    expect($original->fresh()->paid_at)->not->toBeNull()
        ->and($original->events()->pluck('event'))->toContain(InvoiceEvent::MARKED_PAID);
});

it('uses the corrective amount for the paid and pending amounts', function () {
    $original = $this->issuance->issue(draftInvoice($this->team, ['total' => 300]));

    $this->issuance->issue(draftInvoice($this->team, [
        'total' => 180,
        'rectifies_invoice_id' => $original->id,
        'rectification_type' => Invoice::RECTIFICATION_SUBSTITUTION,
        'rectification_reason' => 'Wrong amount',
    ]));

    $component = Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $original->fresh()])
        ->assertSee('Payment pending')
        ->call('markAsPaid')
        ->assertHasNoErrors();

    expect($original->fresh()->totalInForce())->toBe(180.0)
        ->and($component->get('paidAmount'))->toBe(180.0)
        ->and($component->get('pendingAmount'))->toBe(0.0);
});

it('clears the pending amount when a deposit invoice is marked as paid', function () {
    // The reported case: a 300 € invoice with a 60 € deposit linked. The
    // photographer collected the remaining 240 € outside the app and marked
    // the invoice as paid. Before the fix the badge said "Paid" while the
    // amount block still showed 240 € pending.
    $invoice = $this->issuance->issue(draftInvoice($this->team, [
        'total' => 300,
        'amount_due' => 240,
    ]));

    Payment::factory()->for($this->team)->create([
        'invoice_id' => $invoice->id,
        'amount' => 6000,
        'currency' => 'EUR',
        'description' => 'Session exteriores · 1 feb. 2027 · Señal',
        'completed_at' => now(),
    ]);

    $component = Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice->fresh()]);

    expect($component->get('paidAmount'))->toBe(60.0)
        ->and($component->get('pendingAmount'))->toBe(240.0)
        ->and($component->get('amountPaidOutsidePayments'))->toBe(0.0);

    $component->call('markAsPaid')
        ->assertHasNoErrors()
        ->assertSee('Paid');

    expect($component->get('paidAmount'))->toBe(300.0)
        ->and($component->get('pendingAmount'))->toBe(0.0)
        ->and($component->get('amountPaidOutsidePayments'))->toBe(240.0);

    $component->assertSeeHtml('data-test="paid-outside-payments"');

    $invoice->refresh();

    expect($invoice->paidAmount())->toBe(300.0)
        ->and($invoice->pendingAmount())->toBe(0.0)
        ->and($invoice->amountCoveredByPayments())->toBe(60.0)
        ->and($invoice->amountPaidOutsidePayments())->toBe(240.0)
        ->and($invoice->isPaid())->toBeTrue();
});

it('keeps the manual paid mark reversible when payments do not cover the invoice', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team, ['total' => 300]));

    Payment::factory()->for($this->team)->create([
        'invoice_id' => $invoice->id,
        'amount' => 6000,
        'currency' => 'EUR',
        'completed_at' => now(),
    ]);

    $component = Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice->fresh()])
        ->call('markAsPaid')
        ->assertHasNoErrors();

    expect($invoice->fresh()->isSettledByPayments())->toBeFalse();

    $component->call('markAsPending')->assertHasNoErrors();

    expect($invoice->fresh()->paid_at)->toBeNull()
        ->and($invoice->fresh()->pendingAmount())->toBe(240.0);
});

it('counts an invoice as settled by payments only when they cover the total', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team, ['total' => 300]));

    Payment::factory()->for($this->team)->create([
        'invoice_id' => $invoice->id,
        'amount' => 6000,
        'currency' => 'EUR',
        'completed_at' => now(),
    ]);

    expect($invoice->fresh()->isSettledByPayments())->toBeFalse();

    Payment::factory()->for($this->team)->create([
        'invoice_id' => $invoice->id,
        'amount' => 24000,
        'currency' => 'EUR',
        'completed_at' => now(),
    ]);

    $invoice = $invoice->fresh();
    $invoice->load('payments');

    expect($invoice->isSettledByPayments())->toBeTrue()
        ->and($invoice->isPaid())->toBeTrue()
        ->and($invoice->pendingAmount())->toBe(0.0)
        ->and($invoice->amountPaidOutsidePayments())->toBe(0.0);
});

it('shows the payment card for a manually paid invoice without payments', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team, ['total' => 300]));

    $component = Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->call('markAsPaid')
        ->assertHasNoErrors();

    expect($component->get('paidAmount'))->toBe(300.0)
        ->and($component->get('pendingAmount'))->toBe(0.0)
        ->and($component->get('amountPaidOutsidePayments'))->toBe(300.0);

    $component->assertSeeHtml('data-test="paid-outside-payments"');
});

it('does not offer the paid action for a draft invoice', function () {
    $invoice = draftInvoice($this->team);

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->assertDontSee('Mark as paid')
        ->assertDontSee('Payment pending');
});

it('shows the email action of an issued invoice', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->assertSee('Email invoice')
        ->assertSee('mailto:', false);
});

it('does not show the email action of a draft invoice', function () {
    $invoice = draftInvoice($this->team);

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->assertDontSee('Email invoice')
        ->assertDontSee('mailto:', false);
});

it('does not show the email action when the public link is revoked', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->call('revokeLink')
        ->assertDontSee('mailto:', false);
});

it('shows the payments of the invoice and the pending amount', function () {
    $payment = Payment::factory()->for($this->team)->create([
        'amount' => 15000,
        'currency' => 'eur',
    ]);

    $invoice = app(InvoiceFromPaymentService::class)->createFromPayment($payment, $this->user);

    app(InvoiceIssuanceService::class)->issue($invoice, $this->user);

    Livewire::actingAs($this->user)
        ->test('pages::invoices.show', ['invoice' => $invoice])
        ->assertHasNoErrors()
        ->assertSee('Payments')
        ->assertSee('Paid')
        ->assertSee('Pending')
        ->assertSee('0.00');
});

it('hides the back link on desktop and shows it on mobile', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    $this->actingAs($this->user);

    $page = visit('/invoices/'.$invoice->ulid);
    $page->resize(1280, 800);

    $desktopBackLinks = waitForBrowserValue($page, <<<'JS'
        return {
            count: [...document.querySelectorAll('main a[href$="/invoices"]')]
                .filter((link) => link.getClientRects().length > 0)
                .length,
        }
    JS, 10000);

    expect($desktopBackLinks['count'])->toBe(0);

    $page->resize(375, 800);

    $mobileBackLinks = waitForBrowserValue($page, <<<'JS'
        return {
            count: [...document.querySelectorAll('main a[href$="/invoices"]')]
                .filter((link) => link.getClientRects().length > 0)
                .length,
        }
    JS, 10000);

    expect($mobileBackLinks['count'])->toBe(1);
})->group('browser');

it('hides the back link after navigating to a draft invoice from the list', function () {
    $invoice = draftInvoice($this->team);

    $this->actingAs($this->user);

    $page = visit('/invoices');
    $page->resize(1280, 800);
    $page->click('a.absolute[href$="/invoices/'.$invoice->ulid.'"]');
    $page->wait(0.8);

    $hiddenOnDesktop = waitForBrowserValue($page, <<<'JS'
        const back = document.querySelector('[data-page-header-back]')

        return back && back.offsetParent === null ? 1 : null;
    JS, 10000);

    expect($hiddenOnDesktop)->toBe(1);
})->group('browser');
