import test from 'node:test';
import assert from 'node:assert/strict';
import {
    STORAGE_KEY,
    STORAGE_VERSION,
    CouponStore,
    parseStored,
    sanitizeItem,
    computeCumulativeOdds,
    isValidOdds,
    formatOdds,
    formatProbability,
} from '../../resources/js/coupon.js';

function memoryStorage(initial = {}) {
    const data = new Map(Object.entries(initial));
    return {
        getItem: (key) => (data.has(key) ? data.get(key) : null),
        setItem: (key, value) => data.set(key, String(value)),
        removeItem: (key) => data.delete(key),
        dump: () => Object.fromEntries(data.entries()),
    };
}

const selection = (overrides = {}) => ({
    matchId: 101,
    matchLabel: 'Paris SG vs Marseille',
    league: 'Ligue 1',
    kickoff: '16 Déc · 21:00 WAT',
    market: '1N2',
    selection: 'home',
    label: 'Victoire Paris SG',
    probability: 0.62,
    odds: 1.85,
    ...overrides,
});

test('la clé de stockage est versionnée', () => {
    assert.equal(STORAGE_KEY, 'pronoia.coupon.v1');
    assert.equal(STORAGE_VERSION, 1);
});

test('ajout, doublon et deux marchés d’un même match', () => {
    const store = new CouponStore({ storage: memoryStorage() });
    const first = store.add(selection());
    assert.equal(first.status, 'added');
    assert.equal(store.getItems().length, 1);

    const duplicate = store.add(selection());
    assert.equal(duplicate.status, 'duplicate');
    assert.equal(store.getItems().length, 1);

    // Deux marchés différents d'une même rencontre sont deux sélections.
    const secondMarket = store.add(selection({ market: 'Total buts', selection: 'over_2_5', label: 'Plus de 2,5 buts', odds: 1.95 }));
    assert.equal(secondMarket.status, 'added');
    assert.equal(store.getItems().length, 2);
    assert.notEqual(secondMarket.item.key, first.item.key);
});

test('plusieurs rencontres différentes et suppression individuelle', () => {
    const store = new CouponStore({ storage: memoryStorage() });
    store.add(selection());
    store.add(selection({ matchId: 202, selection: 'away', label: 'Victoire Marseille', odds: 3.4 }));
    assert.equal(store.getItems().length, 2);

    const key = store.getItems()[0].key;
    assert.equal(store.remove(key), true);
    assert.equal(store.getItems().length, 1);
    assert.equal(store.getItems()[0].matchId, 202);
});

test('cote cumulée exacte = produit des cotes individuelles', () => {
    const items = [
        sanitizeItem(selection({ odds: 1.85 })),
        sanitizeItem(selection({ matchId: 202, selection: 'away', odds: 2.1 })),
        sanitizeItem(selection({ matchId: 303, market: 'BTTS', selection: 'yes', odds: 1.5 })),
    ];
    const result = computeCumulativeOdds(items);
    assert.equal(result.available, true);
    assert.equal(result.validCount, 3);
    assert.equal(result.missingCount, 0);
    assert.equal(result.value, Math.round(1.85 * 2.1 * 1.5 * 100) / 100);
});

test('cote cumulée indisponible dès qu’une sélection n’a pas de cote exploitable', () => {
    const items = [
        sanitizeItem(selection({ odds: 1.85 })),
        sanitizeItem(selection({ matchId: 202, selection: 'away', odds: null })),
    ];
    const result = computeCumulativeOdds(items);
    assert.equal(result.available, false);
    assert.equal(result.value, null);
    assert.equal(result.validCount, 1);
    assert.equal(result.total, 2);
    assert.equal(result.missingCount, 1);
});

test('cotes invalides (≤ 1, NaN, texte) rejetées et comptées comme indisponibles', () => {
    assert.equal(isValidOdds(null), false);
    assert.equal(isValidOdds(0), false);
    assert.equal(isValidOdds(1), false);
    assert.equal(isValidOdds('abc'), false);
    assert.equal(isValidOdds(1.01), true);
    assert.equal(sanitizeItem(selection({ odds: 1.0 })).odds, null);
    assert.equal(sanitizeItem(selection({ odds: '2.35' })).odds, 2.35);

    const result = computeCumulativeOdds([
        sanitizeItem(selection({ odds: 1.5 })),
        sanitizeItem(selection({ matchId: 202, selection: 'away', odds: 0.9 })),
    ]);
    assert.equal(result.available, false);
    assert.equal(result.value, null);
    assert.equal(result.validCount, 1);
});

