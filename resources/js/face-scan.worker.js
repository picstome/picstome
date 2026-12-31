/**
 * Gallery face-analysis worker.
 *
 * Detection is shared with the Closeup panel through face-detection.js
 * (YuNet, MIT licence), so both features find the same faces and reuse the
 * same ONNX Runtime loader. This worker additionally aligns every detected
 * face with YuNet's five landmarks and computes SFace embeddings. Everything
 * runs locally in the photographer's browser; the main thread only talks to
 * the Laravel API and persists results.
 */

import { createYuNetDetector, FACE_ASSETS, loadOnnxRuntime } from './face-detection.js';

// Default matching config('faces.scan_image_size'); the main thread passes
// the configured size with each analyze request.
const SCAN_MAX = 1600;
const MIN_FACE_PX = 36;
const MAX_FACES = 80;
const SFACE_SIZE = 112;

// Standard ArcFace/SFace 5-point template used by OpenCV's alignCrop.
const ALIGNMENT_TEMPLATE = [
    [38.2946, 51.6963],
    [73.5318, 51.5014],
    [56.0252, 71.7366],
    [41.5493, 92.3655],
    [70.7299, 92.2041],
];

// SFace cosine thresholds calibrated on real galleries. The conservative mode
// keeps unique faces separate (small clusters need strong avg + max support),
// while galleries with recurring people use quality anchors plus average-linkage
// merging and attach only confident lower-quality faces. The remaining noisy
// detections are ignored instead of becoming hundreds of one-face "people".
const CLUSTER_SETTINGS = {
    seedSimilarity: 0.55,
    existingMargin: 0.05,
    averageLinkage: 0.265,
    attachSimilarity: 0.5,
    attachNeighbours: 5,
    anchorMinQuality: 0.75,
    recurringSize: 8,
};

let enginePromise = null;

async function loadEngine() {
    if (enginePromise) {
        return enginePromise;
    }

    enginePromise = (async () => {
        const ort = await loadOnnxRuntime();

        const [yunet, session] = await Promise.all([
            createYuNetDetector({ort}),
            ort.InferenceSession.create(FACE_ASSETS.sface_model, {
                executionProviders: ['wasm'],
                logSeverityLevel: 3,
            }),
        ]);

        return {ort, yunet, session};
    })();

    return enginePromise;
}

function createCanvas(width, height) {
    return new OffscreenCanvas(Math.max(1, Math.round(width)), Math.max(1, Math.round(height)));
}

/**
 * Least-squares 2D similarity transform mapping src points to dst points.
 * Returns the coefficients for canvas setTransform(a, b, -b, a, tx, ty).
 */
function similarityTransform(src, dst) {
    const count = src.length;
    let srcMeanX = 0;
    let srcMeanY = 0;
    let dstMeanX = 0;
    let dstMeanY = 0;

    for (let i = 0; i < count; i++) {
        srcMeanX += src[i][0];
        srcMeanY += src[i][1];
        dstMeanX += dst[i][0];
        dstMeanY += dst[i][1];
    }

    srcMeanX /= count;
    srcMeanY /= count;
    dstMeanX /= count;
    dstMeanY /= count;

    let numeratorA = 0;
    let numeratorB = 0;
    let denominator = 0;

    for (let i = 0; i < count; i++) {
        const sx = src[i][0] - srcMeanX;
        const sy = src[i][1] - srcMeanY;
        const dx = dst[i][0] - dstMeanX;
        const dy = dst[i][1] - dstMeanY;

        numeratorA += dx * sx + dy * sy;
        numeratorB += dy * sx - dx * sy;
        denominator += sx * sx + sy * sy;
    }

    if (denominator < 1e-6) {
        return {a: 1, b: 0, tx: 0, ty: 0};
    }

    const a = numeratorA / denominator;
    const b = numeratorB / denominator;

    return {
        a,
        b,
        tx: dstMeanX - a * srcMeanX + b * srcMeanY,
        ty: dstMeanY - b * srcMeanX - a * srcMeanY,
    };
}

function bytesToBase64(bytes) {
    let binary = '';
    const chunk = 0x8000;

    for (let i = 0; i < bytes.length; i += chunk) {
        binary += String.fromCharCode(...bytes.subarray(i, i + chunk));
    }

    return btoa(binary);
}

