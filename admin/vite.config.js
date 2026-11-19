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
const isPkg = (id, predicate) => {
  const pkg = packageOf(id);
  return pkg !== null && predicate(pkg);
};

export default defineConfig(({ mode }) => ({
  // Relative base: the bundle resolves its fonts/images from its own URL, so
  // it works whatever folder the plugin is installed under. The old absolute
  // '/wp-content/plugins/vpress/admin/dist/' 404'd every non-inlined asset
  // (MDI icon font, btn-beta.png, db-gear.svg, map.svg…) on any install not
  // named exactly "vpress" — e.g. this repo's own vpress-wp-plugin checkout.
  base: mode === 'production' ? './' : '/',
  plugins: [vue(), cssPerEntry(), assertEntryCss()],
  resolve: {
    // filepond, vue-filepond and filepond-plugin-file-validate-type point
    // "browser" at UMD builds and "module" at ESM ones. Vite 7 preferred
    // "module" when "browser" was not ESM; Vite 8 takes "browser" as is, and
    // vue-filepond's UMD then require()s vue's CommonJS build, bundling a
    // second Vue (with its compiler) beside the ESM runtime. "module" first
    // restores the Vite 7 resolution; "browser" stays for object mappings.
    mainFields: ['module', 'jsnext:main', 'jsnext', 'browser'],
    alias: [
      { find: '@', replacement: fileURLToPath(new URL('./src', import.meta.url)) },
      // @dboxjs/core's package.json "module" points to a dist/dbox.mjs that
      // was never published — resolve straight to the real UMD build.
      {
        find: '@dboxjs/core',
        replacement: fileURLToPath(
          new URL('./node_modules/@dboxjs/core/dist/dbox.js', import.meta.url)
        )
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
    rolldownOptions: {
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
        //
        // Rolldown (Vite 8) pulls each group's dependencies into the group by
        // default, so without priorities Vue followed vuetify/filepond into
        // chunk-vendors and the embed then imported all of it. A higher
        // priority wins a module and removes it from every lower group: Vue
        // first, chunk-vendors (the admin-only catch-all) last.
        codeSplitting: {
          groups: [
            {
              // Rolldown keeps its own CommonJS interop helpers in
              // js/rolldown-runtime.js (under 1 kB), which the chunks import
              // like any other: the job Rollup's \0commonjsHelpers.js rule did.
              name: 'chunk-vue',
              test: (id) => isPkg(id, (pkg) => pkg === 'vue' || pkg.startsWith('@vue/')),
              priority: 60
            },
            {
              // pinia/vue-router are admin-only: kept out of chunk-vue so the
              // embed's Vue chunk does not carry them.
              name: 'chunk-vue-app',
              test: (id) => isPkg(id, (pkg) => pkg === 'pinia' || pkg === 'vue-router'),
              priority: 50
            },
            {
              name: 'chunk-vuetify',
              test: (id) => isPkg(id, (pkg) => pkg === 'vuetify' || pkg.startsWith('@mdi/')),
              priority: 40
            },
            {
              name: 'chunk-leaflet',
              test: (id) => isPkg(id, (pkg) => pkg === 'leaflet'),
              priority: 30
            },
            {
              name: 'chunk-viz',
              test: (id) => isPkg(id, (pkg) =>
                pkg === 'd3' || pkg.startsWith('d3-') || pkg.startsWith('@dboxjs/') ||
                pkg === 'topojson' || pkg.startsWith('topojson-') ||
                // lodash is a hard dependency of @dboxjs/core and the chart container.
                pkg === 'lodash'
              ),
              priority: 20
            },
            {
              name: 'chunk-vendors',
              test: (id) => packageOf(id) !== null,
              priority: 10
            }
          ]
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