test('cote et probabilité affichées séparément, jamais mélangées', () => {
    assert.equal(formatOdds(1.85), '1,85');
    assert.equal(formatOdds(null), null);
    assert.equal(formatProbability(0.623), '62 %');
    assert.equal(formatProbability(1.2), null);
});

test('persistance : le coupon survit à la réinitialisation du module', () => {
    const storage = memoryStorage();
    const first = new CouponStore({ storage });
    first.add(selection());
    first.add(selection({ matchId: 202, selection: 'away', odds: 2.0 }));

    const second = new CouponStore({ storage });
    assert.equal(second.getItems().length, 2);
    const saved = JSON.parse(storage.dump()[STORAGE_KEY]);
    assert.equal(saved.version, STORAGE_VERSION);
    assert.equal(saved.items.length, 2);
});

test('vidage complet', () => {
    const store = new CouponStore({ storage: memoryStorage() });
    store.add(selection());
    assert.equal(store.clear(), true);
    assert.equal(store.getItems().length, 0);
    assert.equal(store.clear(), false);
});

test('données corrompues gérées sans erreur', () => {
    const storage = memoryStorage({ [STORAGE_KEY]: '{pas du json' });
    const store = new CouponStore({ storage });
    assert.deepEqual(store.getItems(), []);
    assert.deepEqual(parseStored('[]'), []);
    assert.deepEqual(parseStored('{"version":1,"items":"oops"}'), []);
});

test('ancienne structure migrée (tableau ou selections)', () => {
    const legacyArray = JSON.stringify([selection()]);
    assert.equal(parseStored(legacyArray).length, 1);

    const legacyObject = JSON.stringify({ version: 0, selections: [selection(), selection({ label: '' })] });
    const items = parseStored(legacyObject);
    assert.equal(items.length, 1);
    assert.equal(items[0].key, '101|1x2|home');

    const storage = memoryStorage({ [STORAGE_KEY]: legacyObject });
    const store = new CouponStore({ storage });
    const saved = JSON.parse(storage.dump()[STORAGE_KEY]);
    assert.equal(saved.version, STORAGE_VERSION);
    assert.equal(store.getItems().length, 1);

    // Le même pronostic ajouté depuis une autre page (libellé affiché d'un côté,
    // identifiant brut de l'autre) doit produire la même clé et pas de doublon.
    const fromDashboard = store.add({ matchId: 101, matchLabel: 'A vs B', market: 'Résultat', selection: 'HOME', label: 'Victoire A' });
    assert.equal(fromDashboard.status, 'duplicate');
    assert.equal(store.add({ matchId: 101, matchLabel: 'A vs B', market: 'Double chance', selection: 'X2', label: 'B ou nul' }).status, 'added');
    assert.equal(store.add({ matchId: 101, matchLabel: 'A vs B', market: 'double_chance', selection: 'x2', label: 'B ou nul' }).status, 'duplicate');
    assert.equal(store.add({ matchId: 101, matchLabel: 'A vs B', market: '1N2', selection: 'home', label: 'Victoire A' }).status, 'duplicate');
});

test('synchronisation entre onglets via l’événement storage', () => {
    const store = new CouponStore({ storage: memoryStorage() });
    let notified = 0;
    store.subscribe(() => { notified++; });
    const otherTabValue = JSON.stringify({
        version: 1,
        updatedAt: new Date().toISOString(),
        items: [selection({ odds: 2.4 })],
    });
    const handled = store.handleStorageEvent({ key: STORAGE_KEY, newValue: otherTabValue });
    assert.equal(handled, true);
    assert.equal(store.getItems().length, 1);
    assert.equal(store.getItems()[0].odds, 2.4);
    assert.equal(notified, 1);
    assert.equal(store.handleStorageEvent({ key: 'autre-cle', newValue: null }), false);
});
