/**
 * Builds the static Tailwind CSS bundles with Vite (P9-T14).
 *
 * Unlike the Laravel Vite inputs (public/build/, ignored by Git), these files
 * are committed and keep a stable name: the authentication pages must render
 * without Node.js and without a Vite manifest (installation through Composer,
 * recovery). Output is not minified so that it stays deterministic and
 * reviewable; the CI rebuilds it and fails when the committed copy differs.
 *
 * Usage: npm run build:css
 */
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import autoprefixer from 'autoprefixer';
import tailwindcss from 'tailwindcss';
import { build } from 'vite';

const root = path.dirname(fileURLToPath(import.meta.url));

/*
 * Browsers targeted by the Autoprefixer built into the Tailwind Play CDN 3.4.17
 * (cdn.tailwindcss.com), so that the compiled CSS carries the same vendor
 * prefixes as the CDN it replaces (-webkit-backdrop-filter, -webkit-user-select…).
 * Pinned versions keep the output stable when caniuse-lite is updated, and
 * `remove: false` keeps the prefixes written in Tailwind's reset, as the CDN does.
 */
const browsers = [
    'and_chr 114', 'and_uc 15.5', 'chrome 114', 'chrome 113', 'chrome 109', 'edge 114', 'firefox 114',
    'ios_saf 16.5', 'ios_saf 16.4', 'ios_saf 16.3', 'ios_saf 16.1', 'opera 99', 'safari 16.5', 'samsung 21',
];

const bundles = [
    {
        input: 'Core/resources/css/lcms-core.css',
        config: 'Core/resources/css/tailwind.config.js',
        outDir: 'public/css',
    },
    {
        input: 'themes/default-modern/resources/css/tailwind.css',
        config: 'themes/default-modern/resources/css/tailwind.config.js',
        outDir: 'themes/default-modern/resources/assets/css',
    },
];

for (const bundle of bundles) {
    await build({
        configFile: false,
        root,
        logLevel: 'warn',
        publicDir: false,
        css: {
            postcss: {
                plugins: [
                    tailwindcss({ config: path.join(root, bundle.config) }),
                    autoprefixer({ overrideBrowserslist: browsers, remove: false }),
                ],
            },
        },
        build: {
            outDir: path.join(root, bundle.outDir),
            emptyOutDir: false,
            copyPublicDir: false,
            cssMinify: false,
            rolldownOptions: {
                input: path.join(root, bundle.input),
                output: {
                    assetFileNames: '[name][extname]',
                },
            },
        },
    });

    console.log(`${bundle.input} -> ${bundle.outDir}`);
}
