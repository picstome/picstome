<?php

namespace App\Models;

use App\Services\StorageUsageService;
use Database\Factories\InvoiceFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;
use LogicException;

/**
 * An invoice issued by a team.
 *
 * Once an invoice is issued it becomes immutable: the model only allows
 * writing the rectification status, the public link revocation and the
 * stored PDF metadata. The fingerprint chain is the second barrier at the
 * data level.
 */
class Invoice extends Model
{
    /** @use HasFactory<InvoiceFactory> */
    use HasFactory;

    public const TYPE_FULL = 'full';

    public const TYPE_SIMPLIFIED = 'simplified';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_RECTIFIED = 'rectified';

    public const RECTIFICATION_SUBSTITUTION = 'substitution';

    /**
     * Attributes that may still be written once the invoice has been issued.
     *
     * @var list<string>
     */
    protected const MUTABLE_AFTER_ISSUE = [
        'status',
        'public_token',
        'public_token_revoked_at',
        'paid_at',
        'updated_at',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'number' => 'integer',
            'issue_date' => 'date',
            'due_date' => 'date',
            'exchange_rate' => 'decimal:6',
            'exchange_rate_date' => 'date',
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'base_amount' => 'decimal:2',
            'vat_percent' => 'decimal:2',
            'vat_amount' => 'decimal:2',
            'vat_amount_eur' => 'decimal:2',
            'irpf_percent' => 'decimal:2',
            'irpf_amount' => 'decimal:2',
            'irpf_amount_eur' => 'decimal:2',
            'total' => 'decimal:2',
            'amount_due' => 'decimal:2',
            'rectified_amount' => 'decimal:2',
            'invoice_data' => 'array',
            'issued_at' => 'datetime',
            'paid_at' => 'datetime',
            'pdf_generated_at' => 'datetime',
            'public_token_revoked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Invoice $invoice) {
            if (empty($invoice->ulid)) {
                $invoice->ulid = (string) Str::ulid();
            }

            if (blank($invoice->status)) {
                $invoice->status = self::STATUS_DRAFT;
            }

            if (blank($invoice->invoice_type)) {
                $invoice->invoice_type = self::TYPE_FULL;
            }
        });

        static::saving(function (Invoice $invoice) {
            if ($invoice->isRectificative() && $invoice->isDirty('paid_at') && $invoice->paid_at !== null) {
                throw new LogicException('A corrective invoice cannot be marked as paid.');
            }

            if (! $invoice->exists) {
                return;
            }

            $originalStatus = $invoice->getOriginal('status');

            if (! in_array($originalStatus, [self::STATUS_ISSUED, self::STATUS_RECTIFIED], true)) {
                return;
            }

            $forbidden = array_diff(
                array_keys($invoice->getDirty()),
                self::MUTABLE_AFTER_ISSUE
            );

            if ($forbidden !== []) {
                throw new LogicException(
                    'Issued invoices are immutable. Forbidden attributes: '.implode(', ', $forbidden)
                );
            }

            if ($originalStatus === self::STATUS_RECTIFIED && $invoice->status !== self::STATUS_RECTIFIED) {
                throw new LogicException('A rectified invoice cannot change its status.');
            }

            if (
                $originalStatus === self::STATUS_ISSUED
                && ! in_array($invoice->status, [self::STATUS_ISSUED, self::STATUS_RECTIFIED], true)
            ) {
                throw new LogicException('An issued invoice can only be marked as rectified.');
            }
        });

        static::deleting(function (Invoice $invoice) {
            if ($invoice->status !== self::STATUS_DRAFT) {
                throw new LogicException('Only draft invoices can be deleted.');
            }
        });

        // Issued invoice PDFs count towards the team's billable storage.
        static::saved(fn (Invoice $invoice) => StorageUsageService::forgetForTeam($invoice->team_id));
        static::deleted(fn (Invoice $invoice) => StorageUsageService::forgetForTeam($invoice->team_id));
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(InvoiceEvent::class);
    }

    /**
     * The invoice this one rectifies, when it is a rectificative.
     */
    public function rectifiesInvoice(): BelongsTo
    {
        return $this->belongsTo(self::class, 'rectifies_invoice_id');
    }

    /**
     * The rectificative issued against this invoice.
     */
    public function rectification(): HasOne
    {
        return $this->hasOne(self::class, 'rectifies_invoice_id');
    }

    /**
     * The payments that settle this invoice.
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Every corrective invoice of this invoice, issued or still a draft.
     */
    public function rectifications(): HasMany
    {
        return $this->hasMany(self::class, 'rectifies_invoice_id');
    }

    /**
     * The corrective that replaces this invoice, once it has been issued.
     *
     * A corrective draft does not change the invoice in force until it is
     * issued, so it is ignored here. A corrective that was rectified itself
     * still counts, because it may be followed by another corrective.
     */
    public function issuedCorrective(): ?self
    {
        $corrective = $this->relationLoaded('rectification')
            ? $this->rectification
            : $this->rectification()->first();

        if (! $corrective instanceof self) {
            return null;
        }

        return in_array($corrective->getAttribute('status'), [self::STATUS_ISSUED, self::STATUS_RECTIFIED], true)
            ? $corrective
            : null;
    }

    /**
     * The invoice that is in force now.
     *
     * A rectification replaces the amounts of the original, so a rectified
     * invoice follows its corrective chain up to the last issued corrective.
     */
    public function invoiceInForce(): self
    {
        $current = $this;
        $visited = [$this->id => true];

        while (($corrective = $current->issuedCorrective()) !== null) {
            if (isset($visited[$corrective->id])) {
                break;
            }

            $visited[$corrective->id] = true;
            $current = $corrective;
        }

        return $current;
    }

    /**
     * Total of the invoice in force, which is the corrective amount after a
     * rectification.
     */
    public function totalInForce(): float
    {
        return round((float) $this->invoiceInForce()->total, 2);
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isIssued(): bool
    {
        return $this->status === self::STATUS_ISSUED;
    }

    public function isRectified(): bool
    {
        return $this->status === self::STATUS_RECTIFIED;
    }

    public function isSimplified(): bool
    {
        return $this->invoice_type === self::TYPE_SIMPLIFIED;
    }

    public function isRectificative(): bool
    {
        return $this->rectifies_invoice_id !== null;
    }

    /**
     * Whether the team marked the invoice as paid for its internal record.
     */
    public function isMarkedPaid(): bool
    {
        return $this->paid_at !== null;
    }

    /**
     * Amount settled by the payments linked to the invoice chain.
     *
     * This is what the payment trail proves, not what the team declares: a
     * deposit of 60 € on a 300 € invoice returns 60 here even after the team
     * marks the invoice as paid by hand.
     */
    public function amountCoveredByPayments(): float
    {
        $payments = $this->payments;
        $inForce = $this->invoiceInForce();

        if (! $inForce->is($this)) {
            $payments = $payments->merge($inForce->payments);
        }

        return round($payments->sum(fn (Payment $payment) => $payment->amount / 100), 2);
    }

    /**
     * Amount the invoice counts as paid.
     *
     * A manual "paid" mark is the team's statement that the invoice is
     * settled — typically the rest was collected in cash or by transfer
     * outside the app — so it wins over the payment trail. Otherwise it is
     * what the linked payments cover. The amount is taken from the invoice in
     * force, so a rectification that changes the total is reflected here.
     */
    public function paidAmount(): float
    {
        if ($this->isMarkedPaid() || $this->invoiceInForce()->isMarkedPaid()) {
            return $this->totalInForce();
        }

        return $this->amountCoveredByPayments();
    }

    /**
     * Money the manual "paid" mark accounts for but no payment row explains.
     *
     * Shown on the invoice so "Paid: 300 €" next to a single 60 € payment
     * does not look like a bug: the difference was collected outside the app.
     */
    public function amountPaidOutsidePayments(): float
    {
        if (! $this->isMarkedPaid()) {
            return 0.0;
        }

        return max(0, round($this->paidAmount() - $this->amountCoveredByPayments(), 2));
    }

    /**
     * Amount still pending after the linked payments, using the total in
     * force after a rectification.
     */
    public function pendingAmount(): float
    {
        return max(0, round($this->totalInForce() - $this->paidAmount(), 2));
    }

    /**
     * Whether the linked payments settle the invoice on their own.
     *
     * It ignores the manual mark on purpose: the "mark as pending" action is
     * only offered while the payments do *not* pay the invoice, so a manual
     * mark can always be taken back.
     */
    public function isSettledByPayments(): bool
    {
        $total = $this->totalInForce();

        return $total > 0 && $this->amountCoveredByPayments() >= $total;
    }

    /**
     * An invoice is paid when the team marks it manually or when the linked
     * payments settle the amount in force.
     *
     * A corrective invoice is never paid on its own: the payment status
     * belongs to the original invoice, which keeps it after being rectified.
     */
    public function isPaid(): bool
    {
        if ($this->isRectificative()) {
            return false;
        }

        if (! $this->isDraft() && $this->totalInForce() <= 0) {
            return true;
        }

        return $this->isMarkedPaid()
            || $this->invoiceInForce()->isMarkedPaid()
            || $this->isSettledByPayments();
    }

    /**
     * Append an entry to the audit trail.
     *
     * @param  array<string, mixed>  $context
     */
    public function recordEvent(string $event, ?User $user = null, array $context = []): InvoiceEvent
    {
        return $this->events()->create([
            'team_id' => $this->team_id,
            'user_id' => $user?->id,
            'event' => $event,
            'context' => $context === [] ? null : $context,
        ]);
    }

    /**
     * Full number shown to the client, e.g. F-2026-0001.
     *
     * The value stored in `full_number` wins. The fallback keeps invoices
     * created before the column existed readable while the backfill runs.
     */
    protected function fullNumber(): Attribute
    {
        return Attribute::get(function (?string $value): ?string {
            if (filled($value)) {
                return $value;
            }

            if ($this->isDraft() || blank($this->series) || blank($this->year) || blank($this->number)) {
                return null;
            }

            return sprintf('%s-%d-%s', $this->series, $this->year, str_pad((string) $this->number, 4, '0', STR_PAD_LEFT));
        });
    }

    protected function statusLabel(): Attribute
    {
        return Attribute::get(function (): string {
            return match ($this->status) {
                self::STATUS_ISSUED => __('Issued'),
                self::STATUS_RECTIFIED => __('Rectified'),
                default => __('Draft'),
            };
        });
    }

    protected function storagePath(): Attribute
    {
        return Attribute::get(function (): string {
            return "{$this->team->storage_path}/invoices/{$this->ulid}";
        });
    }

    /**
     * Name used when the PDF is stored and downloaded.
     *
     * The slash is common in invoice numbers such as 2026/0042, but it cannot
     * be part of a file name or it would create a subdirectory.
     */
    protected function pdfFileName(): Attribute
    {
        return Attribute::get(function (): string {
            $name = str_replace(['/', '\\'], '-', (string) ($this->full_number ?? $this->ulid));

            return $name.'.pdf';
        });
    }
}
