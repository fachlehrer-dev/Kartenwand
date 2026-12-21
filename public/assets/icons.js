/* Kartenwand – Symbole. Formen aus Lucide (https://lucide.dev, lucide-static 1.94, ISC-Lizenz, siehe THIRD_PARTY_LICENSES.md).
 * Nur die Symbole, die die Oberfläche braucht; aufgebaut per DOM (kein innerHTML).
 * Aufruf: KW_ICON('search') → <svg class="ico" aria-hidden="true">…</svg>
 * Schreibweise: "M…" = Pfad, "c x y r" = Kreis, "r x y b h rx" = Rechteck. */
(() => {
  'use strict';
  const I = {
    plus: ['M5 12h14', 'M12 5v14'],
    search: ['m21 21-4.34-4.34', 'c 11 11 8'],
    grid: ['r 3 3 7 7 1', 'r 14 3 7 7 1', 'r 14 14 7 7 1', 'r 3 14 7 7 1'],
    sliders: ['M14 17H5', 'M19 7h-9', 'c 17 17 3', 'c 7 7 3'],
    gear: ['M9.671 4.136a2.34 2.34 0 0 1 4.659 0 2.34 2.34 0 0 0 3.319 1.915 2.34 2.34 0 0 1 2.33 4.033 2.34 2.34 0 0 0 0 3.831 2.34 2.34 0 0 1-2.33 4.033 2.34 2.34 0 0 0-3.319 1.915 2.34 2.34 0 0 1-4.659 0 2.34 2.34 0 0 0-3.32-1.915 2.34 2.34 0 0 1-2.33-4.033 2.34 2.34 0 0 0 0-3.831A2.34 2.34 0 0 1 6.35 6.051a2.34 2.34 0 0 0 3.319-1.915', 'c 12 12 3'],
    info: ['c 12 12 10', 'M12 16v-4', 'M12 8h.01'],
    logout: ['m16 17 5-5-5-5', 'M21 12H9', 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4'],
    login: ['m10 17 5-5-5-5', 'M15 12H3', 'M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4'],
    share: ['c 18 5 3', 'c 6 12 3', 'c 18 19 3', 'M8.59 13.51L15.42 17.49', 'M15.41 6.51L8.59 10.49'],
    copy: ['r 8 8 14 14 2', 'M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2'],
    back: ['m12 19-7-7 7-7', 'M19 12H5'],
    more: ['c 12 12 1', 'c 19 12 1', 'c 5 12 1'],
    x: ['M18 6 6 18', 'm6 6 12 12'],
    up: ['m18 15-6-6-6 6'],
    down: ['m6 9 6 6 6-6'],
    pencil: ['M21.174 6.812a1 1 0 0 0-3.986-3.987L3.842 16.174a2 2 0 0 0-.5.83l-1.321 4.352a.5.5 0 0 0 .623.622l4.353-1.32a2 2 0 0 0 .83-.497z', 'm15 5 4 4'],
    columns: ['r 3 3 18 18 2', 'M9 3v18', 'M15 3v18'],
    qr: ['r 3 3 5 5 1', 'r 16 3 5 5 1', 'r 3 16 5 5 1', 'M21 16h-3a2 2 0 0 0-2 2v3', 'M21 21v.01', 'M12 7v3a2 2 0 0 1-2 2H7', 'M3 12h.01', 'M12 3h.01', 'M12 16v.01', 'M16 12h1', 'M21 12v.01', 'M12 21v-1'],
    download: ['M12 15V3', 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4', 'm7 10 5 5 5-5'],
    printer: ['M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2', 'M6 9V3a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v6', 'r 6 14 12 8 1'],
    upload: ['M12 3v12', 'm17 8-5-5-5 5', 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4'],
    trash: ['M10 11v6', 'M14 11v6', 'M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6', 'M3 6h18', 'M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2'],
    grip: ['c 9 12 1', 'c 9 5 1', 'c 9 19 1', 'c 15 12 1', 'c 15 5 1', 'c 15 19 1'],
    external: ['M15 3h6v6', 'M10 14 21 3', 'M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6'],
    users: ['M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2', 'M16 3.128a4 4 0 0 1 0 7.744', 'M22 21v-2a4 4 0 0 0-3-3.87', 'c 9 7 4'],
    play: ['M5 5a2 2 0 0 1 3.008-1.728l11.997 6.998a2 2 0 0 1 .003 3.458l-12 7A2 2 0 0 1 5 19z'],
    bold: ['M6 12h9a4 4 0 0 1 0 8H7a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1h7a4 4 0 0 1 0 8'],
    italic: ['M19 4L10 4', 'M14 20L5 20', 'M15 4L9 20'],
    underline: ['M6 4v6a6 6 0 0 0 12 0V4', 'M4 20L20 20'],
    strike: ['M16 4H9a3 3 0 0 0-2.83 4', 'M14 12a4 4 0 0 1 0 8H6', 'M4 12L20 12'],
    list: ['M3 5h.01', 'M3 12h.01', 'M3 19h.01', 'M8 5h13', 'M8 12h13', 'M8 19h13'],
    listOrdered: ['M11 5h10', 'M11 12h10', 'M11 19h10', 'M4 4h1v5', 'M4 9h2', 'M6.5 20H3.4c0-1 2.6-1.925 2.6-3.5a1.5 1.5 0 0 0-2.6-1.02'],
    quote: ['M17 5H3', 'M21 12H8', 'M21 19H8', 'M3 12v7'],
    link: ['m11 6 1.5-1.5a5 5 0 0 1 8.415 3.51A5 5 0 0 1 19.5 11.5L18 13', 'm13 18-1.5 1.5a5 5 0 0 1-8.415-3.51A5 5 0 0 1 4.5 12.5L6 11', 'm9 15 6-6'],
  };
  const NS = 'http://www.w3.org/2000/svg';
  window.KW_ICON = (name) => {
    const svg = document.createElementNS(NS, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('class', 'ico');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    for (const d of I[name] || []) {
      const p = d.split(' ');
      let n;
      if (p[0] === 'c') {
        n = document.createElementNS(NS, 'circle');
        n.setAttribute('cx', p[1]); n.setAttribute('cy', p[2]); n.setAttribute('r', p[3]);
      } else if (p[0] === 'r') {
        n = document.createElementNS(NS, 'rect');
        n.setAttribute('x', p[1]); n.setAttribute('y', p[2]); n.setAttribute('width', p[3]); n.setAttribute('height', p[4]); n.setAttribute('rx', p[5]);
      } else {
        n = document.createElementNS(NS, 'path');
        n.setAttribute('d', d);
      }
      svg.append(n);
    }
    return svg;
  };
})();
