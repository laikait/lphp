# Third-party notices

The framework's own code is MIT-licensed: see [LICENSE](LICENSE), which is also what
`composer.json` declares. This file lists what it ships that is **not** its own, and
under which license. Composer dependencies under `vendor/` carry their own licenses
and are not repeated here.

## Swagger UI

| | |
|---|---|
| Where | `engine/OpenApi/ui/` (`swagger-ui-bundle.js`, `swagger-ui.css`) |
| Version | 5.33.1 |
| Copyright | 2020-2021 SmartBear Software Inc. |
| License | Apache License 2.0 |
| Files kept with it | `engine/OpenApi/ui/LICENSE` (the license text), `engine/OpenApi/ui/NOTICE` |

It serves the API documentation page (`openapi.docs`), from the framework itself, so
the page works offline and calls no third party. The Apache-2.0 terms apply to those
files only. They do not change the license of the rest of the framework, and the
license allows redistribution inside an MIT-licensed project as long as the license
text and the NOTICE stay with the files, which is why they sit beside them.

## Code inside `swagger-ui-bundle.js`

The bundle contains its own dependencies. Their licenses and copyright notices are in
`engine/OpenApi/ui/swagger-ui-bundle.js.LICENSE.txt`, which must stay with it. At the
time of writing they are MIT (React, safe-buffer and others), BSD-3-Clause (ieee754)
and DOMPurify, which is offered under Apache-2.0 or MPL-2.0.

## SVG icon catalogs

| Artwork | Version | License and attribution |
|---|---|---|
| Tabler Icons | 3.53.0 | MIT. See [copyright and license](engine/Icons/catalog/TABLER-LICENSE.txt). |
| Flag Icons | 7.6.0 | MIT. See [copyright and license](engine/Icons/catalog/FLAGS-LICENSE.txt). |
| Simple Icons | Optional Icons module dependency | See the package’s `LICENSE.md`, `DISCLAIMER.md`, and per-logo metadata in `data/simple-icons.json`. Individual logos may have additional terms. |

The bundled Tabler and flag SVGs are serialized into catalog data. Their license texts live beside the data in `engine/Icons/catalog/`.

## Visual rich text editor

The self-hosted editor bundles Tiptap 3.35.2 and ProseMirror (MIT),
DOMPurify 3.5.1 (Apache 2.0 option) and Lucide 0.577.0 (ISC and MIT).
The on-demand import and export bundle uses fflate 0.8.4, Papa Parse 5.7.2
and Turndown 7.2.5 (MIT). The rendering bundle uses KaTeX 0.19.1 (MIT)
and highlight.js 11.13.0 (BSD-3-Clause). The optional Node relay uses
ws 8.23.2 (MIT).
See the [bundled package versions and license texts](public/assets/js/laika-editor.js.LICENSE.txt)
for the complete list of dependencies and attribution.

## Table QR codes

The locally generated `laika-qr.js` bundle includes qrcode-generator 2.0.4
by Kazuhiko Arase (MIT). Its license is included in
[the bundle notices](public/assets/js/laika-editor.js.LICENSE.txt).

## If you redistribute the framework

Keep `LICENSE`, this file, everything in `engine/OpenApi/ui/`, the editor license file and the catalog licenses together.
