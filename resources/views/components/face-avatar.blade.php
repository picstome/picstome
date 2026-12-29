@props([
    'face' => null,
    'gallery' => null,
])

{{--
    Square face crop rendered purely with CSS from the stored bounding box and
    the photo's own thumbnail. No face crops are generated or stored: the
    container clips an absolutely positioned image so the chosen square of the
    original image fills it at any size.

    The crop side is computed in pixels (not normalised coordinates) so a
    portrait or landscape image still produces an undistorted square around
    the face.
--}}

@php
    $photo = $face?->photo;
    $url = $photo
        ? ($gallery
            ? \App\Services\PhotoUrlService::make($photo, $gallery)->smallThumbnail()
            : $photo->small_thumbnail_url)
        : null;
    $style = null;

    if ($face && $url) {
        $imageWidth = max(1.0, (float) ($photo->width ?: 3));
        $imageHeight = max(1.0, (float) ($photo->height ?: 2));
        $faceWidth = max(0.0, (float) $face->width) * $imageWidth;
        $faceHeight = max(0.0, (float) $face->height) * $imageHeight;
        $side = max($faceWidth, $faceHeight) * 1.55;

        if ($side <= 0) {
            $side = min($imageWidth, $imageHeight) * 0.35;
        }

        $side = max(1.0, min($side, $imageWidth, $imageHeight));
        $sideX = $side / $imageWidth;
        $sideY = $side / $imageHeight;
        $centerX = (float) $face->x + (float) $face->width / 2;
        $centerY = (float) $face->y + (float) $face->height / 2;
        $left = max(0.0, min($centerX - $sideX / 2, 1 - $sideX));
        $top = max(0.0, min($centerY - $sideY / 2, 1 - $sideY));

        $width = 100 / $sideX;
        $leftPercent = -($left / $sideX) * 100;
        $topPercent = -($top / $sideY) * 100;

        $style = sprintf(
            'width: %.3f%%; left: %.3f%%; top: %.3f%%;',
            $width,
            $leftPercent,
            $topPercent,
        );
    }
@endphp

@if ($face && $url)
    <img
        src="{{ $url }}"
        alt=""
        loading="lazy"
        draggable="false"
        class="pointer-events-none absolute max-w-none select-none"
        style="{{ $style }} height: auto;"
        data-face-avatar
    />
@else
    <span class="absolute inset-0 grid place-items-center bg-zinc-200 text-zinc-500 dark:bg-white/10 dark:text-white/60">
        <x-icon name="user" class="size-1/2" />
    </span>
@endif
