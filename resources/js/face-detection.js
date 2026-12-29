/**
 * Shared face detection used by the gallery People scanner and Closeup panel.
 *
 * YuNet runs through ONNX Runtime Web in both places. Keeping the model URLs,
 * preprocessing and post-processing here means both features always produce
 * the same boxes and the same five alignment landmarks.
 */

export const FACE_ASSETS = {
    mediapipe_esm: 'https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@1.2.2/+esm',
    mediapipe_wasm: 'https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@1.2.2/wasm',
    face_landmarker_model: 'https://storage.googleapis.com/mediapipe-models/face_landmarker/face_landmarker/float16/1/face_landmarker.task',
    yunet_model: 'https://media.githubusercontent.com/media/opencv/opencv_zoo/48b10fa505aeb51fbd127fc60a5c660040e823b7/models/face_detection_yunet/face_detection_yunet_2023mar.onnx',
    sface_model: 'https://media.githubusercontent.com/media/opencv/opencv_zoo/48b10fa505aeb51fbd127fc60a5c660040e823b7/models/face_recognition_sface/face_recognition_sface_2021dec.onnx',
    onnxruntime_module: 'https://cdn.jsdelivr.net/npm/onnxruntime-web@1.22.0/dist/ort.wasm.min.mjs',
    onnxruntime_wasm_path: 'https://cdn.jsdelivr.net/npm/onnxruntime-web@1.22.0/dist/',
};

const YUNET_SIZE = 640;
const YUNET_STRIDES = [8, 16, 32];
const YUNET_NMS_IOU = 0.35;

export function createCanvas(width, height) {
    if (typeof OffscreenCanvas !== 'undefined') {
        return new OffscreenCanvas(Math.max(1, Math.round(width)), Math.max(1, Math.round(height)));
    }

    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(width));
    canvas.height = Math.max(1, Math.round(height));

    return canvas;
}

export function intersectionOverUnion(a, b) {
    const x1 = Math.max(a.x, b.x);
    const y1 = Math.max(a.y, b.y);
    const x2 = Math.min(a.x + a.w, b.x + b.w);
    const y2 = Math.min(a.y + a.h, b.y + b.h);
    const intersection = Math.max(0, x2 - x1) * Math.max(0, y2 - y1);
    const union = a.w * a.h + b.w * b.h - intersection;

    return union > 0 ? intersection / union : 0;
}

export function orderFivePoints(eyeA, eyeB, nose, mouthA, mouthB) {
    const leftEye = eyeA[0] <= eyeB[0] ? eyeA : eyeB;
    const rightEye = eyeA[0] <= eyeB[0] ? eyeB : eyeA;
    const leftMouth = mouthA[0] <= mouthB[0] ? mouthA : mouthB;
    const rightMouth = mouthA[0] <= mouthB[0] ? mouthB : mouthA;

    return [leftEye, rightEye, [nose[0], nose[1]], leftMouth, rightMouth];
}

export async function loadOnnxRuntime() {
    const ort = await import(/* @vite-ignore */ FACE_ASSETS.onnxruntime_module);
    ort.env.wasm.wasmPaths = FACE_ASSETS.onnxruntime_wasm_path;
    ort.env.wasm.numThreads = 1;

    return ort;
}

/**
 * Load YuNet once and return a detector bound to an ONNX Runtime instance.
 *
 * `detect(source, width, height, options)` returns boxes and five landmarks
 * in source pixel coordinates, sorted by score after non-maximum suppression.
 */
export async function createYuNetDetector(options = {}) {
    const ort = options.ort ?? await loadOnnxRuntime();
    const session = options.session ?? await ort.InferenceSession.create(FACE_ASSETS.yunet_model, {
        executionProviders: ['wasm'],
        logSeverityLevel: 3,
    });

    return {
        ort,

        async detect(source, width, height, settings = {}) {
            const threshold = settings.threshold ?? 0.6;
            const minSize = settings.minSize ?? 10;

            const resized = createCanvas(YUNET_SIZE, YUNET_SIZE);
            const context = resized.getContext('2d', {willReadFrequently: true});
            context.imageSmoothingQuality = 'high';
            context.imageSmoothingEnabled = true;
            context.drawImage(source, 0, 0, YUNET_SIZE, YUNET_SIZE);

            const pixels = context.getImageData(0, 0, YUNET_SIZE, YUNET_SIZE).data;
            const plane = YUNET_SIZE * YUNET_SIZE;
            const input = new Float32Array(plane * 3);

            // OpenCV's FaceDetectorYN feeds BGR, 0..255, NCHW.
            for (let i = 0; i < plane; i++) {
                input[i] = pixels[i * 4 + 2];
                input[plane + i] = pixels[i * 4 + 1];
                input[plane * 2 + i] = pixels[i * 4];
            }

            const output = await session.run({
                input: new ort.Tensor('float32', input, [1, 3, YUNET_SIZE, YUNET_SIZE]),
            });

            const scaleX = width / YUNET_SIZE;
            const scaleY = height / YUNET_SIZE;
            const raw = [];

            for (const stride of YUNET_STRIDES) {
                const cols = YUNET_SIZE / stride;
                const rows = YUNET_SIZE / stride;
                const cls = output[`cls_${stride}`].data;
                const obj = output[`obj_${stride}`].data;
                const bbox = output[`bbox_${stride}`].data;
                const keypoints = output[`kps_${stride}`].data;

                for (let row = 0; row < rows; row++) {
                    for (let col = 0; col < cols; col++) {
                        const index = row * cols + col;
                        const clsScore = Math.min(1, Math.max(0, cls[index]));
                        const objScore = Math.min(1, Math.max(0, obj[index]));
                        const score = Math.sqrt(clsScore * objScore);

                        if (score < threshold) {
                            continue;
                        }

                        const boxWidth = Math.exp(bbox[index * 4 + 2]) * stride;
                        const boxHeight = Math.exp(bbox[index * 4 + 3]) * stride;

                        if (Math.min(boxWidth, boxHeight) < minSize) {
                            continue;
                        }

                        const centerX = (col + bbox[index * 4]) * stride;
                        const centerY = (row + bbox[index * 4 + 1]) * stride;
                        const points = [];

                        for (let point = 0; point < 5; point++) {
                            points.push([
                                (keypoints[index * 10 + point * 2] + col) * stride * scaleX,
                                (keypoints[index * 10 + point * 2 + 1] + row) * stride * scaleY,
                            ]);
                        }

                        const x = Math.max(0, (centerX - boxWidth / 2) * scaleX);
                        const y = Math.max(0, (centerY - boxHeight / 2) * scaleY);
                        const w = Math.min(width - x, boxWidth * scaleX);
                        const h = Math.min(height - y, boxHeight * scaleY);

                        raw.push({
                            x,
                            y,
                            w,
                            h,
                            score,
                            points: orderFivePoints(points[0], points[1], points[2], points[3], points[4]),
                        });
                    }
                }
            }

            raw.sort((a, b) => b.score - a.score);

            const kept = [];

            for (const candidate of raw) {
                if (!kept.some((other) => intersectionOverUnion(candidate, other) > YUNET_NMS_IOU)) {
                    kept.push(candidate);
                }
            }

            return kept;
        },
    };
}
