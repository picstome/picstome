<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Face analysis pipeline
    |--------------------------------------------------------------------------
    |
    | Face detection and clustering run in the photographer's browser. This
    | version string is stored with every embedding: changing the model or
    | preprocessing must bump it so galleries are re-analysed instead of
    | mixing incompatible vectors.
    |
    */

    'model_version' => 'sface-2021dec+yunet-2023mar-v2',

    /**
     * Max dimension of the CDN image requested for the browser face scanner.
     * Kept in sync with the worker's scan canvas so the browser does not
     * download and decode a larger preview only to downscale it again.
     */
    'scan_image_size' => 1600,

    /** Packed float32 dimensions returned by the embedding model. */
    'embedding_dimensions' => 128,

    /** Photos claimed per browser request. */
    'batch_size' => 5,

    /** A claimed batch becomes claimable again after this many seconds. */
    'lease_seconds' => 180,

    /** Hard stop for runaway detections (hallucinated faces / bad payloads). */
    'max_faces_per_photo' => 80,

];
