<?php

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Gallery;
use App\Models\Photo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    config(['picstome.admin_emails' => ['admin@example.com']]);
});

it('allows an admin to view usage stats', function () {
    $admin = User::factory()->withPersonalTeam()->create([
        'email' => 'admin@example.com',
    ]);

    actingAs($admin)
        ->get('/admin/stats')
        ->assertOk()
        ->assertSee('Usage stats')
        ->assertSee('Summary')
        ->assertSee('All metrics')
        ->assertSee('Average photos per user')
        ->assertSee('Acquisition')
        ->assertSeeInOrder(['Summary', 'All metrics', 'Average photos per user', 'Acquisition'])
        ->assertSeeHtml('data-test="photos-card"')
        ->assertSeeHtml('data-test="metric-users"')
        ->assertSeeHtml('data-test="metric-paid-subscriptions"')
        ->assertSeeHtml('data-test="metric-lifetime-users"')
        ->assertSeeHtml('data-test="metric-stripe-accounts"')
        ->assertSeeHtml('data-test="metric-photos"')
        ->assertSeeHtml('data-test="metric-storage"')
        ->assertSeeHtml('data-test="metric-galleries"')
        ->assertSeeHtml('data-test="metric-contracts"')
        ->assertSeeHtml('data-test="metric-invoices"')
        ->assertSeeHtml('data-test="metric-stripe-payments"')
        ->assertSeeHtml('data-test="metric-confirmed-bookings"')
        ->assertSeeHtml('data-test="metric-teams-with-bookings"');
});

it('renders confirmed booking metrics with the period and total values', function () {
    $admin = User::factory()->withPersonalTeam()->create([
        'email' => 'admin@example.com',
    ]);

    $team = $admin->personalTeam();

    Booking::factory()->for($team)->create([
        'status' => BookingStatus::Confirmed,
        'created_at' => now(),
    ]);

    Booking::factory()->for($team)->pending()->create([
        'created_at' => now(),
    ]);

    $component = Livewire::actingAs($admin)->test('pages::admin.stats');

    $rows = collect($component->instance()->metricGroups)
        ->flatMap(fn (array $group): array => $group['rows'])
        ->keyBy('key');

    expect($rows['confirmed-bookings']['period'])->toBe('1')
        ->and($rows['confirmed-bookings']['total'])->toBe('1')
        ->and($rows['teams-with-bookings']['period'])->toBe('1')
        ->and($rows['teams-with-bookings']['total'])->toBe('1');

    actingAs($admin)
        ->get('/admin/stats')
        ->assertOk()
        ->assertSeeHtml('data-test="metric-confirmed-bookings"')
        ->assertSeeHtml('data-test="metric-teams-with-bookings"')
        ->assertDontSeeText('Public page')
        ->assertDontSeeText('Photographer-created')
        ->assertDontSeeText('Cancelled or expired')
        ->assertDontSeeText('Teams with products')
        ->assertDontSeeHtml('data-test="bookings-card"')
        ->assertDontSeeHtml('data-test="public-bookings-card"')
        ->assertDontSeeHtml('data-test="photographer-bookings-card"')
        ->assertDontSeeHtml('data-test="booking-payments-card"')
        ->assertDontSeeHtml('data-test="pending-bookings-card"')
        ->assertDontSeeHtml('data-test="lost-bookings-card"')
        ->assertDontSeeHtml('data-test="booking-teams-card"')
        ->assertDontSeeHtml('data-test="bookings-total-card"')
        ->assertDontSeeHtml('data-test="teams-with-bookings-card"')
        ->assertDontSeeHtml('data-test="booking-ready-teams-card"')
        ->assertDontSeeHtml('data-test="booking-adoption-card"');
});

it('forbids access to usage stats for non-admins', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'user@example.com',
    ]);

    actingAs($user)->get('/admin/stats')->assertForbidden();
});

it('renders the monthly charts for usage metrics', function () {
    $admin = User::factory()->withPersonalTeam()->create([
        'email' => 'admin@example.com',
    ]);

    Livewire::actingAs($admin)
        ->test('pages::admin.stats')
        ->assertSee('Last 12 months, including the current month.')
        ->assertSee('Photos')
        ->assertSee('Lifetime');
});

it('opens the monthly chart modal when a metric card is clicked', function () {
    $admin = User::factory()->withPersonalTeam()->create([
        'email' => 'admin@example.com',
    ]);

    $this->actingAs($admin);

    visit('/admin/stats')
        ->click('@photos-card')
        ->assertVisible('@usage-chart-content')
        ->assertSee('Last 12 months, including the current month.')
        ->assertNoJavascriptErrors();
})->group('browser');

it('shows the chart tooltip over the bottom of the latest bar', function () {
    $admin = User::factory()->withPersonalTeam()->create([
        'email' => 'admin@example.com',
    ]);

    $gallery = Gallery::factory()->for($admin->personalTeam())->create();

    Photo::factory()->for($gallery)->create(['created_at' => now()]);

    $this->actingAs($admin);

    $page = visit('/admin/stats');

    $page->click('@photos-card')->assertVisible('@usage-chart-content');

    usleep(1_000_000);

    $tooltip = $page->page()->evaluate(<<<'JS'
        async () => {
            const chart = document.querySelector('[data-test="usage-chart-content"] svg[dusk="tallstackui_chart"]');
            const rect = chart.getBoundingClientRect();

            chart.dispatchEvent(new PointerEvent('pointermove', {
                bubbles: true,
                clientX: rect.right - 20,
                clientY: rect.bottom - 20,
            }));

            await new Promise((resolve) => setTimeout(resolve, 50));

            const tooltip = document.querySelector('[dusk="tallstackui_chart_tooltip"]');
            const style = tooltip ? getComputedStyle(tooltip) : null;

            return {
                active: !! tooltip && style.display !== 'none' && style.visibility !== 'hidden',
                text: tooltip?.innerText.trim() ?? '',
            };
        }
    JS);

    expect($tooltip['active'])->toBeTrue()
        ->and($tooltip['text'])->toContain('Photos');
})->group('browser');

it('switches periods and refreshes the cached stats', function () {
    $admin = User::factory()->withPersonalTeam()->create([
        'email' => 'admin@example.com',
    ]);

    Livewire::actingAs($admin)
        ->test('pages::admin.stats')
        ->assertSet('preset', 'current_month')
        ->set('preset', 'last_30_days')
        ->assertSet('preset', 'last_30_days')
        ->set('customRange', [
            now()->subMonths(2)->toDateString(),
            now()->subMonth()->toDateString(),
        ])
        ->submit([
            'preset' => 'custom',
        ], 'refreshStats')
        ->assertHasNoErrors();
});
