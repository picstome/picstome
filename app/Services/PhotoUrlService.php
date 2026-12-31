<?php

namespace App\Services;

use App\Enums\MediaType;
use App\Models\Gallery;
use Illuminate\Support\Facades\Storage;

/**
 * Centralizes photo and photo-version URL generation, including CDN resizing.
 * Keeping this logic here prevents divergence between current photos and
 * historical versions.
 */
class PhotoUrlService
{
    public function __construct(
        protected string $path,
        protected string $disk,
        protected ?int $id = null,
        protected bool $keepOriginalSize = false,
        protected ?string $thumbPath = null,
        protected int $version = 0,
        protected ?Gallery $gallery = null,
    ) {}

    public static function make(object $photoLike, ?Gallery $gallery = null): self
    {
        $disk = method_exists($photoLike, 'diskOrDefault')
            ? $photoLike->diskOrDefault()
            : ($photoLike->disk ?? config('picstome.disk', 's3'));

        $keep = false;

        if ($gallery) {
            $keep = (bool) $gallery->keep_original_size;
        } elseif (isset($photoLike->gallery) && is_object($photoLike->gallery)) {
            $keep = (bool) $photoLike->gallery->keep_original_size;
        } elseif (isset($photoLike->photo) && isset($photoLike->photo->gallery)) {
            $keep = (bool) $photoLike->photo->gallery->keep_original_size;
        }

        return new self(
            $photoLike->path,
            $disk,
            $photoLike->id ?? null,
            $keep,
            $photoLike->thumb_path ?? null,
            (int) ($photoLike->stored_size ?? 0),
            $gallery ?? (isset($photoLike->gallery) && is_object($photoLike->gallery) ? $photoLike->gallery : null),
        );
    }

    public function thumbnail(): string
    {
        if (! $this->isImage()) {
            return '';
        }

        return $this->cdn([
            'h' => config('picstome.photo_thumb_resize', 1000),
            'w' => config('picstome.photo_thumb_resize', 1000),
            'q' => config('picstome.photo_thumb_quality', 82),
            'output' => 'webp',
        ]);
    }

    public function smallThumbnail(): string
    {
        if (! $this->isImage()) {
            return '';
        }

        // Grid thumbnails are generated during processing so the first visit
        // does not wait for the CDN to resize the full-size original.
        if ($this->thumbPath) {
            return $this->versioned($this->storageUrl($this->thumbPath));
        }

        $size = config('picstome.photo_small_thumb_resize', 500);

        return $this->cdn([
            'h' => $size,
            'w' => $size,
            'q' => config('picstome.photo_thumb_quality', 82),
            'output' => 'webp',
        ]);
    }

    public function largeThumbnail(): string
    {
        return $this->resizedImage(
            (int) config('picstome.photo_resize', 2048),
            (int) config('picstome.photo_preview_quality', 82),
        );
    }

    /**
     * Image used by the browser face scanner: large enough to align and embed
     * small faces, smaller than the viewer preview to save download/decode.
     */
    public function scanImage(): string
    {
        return $this->resizedImage((int) config('faces.scan_image_size', 1600), 93);
    }

    protected function resizedImage(int $size, int $quality = 82): string
    {
        if (! $this->isImage()) {
            return '';
        }

        return $this->cdn([
            'h' => $size,
            'w' => $size,
            'q' => $quality,
            'output' => 'webp',
        ]);
    }

    public function portraitThumbnail(): string
    {
        if (! $this->isImage()) {
            return '';
        }

        return $this->cdn([
            'h' => 800,
            'aspect_ratio' => '2:3',
            'q' => config('picstome.photo_thumb_quality', 82),
            'output' => 'webp',
        ]);
    }

    public function coverImage(): string
    {
        if (! $this->isImage()) {
            return '';
        }

        $width = 2560;
        $height = 960;

        $fpx = (float) ($this->gallery?->cover_focal_x ?? 0.5);
        $fpy = (float) ($this->gallery?->cover_focal_y ?? 0.5);

        $params = [
            'w' => $width,
            'h' => $height,
            'q' => config('picstome.photo_preview_quality', 82),
            'output' => 'webp',
        ];

        if (in_array(config('picstome.photo_cdn_domain'), ['bunny', 'bunny.net'], true)) {
            $params['focus_crop'] = "{$width},{$height},{$fpx},{$fpy}";
        } else {
            $params['fit'] = 'cover';
            $params['a'] = 'focal';
            $params['fpx'] = $fpx;
            $params['fpy'] = $fpy;
        }

        return $this->cdn($params);
    }

