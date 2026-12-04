<?php

use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\User;
use App\Services\InvoiceIssuanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake(config('picstome.disk'));

    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;
    InvoiceSetting::factory()->for($this->team)->create();
    $this->issuance = app(InvoiceIssuanceService::class);
});

it('cancels a wrong corrective invoice with a zero corrective in a dry run', function () {
    $original = $this->issuance->issue(draftInvoice($this->team, ['total' => 300]));

    $corrective = $this->issuance->issue(draftInvoice($this->team, [
        'total' => 300,
        'rectifies_invoice_id' => $original->id,
        'rectification_type' => Invoice::RECTIFICATION_SUBSTITUTION,
        'rectification_reason' => 'Wrong amount',
    ]));

    $this->artisan('invoices:cancel', [
        'reference' => $corrective->full_number,
        '--reason' => 'Work not done',
        '--dry-run' => true,
    ])->assertSuccessful();

    expect($corrective->fresh()->rectifications()->exists())->toBeFalse();
});

it('cancels a wrong corrective invoice with a zero corrective', function () {
    $original = $this->issuance->issue(draftInvoice($this->team, ['total' => 300]));

    $corrective = $this->issuance->issue(draftInvoice($this->team, [
        'total' => 300,
        'rectifies_invoice_id' => $original->id,
        'rectification_type' => Invoice::RECTIFICATION_SUBSTITUTION,
        'rectification_reason' => 'Wrong amount',
    ]));

    $this->artisan('invoices:cancel', [
        'reference' => $corrective->full_number,
        '--reason' => 'Work not done',
        '--force' => true,
    ])->assertSuccessful();

    $cancellation = $corrective->fresh()->rectification;

    expect($cancellation)->not->toBeNull()
        ->and((float) $cancellation->total)->toBe(0.0)
        ->and($cancellation->rectification_reason)->toBe('Work not done')
        ->and($cancellation->paid_at)->toBeNull()
        ->and($original->fresh()->invoiceInForce()->id)->toBe($cancellation->id)
        ->and($original->fresh()->isPaid())->toBeTrue()
        ->and($original->fresh()->pendingAmount())->toBe(0.0);
});

it('requires a reason to cancel an invoice', function () {
    $invoice = $this->issuance->issue(draftInvoice($this->team));

    $this->artisan('invoices:cancel', [
        'reference' => $invoice->full_number,
        '--force' => true,
    ])->assertFailed();

    expect($invoice->fresh()->rectifications()->exists())->toBeFalse();
});

it('refuses an invoice that already has a corrective', function () {
    $original = $this->issuance->issue(draftInvoice($this->team));

    $this->issuance->issue(draftInvoice($this->team, [
        'rectifies_invoice_id' => $original->id,
        'rectification_type' => Invoice::RECTIFICATION_SUBSTITUTION,
        'rectification_reason' => 'Wrong amount',
    ]));

    $this->artisan('invoices:cancel', [
        'reference' => $original->full_number,
        '--reason' => 'Work not done',
        '--force' => true,
    ])->assertFailed();

    expect($original->fresh()->rectifications()->count())->toBe(1);
});
