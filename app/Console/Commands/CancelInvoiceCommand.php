<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RequiresDryRunOrForce;
use App\Models\Invoice;
use App\Services\InvoiceRectificationService;
use Illuminate\Console\Command;

/**
 * Issues a zero corrective invoice to cancel an invoice.
 *
 * Useful when an invoice, or a corrective invoice itself, was issued with a
 * wrong amount and the client never received the document: the cancellation
 * closes the debt without deleting the auditable trail.
 */
class CancelInvoiceCommand extends Command
{
    use RequiresDryRunOrForce;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'invoices:cancel
        {reference : Full number or ULID of the invoice, original or corrective}
        {--team= : Team id, required when the reference is not unique}
        {--reason= : Reason recorded in the zero corrective invoice}
        {--dry-run : Show what would be issued without creating anything}
        {--force : Issue the zero corrective invoice}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Issue a zero corrective invoice to cancel an invoice (dry-run by default).';

    public function handle(InvoiceRectificationService $rectifications): int
    {
        if (($failure = $this->guardDestructiveOperation('Use --dry-run to inspect the result or --force to issue the cancellation.')) !== null) {
            return $failure;
        }

        $invoice = $this->resolveInvoice();

        if (! $invoice) {
            return self::FAILURE;
        }

        if (! $invoice->isIssued()) {
            $this->error('Only issued invoices can be cancelled.');

            return self::FAILURE;
        }

        if ($invoice->rectifications()->exists()) {
            $this->error('This invoice already has a corrective invoice.');

            return self::FAILURE;
        }

        $reason = trim((string) $this->option('reason'));

        if ($reason === '') {
            $this->error('Pass --reason="..." so the cancellation explains why it was issued.');

            return self::FAILURE;
        }

        $this->table(
            ['ID', 'Number', 'Status', 'Total', 'Reason'],
            [[
                $invoice->getKey(),
                $invoice->getAttribute('full_number') ?? '(draft)',
                $invoice->getAttribute('status'),
                (float) $invoice->getAttribute('total'),
                $reason,
            ]],
        );

        if ($this->option('dry-run')) {
            $this->info('Dry run: a corrective invoice with every amount at zero would be issued.');

            return self::SUCCESS;
        }

        $corrective = $rectifications->cancel($invoice, $reason);

        $this->info(sprintf(
            'Cancelled %s with %s (total 0).',
            $invoice->getAttribute('full_number') ?? $invoice->getAttribute('ulid'),
            $corrective->getAttribute('full_number') ?? $corrective->getAttribute('ulid'),
        ));

        return self::SUCCESS;
    }

    /**
     * Find the invoice the user is pointing at.
     */
    private function resolveInvoice(): ?Invoice
    {
        $reference = trim((string) $this->argument('reference'));

        $query = Invoice::query()
            ->with('team.owner')
            ->where(fn ($query) => $query
                ->where('full_number', $reference)
                ->orWhere('ulid', $reference));

        if (filled($this->option('team'))) {
            $query->where('team_id', (int) $this->option('team'));
        }

        $matches = $query->get();

        if ($matches->isEmpty()) {
            $this->error("No invoice found for [{$reference}].");

            return null;
        }

        if ($matches->count() > 1) {
            $this->error("The reference [{$reference}] matches more than one team. Pass --team=<id>.");
            $this->line('Team ids: '.$matches->pluck('team_id')->unique()->implode(', '));

            return null;
        }

        return $matches->first();
    }
}