    /**
     * Return the untouched storage URL, used by the full-resolution version
     * comparison UI.
     */
    public function original(): string
    {
        if (! $this->isImage()) {
            return '';
        }

        return $this->storageUrl($this->path);
    }

    /**
     * Playable URL for a video. Videos are never resized through the image
     * CDN and their bytes are never rewritten in place (processing only
     * touches images), so no cache-busting version is appended: the URL must
     * stay stable for range requests and for the CDN to keep serving it.
     */
    public function video(): string
    {
        if (! $this->isVideo()) {
            return '';
        }

        return $this->storageUrl($this->path);
    }

    public function url(): string
    {
        if (! $this->isImage()) {
            return '';
        }

        $height = $this->keepOriginalSize
            ? config('picstome.photo_resize', 2048) * 2
            : config('picstome.photo_resize', 2048);
        $width = $height;

        return $this->cdn([
            'h' => $height,
            'w' => $width,
            'q' => config('picstome.photo_preview_quality', 82),
            'output' => 'webp',
        ]);
    }

    protected function isImage(): bool
    {
        return MediaType::isImagePath($this->path);
    }

    protected function isVideo(): bool
    {
        return MediaType::isVideoPath($this->path);
    }

    /**
     * Append the content version so a CDN re-fetches an object after the
     * processed bytes were overwritten in place.
     */
    protected function versioned(string $url): string
    {
        if ($this->version <= 0) {
            return $url;
        }

        return $url.(str_contains($url, '?') ? '&' : '?').'v='.$this->version;
    }

    /**
     * Resolve a disk URL using the configured public/CDN base before falling
     * back to the filesystem adapter (which is what fake disks expose).
     */
    public function storageUrl(string $path): string
    {
        $diskConfig = config("filesystems.disks.{$this->disk}", []);
        $baseUrl = $diskConfig['url'] ?? null;

        if (! $baseUrl && isset($diskConfig['origin'], $diskConfig['bucket'])) {
            $baseUrl = rtrim($diskConfig['origin'], '/').'/'.$diskConfig['bucket'];
        }

        if ($baseUrl) {
            return rtrim($baseUrl, '/').'/'.ltrim($path, '/');
        }

        return Storage::disk($this->disk)->url($path);
    }

    protected function cdn(array $params): string
    {
        $originalUrl = $this->storageUrl($this->path);
        $cdn = config('picstome.photo_cdn_domain', 'wsrv.nl');

        if ($cdn === 'bunny' || $cdn === 'bunny.net') {
            $bunnyParams = [];

            foreach (['w', 'h', 'q', 'output', 'fit', 'a', 'fpx', 'fpy', 'focus_crop', 'aspect_ratio'] as $key) {
                if (isset($params[$key])) {
                    $map = [
                        'w' => 'width',
                        'h' => 'height',
                        'q' => 'quality',
                        'output' => 'format',
                        'fit' => 'fit',
                        'a' => 'gravity',
                        'fpx' => 'fpx',
                        'fpy' => 'fpy',
                        'focus_crop' => 'focus_crop',
                        'aspect_ratio' => 'aspect_ratio',
                    ];
                    $bunnyParams[$map[$key]] = $params[$key];
                }
            }

            if ($this->version > 0) {
                $bunnyParams['v'] = $this->version;
            }

            return $originalUrl.'?'.http_build_query($bunnyParams);
        }

        if ($this->version > 0) {
            $params['v'] = $this->version;
        }

        if ($cdn === 'i0.wp.com') {
            $subdomainIndex = $this->id ? $this->id % 4 : 0;
            $cdn = 'https://i'.$subdomainIndex.'.wp.com';
            $strippedUrl = preg_replace('/^https?:\/\//', '', $originalUrl);

            return $cdn.'/'.$strippedUrl.'?'.http_build_query($params);
        }

        return 'https://'.$cdn.'/?'.http_build_query(array_merge(['url' => $originalUrl], $params));
    }
}
