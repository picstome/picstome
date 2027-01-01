# Gallery faces ("Personas")

Browser-only face detection, grouping and gallery filtering. Nothing is inferred
on the server: PHP stores results and serves SQL filters, while the
photographer's browser runs the models in a Web Worker.

## Loading and isolation

- People is a **filter on the single Photos grid** in owner and shared
  galleries. Clicking the People button opens the People panel above the same
  grid; selecting people filters that grid. Favorites, Comments and People act
  as mutually exclusive shortcuts (opening one clears the previous shortcut);
  in the owner panel the star rating filter still combines with the active
  shortcut. The panel markup is only rendered while the People filter is open;
  clients only see the button when the gallery has people.
- The People panel includes a name search and renders 12 people per batch with
  a "Load more people" button instead of a long horizontal strip. Client-side
  search/limit avoids extra database queries; photo counts still come from the
  cached gallery people summary. The shared group edge case (person count can
  change) is refreshed on the next Livewire render.
- `resources/js/faces.js` is a Vite entry but is **not** included in the app
  layout. It is imported on demand by `window.loadPicstomeFaces()` (or
  `window.retryPicstomeFaces()`), defined only on the owner gallery page.
- The worker (`resources/js/face-scan.worker.js`) and all ML models load only
  after the photographer clicks the scan button in the People tab (or the
  conditional "Detect people" item in the gallery action menu) / resumes a
  scan. On other app pages no face JS, worker, WASM or model asset is requested.
- The scan button only appears while there is pending, processing or ungrouped
  work (`facesNeedWork`): new photos, a paused/running scan, or faces awaiting
  clustering. A finished gallery without new uploads has no scan button; the
  action menu item uses the same condition.
- The dock markup ships as an inert `<template id="face-scan-dock-template">`
  on the owner gallery. On first use the module clones it into the persistent
  `#face-scan-mount` element in `layouts/app.blade.php`, so it survives
  `wire:navigate` while the worker keeps running.
- Server full-page reload loses the worker; the SQL state is the source of
  truth and the gallery button becomes "Continue analysis" when work remains.
- Clients (shared galleries) never load `faces.js`; they only get the
  pre-computed People strip and SQL filter.
- The owner Closeup panel reuses the stored `PhotoFace` boxes when the photo's
  scan is current, so opening it does not load YuNet/ONNX Runtime again; it
  only imports the MediaPipe landmarker for eye/expression measurements.
  It shows the assigned person's name and opens the shared person editor
  (rename, merge, remove face) from `ManagesPersonEditor`; without a current
  scan it falls back to live YuNet detection.

## Models and pipeline

All models are permissively licensed. External URLs are centralized in
`resources/js/face-detection.js` (`FACE_ASSETS`), shared by the gallery worker
and the Closeup panel; `config/faces.php` stores the pipeline version and
server-side limits.

| Stage | Model / runtime | License |
|---|---|---|
| Detector (both People scan and Closeup panel) | YuNet 2023mar (`face_detection_yunet_2023mar.onnx`, ONNX Runtime Web, threshold 0.6, NMS 0.35) | MIT |
| Alignment landmarks | YuNet 5 points for every scan face | MIT |
| Embedding | SFace `face_recognition_sface_2021dec.onnx` (128 float32, L2-normalised) | Apache-2.0 |
| Runtime | ONNX Runtime Web 1.22.0 (WASM, single-threaded) | MIT |
| Closeup-only eye/expression measurement | MediaPipe Tasks Vision 1.2.2 + FaceLandmarker | Apache-2.0 |

`resources/js/face-scan.worker.js` uses YuNet for detection and landmarks and
SFace for embeddings; `resources/views/partials/closeup-panel-script.blade.php`
uses the same YuNet entry and only adds MediaPipe FaceLandmarker for blink and
expression data.

`config('faces.model_version')` is stored on every face and inside the scan
version key. Bumping it marks all photos pending again. **Operational note:**
re-analysis replaces faces for each photo and removes people that become empty,
so manual names/merges are lost when changing `model_version`; only do it before
a batch is released or add a migration plan for names first.