function floatToBase64(values) {
    const buffer = new ArrayBuffer(values.length * 4);
    const view = new DataView(buffer);

    for (let i = 0; i < values.length; i++) {
        view.setFloat32(i * 4, values[i], true);
    }

    return bytesToBase64(new Uint8Array(buffer));
}

function base64ToFloats(encoded) {
    const binary = atob(encoded);
    const bytes = new Uint8Array(binary.length);

    for (let i = 0; i < binary.length; i++) {
        bytes[i] = binary.charCodeAt(i);
    }

    return new Float32Array(bytes.buffer);
}

function normalizeInPlace(values) {
    let sum = 0;

    for (let i = 0; i < values.length; i++) {
        sum += values[i] * values[i];
    }

    const norm = Math.sqrt(sum) || 1;

    for (let i = 0; i < values.length; i++) {
        values[i] /= norm;
    }

    return values;
}

function dot(a, b) {
    let sum = 0;

    for (let i = 0; i < a.length; i++) {
        sum += a[i] * b[i];
    }

    return sum;
}

async function analyzePhoto(engine, imageUrl, scanMax = SCAN_MAX) {
    const response = await fetch(imageUrl, {mode: 'cors', credentials: 'omit'});

    if (!response.ok) {
        throw new Error(`image-load-failed:${response.status}`);
    }

    const sourceBitmap = await createImageBitmap(await response.blob());
    const scale = Math.min(1, scanMax / Math.max(sourceBitmap.width, sourceBitmap.height));
    const width = Math.max(1, Math.round(sourceBitmap.width * scale));
    const height = Math.max(1, Math.round(sourceBitmap.height * scale));
    const canvas = createCanvas(width, height);
    const context = canvas.getContext('2d');
    context.imageSmoothingQuality = 'high';
    context.imageSmoothingEnabled = true;
    context.drawImage(sourceBitmap, 0, 0, width, height);
    sourceBitmap.close();

    const detections = await engine.yunet.detect(canvas, width, height, {threshold: 0.6, minSize: 10});
    const candidates = detections
        .filter((candidate) => Math.min(candidate.w, candidate.h) >= MIN_FACE_PX)
        .slice(0, MAX_FACES);

    const faces = [];

    for (const candidate of candidates) {
        const transform = similarityTransform(candidate.points, ALIGNMENT_TEMPLATE);
        const aligned = createCanvas(SFACE_SIZE, SFACE_SIZE);
        const alignedContext = aligned.getContext('2d', {willReadFrequently: true});
        alignedContext.fillStyle = '#000';
        alignedContext.fillRect(0, 0, SFACE_SIZE, SFACE_SIZE);
        alignedContext.imageSmoothingQuality = 'high';
        alignedContext.imageSmoothingEnabled = true;
        alignedContext.setTransform(transform.a, transform.b, -transform.b, transform.a, transform.tx, transform.ty);
        alignedContext.drawImage(canvas, 0, 0);
        alignedContext.setTransform(1, 0, 0, 1, 0, 0);

        const pixels = alignedContext.getImageData(0, 0, SFACE_SIZE, SFACE_SIZE).data;
        const plane = SFACE_SIZE * SFACE_SIZE;
        const input = new Float32Array(plane * 3);

        // OpenCV's SFace preprocessing: RGB, 0..255, NCHW, no mean/scale.
        for (let i = 0; i < plane; i++) {
            input[i] = pixels[i * 4];
            input[plane + i] = pixels[i * 4 + 1];
            input[plane * 2 + i] = pixels[i * 4 + 2];
        }

        const output = await engine.session.run({
            data: new engine.ort.Tensor('float32', input, [1, 3, SFACE_SIZE, SFACE_SIZE]),
        });
        const embedding = normalizeInPlace(Float32Array.from(output.fc1.data));
        const sizeFactor = Math.min(1, Math.min(candidate.w, candidate.h) / 120);
        const quality = Math.max(0, Math.min(1, candidate.score * 0.6 + sizeFactor * 0.4));

        faces.push({
            x: candidate.x / width,
            y: candidate.y / height,
            width: candidate.w / width,
            height: candidate.h / height,
            score: candidate.score,
            quality,
            embedding: floatToBase64(embedding),
        });
    }

    return faces;
}

function photosOverlap(a, b) {
    for (const photoId of a) {
        if (b.has(photoId)) {
            return true;
        }
    }

    return false;
}

