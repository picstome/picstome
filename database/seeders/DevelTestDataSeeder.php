<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\Gallery;
use App\Models\Photo;
use App\Models\PhotoComment;
use App\Models\Photoshoot;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Tiny, self-contained data for manual QA on the devel server.
 *
 * Run with:
 *   php artisan db:seed --class=DevelTestDataSeeder
 *
 * It is safe to run more than once: users, galleries and photos are reused.
 * All files are a few kilobytes and live on the public disk, so the seed does
 * not consume meaningful storage or hit S3.
 */
class DevelTestDataSeeder extends Seeder
{
    private const PASSWORD = 'password';

    private const GALLERY_PASSWORD = 'secreto123';

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('Refusing to seed devel QA data in production.');

            return;
        }

        $this->user('admin@example.com', 'Admin de prueba');
        $photographer = $this->user('fotografo@picstome.test', 'Fotógrafo de prueba');
        $this->user('cliente@picstome.test', 'Cliente de prueba');
        $other = $this->user('otro@picstome.test', 'Otro fotógrafo');

        $team = $photographer->currentTeam;
        $team->update([
            'name' => 'Estudio de prueba',
            'handle' => $this->uniqueHandle('estudio-prueba', $team),
            'bio' => 'Estudio de prueba para QA de Picstome.',
            'brand_color' => '#2f6f4e',
        ]);

        $customer = Customer::query()->firstOrCreate(
            ['team_id' => $team->id, 'name' => 'Cliente de Prueba'],
            ['notes' => 'Cliente creado por el seeder de QA.'],
        );

        $photoshoot = Photoshoot::query()->firstOrCreate(
            ['team_id' => $team->id, 'customer_id' => $customer->id, 'name' => 'Sesión de prueba'],
            ['customer_name' => $customer->name],
        );

        $wedding = $this->gallery($team, '[TEST] Boda de Lucía y Marc', [
            'photoshoot_id' => $photoshoot->id,
            'is_shared' => true,
            'is_share_selectable' => true,
            'share_selection_limit' => 10,
            'is_share_downloadable' => true,
            'are_comments_enabled' => true,
            'are_annotations_enabled' => true,
            'share_description' => "Galería de prueba con **markdown** y `código`.\n\n<script>alert('xss')</script>",
        ]);
        $weddingPhotos = $this->seedImageGallery($wedding, 12, 'boda');
        $this->addWeddingInteractions($weddingPhotos, $photographer);

        $protected = $this->gallery($team, '[TEST] Retrato privado', [
            'is_shared' => true,
            'share_password' => Hash::make(self::GALLERY_PASSWORD),
            'are_comments_enabled' => true,
            'are_annotations_enabled' => true,
        ]);
        $this->seedImageGallery($protected, 6, 'retrato');

        $public = $this->gallery($team, '[TEST] Portfolio público', [
            'is_public' => true,
        ]);
        $this->seedImageGallery($public, 6, 'portfolio');

        $this->gallery($team, '[TEST] Galería vacía', []);

        $mixed = $this->gallery($team, '[TEST] Archivo y versiones', [
            'is_shared' => true,
            'is_share_downloadable' => true,
        ]);
        $mixedPhotos = $this->seedImageGallery($mixed, 3, 'mixta');

        if (isset($mixedPhotos[0])) {
            $mixedPhotos[0]->update(['favorited_at' => now(), 'rating' => 5]);
        }

        if (isset($mixedPhotos[1])) {
            $mixedPhotos[1]->update(['archived_at' => now()]);
        }

        $this->seedVideo($mixed);

        $otherTeam = $other->currentTeam;
        $otherGallery = $this->gallery($otherTeam, '[TEST] Galería de otro equipo', [
            'is_shared' => true,
        ]);
        $this->seedImageGallery($otherGallery, 3, 'otro-equipo');

        $this->command?->info('Devel QA data ready.');
        $this->command?->info('Admin:      admin@example.com / '.self::PASSWORD);
        $this->command?->info('Fotógrafo:  fotografo@picstome.test / '.self::PASSWORD);
        $this->command?->info('Cliente:    cliente@picstome.test / '.self::PASSWORD);
        $this->command?->info('Otro:       otro@picstome.test / '.self::PASSWORD);
        $this->command?->info('Boda:       '.route('galleries.show', $wedding));
        $this->command?->info('Compartida: '.route('shares.show', ['gallery' => $wedding, 'slug' => $wedding->slug]));
        $this->command?->info('Privada:    '.route('shares.show', ['gallery' => $protected, 'slug' => $protected->slug]).' ('.self::GALLERY_PASSWORD.')');
        $this->command?->info('Portfolio:  '.route('portfolio.index', ['handle' => $team->handle]));
        $this->command?->info('Admin queue:'.route('admin.queue'));
    }

    private function user(string $email, string $name): User
    {
        $user = User::query()->firstOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => Hash::make(self::PASSWORD),
                'email_verified_at' => now(),
                'language' => 'es',
            ],
        );

        $user->forceFill([
            'name' => $name,
            'password' => Hash::make(self::PASSWORD),
            'email_verified_at' => now(),
            'language' => 'es',
        ])->save();

        $team = $user->personalTeam() ?: $user->ownedTeams()->create([
            'name' => $name."'s Studio",
            'personal_team' => true,
        ]);

        $user->switchTeam($team);

        return $user;
    }

    private function uniqueHandle(string $handle, Team $team): string
    {
        $candidate = $handle;

        while (Team::query()->where('handle', $candidate)->whereKeyNot($team->id)->exists()) {
            $candidate = $handle.'-'.$team->id;
        }

        return $candidate;
    }

    private function gallery(Team $team, string $name, array $attributes): Gallery
    {
        $gallery = $team->galleries()->firstOrCreate(
            ['name' => $name],
            $attributes,
        );

        $gallery->update($attributes);

        return $gallery;
    }

    /**
     * @return array<int, Photo>
     */
    private function seedImageGallery(Gallery $gallery, int $count, string $prefix): array
    {
        $photos = [];

        for ($index = 1; $index <= $count; $index++) {
            $name = sprintf('%s-%02d.jpg', $prefix, $index);
            $file = $this->putImage(
                $gallery->id,
                $name,
                320 + (($index % 3) * 40),
                240 + (($index % 2) * 60),
                $this->color($index),
                'Foto '.$index,
            );

            $photo = $this->seedPhoto($gallery, $name, $file);
            $photos[] = $photo;

            if ($index % 5 === 0) {
                $photo->update(['favorited_at' => now(), 'rating' => 4]);
            }
        }

        if ($photos !== []) {
            $gallery->update(['cover_photo_id' => $photos[0]->id]);
        }

        return $photos;
    }

    /**
     * @param  array<int, Photo>  $photos
     */
    private function addWeddingInteractions(array $photos, User $photographer): void
    {
        if (! isset($photos[0], $photos[1], $photos[2])) {
            return;
        }

        PhotoComment::query()->firstOrCreate(
            ['photo_id' => $photos[0]->id, 'comment' => 'Comentario de prueba del fotógrafo'],
            ['user_id' => $photographer->id],
        );

        PhotoComment::query()->firstOrCreate(
            ['photo_id' => $photos[1]->id, 'comment' => 'Pin de prueba en la foto'],
            ['user_id' => $photographer->id, 'x' => 35, 'y' => 45, 'annotated_version_number' => 1],
        );

        PhotoComment::query()->firstOrCreate(
            ['photo_id' => $photos[2]->id, 'comment' => 'Comentario de invitado'],
            ['user_id' => null],
        );
    }

    private function seedVideo(Gallery $gallery): void
    {
        $name = 'video-prueba.mp4';
        $path = "test-data/{$gallery->id}/{$name}";
        $disk = Storage::disk('public');
        $disk->makeDirectory(dirname($path));
        $fullPath = $disk->path($path);

        $command = sprintf(
            'ffmpeg -loglevel error -f lavfi -i color=c=0x2244aa:s=160x120:d=1 -c:v libx264 -pix_fmt yuv420p -y %s 2>/dev/null',
            escapeshellarg($fullPath),
        );

        exec($command, $output, $exitCode);

        if ($exitCode !== 0 || ! is_file($fullPath)) {
            $this->command?->warn('ffmpeg is not available; skipped the demo video.');

            return;
        }

        $photo = $this->seedPhoto($gallery, $name, [
            'path' => $path,
            'size' => filesize($fullPath),
            'hash' => hash_file('sha256', $fullPath),
            'width' => 160,
            'height' => 120,
        ], ['thumb_path' => null]);

        PhotoComment::query()->firstOrCreate(
            ['photo_id' => $photo->id, 'comment' => 'Comentario con timestamp'],
            ['user_id' => null, 'time_seconds' => 0.5, 'annotated_version_number' => 1],
        );
    }

    private function seedPhoto(Gallery $gallery, string $name, array $file, array $attributes = []): Photo
    {
        return Photo::query()->updateOrCreate(
            ['gallery_id' => $gallery->id, 'name' => $name],
            array_merge([
                'source_name' => $name,
                'identity_key' => Gallery::identityKey($name),
                'path' => $file['path'],
                'disk' => 'public',
                'thumb_path' => $file['thumb_path'] ?? null,
                'size' => $file['size'],
                'stored_size' => $file['size'] + ($file['thumb_size'] ?? 0),
                'hash' => $file['hash'],
                'stored_hash' => $file['hash'],
                'hash_algo' => 'sha256',
                'width' => $file['width'],
                'height' => $file['height'],
                'status' => Photo::STATUS_PROCESSED,
                'version_count' => 1,
                'uploaded_at' => now(),
            ], $attributes),
        );
    }

    /**
     * @return array{path: string, thumb_path: string, size: int, thumb_size: int, hash: string, width: int, height: int}
     */
    private function putImage(int $galleryId, string $name, int $width, int $height, array $color, string $label): array
    {
        if (! function_exists('imagecreatetruecolor')) {
            throw new RuntimeException('GD is required to seed the demo images.');
        }

        $disk = Storage::disk('public');
        $path = "test-data/{$galleryId}/{$name}";
        $thumbPath = "test-data/{$galleryId}/thumbs/{$name}";
        $disk->makeDirectory(dirname($path));
        $disk->makeDirectory(dirname($thumbPath));

        $image = imagecreatetruecolor($width, $height);
        $background = imagecolorallocate($image, ...$color);
        imagefilledrectangle($image, 0, 0, $width, $height, $background);
        $foreground = imagecolorallocate($image, 255, 255, 255);
        imagestring($image, 5, 12, 12, $label, $foreground);
        imagejpeg($image, $disk->path($path), 85);
        imagedestroy($image);

        $thumb = imagecreatetruecolor(240, 240);
        $thumbBackground = imagecolorallocate($thumb, ...$color);
        imagefilledrectangle($thumb, 0, 0, 240, 240, $thumbBackground);
        $thumbForeground = imagecolorallocate($thumb, 255, 255, 255);
        imagestring($thumb, 5, 12, 12, $label, $thumbForeground);
        imagejpeg($thumb, $disk->path($thumbPath), 85);
        imagedestroy($thumb);

        return [
            'path' => $path,
            'thumb_path' => $thumbPath,
            'size' => filesize($disk->path($path)),
            'thumb_size' => filesize($disk->path($thumbPath)),
            'hash' => hash_file('sha256', $disk->path($path)),
            'width' => $width,
            'height' => $height,
        ];
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function color(int $index): array
    {
        $palette = [
            [36, 99, 235],
            [220, 38, 38],
            [22, 163, 74],
            [217, 119, 6],
            [147, 51, 234],
            [8, 145, 178],
        ];

        return $palette[($index - 1) % count($palette)];
    }
}
