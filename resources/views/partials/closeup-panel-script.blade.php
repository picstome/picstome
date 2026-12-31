{{--
    Alpine factory for the Closeup Panel. Included from the @script block of the
    owner single-photo viewer: the panel is a photographer-only culling tool and
    clients never get the panel, the trigger or this script. Same pattern as
    partials/photo-masonry-script: the statements land inside the page
    component's @script, which Livewire re-runs after wire:navigate.

    The factory is cached on window because Livewire re-runs the script on
    every navigation: re-registering it with Alpine.data is harmless, but
    recreating the closure would drop the cached detector promise and force
    a fresh WASM download.

    Two-phase loading, on purpose:
    1. Fast pass on the 2048 preview the viewer already downloaded: detect
       the face, show the crop and the rating immediately.
    2. Slow pass on the untouched stored file (`original_url`, no CDN resize
       params) when one exists: retake the crop at native pixels and recompute
       the sharpness. The footer shows "Loading from original…" while this is
       in flight.

    Never measure sharpness on the CDN preview: it can be an upscale of a
    smaller original, so its pixels are invented and always read as sharp.

    Crops are kept at native resolution and handed over as PNG blobs (object
    URLs): a JPEG data URL is re-encoded, then decoded and upscaled by the
    browser, which shows up as blocky artifacts on a zoomed face.
--}}
if (! window.closeupPanelFactory) {
    window.closeupPanelFactory = ({ previewUrl, originalUrl, imageUrl, fullUrl, facesUrl = null }) => {
        const THUMB_MAX = 112
        const LANDMARK_MAX = 640
        const CROP_PADDING = 0.25

        // Bound only to protect memory on huge originals; high enough that a
        // 2048px photo is never downscaled before display.
        const CROP_MAX = 2048

        // Faces taller than this are downscaled to this height before
        // measuring; smaller faces stay at native pixels (upscaling them
        // would add smoothing and make sharp faces read as out of focus).
        const SAMPLE_FACE_HEIGHT = 200

        // Exposure is read on the inner part of the detected face box: the
        // padded box includes hair, shoulders and background, which skew the
        // histogram far more than the skin does.
        const FACE_CORE_INSET = 0.12

        // Exposure never judges how light the skin is. It only looks for
        // signs of a bad exposure. A face whose brightest 2 % (the 98th
        // percentile) stays under this level has no highlights at all and is
        // underexposed. Measured on 206 official portraits, the faces reach
        // 140-239 there, while the same photos darkened by two stops stay
        // between 64 and 128.
        const HIGHLIGHT_PERCENTILE = 0.98
        const HIGHLIGHT_FLOOR = 140

        // Eye bands wider than this are downscaled to this width; smaller
        // bands stay at native pixels so heavy shots are not upscaled to mush.
        const EYE_BAND_WIDTH = 240

        // Tight horizontal margin keeps lashes/brows in and leaves temple
        // hair or foreground strands out; vertical margin covers the brows.
        const EYE_BAND_PAD_X = 0.12
        const EYE_BAND_PAD_Y = 0.8

        // Below this size the landmarks are too tiny to measure reliably, so
        // the face-wide fallback is used instead.
        const EYE_BAND_MIN_WIDTH = 20
        const EYE_BAND_MIN_HEIGHT = 8

        // Acutance = Laplacian RMS / Sobel RMS. It is dimensionless, so blur
        // lowers it without the subject contrast or crop size changing the
        // score. Measured on event faces and synthetic blur: out of focus is
        // below ~0.50 (0), soft is 0.55-0.65 (2-4), sharp is 0.75+ (7-10).
        const SHARPNESS_RANGE = [0.45, 0.9]
        const FACE_SHARPNESS_RANGE = [0.52, 0.92]
        const SHARPNESS_MIN_BLOCK_WIDTH = 8

        // A sharp tiny face still has less usable detail than a larger
        // portrait, so acutance is multiplied by the face's pixel detail:
        // below 21 px tall earns 0, at 221 px it earns the full score.
        const SHARPNESS_FACE_HEIGHT_FLOOR = 21
        const SHARPNESS_FACE_HEIGHT_RANGE = 200

        // Shape of the panel column (320px wide by 560px tall). The crop is
        // shaped to this ratio so `object-fit: cover` fills the panel without
        // trimming the face; object-fit itself guarantees nothing is stretched.
        const STAGE_ASPECT = 320 / 560

        // Remembering the panel state across photos is part of the workflow:
        // once culling starts, every next photo should open with it ready.
        const STORAGE_KEY = 'picstome-closeup-open'

        let faceModulePromise = null
        let detectorPromise = null
        let landmarkerPromise = null

        // Rating state belongs to the currently selected face. Kept in the
        // closure so switching thumbnails can lazily measure each face and
        // ignore results from a slower, no-longer-selected request.
        let ratingSourceImage = null
        let ratingCache = new Map()
        let ratingRequest = 0

        // One shared detection module for Closeup and the gallery People scan:
        // both use YuNet through ONNX Runtime Web.
        const faceModule = () => (faceModulePromise ??= import(window.PicstomeFaceDetectionModuleUrl))

        const detector = () => (detectorPromise ??= faceModule().then(({ createYuNetDetector }) => createYuNetDetector()))

        /**
         * Face landmarker, used only to measure the eyes. Loaded on the first
         * rating, so a gallery that never opens the panel pays nothing for it.
         * The blendshape output gives `eyeBlinkLeft` / `eyeBlinkRight`, which is
         * a direct "are the eyes shut" signal instead of a guess.
         */
        const landmarker = () => (landmarkerPromise ??= (async () => {
            const { FACE_ASSETS } = await faceModule()
            const { FilesetResolver, FaceLandmarker } = await import(FACE_ASSETS.mediapipe_esm)
            const vision = await FilesetResolver.forVisionTasks(FACE_ASSETS.mediapipe_wasm)

            return FaceLandmarker.createFromOptions(vision, {
                baseOptions: { modelAssetPath: FACE_ASSETS.face_landmarker_model },
                runningMode: 'IMAGE',
                numFaces: 1,
                outputFaceBlendshapes: true,
            })
        })())

        const loadImage = (url) =>
            new Promise((resolve, reject) => {
                const image = new Image()
                image.crossOrigin = 'anonymous'
                image.decoding = 'async'
                image.onload = () => resolve(image)
                image.onerror = () => reject(new Error('image-load-failed'))
                image.src = url
            })

        /**
         * Copy a region of the source into a canvas.
         *
         * `smooth` defaults to "smooth only when shrinking": growing an image
         * with a smoothed draw would invent detail. Sharpness measurement
         * crops pass `true` explicitly for their downscale path, but never
         * upscale: interpolating a small crop lowers its Laplacian ratio.
         */
        const canvasFrom = (source, sx, sy, sw, sh, width, height, smooth = null) => {
            const canvas = document.createElement('canvas')
            canvas.width = Math.max(1, Math.round(width))
            canvas.height = Math.max(1, Math.round(height))
            const context = canvas.getContext('2d', { willReadFrequently: true })
            context.imageSmoothingQuality = 'high'
            context.imageSmoothingEnabled = smooth ?? (width < sw || height < sh)
            context.drawImage(source, Math.round(sx), Math.round(sy), Math.round(sw), Math.round(sh), 0, 0, canvas.width, canvas.height)

            return { canvas, context, width: canvas.width, height: canvas.height }
        }

        const storedFaceToBox = (face, index) => ({
            x: Math.max(0, Math.min(1, Number(face.x) || 0)),
            y: Math.max(0, Math.min(1, Number(face.y) || 0)),
            w: Math.max(0, Math.min(1, Number(face.w) || 0)),
            h: Math.max(0, Math.min(1, Number(face.h) || 0)),
            label: `Face ${index + 1}`,
            faceId: face.id ?? null,
            personId: face.personId ?? null,
            personName: face.personName ?? null,
            ignored: Boolean(face.ignored),
        })

        const imagePixels = (image) => image.naturalWidth * image.naturalHeight

        /**
         * PNG blob URL: lossless and no base64 round trip, so the zoomed face
         * keeps every pixel the original has.
         */
        const toObjectUrl = (canvas) =>
            new Promise((resolve) => {
                canvas.toBlob((blob) => resolve(blob ? URL.createObjectURL(blob) : ''), 'image/png')
            })

        /**
         * Padded face region, clamped to the image bounds. The padding keeps
         * some hair and shoulders so the crop does not feel like a mugshot.
         */
        const faceBox = (face) => {
            const x = Math.max(0, face.x - CROP_PADDING * face.w)
            const y = Math.max(0, face.y - CROP_PADDING * face.h)

            return {
                x,
                y,
                w: Math.min(1 - x, face.w * (1 + 2 * CROP_PADDING)),
                h: Math.min(1 - y, face.h * (1 + 2 * CROP_PADDING)),
            }
        }

        /**
         * Crop the face at native resolution and shape it to the stage's
         * aspect ratio. No artificial downscale: the browser then reduces it
         * to the on-screen box, which is what keeps retina displays crisp.
         */
        const cropForStage = (source, face) => {
            const box = faceBox(face)
            const srcW = source.naturalWidth
            const srcH = source.naturalHeight
            const current = (box.w * srcW) / (box.h * srcH)

            let { x, y, w, h } = box

            if (current < STAGE_ASPECT) {
                // Too narrow: widen around the face centre.
                const wanted = Math.min(1, (h * srcH * STAGE_ASPECT) / srcW)
                const centre = x + w / 2
                w = wanted
                x = Math.min(Math.max(0, centre - w / 2), 1 - w)
            } else if (current > STAGE_ASPECT) {
                // Too wide: heighten around the face centre.
                const wanted = Math.min(1, (w * srcW) / (STAGE_ASPECT * srcH))
                const centre = y + h / 2
                h = wanted
                y = Math.min(Math.max(0, centre - h / 2), 1 - h)
            }

            const pxW = Math.min(CROP_MAX, w * srcW)
            const pxH = Math.min(CROP_MAX, h * srcH)
            // One uniform factor: both axes shrink by the same amount, so the
            // crop keeps its true aspect ratio.
            const scale = Math.min(1, pxW / (w * srcW), pxH / (h * srcH))

            return canvasFrom(source, x * srcW, y * srcH, w * srcW, h * srcH, w * srcW * scale, h * srcH * scale)
        }

        /**
         * Padded face crop for the landmarker, scaled so the longer side is
         * ~640 px. The landmarker needs a face that is reasonably big in its
         * own input; on the full frame it silently misses small faces.
         */
        const LANDMARK_PADDING = 0.35

        /**
         * Normalised box the landmarker sees, expressed in source-image units.
         * The landmarker reports points relative to its own input, so this is
         * what maps them back onto the original photo.
         */
        const landmarksBox = (face) => {
            const x = Math.max(0, face.x - LANDMARK_PADDING * face.w)
            const y = Math.max(0, face.y - LANDMARK_PADDING * face.h)

            return {
                x,
                y,
                w: Math.min(1 - x, face.w * (1 + 2 * LANDMARK_PADDING)),
                h: Math.min(1 - y, face.h * (1 + 2 * LANDMARK_PADDING)),
            }
        }

        const cropForLandmarks = (source, face) => {
            const box = landmarksBox(face)
            const pxW = box.w * source.naturalWidth
            const pxH = box.h * source.naturalHeight
            // The landmarker needs a decently large face: upscale small crops
            // up to 2x (it only feeds the model, never the displayed zoom).
            const scale = Math.min(2, Math.max(1, LANDMARK_MAX / Math.max(pxW, pxH)))

            return canvasFrom(source, box.x * source.naturalWidth, box.y * source.naturalHeight, pxW, pxH, pxW * scale, pxH * scale)
        }

        /**
         * Square thumbnail for the multi-face strip: square keeps the strip
         * uniform and `object-fit: cover` trims the sides, never squashes.
         */
        const cropForThumb = (source, face) => {
            const box = faceBox(face)
            const srcW = source.naturalWidth
            const srcH = source.naturalHeight
            const side = Math.min(box.w * srcW, box.h * srcH)
            const x = Math.min(Math.max(0, (box.x * srcW) + ((box.w * srcW - side) / 2)), srcW - side)
            const y = Math.min(Math.max(0, (box.y * srcH) + ((box.h * srcH - side) / 2)), srcH - side)
            const scale = Math.min(1, THUMB_MAX / side)

            return canvasFrom(source, x, y, side, side, side * scale, side * scale)
        }

        /**
         * Face region cropped at an up-to-fixed canonical size and smooth
         * downscaled only when the source is larger than the target.
         *
         * Large faces are downscaled to the canonical size so a 150 px and a
         * 278 px face can be compared. Smaller faces stay at native pixels:
         * upscaling them adds interpolated smoothness and would score an
         * in-focus face from a wide shot as completely out of focus.
         *
         * `inset` 0.12 keeps only skin: the padded box includes hair and
         * background, which dominate the histogram.
         */
        const faceSample = (source, face, target = SAMPLE_FACE_HEIGHT, inset = FACE_CORE_INSET) => {
            const x = face.x + (face.w * inset)
            const y = face.y + (face.h * inset)
            const w = face.w * (1 - 2 * inset)
            const h = face.h * (1 - 2 * inset)
            const srcW = source.naturalWidth
            const srcH = source.naturalHeight
            const pxW = w * srcW
            const pxH = h * srcH
            // Downscale to the canonical size, but never upscale: smoothing a
            // face smaller than the target would invent pixels and lower the
            // Laplacian ratio of an actually sharp face.
            const sourceHeight = Math.max(1, face.h * srcH)
            const scale = Math.min(target, sourceHeight) / sourceHeight

            return canvasFrom(source, x * srcW, y * srcH, pxW, pxH, pxW * scale, pxH * scale, true)
        }

        /**
         * Eye band: both eyes plus the brows, cropped from landmarks and
         * resampled to a fixed maximum width (never upscaled).
         *
         * Photographers focus on the eyes, so judging sharpness there separates
         * good from bad far better than the whole face. The horizontal margin
         * is intentionally slim: a wide strip picks up sharp temple hair or a
         * foreground strand and can make a blurred face score as sharp.
         */
        const eyeBand = (source, points, target = EYE_BAND_WIDTH) => {
            if (!points || points.length === 0) {
                return null
            }

            // Eye corners and lid midpoints: 33/133 and 362/263 are the outer
            // and inner corners, 159/145 and 386/374 the lids.
            const indexes = [33, 133, 362, 263, 159, 145, 386, 374]
            const xs = indexes.map((index) => points[index].x)
            const ys = indexes.map((index) => points[index].y)
            const minX = Math.min(...xs)
            const maxX = Math.max(...xs)
            const minY = Math.min(...ys)
            const maxY = Math.max(...ys)

            const padX = (maxX - minX) * EYE_BAND_PAD_X
            const padY = (maxY - minY) * EYE_BAND_PAD_Y
            const x = Math.max(0, minX - padX)
            const y = Math.max(0, minY - padY)
            const w = Math.min(1 - x, (maxX - minX) + 2 * padX)
            const h = Math.min(1 - y, (maxY - minY) + 2 * padY)

            const srcW = source.naturalWidth
            const srcH = source.naturalHeight
            const pxW = w * srcW
            const pxH = h * srcH
            // Never upscale a small eye band to the canonical width; doing so
            // smooths it and makes sharp faces from wide shots score near zero.
            const targetWidth = Math.max(1, Math.min(target, pxW))

            return canvasFrom(source, x * srcW, y * srcH, pxW, pxH, targetWidth, targetWidth * (pxH / pxW), true)
        }

        const medianOf = (values) => {
            const middle = Math.floor(values.length / 2)

            return values.length % 2 === 1
                ? values[middle]
                : (values[middle - 1] + values[middle]) / 2
        }

        const faceResolutionFactor = (faceHeightPx) => Math.min(
            1,
            Math.max(0, (faceHeightPx - SHARPNESS_FACE_HEIGHT_FLOOR) / SHARPNESS_FACE_HEIGHT_RANGE),
        )

        /**
         * Acutance of one rectangular block: Laplacian RMS divided by Sobel
         * RMS. Blur reduces edge slope (and derivative) but the ratio falls
         * reliably, while multiplying the image contrast cancels out between
         * numerator and denominator.
         */
        const blockAcutance = (gray, width, height, left, top, blockWidth, blockHeight) => {
            if (blockWidth < 5 || blockHeight < 5) {
                return null
            }

            let lapSum = 0
            let sobSum = 0
            let count = 0

            for (let y = 1; y < blockHeight - 1; y++) {
                for (let x = 1; x < blockWidth - 1; x++) {
                    const i = ((top + y) * width) + left + x
                    const lap = 4 * gray[i] - gray[i - 1] - gray[i + 1] - gray[i - width] - gray[i + width]
                    const gx = (gray[i - width + 1] + 2 * gray[i + 1] + gray[i + width + 1])
                        - (gray[i - width - 1] + 2 * gray[i - 1] + gray[i + width - 1])
                    const gy = (gray[i + width - 1] + 2 * gray[i + width] + gray[i + width + 1])
                        - (gray[i - width - 1] + 2 * gray[i - width] + gray[i - width + 1])

                    lapSum += lap * lap
                    sobSum += (gx * gx + gy * gy) / 16
                    count++
                }
            }

            if (count === 0) {
                return null
            }

            const lapRms = Math.sqrt(lapSum / count)
            const sobRms = Math.sqrt(sobSum / count)

            return sobRms > 0.5 ? lapRms / sobRms : null
        }

        /**
         * Robust sharpness: compare acutance across a few face/eye blocks and
         * take the median, dropping one extreme high block. A single sharp
         * foreground strand crossing the band is ignored, while a uniformly
         * blurred face stays low across every block.
         */
        const sharpness = (context, w, h, [floor, ceiling] = SHARPNESS_RANGE, resolution = 1) => {
            const { data } = context.getImageData(0, 0, w, h)
            const pixels = w * h
            const gray = new Float32Array(pixels)

            for (let i = 0; i < pixels; i++) {
                gray[i] = data[i * 4] * 0.299 + data[i * 4 + 1] * 0.587 + data[i * 4 + 2] * 0.114
            }

            let ratio = null

            if (w >= 30 && h >= 12) {
                const columns = Math.max(2, Math.min(6, Math.round(w / 16)))
                const values = []

                for (let column = 0; column < columns; column++) {
                    const left = Math.round((column * w) / columns)
                    const right = Math.round(((column + 1) * w) / columns)

                    if (right - left < SHARPNESS_MIN_BLOCK_WIDTH) {
                        continue
                    }

                    const value = blockAcutance(gray, w, h, left, 0, right - left, h)

                    if (value !== null) {
                        values.push(value)
                    }
                }

                if (values.length >= 2) {
                    values.sort((a, b) => a - b)
                    ratio = medianOf(values)

                    if (values.length >= 3 && values[values.length - 1] > ratio * 1.5) {
                        values.pop()
                        ratio = medianOf(values)
                    }
                }
            }

            if (ratio === null) {
                ratio = blockAcutance(gray, w, h, 0, 0, w, h) ?? 0
            }

            const baseScore = Math.min(10, Math.max(0, ((ratio - floor) / (ceiling - floor)) * 10))
            const score = Math.min(10, baseScore * resolution)

            return { score: Math.round(score * 10) / 10, ratio: Math.round(ratio * 1000) / 1000 }
        }

        /**
         * Exposure, judged by signs of bad exposure in the face core, never by
         * how light the skin is.
         *
         * A fixed brightness band (the old 110-215 median window) cannot tell
         * a darker-skinned face that is exposed correctly from an underexposed
         * one, so it cost correctly exposed darker skin up to 5.7 points. The
         * score now looks only at what a bad exposure does to the histogram:
         * - Crushed shadows: more than 2 % of the pixels at <= 6.
         * - Blown highlights: more than 2 % of the pixels at >= 250.
         * - No highlights: the brightest 2 % of the face stays under
         *   HIGHLIGHT_FLOOR, so the whole face sits in the dark. Specular
         *   light on the forehead, nose and eyes lets any skin reach it when
         *   it is exposed correctly, light or dark.
         *
         * The median is still returned for the breakdown, but it is not scored.
         */
        const exposure = (context, w, h) => {
            const { data } = context.getImageData(0, 0, w, h)
            const pixels = w * h
            const gray = new Float32Array(pixels)
            let blown = 0
            let crushed = 0

            for (let i = 0; i < pixels; i++) {
                const l = data[i * 4] * 0.299 + data[i * 4 + 1] * 0.587 + data[i * 4 + 2] * 0.114
                gray[i] = l
                if (l >= 250) blown++
                if (l <= 6) crushed++
            }

            const sorted = Array.from(gray).sort((a, b) => a - b)
            const median = sorted[Math.floor(pixels / 2)]
            const highlight = sorted[Math.min(pixels - 1, Math.floor(pixels * HIGHLIGHT_PERCENTILE))]
            const blownPct = (blown / pixels) * 100
            const crushedPct = (crushed / pixels) * 100

            let score = 10

            // Small highlight or shadow areas are normal; only real losses
            // (more than 2% of the face) start to cost points.
            if (blownPct > 2) {
                score -= (blownPct - 2) * 0.25
            }

            if (crushedPct > 2) {
                score -= (crushedPct - 2) * 0.25
            }

            if (highlight < HIGHLIGHT_FLOOR) {
                score -= (HIGHLIGHT_FLOOR - highlight) * 0.12
            }

            return {
                score: Math.round(Math.min(10, Math.max(0, score)) * 10) / 10,
                median: Math.round(median),
                highlight: Math.round(highlight),
                blown: Math.round(blownPct * 10) / 10,
                crushed: Math.round(crushedPct * 10) / 10,
            }
        }

        /**
         * Weighted overall score, with a focus gate.
         *
         * Sharpness carries half the weight because focus is what kills a
         * portrait: a perfectly lit, eyes-open frame that is out of focus is
         * still unusable. Without the gate, the samples that scored 0.1-1.1 on
         * sharpness still reached 6.3 overall, because exposure and eyes were
         * near perfect and outvoted the only failing metric.
         *
         * So blur caps the verdict: no amount of good exposure rescues a soft
         * photo. When eyes could not be measured (landmarker unavailable), the
         * weights are redistributed instead of inventing an eye score.
         */
        const overall = (sharp, light, eyes) => {
            const score = eyes === null
                ? sharp.score * 0.7 + light.score * 0.3
                : sharp.score * 0.5 + light.score * 0.2 + eyes.score * 0.3

            const floored = sharp.score < 3
                ? Math.min(score, 4.4)
                : (sharp.score < 5 ? Math.min(score, 6.4) : score)

            return Math.round(floored * 10) / 10
        }

        // Eyes: "is the subject blinking". The landmarker blendshapes are a
        // direct signal (0 = wide open, 1 = fully shut). Two eyes are averaged,
        // and the score only drops when both are clearly shut: one eye lower
        // than the other is a wink or a turned head, not a bad portrait.
        //
        // Thresholds measured on the studio samples: open eyes sit at
        // 0.05-0.18, so 0.35 is safely closed and 0.55 is a full blink.
        const eyesOpen = (blinkLeft, blinkRight) => {
            const blink = (blinkLeft + blinkRight) / 2

            if (blink >= 0.55) {
                return { score: 0, blink: Math.round(blink * 100) / 100 }
            }

            if (blink <= 0.35) {
                return { score: 10, blink: Math.round(blink * 100) / 100 }
            }

            const score = 10 - ((blink - 0.35) / 0.2) * 10

            return { score: Math.round(score * 10) / 10, blink: Math.round(blink * 100) / 100 }
        }

        /**
         * Extra observations taken from the same blendshape pass the eyes
         * already need. They are **informational only**: they never change the
         * score, they just tell the photographer what the subject was doing.
         *
         * Thresholds calibrated on the studio samples: broad smiles land at
         * 0.49-0.94, a faint smile at 0.19-0.30, a neutral mouth at 0.00-0.04;
         * jawOpen stays under 0.07 for closed mouths; brows lowered peaks at
         * 0.29 on a serious portrait but also fires on mid-blink and heads
         * tilted down, so the threshold stays high to avoid false positives.
         */
        const expressions = (blendshapes) => {
            const pick = (name) => blendshapes.find((category) => category.categoryName === name)?.score ?? null
            const pair = (left, right) => {
                const l = pick(left)
                const r = pick(right)

                return l === null || r === null ? null : (l + r) / 2
            }

            const smile = pair('mouthSmileLeft', 'mouthSmileRight')
            const squint = pair('eyeSquintLeft', 'eyeSquintRight')
            const brows = pair('browDownLeft', 'browDownRight')

            return {
                smile: smile === null ? null : Math.round(smile * 100) / 100,
                // 0.45+ is an actual smile, 0.15-0.45 is a hint of one.
                smiling: smile !== null && smile >= 0.45,
                slightSmile: smile !== null && smile >= 0.15 && smile < 0.45,
                mouthOpen: (pick('jawOpen') ?? 0) >= 0.15,
                squinting: squint !== null && squint >= 0.6,
                serious: brows !== null && brows >= 0.45 && (smile ?? 0) < 0.15,
                browsRaised: (pick('browInnerUp') ?? 0) >= 0.3,
            }
        }

        const readRememberedState = () => {
            try {
                return window.localStorage.getItem(STORAGE_KEY) === '1'
            } catch (exception) {
                return false
            }
        }

        const rememberState = (open) => {
            try {
                window.localStorage.setItem(STORAGE_KEY, open ? '1' : '0')
            } catch (exception) {
                // Private mode: the panel still works, it just forgets.
            }
        }

        return {
            previewUrl,
            originalUrl,
            imageUrl,
            fullUrl,
            facesUrl,
            peopleFaces: null,
            open: false,
            state: 'idle',
            error: null,
            faces: [],
            selected: 0,
            rating: null,
            showBreakdown: false,
            running: false,

            // True while the untouched original is being fetched / re-measured
            // after the fast preview pass already gave a result.
            loadingOriginal: false,

            // Which source the current crops came from, so a reopened panel
            // does not redo the slow pass.
            source: 'preview',

            // Object URLs handed to the <img> tags; revoked when replaced so
            // a long culling session does not leak memory.
            objectUrls: [],

            init() {
                if (readRememberedState()) {
                    this.show()
                }
            },

            /**
             * Object URLs live in the document, not in the component: revoke
             * them when Livewire swaps the viewer to the next photo, otherwise
             * a long culling session keeps every crop of every photo in memory.
             */
            destroy() {
                this.objectUrls.forEach((url) => URL.revokeObjectURL(url))
                this.objectUrls = []
            },

            show() {
                this.open = true
                rememberState(true)
                this.$dispatch('closeup-opened')

                if (this.state === 'idle' || this.state === 'error') {
                    this.detect()
                }
            },

            /**
             * Toggle the panel from the C shortcut.
             *
             * Guarded so typing a comment never opens the panel: the key
             * presses inside inputs, textareas and contenteditable fields are
             * ignored, exactly like the existing F/DEL shortcuts.
             */
            toggleByKey(event) {
                const target = event?.target

                if (target instanceof Element && target.closest('input, textarea, select, [contenteditable]')) {
                    return
                }

                if (this.open) {
                    this.close()

                    return
                }

                this.show()
            },

            close() {
                this.open = false
                this.showBreakdown = false
                rememberState(false)
                this.$dispatch('closeup-closed')
            },

            async detect() {
                if (this.running) {
                    return
                }

                this.running = true
                this.state = 'loading'
                this.error = null
                this.loadingOriginal = false

                try {
                    // Start the tiny stored-faces request while the preview
                    // image loads, and only hit the API when Closeup is used.
                    const storedFacesPromise = this.loadStoredFaces()
                    const preview = await loadImage(this.previewSource)

                    this.state = 'detecting'

                    // Reuse the stored People scan when it is current: skipping
                    // YuNet saves the detector model download and inference.
                    // Only fall back to live detection when this photo has no
                    // current stored faces.
                    const storedFaces = await storedFacesPromise
                    const faces = storedFaces.length > 0
                        ? storedFaces.map(storedFaceToBox)
                        : await this.findFaces(preview)

                    if (faces.length === 0) {
                        this.faces = []
                        this.selected = 0
                        this.state = 'no-face'

                        return
                    }

                    // Fast pass on the preview, so the panel shows something
                    // immediately and never looks empty while it works.
                    await this.applyResult(preview, faces, 'preview')

                    // Slow pass: the untouched stored file, used for the honest
                    // sharpness score. Only galleries that keep the original
                    // have it; the rest stay on the preview result shown above.
                    if (this.hasOriginal) {
                        this.loadingOriginal = true

                        const original = await loadImage(this.originalSource).catch(() => null)

                        if (original) {
                            // Crops come from whichever file carries more real
                            // pixels: the stored original is not always bigger
                            // than the CDN preview (that preview may be an
                            // upscale, or the gallery may store a resized file).
                            // The score always comes from the original.
                            const zoom = imagePixels(original) > imagePixels(preview) ? original : preview

                            await this.applyResult(
                                zoom,
                                this.faces.map(({ x, y, w, h, label, faceId, personId, personName, ignored }) => ({
                                    x, y, w, h, label, faceId, personId, personName, ignored,
                                })),
                                'original',
                                original,
                            )
                        }

                        this.loadingOriginal = false
                    }
                } catch (exception) {
                    this.state = 'error'
                    this.error = 'cors-or-load'
                } finally {
                    this.running = false
                }
            },

            /**
             * Detect faces on the preview and return normalised boxes. The
             * preview is already in the browser cache, so this pass is instant.
             */
            async findFaces(preview) {
                try {
                    const faces = await (await detector()).detect(
                        preview,
                        preview.naturalWidth,
                        preview.naturalHeight,
                    )

                    return faces.map((face, index) => ({
                        x: face.x / preview.naturalWidth,
                        y: face.y / preview.naturalHeight,
                        w: face.w / preview.naturalWidth,
                        h: face.h / preview.naturalHeight,
                        label: `Face ${index + 1}`,
                    }))
                } catch (exception) {
                    this.error = 'detector-unavailable'

                    return []
                }
            },

            /**
             * Build the face crops and the rating.
             *
             * `cropSource` is whichever file carries the most real pixels, so
             * the zoom is as crisp as the gallery allows. `ratingSource` is the
             * untouched original whenever it exists, because a CDN preview may
             * be an upscale of a smaller file and would always read as sharp.
             *
             * @param {HTMLImageElement|ImageBitmap} source     Image to crop.
             * @param {{x,y,w,h,label}[]}           faces      Normalised boxes.
             * @param {'preview'|'original'}        origin     Which pass this is.
             * @param {HTMLImageElement|null}       ratingFrom Override for rating.
             */
            async applyResult(source, faces, origin, ratingFrom = null) {
                const previous = this.objectUrls
                const fresh = []
                const prepared = []

                for (const face of faces) {
                    const crop = cropForStage(source, face)
                    const cropUrl = await toObjectUrl(crop.canvas)
                    const thumbUrl = await toObjectUrl(cropForThumb(source, face).canvas)
                    fresh.push(cropUrl, thumbUrl)

                    prepared.push({
                        ...face,
                        crop: cropUrl,
                        thumb: thumbUrl,
                        cropWidth: crop.width,
                        cropHeight: crop.height,
                    })
                }

                this.objectUrls = fresh
                previous.forEach((url) => URL.revokeObjectURL(url))

                this.source = origin
                this.faces = prepared
                this.selected = Math.min(this.selected, prepared.length - 1)
                ratingSourceImage = ratingFrom ?? source
                ratingCache = new Map()

                await this.measureSelected(this.selected, true)

                this.state = 'ready'
            },

            /**
             * Measure the selected face and expose its rating. Results are
             * cached per face for the current pass; selecting another face
             * while a slower measurement is in flight never overwrites the
             * rating of the newly selected face.
             */
            async measureSelected(index, force = false) {
                const face = this.faces[index]

                if (! face || ! ratingSourceImage) {
                    this.rating = null

                    return
                }

                const request = ++ratingRequest

                if (! force) {
                    const cached = ratingCache.get(index)

                    if (cached) {
                        this.rating = cached

                        return
                    }
                }

                const rating = await this.measure(ratingSourceImage, face)

                if (request !== ratingRequest) {
                    return
                }

                ratingCache.set(index, rating)

                if (this.selected === index) {
                    this.rating = rating
                }
            },

            /**
             * Rate one face: sharpness + exposure on the canonical sample, and
             * eyes from the landmarker on a padded face crop.
             *
             * The landmarker runs on its own crop, enlarged to ~640 px, because
             * it misses faces that are small inside the full frame (verified:
             * 3 of 10 studio samples produced no landmarks on the frame, all 10
             * succeeded on the crop).
             */
            async measure(source, face) {
                // Exposure reads the inner face region: hair, shoulders and
                // background in the padded box skew the histogram far more
                // than the skin does.
                const core = faceSample(source, face)

                const light = exposure(core.context, core.width, core.height)

                let eyes = null
                let signs = null
                let points = null

                try {
                    const detection = (await landmarker()).detect(cropForLandmarks(source, face).canvas)

                    const blendshapes = detection.faceBlendshapes?.[0]?.categories ?? []

                    const pick = (name) => blendshapes.find((category) => category.categoryName === name)?.score ?? null

                    const left = pick('eyeBlinkLeft')
                    const right = pick('eyeBlinkRight')

                    if (left !== null && right !== null) {
                        eyes = eyesOpen(left, right)
                    }

                    // Free extra data from the same pass: never scored, only
                    // shown, so the photographer sees what the subject did.
                    signs = expressions(blendshapes)

                    // Landmarks are normalised to the padded crop; convert them
                    // back to the source image so the eye band can be cut from
                    // the original, not from an upscaled preview.
                    const normalised = detection.faceLandmarks?.[0]
                    const box = landmarksBox(face)

                    points = normalised
                        ? normalised.map((point) => ({
                            x: box.x + point.x * box.w,
                            y: box.y + point.y * box.h,
                        }))
                        : null
                } catch (exception) {
                    // Landmarker unavailable (offline, or the model did not
                    // load): fall back to the face-wide score and the
                    // redistributed weights below.
                    eyes = null
                    signs = null
                    points = null
                }

                // Sharpness: prefer the eye band (photographers focus there and
                // it has twice the dynamic range), fall back to the face when
                // landmarks are missing or the band is too small to measure.
                const band = points ? eyeBand(source, points) : null
                const usableBand = band
                    && band.width >= EYE_BAND_MIN_WIDTH
                    && band.height >= EYE_BAND_MIN_HEIGHT
                const resolution = faceResolutionFactor(face.h * source.naturalHeight)

                const sharp = usableBand
                    ? { ...sharpness(band.context, band.width, band.height, SHARPNESS_RANGE, resolution), zone: 'eyes' }
                    : { ...sharpness(core.context, core.width, core.height, FACE_SHARPNESS_RANGE, resolution), zone: 'face' }

                return { sharp, exposure: light, eyes, signs, overall: overall(sharp, light, eyes) }
            },

            retry() {
                this.state = 'idle'
                this.detect()
            },

            async loadStoredFaces() {
                if (Array.isArray(this.peopleFaces)) {
                    return this.peopleFaces
                }

                if (! this.facesUrl) {
                    this.peopleFaces = []
                    return this.peopleFaces
                }

                try {
                    const response = await fetch(this.facesUrl, {
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        credentials: 'same-origin',
                    })

                    if (! response.ok) {
                        throw new Error(`faces-load-failed:${response.status}`)
                    }

                    const payload = await response.json()
                    this.peopleFaces = Array.isArray(payload.faces) ? payload.faces : []
                } catch (exception) {
                    this.peopleFaces = []
                }

                return this.peopleFaces
            },

            handlePeopleUpdated(event) {
                this.applyPeopleUpdate(event?.detail?.faces ?? event?.faces ?? [])
            },

            applyPeopleUpdate(updatedFaces = []) {
                const next = Array.isArray(updatedFaces) ? updatedFaces : []
                this.peopleFaces = next

                if (this.faces.length === 0) {
                    return
                }

                const storedById = new Map(next.map((face) => [Number(face.id), face]))

                this.faces = this.faces.map((face) => {
                    if (face.faceId == null) {
                        return face
                    }

                    const stored = storedById.get(Number(face.faceId))

                    return {
                        ...face,
                        personId: stored?.personId ?? null,
                        personName: stored?.personName ?? null,
                        ignored: stored ? Boolean(stored.ignored) : true,
                    }
                })
            },

            select(index) {
                if (index < 0 || index >= this.faces.length || index === this.selected) {
                    return
                }

                this.selected = index
                this.measureSelected(index)
            },

            get selectedFace() {
                return this.faces[this.selected] ?? null
            },

            /**
             * Colour of the score pill, so the verdict is readable at a glance
             * while culling: green keep, amber maybe, red reject.
             */
            get ratingTone() {
                const score = this.rating?.overall ?? 0

                if (score >= 7) {
                    return 'bg-brand-green hover:bg-brand-green-deep'
                }

                if (score >= 4.5) {
                    return 'bg-amber-500 hover:bg-amber-600'
                }

                return 'bg-red-600 hover:bg-red-700'
            },

            /**
             * Same verdict as text, for the tooltip and the accessibility label.
             */
            get ratingToneLabel() {
                const score = this.rating?.overall ?? 0

                if (score >= 7) {
                    return 'keep'
                }

                if (score >= 4.5) {
                    return 'maybe'
                }

                return 'reject'
            },

            get hasPeopleData() {
                return Array.isArray(this.peopleFaces) && this.peopleFaces.length > 0
            },

            /** Detection source: the preview already used by the viewer. */
            get previewSource() {
                return this.previewUrl || this.imageUrl || this.fullUrl
            },

            /** Rating + zoom source: native pixels, no CDN resize params. */
            get originalSource() {
                return this.originalUrl || ''
            },

            /**
             * Only galleries with the original file stored have a second pass.
             * The original URL carries no CDN resize params, so a stored file
             * is distinguishable from the 2048 preview by the query string.
             */
            get hasOriginal() {
                const original = this.originalSource

                return original !== '' && ! original.includes('?') && original !== this.previewSource
            },

            // The stage shows the cropped face when there is one and falls
            // back to the whole photo otherwise. Both are <img> sources, so
            // object-fit (never background-size) decides the fit.
            get stageSource() {
                return this.selectedFace?.crop ?? this.fullUrl
            },

            /**
             * Never let the browser blow a small crop up into mush.
             *
             * A face that is only 180 px tall in the stored file cannot fill a
             * 512 px tall panel without turning blocky. The crop is drawn at
             * most at 2x its source pixels (divided by the device pixel
             * ratio), centred, so the face stays crisp and the dark stage
             * around it reads as a deliberate zoom view.
             *
             * Big crops collapse to the stage size through max-width /
             * max-height, so they simply fill it.
             */
            get stageStyle() {
                const face = this.selectedFace

                if (! face || ! face.cropWidth || ! face.cropHeight) {
                    return ''
                }

                const dpr = Math.max(1, window.devicePixelRatio || 1)
                const cap = 2

                return [
                    'width: ' + Math.round((face.cropWidth / dpr) * cap) + 'px',
                    'height: ' + Math.round((face.cropHeight / dpr) * cap) + 'px',
                    'max-width: 100%',
                    'max-height: 100%',
                ].join('; ')
            },
        }
    }
}

Alpine.data('closeupPanel', window.closeupPanelFactory)
