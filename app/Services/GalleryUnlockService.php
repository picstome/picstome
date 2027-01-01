<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Gallery;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Hash;

class GalleryUnlockService
{
    public const SESSION_KEY = 'unlocked_gallery_ulids';

    public function __construct(private Store $session) {}

    public function isUnlocked(Gallery $gallery): bool
    {
        return in_array((string) $gallery->ulid, $this->unlockedUlids(), true);
    }

    public function unlock(Gallery $seed, string $password): bool
    {
        if (! $this->passwordMatches($seed->share_password, $password)) {
            return false;
        }

        if ($customer = $seed->photoshoot?->customer) {
            $this->unlockCustomerGalleries($customer, $password);

            return true;
        }

        $this->markUnlocked([$seed->ulid]);

        return true;
    }

    public function unlockCustomerGalleries(Customer $customer, string $password): int
    {
        $locked = $customer->galleries()
            ->whereNotNull('share_password')
            ->whereNotIn('ulid', $this->unlockedUlids())
            ->get();

        $matched = $locked->filter(fn (Gallery $gallery) => $this->passwordMatches($gallery->share_password, $password));

        if ($matched->isNotEmpty()) {
            $this->markUnlocked($matched->pluck('ulid')->all());
        }

        return $matched->count();
    }

    /**
     * Match the visible password stored by the gallery form, while still
     * accepting legacy bcrypt hashes from galleries saved before passwords
     * became visible in the panel.
     */
    public function passwordMatches(?string $stored, string $password): bool
    {
        if (blank($stored)) {
            return false;
        }

        if (Hash::isHashed($stored)) {
            return Hash::check($password, $stored);
        }

        return hash_equals($stored, $password);
    }

    /**
     * @return array<int, string>
     */
    public function unlockedUlids(): array
    {
        return $this->session->get(static::SESSION_KEY, []);
    }

    /**
     * @param  array<int, string>  $ulids
     */
    private function markUnlocked(array $ulids): void
    {
        $unlocked = array_map('strval', array_merge($this->unlockedUlids(), $ulids));

        $unlocked = array_values(array_unique($unlocked));

        $this->session->put(static::SESSION_KEY, $unlocked);
    }
}
