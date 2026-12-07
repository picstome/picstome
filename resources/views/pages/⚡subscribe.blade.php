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
    @include('partials.pricing-page', ['public' => false])
@else
    @include('partials.pricing-page', ['public' => true])
@endauth