Detection is precision-first: faces smaller than 36 px in the 1600 px scan
canvas are skipped (tiny faces produce unreliable embeddings) and duplicates
across both detectors are merged with IoU NMS. Clusters are never merged if they
share a photo (a person appears at most once in a group photo), which also
prevents sibling/twin cross-merges.

Clustering has two modes (`CLUSTER_SETTINGS` in
`resources/js/face-scan.worker.js`):

- **Conservative** (no recurring person yet): greedy SFace cosine ≥ 0.55 seeds
  with a 0.05 margin over the runner-up and ±centroid merge at ≥ 0.55. Unique
  faces in unrelated group photos stay separate.
- **Recurring gallery** (a seed cluster has at least 8 faces): quality ≥ 0.75
  faces become anchors, seed clusters are average-linkage merged at ≥ 0.265
  (with the same-photo cannot-link rule), then remaining faces are attached
  only when the mean of their top-5 similarities to an anchor is ≥ 0.50.
  Unmatched low-confidence detections are marked ignored by the browser
  clusterer (`ignored_face_ids`) instead of inflating the People tab with one
  face per person.

The People tab lists groups ordered by photo count (most frequent first).
Owners can rename a person, remove wrong faces, merge one person into another
(searchable target list with cover thumbnails, photo counts and a
confirmation), or link the person to an existing client of the gallery's team
(`gallery_people.customer_id`, nullable FK with `nullOnDelete`). When a client
is linked, `GalleryPerson::displayName()` uses the client's current name and
keeps the custom `name` as a fallback if the client is deleted or unlinked.
Client linking is only available in the owner person editor (never in the
shared rename modal) and every save re-checks gallery update authorization plus
the team scope of the selected client. Shared visitors cannot see the edit
control for linked people or rename them through the server action. Showing a
client's photos in the client detail page is intentionally not implemented
yet; `Customer::people()` is ready for that future query.

Sharing has a per-gallery switch `share_clients_can_rename_people` (default
off, configured in **Manage → Share**). When enabled, visitors on the shared
gallery can rename people from the People tab through a name-only modal; the
server enforces the switch (re-reading fresh sharing state), requires a
non-empty name up to 100 characters and rate-limits changes to 10 per minute
per gallery/IP. Clients can never merge, delete or remove faces. Turning the
switch off immediately hides and blocks renaming while keeping names already
saved.

## Admin-only rollout

The whole People feature is gated in `config/picstome.php`:

- `PICSTOME_FACES_FEATURE_ENABLED` (default `true`) is the operational kill
  switch.
- `PICSTOME_FACES_FEATURE_ADMIN_ONLY` (default `true`) limits the feature to
  admins listed in `PICSTOME_ADMIN_EMAILS`. Galleries owned by an admin expose
  the feature to their public shared link too, so the client view can be
  tested; other photographers and their clients see no People tab, scan UI,
  rename controls or face JS. The `/galleries/{gallery}/faces/*` API returns
  403 for non-admins and disabled features.

Set `PICSTOME_FACES_FEATURE_ADMIN_ONLY=false` (then clear config cache in
production) to roll the feature out to every photographer.

## Server API

Owner-only routes (`auth`, `verified`, `can:update,gallery`), see
`routes/web.php` and `GalleryFaceScanController`:

| Method | Route | Purpose |
|---|---|---|
| GET | `/galleries/{gallery}/faces/state` | Counts, resume state, clustering readiness |
| POST | `/galleries/{gallery}/faces/claim` | Lease a batch (default 5) for a browser scan token |
| POST | `/galleries/{gallery}/faces/results` | Validate/store embeddings, bounding boxes, errors |
| POST | `/galleries/{gallery}/faces/retry-failed` | Make failed photos pending again |
| GET | `/galleries/{gallery}/faces/cluster-data` | Existing people + all non-ignored embeddings with `photo_id` |
| GET | `/galleries/{gallery}/faces/photos/{photo}` | Current stored faces (with person names) for the Closeup panel |
| POST | `/galleries/{gallery}/faces/clusters` | Apply browser-proposed clusters + optional `ignored_face_ids` to **unassigned** faces |