function createCluster(face, personId = null) {
    const sum = new Float32Array(face.vector);

    return {
        personId,
        members: [face],
        photos: new Set([face.photoId]),
        sum,
        center: normalizeInPlace(Float32Array.from(sum)),
    };
}

function addFaceToCluster(cluster, face) {
    cluster.members.push(face);
    cluster.photos.add(face.photoId);

    if (cluster.sum) {
        for (let i = 0; i < cluster.sum.length; i++) {
            cluster.sum[i] += face.vector[i];
        }
        cluster.center = normalizeInPlace(Float32Array.from(cluster.sum));
    }
}

function mergeClusters(target, source) {
    for (const face of source.members) {
        addFaceToCluster(target, face);
    }
}

/**
 * High-precision leader clustering: greedy centroid assignment followed by a
 * centroid-similarity merge pass. Returns seed clusters that can be refined.
 */
function buildSeeds(faceList, threshold) {
    const sorted = [...faceList].sort((a, b) => b.quality - a.quality || a.id - b.id);
    const seeds = [];

    for (const face of sorted) {
        let best = null;

        for (const cluster of seeds) {
            if (cluster.photos.has(face.photoId)) {
                continue;
            }

            const score = dot(face.vector, cluster.center);

            if (best === null || score > best.score) {
                best = { cluster, score };
            }
        }

        if (best && best.score >= threshold) {
            addFaceToCluster(best.cluster, face);
        } else {
            seeds.push(createCluster(face));
        }
    }

    let merged = true;

    while (merged) {
        merged = false;

        outer:
        for (let i = 0; i < seeds.length; i++) {
            for (let j = i + 1; j < seeds.length; j++) {
                if (photosOverlap(seeds[i].photos, seeds[j].photos)) {
                    continue;
                }

                if (dot(seeds[i].center, seeds[j].center) >= threshold) {
                    const target = seeds[i].members.length >= seeds[j].members.length ? seeds[i] : seeds[j];
                    const source = target === seeds[i] ? seeds[j] : seeds[i];
                    mergeClusters(target, source);
                    seeds.splice(seeds.indexOf(source), 1);
                    merged = true;
                    break outer;
                }
            }
        }
    }

    return seeds;
}

/**
 * Average-linkage merge over quality anchors. Pair sums let us update cluster
 * similarity incrementally without recomputing every face pair per merge.
 */
function averageLinkageMerge(seeds, threshold) {
    const clusters = seeds.map((seed) => ({
        members: [...seed.members],
        photos: new Set(seed.photos),
        size: seed.members.length,
    }));
    const count = clusters.length;

    if (count < 2) {
        return clusters;
    }

    const sums = new Float32Array(count * count);

    for (let a = 0; a < count; a++) {
        for (let b = a + 1; b < count; b++) {
            let sum = 0;

            for (const faceA of clusters[a].members) {
                for (const faceB of clusters[b].members) {
                    sum += dot(faceA.vector, faceB.vector);
                }
            }

            sums[a * count + b] = sum;
            sums[b * count + a] = sum;
        }
    }

    const active = new Set(Array.from({ length: count }, (_, index) => index));

    while (active.size > 1) {
        let best = null;

        for (const a of active) {
            for (const b of active) {
                if (b <= a) {
                    continue;
                }

                const average = sums[a * count + b] / (clusters[a].size * clusters[b].size);

                if (average < threshold) {
                    continue;
                }

                if (photosOverlap(clusters[a].photos, clusters[b].photos)) {
                    continue;
                }

                if (!best || average > best.average) {
                    best = { a, b, average };
                }
            }
        }

        if (!best) {
            break;
        }

        let { a, b } = best;

        if (clusters[a].size < clusters[b].size) {
            [a, b] = [b, a];
        }

        clusters[a].members.push(...clusters[b].members);
        clusters[a].size += clusters[b].size;
        clusters[b].photos.forEach((photoId) => clusters[a].photos.add(photoId));

        for (const c of active) {
            if (c === a || c === b) {
                continue;
            }

            sums[a * count + c] += sums[b * count + c];
            sums[c * count + a] = sums[a * count + c];
        }

        clusters[b].members = [];
        active.delete(b);
    }

    return Array.from(active).map((index) => ({
        members: clusters[index].members,
        photos: clusters[index].photos,
    }));
}

/**
 * Mean of the k highest similarities to a cluster's members. Using several
 * neighbours instead of a single maximum makes attachment much more robust
 * against one lookalike face while still tolerating pose changes.
 */
