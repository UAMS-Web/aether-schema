import { fileURLToPath } from 'node:url'
import { defineConfig } from 'vite'
import laravel from 'laravel-vite-plugin'
import statamic from '@statamic/cms/vite-plugin'
import tailwindcss from '@tailwindcss/vite'

// Builds the add-on's Control Panel assets (UAMS-Web/aether-multisite-forms#15). The `input` and `publicDirectory` here must
// match the `$vite` property on `src/ServiceProvider.php`; Statamic reads the manifest this
// writes to find the hashed files. The output is committed, because a Composer install does
// not run npm.
export default defineConfig({
    resolve: {
        alias: {
            // The shared fieldtype add-on's sources. A site that compiles this add-on's sources
            // defines the same alias (UAMS-Web/aether-schema#45).
            '@aether-fieldtypes': fileURLToPath(
                new URL('./vendor/uams-web/aether-fieldtypes/resources/js', import.meta.url),
            ),
        },
    },
    plugins: [
        statamic(),
        tailwindcss(),
        laravel({
            input: ['resources/js/cp.js', 'resources/css/cp.css'],
            publicDirectory: 'resources/dist',
        }),
    ],
})
