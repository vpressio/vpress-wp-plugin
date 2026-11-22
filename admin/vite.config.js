import { existsSync } from 'node:fs';
import { fileURLToPath, URL } from 'node:url';
import { realpathSync } from 'node:fs';
import process from 'node:process';
import { defineConfig, searchForWorkspaceRoot } from 'vite';
import vue from '@vitejs/plugin-vue';
import assertEntryCss from './vite/assert-entry-css.js';
import cssPerEntry from './vite/css-per-entry.js';

const here = (path) => fileURLToPath(new URL(path, import.meta.url));

// The leaflet @dboxjs/core was actually running against: its own nested copy
// (1.9.x) when installed that way, else the hoisted one.
const leafletDir = existsSync(here('./node_modules/@dboxjs/core/node_modules/leaflet/package.json'))
  ? here('./node_modules/@dboxjs/core/node_modules/leaflet')
  : here('./node_modules/leaflet');

// Package name from the LAST node_modules segment (nested deps count as themselves).
const packageOf = (id) => {
  const match = id.match(/.*[\\/]node_modules[\\/]((?:@[^\\/]+[\\/])?[^\\/]+)/);
  return match ? match[1].replace('\\', '/') : null;
};

// A local dbox build (VPRESS_DBOX_DIST) runs against the installed
// @dboxjs/core's dependencies, so the only thing that changes is dbox's own
// code. Resolved from its own folder it would pick up that checkout's d3,
// lodash and so on: a lockfile-pinned d3-time 1.0.8 there labels the 1920
// tick of a Chilean-timezone time axis ":00" where the site shows "1920".
// The restyled dbox build vendored in admin/vendor/dboxjs-core (see its
// README) is used whenever it is there; VPRESS_DBOX_DIST still wins.
const vendoredDbox = here('./vendor/dboxjs-core/dbox.js');
const dboxBuild = process.env.VPRESS_DBOX_DIST || (existsSync(vendoredDbox) ? vendoredDbox : null);
const localDbox = dboxBuild ? realpathSync(dboxBuild) : null;
const installedDbox = here('./node_modules/@dboxjs/core/dist/dbox.js');
const localDboxDeps = {
  name: 'vpress-local-dbox-deps',
  enforce: 'pre',
  resolveId(source, importer, options) {
    if (!localDbox || !importer || importer.split('?')[0] !== localDbox) return null;
    if (/^[./\\\0]/.test(source)) return null;
    return this.resolve(source, installedDbox, { ...options, skipSelf: true });
  }
};

