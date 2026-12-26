/**
 * Tailwind CSS configuration of public/css/lcms-core.css (P9-T14).
 *
 * Default theme, as the Tailwind Play CDN it replaces, so that the compiled
 * pages render exactly as before. Only the views that load this stylesheet
 * are scanned.
 *
 * @type {import('tailwindcss').Config}
 */
export default {
    content: {
        relative: true,
        files: [
            '../views/layouts/app.blade.php',
            '../views/auth/**/*.blade.php',
            '../views/home.blade.php',
            '../views/welcome.blade.php',
            '../views/errors/**/*.blade.php',
        ],
    },
    theme: {
        extend: {},
    },
    plugins: [],
};
