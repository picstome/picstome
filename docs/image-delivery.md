# Image delivery and CDN warming

Galleries must feel immediate while scrolling and culling. Images are served
from the configured CDN (Bunny in production) and resized variants are cached
at the edge, so every variant the UI can request is pre-warmed.

## Variants

| Variant | URL source | Size / quality | Where used |
| --- | --- | --- | --- |
| Stored grid thumb | `small_thumbnail_url` (`*.thumb.webp`) | 500 px max, WebP q82 | Grid 1x, viewer placeholder |
| Grid 2x | `thumbnail_url` | 1000 px max, WebP q82 | Grid `srcset` 1000w |
| Viewer preview | `large_thumbnail_url` | 2048 px max, WebP q82 | Viewer `srcset` 2040w, neighbor preloads |
| Zoom image | `url` | 2048 px preview (4096 px when originals are kept), WebP q82 | Loaded only when zooming |
| Face scan | `scanImage` | 1600 px max, WebP q93 | People scanner only |

Quality settings live in `config/picstome.php`: `photo_thumb_quality` and
`photo_preview_quality`. Grid cards use the stored 500 px thumbnail on 1x
screens and the 1000 px CDN variant on Retina; the gallery wall renders 36
cards per batch (`GalleryPhotoQuery::PAGE_SIZE`).

## Viewer placeholders and preloads

The viewer paints `small_thumbnail_url` as an `object-contain` placeholder
layer behind the preview. The preview fades in over it after loading, so a
cold image never leaves a blank panel. The full-resolution zoom image is not
requested until zoom is actually opened. Adjacent photos are preloaded at
their responsive display size with `imagesrcset`/`imagesizes` and low
priority; URLs of full-resolution images are never preloaded.

## Warming every variant

`WarmPhotoCdn` runs after `ProcessPhoto` and requests all display variants
(`smallThumbnail`, `thumbnail`, `largeThumbnail`, `url`) through the CDN.
Warming is best-effort: a failed variant is logged and the photo is published
anyway.

When the variant URLs change or historical photos predate a new variant, queue
the backfill for existing galleries:

```bash
php artisan photos:warm-cdn --dry-run
php artisan photos:warm-cdn --gallery=39
php artisan photos:warm-cdn
```

The command dispatches `WarmPhotoCdn` jobs for processed image photos; a queue
worker must be running. `--gallery` limits the backfill to one gallery. There
are no schema changes, so rolling back only requires reverting the code and
running the queue worker with the previous release.
