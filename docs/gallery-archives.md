# Gallery ZIP archives

Downloads are generated on demand and served as a single ZIP from object
storage. The application never builds a gallery ZIP while a gallery is being
viewed, shared or edited. The Download tab can prepare the whole gallery or the
exact set matched by the active grid filters.

## Content rules

The ZIP contains one entry per current gallery photo, narrowed to the active
selection when the user chooses a filtered download:

- processed images (JPG, PNG or TIFF) stored on `photos.path`;
- videos stored on `photos.path`;
- PDFs stored on `photos.path`;
- filters use the same `GalleryPhotoQuery` criteria as the grid: favorites,
  owner rating (never exposed to shared clients), comments, and people (all
  selected people must appear on the photo, ignoring ignored faces). Sorting
  and direction do not change the selected set and are not part of the archive
  fingerprint.

It never contains RAW files. When a RAW was processed, the extracted JPEG is
already stored on `photos.path` and is the entry that goes into the ZIP. If a
photo is still RAW-only because processing was skipped or failed, the archive
omits it and counts it as skipped; it does not run ExifTool again.

Historical `photo_versions` are not included. Only the current version of each
photo is used.

The ZIP is built with `STORE` (no recompression) and Zip64, and the entry names
are deduplicated.

## Lifecycle

1. A download is requested from the owner or shared gallery Download tab. With
   active filters the panel asks whether to download the whole gallery or the
   filtered selection (showing the active filter labels). The Prepare download
   button opens a confirmation modal; nothing is generated until the visitor
   confirms.
2. `GalleryArchiveService` creates or reuses a `gallery_archives` row and
   dispatches `BuildGalleryArchive`.
3. The job builds the ZIP in a temporary file on the queue worker and uploads
   it under `teams/{team_id}/galleries/{gallery_ulid}/archives/`.
4. Ready archives are served through a short-lived S3 presigned URL. S3 handles
   range/resume requests and PHP is not in the data path.
5. Archives expire after `PICSTOME_GALLERY_ARCHIVES_TTL_DAYS` (7 by default).
6. `gallery-archives:prune --force`, scheduled daily, deletes expired objects
   and old archive rows.

The archive row keeps the filename, canonical `selection` JSON criteria,
fingerprint, size, content counts, generated date, expiry, download count and
failure reason. The owner and shared Download tabs show this information plus
an "Available downloads" list of the latest active archive per distinct
selection, each labelled with its filters and direct download link when ready.
Shared viewers never see archives containing the internal rating filter.

## Invalidation

A ZIP is immutable, so changing a photo invalidates the whole archive:

- photo created, updated (name/path/raw path/disk/size/status/versions),
  favorited, rated, archived/unarchived or deleted;
- comments created or deleted (for the comments filter);
- gallery renamed or its `keep_original_size` setting changed;
- gallery people changed by clustering, merge, removing a face or a new face
  scan (for people-filtered archives).

The archive is marked `expired` immediately and an object-deletion job is
queued. The archive stops being served at once; the queue worker removes the
S3 object shortly afterwards, outside the web request. The next download
request generates a new archive. Rows are kept as history until pruned.
Favorite changes only invalidate the `favorites` and `selection` variants; they
do not invalidate the full-gallery archive.

If a photo changes while a ZIP is being built, the build checks the archive
status every 25 photos and again before/after upload. A cancelled build does
not upload a stale ZIP.

## Filtered selections

`GalleryArchiveService` accepts either the legacy `'all'`/`'favorites'`
variants or a canonical criteria array (`favorites`, `rating`, `comments`,
`people`). All/favorites fingerprints stay stable for existing rows; any other
combination uses `variant = 'selection'` and stores the criteria in the nullable
`gallery_archives.selection` JSON column added by
`2026_12_31_165509_add_selection_to_gallery_archives_table`. The migration is
additive. Its `down()` removes `variant = 'selection'` rows (their criteria
cannot be reconstructed without the column) and drops the column; existing
whole-gallery and favorites archive rows remain usable.

Downloads for a selection reuse the same fingerprint and cached grid query
semantics. Invalidating `selection` archives is deliberately conservative: any
photo, comment, rating, favorite, archive-state or people-membership change
marks active selection archives expired so the next request rebuilds them.

## Storage accounting

Temporary ZIPs are part of the gallery's temporary storage information. The
Download tab shows the current archive size and the total temporary ZIP storage
for that gallery (`StorageUsageService::archivesForGallery`). Archives are
**not** included in `Team::canStoreFile()` or storage-almost-full emails, so a
temporary ZIP never blocks uploads.

### The ZIP size is an estimate, then the archive's real size

The Download tab shows a size before anything is packed. That number must never
cost a round trip to storage: it is one aggregate query over the `photos`
columns.

- `size` is the processed file that goes into the ZIP. For galleries with
  `keep_original_size`, `size` is the original RAW and `stored_size` is
  `processed + thumbnail + RAW`, so the processed part is `stored_size - size`.
- Thumbnails are **never** included in the ZIP, so no thumbnail size has to be
  read at all. Using `stored_size - size` for a retained-RAW gallery includes
  the thumbnail bytes, which overestimates by a few KB per photo. That is
  acceptable for an estimate.
- `GalleryArchiveService::estimatedSize()` does the arithmetic in SQL for the
  UI; `estimatedSizeForPhoto()` does the same in PHP while building the ZIP.
- Once the archive is built, its exact size is stored on
  `gallery_archives.size_bytes` and the panel switches to `$archive->formattedSize()`
  (`resources/views/components/⚡gallery-download-panel.blade.php`).

Never list or stat bucket objects to estimate a size. `Storage::exists()` +
`Storage::size()` per photo is two HEAD requests each: on a 221-photo gallery
that was ~440 requests and 20+ seconds for a value that was already on the row.

