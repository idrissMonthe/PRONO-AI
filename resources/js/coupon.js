/**
 * Mon coupon personnel — module centralisé.
 *
 * Le coupon vit dans localStorage (clé versionnée). Toutes les pages passent
 * par ce même module : boutons « Ajouter au coupon », compteur de navigation
 * et page /coupon.
 *
 * Règles affichées :
 * - une probabilité est une chance estimée (0–1), jamais une cote ;
 * - la cote individuelle est la cote décimale bookmaker d'une sélection ;
 * - la cote cumulée est le produit des cotes individuelles, uniquement si
 *   TOUTES les sélections ont une cote exploitable (> 1 et finie) ;
 * - aucune probabilité combinée n'est calculée (les sélections peuvent être
 *   corrélées, notamment deux marchés d'un même match).
 */

export const STORAGE_KEY = 'pronoia.coupon.v1';
export const STORAGE_VERSION = 1;
export const MISMATCH_MESSAGE = 'Cote cumulée indisponible : une ou plusieurs sélections n’ont pas de cote exploitable.';

/** Une cote exploitable est un nombre fini strictement supérieur à 1. */
export function isValidOdds(value) {
    if (value === null || value === undefined || value === '') {
        return false;
    }
    const number = Number(value);
    return Number.isFinite(number) && number > 1 && number <= 1000;
}

export function normalizeOdds(value) {
    return isValidOdds(value) ? Math.round(Number(value) * 1000) / 1000 : null;
}

export function normalizeProbability(value) {
    if (value === null || value === undefined || value === '') {
        return null;
    }
    const number = Number(value);
    return Number.isFinite(number) && number > 0 && number < 1 ? number : null;
}

// Clé canonique d'un marché : les pages envoient tantôt le libellé affiché
// (« Double chance », « Résultat 1X2 »), tantôt l'identifiant brut
// (« double_chance », « 1N2 »). Sans normalisation, la même sélection
// pouvait être ajoutée deux fois et le bouton d'une page ne reconnaissait
// pas la sélection ajoutée depuis une autre.
const MARKET_ALIASES = {
    '1n2': '1x2',
    resultat: '1x2',
    'resultat_1x2': '1x2',
    result_1x2: '1x2',
    totals: 'total_goals',
    team_totals: 'team_total_goals',
};

export function normalizeMarket(market) {
    const cleaned = String(market ?? '')
        .trim()
        .toLowerCase()
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '');
    return MARKET_ALIASES[cleaned] || cleaned;
}

export function normalizeSelection(selection) {
    return String(selection ?? '')
        .trim()
        .toLowerCase()
        .replace(/^(1x2|1n2):/, '');
}

export function itemKey(item) {
    const matchId = item && item.matchId !== undefined && item.matchId !== null ? String(item.matchId) : '';
    const market = normalizeMarket(item && item.market);
    const selection = normalizeSelection(item && item.selection);
    return `${matchId}|${market}|${selection}`;
}

/** Valide et normalise une sélection. Renvoie null si l'essentiel manque. */
export function sanitizeItem(raw) {
    if (!raw || typeof raw !== 'object' || Array.isArray(raw)) {
        return null;
    }
    const matchId = raw.matchId ?? raw.match_id ?? null;
    const label = typeof raw.label === 'string' ? raw.label.trim() : '';
    const market = typeof raw.market === 'string' ? raw.market.trim() : '';
    const selection = typeof raw.selection === 'string' ? raw.selection.trim() : '';
    if (matchId === null || matchId === '' || label === '') {
        return null;
    }

    const item = {
        matchId: typeof matchId === 'number' ? matchId : (/^\d+$/.test(String(matchId)) ? Number(matchId) : String(matchId)),
        matchLabel: typeof raw.matchLabel === 'string' ? raw.matchLabel.trim() : (typeof raw.match_label === 'string' ? raw.match_label.trim() : 'Match'),
        league: typeof raw.league === 'string' ? raw.league.trim() : '',
        kickoff: typeof raw.kickoff === 'string' ? raw.kickoff : '',
        market: market || 'Marché',
        selection,
        label,
        probability: normalizeProbability(raw.probability),
        odds: normalizeOdds(raw.odds),
        addedAt: typeof raw.addedAt === 'string' ? raw.addedAt : new Date().toISOString(),
    };
    item.key = itemKey(item);

    return item;
}

/**
 * Lit une structure stockée, en gérant les anciennes formes et les données
 * corrompues. Renvoie toujours une liste valide (éventuellement vide).
 */
