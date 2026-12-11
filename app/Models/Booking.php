<?php

namespace App\Models;

use App\Enums\BookingStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Services\PaymentReference;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\BookingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A reserved slot.
 *
 * `starts_at` and `ends_at` are stored in UTC. The `timezone` column keeps
 * the photographer's zone so emails, the calendar and the public page can
 * render the session where it happens. Amounts and the product name are
 * frozen when the booking is created; editing the product later must not
 * rewrite past bookings.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int|null $product_id
 * @property int|null $customer_id
 * @property int|null $photoshoot_id
 * @property string $product_name
 * @property int $duration_minutes
 * @property BookingStatus $status
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property string $timezone
 * @property int $total_amount
 * @property int $deposit_amount
 * @property int $balance_amount
 * @property string $currency
 * @property string $customer_name
 * @property string $customer_email
 * @property string|null $customer_phone
 * @property string|null $notes
 * @property string $source
 * @property PaymentMethod|null $payment_method
 * @property string|null $bizum_reference
 * @property PaymentKind|null $payment_kind
 * @property CarbonImmutable|null $hold_expires_at
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $rescheduled_at
 * @property CarbonImmutable|null $cancelled_at
 * @property CarbonImmutable|null $completed_at
 * @property string|null $cancellation_reason
 * @property string|null $policy_snapshot
 * @property CarbonImmutable|null $policy_accepted_at
 * @property CarbonImmutable|null $balance_due_at
 */
class Booking extends Model
{
    /** @use HasFactory<BookingFactory> */
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(function (Booking $booking) {
            $booking->ulid ??= (string) Str::ulid();
        });
    }

    protected function casts(): array
    {
        return [
            'status' => BookingStatus::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'duration_minutes' => 'integer',
            'total_amount' => 'integer',
            'deposit_amount' => 'integer',
            'balance_amount' => 'integer',
            'payment_method' => PaymentMethod::class,
            'payment_kind' => PaymentKind::class,
            'hold_expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'rescheduled_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'completed_at' => 'datetime',
            'policy_accepted_at' => 'datetime',
            'balance_due_at' => 'datetime',
        ];
    }

    /**
     * Ranges are stored in UTC. Laravel writes a datetime cast in the
     * timezone of the given instance, so a local Carbon coming from the UI
     * would otherwise be stored as if it were UTC and shift the session by
     * the offset.
     */
    protected function startsAt(): Attribute
    {
        return Attribute::make(set: fn (mixed $value) => $this->toUtc($value));
    }

    protected function endsAt(): Attribute
    {
        return Attribute::make(set: fn (mixed $value) => $this->toUtc($value));
    }

    private function toUtc(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        return ($value instanceof CarbonInterface
            ? CarbonImmutable::instance($value)
            : CarbonImmutable::parse($value))->utc();
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * The job created when the booking is paid.
     *
     * @return BelongsTo<Photoshoot, $this>
     */
    public function photoshoot(): BelongsTo
    {
        return $this->belongsTo(Photoshoot::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    /**
     * Human-friendly reference sent with the Bizum. Existing pending bookings
     * generated before the column existed get one lazily.
     */
    public function bizumReference(): string
    {
        if (filled($this->bizum_reference)) {
            return $this->bizum_reference;
        }

        $reference = app(PaymentReference::class)->forBooking($this);

        $this->forceFill(['bizum_reference' => $reference])->saveQuietly();

        return $reference;
    }

    /**
     * Default name of the photoshoot created from this booking.
     */
    public function photoshootName(): string
    {
        return Photoshoot::defaultName($this->customer_name, $this->product_name);
    }

    /**
     * Title of the event created in the client's and the photographer's
     * calendars.
     *
     * The product name alone ("Polaroids") repeats for every client and forces
     * the photographer to rename each event by hand, so the customer name is
     * appended. The separator is a plain hyphen to match `photoshootName()`.
     */
    public function calendarTitle(): string
    {
        $customer = trim((string) $this->customer_name);

        return $customer === '' ? $this->product_name : $this->product_name.' - '.$customer;
    }

    /**
     * Link to this booking in the agenda.
     *
     * The agenda opens the detail panel (`?booking=`) instead of the plain
     * list, so a notification lands on the booking it talks about.
     */
    public function agendaUrl(): string
    {
        return route('bookings', [
            'view' => 'month',
            'month' => $this->starts_at->setTimezone($this->timezone)->format('Y-m'),
            'booking' => $this->id,
        ]);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Money collected for this booking, in minor units.
     *
     * It sums completed payments instead of trusting `payment_kind`: a deposit
     * paid by card and its balance later are two rows, and a Bizum transfer
     * that has not been confirmed by the photographer does not count as paid.
     * Emails use this so the client and the photographer always read the same
     * numbers as the invoice.
     *
     * Reads the eager-loaded relation when it is there, so listing bookings
     * does not fire one query per row.
     */
    public function paidAmount(): int
    {
        if ($this->relationLoaded('payments')) {
            return (int) $this->payments
                ->where('status', PaymentStatus::Completed)
                ->sum('amount');
        }

        return (int) $this->payments()
            ->where('status', PaymentStatus::Completed->value)
            ->sum('amount');
    }

    /**
     * Money still owed on this booking, in minor units.
     */
    public function pendingAmount(): int
    {
        return max(0, $this->total_amount - $this->paidAmount());
    }

    /**
     * @return HasMany<BookingReminder, $this>
     */
    public function reminders(): HasMany
    {
        return $this->hasMany(BookingReminder::class);
    }

    /**
     * Bookings that still reserve their slot.
     *
     * A pending hold stops blocking as soon as it expires, even if a cleanup
     * command has not run yet, so the calendar never keeps a slot hostage.
     *
     * @param  Builder<Booking>  $query
     */
    public function scopeBlocking(Builder $query): void
    {
        $query->whereIn('status', [
            BookingStatus::PendingPayment->value,
            BookingStatus::PendingManual->value,
            BookingStatus::PendingConfirmation->value,
            BookingStatus::Confirmed->value,
        ])->where(function (Builder $query) {
            $query->whereNull('hold_expires_at')
                ->orWhere('hold_expires_at', '>', now());
        });
    }

    /**
     * @param  Builder<Booking>  $query
     */
    public function scopeOverlapping(Builder $query, CarbonInterface $startsAt, CarbonInterface $endsAt): void
    {
        $query->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt);
    }

    /**
     * Whether a pending booking lost its slot because the payment window
     * closed.
     */
    public function isHoldExpired(): bool
    {
        return $this->hold_expires_at !== null
            && $this->hold_expires_at->isPast()
            && $this->status->isPending();
    }

    /**
     * Increment of the .ics SEQUENCE field.
     *
     * The confirmation sends 0. Every reschedule stores a later timestamp, so
     * calendar clients update the existing event instead of ignoring the new
     * file because the sequence did not change.
     */
    public function calendarSequence(): int
    {
        return $this->rescheduled_at ? $this->rescheduled_at->timestamp : 0;
    }
}
