// ALTCHA-Widget (lokal ausgeliefert, ohne CDN) mit deutscher Sprache
import './altcha/altcha.min.js';
import './altcha/de.js';

const A = globalThis.$altcha;
A.algorithms.set('PBKDF2/SHA-256', () => new Worker(new URL('./altcha/pbkdf2.js', import.meta.url)));
A.defaults.set({ language: 'de', hideFooter: true, hideLogo: false });
