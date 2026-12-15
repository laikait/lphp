const sections = [...document.querySelectorAll('.examples section')];
const links = [...document.querySelectorAll('nav a')];
function markSection() {
    const bottom = window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 2;
    const current = bottom ? sections.at(-1) : sections.findLast(section => section.getBoundingClientRect().top < 100) || sections[0];
    for (const link of links) {
        if (link.hash === '#' + current.id) link.setAttribute('aria-current', 'location');
        else link.removeAttribute('aria-current');
    }
}
window.addEventListener('scroll', markSection, { passive: true });
markSection();