function topKMean(vector, members, k) {
    const top = [];

    for (const member of members) {
        const score = dot(vector, member.vector);

        if (top.length < k) {
            top.push(score);
            top.sort((a, b) => a - b);
        } else if (score > top[0]) {
            top[0] = score;
            top.sort((a, b) => a - b);
        }
    }

    if (top.length === 0) {
        return -1;
    }

    let sum = 0;

    for (const score of top) {
        sum += score;
    }

    return sum / top.length;
}

function findBestExisting(faceOrCluster, existing, skipPhotosForFace = false) {
    let best = null;
    let second = null;

    for (const cluster of existing) {
        if (skipPhotosForFace) {
            if (cluster.photos.has(faceOrCluster.photoId)) {
                continue;
            }
        } else if (photosOverlap(faceOrCluster.photos, cluster.photos)) {
            continue;
        }

        const score = dot(faceOrCluster.vector ?? faceOrCluster.center, cluster.center);

        if (best === null || score > best.score) {
            second = best;
            best = { cluster, score };
        } else if (second === null || score > second.score) {
            second = { cluster, score };
        }
    }

    return { best, second };
}

function matchesExisting(best, second) {
    return Boolean(
        best
        && best.score >= CLUSTER_SETTINGS.seedSimilarity
        && (!second || best.score - second.score >= CLUSTER_SETTINGS.existingMargin)
    );
}

function conservativeCluster(unassigned, existingClusters) {
    const existing = Array.from(existingClusters.values());
    const leftovers = [];

    for (const face of [...unassigned].sort((a, b) => b.quality - a.quality || a.id - b.id)) {
        const { best, second } = findBestExisting(face, existing, true);

        if (matchesExisting(best, second)) {
            face.personId = best.cluster.personId;
            addFaceToCluster(best.cluster, face);
        } else {
            leftovers.push(face);
        }
    }

    const seeds = buildSeeds(leftovers, CLUSTER_SETTINGS.seedSimilarity);
    const newClusters = [];

    for (const seed of seeds) {
        const { best, second } = findBestExisting(seed, existing);

        if (matchesExisting(best, second)) {
            for (const face of seed.members) {
                face.personId = best.cluster.personId;
                addFaceToCluster(best.cluster, face);
            }
        } else {
            newClusters.push({ personId: null, members: seed.members });
        }
    }

    const clusters = [];

    for (const cluster of existing) {
        const faceIds = cluster.members.filter((face) => face.isNew).map((face) => face.id);

        if (faceIds.length > 0) {
            clusters.push({ person_id: cluster.personId, face_ids: faceIds });
        }
    }

    for (const cluster of newClusters) {
        clusters.push({
            person_id: cluster.personId,
            face_ids: cluster.members.map((face) => face.id),
        });
    }

    return { clusters, ignored_face_ids: [] };
}

function adaptiveCluster(unassigned, existingClusters) {
    const highFaces = unassigned.filter((face) => face.quality >= CLUSTER_SETTINGS.anchorMinQuality);

    if (highFaces.length === 0) {
        return conservativeCluster(unassigned, existingClusters);
    }

    const seeds = averageLinkageMerge(
        buildSeeds(highFaces, CLUSTER_SETTINGS.seedSimilarity),
        CLUSTER_SETTINGS.averageLinkage,
    );
    const anchors = Array.from(existingClusters.values()).map((cluster) => ({
        personId: cluster.personId,
        members: cluster.members,
        photos: cluster.photos,
        isExisting: true,
    }));
    const existingAnchors = [...anchors];

    for (const seed of seeds) {
        let best = null;

        for (const anchor of existingAnchors) {
            if (photosOverlap(seed.photos, anchor.photos)) {
                continue;
            }

            let total = 0;

            for (const face of seed.members) {
                total += topKMean(face.vector, anchor.members, CLUSTER_SETTINGS.attachNeighbours);
            }

            const score = total / seed.members.length;

            if (!best || score > best.score) {
                best = { anchor, score };
            }
        }

        if (best && best.score >= CLUSTER_SETTINGS.attachSimilarity) {
            for (const face of seed.members) {
                face.personId = best.anchor.personId;
                best.anchor.members.push(face);
                best.anchor.photos.add(face.photoId);
            }

            continue;
        }

        const anchor = {
            personId: null,
            members: [...seed.members],
            photos: new Set(seed.photos),
            isExisting: false,
        };
        anchors.push(anchor);
    }

    const highSet = new Set(highFaces);
    const lowFaces = unassigned
        .filter((face) => !highSet.has(face))
        .sort((a, b) => b.quality - a.quality || a.id - b.id);
    const ignored = [];

    for (const face of lowFaces) {
        let best = null;

        for (const anchor of anchors) {
            if (anchor.photos.has(face.photoId)) {
                continue;
            }

            const score = topKMean(face.vector, anchor.members, CLUSTER_SETTINGS.attachNeighbours);

            if (!best || score > best.score) {
                best = { anchor, score };
            }
        }

        if (best && best.score >= CLUSTER_SETTINGS.attachSimilarity) {
            face.personId = best.anchor.personId;
            best.anchor.members.push(face);
            best.anchor.photos.add(face.photoId);
        } else {
            ignored.push(face);
        }
    }

    const clusters = [];

    for (const anchor of anchors) {
        const faceIds = anchor.members
            .filter((face) => face.isNew)
            .map((face) => face.id);

        if (faceIds.length > 0) {
            clusters.push({ person_id: anchor.personId, face_ids: faceIds });
        }
    }

    return {
        clusters,
        ignored_face_ids: ignored.map((face) => face.id),
    };
}

