/**
 * Tailwind CSS configuration of the default-modern theme (P9-T14).
 *
 * Default theme, as the Tailwind Play CDN it replaces. The theme overrides
 * the "layouts.app" layout, so the Core views that extend it (authentication
 * pages and home) render inside this theme and are scanned as well.
 *
 * @type {import('tailwindcss').Config}
 */
export default {
    content: {
        relative: true,
        files: [
            '../views/**/*.blade.php',
            '../../../../Core/resources/views/auth/**/*.blade.php',
            '../../../../Core/resources/views/home.blade.php',
        ],
    },
    theme: {
        extend: {},
    },
    plugins: [],
};
