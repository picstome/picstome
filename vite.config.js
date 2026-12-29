import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                'resources/js/uploads.js',
                'resources/js/faces.js',
                'resources/js/closeup-face-detection.js',
                'resources/js/year-in-review.js',
            ],
            refresh: true,
        }),
    ],
    build: {
        rollupOptions: {
            // Dynamic imports of shared modules (Closeup's YuNet entry) need
            // their exports preserved even when another bundle (the face
            // worker) imports the same source file.
            preserveEntrySignatures: 'strict',
        },
    },
});