## Queue and worker requirements

The archive job is long-running compared with photo processing:

- `PICSTOME_GALLERY_ARCHIVES_TIMEOUT` defaults to 3600 seconds.
- The queue `retry_after` must be greater than that timeout. The example
  `.env.example` uses `DB_QUEUE_RETRY_AFTER=3900`. Restart queue workers after
  changing it.
- The worker needs enough temporary disk for the largest archive plus up to
  `PICSTOME_GALLERY_ARCHIVES_DOWNLOAD_CONCURRENCY` files being downloaded. The
  job checks a configured maximum size
  (`PICSTOME_GALLERY_ARCHIVES_MAX_SIZE_BYTES`, `0` means no limit) but does not
  stream directly to S3 yet.
- The job uses `WithoutOverlapping` with a lock lifetime based on the timeout.
- ExifTool is not needed by the archive job. It remains required by the normal
  photo-processing job for RAW files.

The ZIP is generated in a temporary local file and uploaded with the S3
multipart upload performed by the storage adapter. If galleries frequently
exceed the worker disk, replace this with direct multipart streaming in a later
iteration without changing the public download flow.

### Parallel S3 downloads

The archive job builds an ordered manifest from the `photos` table in memory;
no temporary database table is needed. For S3 photos it downloads files with
`curl_multi` and writes them to the ZIP in the original order. New downloads
start as the ordered writer advances, so at most
`PICSTOME_GALLERY_ARCHIVES_DOWNLOAD_CONCURRENCY` files are ahead of the writer.
The default is `5`; `10` is a reasonable next value to test. Set it to `1` to
disable parallel downloads. Values are clamped between 1 and 20.

Parallel downloads are used only when every file uses the AWS S3 Flysystem
adapter and the cURL extension is available. Local disks, test fakes and mixed
disks keep the sequential path. Downloads are stored as
`gallery-archive-download-*` temp files and deleted as they are written; a
killed worker leaves them for `temp:cleanup`.

The job logs `Gallery archive parallel download completed` with the archive ID,
concurrency, file count, skipped count and duration. Use that log to compare
`5` and `10` before changing the default.

Before creating the temporary ZIP, the service estimates its final size with a
5% safety margin and adds the disk needed by the parallel download window (the
largest `DOWNLOAD_CONCURRENCY` files). It keeps 10% of the filesystem free. If
the result does not fit, it does not create the ZIP; it marks the archive as
failed and emails the studio owner so they can contact the administrator.


## Temporary files and cleanup

ZIPs are assembled in `PICSTOME_GALLERY_ARCHIVES_TEMP_PATH` (default
`storage/app/gallery-archives-temp`) instead of the system temp directory. The
file is removed in a `finally` block after the upload, but a killed worker can
still leave a large file behind.

The scheduled `temp:cleanup --force` command removes stale files:

- `php*` in the PHP upload temp directory (`/tmp` by default), older than 24h,
  only names without an extension; this skips logs, scripts and configuration files;
- `gallery-archive-*` in the configured temp directory and in the legacy
  system temp directory, older than the archive timeout plus a buffer (6h);
- files in `storage/app/photo-processing-temp`, older than 6h.

Run `php artisan temp:cleanup --dry-run` before a manual cleanup. The scheduled
run uses `--force`. The PHP upload files are created by PHP-FPM and may be owned
by `www-data`; if the deploy user cannot delete them, run the cleanup as the web
server user or add a root cron rule:

```bash
find /tmp -maxdepth 1 -type f -name 'php*' ! -name '*.*' -mmin +1440 -delete
```

```cron
# /etc/cron.d/picstome-temp-cleanup
15 4 * * * root find /tmp -maxdepth 1 -type f -name 'php*' ! -name '*.*' -mmin +1440 -delete
```

Large uploads that exceed the FPM `request_terminate_timeout` leave these PHP
temp files behind. Raise that timeout (and the web server/proxy timeouts) above
the largest expected upload; `set_time_limit(300)` in the Livewire component
does not override FPM's request timeout.

## Rollback

Gallery downloads always go through on-demand archives. The old streamed ZIP
fallback and its feature flag have been removed. The `gallery_archives` table is
additive, so it can remain in place if the application code is rolled back.

Rolling back `2026_12_31_165509_add_selection_to_gallery_archives_table` deletes
`variant = 'selection'` archive rows and drops the `selection` JSON column.
Whole-gallery and favorites archives stay valid; filtered archives are rebuilt
on demand if the migration is applied again. Stored ZIP objects from deleted
selection rows are cleaned up by the normal archive prune job / storage
lifecycle.

## Operations

- The bucket stays private. Presigned URLs are generated only after the owner or
  shared gallery checks pass and are valid for
  `PICSTOME_GALLERY_ARCHIVES_URL_TTL_MINUTES` (60 minutes by default).
- No S3 CORS configuration is required for this flow because the browser
  follows a redirect to storage instead of fetching the ZIP with JavaScript.
- Run `gallery-archives:prune --dry-run` before a manual cleanup. The scheduled
  run uses `--force`.
- Monitor failed archive jobs and the number of skipped files. Skipped files
  usually mean an object is missing or a RAW-only photo was never processed.

## Tests

The feature tests fake S3 and the queue. They cover:

- processed images, videos and PDFs;
- no RAW entries and current-version-only behavior;
- RAW-only and missing files counted as skipped;
- duplicate entry names;
- fingerprint reuse and invalidation on photo/gallery changes;
- owner/shared routes, password protection and presigned URLs;
- owner/shared Download tab information and owner actions;
- the prune command and storage accounting.

Run `vendor/bin/pint --dirty` and `composer test` before publishing.
