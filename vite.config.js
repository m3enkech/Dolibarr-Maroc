import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { google } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import path from 'path';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.tsx'],
            refresh: true,
            /*
             * Inter, la police de la maquette, téléchargée chez Google AU BUILD
             * puis servie depuis /build : aucun tiers à l'exécution (l'adresse
             * IP des utilisateurs ne part nulle part), et le service worker la
             * garde comme tout asset de /build — la caisse hors ligne l'a.
             * Rendue par @fonts dans app.blade.php.
             *
             * Google et non Bunny : Bunny livre chaque graisse en woff2 ET en
             * woff, que le plugin écrit en deux @font-face distinctes — le
             * navigateur prend alors la DERNIÈRE, le woff, plus lourd. Google
             * ne sert que du woff2, et Inter y est variable : un fichier par
             * alphabet pour les quatre graisses.
             *
             * Les alphabets ne se choisissent pas (latin, cyrillique, grec,
             * vietnamien…) mais chacun est borné par son unicode-range : le
             * navigateur ne télécharge que ceux dont la page a des caractères,
             * le latin en pratique ; l'arabe, qu'Inter n'a pas, retombe sur la
             * police du système. AUCUN préchargement pour la même raison : il
             * ne filtre pas par alphabet et forcerait sept fichiers dont six
             * inutiles. Le saut à l'arrivée de la police est amorti par
             * font-size-adjust (app.css).
             */
            fonts: [
                google('Inter', {
                    weights: [400, 500, 600, 700],
                    preload: false,
                }),
            ],
        }),
        react(),
        tailwindcss(),
    ],
    resolve: {
        alias: {
            '@': path.resolve(__dirname, 'resources/js'),
        },
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
