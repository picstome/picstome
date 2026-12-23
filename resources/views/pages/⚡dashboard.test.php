<?php

use App\Models\Gallery;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\Payment;
use App\Models\Photo;
use App\Models\PhotoComment;
use App\Models\Photoshoot;
use App\Models\User;
use App\Services\InvoiceIssuanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Issuing an invoice writes its PDF to the configured disk.
    Storage::fake(config('picstome.disk'));
});

it('allows users to dismiss a dashboard setup step', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;

    expect($team->dismissed_setup_steps)->toBeNull();

    $response = Livewire::actingAs($user)->test('pages::dashboard')
        ->call('dismissStep', 'portfolio');

    $response->assertHasNoErrors();

    $team->refresh();
    expect($team->dismissed_setup_steps)->toContain('portfolio');
});

it('shows the pro banner with a dismiss control to free users', function () {
    $user = User::factory()->withPersonalTeam()->create();

    Livewire::actingAs($user)->test('pages::dashboard')
        ->assertSee('data-test="pro-banner"', false)
        ->assertSee('data-test="pro-banner-dismiss"', false)
        ->assertSee('pro_banner_dismissed=1', false)
        ->assertSee('Upgrade to Pro');
});

it('hides the pro banner after it is dismissed', function () {
    $user = User::factory()->withPersonalTeam()->create();

    actingAs($user)
        ->withUnencryptedCookie('pro_banner_dismissed', '1')
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-test="pro-banner"', false);
});

it('shows setup progress based on completed steps', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;

    $team->update([
        'brand_logo_path' => 'branding/logo.png',
        'dismissed_setup_steps' => ['portfolio'],
    ]);

    Livewire::actingAs($user)->test('pages::dashboard')
        ->assertSee('Complete Your Account Setup')
        ->assertSee('1/5');
});

it('counts a text watermark as a configured setup step', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;

    $team->update([
        'brand_watermark_type' => 'text',
        'brand_watermark_text' => 'Acme Studio',
    ]);

    Livewire::actingAs($user)->test('pages::dashboard')
        ->assertSee('1/5');
});

it('counts the collected payments in the revenue of the last 30 days', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;

    Payment::factory()->for($team)->create(['amount' => 15000, 'completed_at' => now()->subDays(3)]);
    Payment::factory()->for($team)->create(['amount' => 25000, 'completed_at' => now()]);
    Payment::factory()->for($team)->create(['amount' => 90000, 'completed_at' => now()->subDays(40)]);

    Livewire::actingAs($user)->test('pages::dashboard')
        ->assertSee('€400.00');
});

it('counts an invoice marked as paid by hand in the revenue', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;
    InvoiceSetting::factory()->for($team)->create();

    $invoice = draftInvoice($team, ['total' => 605]);
    $invoice->status = Invoice::STATUS_ISSUED;
    $invoice->paid_at = now()->subDay();
    $invoice->save();

    Livewire::actingAs($user)->test('pages::dashboard')
        ->assertSee('€605.00');
});

it('does not count twice an invoice settled by a payment', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;
    InvoiceSetting::factory()->for($team)->create();

    $invoice = app(InvoiceIssuanceService::class)->issue(draftInvoice($team, ['total' => 121]));
    $invoice->update(['paid_at' => now()]);

    Payment::factory()->for($team)->create([
        'invoice_id' => $invoice->id,
        'amount' => 12100,
        'completed_at' => now(),
    ]);

    // The payment is the money that entered the account; the invoice it
    // settles is not added on top.
    Livewire::actingAs($user)->test('pages::dashboard')
        ->assertSee('€121.00')
        ->assertDontSee('€242.00');
});

it('counts a paid invoice rectified afterwards with the corrective amount', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;
    InvoiceSetting::factory()->for($team)->create();

    $issuance = app(InvoiceIssuanceService::class);

    $original = $issuance->issue(draftInvoice($team, ['total' => 500]));
    $original->update(['paid_at' => now()->subDay()]);

    $issuance->issue(draftInvoice($team, [
        'total' => 300,
        'rectifies_invoice_id' => $original->id,
        'rectification_type' => Invoice::RECTIFICATION_SUBSTITUTION,
        'rectification_reason' => 'Wrong amount',
    ]));

    Livewire::actingAs($user)->test('pages::dashboard')
        ->assertSee('€300.00')
        ->assertDontSee('€500.00');
});

it('keeps out of the revenue the invoices paid before the period', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;
    InvoiceSetting::factory()->for($team)->create();

    $invoice = draftInvoice($team, ['total' => 400]);
    $invoice->status = Invoice::STATUS_ISSUED;
    $invoice->paid_at = now()->subDays(45);
    $invoice->save();

    Livewire::actingAs($user)->test('pages::dashboard')
        ->assertSee('€0.00');
});

it('shows the latest gallery and its client activity', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;

    $gallery = Gallery::factory()->for($team)->shared()->create(['name' => 'Boda de Lucía y Marc']);
    $photo = Photo::factory()->for($gallery)->favorited()->create();
    PhotoComment::factory()->for($photo)->create();

    Livewire::actingAs($user)->test('pages::dashboard')
        ->assertSee('Boda de Lucía y Marc')
        ->assertSee('Shared')
        ->assertSee('1 favorite')
        ->assertSee('1 comment');
});

it('shows pending and overdue money when invoices are unpaid', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;
    InvoiceSetting::factory()->for($team)->create();

    $invoice = draftInvoice($team, ['total' => 121]);
    $invoice->status = Invoice::STATUS_ISSUED;
    $invoice->due_date = now()->subDay();
    $invoice->save();

    Livewire::actingAs($user)->test('pages::dashboard')
        ->assertSee('Pending')
        ->assertSee('€121.00')
        ->assertSee('Overdue');
});

it('offers the create actions when nothing is pending', function () {
    $user = User::factory()->withPersonalTeam()->create();

    Livewire::actingAs($user)->test('pages::dashboard')
        ->assertSee('No pending invoices')
        ->assertSee(route('invoices.create'), false)
        ->assertSee(route('galleries', ['create' => 1]), false)
        ->assertSee(route('photoshoots', ['create' => 1]), false);
});

it('links the studio handle to the public profile and offers to edit it', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;

    $team->update(['handle' => 'alcordanzafotografia']);

    Livewire::actingAs($user)->test('pages::dashboard')
        ->assertSee(route('handle.show', ['handle' => 'alcordanzafotografia']), false)
        ->assertSee('@alcordanzafotografia')
        ->assertSee(route('public-profile'), false)
        ->assertSee('Edit');
});

it('highlights the events that happen today', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;

    Photoshoot::factory()->for($team)->create([
        'name' => 'Shoot today',
        'date' => today(),
    ]);

    Livewire::actingAs($user)->test('pages::dashboard')
        ->assertSee('Shoot today')
        ->assertSee('Scheduled today')
        ->assertSee('bg-brand-sage/15', false);
});
