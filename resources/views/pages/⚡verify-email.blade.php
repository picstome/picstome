<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public function sendVerification()
    {
        $key = 'send-verification:'.Auth::id().':'.request()->ip();

        if (RateLimiter::tooManyAttempts($key, 1)) {
            $seconds = RateLimiter::availableIn($key);
            $this->addError('sendVerification', __('Too many attempts. Please try again in :seconds seconds.', ['seconds' => $seconds]));

            return;
        }

        RateLimiter::hit($key, 60);

        if (Auth::user()->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false), navigate: true);

            return;
        }

        Auth::user()->sendEmailVerificationNotification();

        Session::flash('status', 'verification-link-sent');
    }

    public function logout()
    {
        // Keep the other devices signed in; only this browser should log out.
        Auth::guard('web')->logoutCurrentDevice();

        Session::invalidate();
        Session::regenerateToken();

        $this->redirect('/', navigate: true);
    }
}; ?>

<div class="flex min-h-full items-center">
    <div class="mx-auto w-80 max-w-80 space-y-6">
        <div class="mb-10 flex justify-center">
            <img src="/app-logo.png" class="h-26 dark:hidden" alt="Picstome" />
            <img src="/app-logo-dark.png" class="hidden h-26 dark:block" alt="Picstome" />
        </div>

        <x-ts-text variant="strong" size="lg" class="text-center font-medium">
            {{ __('We sent a verification link to :email.', ['email' => auth()->user()->email]) }}
        </x-ts-text>

        <x-ts-text class="text-center">
            {{ __('Please verify your email address by clicking on the link we just emailed to you.') }}
        </x-ts-text>

        @if (session('status') == 'verification-link-sent')
            <x-ts-text class="!dark:text-green-400 text-center font-medium !text-green-600">
                {{ __('A new verification link has been sent to the email address you provided during registration. Please check your inbox and spam folder.') }}
            </x-ts-text>
        @endif

        <div class="flex flex-col items-center justify-between space-y-3">
            <form wire:submit="sendVerification" class="w-full space-y-6">
                <x-ts-error name="sendVerification" />

                <x-ts-button type="submit" variant="primary" class="w-full">
                    {{ __('Resend verification email') }}
                </x-ts-button>
            </form>

            <x-ts-text class="text-center">
                {{ __('Wrong email address?') }}
                <x-ts-link :href="route('settings.profile')" wire:navigate>
                    {{ __('Update it in your profile') }}
                </x-ts-link>
            </x-ts-text>

            <x-ts-link class="cursor-pointer text-sm" wire:click="logout">
                {{ __('Log out') }}
            </x-ts-link>
        </div>
    </div>
</div>
