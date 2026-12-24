// The one script every page loads. Built into public/assets/js/laika.bundle.js
// by `npm run bundle`; the individual files stay as the readable sources.
import '../../public/assets/js/app.js';
export * from '../../public/assets/js/laika-ui.js';
import { markSections } from '../../templates/assets/js/sections.js';
markSections();