function clusterFaces(faces, existingPeople) {
    const existingIds = new Set(existingPeople.map((person) => Number(person.id)));
    const allFaces = faces.map((face) => {
        const personId = face.person_id !== null && existingIds.has(Number(face.person_id))
            ? Number(face.person_id)
            : null;

        return {
            id: Number(face.id),
            photoId: Number(face.photo_id),
            personId,
            isNew: personId === null,
            quality: Number(face.quality) || 0,
            vector: normalizeInPlace(base64ToFloats(face.embedding)),
        };
    });
    const unassigned = allFaces.filter((face) => face.isNew);

    if (unassigned.length === 0) {
        return { clusters: [], ignored_face_ids: [] };
    }

    const existingClusters = new Map();

    for (const face of allFaces) {
        if (face.isNew) {
            continue;
        }

        let cluster = existingClusters.get(face.personId);

        if (!cluster) {
            cluster = createCluster(face, face.personId);
            existingClusters.set(face.personId, cluster);
        } else {
            addFaceToCluster(cluster, face);
        }
    }

    // Detect whether this gallery has recurring people. If every face is a
    // one-off (or groups are tiny), use the conservative grouper; otherwise
    // use quality anchors so noisy detections do not become extra people.
    const preliminarySeeds = buildSeeds(unassigned, CLUSTER_SETTINGS.seedSimilarity);
    let largest = 0;

    for (const cluster of existingClusters.values()) {
        largest = Math.max(largest, cluster.members.length);
    }

    for (const seed of preliminarySeeds) {
        largest = Math.max(largest, seed.members.length);
    }

    if (largest >= CLUSTER_SETTINGS.recurringSize) {
        return adaptiveCluster(unassigned, existingClusters);
    }

    return conservativeCluster(unassigned, existingClusters);
}

self.onmessage = async (event) => {
    const message = event.data ?? {};
    const {id, type} = message;

    if (type === 'warmup') {
        try {
            await loadEngine();
            self.postMessage({id, type: 'warmup', ok: true});
        } catch (error) {
            self.postMessage({id, type: 'warmup', ok: false, fatal: true, error: String(error?.message ?? error)});
        }

        return;
    }

    if (type === 'analyze') {
        let engine;

        try {
            engine = await loadEngine();
        } catch (error) {
            self.postMessage({id, type: 'result', ok: false, fatal: true, error: String(error?.message ?? error).slice(0, 255)});
            return;
        }

        try {
            const faces = await analyzePhoto(engine, message.imageUrl, Number(message.scanMax) || SCAN_MAX);
            self.postMessage({id, type: 'result', ok: true, faces});
        } catch (error) {
            const messageText = String(error?.message ?? error);
            self.postMessage({id, type: 'result', ok: false, fatal: false, error: messageText.slice(0, 255)});
        }

        return;
    }

    if (type === 'cluster') {
        try {
            const result = clusterFaces(message.faces ?? [], message.people ?? []);
            self.postMessage({id, type: 'clusters', ok: true, ...result});
        } catch (error) {
            self.postMessage({id, type: 'clusters', ok: false, error: String(error?.message ?? error)});
        }
    }
};
