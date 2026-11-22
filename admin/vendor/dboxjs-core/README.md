# dbox (vendored)

`dbox.js` is the build of dbox core with its chart layers, from the
`restyle/editorial-defaults` branches of github.com/dboxjs (core, bars,
timeline, heatmap, scatter, spineplot, leaflet): the editorial default look of
dboxjs/core#75. MIT licence (`LICENSE.md`).

Built from these commits:

- core b32f720
- bars ad4f781
- timeline 76200b1
- heatmap 4222e8b
- scatter 30166b3
- spineplot 58d88c7
- leaflet ca9b53e

`admin/vite.config.js` uses this file for `@dboxjs/core` whenever it exists
(`VPRESS_DBOX_DIST` still takes precedence) and resolves its dependencies
(d3, lodash, topojson, d3-tip) from the installed `@dboxjs/core`. Delete this
folder to go back to the published dbox 0.1.9, or replace it with
`yarn add @dboxjs/core@0.2.0` once that is published.

The branches above are local until they are pushed: push them (or publish
0.2.0) before submitting the plugin to WordPress.org, so the vendored code
has public source.