export function parseStored(raw) {
    if (raw === null || raw === undefined || raw === '') {
        return [];
    }

    let data;
    try {
        data = typeof raw === 'string' ? JSON.parse(raw) : raw;
    } catch (error) {
        return [];
    }

    let list = null;
    if (Array.isArray(data)) {
        // Ancienne structure : tableau direct de sélections.
        list = data;
    } else if (data && typeof data === 'object') {
        if (Array.isArray(data.items)) {
            list = data.items;
        } else if (Array.isArray(data.selections)) {
            // Ancienne structure version 0 : { selections: [...] }.
            list = data.selections;
        }
    }
    if (!Array.isArray(list)) {
        return [];
    }

    const seen = new Set();
    const items = [];
    for (const entry of list) {
        const item = sanitizeItem(entry);
        if (!item || seen.has(item.key)) {
            continue;
        }
        seen.add(item.key);
        items.push(item);
    }

    return items;
}

/**
 * Cote cumulée = produit des cotes individuelles, seulement si toutes sont
 * exploitables. Sinon : indisponible (jamais le produit partiel).
 */
export function computeCumulativeOdds(items) {
    const list = Array.isArray(items) ? items : [];
    const total = list.length;
    const validCount = list.filter((item) => isValidOdds(item?.odds)).length;
    const missingCount = total - validCount;

    if (total === 0) {
        return { available: false, value: null, total: 0, validCount: 0, missingCount: 0 };
    }
    if (missingCount > 0) {
        return { available: false, value: null, total, validCount, missingCount };
    }

    const product = list.reduce((carry, item) => carry * Number(item.odds), 1);
    if (!Number.isFinite(product)) {
        return { available: false, value: null, total, validCount, missingCount: 0 };
    }

    return {
        available: true,
        value: Math.round(product * 100) / 100,
        total,
        validCount,
        missingCount: 0,
    };
}

export function formatOdds(value) {
    return isValidOdds(value) ? Number(value).toFixed(2).replace('.', ',') : null;
}

export function formatProbability(value) {
    const number = normalizeProbability(value);
    return number === null ? null : Math.round(number * 100) + ' %';
}

/** Stockage sûr : localStorage si disponible, sinon mémoire de session. */
function safeStorage() {
    try {
        const storage = globalThis.localStorage;
        const probe = '__pronoia_probe__';
        storage.setItem(probe, '1');
        storage.removeItem(probe);
        return storage;
    } catch (error) {
        const memory = new Map();
        return {
            getItem: (key) => (memory.has(key) ? memory.get(key) : null),
            setItem: (key, value) => memory.set(key, String(value)),
            removeItem: (key) => memory.delete(key),
        };
    }
}

export class CouponStore {
    constructor({ storage = safeStorage(), key = STORAGE_KEY } = {}) {
        this.storage = storage;
        this.key = key;
        this.items = [];
        this.listeners = new Set();
        this.load();
    }

    load() {
        let raw = null;
        try {
            raw = this.storage.getItem(this.key);
        } catch (error) {
            raw = null;
        }
        const items = parseStored(raw);
        // Données corrompues ou anciennes : on réécrit la structure courante.
        const normalized = this.serialize(items);
        if (raw !== normalized) {
            try {
                this.storage.setItem(this.key, normalized);
            } catch (error) {
                // Stockage indisponible : le coupon reste en mémoire.
            }
        }
        this.items = items;
        return this.items;
    }

    serialize(items) {
        return JSON.stringify({
            version: STORAGE_VERSION,
            updatedAt: new Date().toISOString(),
            items,
        });
    }

    save({ emit = true } = {}) {
        try {
            this.storage.setItem(this.key, this.serialize(this.items));
        } catch (error) {
            // Stockage plein ou bloqué : l'état en mémoire reste utilisable.
        }
        if (emit) {
            this.notify();
        }
    }

    getItems() {
        return this.items.slice();
    }

    has(key) {
        return this.items.some((item) => item.key === key);
    }

    add(rawItem) {
        const item = sanitizeItem(rawItem);
        if (!item) {
            return { status: 'invalid', item: null, items: this.getItems() };
        }
        if (this.has(item.key)) {
            return { status: 'duplicate', item: this.items.find((entry) => entry.key === item.key), items: this.getItems() };
        }
        this.items = [...this.items, item];
        this.save();
        return { status: 'added', item, items: this.getItems() };
    }

    remove(key) {
        const before = this.items.length;
        this.items = this.items.filter((item) => item.key !== key);
        if (this.items.length !== before) {
            this.save();
            return true;
        }
        return false;
    }

    clear() {
        if (this.items.length === 0) {
            return false;
        }
        this.items = [];
        this.save();
        return true;
    }

    subscribe(listener) {
        this.listeners.add(listener);
        return () => this.listeners.delete(listener);
    }