Tables (migrations `2026_12_28_223326_create_gallery_people_and_faces_tables`
and `2026_12_29_130000_add_face_query_indexes`): `gallery_people`, `photo_faces`,
`photo_face_scans`. The composite covering indexes serve the People counts,
person-filtered photo queries and per-photo lookups. Embeddings are packed
little-endian float32 (512 bytes for 128 dimensions) in a binary column and
hidden from serialization. Photos with new versions become pending again;
results for stale versions or expired claims are ignored. Claiming/receiving
results locks the gallery row, making batches idempotent and safe across tabs.

## Mutual exclusion with uploads

Uploads and face analysis are mutually exclusive while either has unfinished
work:

- `uploads.faceScanBusy` / `faceScanGalleryId` (mirrored by an Alpine effect
  in `faces.js`) disable "Add files", the file input, the drag/drop overlay and
  the "Detect people" controls, and `PicstomeUploads.enqueue()` refuses files.
- `PicstomeFaces.start()` / `retryFailedFor()` refuse to run while
  `uploads.hasPendingUploads` is true and show a notice in the dock.
- Pausing a scan still blocks uploads until it is resumed and completed or
  cancelled, so the two docks never compete for the bottom-right corner.

## People UI

- Owner gallery: the **People** filter renders `x-gallery-people` above the
  unified photo grid, with the conditional scan button, retry-failed action,
  search and multi-select face grid. The filter is always available to owners;
  the scan button only appears while `facesNeedWork` is true.
- Shared gallery: the **People** filter appears only when the gallery has
  people, renders the selector without management controls, and filters the
  same photo grid. Old `?activeTab=people&people[]=…` bookmarks are normalised
  to the unified Photos view; canonical URLs keep `people[]=…`.
- Multi-select: clicking faces toggles them in `personIds` (`?people[]=ID`).
  Multiple selected people are **ANDed**: only photos containing every
  selected person are shown. Names of selected people appear in the tab header,
  and the "Everyone / All photos" card clears the selection.
- Viewers carry the active filter query (`favorites`, `comments`, `people[]`
  and owner rating/sort), keep previous/next inside the filtered list, and
  return to the Photos grid with the matching filter and `#photo-{id}` anchor.
- `GalleryPhotoQuery` owns the `people` filter (ANDed `whereHas` clauses), its
  cache key and combination with rating; `GalleryPeopleService` owns all
  membership mutations and refreshes covers/positions/cache invalidation.
- `Person` labels are gallery-scoped: unnamed groups display as "Person N"
  using `position`; names are never shared across galleries.

## Privacy / operations

- Embeddings and bounding boxes are biometric data stored per gallery. They
  are only sent when the photographer starts a scan, are deleted with the photo
  or gallery (FK cascade), and are not used for training.
- The browser fetches images from the existing image CDN; the worker never
  uploads image bytes. The scanner requests a 1600 px variant through
  `PhotoUrlService::scanImage()` (`faces.scan_image_size`), matching the
  worker's scan canvas instead of downloading the 2048 px viewer preview.
- If the tab closes mid-scan, claimed photos become claimable again after the
  lease (`faces.lease_seconds`, 180 s). Reusing the browser token from
  `localStorage` reclaims its own batch immediately.
- Rollback: `php artisan migrate:rollback --step=1` drops only the three
  feature tables; no existing tables are modified.

## Sample galleries (devel)

- Groups: <https://devel.picstome.com/galleries/37> — "Personas · Bodas y grupos" (shared: `/shares/01MAZE4WZA0FEKYSA3RBEFVANQ/personas-bodas-y-grupos`)
- Sports: <https://devel.picstome.com/galleries/38> — "Personas · Deportes" (shared: `/shares/01MAZE59322PTVZT34PGFDYG36/personas-deportes`)

Photos used for these galleries (all CC/PD/Unsplash; attribution required for
CC BY / BY-SA files; the Unsplash files are under the Unsplash License):