export default defineConfig(({ mode }) => ({
  // Relative base: the bundle resolves its fonts/images from its own URL, so
  // it works whatever folder the plugin is installed under. The old absolute
  // '/wp-content/plugins/vpress/admin/dist/' 404'd every non-inlined asset
  // (MDI icon font, btn-beta.png, db-gear.svg, map.svg…) on any install not
  // named exactly "vpress" — e.g. this repo's own vpress-wp-plugin checkout.
  base: mode === 'production' ? './' : '/',
  plugins: [localDboxDeps, vue(), cssPerEntry(), assertEntryCss()],
  resolve: {
    alias: [
      { find: '@', replacement: fileURLToPath(new URL('./src', import.meta.url)) },
      // @dboxjs/core's package.json "module" points to a dist/dbox.mjs that
      // was never published — resolve straight to the real UMD build.
      // VPRESS_DBOX_DIST (an absolute path to a dbox.js build) swaps in a
      // local dbox checkout, for developing dbox against Vpress.
      {
        find: '@dboxjs/core',
        replacement:
          localDbox ||
          fileURLToPath(new URL('./node_modules/@dboxjs/core/dist/dbox.js', import.meta.url))
      },
      // dbox require()s the bare `leaflet` at load time; hand it a bridge
      // object instead so leaflet itself is only downloaded for map charts.
      {
        find: /^leaflet$/,
        replacement: here('./src/utils/leaflet-bridge.cjs')
      },
      // The real leaflet, for src/utils/lazyLeaflet.js's dynamic import().
      { find: /^vpress-leaflet\/(.*)$/, replacement: `${leafletDir}/$1` }
    ]
  },
  server: {
    // 5173-5175 collide with other local dev servers; strictPort keeps the
    // WP loader's probe (includes/class-vpress.php) and this server in lockstep.
    port: 5180,
    strictPort: true,
    cors: true,
    origin: 'http://localhost:5180',
    // Git worktrees symlink admin/node_modules to the main checkout; Vite's
    // default fs.allow stops at the worktree root and 403s /@fs/ requests
    // into the real node_modules (e.g. the MDI icon font) — allow it.
    fs: {
      allow: [
        searchForWorkspaceRoot(process.cwd()),
        realpathSync(fileURLToPath(new URL('./node_modules', import.meta.url))),
        // Vitest also collects the block editor tests in ../blocks.
        ...(mode === 'test' ? [here('../blocks')] : [])
      ]
    },
    // Standalone dev (opening :5180 directly) proxies REST calls to MAMP's WP.
    proxy: {
      '/wp-json': 'http://localhost:8888'
    }
  },
  build: {
    outDir: 'dist',
    emptyOutDir: true,
    sourcemap: false,
    cssCodeSplit: true,
    commonjsOptions: {
      // A local dbox (VPRESS_DBOX_DIST) lives outside node_modules but is the
      // same UMD bundle, so it needs the same CommonJS interop.
      include: [/node_modules/, /leaflet-bridge\.cjs$/].concat(localDbox ? [localDbox] : [])
    },
    rollupOptions: {
      input: {
        // Name the entries so the bundles land at js/app.js and js/embed.js
        // (WP enqueue contract).
        app: fileURLToPath(new URL('./index.html', import.meta.url)),
        embed: fileURLToPath(new URL('./src/embed.js', import.meta.url))
      },
      output: {
        entryFileNames: 'js/[name].js',
        chunkFileNames: 'js/[name].js',
        assetFileNames: (assetInfo) => {
          const name = assetInfo.names?.[0] ?? '';
          if (name.endsWith('.css')) return 'css/[name][extname]';
          if (/\.(woff2?|ttf|eot)$/.test(name)) return 'fonts/[name][extname]';
          if (/\.(png|jpe?g|gif|svg|webp)$/.test(name)) return 'img/[name][extname]';
          return '[name][extname]';
        },
        // Split so the public embed (js/embed.js) never downloads admin-only
        // code: Vuetify/MDI, pinia/vue-router, LogRocket, filepond, axios…
        manualChunks(id) {
          // Rollup's shared CommonJS interop helpers would otherwise be absorbed
          // into chunk-vendors, dragging it into every chunk that wraps CJS.
          // chunk-vue is loaded by both entries anyway.
          if (id === '\0commonjsHelpers.js') return 'chunk-vue';
          // A local dbox build sits outside node_modules; it is still dbox.
          if (localDbox && id.split('?')[0] === localDbox) return 'chunk-viz';
          const pkg = packageOf(id);
          if (!pkg) return undefined;
          if (pkg === 'vuetify' || pkg.startsWith('@mdi/')) return 'chunk-vuetify';
          if (pkg === 'leaflet') return 'chunk-leaflet';
          if (
            pkg === 'd3' || pkg.startsWith('d3-') || pkg.startsWith('@dboxjs/') ||
            pkg === 'dboxjs' || pkg === 'topojson' || pkg.startsWith('topojson-') ||
            // lodash is a hard dependency of @dboxjs/core and the chart container.
            pkg === 'lodash'
          ) return 'chunk-viz';
          if (pkg === 'vue' || pkg.startsWith('@vue/')) return 'chunk-vue';
          // pinia/vue-router are admin-only: kept out of chunk-vue so the
          // embed's Vue chunk does not carry them.
          if (pkg === 'pinia' || pkg === 'vue-router') return 'chunk-vue-app';
          return 'chunk-vendors';
        }
      }
    }
  },
  experimental: {
    // URLs written into JS (lazy-chunk preload lists, imported images) are
    // resolved relative to the importing chunk, so they work whatever folder
    // the plugin is installed in. CSS URLs still follow `base`.
    renderBuiltUrl(filename, { hostType }) {
      return hostType === 'js' ? { relative: true } : undefined;
    }
  },
  test: {
    // tests/e2e holds Playwright specs (yarn test:e2e), not Vitest suites.
    // ../blocks holds the block editor scripts' JSDOM tests.
    include: ['tests/unit/**/*.spec.js', '../blocks/**/tests/*.test.js'],
    environment: 'jsdom',
    globals: true,
    setupFiles: ['./tests/unit/setup.js'],
    server: { deps: { inline: ['vuetify'] } }
  }
}));
