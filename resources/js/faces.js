/**
 * Persistent browser face scanner.
 *
 * The heavy work runs in a module Web Worker (YuNet detector/landmarks +
 * SFace embeddings via ONNX Runtime Web). This store owns the UI state, talks to the Laravel
 * batch endpoints and keeps the job alive across `wire:navigate`, exactly
 * like the uploader. SQL remains the source of truth, so closing the tab only
 * pauses the scan and the next visit can resume from the next pending photo.
 *
 * Only one of uploads or face scanning may be unfinished at a time: both use
 * the same bottom-right dock and the browser already has enough work with one
 * of them.
 */

const STORAGE_KEY = 'picstome-faces-active-scan';
const UNFINISHED_PHASES = ['preparing', 'analyzing', 'clustering', 'paused'];
const POLL_INTERVAL = 1500;
const RATE_WINDOW_MS = 60000;

// Worker and pending promises stay outside Alpine's reactive proxy. Proxying a
// Worker or a Map breaks its internal slots and would also make every job
// bookkeeping mutation trigger reactivity for no reason.
let worker = null;
let workerWarm = false;
let jobId = 0;
const jobs = new Map();

function config() {
    return window.PicstomeFacesConfig ?? {};
}

function labels() {
    return config().labels ?? {};
}

function label(key, replacements = {}) {
    let text = labels()[key] ?? key;

    Object.entries(replacements).forEach(([name, value]) => {
        text = text.replace(`:${name}`, String(value));
    });

    return text;
}

function sleep(milliseconds) {
    return new Promise((resolve) => window.setTimeout(resolve, milliseconds));
}

function formatDuration(seconds) {
    const total = Math.max(1, Math.round(seconds));

    if (total < 60) {
        return `${total}s`;
    }

    const minutes = Math.floor(total / 60);
    const remainingSeconds = total % 60;

    if (minutes < 60) {
        return remainingSeconds > 0 ? `${minutes}m ${remainingSeconds}s` : `${minutes}m`;
    }

    const hours = Math.floor(minutes / 60);
    const remainingMinutes = minutes % 60;

    return remainingMinutes > 0 ? `${hours}h ${remainingMinutes}m` : `${hours}h`;
}

