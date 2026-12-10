<?php

use App\Models\Gallery;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Cashier\Subscription;

use function Pest\Laravel\artisan;

uses(RefreshDatabase::class);

describe('RepairBackfilledGalleryExpirationsCommand', function () {
    beforeEach(function () {
        $this->user = User::factory()->create();
        $this->team = Team::factory()->for($this->user, 'owner')->create();
        Subscription::factory()->for($this->team, 'owner')->create();
    });

    it('clears the shared grace date given to old galleries of a subscribed team', function () {
        $gallery = Gallery::factory()->for($this->team)->create([
            'created_at' => '2025-01-10 10:00:00',
            'expiration_date' => '2026-12-13',
            'reminder_sent_at' => now(),
        ]);

        artisan('galleries:repair-backfilled-expirations --force')->assertExitCode(0);

        expect($gallery->fresh()->expiration_date)->toBeNull()
            ->and($gallery->fresh()->reminder_sent_at)->toBeNull();
    });

    it('clears the one-year date given to newer galleries of a subscribed team', function () {
        $gallery = Gallery::factory()->for($this->team)->create([
            'created_at' => '2026-06-01 10:00:00',
            'expiration_date' => '2027-06-01',
        ]);

        artisan('galleries:repair-backfilled-expirations --force')->assertExitCode(0);

        expect($gallery->fresh()->expiration_date)->toBeNull();
    });

    it('clears the backfilled date of an administrator team', function () {
        config(['picstome.admin_emails' => ['admin@example.com']]);

        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $team = Team::factory()->for($admin, 'owner')->create();

        $gallery = Gallery::factory()->for($team)->create([
            'created_at' => '2025-01-10 10:00:00',
            'expiration_date' => '2026-12-13',
        ]);

        artisan('galleries:repair-backfilled-expirations --force')->assertExitCode(0);

        expect($gallery->fresh()->expiration_date)->toBeNull();
    });

    it('keeps the backfilled date of lifetime and free teams', function () {
        $lifetimeTeam = Team::factory()->create(['lifetime_at' => now()]);
        $freeTeam = Team::factory()->create();

        $lifetime = Gallery::factory()->for($lifetimeTeam)->create([
            'created_at' => '2025-01-10 10:00:00',
            'expiration_date' => '2026-12-13',
        ]);

        $free = Gallery::factory()->for($freeTeam)->create([
            'created_at' => '2025-01-10 10:00:00',
            'expiration_date' => '2026-12-13',
        ]);

        artisan('galleries:repair-backfilled-expirations --force')->assertExitCode(0);

        expect($lifetime->fresh()->expiration_date->toDateString())->toBe('2026-12-13')
            ->and($free->fresh()->expiration_date->toDateString())->toBe('2026-12-13');
    });

    it('keeps a date the owner chose on a subscribed team', function () {
        $gallery = Gallery::factory()->for($this->team)->create([
            'created_at' => '2026-01-10 10:00:00',
            'expiration_date' => '2026-12-31',
        ]);

        artisan('galleries:repair-backfilled-expirations --force')->assertExitCode(0);

        expect($gallery->fresh()->expiration_date->toDateString())->toBe('2026-12-31');
    });

    it('keeps dates introduced by a billing downgrade', function () {
        $gallery = Gallery::factory()->for($this->team)->create([
            'created_at' => '2025-01-10 10:00:00',
            'expiration_date' => '2026-12-13',
            'expiration_set_by_billing' => true,
        ]);

        artisan('galleries:repair-backfilled-expirations --force')->assertExitCode(0);

        expect($gallery->fresh()->expiration_date->toDateString())->toBe('2026-12-13');
    });

    it('changes nothing on a dry run', function () {
        $gallery = Gallery::factory()->for($this->team)->create([
            'created_at' => '2025-01-10 10:00:00',
            'expiration_date' => '2026-12-13',
        ]);

        artisan('galleries:repair-backfilled-expirations --dry-run')->assertExitCode(0);

        expect($gallery->fresh()->expiration_date->toDateString())->toBe('2026-12-13');
    });

    it('stops both the reminder and the deletion for a repaired gallery', function () {
        $this->travelTo('2026-12-10 09:00:00');
        Notification::fake();

        $gallery = Gallery::factory()->for($this->team)->create([
            'created_at' => '2025-01-10 10:00:00',
            'expiration_date' => '2026-12-13',
        ]);

        artisan('galleries:repair-backfilled-expirations --force')->assertExitCode(0);
        artisan('galleries:send-expiration-reminders')->assertExitCode(0);

        Notification::assertNotSentTo($this->team->owner, GalleryExpirationReminder::class);

        // Two days after the grace date the deletion command would have
        // removed it; clearing the date takes it out of the expired scope.
        $this->travelTo('2026-12-16 00:00:00');

        expect(Gallery::expired()->whereKey($gallery->getKey())->exists())->toBeFalse();
    });

    it('requires an explicit flag', function () {
        $gallery = Gallery::factory()->for($this->team)->create([
            'created_at' => '2025-01-10 10:00:00',
            'expiration_date' => '2026-12-13',
        ]);

        artisan('galleries:repair-backfilled-expirations')->assertExitCode(1);

        expect($gallery->fresh()->expiration_date->toDateString())->toBe('2026-12-13');
    });
});