    notify() {
        const snapshot = this.getItems();
        this.listeners.forEach((listener) => {
            try {
                listener(snapshot);
            } catch (error) {
                // Un abonné en échec ne doit pas bloquer les autres.
            }
        });
        if (typeof document !== 'undefined') {
            try {
                document.dispatchEvent(new CustomEvent('pronoia:coupon-changed', { detail: { items: snapshot } }));
            } catch (error) {
                // CustomEvent indisponible (environnement de test minimal).
            }
        }
    }

    /** Synchronisation entre onglets via l'événement storage. */
    handleStorageEvent(event) {
        if (!event || event.key !== this.key) {
            return false;
        }
        const items = parseStored(event.newValue);
        this.items = items;
        this.notify();
        return true;
    }
}

/* ─────────────────────────── Interface navigateur ─────────────────────────── */

function setupBrowser() {
    if (typeof window === 'undefined' || typeof document === 'undefined') {
        return null;
    }

    const store = new CouponStore();
    let toastTimer = null;

    function showToast(message) {
        let toast = document.getElementById('coupon-toast');
        if (!toast) {
            toast = document.createElement('div');
            toast.id = 'coupon-toast';
            toast.className = 'coupon-toast';
            toast.setAttribute('role', 'status');
            toast.setAttribute('aria-live', 'polite');
            document.body.appendChild(toast);
        }
        toast.textContent = message;
        toast.classList.add('is-visible');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => toast.classList.remove('is-visible'), 1800);
    }

    function parseButtonItem(button) {
        const raw = button.getAttribute('data-coupon-item');
        if (!raw) {
            return null;
        }
        try {
            return sanitizeItem(JSON.parse(raw));
        } catch (error) {
            return null;
        }
    }

    function updateCounters() {
        const count = store.getItems().length;
        document.querySelectorAll('[data-coupon-count]').forEach((element) => {
            element.textContent = String(count);
            element.classList.toggle('is-empty', count === 0);
        });
    }

    function syncButtons() {
        document.querySelectorAll('[data-add-to-coupon]').forEach((button) => {
            const item = parseButtonItem(button);
            if (!item) {
                return;
            }
            if (button.dataset.couponLabel === undefined) {
                button.dataset.couponLabel = button.textContent.trim();
            }
            const inCoupon = store.has(item.key);
            button.classList.toggle('is-in-coupon', inCoupon);
            button.disabled = inCoupon;
            button.textContent = inCoupon ? 'Dans le coupon ✓' : button.dataset.couponLabel;
            button.setAttribute('aria-pressed', inCoupon ? 'true' : 'false');
        });
    }

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    }

    function renderCouponPage() {
        const page = document.getElementById('coupon-page');
        if (!page) {
            return;
        }
        const items = store.getItems();
        const empty = document.getElementById('coupon-empty');
        const content = document.getElementById('coupon-content');
        const list = document.getElementById('coupon-list');
        const pageCount = document.getElementById('coupon-page-count');
        const cumulative = document.getElementById('coupon-cumulative');
        const cumulativeNote = document.getElementById('coupon-cumulative-note');
        const validNote = document.getElementById('coupon-valid-count');

        if (empty) empty.hidden = items.length !== 0;
        if (content) content.hidden = items.length === 0;
        if (pageCount) pageCount.textContent = String(items.length);
        if (list) {
            list.replaceChildren();
            items.forEach((item) => {
                const row = el('li', 'coupon-row');
                const main = el('div', 'coupon-row-main');

                const teams = el('div', 'coupon-row-teams');
                teams.append(el('strong', '', item.matchLabel));
                const metaParts = [item.league, item.kickoff].filter(Boolean);
                if (metaParts.length) {
                    teams.append(el('span', 'coupon-row-meta', metaParts.join(' · ')));
                }

                const pick = el('div', 'coupon-row-pick');
                pick.append(el('span', 'coupon-row-label', item.label));
                const probability = formatProbability(item.probability);
                if (probability) {
                    pick.append(el('span', 'coupon-row-prob', 'Probabilité ' + probability));
                }
                main.append(teams, pick);

                const side = el('div', 'coupon-row-side');
                const oddValue = formatOdds(item.odds);
                if (oddValue) {
                    const oddBadge = el('span', 'coupon-row-odd', '@' + oddValue);
                    oddBadge.title = 'Cote décimale bookmaker';
                    side.append(oddBadge);
                } else {
                    side.append(el('span', 'coupon-row-odd is-missing', 'Cote indisponible'));
                }
                const remove = el('button', 'coupon-row-remove', '×');
                remove.type = 'button';
                remove.dataset.couponRemove = item.key;
                remove.setAttribute('aria-label', 'Supprimer ' + item.matchLabel + ' — ' + item.label);
                remove.title = 'Supprimer cette sélection';
                side.append(remove);

                row.append(main, side);
                list.append(row);
            });
        }

        const cumulativeResult = computeCumulativeOdds(items);
        if (cumulative && cumulativeNote && validNote) {
            if (items.length === 0) {
                cumulative.textContent = '—';
                cumulativeNote.hidden = true;
                validNote.hidden = true;
            } else if (cumulativeResult.available) {
                cumulative.textContent = 'x' + formatOdds(cumulativeResult.value);
                cumulative.classList.remove('is-unavailable');
                cumulativeNote.hidden = true;
                validNote.hidden = false;
                validNote.textContent = `${cumulativeResult.total} sélection${cumulativeResult.total > 1 ? 's' : ''} avec une cote valide.`;
            } else {
                cumulative.textContent = 'Indisponible';
                cumulative.classList.add('is-unavailable');
                cumulativeNote.hidden = false;
                cumulativeNote.textContent = MISMATCH_MESSAGE;
                validNote.hidden = false;
                validNote.textContent = `${cumulativeResult.validCount} sélection${cumulativeResult.validCount > 1 ? 's' : ''} sur ${cumulativeResult.total} dispose${cumulativeResult.validCount > 1 ? 'nt' : ''} d’une cote valide.`;
            }
        }

        syncButtons();
    }

    function openClearDialog() {
        const dialog = document.getElementById('coupon-clear-dialog');
        if (!dialog) return;
        dialog.hidden = false;
        requestAnimationFrame(() => dialog.classList.add('is-open'));
        const confirm = dialog.querySelector('[data-coupon-clear-confirm]');
        if (confirm) confirm.focus();
    }

    function closeClearDialog() {
        const dialog = document.getElementById('coupon-clear-dialog');
        if (!dialog) return;
        dialog.classList.remove('is-open');
        setTimeout(() => { dialog.hidden = true; }, 180);
    }

    function refresh() {
        updateCounters();
        renderCouponPage();
        syncButtons();
    }

    store.subscribe(refresh);
    window.addEventListener('storage', (event) => store.handleStorageEvent(event));

    // Capture : le bouton peut être dans une carte cliquable (ancre ou div).
    // On intercepte avant la navigation ou l'ouverture de la modale.
    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;

        const addButton = target.closest('[data-add-to-coupon]');
        if (addButton) {
            event.preventDefault();
            event.stopPropagation();
            const item = parseButtonItem(addButton);
            if (!item) return;
            const result = store.add(item);
            if (result.status === 'added') {
                showToast('Sélection ajoutée au coupon');
            } else if (result.status === 'duplicate') {
                showToast('Cette sélection est déjà dans le coupon');
            }
            syncButtons();
            return;
        }

        const removeButton = target.closest('[data-coupon-remove]');
        if (removeButton) {
            event.preventDefault();
            store.remove(removeButton.dataset.couponRemove);
            showToast('Sélection supprimée');
            return;
        }

        if (target.closest('[data-coupon-clear-open]')) {
            event.preventDefault();
            openClearDialog();
            return;
        }
        if (target.closest('[data-coupon-clear-cancel]')) {
            event.preventDefault();
            closeClearDialog();
            return;
        }
        if (target.closest('[data-coupon-clear-confirm]')) {
            event.preventDefault();
            store.clear();
            closeClearDialog();
            showToast('Coupon vidé');
        }
    }, true);

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeClearDialog();
        }
    });

    document.addEventListener('DOMContentLoaded', refresh);
    if (document.readyState !== 'loading') {
        refresh();
    }

    /** Ajoute un bouton « Ajouter au coupon » dans un conteneur (modale). */
    function attachButton(container, item) {
        const clean = sanitizeItem(item);
        if (!container || !clean) return null;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'coupon-add-btn';
        button.setAttribute('data-add-to-coupon', '');
        button.setAttribute('data-coupon-item', JSON.stringify({
            matchId: clean.matchId,
            matchLabel: clean.matchLabel,
            league: clean.league,
            kickoff: clean.kickoff,
            market: clean.market,
            selection: clean.selection,
            label: clean.label,
            probability: clean.probability,
            odds: clean.odds,
        }));
        button.textContent = 'Ajouter au coupon';
        container.replaceChildren(button);
        syncButtons();
        return button;
    }

    const api = {
        store,
        storageKey: STORAGE_KEY,
        version: STORAGE_VERSION,
        getItems: () => store.getItems(),
        add: (item) => store.add(item),
        remove: (key) => store.remove(key),
        clear: () => store.clear(),
        computeCumulativeOdds: () => computeCumulativeOdds(store.getItems()),
        attachButton,
        syncButtons,
        refresh,
        showToast,
    };
    window.PronoCoupon = api;
    return api;
}

setupBrowser();

export default {
    STORAGE_KEY,
    STORAGE_VERSION,
    MISMATCH_MESSAGE,
    CouponStore,
    parseStored,
    sanitizeItem,
    computeCumulativeOdds,
    isValidOdds,
    itemKey,
};
