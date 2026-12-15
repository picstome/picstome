<?php

use App\Traits\AutoRefreshes;
use App\Traits\InteractsWithTallStackModals;
use App\Traits\Queue\FormatsQueueMetrics;
use App\Traits\Queue\ManagesQueueActions;
use App\Traits\Queue\MonitorsQueueHealth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use TallStackUi\Traits\Interactions;

new class extends Component
{
    use AutoRefreshes;
    use FormatsQueueMetrics;
    use Interactions;
    use InteractsWithTallStackModals;
    use ManagesQueueActions;
    use MonitorsQueueHealth;

    #[Url]
    public string $tab = 'pending';

    #[Url]
    public string $queue = '';

    public int $queuedLimit = 25;

    public int $failedLimit = 25;

    public ?int $selectedJobId = null;

    public ?string $selectedFailedUuid = null;

    public ?string $selectedTaskName = null;

    #[Locked]
    public string $confirmAction = '';

    #[Locked]
    public string $confirmTarget = '';

    #[Locked]
    public string $confirmTitle = '';

    #[Locked]
    public string $confirmMessage = '';

    #[Locked]
    public string $confirmLabel = '';
}; ?>

<div>
    <div @if ($autoRefresh) wire:poll.{{ $pollSeconds }}s.visible @endif>
        <x-page-header
        accent="green"
        :title="__('Queue manager')"
        :subtitle="__('Monitor queue jobs, worker health and scheduled tasks in real time.')"
        :meta="__('Auto-refresh updates the data every :seconds seconds. Refresh now reloads immediately.', ['seconds' => $pollSeconds])"
    >
        <x-admin-auto-refresh-controls :poll-seconds="$pollSeconds" />
    </x-page-header>

        @include('pages.admin.queue.partials.status-overview')

        @include('pages.admin.queue.partials.jobs')
    </div>

    @include('pages.admin.queue.partials.modals')
</div>