function newToken() {
    if (window.crypto?.randomUUID) {
        return window.crypto.randomUUID();
    }

    // Fallback for insecure contexts (plain HTTP): still unique enough for a
    // per-browser uuid-shaped claim token.
    const bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');

    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

function readMarker() {
    try {
        const raw = window.localStorage.getItem(STORAGE_KEY);

        if (!raw) {
            return null;
        }

        const marker = JSON.parse(raw);

        if (!marker?.galleryId || !marker?.token) {
            return null;
        }

        return {
            galleryId: String(marker.galleryId),
            galleryName: marker.galleryName ?? '',
            token: String(marker.token),
        };
    } catch (exception) {
        return null;
    }
}

function writeMarker(marker) {
    try {
        window.localStorage.setItem(STORAGE_KEY, JSON.stringify(marker));
    } catch (exception) {
        // Private mode: the scan still works during this page session.
    }
}

function clearMarker() {
    try {
        window.localStorage.removeItem(STORAGE_KEY);
    } catch (exception) {
        // Ignore storage restrictions.
    }
}

function createFaceScanStore() {
    return {
        galleryId: null,
        galleryName: '',
        token: null,

        phase: 'idle',
        open: false,
        collapsed: false,
        closePrompt: false,

        serverState: null,
        localProcessed: 0,
        currentPhoto: '',
        error: null,
        notice: null,

        running: false,
        pausedRequested: false,
        cancelRequested: false,

        rateSamples: [],

        get totalCount() {
            return Number(this.serverState?.total ?? 0);
        },

        get resolvedCount() {
            return Math.min(this.totalCount, Number(this.serverState?.resolved ?? 0) + this.localProcessed);
        },

        get failedCount() {
            return Number(this.serverState?.failed ?? 0);
        },

        get hasUnfinishedWork() {
            return this.galleryId !== null && UNFINISHED_PHASES.includes(this.phase);
        },

        get isRunning() {
            return this.running;
        },

        /** Blocks uploads while a scan is preparing, running, clustering or paused. */
        get blocksUploads() {
            return this.hasUnfinishedWork;
        },

        get percent() {
            if (this.phase === 'done') {
                return 100;
            }

            if (this.totalCount === 0) {
                return 0;
            }

            return Math.max(0, Math.min(100, Math.floor((this.resolvedCount / this.totalCount) * 100)));
        },

        get showChip() {
            return !this.open && this.hasUnfinishedWork;
        },

        get phaseLabel() {
            if (this.phase === 'preparing') {
                return label('preparing');
            }

            if (this.phase === 'analyzing') {
                return label('analyzing');
            }

            if (this.phase === 'clustering') {
                return label('clustering');
            }

            if (this.phase === 'paused') {
                return label('paused');
            }

            if (this.phase === 'done') {
                return label('done');
            }

            if (this.phase === 'error') {
                return label('failed');
            }

            return '';
        },

        get progressLabel() {
            if (this.phase === 'done') {
                return `${this.totalCount} / ${this.totalCount}`;
            }

            if (this.phase === 'clustering') {
                return label('grouping');
            }

            if (this.phase === 'preparing') {
                return label('preparingHint');
            }

            if (this.totalCount === 0) {
                return '';
            }

            return `${this.resolvedCount} / ${this.totalCount}`;
        },

        get etaLabel() {
            if (this.phase !== 'analyzing' || this.rateSamples.length < 2) {
                return '';
            }

            const cutoff = performance.now() - RATE_WINDOW_MS;
            const samples = this.rateSamples.filter((sample) => sample.at >= cutoff);

            if (samples.length < 2) {
                return '';
            }

            const first = samples[0];
            const last = samples[samples.length - 1];
            const elapsedSeconds = (last.at - first.at) / 1000;
            const processed = last.resolved - first.resolved;

            if (elapsedSeconds < 2 || processed < 2) {
                return '';
            }

            const rate = processed / elapsedSeconds;
            const remaining = Math.max(0, this.totalCount - this.resolvedCount);

            if (rate <= 0 || remaining === 0) {
                return '';
            }

            return label('remaining', { time: formatDuration(remaining / rate) });
        },

        get hasFaces() {
            return Boolean(this.serverState?.has_faces);
        },

        get peopleCount() {
            return Number(this.serverState?.people_count ?? 0);
        },

        /** JSON API path for the current gallery. */
        url(kind) {
            const template = config().routes?.[kind] ?? '';
            const id = this.galleryId === null ? '__gallery__' : encodeURIComponent(String(this.galleryId));

            return template.replace('__gallery__', id);
        },

        async api(kind, {method = 'GET', body = null} = {}) {
            const headers = {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            };

            if (config().csrfToken) {
                headers['X-CSRF-TOKEN'] = config().csrfToken;
            }

            if (body !== null) {
                headers['Content-Type'] = 'application/json';
            }

            const response = await fetch(this.url(kind), {
                method,
                credentials: 'same-origin',
                headers,
                body: body === null ? undefined : JSON.stringify(body),
            });

            let payload = null;

            try {
                payload = await response.json();
            } catch (exception) {
                payload = null;
            }

            if (!response.ok) {
                const firstError = payload?.errors ? Object.values(payload.errors).flat()[0] : null;
                const message = firstError || payload?.message || `Request failed (${response.status})`;
                const error = new Error(message);
                error.status = response.status;
                throw error;
            }

            return payload;
        },

        uploadsBusy() {
            const uploads = window.Alpine?.store('uploads') ?? window.PicstomeUploads;

            return Boolean(uploads?.hasPendingUploads);
        },

        ensureWorker() {
            if (worker) {
                return worker;
            }

            worker = new Worker(new URL('./face-scan.worker.js', import.meta.url), {type: 'module'});

            worker.onmessage = (event) => {
                const data = event.data ?? {};
                const pending = jobs.get(data.id);

                if (!pending) {
                    return;
                }

                jobs.delete(data.id);

                if (data.ok) {
                    pending.resolve(data);
                } else {
                    const error = new Error(data.error || 'worker-failed');
                    error.fatal = Boolean(data.fatal);
                    pending.reject(error);
                }
            };

            worker.onerror = (event) => {
                const error = new Error(event.message || 'worker-crashed');
                error.fatal = true;

                for (const pending of jobs.values()) {
                    pending.reject(error);
                }

                jobs.clear();

                if (worker) {
                    worker.terminate();
                    worker = null;
                }

                workerWarm = false;
            };

            return worker;
        },

        ask(type, payload = {}) {
            const target = this.ensureWorker();
            const id = ++jobId;

            return new Promise((resolve, reject) => {
                jobs.set(id, {resolve, reject});
                target.postMessage({id, type, ...payload});
            });
        },

        async warmup() {
            if (workerWarm) {
                return;
            }

            try {
                await this.ask('warmup');
                workerWarm = true;
            } catch (error) {
                // A failed model download leaves the worker with a rejected
                // engine promise; recreate it on the next retry.
                if (worker) {
                    worker.terminate();
                    worker = null;
                }

                jobs.clear();
                workerWarm = false;
                throw error;
            }
        },

        /**
         * Entry point from the gallery button. Starts a fresh scan or resumes
         * the current one when it belongs to the same gallery.
         */
        async start(galleryId, galleryName = '') {
            const id = String(galleryId);

            if (this.running) {
                this.open = true;

                return;
            }

            if (this.uploadsBusy()) {
                this.notice = label('blockedByUploads');
                this.open = true;

                return;
            }

            if (this.galleryId === id && this.phase === 'paused') {
                this.open = true;
                this.resume();

                return;
            }

            if (this.hasUnfinishedWork) {
                this.notice = label('finishCurrent');
                this.open = true;

                return;
            }

            // Reuse the saved token when retrying the same gallery so any
            // claims left by a closed tab can be resumed immediately.
            const marker = readMarker();
            const token = marker?.galleryId === id ? marker.token : newToken();

            this.galleryId = id;
            this.galleryName = galleryName || marker?.galleryName || '';
            this.token = token;
            this.phase = 'preparing';
            this.open = true;
            this.collapsed = false;
            this.closePrompt = false;
            this.serverState = null;
            this.localProcessed = 0;
            this.currentPhoto = '';
            this.error = null;
            this.notice = null;
            this.pausedRequested = false;
            this.cancelRequested = false;
            writeMarker({galleryId: id, galleryName: this.galleryName, token});

            await this.runScan();
        },

        async resume() {
            if (this.running || !this.galleryId) {
                return;
            }

            if (this.uploadsBusy()) {
                this.notice = label('blockedByUploads');
                this.open = true;

                return;
            }

            this.open = true;
            this.error = null;
            this.notice = null;
            this.pausedRequested = false;
            this.cancelRequested = false;
            this.phase = 'preparing';
            writeMarker({galleryId: this.galleryId, galleryName: this.galleryName, token: this.token});

            await this.runScan();
        },

        async retryFailed() {
            if (this.running || !this.galleryId) {
                return;
            }

            if (this.uploadsBusy()) {
                this.notice = label('blockedByUploads');
                this.open = true;

                return;
            }

            this.open = true;
            this.error = null;
            this.notice = null;
            this.pausedRequested = false;
            this.cancelRequested = false;

            try {
                const response = await this.api('retry', {
                    method: 'POST',
                    body: {token: this.token},
                });
                this.serverState = response.state;
            } catch (error) {
                this.error = error.message;
                this.phase = 'error';

                return;
            }

            this.phase = 'preparing';
            writeMarker({galleryId: this.galleryId, galleryName: this.galleryName, token: this.token});
            await this.runScan();
        },

        async retryFailedFor(galleryId, galleryName = '') {
            const id = String(galleryId);

            if (this.running) {
                this.open = true;

                return;
            }

            if (this.uploadsBusy()) {
                this.notice = label('blockedByUploads');
                this.open = true;

                return;
            }

            const marker = readMarker();
            const sameGallery = this.galleryId === id || marker?.galleryId === id;

            if (!sameGallery) {
                this.galleryId = id;
                this.galleryName = galleryName || marker?.galleryName || '';
                this.token = marker?.galleryId === id ? marker.token : newToken();
                this.serverState = null;
                this.localProcessed = 0;
                this.phase = 'paused';
                writeMarker({galleryId: id, galleryName: this.galleryName, token: this.token});
            }

            await this.retryFailed();
        },

        pause() {
            if (!this.running) {
                if (this.hasUnfinishedWork) {
                    this.phase = 'paused';
                }

                return;
            }

            this.pausedRequested = true;
        },

        pauseAndHide() {
            this.closePrompt = false;
            this.pausedRequested = true;
            this.open = false;
        },

        async cancel() {
            this.pausedRequested = false;
            this.cancelRequested = true;

            if (!this.running) {
                this.finishCancellation();
            }
        },

        finishCancellation() {
            this.phase = 'idle';
            this.open = false;
            this.collapsed = false;
            this.closePrompt = false;
            this.running = false;
            this.galleryId = null;
            this.galleryName = '';
            this.token = null;
            this.serverState = null;
            this.localProcessed = 0;
            this.currentPhoto = '';
            this.error = null;
            this.notice = null;
            this.pausedRequested = false;
            this.cancelRequested = false;
            this.rateSamples = [];
            clearMarker();
        },

        dismiss() {
            this.open = false;
            this.collapsed = false;
            this.closePrompt = false;
            this.notice = null;

            if (this.phase === 'done' || this.phase === 'error' || this.phase === 'idle') {
                const hadGalleries = this.galleryId !== null;
                this.galleryId = null;
                this.galleryName = '';
                this.token = null;
                this.serverState = null;
                this.phase = 'idle';
                this.error = null;
                clearMarker();

                if (hadGalleries) {
                    window.dispatchEvent(new CustomEvent('gallery-faces-updated', {detail: {}}));
                }
            }
        },

        showPeople() {
            const galleryId = this.galleryId;
            const target = config().routes?.gallery
                ? config().routes.gallery.replace('__gallery__', encodeURIComponent(String(galleryId)))
                : null;

            this.dismiss();

            if (!target) {
                return;
            }

            // If the photographer is still on this gallery page, scroll to the
            // strip instead of reloading; otherwise open the gallery where the
            // freshly clustered people are rendered.
            if (window.location.pathname === new URL(target, window.location.origin).pathname) {
                window.dispatchEvent(new CustomEvent('facescan-show-people', {detail: {galleryId: Number(galleryId)}}));

                return;
            }

            window.location.href = `${target}?activeTab=people#gallery-people`;
        },

        /**
         * Called by the uploader when a photographer tries to add files while
         * a face scan is unfinished. Surfaces the reason in the face dock.
         */
        blockUploadAttempt() {
            if (!this.hasUnfinishedWork) {
                return;
            }

            this.notice = config().labels?.blockedByFaces ?? 'Finish the face analysis before uploading photos.';
            this.open = true;
            this.collapsed = false;
        },

        toggleCollapsed() {
            this.collapsed = !this.collapsed;
        },

        minimize() {
            this.open = false;
        },

        show() {
            this.open = true;
        },

        requestClose() {
            if (this.phase === 'done' || this.phase === 'error' || this.phase === 'idle') {
                this.dismiss();

                return;
            }

            this.closePrompt = true;
        },

        cancelClose() {
            this.closePrompt = false;
        },

        confirmClose() {
            this.pauseAndHide();
        },

        /**
         * The dock markup ships as an inert <template> on the owner gallery
         * page. Clone it once into the persistent layout mount so subsequent
         * wire:navigate swaps keep the running scan's progress bar alive.
         */
        mountDock() {
            const mount = document.getElementById('face-scan-mount');
            const template = document.getElementById('face-scan-dock-template');

            if (!mount || !template || mount.dataset.facesMounted === '1') {
                return;
            }

            mount.dataset.facesMounted = '1';
            mount.replaceChildren(template.content.cloneNode(true));
            mount.querySelectorAll('[x-cloak]').forEach((element) => element.removeAttribute('x-cloak'));

            if (window.Alpine?.initTree) {
                window.Alpine.initTree(mount);
            }
        },

        /**
         * Main scan loop. Claims a batch, analyses each photo in order,
         * persists the batch, then repeats until there is nothing left to
         * cluster. Every request is idempotent so a closed tab never leaves
         * half-saved photos.
         */
        async runScan() {
            if (this.running) {
                return;
            }

            this.running = true;
            this.pausedRequested = false;
            this.cancelRequested = false;
            this.error = null;
            this.notice = null;
            this.localProcessed = 0;
            this.currentPhoto = '';

            try {
                await this.warmup();

                if (this.pausedRequested) {
                    this.phase = 'paused';
                    return;
                }

                this.phase = 'analyzing';
                this.resetRate();

                while (!this.pausedRequested && !this.cancelRequested) {
                    const stateResponse = await this.api('state');
                    this.serverState = stateResponse.state;
                    let state = this.serverState;

                    if (state.pending === 0 && state.processing === 0) {
                        if (state.can_cluster || (state.finished && state.unassigned_faces > 0 && state.done > 0)) {
                            this.phase = 'clustering';
                            await this.runClustering();
                            const fresh = await this.api('state');
                            this.serverState = fresh.state;
                            state = fresh.state;

                            if (state.unassigned_faces > 0) {
                                // Avoid a tight loop if the server rejected part
                                // of the grouping; the photographer can still
                                // use the clustered people and retry later.
                                break;
                            }

                            continue;
                        }

                        break;
                    }

                    if (state.pending === 0 && state.processing > 0) {
                        // Another tab or a just-closed tab still owns leases.
                        // Wait briefly; an expired lease is claimable again.
                        await sleep(POLL_INTERVAL);

                        continue;
                    }

                    const claim = await this.api('claim', {
                        method: 'POST',
                        body: {token: this.token, limit: config().batchSize ?? 5},
                    });
                    this.serverState = claim.state;
                    this.localProcessed = 0;

                    if (!claim.photos || claim.photos.length === 0) {
                        await sleep(POLL_INTERVAL);

                        continue;
                    }

                    this.phase = 'analyzing';
                    await this.processBatch(claim.photos);

                    if (this.pausedRequested || this.cancelRequested) {
                        break;
                    }
                }

                if (this.cancelRequested) {
                    this.finishCancellation();

                    return;
                }

                if (this.pausedRequested) {
                    this.phase = 'paused';
                    this.currentPhoto = '';
                    return;
                }

                this.phase = 'done';
                this.currentPhoto = '';
                this.localProcessed = 0;
                this.serverState = (await this.api('state')).state;
                clearMarker();
                window.dispatchEvent(new CustomEvent('gallery-faces-updated', {
                    detail: {galleryId: Number(this.galleryId)},
                }));
            } catch (error) {
                this.phase = 'error';
                this.error = error?.message || label('failed');
                this.currentPhoto = '';
                saveCurrentMarker(this);
            } finally {
                this.running = false;
                this.pausedRequested = false;
                this.cancelRequested = false;
                this.rateSamples = [];
            }
        },

        async processBatch(photos) {
            const results = [];
            let fatalError = null;

            for (const photo of photos) {
                if (this.pausedRequested || this.cancelRequested) {
                    break;
                }

                this.currentPhoto = photo.name || '';

                try {
                    const analysis = await this.ask('analyze', {
                        imageUrl: photo.image_url,
                        scanMax: config().scanImageSize ?? 1600,
                    });

                    if (analysis.faces) {
                        results.push({
                            photo_id: photo.id,
                            version_key: photo.version_key,
                            faces: analysis.faces,
                        });
                    } else {
                        results.push({
                            photo_id: photo.id,
                            version_key: photo.version_key,
                            faces: [],
                            error: analysis.error || 'analysis-failed',
                        });
                    }
                } catch (error) {
                    if (error?.fatal) {
                        fatalError = error;
                        break;
                    }

                    results.push({
                        photo_id: photo.id,
                        version_key: photo.version_key,
                        faces: [],
                        error: error?.message || 'analysis-failed',
                    });
                }

                this.localProcessed = results.length;
                this.recordProgress();
            }

            if (results.length > 0) {
                const response = await this.api('results', {
                    method: 'POST',
                    body: {
                        token: this.token,
                        model_version: config().modelVersion,
                        results,
                    },
                });
                this.serverState = response.state;
                this.localProcessed = 0;
                this.recordProgress();
            }

            if (fatalError) {
                throw fatalError;
            }
        },

        async runClustering() {
            const data = await this.api('clusterData');
            const result = await this.ask('cluster', {
                faces: data.faces ?? [],
                people: data.people ?? [],
            });
            const clusters = result.clusters ?? [];
            const ignoredFaceIds = result.ignored_face_ids ?? [];

            if (clusters.length === 0 && ignoredFaceIds.length === 0) {
                return;
            }

            await this.api('clusters', {
                method: 'POST',
                body: {
                    model_version: config().modelVersion,
                    clusters,
                    ignored_face_ids: ignoredFaceIds,
                },
            });

            window.dispatchEvent(new CustomEvent('gallery-faces-updated', {
                detail: {galleryId: Number(this.galleryId)},
            }));
        },

        resetRate() {
            this.rateSamples = [{ at: performance.now(), resolved: this.resolvedCount }];
        },

        recordProgress() {
            if (this.phase !== 'analyzing') {
                return;
            }

            const now = performance.now();
            const resolved = this.resolvedCount;
            const last = this.rateSamples[this.rateSamples.length - 1];

            if (last?.resolved === resolved) {
                return;
            }

            if (last && now - last.at > RATE_WINDOW_MS) {
                this.rateSamples = [];
            }

            this.rateSamples.push({ at: now, resolved });

            const cutoff = now - RATE_WINDOW_MS;
            const recent = this.rateSamples.filter((sample) => sample.at >= cutoff);
            this.rateSamples = recent.length >= 2 ? recent : this.rateSamples.slice(-1);
        },
    };
}

function saveCurrentMarker(store) {
    if (store.galleryId && store.token && UNFINISHED_PHASES.includes(store.phase)) {
        writeMarker({galleryId: store.galleryId, galleryName: store.galleryName, token: store.token});
    }
}

const faceScan = createFaceScanStore();

window.PicstomeFaces = faceScan;

function bootFaces() {
    if (!window.Alpine || window.PicstomeFacesBooted) {
        return;
    }

    window.PicstomeFacesBooted = true;

    window.Alpine.store('facescan', faceScan);

    const store = window.Alpine.store('facescan');
    window.PicstomeFaces = store;
    store.mountDock();

    // Keep the persistent uploader in sync without coupling its UI to the
    // lazily-loaded face module: uploads read faceScanBusy from their store.
    if (window.Alpine.effect) {
        window.Alpine.effect(() => {
            const uploads = window.Alpine.store('uploads');

            if (!uploads) {
                return;
            }

            const busy = store.hasUnfinishedWork;
            uploads.faceScanBusy = busy;
            uploads.faceScanGalleryId = busy ? String(store.galleryId) : null;
        });
    }
}

if (window.Alpine) {
    bootFaces();
} else {
    document.addEventListener('alpine:init', bootFaces, { once: true });
}
