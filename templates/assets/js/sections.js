// Marks the gallery navigation link of the section in view. Not loaded on its
// own: tools/editor/ui-entry.js bundles it into js/laika.bundle.js and calls it
// on every page, so it does nothing unless the page has gallery sections.
export function markSections() {
    const sections = [...document.querySelectorAll('.examples > section')];
    const links = [...document.querySelectorAll('.gallery nav a')];
    if (sections.length === 0) return;
    function markSection() {
        const bottom = window.scrollY > 0 && window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 2;
        const target = sections.find(section => '#' + section.id === location.hash);
        const current = bottom && target && target.getBoundingClientRect().top >= 0 ? target :
            bottom ? sections.at(-1) : sections.findLast(section => section.getBoundingClientRect().top < 100) || sections[0];
        for (const link of links) {
            if (link.hash === '#' + current.id) link.setAttribute('aria-current', 'location');
            else link.removeAttribute('aria-current');
        }
    }
    window.addEventListener('hashchange', markSection);
    window.addEventListener('scroll', markSection, { passive: true });
    markSection();
}
