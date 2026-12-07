<?php

use App\Livewire\Concerns\HandlesPricingPage;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.subscribe')] class extends Component
{
    use HandlesPricingPage;

    public function mount(): void
    {
        $this->mountPricingPage();
    }
}; ?>

@auth
    <div>
        <x-page-header
            :title="__('Subscription')"
            :subtitle="__('Manage your plan, billing and payment methods.')"
            class="mb-6"
        />

        @include('partials.pricing-page', ['public' => false])
    </div>
@else
    @include('partials.pricing-page', ['public' => true])
@endauth
