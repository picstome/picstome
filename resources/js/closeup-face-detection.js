/**
 * Browser entry for the shared detection module.
 *
 * The Closeup panel imports the built URL of this tiny re-export on demand.
 * Keeping a separate entry guarantees Vite emits the shared YuNet code as a
 * loadable chunk even though the gallery worker imports the module directly.
 */
export { FACE_ASSETS, createCanvas, createYuNetDetector, intersectionOverUnion, loadOnnxRuntime, orderFivePoints } from './face-detection.js';