| File | Author / source | License |
|---|---|---|
| `groups/01-wedding-party-vintage.jpg` | Collins, Tudor Washington — [Group portrait of bride and groom and wedding guests (AM 75359-1)](https://commons.wikimedia.org/wiki/File:Group_portrait_of_bride_and_groom_and_wedding_guests_(AM_75359-1).jpg) | CC BY 4.0 |
| `groups/02-wedding-party-meiji.jpg` | Sgroey — [Wedding Party Photo at Meiji Shrine Tokyo](https://commons.wikimedia.org/wiki/File:Wedding_Party_Photo_at_Meiji_Shrine_Tokyo.jpg) | CC BY-SA 4.0 |
| `groups/03-wedding-party-begg.jpg` | Dundas Museum and Archives — [Photograph of the Begg Wedding party](https://commons.wikimedia.org/wiki/File:Photograph_of_the_Begg_Wedding_party_(9152069768).jpg) | No restrictions |
| `groups/04-school-friends.jpg` | Michelle_Maria — [Japanese junior high school girls posing…](https://commons.wikimedia.org/wiki/File:Japanese_junior_high_school_girls_posing_for_a_peace_in_front_of_a_temple.jpg) | CC0 |
| `groups/05-meetup-four.jpg` | Charrie Anne Nacor — [09282024 PPC Meetup-1](https://commons.wikimedia.org/wiki/File:09282024_PPC_Meetup-1.jpg) | CC BY-SA 4.0 |
| `groups/06-meetup-five.jpg` | Charrie Anne Nacor — [09282024 PPC Meetup-2](https://commons.wikimedia.org/wiki/File:09282024_PPC_Meetup-2.jpg) | CC BY-SA 4.0 |
| `groups/07-family-bihar.jpg` | Michael T Balonek — [Kumbh Mela family from Bihar](https://commons.wikimedia.org/wiki/File:2019_Feb_04_-_Kumbh_Mela_-_Portrait_29_-_Family_from_Bihar.jpg) | CC BY-SA 4.0 |
| `groups/08-wedding-guests-union-church.jpg` | Keene Public Library — [Wedding Guests Gathered in Union Church](https://commons.wikimedia.org/wiki/File:Wedding_Guests_Gathered_in_Union_Church_in_Spofford_New_Hampshire_(4711866713).jpg) | No restrictions |
| `groups/09-wedding-ceremony-crowd.jpg` | Unsplash (`photo-1511285560929-80b456fea0bc`) | Unsplash License |
| `groups/10-event-crowd.jpg` | Lula Oficial — [Encontro com a Cultura](https://commons.wikimedia.org/wiki/File:02.06.2022_-_LULA_NO_RS_-_Encontro_com_a_Cultura_-_Porto_Alegre_(52245260437).jpg) | CC BY-SA 4.0 |
| `groups/11-friends-backs.jpg` | Unsplash (`photo-1529156069898-49953e39b3ac`) | Unsplash License |
| `groups/12-wedding-party-vintage-b.jpg` | Collins, Tudor Washington — [Group portrait (AM 75363-1)](https://commons.wikimedia.org/wiki/File:Group_portrait_of_bride_and_groom_and_wedding_guests_(AM_75363-1).jpg) | CC BY 4.0 |
| `groups/13-wedding-party-vintage-c.jpg` | Collins, Tudor Washington — [Group portrait (AM 75364-1)](https://commons.wikimedia.org/wiki/File:Group_portrait_of_bride_and_groom_and_wedding_guests_(AM_75364-1).jpg) | CC BY 4.0 |
| `groups/14-punjabi-wedding-group.jpg` | Raja Photographer (Khalsa Studio) — [Punjabi wedding group](https://commons.wikimedia.org/wiki/File:Group_photo_-_Punjabi_wedding_-_February_2016.jpg) | CC BY-SA 4.0 |
| `groups/15-wedding-couch-group.jpg` | thierrytutin — [Siouar Sergio Wedding 2016](https://commons.wikimedia.org/wiki/File:Siouar_Sergio_Wedding_2016_(27373889202).jpg) | CC BY 2.0 |
| `groups/16-family-portrait.jpg` | 【Ｊ】 — [A family portrait during Chinese New Year in Taiwan](https://commons.wikimedia.org/wiki/File:A_family_portrait_during_Chinese_New_Year_in_Taiwan.jpg) | CC BY 2.0 |
| `groups/17-family-outdoor.jpg` | Photokadaffi — [Kdfvillage3](https://commons.wikimedia.org/wiki/File:Kdfvillage3.JPG) | CC BY-SA 4.0 |
| `groups/18-community-bridge.jpg` | Loren Kerns — [BridgeWeek 2024](https://commons.wikimedia.org/wiki/File:BridgeWeek_2024_-_54005982617.jpg) | CC BY 2.0 |
| `groups/19-astronaut-selfie.jpg` | NASA/Robert Hines — [2017 class of NASA astronauts selfie](https://commons.wikimedia.org/wiki/File:2017_class_of_NASA_astronauts_selfie_in_August_2019.jpg) | Public domain |
| `groups/20-wedding-party-vintage-d.jpg` | Collins, Tudor Washington — [Group portrait (AM 75365-1)](https://commons.wikimedia.org/wiki/File:Group_portrait_of_bride_and_groom_and_wedding_guests_(AM_75365-1).jpg) | CC BY 4.0 |
| `sports/01-kids-football-huddle.jpg` | Unsplash (`photo-1526232761682-d26e03ac148e`) | Unsplash License |
| `sports/02-cycling-peloton.jpg` | Unsplash (`photo-1517649763962-0c623066013b`) | Unsplash License |
| `sports/03-volleyball-celebration.jpg` | Unsplash (`photo-1547347298-4074fc3086f0`) | Unsplash License |
| `sports/04-irish-soccer-team.jpg` | Irish Defence Forces — [MINURCAT Irish Soccer team](https://commons.wikimedia.org/wiki/File:MINURCAT_Irish_Soccer_team_(4174474456).jpg) | CC BY 2.0 |
| `sports/05-michigan-basketball-huddle.jpg` | flickr user rrescot — [Michigan Wolverines Basketball Team in Huddle](https://commons.wikimedia.org/wiki/File:20091219_Michigan_Wolverines_Basketball_Team_in_Huddle.jpg) | CC BY 2.0 |
| `sports/06-brown-basketball-huddle.jpg` | Kenneth C. Zirkel — [2022-2023 Brown mens Basketball team](https://commons.wikimedia.org/wiki/File:2022-2023_Brown_mens_Basketball_team.jpg) | CC BY-SA 4.0 |
| `sports/07-arlington-basketball-team.jpg` | Dan Bida UTA Athletics Collection — [Arlington State College 1964-1965 Basketball Team Photo](https://commons.wikimedia.org/wiki/File:Arlington_State_College_1964-1965_Basketball_Team_Photo_(10020908).jpg) | CC BY 4.0 |
| `sports/08-soccer-sliding.jpg` | Steffen Prößdorf — [Deutschland-Estland StP 2255](https://commons.wikimedia.org/wiki/File:2019-06-11_Fu%C3%9Fball,_M%C3%A4nner,_L%C3%A4nderspiel,_Deutschland-Estland_StP_2255_LR10_by_Stepro.jpg) | CC BY-SA 4.0 |
| `sports/09-soccer-duel.jpg` | Steffen Prößdorf — [Deutschland-Estland StP 2266](https://commons.wikimedia.org/wiki/File:2019-06-11_Fu%C3%9Fball,_M%C3%A4nner,_L%C3%A4nderspiel,_Deutschland-Estland_StP_2266_LR10_by_Stepro.jpg) | CC BY-SA 4.0 |
| `sports/10-soccer-starting-xi.jpg` | Steffen Prößdorf — [Deutschland-Estland StP 2113](https://commons.wikimedia.org/wiki/File:2019-06-11_Fu%C3%9Fball,_M%C3%A4nner,_L%C3%A4nderspiel,_Deutschland-Estland_StP_2113_LR10_by_Stepro.jpg) | CC BY-SA 4.0 |
| `sports/11-basketball-women.jpg` | Johnmaxmena2 — [Missourivalleywomans2013](https://commons.wikimedia.org/wiki/File:Missourivalleywomans2013.jpg) | CC BY-SA 3.0 |
| `sports/12-marathon-group.jpg` | Adam Jones — [Marathon Runners, Biei, Hokkaido](https://commons.wikimedia.org/wiki/File:Marathon_Runners_-_Biei_-_Hokkaido_-_Japan_(48028560131).jpg) | CC BY-SA 2.0 |
| `sports/13-cycling-winners.jpg` | Sixdays-Night — [Die Sieger der ersten Sixdays-Night](https://commons.wikimedia.org/wiki/File:Die_Sieger_der_ersten_Sixdays-Night.jpg) | CC BY-SA 4.0 |
