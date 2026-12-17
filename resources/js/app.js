import './bootstrap';
import './coupon';

function enableScrollReveals() {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches || !('IntersectionObserver' in window)) {
        return;
    }

    const revealSelector = [
        'main .hero-card',
        'main .stats-strip',
        'main .section-block',
        'main .how-section',
        'main .responsible-note',
        'main .pick-card',
        'main .big-parlay-row',
        'main .performance-market-card',
        'main .result-row-card',
    ].join(', ');
    const elements = document.querySelectorAll(revealSelector);

    if (elements.length === 0) {
        return;
    }

    document.documentElement.classList.add('motion-ready');

    const observer = new IntersectionObserver((entries, currentObserver) => {
        entries.forEach((entry) => {
            if (!entry.isIntersecting) {
                return;
            }

            // Un frame d'attente : la classe arrive après le calcul de mise en
            // page, donc la transition part toujours de son état initial.
            requestAnimationFrame(() => entry.target.classList.add('is-visible'));
            currentObserver.unobserve(entry.target);
        });
    }, {
        threshold: 0.05,
        rootMargin: '0px 0px -28px 0px',
    });

    elements.forEach((element) => {
        const siblingIndex = Array.from(element.parentElement.children).indexOf(element);
        element.setAttribute('data-motion-reveal', '');
        element.style.setProperty('--reveal-delay', `${Math.min(siblingIndex, 4) * 40}ms`);
        observer.observe(element);
    });
}

/**
 * Halo discret qui suit la souris. Uniquement sur pointeur fin, jamais sur
 * écran tactile, et jamais si l'utilisateur réduit les animations.
 */
function enableCursorSpotlight() {
    const spotlight = document.getElementById('cursor-spotlight');
    if (!spotlight || !window.matchMedia('(pointer: fine)').matches) {
        return;
    }
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        return;
    }

    let frame = 0;
    let x = 0;
    let y = 0;

    function paint() {
        frame = 0;
        spotlight.style.setProperty('--spot-x', `${x}px`);
        spotlight.style.setProperty('--spot-y', `${y}px`);
    }

    document.addEventListener('pointermove', (event) => {
        if (event.pointerType !== 'mouse') {
            return;
        }
        x = event.clientX;
        y = event.clientY;
        document.documentElement.classList.add('cursor-spotlight-ready');
        if (!frame) {
            frame = requestAnimationFrame(paint);
        }
    }, { passive: true });

    document.addEventListener('mouseleave', () => {
        document.documentElement.classList.remove('cursor-spotlight-ready');
    });
}

/**
 * Bouton « remonter en haut ». La zone qui défile est <main> (hauteur bornée),
 * pas la fenêtre : on écoute les deux et on remonte le bon conteneur.
 */
function enableBackToTop() {
    const button = document.getElementById('back-to-top');
    if (!button) {
        return;
    }

    const main = document.querySelector('main');
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const threshold = 480;

    function scroller() {
        if (main && main.scrollHeight > main.clientHeight + 20) {
            return main;
        }
        return document.scrollingElement || document.documentElement;
    }

    function update() {
        const target = scroller();
        const top = target === document.scrollingElement || target === document.documentElement
            ? (window.scrollY || target.scrollTop || 0)
            : target.scrollTop;
        button.classList.toggle('is-visible', top > threshold);
    }

    document.addEventListener('scroll', update, { passive: true, capture: true });
    window.addEventListener('resize', update, { passive: true });
    update();

    button.addEventListener('click', () => {
        const target = scroller();
        const behavior = reducedMotion.matches ? 'auto' : 'smooth';

        if (target === document.scrollingElement || target === document.documentElement) {
            window.scrollTo({ top: 0, behavior });
        } else {
            target.scrollTo({ top: 0, behavior });
        }
    });
}

function enableInteractions() {
    enableScrollReveals();
    enableCursorSpotlight();
    enableBackToTop();
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', enableInteractions, { once: true });
} else {
    enableInteractions();
}
