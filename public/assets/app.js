/* Kartenwand – Oberfläche (ohne Framework; der Editor wird bei Bedarf aus editor.js nachgeladen) */
(() => {
  'use strict';

  const S = { me: null, csrf: '', board: null, slug: null, poll: null, modal: null, drag: null };
  const $app = document.getElementById('app');

  /* ------------------------------------------------------------ helpers */

  function el(tag, attrs, ...children) {
    const e = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs || {})) {
      if (v == null || v === false) continue;
      if (k === 'class') e.className = v;
      else if (k.startsWith('on') && typeof v === 'function') e.addEventListener(k.slice(2), v);
      else if (k === 'value' || k === 'checked' || k === 'selected' || k === 'hidden') e[k] = v;
      else e.setAttribute(k, v === true ? '' : v);
    }
    const add = (c) => {
      if (c == null || c === false || c === true) return;
      if (Array.isArray(c)) return c.forEach(add);
      e.append(c instanceof Node ? c : document.createTextNode(String(c)));
    };
    children.forEach(add);
    return e;
  }

  function render(...nodes) {
    const list = nodes.flat().filter(Boolean);
    // Angemeldet: Seitenleiste links (auf der Pinnwand schmal), sonst Kopfzeile oben
    const side = list[0] && list[0].classList.contains('side');
    $app.className = side ? 'shell' + (list[0].classList.contains('rail') ? ' is-rail' : '') : '';
    $app.replaceChildren(...list);
  }

  /** Lucide-Symbol (assets/icons.js). */
  function ico(name) {
    return window.KW_ICON ? window.KW_ICON(name) : null;
  }

  /** Knopf nur mit Symbol; die Beschriftung steht im Tooltip und für Screenreader. */
  function iconBtn(name, label, attrs) {
    return el('button', { type: 'button', class: 'icon-btn', title: label, 'aria-label': label, ...attrs }, ico(name));
  }

  /** Für die Suche: klein, ohne Akzente (é → e), wie die Sortierung der Datenbank. */
  function norm(t) {
    return String(t || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
  }

  /** Sichtbarer Text eines Karten-Dokuments. */
  function docText(n) {
    if (!n) return '';
    if (n.type === 'text') return n.text || '';
    return (n.content || []).map(docText).join(' ');
  }

  function initials(u) {
    if (!u) return '?';
    const s = ((u.firstName || '').charAt(0) + (u.lastName || '').charAt(0)) || (u.name || '?').charAt(0);
    return s.toUpperCase();
  }

  function fmtDate(ts) {
    if (!ts) return '';
    const d = new Date(ts * 1000);
    if (d.toDateString() === new Date().toDateString()) {
      return 'heute ' + d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' });
    }
    return d.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: '2-digit' });
  }

  function fmtSize(n) {
    if (n < 1024) return n + ' B';
    if (n < 1024 * 1024) return Math.round(n / 1024) + ' KB';
    return (n / 1024 / 1024).toFixed(1).replace('.', ',') + ' MB';
  }

  function prettyUrl(u) {
    try { const x = new URL(u); return x.host + (x.pathname !== '/' ? x.pathname : ''); } catch { return u; }
  }

  function fileExt(n) {
    const m = /\.([a-z0-9]{1,5})$/i.exec(n || '');
    return m ? m[1].toLowerCase() : '';
  }

  const EXT_KIND = {
    doc: 'word', docx: 'word', dot: 'word', dotx: 'word', odt: 'word', rtf: 'word',
    xls: 'excel', xlsx: 'excel', xlsm: 'excel', ods: 'excel', csv: 'excel',
    ppt: 'ppt', pptx: 'ppt', pps: 'ppt', ppsx: 'ppt', odp: 'ppt',
    pdf: 'pdf', zip: 'zip', mp3: 'audio', m4a: 'audio', wav: 'audio', mp4: 'video', mov: 'video',
  };

  function linkify(text) {
    const out = [];
    const re = /\bhttps?:\/\/[^\s<>"]+[^\s<>".,;:!?)\]]/gi;
    let last = 0, m;
    while ((m = re.exec(text))) {
      if (m.index > last) out.push(text.slice(last, m.index));
      out.push(el('a', { href: m[0], target: '_blank', rel: 'noopener noreferrer' }, m[0]));
      last = m.index + m[0].length;
    }
    if (last < text.length) out.push(text.slice(last));
    return out;
  }

  /** Rendert ProseMirror-JSON (vom Server bereinigt) ohne innerHTML. */
  const BLOCK = { paragraph: 'p', bulletList: 'ul', orderedList: 'ol', listItem: 'li', blockquote: 'blockquote' };
  const MARK = { bold: 'strong', italic: 'em', underline: 'u', strike: 's' };
  function renderDoc(node) {
    if (!node) return null;
    if (node.type === 'text') {
      let n = document.createTextNode(node.text || '');
      for (const m of node.marks || []) {
        if (m.type === 'link') {
          const href = m.attrs && m.attrs.href;
          if (href && /^(https?:|mailto:)/i.test(href)) n = el('a', { href, target: '_blank', rel: 'noopener noreferrer nofollow' }, n);
        } else if (MARK[m.type]) n = el(MARK[m.type], {}, n);
      }
      return n;
    }
    if (node.type === 'hardBreak') return el('br');
    const kids = (node.content || []).map(renderDoc);
    if (node.type === 'doc') return el('div', { class: 'text' }, kids);
    return BLOCK[node.type] ? el(BLOCK[node.type], {}, kids) : null;
  }

  let toastTimer;
  function toast(msg, isErr) {
    document.querySelector('.toast')?.remove();
    const t = el('div', { class: 'toast' + (isErr ? ' err' : ''), role: 'status' }, msg);
    document.body.append(t);
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => t.remove(), isErr ? 5000 : 2500);
  }

  function boardUrl(slug) {
    return location.origin + location.pathname.replace(/[^/]*$/, '') + '#/b/' + slug;
  }

  function writeLinkUrl(token) {
    return location.origin + location.pathname.replace(/[^/]*$/, '') + '#/w/' + token;
  }

  function loginHref() {
    return 'login.php' + (location.hash ? '?r=' + encodeURIComponent(location.hash) : '');
  }

  function goLogin() {
    if (window.KW_MOCK) return;
    location.href = loginHref();
  }

  /* ------------------------------------------------------------ API */

  /** Welche Datei in api/ ist für eine Aktion zuständig? (z. B. card_move → api/cards.php) */
  function apiFile(action) {
    if (action === 'board_create' || action === 'board_duplicate' || action === 'board_import') return 'boards';
    if (action === 'link_preview') return 'cards';
    const p = action.split('_')[0];
    return { me: 'me', account: 'account', boards: 'boards', board: 'board', column: 'board',
             card: 'cards', share: 'share', admin: 'admin' }[p] || p;
  }

  async function api(action, data, query) {
    if (window.KW_MOCK) return window.KW_MOCK(action, data, query);
    let url = 'api/' + apiFile(action) + '.php?action=' + encodeURIComponent(action);
    if (query) url += '&' + new URLSearchParams(query);
    const init = { credentials: 'same-origin', headers: {} };
    if (data instanceof FormData) {
      init.method = 'POST';
      init.body = data;
      init.headers['X-CSRF-Token'] = S.csrf;
    } else if (data) {
      init.method = 'POST';
      init.body = JSON.stringify(data);
      init.headers['Content-Type'] = 'application/json';
      init.headers['X-CSRF-Token'] = S.csrf;
    }
    const r = await fetch(url, init);
    let j;
    try { j = await r.json(); } catch { j = { error: 'Serverfehler (' + r.status + ')' }; }
    if (!r.ok) {
      const e = new Error(j.error || 'Fehler');
      e.status = r.status;
      throw e;
    }
    return j;
  }

  /** Datei-Upload mit Fortschritt (fetch kann keinen Upload-Fortschritt melden). */
  function uploadFile(cardId, file, onProgress) {
    if (window.KW_MOCK) return window.KW_MOCK('card_upload', { id: cardId, file });
    return new Promise((resolve, reject) => {
      const fd = new FormData();
      fd.append('file', file, file.name);
      const x = new XMLHttpRequest();
      x.open('POST', 'api/cards.php?' + new URLSearchParams({ action: 'card_upload', slug: S.slug, id: cardId }));
      x.setRequestHeader('X-CSRF-Token', S.csrf);
      x.upload.onprogress = (e) => { if (e.lengthComputable) onProgress(e.loaded / e.total); };
      x.onload = () => {
        let j;
        try { j = JSON.parse(x.responseText); } catch { j = { error: 'Serverfehler (' + x.status + ')' }; }
        if (x.status >= 200 && x.status < 300) resolve(j); else reject(new Error(j.error || 'Upload fehlgeschlagen'));
      };
      x.onerror = () => reject(new Error('Netzwerkfehler beim Hochladen'));
      x.send(fd);
    });
  }

  async function act(fn) {
    try { return await fn(); } catch (e) {
      if (e.status === 401 && !S.me.user) { goLogin(); return; }
      toast(e.message, true);
      throw e;
    }
  }

  /* ------------------------------------------------------------ Grundgerüst */

  function topbar() {
    const u = S.me.user;
    if (u) return sidebar(u);
    // Gäste: Kopfzeile mit Impressum & Datenschutz (Angemeldete kennen sie von der Login-Seite)
    return el('header', { class: 'topbar' + (S.me.legal.length ? ' has-legal' : '') },
      el('a', { class: 'brand', href: loginHref() }, el('span', { class: 'logo', 'aria-hidden': 'true' }), el('span', { class: 'brand-name' }, S.me.appName)),
      el('div', { class: 'spacer' }),
      el('nav', { class: 'legal', 'aria-label': 'Rechtliches' },
        S.me.legal.filter((l) => l.label !== 'Datenschutz').map((l) => el('a', { class: 'legal-link', href: safeUrl(l.url), target: '_blank', rel: 'noopener' }, l.label)),
        el('button', { type: 'button', class: 'legal-link textbtn', onclick: privacyDialog }, 'Datenschutz')),
      iconBtn('info', 'Info', { onclick: aboutDialog }),
      el('a', { class: 'btn btn-sm btn-primary', href: loginHref() }, ico('login'), 'Anmelden'));
  }

  /** Seitenleiste; auf einer Pinnwand schmal (nur Symbole), auf dem Handy als Leiste oben. */
  function sidebar(u) {
    const h = location.hash;
    const rail = h.startsWith('#/b/') || h.startsWith('#/w/');
    const here = (k) => (k === 'home' ? (h === '' || h === '#/' || h === '#') : h.startsWith('#/admin')) ? 'page' : null;
    const item = (href, icon, label, cur) => el('a', { class: 'side-link', href, title: label, 'aria-label': rail ? label : null, 'aria-current': cur },
      ico(icon), el('span', { class: 'lbl' }, label));
    return el('aside', { class: 'side' + (rail ? ' rail' : '') },
      el('a', { class: 'brand', href: '#/', title: 'Übersicht' }, el('span', { class: 'logo', 'aria-hidden': 'true' }), el('span', { class: 'brand-name lbl' }, S.me.appName)),
      rail ? boardAddButton()
        : here('home') && u.canCreate && el('button', { type: 'button', class: 'btn btn-primary side-new', onclick: newBoardDialog, title: 'Neue Pinnwand', 'aria-label': 'Neue Pinnwand' },
          ico('plus'), el('span', { class: 'lbl' }, 'Neue Pinnwand')),
      el('nav', { class: 'side-nav', 'aria-label': 'Hauptmenü' },
        item('#/', 'grid', 'Übersicht', here('home')),
        el('button', { type: 'button', class: 'side-link', onclick: openSearch, title: 'Suchen (Strg+K)', 'aria-label': rail ? 'Suchen' : null },
          ico('search'), el('span', { class: 'lbl' }, 'Suchen'), el('kbd', { class: 'lbl' }, 'Strg K')),
        rail && qrButton(),
        u.isAdmin && item('#/admin', 'gear', 'Verwaltung', here('admin'))),
      el('div', { class: 'side-foot' },
        el('button', { type: 'button', class: 'side-user', onclick: accountDialog, title: 'Mein Konto' },
          el('span', { class: 'avatar', 'aria-hidden': 'true' }, initials(u)),
          el('span', { class: 'who lbl' }, el('b', {}, u.name), el('small', {}, u.roleName))),
        iconBtn('info', 'Info', { onclick: aboutDialog }),
        el('a', { class: 'icon-btn', href: 'logout.php?t=' + encodeURIComponent(S.csrf), title: 'Abmelden', 'aria-label': 'Abmelden' }, ico('logout'))));
  }

  /** „+“ auf einer Pinnwand: Menü mit „Neue Karte in …“ (je Spalte) und „Neue Spalte“. */
  function boardAddButton() {
    const d = S.board;
    if (!d || d.board.slug !== S.slug) return null;
    const cardCols = d.canCreateCards ? d.columns : [];
    if (!cardCols.length && !d.canManageColumns) return null;
    return el('button', { type: 'button', class: 'btn btn-primary side-new' + (d.intro ? ' pulse' : ''), title: 'Hinzufügen', 'aria-label': 'Hinzufügen',
      'aria-haspopup': 'menu', 'aria-expanded': 'false', onclick: (e) => addMenu(e.currentTarget, cardCols, d.canManageColumns) }, ico('plus'));
  }

  function addMenu(btn, cardCols, canCols) {
    const items = [];
    if (cardCols.length) {
      items.push({ head: 'Neue Karte in …' });
      cardCols.forEach((c) => items.push({ icon: 'plus', label: c.title, fn: () => cardDialog(null, c.id) }));
    }
    if (canCols) {
      if (items.length) items.push({ sep: true });
      items.push({ icon: 'columns', label: 'Neue Spalte', fn: addColumnDialog });
    }
    popMenu(btn, items, 'Hinzufügen');
  }

  /** QR-Code / Link der Pinnwand: allgemeiner Link für alle, Schreib-Link nur für Eigentümer. */
  function qrButton() {
    const d = S.board;
    if (!d || d.board.slug !== S.slug) return null;
    const open = (e) => {
      const items = [{ icon: 'qr', label: 'Allgemeiner Link', fn: () => qrDialog(boardUrl(d.board.slug), 'Link') }];
      if (d.writeToken && d.board.writeLink) items.push({ icon: 'pencil', label: 'Öffentlicher Schreib-Link', fn: () => qrDialog(writeLinkUrl(d.writeToken), 'Schreib-Link') });
      if (items.length === 1) items[0].fn();
      else popMenu(e.currentTarget, items, 'QR-Code');
    };
    return el('button', { type: 'button', class: 'side-link', onclick: open, title: 'QR-Code & Link', 'aria-label': 'QR-Code & Link',
      'aria-haspopup': d.writeToken && d.board.writeLink ? 'menu' : 'dialog' }, ico('qr'), el('span', { class: 'lbl' }, 'QR-Code'));
  }

  /** QR-Bibliothek (assets/qrcode.js) erst bei Bedarf laden. */
  let qrLib = null;
  function loadQr() {
    if (window.qrcode) return Promise.resolve(window.qrcode);
    return qrLib || (qrLib = new Promise((res, rej) => {
      const sc = el('script', { src: 'assets/qrcode.js?v=' + encodeURIComponent(S.me.about.version) });
      sc.onload = () => (window.qrcode ? res(window.qrcode) : rej(new Error('QR-Bibliothek fehlt')));
      sc.onerror = () => { qrLib = null; rej(new Error('QR-Bibliothek konnte nicht geladen werden')); };
      document.head.append(sc);
    }));
  }

  /** Zeichnet den QR-Code auf ein Canvas (ohne innerHTML). */
  function qrCanvas(qrcode, text, size) {
    const qr = qrcode(0, 'M');
    qr.addData(text);
    qr.make();
    const n = qr.getModuleCount(), quiet = 4, scale = Math.max(2, Math.floor(size / (n + 2 * quiet)));
    const c = el('canvas', { class: 'qr-canvas', width: (n + 2 * quiet) * scale, height: (n + 2 * quiet) * scale, role: 'img', 'aria-label': 'QR-Code für ' + text });
    const g = c.getContext('2d');
    g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height);
    g.fillStyle = '#000';
    for (let r = 0; r < n; r++) for (let k = 0; k < n; k++) if (qr.isDark(r, k)) g.fillRect((k + quiet) * scale, (r + quiet) * scale, scale, scale);
    return c;
  }

  async function qrDialog(url, what) {
    let qrcode;
    try { qrcode = await loadQr(); } catch (e) { toast(e.message, true); return; }
    const canvas = qrCanvas(qrcode, url, 480);
    const input = el('input', { readonly: true, value: url, 'aria-label': what });
    const isWrite = what === 'Schreib-Link';
    const name = ((S.board && S.board.board.title) || 'Pinnwand').replace(/[^\p{L}\p{N}]+/gu, '-').replace(/^-|-$/g, '').slice(0, 60) || 'Pinnwand';
    modal('QR-Code · ' + what, [
      el('div', { class: 'qr-box' }, canvas),
      isWrite && el('p', { class: 'note' }, 'Achtung: Mit diesem Code dürfen alle ohne Konto Karten anlegen.'),
      el('div', { class: 'copyrow' }, input,
        iconBtn('copy', what + ' kopieren', { onclick: async () => {
          try { await navigator.clipboard.writeText(url); toast(what + ' kopiert'); } catch { input.select(); }
        } })),
    ], [
      el('div', { class: 'spacer' }),
      el('button', { class: 'btn', onclick: () => canvas.toBlob((blob) => {
        const a = el('a', { href: URL.createObjectURL(blob), download: 'QR-' + name + (isWrite ? '-Schreiben' : '') + '.png' });
        document.body.append(a); a.click(); a.remove();
        setTimeout(() => URL.revokeObjectURL(a.href), 1000);
      }, 'image/png') }, ico('download'), 'Als PNG speichern'),
      el('button', { class: 'btn btn-primary', onclick: closeModal }, 'Fertig'),
    ], null, 'modal-sm');
  }

  /** Kleines Auswahlmenü neben einem Knopf. items: { head } | { sep } | { icon, label, fn } */
  function popMenu(btn, items, label) {
    if (document.querySelector('.pop-menu')) { closeAddMenu(); return; }
    const pick = (fn) => () => { closeAddMenu(); fn(); };
    const menu = el('div', { class: 'pop-menu', role: 'menu', 'aria-label': label }, items.map((it) => it.head
      ? el('div', { class: 'pm-head', role: 'presentation' }, it.head)
      : it.sep ? el('div', { class: 'pm-sep', role: 'separator' })
      : el('button', { type: 'button', role: 'menuitem', class: 'pm-item', onclick: pick(it.fn) }, ico(it.icon), el('span', {}, it.label))));
    document.body.appendChild(menu);
    const r = btn.getBoundingClientRect(), mobile = window.innerWidth < 760;
    let x = mobile ? r.left : r.right + 8, y = mobile ? r.bottom + 6 : r.top;
    x = Math.max(8, Math.min(x, window.innerWidth - menu.offsetWidth - 8));
    y = Math.max(8, Math.min(y, window.innerHeight - menu.offsetHeight - 8));
    menu.style.left = x + 'px'; menu.style.top = y + 'px';
    btn.setAttribute('aria-expanded', 'true');
    const all = () => [...menu.querySelectorAll('.pm-item')];
    all()[0]?.focus();
    const onKey = (e) => {
      const list = all(), i = list.indexOf(document.activeElement);
      if (e.key === 'Escape') { e.preventDefault(); closeAddMenu(); btn.focus(); }
      else if (e.key === 'ArrowDown') { e.preventDefault(); list[(i + 1) % list.length].focus(); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); list[(i - 1 + list.length) % list.length].focus(); }
      else if (e.key === 'Tab') closeAddMenu();
    };
    const onDown = (e) => { if (!menu.contains(e.target) && !btn.contains(e.target)) closeAddMenu(); };
    menu.addEventListener('keydown', onKey);
    const onResize = () => closeAddMenu();
    setTimeout(() => { if (menu.isConnected) document.addEventListener('pointerdown', onDown, true); }, 0);
    window.addEventListener('resize', onResize);
    menu._close = () => {
      document.removeEventListener('pointerdown', onDown, true);
      window.removeEventListener('resize', onResize);
      btn.setAttribute('aria-expanded', 'false');
    };
  }

  window.addEventListener('hashchange', () => closeAddMenu());

  function closeAddMenu() {
    const m = document.querySelector('.pop-menu');
    if (m) { m._close(); m.remove(); }
  }

  /** Strg+K / Suchen: in der Übersicht ins Suchfeld, auf einer Pinnwand die Suchleiste öffnen. */
  function openSearch() {
    if (S.modal) return;
    if (/^#\/[bw]\//.test(location.hash) && S.board) { boardSearchOpen(); return; }
    const f = document.getElementById('home-search');
    if (f) { f.focus(); f.select(); return; }
    if (!S.me.user) return;
    S.focusSearch = true;
    location.hash = '#/';
  }

  document.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === 'k' && !S.modal) {
      e.preventDefault();
      openSearch();
    }
  });

  /** Nur http(s)- und mailto-Links zulassen (Schutz vor javascript:-Links). */
  function safeUrl(url) {
    return /^(https?:|mailto:)/i.test(url) ? url : '#';
  }

  /** Info-Dialog: Name, Version, Lizenz, Links, Autor. */
  function aboutDialog() {
    const a = S.me.about;
    const link = (url, text) => el('a', { href: safeUrl(url), target: '_blank', rel: 'noopener' }, text || url);
    modal('Info', el('div', { class: 'about' },
      el('div', { class: 'about-logo', 'aria-hidden': 'true' }),
      el('h3', {}, a.name),
      el('p', { class: 'about-ver' }, 'Version ' + a.version),
      el('p', {}, `Dieses Projekt wurde unter der ${a.license}-Lizenz auf GitHub veröffentlicht.`),
      el('dl', {},
        el('dt', {}, 'Download'), el('dd', {}, link(a.download)),
        el('dt', {}, 'Weitere Informationen'), el('dd', {}, link(a.website))),
      el('hr'),
      el('p', {}, 'Entwickelt von ' + a.author),
      el('p', {}, 'Herausgegeben von ' + a.publisher),
      el('p', {}, 'Kontakt: ', link('mailto:' + a.contact, a.contact)),
      S.me.legal.length > 0 && el('p', { class: 'about-legal' },
        S.me.legal.map((l, i) => [i ? ' · ' : '', link(l.url, l.label)]))),
      null, null, 'modal-sm');
  }

  /** „Datenschutz“ für Gäste: Hinweise zu Cookies/Speicher + Link zur Datenschutzerklärung. */
  function privacyDialog() {
    const n = S.me.privacyNotes;
    const url = (S.me.legal.find((l) => l.label === 'Datenschutz') || {}).url;
    modal('Datenschutz', [
      el('div', { class: 'privacy-notes' },
        el('p', {}, n.intro),
        el('dl', {}, n.items.map(([t, d]) => [el('dt', {}, t), el('dd', {}, d)])),
        url && el('p', {}, el('a', { class: 'btn', href: safeUrl(url), target: '_blank', rel: 'noopener' }, ico('external'), 'Zur Datenschutzerklärung'))),
    ], null, null, 'modal-sm');
  }

  function route() {
    stopPoll();
    closeModal();
    if (S.me.user && S.me.user.mustChangePassword) return viewForcePassword();
    const h = location.hash;
    const m = /^#\/b\/([a-f0-9]+)(?:\?q=([^&]*))?/.exec(h);
    if (m) {
      if (m[2] != null) { S.bq = decodeURIComponent(m[2]); S.bqIdx = 0; }
      else if (!S.board || S.board.board.slug !== m[1]) S.bq = null;
      S.wt = null;
      return viewBoard(m[1]);
    }
    const w = /^#\/w\/([a-f0-9]{32})$/.exec(h);
    if (w) {
      if (S.wt !== w[1]) S.bq = null;
      S.wt = w[1];
      return viewBoard(null, w[1]);
    }
    if (!S.me.user) return goLogin();
    if (h.startsWith('#/admin')) return viewAdmin(h.split('/')[2] || 'nutzer');
    return viewHome();
  }

  /* ------------------------------------------------------------ Konto & Passwort */

  function passwordFields(needCurrent) {
    const min = S.me.minPasswordLength;
    const cur = needCurrent ? el('input', { type: 'password', autocomplete: 'current-password', required: true }) : null;
    const nw = el('input', { type: 'password', autocomplete: 'new-password', minlength: min, required: true });
    const rep = el('input', { type: 'password', autocomplete: 'new-password', minlength: min, required: true });
    const nodes = [
      cur && el('label', {}, needCurrent === 'start' ? 'Startpasswort' : 'Aktuelles Passwort', cur),
      el('label', {}, 'Neues Passwort', nw, el('span', { class: 'muted small' }, `mind. ${min} Zeichen, kein Datum, nicht dein Name`)),
      el('label', {}, 'Neues Passwort wiederholen', rep),
    ];
    const submit = async () => {
      if (nw.value !== rep.value) { toast('Die neuen Passwörter stimmen nicht überein.', true); rep.focus(); return false; }
      await act(() => api('account_password', { current: cur ? cur.value : '', new: nw.value, repeat: rep.value }));
      return true;
    };
    return { nodes, submit };
  }

  function viewForcePassword() {
    const u = S.me.user;
    const f = passwordFields('start');
    const go = async (e) => {
      e.preventDefault();
      if (!(await f.submit().catch(() => false))) return;
      toast('Passwort gespeichert');
      S.me = await api('me');
      S.csrf = S.me.csrf;
      route();
    };
    render(topbar(), el('main', { class: 'page narrow' },
      el('form', { class: 'panel', onsubmit: go },
        el('h1', {}, 'Eigenes Passwort festlegen'),
        el('p', { class: 'muted' }, `Hallo ${u.firstName || u.name}! Du hast dich mit deinem Startpasswort angemeldet. Bitte wähle jetzt ein eigenes Passwort – erst danach geht es weiter.`),
        f.nodes,
        el('div', { class: 'row end' }, el('button', { class: 'btn btn-primary', type: 'submit' }, 'Passwort speichern')))));
    setTimeout(() => $app.querySelector('input')?.focus(), 0);
  }

  function accountDialog() {
    const u = S.me.user;
    const info = el('dl', { class: 'facts' },
      el('dt', {}, 'Name'), el('dd', {}, u.name),
      el('dt', {}, 'Benutzername'), el('dd', {}, u.login),
      u.email && [el('dt', {}, 'E-Mail'), el('dd', {}, u.email)],
      el('dt', {}, 'Rolle'), el('dd', {}, u.roleName));
    if (!u.hasLocalPassword) {
      const where = u.via === 'm365' ? 'Microsoft 365' : 'deinem E-Mail-Konto der Schule';
      modal('Mein Konto', [info, el('p', { class: 'note' }, `Du meldest dich mit ${where} an. Dein Passwort änderst du dort.`)],
        [el('div', { class: 'spacer' }), el('button', { class: 'btn btn-primary', onclick: closeModal }, 'Schließen')]);
      return;
    }
    const f = passwordFields(true);
    const save = async () => {
      if (await f.submit().catch(() => false)) { closeModal(); toast('Passwort geändert'); }
    };
    modal('Mein Konto', [info, el('div', { class: 'section-title' }, 'Passwort ändern'), f.nodes],
      [el('div', { class: 'spacer' }), el('button', { class: 'btn', onclick: closeModal }, 'Abbrechen'),
       el('button', { class: 'btn btn-primary', onclick: save }, 'Passwort ändern')], save);
  }

  /* ------------------------------------------------------------ Übersicht */

  function tile(b, shared) {
    return el('a', { class: 'tile', href: '#/b/' + b.slug, 'data-slug': b.slug },
      el('div', { class: 'swatch bg-' + b.color }),
      el('div', { class: 'body' },
        el('div', { class: 'title' }, b.title),
        b.description && el('div', { class: 'muted small' }, b.description.length > 90 ? b.description.slice(0, 90) + ' …' : b.description),
        el('div', { class: 'hit-hint', hidden: true }),
        el('div', { class: 'meta' },
          shared && el('span', {}, 'von ' + b.owner),
          !shared && b.cards != null && el('span', {}, b.cards + (b.cards === 1 ? ' Karte' : ' Karten')),
          b.publicMode > 0 && el('span', { class: 'badge badge-amber' }, 'öffentlich'),
          shared && el('span', { class: 'badge' + (b.canWrite ? ' badge-green' : '') }, b.canWrite ? 'schreiben' : 'lesen'))));
  }

  async function viewHome() {
    render(topbar(), el('div', { class: 'loading' }, 'Lädt …'));
    const d = await act(() => api('boards'));
    const u = S.me.user;
    const search = el('input', { type: 'search', id: 'home-search', placeholder: 'Pinnwände und Karten durchsuchen',
      'aria-label': 'Pinnwände und Karten durchsuchen', autocomplete: 'off', value: S.homeQ || '' });
    const status = el('p', { class: 'muted small search-status', 'aria-live': 'polite' });
    const ownGrid = el('div', { class: 'grid' },
      el('button', { class: 'tile tile-new', onclick: newBoardDialog }, ico('plus'), 'Neue Pinnwand'),
      d.own.map((b) => tile(b, false)));
    const sharedGrid = d.shared.length ? el('div', { class: 'grid' }, d.shared.map((b) => tile(b, true))) : null;
    const ownEmpty = el('div', { class: 'empty', hidden: true }, 'Keine Treffer in deinen Pinnwänden.');
    const sharedEmpty = el('div', { class: 'empty', hidden: !!sharedGrid }, sharedGrid ? 'Keine Treffer in den geteilten Pinnwänden.' : 'Noch nichts geteilt.');

    // Filtern: Pinnwände ohne Treffer ausblenden. Treffer = Titel/Beschreibung oder Karteninhalt (Server).
    let timer = null, seq = 0;
    const apply = (hits, q) => {
      const all = [...$app.querySelectorAll('.tile[data-slug]')];
      for (const t of all) {
        const h = hits && hits.get(t.dataset.slug);
        t.hidden = !!hits && !h;
        const hint = t.querySelector('.hit-hint');
        hint.hidden = !h || !h.cards;
        hint.textContent = h && h.cards ? (h.cards === 1 ? '1 Karte' : h.cards + ' Karten') + ' mit „' + q + '“' : '';
        t.setAttribute('href', '#/b/' + t.dataset.slug + (h && h.cards ? '?q=' + encodeURIComponent(q) : ''));
      }
      ownGrid.querySelector('.tile-new').hidden = !!hits;
      const vis = (g) => !!g && [...g.querySelectorAll('.tile[data-slug]')].some((t) => !t.hidden);
      ownEmpty.hidden = !hits || vis(ownGrid);
      if (sharedGrid) sharedEmpty.hidden = !hits || vis(sharedGrid);
      const n = all.filter((t) => !t.hidden).length;
      status.textContent = hits ? (n === 1 ? '1 Pinnwand gefunden' : n + ' Pinnwände gefunden') : '';
    };
    const run = async () => {
      const q = search.value.trim();
      S.homeQ = search.value;
      if (q.length < 2) { apply(null); return; }
      const my = ++seq;
      const r = await act(() => api('boards_search', null, { q }));
      if (my !== seq) return;   // inzwischen weitergetippt
      apply(new Map(r.boards.map((b) => [b.slug, b])), q);
    };
    search.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(run, 250); });
    search.addEventListener('keydown', (e) => { if (e.key === 'Escape' && search.value) { e.stopPropagation(); search.value = ''; run(); } });

    render(topbar(), el('main', { class: 'page' },
      el('div', { class: 'page-head' }, el('h1', {}, 'Pinnwände')),
      el('label', { class: 'searchbox' }, ico('search'), search, el('kbd', {}, 'Strg K')),
      status,
      u.canCreate && [el('h2', {}, 'Meine Pinnwände'), ownGrid, ownEmpty],
      el('h2', {}, 'Mit mir geteilt'),
      sharedGrid, sharedEmpty));
    if (search.value.trim().length >= 2) run();
    if (S.focusSearch) { S.focusSearch = false; search.focus(); }
  }

  const TEMPLATES = {
    empty: [],
    standard: ['Sammeln', 'In Arbeit', 'Erledigt'],
    single: ['Beiträge'],
    week: ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag'],
    groups: ['Gruppe 1', 'Gruppe 2', 'Gruppe 3', 'Gruppe 4'],
    pro: ['Pro', 'Contra', 'Offene Fragen'],
  };

  function newBoardDialog() {
    const title = el('input', { required: true, maxlength: 200, placeholder: 'z. B. Projektwoche 10b' });
    const desc = el('textarea', { maxlength: 2000, placeholder: 'Optional: Arbeitsauftrag, Hinweise …' });
    const tpl = el('select', {},
      el('option', { value: 'standard' }, 'Sammeln · In Arbeit · Erledigt'),
      el('option', { value: 'single' }, 'Eine Spalte (Ideensammlung)'),
      el('option', { value: 'week' }, 'Wochenplan Mo–Fr'),
      el('option', { value: 'groups' }, 'Gruppenarbeit (4 Gruppen)'),
      el('option', { value: 'pro' }, 'Pro / Contra'),
      el('option', { value: 'empty' }, 'Leer (ohne Spalten)'));
    const save = async () => {
      if (!title.value.trim()) return title.focus();
      const r = await act(() => api('board_create', { title: title.value, description: desc.value, columns: TEMPLATES[tpl.value] }));
      closeModal();
      location.hash = '#/b/' + r.slug;
    };
    modal('Neue Pinnwand', [
      el('label', {}, 'Titel', title),
      el('label', {}, 'Beschreibung', desc),
      el('label', {}, 'Vorlage', tpl),
    ], [el('button', { class: 'btn btn-ghost', onclick: importDialog }, ico('upload'), 'Aus Sicherung einlesen …'),
      el('div', { class: 'spacer' }),
      el('button', { class: 'btn', onclick: closeModal }, 'Abbrechen'),
      el('button', { class: 'btn btn-primary', onclick: save }, 'Anlegen')], save);
  }

  /* ------------------------------------------------------------ Pinnwand */

  /** Pinnwand öffnen – über den allgemeinen Link (slug) oder den öffentlichen Schreib-Link (wt). */
  async function viewBoard(slug, wt) {
    S.slug = slug;
    if (!S.board || (wt ? S.board.wt !== wt : S.board.board.slug !== slug)) render(topbar(), el('div', { class: 'loading' }, 'Lädt …'));
    try {
      S.board = await api('board_get', null, wt ? { wt } : { slug });
      S.board.wt = wt || null;
      S.slug = S.board.board.slug;
    } catch (e) {
      if (e.status === 401) return goLogin();
      render(topbar(), el('main', { class: 'page' }, el('h1', {}, 'Nicht verfügbar'),
        el('p', { class: 'alert' }, e.message), S.me.user && el('a', { class: 'btn', href: '#/' }, '← Zur Übersicht')));
      return;
    }
    renderBoard();
    boardSearchApply(true);
    startPoll();
  }

  function accessBadge(d) {
    if (d.access >= 3) return el('span', { class: 'badge badge-green' }, 'Eigentümer');
    if (d.access === 2) return el('span', { class: 'badge badge-green' }, 'Du darfst schreiben');
    return el('span', { class: 'badge' }, 'Nur lesen');
  }

  function renderBoard(focusId) {
    const d = S.board, b = d.board;
    const prev = document.querySelector('.columns');
    const sx = prev ? prev.scrollLeft : 0;
    const head = el('div', { class: 'board-head' },
      el('div', { class: 'titles' },
        el('h1', {}, b.title),
        b.description && el('p', { class: 'desc' }, linkify(b.description))),
      el('div', { class: 'spacer' }),
      el('div', { class: 'board-tools' },
        b.publicMode === 1 && el('span', { class: 'badge badge-amber' }, 'öffentlich lesen'),
        b.writeLink && d.access >= 3 && el('span', { class: 'badge badge-amber' }, 'Schreib-Link aktiv'),
        accessBadge(d),
        d.access < 3 && el('span', { class: 'muted small' }, 'von ' + b.owner),
        iconBtn('search', 'In dieser Pinnwand suchen (Strg+K)', { onclick: boardSearchOpen }),
        d.access >= 3 && iconBtn('share', 'Teilen', { class: 'icon-btn icon-btn-primary', onclick: shareDialog }),
        d.access >= 3 && iconBtn('sliders', 'Einstellungen', { onclick: settingsDialog }),
        iconBtn('download', 'Drucken & Exportieren', { 'aria-haspopup': 'menu', onclick: exportMenu }),
        S.me.user && S.me.user.canCreate && iconBtn('copy', 'Als eigene Pinnwand kopieren', { onclick: copyDialog })));
    const cols = el('div', { class: 'columns' },
      d.columns.map(renderColumn),
      !d.columns.length && !d.intro && el('p', { class: 'empty-cols' }, d.canManageColumns
        ? 'Noch keine Spalten. Lege über „+“ in der Leiste links eine an.' : 'Diese Pinnwand ist noch leer.'));
    render(topbar(), el('div', { class: 'board-page bg-' + b.color }, head, boardSearchBar(), cols, introHint(),
      el('div', { class: 'sr-only', 'aria-live': 'polite', id: 'live' })));
    cols.scrollLeft = sx;
    placeIntro();
    boardSearchApply(false);
    if (focusId) document.querySelector(`.card[data-id="${focusId}"]`)?.focus();
  }

  /* ---------- Hinweis auf „+“ bei neu angelegten Pinnwänden (nur Eigentümer, bis „Verstanden“) ---------- */

  function introHint() {
    const d = S.board;
    if (!d.intro) return null;
    const empty = !d.columns.length;
    return el('div', { class: 'intro-hint', id: 'intro-hint', role: 'note', 'aria-label': 'Hinweis' },
      el('span', { class: 'intro-arrow', 'aria-hidden': 'true' }),
      el('b', {}, empty ? 'Deine Pinnwand ist noch leer' : 'So geht es weiter'),
      el('p', {}, 'Über ', el('span', { class: 'intro-plus', 'aria-label': 'Plus' }, ico('plus')),
        ' ' + (window.matchMedia('(max-width: 760px)').matches ? 'oben' : 'links') + ' in der Leiste legst du neue Spalten und Karten an.'),
      el('p', { class: 'muted small' }, empty
        ? 'Leg zuerst eine Spalte an, z. B. „Ideen“ – danach kommen die Karten hinein.'
        : 'Karten kannst du auch direkt in einer Spalte über „+ Karte“ anlegen.'),
      el('button', { type: 'button', class: 'btn btn-primary btn-sm', onclick: introDone }, 'Verstanden'));
  }

  /** Box neben (Handy: unter) den „+“-Knopf der Leiste setzen, Pfeil zeigt auf ihn. */
  function placeIntro() {
    const box = document.getElementById('intro-hint'), btn = document.querySelector('.side .side-new');
    if (!box) return;
    if (!btn) { box.classList.add('static'); return; }
    const r = btn.getBoundingClientRect(), below = window.matchMedia('(max-width: 760px)').matches;
    box.classList.toggle('below', below);
    let x = below ? r.left - 6 : r.right + 16, y = below ? r.bottom + 14 : r.top - 4;
    x = Math.max(8, Math.min(x, window.innerWidth - box.offsetWidth - 8));
    box.style.left = x + 'px';
    box.style.top = y + 'px';
    box.style.setProperty('--arrow', below ? (r.left + r.width / 2 - x - 9) + 'px' : (r.top + r.height / 2 - y - 9) + 'px');
  }
  window.addEventListener('resize', placeIntro);

  async function introDone() {
    S.board.intro = false;
    document.getElementById('intro-hint')?.remove();
    document.querySelector('.side-new')?.classList.remove('pulse');
    const empty = document.querySelector('.columns');
    if (empty && !S.board.columns.length) renderBoard();
    try { await api('board_intro_done', { slug: S.slug }); } catch { /* nicht schlimm: erscheint beim nächsten Mal noch einmal */ }
  }

  /* ---------- Suche in der Pinnwand: Treffer einrahmen, mit Pfeilen durchgehen ---------- */

  function boardSearchBar() {
    if (S.bq == null) return null;
    const input = el('input', { type: 'search', id: 'board-search', value: S.bq, placeholder: 'In dieser Pinnwand suchen',
      'aria-label': 'In dieser Pinnwand suchen', autocomplete: 'off' });
    input.addEventListener('input', () => { S.bq = input.value; S.bqIdx = 0; boardSearchApply(true); });
    input.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') { e.preventDefault(); boardSearchStep(e.shiftKey ? -1 : 1); }
      if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); boardSearchClose(); }
    });
    return el('div', { class: 'board-search', role: 'search' },
      ico('search'), input,
      el('span', { class: 'bs-count', id: 'bs-count', 'aria-live': 'polite' }),
      iconBtn('up', 'Vorheriger Treffer (Umschalt+Enter)', { onclick: () => boardSearchStep(-1) }),
      iconBtn('down', 'Nächster Treffer (Enter)', { onclick: () => boardSearchStep(1) }),
      iconBtn('x', 'Suche schließen (Esc)', { onclick: boardSearchClose }));
  }

  /** Karten mit Treffer, in Lesereihenfolge (Spalte für Spalte). */
  function boardSearchHits() {
    const q = norm((S.bq || '').trim());
    if (q.length < 2) return [];
    const d = S.board;
    return d.columns.flatMap((col) => d.cards.filter((c) => c.columnId === col.id)).filter((c) =>
      norm([c.title, docText(c.body), c.link, ...c.files.map((f) => f.name)].join(' ')).includes(q)).map((c) => c.id);
  }

  function boardSearchApply(scroll) {
    const count = document.getElementById('bs-count');
    if (!count) return;
    const hits = boardSearchHits();
    if (S.bqIdx >= hits.length) S.bqIdx = 0;
    if (S.bqIdx < 0) S.bqIdx = hits.length - 1;
    for (const n of document.querySelectorAll('.card')) {
      const i = hits.indexOf(+n.dataset.id);
      n.classList.toggle('hit', i >= 0);
      n.classList.toggle('hit-current', i >= 0 && i === S.bqIdx);
    }
    const q = (S.bq || '').trim();
    count.textContent = q.length < 2 ? '' : hits.length ? `Treffer ${S.bqIdx + 1} von ${hits.length}` : 'Keine Treffer';
    const cur = hits.length && document.querySelector(`.card[data-id="${hits[S.bqIdx]}"]`);
    if (cur && scroll) cur.scrollIntoView({ block: 'nearest', inline: 'center', behavior: 'smooth' });
  }

  function boardSearchStep(dir) {
    S.bqIdx = (S.bqIdx || 0) + dir;
    boardSearchApply(true);
  }

  function boardSearchOpen() {
    if (S.bq == null) { S.bq = ''; S.bqIdx = 0; renderBoard(); }
    const f = document.getElementById('board-search');
    if (f) { f.focus(); f.select(); }
  }

  function boardSearchClose() {
    S.bq = null;
    if (location.hash.includes('?q=')) history.replaceState(null, '', '#/b/' + S.slug);
    renderBoard();
  }

  function renderColumn(col) {
    const d = S.board;
    const cards = d.cards.filter((c) => c.columnId === col.id);
    return el('section', { class: 'column', 'aria-label': col.title },
      el('div', { class: 'column-head' },
        el('h2', {}, col.title),
        el('span', { class: 'count' }, cards.length),
        d.canManageColumns && el('button', { class: 'icon-btn', title: 'Spalte bearbeiten', 'aria-label': 'Spalte „' + col.title + '“ bearbeiten', onclick: () => columnDialog(col) }, ico('more'))),
      el('div', { class: 'column-cards', 'data-col': col.id }, cards.map(renderCard)),
      d.canCreateCards && el('button', { class: 'add-card', onclick: () => cardDialog(null, col.id) }, ico('plus'), 'Karte'));
  }

  function fileChip(f, extra) {
    const ext = fileExt(f.name);
    return el('a', { class: 'file', href: f.url + (f.isImage || ext === 'pdf' ? '' : '&dl=1'), target: '_blank', rel: 'noopener', title: f.name + ' · ' + fmtSize(f.size) },
      el('span', { class: 'ext ext-' + (EXT_KIND[ext] || 'other') }, (ext || 'datei').toUpperCase()),
      el('span', { class: 'fname' }, f.name),
      el('span', { class: 'fsize' }, fmtSize(f.size)),
      extra);
  }

  function linkCard(url, m) {
    if (!m) return el('a', { class: 'link', href: url, target: '_blank', rel: 'noopener noreferrer' }, ico('external'), prettyUrl(url));
    const yt = m.video && m.video.provider === 'youtube' && /^[\w-]{11}$/.test(m.video.id) ? m.video.id : null;
    const thumb = m.image && el('div', { class: 'lp-img' + (yt ? ' lp-video' : '') }, el('img', { src: m.image, alt: '', loading: 'lazy' }),
      yt && el('button', { class: 'lp-play', type: 'button', 'aria-label': 'Video abspielen (lädt YouTube)',
        onclick: (e) => {
          e.preventDefault(); e.stopPropagation();
          const box = e.currentTarget.parentNode;
          box.replaceChildren(el('iframe', {
            src: 'https://www.youtube-nocookie.com/embed/' + yt + '?autoplay=1&rel=0', title: m.title || 'Video',
            allow: 'autoplay; encrypted-media; picture-in-picture', allowfullscreen: true, referrerpolicy: 'strict-origin-when-cross-origin',
          }));
        } }, ico('play')));
    return el('div', { class: 'lp' }, thumb,
      el('a', { class: 'lp-text', href: url, target: '_blank', rel: 'noopener noreferrer' },
        m.title && el('b', {}, m.title),
        m.description && el('span', { class: 'lp-desc' }, m.description.length > 140 ? m.description.slice(0, 140) + ' …' : m.description),
        el('span', { class: 'lp-site' }, ico('external'), m.site || prettyUrl(url))),
      yt && thumb && el('span', { class: 'lp-hint' }, 'Video startet erst nach Klick (YouTube)'));
  }

  function renderCard(c) {
    const images = c.files.filter((f) => f.isImage);
    const others = c.files.filter((f) => !f.isImage);
    const node = el('article', { class: 'card c-' + c.color + (c.canEdit ? ' movable' : ''), tabindex: 0, 'data-id': c.id,
        'aria-label': (c.title || 'Karte') + (c.canEdit ? ' – Enter: bearbeiten, Alt+Pfeiltasten: verschieben' : '') },
      c.canEdit && el('div', { class: 'card-tools' },
        el('span', { class: 'grip', title: 'Ziehen zum Verschieben', 'aria-hidden': 'true' }, ico('grip')),
        el('button', { class: 'icon-btn edit', title: 'Bearbeiten', 'aria-label': 'Karte bearbeiten', onclick: () => cardDialog(c) }, ico('pencil'))),
      c.title && el('h3', {}, c.title),
      c.body && renderDoc(c.body),
      images.length > 0 && el('div', { class: 'imgs n' + Math.min(images.length, 3) }, images.map((f) =>
        el('a', { href: f.url, target: '_blank', rel: 'noopener' }, el('img', { class: 'img', src: f.url, alt: f.name, loading: 'lazy' })))),
      others.length > 0 && el('div', { class: 'files' }, others.map((f) => fileChip(f))),
      c.link && linkCard(c.link, c.linkMeta),
      el('div', { class: 'foot' }, el('span', {}, c.author), el('span', {}, fmtDate(c.createdAt))));
    if (c.canEdit) {
      node.addEventListener('pointerdown', (e) => dragStart(e, node, c));
      node.addEventListener('keydown', (e) => {
        if (e.target !== node) return;
        if (e.key === 'Enter') { e.preventDefault(); cardDialog(c); }
        if (e.altKey && ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'].includes(e.key)) { e.preventDefault(); keyMove(c, e.key); }
      });
    }
    return node;
  }

  /* ---------- Verschieben: Zeiger (Maus, Stift, Finger) ---------- */
  // Maus: ganze Karte greifbar. Touch: nur über den Griff ⠿, damit Scrollen weiter funktioniert.

  function dragStart(e, node, c) {
    if (e.button !== 0 || S.drag) return;
    const onGrip = e.target.closest('.grip');
    if (!onGrip && (e.pointerType !== 'mouse' || e.target.closest('a, button, iframe, .lp-play'))) return;
    const r = node.getBoundingClientRect();
    S.drag = { id: c.id, node, startX: e.clientX, startY: e.clientY, dx: e.clientX - r.left, dy: e.clientY - r.top, active: false, pid: e.pointerId };
    if (onGrip) e.preventDefault();
    window.addEventListener('pointermove', dragMove);
    window.addEventListener('pointerup', dragEnd);
    window.addEventListener('pointercancel', dragCancel);
  }

  function dragActivate() {
    const g = S.drag, n = g.node, r = n.getBoundingClientRect();
    g.active = true;
    g.ph = el('div', { class: 'card-placeholder', style: `height:${r.height}px` });
    n.after(g.ph);
    n.classList.add('dragging');
    n.style.width = r.width + 'px';
    document.body.append(n);
    document.body.classList.add('is-dragging');
  }

  function dragMove(e) {
    const g = S.drag;
    if (!g || e.pointerId !== g.pid) return;
    if (!g.active) {
      if (Math.hypot(e.clientX - g.startX, e.clientY - g.startY) < 6) return;
      dragActivate();
    }
    e.preventDefault();
    g.node.style.transform = `translate(${e.clientX - g.dx}px, ${e.clientY - g.dy}px) rotate(1.5deg)`;
    g.x = e.clientX; g.y = e.clientY;
    placePlaceholder();
    if (!g.raf) g.raf = requestAnimationFrame(autoScroll);
  }

  function placePlaceholder() {
    const g = S.drag;
    const under = document.elementFromPoint(g.x, g.y);
    const colEl = under && under.closest('.column');
    if (!colEl) return;
    const list = colEl.querySelector('.column-cards');
    const after = [...list.querySelectorAll('.card')].find((n) => {
      const r = n.getBoundingClientRect();
      return g.y < r.top + r.height / 2;
    });
    if (after) { if (after.previousElementSibling !== g.ph) list.insertBefore(g.ph, after); }
    else if (list.lastElementChild !== g.ph) list.append(g.ph);
  }

  function autoScroll() {
    const g = S.drag;
    if (!g || !g.active) return;
    g.raf = null;
    const cols = document.querySelector('.columns');
    const edge = 60;
    let moved = false;
    if (cols) {
      const r = cols.getBoundingClientRect();
      if (g.x < r.left + edge) { cols.scrollLeft -= 14; moved = true; }
      else if (g.x > r.right - edge) { cols.scrollLeft += 14; moved = true; }
    }
    const list = g.ph && g.ph.parentNode;
    if (list) {
      const r = list.getBoundingClientRect();
      if (g.y < r.top + edge && list.scrollTop > 0) { list.scrollTop -= 12; moved = true; }
      else if (g.y > r.bottom - edge && list.scrollTop + list.clientHeight < list.scrollHeight) { list.scrollTop += 12; moved = true; }
    }
    if (g.y < edge) { window.scrollBy(0, -12); moved = true; }
    else if (g.y > innerHeight - edge) { window.scrollBy(0, 12); moved = true; }
    if (moved) { placePlaceholder(); g.raf = requestAnimationFrame(autoScroll); }
  }

  function dragCleanup() {
    window.removeEventListener('pointermove', dragMove);
    window.removeEventListener('pointerup', dragEnd);
    window.removeEventListener('pointercancel', dragCancel);
    document.body.classList.remove('is-dragging');
    const g = S.drag;
    S.drag = null;
    if (g && g.raf) cancelAnimationFrame(g.raf);
    if (g && g.active) g.node.remove();
    return g;
  }

  function dragCancel() {
    const g = dragCleanup();
    if (g && g.active) renderBoard();
  }

  async function dragEnd(e) {
    const g = dragCleanup();
    if (!g || !g.active) return;
    // Klick nach dem Ziehen nicht als „bearbeiten“ werten
    const kill = (ev) => { ev.stopPropagation(); ev.preventDefault(); };
    window.addEventListener('click', kill, true);
    setTimeout(() => window.removeEventListener('click', kill, true), 60);
    const list = g.ph.parentNode;
    const colId = +list.dataset.col;
    const order = [...list.children].map((n) => (n === g.ph ? g.id : n.dataset.id ? +n.dataset.id : null)).filter((x) => x !== null);
    const card = S.board.cards.find((c) => c.id === g.id);
    const same = card.columnId === colId && sameOrder(colId, order);
    applyLocalMove(g.id, colId, order);
    renderBoard();
    if (same) return;
    try {
      await act(() => api('card_move', { slug: S.slug, id: g.id, columnId: colId, order }));
      announce('Karte verschoben');
    } finally { reloadBoard(); }
  }

  function sameOrder(colId, order) {
    const cur = S.board.cards.filter((c) => c.columnId === colId).map((c) => c.id);
    return cur.length === order.length && cur.every((id, i) => id === order[i]);
  }

  /** Karte lokal einsortieren, damit die Ansicht sofort stimmt. */
  function applyLocalMove(id, colId, order) {
    const cards = S.board.cards;
    const card = cards.find((c) => c.id === id);
    card.columnId = colId;
    const rest = cards.filter((c) => c.columnId !== colId);
    const inCol = order.map((x) => cards.find((c) => c.id === x)).filter(Boolean);
    S.board.cards = rest.concat(inCol);
  }

  function announce(msg) {
    const live = document.getElementById('live');
    if (live) live.textContent = msg;
  }

  /* ---------- Verschieben per Tastatur (Alt + Pfeil) ---------- */

  async function keyMove(c, key) {
    const d = S.board;
    const colIdx = d.columns.findIndex((x) => x.id === c.columnId);
    let colId = c.columnId;
    let ids = d.cards.filter((x) => x.columnId === colId).map((x) => x.id);
    let i = ids.indexOf(c.id);
    if (key === 'ArrowUp' || key === 'ArrowDown') {
      const j = i + (key === 'ArrowUp' ? -1 : 1);
      if (j < 0 || j >= ids.length) return;
      [ids[i], ids[j]] = [ids[j], ids[i]];
    } else {
      const k = colIdx + (key === 'ArrowLeft' ? -1 : 1);
      if (k < 0 || k >= d.columns.length) return;
      colId = d.columns[k].id;
      ids = d.cards.filter((x) => x.columnId === colId).map((x) => x.id);
      ids.splice(Math.min(i, ids.length), 0, c.id);
    }
    await moveCard(c.id, colId, ids, true);
  }

  async function moveCard(id, colId, order, focus) {
    applyLocalMove(id, colId, order);
    renderBoard(focus ? id : null);
    const col = S.board.columns.find((x) => x.id === colId);
    announce(`Karte in „${col.title}“, Position ${order.indexOf(id) + 1} von ${order.length}`);
    try {
      await act(() => api('card_move', { slug: S.slug, id, columnId: colId, order }));
    } finally {
      await reloadBoard();
      if (focus) document.querySelector(`.card[data-id="${id}"]`)?.focus();
    }
  }

  async function reloadBoard() {
    if (!S.slug) return;
    try {
      const wt = S.board && S.board.wt;
      S.board = await api('board_get', null, { slug: S.slug });
      S.board.wt = wt;
      if (!S.modal && !S.drag) renderBoard();
    } catch (e) { toast(e.message, true); }
  }

  function startPoll() {
    stopPoll();
    S.poll = setInterval(async () => {
      if (document.hidden || S.modal || S.drag || !S.board) return;
      try {
        const v = await api('board_version', null, { slug: S.slug });
        if (v.version !== S.board.board.version) reloadBoard();
      } catch { /* still */ }
    }, 6000);
  }
  function stopPoll() { if (S.poll) clearInterval(S.poll); S.poll = null; }

  /* ------------------------------------------------------------ Dialoge */

  function modal(title, body, foot, onEnter, cls) {
    closeModal();
    const back = el('div', { class: 'modal-back' });
    back.addEventListener('mousedown', (e) => { if (e.target === back) closeModal(); });
    const box = el('div', { class: 'modal' + (cls ? ' ' + cls : ''), role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
      el('div', { class: 'modal-head' },
        el('h2', {}, title),
        iconBtn('x', 'Schließen', { onclick: closeModal })),
      el('div', { class: 'modal-body' }, body),
      foot && el('div', { class: 'modal-foot' }, foot));
    box.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' && onEnter && e.target.tagName === 'INPUT' && e.target.type !== 'file' && !e.target.closest('.rte')) { e.preventDefault(); onEnter(); }
    });
    back.append(box);
    document.body.append(back);
    S.modal = back;
    S.lastFocus = document.activeElement;
    setTimeout(() => (box.querySelector('.modal-body input:not([type=hidden]):not([type=file]), .modal-body textarea') || box.querySelector('button')).focus(), 0);
    return box;
  }

  function closeModal() {
    if (!S.modal) return;
    if (S.modalCleanup) { S.modalCleanup(); S.modalCleanup = null; }
    S.modal.remove();
    S.modal = null;
    if (S.lastFocus && document.contains(S.lastFocus)) S.lastFocus.focus();
    if (S.pendingReload) { S.pendingReload = false; reloadBoard(); }
  }

  document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape' || !S.modal) return;
    if (e.target.closest && e.target.closest('.rte-link')) return;
    closeModal();
  });

  function swatches(list, current, prefix) {
    let value = current;
    const wrap = el('div', { class: 'swatches', role: 'group' });
    for (const c of list) {
      const b = el('button', { type: 'button', class: prefix + c, title: c, 'aria-label': 'Farbe ' + c, 'aria-pressed': String(c === current) });
      b.addEventListener('click', () => {
        value = c;
        wrap.querySelectorAll('button').forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
      });
      wrap.append(b);
    }
    return { node: wrap, get value() { return value; } };
  }

  /* ---------- Karte anlegen / bearbeiten ---------- */

  let editorMod = null;
  function loadEditor() {
    if (!editorMod) editorMod = import('./editor.js').catch((e) => { editorMod = null; throw e; });
    return editorMod;
  }

  function niceName(f) {
    // Aus der Zwischenablage kommen Bilder als „image.png“ – sprechender Name mit Zeitstempel
    if (/^image\.(png|jpe?g|gif|webp)$/i.test(f.name) || !f.name) {
      const d = new Date(), p = (n) => String(n).padStart(2, '0');
      const ext = (f.type.split('/')[1] || 'png').replace('jpeg', 'jpg');
      return new File([f], `Bild-${d.getFullYear()}${p(d.getMonth() + 1)}${p(d.getDate())}-${p(d.getHours())}${p(d.getMinutes())}${p(d.getSeconds())}.${ext}`, { type: f.type });
    }
    return f;
  }

  function cardDialog(card, columnId) {
    const d = S.board;
    const isNew = !card;
    // Gäste (öffentlicher Schreib-Link): Anhänge nur, wenn erlaubt – dann nur Bilder, kleinere Grenzen
    const guest = !S.me.user;
    const canUpload = !guest || d.board.guestUploads;
    const maxMb = guest ? S.me.guestMaxMb : S.me.maxUploadMb;
    const maxFiles = guest ? S.me.guestMaxFiles : 20;
    const allowedExt = guest ? ['jpg', 'jpeg', 'png', 'gif', 'webp'] : S.me.uploadExt;
    const maxB = maxMb * 1024 * 1024;
    const title = el('input', { maxlength: 200, value: card ? card.title : '', placeholder: 'Überschrift (optional)' });
    const link = el('input', { type: 'url', class: 'card-link', maxlength: 1000, value: card ? card.link : '', placeholder: 'https://… (Webseite, Video, Dokument)' });
    const color = swatches(S.me.cardColors, card ? card.color : 'white', 'c-');
    const author = isNew && guest ? el('input', { maxlength: 40, placeholder: 'Dein Name (freiwillig)', value: sessionStorage.getItem('kw_guest_name') || '' }) : null;

    // --- Editor (Tiptap, nachgeladen; Fallback: Textfeld) ---
    const edHost = el('div', { class: 'rte rte-loading' }, el('div', { class: 'muted small' }, 'Editor lädt …'));
    let editor = null, fallback = null;
    loadEditor().then((m) => {
      if (!S.modal) return;
      edHost.replaceChildren();
      edHost.classList.remove('rte-loading');
      editor = m.createEditor(edHost, { content: card && card.body, placeholder: 'Text, Gedanken, Antwort …', onFiles: addFiles });
    }).catch(() => {
      fallback = el('textarea', { maxlength: 10000, placeholder: 'Text …' });
      edHost.replaceChildren(fallback);
      edHost.classList.remove('rte-loading');
    });

    // --- Anhänge ---
    let existing = card ? card.files.slice() : [];
    const removed = [];
    const pending = []; // { file, url, node, bar }
    const fileIn = el('input', { type: 'file', multiple: true, class: 'sr-only', id: 'kw-file' });
    const list = el('div', { class: 'att-list' });
    const zone = el('div', { class: 'dropzone', tabindex: 0, role: 'button', 'aria-label': 'Dateien auswählen oder hierher ziehen' },
      el('b', {}, guest ? 'Bilder hierher ziehen' : 'Dateien hierher ziehen'),
      el('span', {}, 'oder ', el('label', { for: 'kw-file', class: 'linklike' }, 'auswählen'), ' – Bilder auch mit ', el('kbd', {}, 'Strg'), '+', el('kbd', {}, 'V'), ' einfügen'),
      el('span', { class: 'muted small' }, guest
        ? `JPG, PNG, GIF, WebP · max. ${maxMb} MB je Bild, höchstens ${maxFiles} Bilder`
        : `Bilder, PDF, Word, Excel, PowerPoint, ZIP … · max. ${maxMb} MB je Datei`),
      fileIn);
    zone.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); fileIn.click(); } });
    zone.addEventListener('click', (e) => { if (e.target === zone) fileIn.click(); });
    fileIn.addEventListener('change', () => { addFiles([...fileIn.files]); fileIn.value = ''; });

    function drawFiles() {
      list.replaceChildren(
        ...existing.map((f) => el('div', { class: 'att' },
          f.isImage ? el('img', { src: f.url, alt: '' }) : el('span', { class: 'ext ext-' + (EXT_KIND[fileExt(f.name)] || 'other') }, (fileExt(f.name) || '?').toUpperCase()),
          el('span', { class: 'fname', title: f.name }, f.name), el('span', { class: 'fsize' }, fmtSize(f.size)),
          el('button', { type: 'button', class: 'icon-btn', 'aria-label': f.name + ' entfernen', title: 'Entfernen',
            onclick: () => { removed.push(f.id); existing = existing.filter((x) => x !== f); drawFiles(); } }, ico('x')))),
        ...pending.map((p) => p.node));
    }

    function addFiles(files) {
      if (!canUpload) { toast('Auf dieser Pinnwand können Gäste keine Bilder anhängen', true); return; }
      const allowed = allowedExt;
      for (let f of files) {
        f = niceName(f);
        const ext = fileExt(f.name);
        if (!allowed.includes(ext)) { toast(`„${f.name}“: Dateityp .${ext || '?'} ist nicht erlaubt`, true); continue; }
        if (f.size > maxB) { toast(`„${f.name}“ ist größer als ${maxMb} MB`, true); continue; }
        if (existing.length + pending.length >= maxFiles) { toast(`Höchstens ${maxFiles} Dateien pro Karte`, true); break; }
        const p = { file: f, url: f.type.startsWith('image/') ? URL.createObjectURL(f) : null };
        p.bar = el('span', { class: 'bar' });
        p.node = el('div', { class: 'att new' },
          p.url ? el('img', { src: p.url, alt: '' }) : el('span', { class: 'ext ext-' + (EXT_KIND[ext] || 'other') }, ext.toUpperCase()),
          el('span', { class: 'fname', title: f.name }, f.name), el('span', { class: 'fsize' }, fmtSize(f.size)),
          el('span', { class: 'progress' }, p.bar),
          el('button', { type: 'button', class: 'icon-btn', 'aria-label': f.name + ' entfernen', title: 'Entfernen',
            onclick: () => { pending.splice(pending.indexOf(p), 1); if (p.url) URL.revokeObjectURL(p.url); drawFiles(); } }, ico('x')));
        pending.push(p);
      }
      drawFiles();
    }
    drawFiles();

    // Ziehen & Einfügen irgendwo im Dialog
    const onDrag = (e) => { if ([...(e.dataTransfer?.types || [])].includes('Files')) { e.preventDefault(); zone.classList.add('over'); } };
    const onDragLeave = (e) => { if (!e.relatedTarget || !box.contains(e.relatedTarget)) zone.classList.remove('over'); };
    const onDrop = (e) => {
      if (!e.dataTransfer?.files?.length) return;
      e.preventDefault();
      zone.classList.remove('over');
      if (!e.target.closest('.rte')) addFiles([...e.dataTransfer.files]);
    };
    const onPaste = (e) => {
      if (e.target.closest && e.target.closest('.rte')) return; // der Editor kümmert sich selbst
      const files = [...(e.clipboardData?.files || [])];
      if (files.length) { e.preventDefault(); addFiles(files); return; }
      const text = (e.clipboardData?.getData('text') || '').trim();
      if (/^https?:\/\/\S+$/.test(text) && !link.value && e.target.tagName !== 'INPUT' && e.target.tagName !== 'TEXTAREA') {
        e.preventDefault(); link.value = text; fetchPreview();
      }
    };

    // --- Link-Vorschau ---
    const lpBox = el('div', { class: 'lp-preview' });
    let lpFor = '';
    async function fetchPreview() {
      const v = link.value.trim();
      if (!v || v === lpFor) { if (!v) { lpBox.replaceChildren(); lpFor = ''; } return; }
      lpFor = v;
      lpBox.replaceChildren(el('span', { class: 'muted small' }, 'Vorschau wird geladen …'));
      try {
        const r = await api('link_preview', { slug: S.slug, url: v });
        if (lpFor !== v) return;
        lpBox.replaceChildren(r.preview ? linkCard(/^https?:/i.test(v) ? v : 'https://' + v, r.preview) : el('span', { class: 'muted small' }, 'Keine Vorschau verfügbar – der Link wird trotzdem gespeichert.'));
      } catch (e) { lpBox.replaceChildren(el('span', { class: 'muted small' }, e.message)); }
    }
    link.addEventListener('blur', fetchPreview);
    link.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); fetchPreview(); } });
    if (card && card.link) lpBox.replaceChildren(linkCard(card.link, card.linkMeta)), lpFor = card.link;

    // --- Spalte & Position ---
    let colSel = null, posSel = null;
    if (!isNew) {
      colSel = el('select', { 'aria-label': 'Spalte' }, d.columns.map((c) => el('option', { value: c.id, selected: c.id === card.columnId }, c.title)));
      posSel = el('select', { 'aria-label': 'Position' });
      const fillPos = () => {
        const target = +colSel.value;
        const ids = d.cards.filter((c) => c.columnId === target && c.id !== card.id).map((c) => c.id);
        const curIdx = target === card.columnId ? d.cards.filter((c) => c.columnId === target).findIndex((c) => c.id === card.id) : ids.length;
        posSel.replaceChildren(...Array.from({ length: ids.length + 1 }, (_, i) =>
          el('option', { value: i, selected: i === curIdx }, i === 0 ? '1 (ganz oben)' : i === ids.length ? (i + 1) + ' (ganz unten)' : String(i + 1))));
      };
      colSel.addEventListener('change', fillPos);
      fillPos();
    }

    const status = el('span', { class: 'muted small' });
    const saveBtn = el('button', { class: 'btn btn-primary', onclick: () => save() }, isNew ? 'Hinzufügen' : 'Speichern');

    const save = async () => {
      if (saveBtn.disabled) return;
      const body = editor ? (editor.isEmpty() ? null : editor.getJSON()) : (fallback && fallback.value.trim() ? fallback.value : null);
      if (isNew && !title.value.trim() && !body && !link.value.trim() && !pending.length) { toast('Die Karte ist noch leer', true); return; }
      const payload = { slug: S.slug, title: title.value, body, link: link.value.trim(), color: color.value };
      saveBtn.disabled = true;
      try {
        let id;
        if (isNew) {
          if (author) sessionStorage.setItem('kw_guest_name', author.value.trim());
          status.textContent = 'Speichert …';
          id = (await act(() => api('card_create', { ...payload, columnId, authorName: author ? author.value : '', withFiles: pending.length > 0 }))).id;
        } else {
          id = card.id;
          status.textContent = 'Speichert …';
          await act(() => api('card_update', { ...payload, id }));
          for (const fid of removed) await act(() => api('card_file_delete', { slug: S.slug, cardId: id, id: fid }));
          const target = +colSel.value, pos = +posSel.value;
          const ids = d.cards.filter((c) => c.columnId === target && c.id !== id).map((c) => c.id);
          ids.splice(pos, 0, id);
          const cur = d.cards.filter((c) => c.columnId === card.columnId).map((c) => c.id);
          if (target !== card.columnId || cur.join() !== ids.join()) {
            await act(() => api('card_move', { slug: S.slug, id, columnId: target, order: ids }));
          }
        }
        S.pendingReload = true;
        let failed = 0;
        for (const [i, p] of pending.slice().entries()) {
          status.textContent = `Lädt Datei ${i + 1} von ${pending.length} hoch …`;
          p.node.classList.add('uploading');
          try {
            await uploadFile(id, p.file, (x) => { p.bar.style.width = Math.round(x * 100) + '%'; });
            p.node.classList.add('done');
          } catch (e) {
            failed++;
            p.node.classList.add('failed');
            toast(`„${p.file.name}“: ${e.message}`, true);
          }
        }
        if (failed) { status.textContent = `${failed} Datei(en) nicht hochgeladen.`; saveBtn.disabled = false; return; }
        closeModal();
        if (isNew) toast('Karte hinzugefügt');
      } catch (e) {
        status.textContent = '';
        saveBtn.disabled = false;
      }
    };
    const del = async () => {
      if (!confirm('Karte mit allen Anhängen wirklich löschen?')) return;
      await act(() => api('card_delete', { slug: S.slug, id: card.id }));
      S.pendingReload = true;
      closeModal();
    };

    const inCol = isNew && S.board.columns.find((c) => c.id === columnId);
    const box = modal(isNew ? 'Neue Karte' + (inCol ? ' in „' + inCol.title + '“' : '') : 'Karte bearbeiten', [
      el('label', {}, 'Titel', title),
      el('div', { class: 'field' }, el('span', { class: 'lbl' }, 'Inhalt'), edHost),
      canUpload && el('div', { class: 'field' }, el('span', { class: 'lbl' }, guest ? 'Bilder' : 'Anhänge'), zone, list),
      el('label', {}, 'Link', link),
      lpBox,
      el('div', { class: 'row wrap' },
        el('div', { class: 'field' }, el('span', { class: 'lbl' }, 'Farbe'), color.node),
        colSel && el('label', {}, 'Spalte', colSel),
        posSel && el('label', {}, 'Position', posSel)),
      author && el('label', {}, 'Name', author),
    ], [
      !isNew && el('button', { class: 'btn btn-danger', onclick: del }, 'Löschen'),
      status,
      el('div', { class: 'spacer' }),
      el('span', { class: 'muted small hide-sm' }, 'Strg+Enter speichert'),
      el('button', { class: 'btn', onclick: closeModal }, 'Abbrechen'),
      saveBtn,
    ], null, 'modal-wide');
    box.addEventListener('dragover', onDrag);
    box.addEventListener('dragenter', onDrag);
    box.addEventListener('dragleave', onDragLeave);
    box.addEventListener('drop', onDrop);
    box.addEventListener('paste', onPaste);
    box.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); save(); }
      else if (e.key === 'Enter' && e.target === title) { e.preventDefault(); editor ? editor.focus() : fallback?.focus(); }
    });
    // Strg+V auch dann, wenn gerade nichts im Dialog fokussiert ist
    const docPaste = (e) => { if (S.modal && !box.contains(e.target)) onPaste(e); };
    document.addEventListener('paste', docPaste);
    S.modalCleanup = () => {
      document.removeEventListener('paste', docPaste);
      pending.forEach((p) => p.url && URL.revokeObjectURL(p.url));
      editor && editor.destroy();
    };
  }

  /* ---------- Spalten & Pinnwand ---------- */

  function addColumnDialog() {
    const title = el('input', { maxlength: 200, placeholder: 'Spaltenname' });
    const save = async () => {
      if (!title.value.trim()) return title.focus();
      await act(() => api('column_create', { slug: S.slug, title: title.value }));
      S.pendingReload = true;
      closeModal();
    };
    modal('Neue Spalte', [el('label', {}, 'Name', title)],
      [el('div', { class: 'spacer' }), el('button', { class: 'btn', onclick: closeModal }, 'Abbrechen'),
       el('button', { class: 'btn btn-primary', onclick: save }, 'Anlegen')], save);
  }

  function columnDialog(col) {
    const d = S.board;
    const title = el('input', { maxlength: 200, value: col.title });
    const idx = d.columns.findIndex((c) => c.id === col.id);
    const move = async (dir) => {
      const ids = d.columns.map((c) => c.id);
      const j = idx + dir;
      if (j < 0 || j >= ids.length) return;
      [ids[idx], ids[j]] = [ids[j], ids[idx]];
      await act(() => api('column_order', { slug: S.slug, order: ids }));
      S.pendingReload = true;
      closeModal();
    };
    const save = async () => {
      if (!title.value.trim()) return title.focus();
      await act(() => api('column_update', { slug: S.slug, id: col.id, title: title.value }));
      S.pendingReload = true;
      closeModal();
    };
    const del = async () => {
      const n = d.cards.filter((c) => c.columnId === col.id).length;
      if (!confirm(n ? `Spalte mit ${n} Karte(n) und allen Anhängen wirklich löschen?` : 'Spalte löschen?')) return;
      await act(() => api('column_delete', { slug: S.slug, id: col.id }));
      S.pendingReload = true;
      closeModal();
    };
    modal('Spalte bearbeiten', [
      el('label', {}, 'Name', title),
      el('div', { class: 'row' },
        el('button', { class: 'btn', disabled: idx === 0, onclick: () => move(-1) }, '← nach links'),
        el('button', { class: 'btn', disabled: idx === d.columns.length - 1, onclick: () => move(1) }, 'nach rechts →')),
    ], [
      el('button', { class: 'btn btn-danger', onclick: del }, 'Löschen'),
      el('div', { class: 'spacer' }),
      el('button', { class: 'btn', onclick: closeModal }, 'Abbrechen'),
      el('button', { class: 'btn btn-primary', onclick: save }, 'Speichern'),
    ], save);
  }

  function boardPayload(patch) {
    const b = S.board.board;
    return Object.assign({
      slug: S.slug, title: b.title, description: b.description, color: b.color,
      ownCardsOnly: b.ownCardsOnly, writersManageColumns: b.writersManageColumns,
    }, patch);
  }

  function settingsDialog() {
    const b = S.board.board;
    const title = el('input', { maxlength: 200, value: b.title });
    const desc = el('textarea', { maxlength: 2000, value: b.description });
    const color = swatches(S.me.boardColors, b.color, 'bg-');
    const own = el('input', { type: 'checkbox', checked: b.ownCardsOnly });
    const cols = el('input', { type: 'checkbox', checked: b.writersManageColumns });
    const save = async () => {
      if (!title.value.trim()) return title.focus();
      await act(() => api('board_update', boardPayload({
        title: title.value, description: desc.value, color: color.value,
        ownCardsOnly: own.checked, writersManageColumns: cols.checked,
      })));
      S.pendingReload = true;
      closeModal();
      toast('Gespeichert');
    };
    const del = async () => {
      if (!confirm(`„${b.title}“ mit allen Karten und Dateien endgültig löschen?`)) return;
      await act(() => api('board_delete', { slug: S.slug }));
      closeModal();
      S.board = null;
      location.hash = '#/';
    };
    modal('Einstellungen', [
      el('label', {}, 'Titel', title),
      el('label', {}, 'Beschreibung / Arbeitsauftrag', desc),
      el('div', { class: 'field' }, el('span', { class: 'lbl' }, 'Hintergrund'), color.node),
      el('div', { class: 'section-title' }, 'Wer schreiben darf …'),
      el('label', { class: 'check' }, own, el('span', {}, '… bearbeitet und verschiebt nur eigene Karten', el('br'),
        el('span', { class: 'muted small' }, 'Empfohlen für Klassen: Niemand kann fremde Beiträge ändern.'))),
      el('label', { class: 'check' }, cols, el('span', {}, '… darf Spalten anlegen, umbenennen und löschen')),
    ], [
      el('button', { class: 'btn btn-danger', onclick: del }, 'Pinnwand löschen'),
      el('div', { class: 'spacer' }),
      el('button', { class: 'btn', onclick: closeModal }, 'Abbrechen'),
      el('button', { class: 'btn btn-primary', onclick: save }, 'Speichern'),
    ], save);
  }

  /* ---------- Kopieren, Drucken, Exportieren ---------- */

  /** Auswahl als Radioknöpfe untereinander: opts = [[Wert, Beschriftung, Erklärung, gesperrt?], …] */
  function radioGroup(name, opts, current) {
    const inputs = [];
    const node = el('div', { class: 'radio-stack', role: 'radiogroup' }, opts.map(([v, label, sub, disabled]) => {
      const r = el('input', { type: 'radio', name, value: v, checked: v === current, disabled: !!disabled });
      inputs.push(r);
      return el('label', { class: 'check' + (disabled ? ' is-disabled' : '') }, r,
        el('span', {}, label, sub && [el('br'), el('span', { class: 'muted small' }, sub)]));
    }));
    return { node, get value() { const r = inputs.find((x) => x.checked); return r ? r.value : current; } };
  }

  /** Kopieren: „nur Struktur“ für alle mit Lesezugriff, „alles“ nur mit Schreibrecht. */
  function copyDialog() {
    const d = S.board, b = d.board;
    const mayAll = d.access >= 2;
    const title = el('input', { maxlength: 200, value: ('Kopie von ' + b.title).slice(0, 200) });
    const mode = radioGroup('kw-copy', [
      ['structure', 'Nur Struktur', 'Spalten und die Karten von ' + (d.access >= 3 ? 'dir als Eigentümer' : b.owner) + ' – ohne die Karten anderer.'],
      ['all', 'Alles', mayAll ? 'Alle Karten mit Anhängen; die Verfasser bleiben erhalten.' : 'Nur für den Eigentümer und Personen mit Schreibrecht.', !mayAll],
    ], 'structure');
    const save = async () => {
      const r = await act(() => api('board_duplicate', { slug: S.slug, mode: mode.value, title: title.value }));
      closeModal();
      toast('Kopie angelegt');
      location.hash = '#/b/' + r.slug;
    };
    modal('Pinnwand kopieren', [
      el('label', {}, 'Titel der Kopie', title),
      mode.node,
      el('p', { class: 'muted small' }, 'Freigaben und Links werden nicht übernommen – die Kopie gehört nur dir.'),
    ], [el('div', { class: 'spacer' }),
      el('button', { class: 'btn', onclick: closeModal }, 'Abbrechen'),
      el('button', { class: 'btn btn-primary', onclick: save }, ico('copy'), 'Kopieren')], save);
  }

  /** Sicherung (ZIP) als neue Pinnwand einlesen. */
  function importDialog() {
    const file = el('input', { type: 'file', accept: '.zip,application/zip' });
    const title = el('input', { maxlength: 200, placeholder: 'leer = Titel aus der Sicherung' });
    const mode = radioGroup('kw-import', [
      ['structure', 'Nur Struktur', 'Spalten und die Karten des damaligen Eigentümers – gut als Vorlage, z. B. fürs neue Schuljahr.'],
      ['all', 'Alles', 'Alle Karten mit Anhängen; die Verfasser bleiben als Name erhalten.'],
    ], 'structure');
    const bar = el('progress', { max: 1, value: 0, hidden: true, class: 'import-progress' });
    const go = el('button', { class: 'btn btn-primary' }, ico('upload'), 'Einlesen');
    const save = () => {
      const f = file.files[0];
      if (!f) { toast('Bitte eine Sicherungsdatei (ZIP) wählen', true); return; }
      const fd = new FormData();
      fd.append('file', f, f.name);
      fd.append('mode', mode.value);
      fd.append('title', title.value);
      go.disabled = true;
      bar.hidden = false;
      const x = new XMLHttpRequest();
      x.open('POST', 'api/boards.php?action=board_import');
      x.setRequestHeader('X-CSRF-Token', S.csrf);
      x.upload.onprogress = (e) => { if (e.lengthComputable) bar.value = e.loaded / e.total; };
      x.onload = () => {
        let j;
        try { j = JSON.parse(x.responseText); } catch { j = { error: 'Serverfehler (' + x.status + ')' }; }
        go.disabled = false;
        bar.hidden = true;
        if (x.status < 200 || x.status >= 300) { toast(j.error || 'Einlesen fehlgeschlagen', true); return; }
        closeModal();
        const msg = 'Eingelesen: ' + j.cards + (j.cards === 1 ? ' Karte' : ' Karten') + ', ' + j.files + (j.files === 1 ? ' Datei' : ' Dateien');
        toast(j.skipped.length ? msg + ' – übersprungen (Dateityp/Größe): ' + j.skipped.slice(0, 5).join(', ') + (j.skipped.length > 5 ? ' …' : '') : msg, j.skipped.length > 0);
        location.hash = '#/b/' + j.slug;
      };
      x.onerror = () => { go.disabled = false; bar.hidden = true; toast('Netzwerkfehler beim Hochladen', true); };
      x.send(fd);
    };
    go.addEventListener('click', save);
    modal('Pinnwand aus Sicherung einlesen', [
      el('label', {}, 'Sicherungsdatei (ZIP aus „Exportieren → Sicherung“)', file),
      el('label', {}, 'Titel', title),
      mode.node,
      bar,
      el('p', { class: 'muted small' }, 'Es entsteht immer eine neue Pinnwand, die dir gehört. Freigaben und Links werden nicht übernommen.'),
    ], [el('div', { class: 'spacer' }), el('button', { class: 'btn', onclick: closeModal }, 'Abbrechen'), go]);
  }

  /** Datei über einen Link herunterladen (der Server schickt sie als Anhang). */
  function download(url) {
    const a = el('a', { href: url, download: '', hidden: true });
    document.body.append(a);
    a.click();
    a.remove();
  }

  /** Export-Menü: CSV für alle; Anhänge-ZIP und Sicherung nur angemeldet mit Schreibrecht. */
  function exportMenu(e) {
    const d = S.board;
    const url = (type) => 'export.php?' + new URLSearchParams({ slug: S.slug, type });
    const items = [{ icon: 'printer', label: 'Drucken / PDF …', fn: printDialog },
      { icon: 'download', label: 'Tabelle (CSV, für Excel)', fn: () => download(url('csv')) }];
    if (S.me.user && d.access >= 2) {
      if (d.cards.some((c) => c.files.length)) items.push({ icon: 'download', label: 'Alle Anhänge (ZIP)', fn: () => download(url('files')) });
      items.push({ sep: true }, { icon: 'download', label: 'Sicherung (zum Wiedereinlesen)', fn: () => download(url('backup')) });
    }
    popMenu(e.currentTarget, items, 'Exportieren');
  }

  /* Drucken: eigene Druckansicht (#print-root), die nur beim Drucken sichtbar ist. */
  const PRINT_KEY = 'kw_print';

  function printDialog() {
    const d = S.board;
    let p = {};
    try { p = JSON.parse(localStorage.getItem(PRINT_KEY)) || {}; } catch { /* egal */ }
    const cols = d.columns.map((c) => ({ c, box: el('input', { type: 'checkbox', checked: true }) }));
    const content = radioGroup('kw-pr-content', [
      ['titles', 'Nur Kartentitel', 'Kompakte Liste – ohne Titel steht der Textanfang.'],
      ['text', 'Titel und Text', 'Mit Link-Adressen, ohne Bilder und Anhänge.'],
      ['all', 'Alles', 'Zusätzlich Bilder, Link-Vorschau und die Namen der Anhänge.'],
    ], p.content || 'text');
    const layout = radioGroup('kw-pr-layout', [
      ['list', 'Spalten untereinander', 'Liest sich wie ein Dokument (Hochformat).'],
      ['grid', 'Spalten nebeneinander', 'Wie auf dem Bildschirm (Querformat) – bei vielen Spalten eng.'],
    ], p.layout || 'list');
    const author = el('input', { type: 'checkbox', checked: p.author !== false });
    const date = el('input', { type: 'checkbox', checked: !!p.date });
    const head = el('input', { type: 'checkbox', checked: p.head !== false });
    const allBox = el('input', { type: 'checkbox', checked: true });
    const syncAll = () => { const n = cols.filter((x) => x.box.checked).length; allBox.checked = n === cols.length; allBox.indeterminate = n > 0 && n < cols.length; };
    allBox.addEventListener('change', () => { cols.forEach((x) => { x.box.checked = allBox.checked; }); syncAll(); });
    cols.forEach((x) => x.box.addEventListener('change', syncAll));
    const go = () => {
      const chosen = cols.filter((x) => x.box.checked).map((x) => x.c);
      if (!chosen.length) { toast('Bitte mindestens eine Spalte wählen', true); return; }
      const o = { content: content.value, layout: layout.value, author: author.checked, date: date.checked, head: head.checked };
      try { localStorage.setItem(PRINT_KEY, JSON.stringify(o)); } catch { /* egal */ }
      closeModal();
      printBoard(chosen, o);
    };
    modal('Drucken', [
      el('div', { class: 'section-title' }, 'Spalten'),
      cols.length ? el('div', { class: 'print-cols' },
        el('label', { class: 'check print-all' }, allBox, el('span', {}, 'Alle Spalten')),
        cols.map((x) => {
          const n = d.cards.filter((c) => c.columnId === x.c.id).length;
          return el('label', { class: 'check' }, x.box, el('span', {}, x.c.title, ' ', el('span', { class: 'muted small' }, '(' + n + ')')));
        }))
        : el('p', { class: 'muted small' }, 'Diese Pinnwand hat noch keine Spalten.'),
      el('div', { class: 'section-title' }, 'Inhalt'),
      content.node,
      el('div', { class: 'section-title' }, 'Anordnung'),
      layout.node,
      el('div', { class: 'section-title' }, 'Zusätzlich'),
      el('div', { class: 'radio-stack' },
        el('label', { class: 'check' }, author, el('span', {}, 'Verfasser')),
        el('label', { class: 'check' }, date, el('span', {}, 'Datum der Karten')),
        el('label', { class: 'check' }, head, el('span', {}, 'Beschreibung der Pinnwand und Druckdatum'))),
      el('p', { class: 'muted small' }, 'Im Druckfenster des Browsers kannst du auch „Als PDF speichern“ wählen.'),
    ], [el('div', { class: 'spacer' }),
      el('button', { class: 'btn', onclick: closeModal }, 'Abbrechen'),
      el('button', { class: 'btn btn-primary', onclick: go, disabled: !cols.length }, ico('printer'), 'Drucken …')], go);
  }

  function printBoard(cols, o) {
    const d = S.board, b = d.board;
    document.getElementById('print-root')?.remove();
    const excerpt = (c) => { const t = docText(c.body).replace(/\s+/g, ' ').trim(); return t.length > 90 ? t.slice(0, 90) + ' …' : t; };
    const card = (c) => {
      const imgs = c.files.filter((f) => f.isImage), others = c.files.filter((f) => !f.isImage);
      const foot = [o.author && c.author, o.date && c.createdAt && new Date(c.createdAt * 1000).toLocaleDateString('de-DE')].filter(Boolean).join(' · ');
      if (o.content === 'titles') {
        return el('li', { class: 'pr-line' }, c.title ? el('b', {}, c.title) : el('i', {}, excerpt(c) || 'Karte ohne Titel'),
          foot && el('span', { class: 'pr-foot' }, ' – ' + foot));
      }
      return el('article', { class: 'pr-card' },
        c.title && el('h3', {}, c.title),
        c.body && renderDoc(c.body),
        o.content === 'all' && imgs.length > 0 && el('div', { class: 'pr-imgs' }, imgs.map((f) => el('img', { src: f.url, alt: f.name }))),
        o.content === 'all' && c.linkMeta && c.linkMeta.title && el('p', { class: 'pr-lp' }, c.linkMeta.title),
        c.link && el('p', { class: 'pr-link' }, c.link),
        o.content === 'all' && others.length > 0 && el('p', { class: 'pr-files' }, 'Anhänge: ' + others.map((f) => f.name).join(', ')),
        foot && el('p', { class: 'pr-foot' }, foot));
    };
    const root = el('div', { id: 'print-root', class: 'print-root pr-' + o.layout + ' pr-' + o.content },
      el('header', { class: 'pr-head' },
        el('h1', {}, b.title),
        o.head && b.description && el('p', {}, b.description),
        o.head && el('p', { class: 'pr-meta' }, 'Stand: ' + new Date().toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short' }) + ' · ' + S.me.appName)),
      el('div', { class: 'pr-cols' }, cols.map((col) => {
        const cards = d.cards.filter((c) => c.columnId === col.id);
        return el('section', { class: 'pr-col' },
          el('h2', {}, col.title),
          !cards.length ? el('p', { class: 'pr-empty' }, 'keine Karten')
            : o.content === 'titles' ? el('ul', {}, cards.map(card)) : cards.map(card));
      })));
    document.body.append(root);
    document.body.classList.add('printing');
    const done = () => { document.body.classList.remove('printing'); root.remove(); };
    window.addEventListener('afterprint', done, { once: true });
    // Bilder erst laden lassen (höchstens 8 Sekunden), dann drucken
    const waits = [...root.querySelectorAll('img')].map((i) => i.complete ? null : new Promise((r) => { i.onload = i.onerror = r; })).filter(Boolean);
    Promise.race([Promise.all(waits), new Promise((r) => setTimeout(r, 8000))]).then(() => window.print());
  }

  const KIND = { user: ['P', 'Person'], class: ['K', 'Klasse'], role: ['R', 'Rolle'] };

  function shareDialog() {
    const b = S.board.board;
    let shares = S.board.shares || [];
    const listBox = el('div');
    const results = el('div', { class: 'results' });
    const search = el('input', { type: 'search', placeholder: 'Name, Klasse oder Rolle suchen …', 'aria-label': 'Suchen' });
    const newPerm = el('select', { 'aria-label': 'Recht für neue Freigabe' },
      el('option', { value: '0' }, 'darf lesen'), el('option', { value: '1' }, 'darf schreiben'));

    const copyRow = (input, what) => el('div', { class: 'copyrow' }, input,
      iconBtn('copy', what + ' kopieren', { onclick: async () => {
        try { await navigator.clipboard.writeText(input.value); toast(what + ' kopiert'); } catch { input.select(); }
      } }),
      iconBtn('qr', 'QR-Code', { onclick: () => qrDialog(input.value, what) }));

    // 1) Allgemeiner Link
    const linkIn = el('input', { readonly: true, value: boardUrl(b.slug), 'aria-label': 'Allgemeiner Link zur Pinnwand' });
    const pubRadio = (v, label, sub) => {
      const r = el('input', { type: 'radio', name: 'kw-pub', value: v, checked: b.publicMode === v });
      r.addEventListener('change', async () => {
        await act(() => api('share_public', { slug: S.slug, mode: v }));
        b.publicMode = v;
        S.pendingReload = true;
        toast(v ? 'Alle mit dem Link dürfen lesen' : 'Link führt zur Anmeldung');
      });
      return el('label', { class: 'check' }, r, el('span', {}, label, el('br'), el('span', { class: 'muted small' }, sub)));
    };

    // 2) Öffentlicher Schreib-Link (optional)
    const wBox = el('div');
    const drawWrite = () => {
      const tok = S.board.writeToken;
      const on = el('input', { type: 'checkbox', checked: !!tok });
      on.addEventListener('change', async () => {
        if (!on.checked && !confirm('Schreib-Link abschalten? Wer ihn hat, kann danach nicht mehr schreiben.')) { on.checked = true; return; }
        await writeOp({ op: on.checked ? 'on' : 'off' });
      });
      const parts = [el('label', { class: 'check' }, on, el('span', {}, 'Schreib-Link für Gäste ohne Konto einschalten', el('br'),
        el('span', { class: 'muted small' }, 'Alle mit diesem Link dürfen Karten anlegen und ihre eigenen Karten im selben Browser ändern.')))];
      if (tok) {
        const up = el('input', { type: 'checkbox', checked: S.board.board.guestUploads });
        up.addEventListener('change', () => writeOp({ op: 'uploads', on: up.checked }));
        parts.push(
          copyRow(el('input', { readonly: true, value: writeLinkUrl(tok), 'aria-label': 'Schreib-Link' }), 'Schreib-Link'),
          el('label', { class: 'check' }, up, el('span', {}, 'Gäste dürfen Bilder anhängen', el('br'),
            el('span', { class: 'muted small' }, `JPG, PNG, GIF, WebP · max. ${S.me.guestMaxMb} MB, höchstens ${S.me.guestMaxFiles} je Karte`))),
          el('div', { class: 'row' }, el('button', { class: 'btn btn-sm', onclick: async () => {
            if (!confirm('Neuen Schreib-Link erzeugen? Der bisherige Link funktioniert dann sofort nicht mehr.')) return;
            await writeOp({ op: 'renew' });
            toast('Neuer Schreib-Link erzeugt');
          } }, 'Neuen Link erzeugen')),
          el('p', { class: 'note' }, 'Nicht für personenbezogene Inhalte nutzen. Erneuere den Link, wenn er in falsche Hände gerät.'));
      }
      wBox.replaceChildren(...parts);
    };
    const writeOp = async (data) => {
      const r = await act(() => api('share_write_link', { slug: S.slug, ...data }));
      S.board.writeToken = r.writeToken;
      S.board.board.writeLink = !!r.writeToken;
      S.board.board.guestUploads = r.guestUploads;
      S.pendingReload = true;
      drawWrite();
    };
    drawWrite();

    const drawList = () => {
      listBox.replaceChildren(shares.length
        ? el('ul', { class: 'share-list' }, shares.map((s) => {
            const sel = el('select', { 'aria-label': 'Recht für ' + s.label },
              el('option', { value: '0', selected: !s.canWrite }, 'Lesen'),
              el('option', { value: '1', selected: s.canWrite }, 'Schreiben'));
            sel.addEventListener('change', () => setShare(s.type, s.targetId, sel.value === '1'));
            return el('li', {},
              el('span', { class: 'kind kind-' + s.type, title: KIND[s.type][1] }, KIND[s.type][0]),
              el('span', { class: 'who' }, el('b', {}, s.label), el('small', {}, s.sub)),
              sel,
              el('button', { class: 'icon-btn', title: 'Freigabe entfernen', 'aria-label': 'Freigabe für ' + s.label + ' entfernen',
                onclick: async () => {
                  const r = await act(() => api('share_remove', { slug: S.slug, id: s.id }));
                  shares = r.shares; drawList(); S.pendingReload = true;
                } }, ico('x')));
          }))
        : el('p', { class: 'muted small' }, 'Noch mit niemandem geteilt.'));
    };

    const setShare = async (type, targetId, canWrite) => {
      const r = await act(() => api('share_set', { slug: S.slug, type, targetId, canWrite }));
      shares = r.shares;
      drawList();
      S.pendingReload = true;
    };

    let timer, seq = 0;
    const doSearch = async () => {
      const my = ++seq;
      const r = await act(() => api('share_search', null, { q: search.value }));
      if (my !== seq) return;
      const have = new Set(shares.map((s) => s.type + ':' + s.targetId));
      const items = r.results.filter((x) => !have.has(x.type + ':' + x.id));
      results.replaceChildren(...(items.length ? items.map((x) =>
        el('button', { type: 'button', onclick: async () => { await setShare(x.type, x.id, newPerm.value === '1'); search.value = ''; doSearch(); } },
          el('span', { class: 'kind kind-' + x.type }, KIND[x.type][0]),
          el('span', { class: 'who' }, x.label, el('small', {}, x.sub)),
          el('span', { class: 'btn btn-sm' }, 'Hinzufügen')))
        : [el('p', { class: 'muted small' }, search.value.length < 2 ? 'Für Personen mindestens 2 Buchstaben eingeben.' : 'Nichts gefunden.')]));
    };
    search.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(doSearch, 250); });

    modal('„' + b.title + '“ teilen', [
      el('div', { class: 'section-title' }, '1 · Allgemeiner Link'),
      copyRow(linkIn, 'Link'),
      el('div', { class: 'radio-stack' },
        pubRadio(0, 'Nur nach Anmeldung', 'Wer nicht angemeldet ist, landet auf der Anmeldeseite. Danach gelten die Freigaben unten.'),
        pubRadio(1, 'Öffentlich lesen', 'Alle mit dem Link sehen die Pinnwand – auch ohne Konto.')),
      S.board.canWriteLink && el('div', { class: 'section-title' }, '2 · Öffentlicher Schreib-Link'),
      S.board.canWriteLink && wBox,
      el('div', { class: 'section-title' }, (S.board.canWriteLink ? '3' : '2') + ' · Intern teilen'),
      listBox,
      el('div', { class: 'row' }, search, el('div', {}, newPerm)),
      results,
    ], [el('div', { class: 'spacer' }), el('button', { class: 'btn btn-primary', onclick: closeModal }, 'Fertig')]);
    drawList();
    doSearch();
  }

  /* ------------------------------------------------------------ Verwaltung */

  const ADMIN_TABS = [['nutzer', 'Nutzer'], ['abgleich', 'CSV-Abgleich'], ['anmeldung', 'Anmeldung'], ['allgemein', 'Allgemein & Dateien']];

  async function viewAdmin(tab) {
    if (!S.me.user.isAdmin) { location.hash = '#/'; return; }
    if (!ADMIN_TABS.some(([k]) => k === tab)) tab = 'nutzer';
    render(topbar(), el('div', { class: 'loading' }, 'Lädt …'));
    const ov = await act(() => api('admin_overview'));
    const content = el('div');
    render(topbar(), el('main', { class: 'page' },
      el('h1', {}, 'Verwaltung'),
      el('div', { class: 'stats' },
        [0, 1, 2].map((r) => el('div', { class: 'stat' }, el('b', {}, ov.byRole[r] || 0), el('span', {}, S.me.roles[r]))),
        el('div', { class: 'stat' }, el('b', {}, ov.classes), el('span', {}, 'Klassen')),
        el('div', { class: 'stat' }, el('b', {}, ov.boards), el('span', {}, 'Pinnwände')),
        el('div', { class: 'stat' }, el('b', {}, ov.cards), el('span', {}, 'Karten'))),
      el('nav', { class: 'tabs', role: 'tablist' }, ADMIN_TABS.map(([k, label]) =>
        el('a', { href: '#/admin/' + k, role: 'tab', class: k === tab ? 'active' : '', 'aria-selected': String(k === tab) }, label))),
      content));
    if (tab === 'nutzer') adminUsers(content);
    else if (tab === 'abgleich') adminSync(content, ov);
    else adminSettings(content, ov, tab);
  }

  function adminUsers(box) {
    const q = el('input', { type: 'search', placeholder: 'Name, Login oder Klasse …', 'aria-label': 'Nutzer suchen' });
    const role = el('select', { 'aria-label': 'Rolle' }, el('option', { value: '' }, 'Alle Rollen'),
      [0, 1, 2].map((r) => el('option', { value: r }, S.me.roles[r])));
    const tbody = el('tbody');
    const SRC = { sync: 'CSV', local: 'lokal', auto: 'automatisch' };
    const load = async () => {
      const r = await act(() => api('admin_users', null, { q: q.value, role: role.value }));
      tbody.replaceChildren(...(r.users.length ? r.users.map((u) => el('tr', { class: u.active ? '' : 'inactive' },
        el('td', {}, el('b', {}, u.lastName + (u.firstName ? ', ' + u.firstName : '')), el('br'), el('span', { class: 'muted small' }, u.login)),
        el('td', {}, S.me.roles[u.role], u.isAdmin && [' ', el('span', { class: 'badge badge-amber' }, 'Admin')]),
        el('td', { class: 'small' }, u.classes || '–'),
        el('td', { class: 'small' }, SRC[u.source] || u.source, ' · ',
          u.hasPassword ? (u.mustChange ? 'Startpasswort' : 'eigenes Passwort') : 'ohne Passwort'),
        el('td', { class: 'small' }, u.active ? (u.lastLogin ? fmtDate(u.lastLogin) : 'noch nie') : 'deaktiviert',
          u.lockedUntil && [el('br'), el('span', { class: 'badge badge-amber' }, 'gesperrt bis ' + new Date(u.lockedUntil * 1000).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }))]),
        el('td', {}, el('button', { class: 'btn btn-sm', onclick: () => userDialog(u, load) }, 'Bearbeiten'))))
        : [el('tr', {}, el('td', { colspan: 6, class: 'muted' }, 'Keine Treffer.'))]));
    };
    let t;
    q.addEventListener('input', () => { clearTimeout(t); t = setTimeout(load, 250); });
    role.addEventListener('change', load);
    box.replaceChildren(el('div', { class: 'panel' },
      el('div', { class: 'row' }, q, role, el('button', { class: 'btn btn-primary', onclick: () => userDialog(null, load) }, '+ Lokales Konto'),
        el('button', { class: 'btn', onclick: () => deleteInactiveDialog(load) }, ico('trash'), 'Alle deaktivierten löschen …')),
      el('div', { class: 'table-wrap' }, el('table', {},
        el('thead', {}, el('tr', {}, ['Name', 'Rolle', 'Klassen', 'Herkunft · Passwort', 'Letzter Login', ''].map((h) => el('th', {}, h)))), tbody))));
    load();
  }

  function genPassword() {
    const chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    const a = crypto.getRandomValues(new Uint32Array(10));
    return [...a].map((x) => chars[x % chars.length]).join('');
  }

  function userDialog(u, reload) {
    const isNew = !u;
    const first = el('input', { maxlength: 100, value: u ? u.firstName : '' });
    const last = el('input', { maxlength: 100, value: u ? u.lastName : '', required: true });
    const login = el('input', { maxlength: 190, value: u ? u.login : '', required: true, autocomplete: 'off' });
    const email = el('input', { type: 'email', maxlength: 190, value: u ? u.email : '' });
    const role = el('select', {}, [0, 1, 2].map((r) => el('option', { value: r, selected: u ? u.role === r : r === 0 }, S.me.roles[r])));
    const admin = el('input', { type: 'checkbox', checked: u ? u.isAdmin : false });
    const pw = el('input', { type: 'text', autocomplete: 'off', placeholder: isNew ? 'leer = kein lokales Passwort' : 'neues Passwort', spellcheck: 'false' });
    const must = el('input', { type: 'checkbox', checked: true });
    const self = u && u.id === S.me.user.id;
    const isSync = u && u.source === 'sync';

    const save = async () => {
      if (!last.value.trim() || !login.value.trim()) { toast('Nachname und Benutzername sind Pflicht', true); return; }
      const data = { id: u ? u.id : 0, firstName: first.value, lastName: last.value, login: login.value, email: email.value, role: +role.value, isAdmin: admin.checked };
      if (isNew) Object.assign(data, { password: pw.value, mustChange: must.checked });
      await act(() => api('admin_user_save', data));
      if (!isNew && pw.value) await act(() => api('admin_user_set_password', { id: u.id, password: pw.value, mustChange: must.checked }));
      closeModal();
      toast('Gespeichert');
      reload();
    };
    const removePw = async () => {
      if (!confirm('Lokales Passwort entfernen? Die Person kann sich dann nur noch über IMAP/Microsoft 365 anmelden.')) return;
      await act(() => api('admin_user_remove_password', { id: u.id }));
      closeModal(); toast('Passwort entfernt'); reload();
    };
    const toggleActive = async () => {
      await act(() => api('admin_user_set_active', { id: u.id, active: !u.active }));
      closeModal(); toast(u.active ? 'Deaktiviert' : 'Aktiviert'); reload();
    };

    modal(isNew ? 'Lokales Konto anlegen' : 'Konto bearbeiten', [
      isSync && el('p', { class: 'note' }, 'Dieses Konto kommt aus dem CSV-Abgleich. Name, Rolle und Klassen werden beim nächsten Abgleich wieder aus der CSV übernommen.'),
      el('div', { class: 'row' }, el('label', {}, 'Vorname', first), el('label', {}, 'Nachname', last)),
      el('div', { class: 'row' }, el('label', {}, 'Benutzername', login), el('label', {}, 'E-Mail (optional)', email)),
      el('div', { class: 'row' }, el('label', {}, 'Rolle', role),
        el('label', { class: 'check' }, admin, el('span', {}, 'Admin (darf diese Verwaltung nutzen)'))),
      el('div', { class: 'section-title' }, isNew ? 'Passwort' : (u.hasPassword ? 'Passwort zurücksetzen' : 'Lokales Passwort vergeben')),
      el('div', { class: 'copyrow' }, pw, el('button', { type: 'button', class: 'btn', onclick: () => { pw.value = genPassword(); } }, 'Vorschlag')),
      el('label', { class: 'check' }, must, el('span', {}, 'Muss beim ersten Login geändert werden')),
      !isNew && u.hasPassword && el('p', { class: 'muted small' }, u.mustChange ? 'Status: Startpasswort, noch nicht geändert.' : 'Status: eigenes Passwort gesetzt.'),
      !isNew && el('div', { class: 'section-title' }, 'Datenauskunft (Art. 15 DSGVO)'),
      !isNew && el('div', { class: 'copyrow' },
        el('span', { class: 'muted small' }, 'Konto, Klassen, Freigaben, alle Karten und Anhänge dieser Person als ZIP.'),
        el('button', { type: 'button', class: 'btn', onclick: () => download('userdata.php?id=' + u.id) }, ico('download'), 'Herunterladen')),
    ], [
      !isNew && !self && el('button', { class: 'btn ' + (u.active ? 'btn-danger' : ''), onclick: toggleActive }, u.active ? 'Deaktivieren' : 'Aktivieren'),
      !isNew && !self && u.hasPassword && el('button', { class: 'btn btn-ghost', onclick: removePw }, 'Passwort entfernen'),
      !isNew && !self && !u.active && el('button', { class: 'btn btn-danger', onclick: () => deleteUserDialog(u, reload) }, ico('trash'), 'Löschen …'),
      !isNew && u.lockedUntil && el('button', { class: 'btn', onclick: async () => {
        await act(() => api('admin_user_unlock', { id: u.id })); closeModal(); toast('Sperre aufgehoben'); reload();
      } }, 'Sperre aufheben'),
      el('div', { class: 'spacer' }),
      el('button', { class: 'btn', onclick: closeModal }, 'Abbrechen'),
      el('button', { class: 'btn btn-primary', onclick: save }, 'Speichern'),
    ], save, 'modal-wide');
  }

  /**
   * Personenauswahl (nur aktive Konten) – wie beim Teilen, aber ohne Klassen und Rollen.
   * opts.none: Text für „niemand“ (z. B. „löschen“); opts.exclude: IDs, die nicht wählbar sind.
   */
  function userPicker(opts) {
    let value = null;   // { id, label } | null
    const input = el('input', { type: 'search', placeholder: 'Name oder Login suchen …', 'aria-label': opts.label || 'Person suchen', autocomplete: 'off' });
    const results = el('div', { class: 'results picker-results' });
    const chip = el('div', { class: 'picker-chip hidden' });
    const node = el('div', { class: 'picker' }, input, chip, results);
    let timer, seq = 0;
    const set = (v) => {
      value = v;
      input.classList.toggle('hidden', !!v);
      chip.classList.toggle('hidden', !v);
      results.replaceChildren();
      if (v) chip.replaceChildren(el('span', { class: 'who' }, el('b', {}, v.label), el('small', {}, v.sub || '')),
        iconBtn('x', 'Auswahl entfernen', { onclick: () => { set(null); input.value = ''; input.focus(); } }));
      if (opts.onChange) opts.onChange(v);
    };
    input.addEventListener('input', () => {
      clearTimeout(timer);
      timer = setTimeout(async () => {
        const my = ++seq;
        if (input.value.trim().length < 2) { results.replaceChildren(); return; }
        const r = await act(() => api('admin_user_search', null, { q: input.value, not: (opts.exclude || []).join(',') }));
        if (my !== seq) return;
        results.replaceChildren(...(r.users.length ? r.users.map((x) => el('button', { type: 'button', onclick: () => set(x) },
          el('span', { class: 'kind kind-user' }, 'P'), el('span', { class: 'who' }, x.label, el('small', {}, x.sub))))
          : [el('p', { class: 'muted small' }, 'Niemand gefunden.')]));
      }, 250);
    });
    return { node, get value() { return value; }, set, focus: () => input.focus() };
  }

  /** Deaktiviertes Konto löschen: Pinnwände übertragen/löschen, Einzelfreigaben übertragen/entfernen. */
  async function deleteUserDialog(u, reload) {
    const info = await act(() => api('admin_user_delete_info', null, { id: u.id }));
    const ex = [u.id];
    // Pinnwände: Vorauswahl für alle + abweichend je Pinnwand
    const allMode = el('select', { 'aria-label': 'Eigene Pinnwände' },
      el('option', { value: 'move' }, 'an diese Person übertragen:'), el('option', { value: 'del' }, 'alle löschen'));
    const allPick = userPicker({ label: 'Neuer Eigentümer für alle Pinnwände', exclude: ex });
    allMode.addEventListener('change', () => allPick.node.classList.toggle('hidden', allMode.value === 'del'));
    const boardRows = info.boards.map((b) => {
      const mode = el('select', { 'aria-label': 'Pinnwand „' + b.title + '“' },
        el('option', { value: 'same' }, 'wie oben'), el('option', { value: 'del' }, 'löschen'), el('option', { value: 'other' }, 'an andere Person …'));
      const pick = userPicker({ label: 'Neuer Eigentümer für „' + b.title + '“', exclude: ex });
      pick.node.classList.add('hidden');
      mode.addEventListener('change', () => { pick.node.classList.toggle('hidden', mode.value !== 'other'); if (mode.value === 'other') pick.focus(); });
      return { b, mode, pick, node: el('li', {},
        el('span', { class: 'who' }, el('b', {}, b.title), el('small', {}, b.cards + ' Karten')), mode, pick.node) };
    });
    const shareRows = info.shares.map((sh) => {
      const mode = el('select', { 'aria-label': 'Freigabe „' + sh.title + '“' },
        el('option', { value: 'del' }, 'entfernen'), el('option', { value: 'other' }, 'übertragen an …'));
      const pick = userPicker({ label: 'Freigabe übertragen an', exclude: ex });
      pick.node.classList.add('hidden');
      mode.addEventListener('change', () => { pick.node.classList.toggle('hidden', mode.value !== 'other'); if (mode.value === 'other') pick.focus(); });
      return { sh, mode, pick, node: el('li', {},
        el('span', { class: 'who' }, el('b', {}, sh.title), el('small', {}, (sh.canWrite ? 'schreiben' : 'lesen') + ' · von ' + sh.owner)), mode, pick.node) };
    });

    const run = async () => {
      const boards = {}, shares = {};
      let owner = 0;
      if (info.boards.length && allMode.value === 'move') {
        const needAll = boardRows.some((r) => r.mode.value === 'same');
        if (needAll && !allPick.value) { toast('Bitte oben eine Person für die Pinnwände wählen – oder „alle löschen“.', true); allPick.focus(); return; }
        owner = allPick.value ? allPick.value.id : 0;
      }
      for (const r of boardRows) {
        if (r.mode.value === 'del') boards[r.b.id] = 0;
        else if (r.mode.value === 'other') {
          if (!r.pick.value) { toast('Für „' + r.b.title + '“ fehlt die Person.', true); r.pick.focus(); return; }
          boards[r.b.id] = r.pick.value.id;
        } else boards[r.b.id] = owner;
      }
      for (const r of shareRows) {
        if (r.mode.value === 'other') {
          if (!r.pick.value) { toast('Für die Freigabe „' + r.sh.title + '“ fehlt die Person.', true); r.pick.focus(); return; }
          shares[r.sh.id] = r.pick.value.id;
        } else shares[r.sh.id] = 0;
      }
      const nDel = Object.values(boards).filter((x) => x === 0).length;
      if (!confirm(`„${info.user.name}“ endgültig löschen?` + (nDel ? `\n\n${nDel} Pinnwand/Pinnwände werden mit allen Karten und Dateien gelöscht.` : '') + '\n\nDas lässt sich nicht rückgängig machen.')) return;
      const r = await act(() => api('admin_user_delete', { id: u.id, owner, boards, shares }));
      closeModal();
      toast(`Gelöscht · ${r.report.transferred} Pinnwände übertragen, ${r.report.deleted} gelöscht, ${r.report.shares_moved} Freigaben übertragen`);
      reload();
    };

    modal('„' + info.user.name + '“ löschen', [
      el('p', { class: 'muted small' }, info.user.login + ' · deaktiviert'),
      el('div', { class: 'section-title' }, 'Eigene Pinnwände (' + info.boards.length + ')'),
      info.boards.length
        ? [el('div', { class: 'row wrap' }, allMode, allPick.node), el('ul', { class: 'share-list del-list' }, boardRows.map((r) => r.node))]
        : el('p', { class: 'muted small' }, 'Keine.'),
      el('div', { class: 'section-title' }, 'Einzelfreigaben auf fremden Pinnwänden (' + info.shares.length + ')'),
      info.shares.length
        ? el('ul', { class: 'share-list del-list' }, shareRows.map((r) => r.node))
        : el('p', { class: 'muted small' }, 'Keine. (Rechte über Klassen oder Rollen fallen automatisch weg.)'),
      el('p', { class: 'note' }, info.foreignCards
        ? `${info.foreignCards} Karte(n) auf fremden Pinnwänden bleiben erhalten; als Verfasser steht danach „ehemaliger Nutzer“.`
        : 'Karten auf fremden Pinnwänden bleiben erhalten; als Verfasser steht danach „ehemaliger Nutzer“.'),
    ], [
      el('div', { class: 'spacer' }),
      el('button', { class: 'btn', onclick: closeModal }, 'Abbrechen'),
      el('button', { class: 'btn btn-danger', onclick: run }, 'Endgültig löschen'),
    ], null, 'modal-wide');
  }

  /** Alle deaktivierten Konten auf einmal löschen. */
  async function deleteInactiveDialog(reload) {
    const info = await act(() => api('admin_inactive_info'));
    if (!info.users) { toast('Es gibt keine deaktivierten Konten.'); return; }
    const mode = el('select', { 'aria-label': 'Pinnwände der deaktivierten Konten' },
      el('option', { value: 'move' }, 'an diese Person übertragen:'), el('option', { value: 'del' }, 'alle löschen'));
    const pick = userPicker({ label: 'Neuer Eigentümer für alle Pinnwände' });
    mode.addEventListener('change', () => pick.node.classList.toggle('hidden', mode.value === 'del'));
    const run = async () => {
      if (info.boards && mode.value === 'move' && !pick.value) { toast('Bitte eine Person wählen – oder „alle löschen“.', true); pick.focus(); return; }
      const owner = info.boards && mode.value === 'move' ? pick.value.id : 0;
      if (!confirm(`${info.users} deaktivierte Konten endgültig löschen?` + (info.boards && !owner ? `\n\n${info.boards} Pinnwände werden mit allen Karten und Dateien gelöscht.` : '') + '\n\nDas lässt sich nicht rückgängig machen.')) return;
      const r = await act(() => api('admin_inactive_delete', { owner }));
      closeModal();
      toast(`${r.report.users} Konten gelöscht · ${r.report.transferred} Pinnwände übertragen, ${r.report.deleted} gelöscht`);
      reload();
    };
    modal('Alle deaktivierten Konten löschen', [
      el('div', { class: 'stats' },
        [['Konten', info.users], ['eigene Pinnwände', info.boards], ['Einzelfreigaben', info.shares]]
          .map(([k, v]) => el('div', { class: 'stat' }, el('b', {}, v), el('span', {}, k)))),
      info.boards > 0 && [el('div', { class: 'section-title' }, 'Ihre Pinnwände'), el('div', { class: 'row wrap' }, mode, pick.node)],
      el('p', { class: 'note' }, 'Einzelfreigaben dieser Konten werden entfernt. Karten auf fremden Pinnwänden bleiben erhalten; als Verfasser steht danach „ehemaliger Nutzer“. Wer es genauer braucht, löscht einzelne Konten über „Bearbeiten“.'),
    ], [
      el('div', { class: 'spacer' }),
      el('button', { class: 'btn', onclick: closeModal }, 'Abbrechen'),
      el('button', { class: 'btn btn-danger', onclick: run }, 'Endgültig löschen'),
    ]);
  }

  /** Schuljahreswechsel: Klassenfreigaben in Einzelfreigaben umwandeln (vor dem neuen Import). */
  function yearChangePanel() {
    const out = el('div');
    const show = (r) => out.replaceChildren(...[
      r.dry_run && el('p', { class: 'note' }, 'Probelauf – es wurde nichts geändert.'),
      el('div', { class: 'stats' },
        [['Klassenfreigaben', r.class_shares], ['Pinnwände', r.boards], ['Einzelfreigaben', r.user_shares]]
          .map(([k, v]) => el('div', { class: 'stat' }, el('b', {}, v), el('span', {}, k)))),
      r.details.length > 0 && el('div', { class: 'report' }, r.details.map((d) => d + '\n')),
      r.class_shares === 0 && el('p', { class: 'muted small' }, 'Es gibt keine Klassenfreigaben – nichts zu tun.'),
    ].filter(Boolean));
    const preview = async () => show((await act(() => api('admin_year_change', { dryRun: true }))).report);
    const run = async () => {
      if (!confirm('Schuljahreswechsel jetzt ausführen?\n\nAlle Klassenfreigaben werden in Einzelfreigaben für die aktuellen Klassenmitglieder umgewandelt. Das lässt sich nicht rückgängig machen.')) return;
      show((await act(() => api('admin_year_change', { dryRun: false }))).report);
      toast('Schuljahreswechsel ausgeführt – jetzt die neue Klassenliste abgleichen.');
    };
    return el('div', { class: 'panel' },
      el('h2', {}, 'Schuljahreswechsel'),
      el('p', { class: 'small' }, 'Klassen werden beim Abgleich über ihren Namen erkannt. Ohne diesen Schritt bekäme die neue 10a Zugriff auf alle Pinnwände, die für die alte 10a freigegeben waren.'),
      el('p', { class: 'small' }, el('b', {}, 'Vor dem Import der neuen Klassenliste ausführen: '),
        'Jede Klassenfreigabe wird in Einzelfreigaben für die Personen umgewandelt, die jetzt in der Klasse sind – mit demselben Recht. ',
        'Die bisherige Klasse behält so ihre Pinnwände, die neue erbt nichts. Lehrkräfte geben der neuen Klasse bei Bedarf neu frei.'),
      el('p', { class: 'muted small' }, 'Läuft der Abgleich per Cronjob: direkt bevor die neue CSV auf dem Server liegt.'),
      el('div', { class: 'row' },
        el('button', { class: 'btn', onclick: preview }, 'Vorschau'),
        el('button', { class: 'btn btn-primary', onclick: run }, 'Schuljahreswechsel ausführen')),
      out);
  }

  function adminSync(box, ov) {
    const report = el('div');
    const fileIn = el('input', { type: 'file', accept: '.csv,text/csv,text/plain' });
    const deact = el('input', { type: 'checkbox' });
    const overwrite = el('input', { type: 'checkbox' });
    const dry = el('input', { type: 'checkbox', checked: true });
    const run = async () => {
      if (!fileIn.files[0]) return toast('Bitte eine CSV-Datei wählen', true);
      const fd = new FormData();
      fd.append('csv', fileIn.files[0]);
      fd.append('deactivateMissing', deact.checked ? '1' : '');
      fd.append('overwritePasswords', overwrite.checked ? '1' : '');
      fd.append('dryRun', dry.checked ? '1' : '');
      const r = (await act(() => api('admin_sync', fd))).report;
      if (!r.ok) {
        report.replaceChildren(el('div', { class: 'alert' }, r.errors.join('\n')));
        return;
      }
      report.replaceChildren(
        r.dry_run && el('p', { class: 'note' }, 'Probelauf – es wurde nichts gespeichert. Haken entfernen und erneut abgleichen, um zu übernehmen.'),
        el('div', { class: 'stats' },
          [['Zeilen', r.rows], ['neu', r.created], ['geändert', r.updated], ['unverändert', r.unchanged],
           ['Startpasswörter', r.passwords_set], ['deaktiviert', r.deactivated], ['reaktiviert', r.reactivated],
           ['Klassen neu', r.classes_created], ['Klassen entfernt', r.classes_removed]]
            .map(([k, v]) => el('div', { class: 'stat' }, el('b', {}, v), el('span', {}, k)))),
        (r.details.length || r.errors.length) && el('div', { class: 'report' },
          r.errors.map((e) => '⚠ ' + e + '\n'), r.details.map((e) => e + '\n')));
    };
    const R = S.me.roles;
    box.replaceChildren(yearChangePanel(), el('div', { class: 'panel' },
      el('p', { class: 'small' }, 'Spalten (Kopfzeile, Trennzeichen ; oder ,): ',
        el('code', {}, 'login; vorname; nachname; email; rolle; klassen; passwort'), '. ',
        `Rolle 0 = ${R[0]}, 1 = ${R[1]}, 2 = ${R[2]}. Mehrere Klassen mit | trennen. `,
        'Statt „passwort“ geht auch „geburtsdatum“: Es wird als Startpasswort gesetzt und muss beim ersten Login geändert werden. Passwörter werden nur gehasht gespeichert.'),
      el('div', { class: 'report' }, 'login;vorname;nachname;rolle;klassen;geburtsdatum\nmax.muster;Max;Muster;0;10a|Bio-LK;01.02.2010\nanna.lehr;Anna;Lehr;1;10a|10b;\nsekretariat;;Sekretariat;2;;'),
      el('label', {}, 'CSV-Datei', fileIn),
      el('label', { class: 'check' }, deact, el('span', {}, 'Konten aus dem Abgleich, die nicht mehr in der Liste stehen, deaktivieren')),
      el('label', { class: 'check' }, overwrite, el('span', {}, 'Startpasswörter auch bei Personen neu setzen, die ihr Passwort schon geändert haben',
        el('br'), el('span', { class: 'muted small' }, 'Nur für einen kompletten Neustart – sonst bleiben eigene Passwörter erhalten.'))),
      el('label', { class: 'check' }, dry, el('span', {}, 'Probelauf (nur anzeigen, nichts speichern)')),
      el('button', { class: 'btn btn-primary', onclick: run }, 'Abgleichen'),
      report,
      el('div', { class: 'section-title' }, 'Automatisch (Cronjob)'),
      el('p', { class: 'small' }, 'Datei per SFTP nach ', el('code', {}, 'storage/import/nutzer.csv'), ' legen und im KAS unter „Tools → Cronjobs“ diese Adresse eintragen (z. B. täglich 5:00 Uhr):'),
      el('div', { class: 'copyrow' }, el('input', { readonly: true, value: ov.cronUrl, 'aria-label': 'Cron-Adresse' }),
        el('button', { class: 'btn', onclick: async () => { try { await navigator.clipboard.writeText(ov.cronUrl); toast('Kopiert'); } catch { /* */ } } }, 'Kopieren'))));
  }

  async function adminSettings(box, ov, tab) {
    const r = await act(() => api('admin_settings_get'));
    const s = r.settings;
    const F = {}; // key -> getter
    const txt = (k, label, attrs = {}) => { const i = el('input', { value: s[k] ?? '', ...attrs }); F[k] = () => i.value; return el('label', {}, label, i); };
    const num = (k, label, attrs = {}) => { const i = el('input', { type: 'number', value: s[k], ...attrs }); F[k] = () => +i.value; return el('label', {}, label, i); };
    const chk = (k, label, hint) => { const i = el('input', { type: 'checkbox', checked: !!s[k] }); F[k] = () => i.checked; return el('label', { class: 'check' }, i, el('span', {}, label, hint && [el('br'), el('span', { class: 'muted small' }, hint)])); };
    const sel = (k, label, opts) => { const i = el('select', {}, opts.map(([v, t]) => el('option', { value: v, selected: s[k] === v }, t))); F[k] = () => i.value; return el('label', {}, label, i); };
    const secret = (k, label) => { const i = el('input', { type: 'password', autocomplete: 'new-password', placeholder: s[k] && s[k].set ? '•••••••• (gespeichert – leer lassen zum Behalten)' : 'noch nicht gesetzt' }); F[k] = () => i.value; return el('label', {}, label, i); };

    const save = async (extra = {}) => {
      const v = {};
      for (const [k, g] of Object.entries(F)) v[k] = g();
      await act(() => api('admin_settings_save', { settings: Object.assign(v, extra) }));
      toast('Einstellungen gespeichert');
      S.me = await api('me');
      S.csrf = S.me.csrf;
    };
    const saveBtn = el('button', { class: 'btn btn-primary', onclick: () => save() }, 'Speichern');

    const locksBox = el('div', { class: 'field' });
    const loadLocks = async () => {
      const r = await act(() => api('admin_locks'));
      locksBox.replaceChildren(el('div', { class: 'section-title' }, 'Aktuelle Sperren'),
        r.locks.length ? el('table', {}, el('tbody', {}, r.locks.map((l) => el('tr', {},
          el('td', {}, el('b', {}, l.who)),
          el('td', { class: 'small' }, 'bis ' + new Date(l.until * 1000).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }) + (l.level > 1 ? ` (Stufe ${l.level})` : '')),
          el('td', {}, el('button', { class: 'btn btn-sm', onclick: async () => { await act(() => api('admin_lock_remove', { key: l.key })); toast('Sperre aufgehoben'); loadLocks(); } }, 'Aufheben'))))))
          : el('p', { class: 'muted small' }, 'Keine Sperren aktiv.'));
    };
    if (tab === 'anmeldung') {
      loadLocks();
      const imapRes = el('p', { class: 'small' });
      const tLogin = el('input', { placeholder: 'Test-Benutzer', autocomplete: 'off' });
      const tPw = el('input', { type: 'password', placeholder: 'Passwort', autocomplete: 'new-password' });
      const test = async () => {
        imapRes.textContent = 'Teste …';
        const x = await act(() => api('admin_imap_test', {
          host: F.imap_host(), port: F.imap_port(), encryption: F.imap_encryption(), verifyCert: F.imap_verify_cert(),
          format: F.imap_login_format(), login: tLogin.value, password: tPw.value,
        })).catch(() => null);
        imapRes.className = 'small ' + (x && x.ok ? 'ok' : 'alert');
        imapRes.textContent = x ? x.message : 'Fehler';
      };
      box.replaceChildren(
        el('div', { class: 'panel' },
          el('h2', {}, 'Anmeldewege'),
          el('p', { class: 'muted small' }, 'Beliebig kombinierbar. Lokale Admins können sich immer mit ihrem lokalen Passwort anmelden – so sperrt man sich nicht aus.'),
          chk('auth_local_enabled', 'Lokale Konten (Passwort in dieser Datenbank, z. B. aus dem CSV-Import)'),
          chk('auth_imap_enabled', 'E-Mail-Server (IMAP)'),
          chk('auth_m365_enabled', 'Microsoft 365'),
          chk('allow_unknown_users', 'Unbekannte Personen beim ersten Login automatisch anlegen', 'Sonst dürfen nur Konten aus CSV-Abgleich bzw. lokal angelegte Konten hinein.'),
          sel('default_role', 'Rolle für automatisch angelegte Konten', [0, 1, 2].map((x) => [x, S.me.roles[x]])),
          (() => { const g = F.default_role; F.default_role = () => +g(); return null; })()),
        el('div', { class: 'panel' },
          el('h2', {}, 'E-Mail-Server (IMAP)'),
          el('div', { class: 'row' }, txt('imap_label', 'Bezeichnung auf der Login-Seite'), txt('imap_host', 'IMAP-Server', { placeholder: 'z. B. imap.schule.de' })),
          el('div', { class: 'row' }, num('imap_port', 'Port', { min: 1, max: 65535 }),
            sel('imap_encryption', 'Verschlüsselung', [['ssl', 'SSL/TLS (meist Port 993)'], ['starttls', 'STARTTLS (meist Port 143)'], ['none', 'keine (nicht empfohlen)']])),
          txt('imap_login_format', 'Login-Format', { placeholder: '%s oder %s@schule.de' }),
          el('p', { class: 'muted small' }, '%s wird durch die Eingabe ersetzt. Mit „%s@schule.de“ reicht es, „max.muster“ einzugeben.'),
          chk('imap_verify_cert', 'Zertifikat prüfen (empfohlen)'),
          el('div', { class: 'section-title' }, 'Verbindung testen'),
          el('div', { class: 'row' }, tLogin, tPw, el('button', { class: 'btn', onclick: test }, 'Testen')),
          imapRes),
        el('div', { class: 'panel' },
          el('h2', {}, 'Microsoft 365'),
          el('p', { class: 'small' }, 'In Entra ID eine App registrieren (Web) und diese Umleitungs-URI eintragen:'),
          el('div', { class: 'copyrow' }, el('input', { readonly: true, value: ov.m365RedirectUri, 'aria-label': 'Umleitungs-URI' })),
          el('div', { class: 'row' }, txt('m365_label', 'Bezeichnung auf dem Button'), txt('m365_tenant', 'Tenant-ID', { placeholder: 'xxxxxxxx-xxxx-…' })),
          el('div', { class: 'row' }, txt('m365_client_id', 'Client-ID (Anwendungs-ID)'), secret('m365_client_secret', 'Client-Secret')),
          sel('m365_identity_claim', 'Zuordnung zum Nutzer über', [['preferred_username', 'Anmeldename (UPN)'], ['email', 'E-Mail-Adresse']])),
        el('div', { class: 'panel' },
          el('h2', {}, 'Schutz vor Bots & Passwörter'),
          sel('captcha_mode', 'Schutz beim Login', [['altcha', 'ALTCHA (empfohlen)'], ['off', 'aus (nicht empfohlen)']]),
          sel('altcha_difficulty', 'ALTCHA-Schwierigkeit', [['leicht', 'leicht (schnell, auch alte Tablets)'], ['mittel', 'mittel (empfohlen)'], ['hoch', 'hoch']]),
          el('div', { class: 'section-title' }, 'Sperre nach Fehlversuchen (gilt für lokal und IMAP)'),
          el('div', { class: 'row' },
            num('login_max_attempts', 'Fehlversuche pro Konto bis zur Sperre', { min: 2, max: 20 }),
            num('login_lock_minutes', 'Erste Sperre (Minuten)', { min: 1, max: 60 })),
          el('p', { class: 'muted small' }, 'Gesperrt wird nur der Benutzername, nicht die IP – im Schulnetz teilen sich alle eine Adresse. Jede weitere Sperre dauert 5× so lang, höchstens 60 Minuten (z. B. 1 → 5 → 25 → 60 min). Während einer Sperre wird der Mailserver gar nicht gefragt. Jeder Fehlversuch kostet zusätzlich ca. 1 Sekunde.'),
          el('div', { class: 'row' },
            num('min_password_length', 'Mindestlänge eigener Passwörter', { min: 6, max: 64 })),
          locksBox),
        el('div', { class: 'row end sticky-save' }, saveBtn));
      return;
    }

    // Allgemein & Dateien
    const roleIn = [0, 1, 2].map((x) => el('input', { value: S.me.roles[x], maxlength: 50, 'aria-label': 'Name Rolle ' + x }));
    F.role_names = () => roleIn.map((i) => i.value);
    const createBoxes = [0, 1, 2].map((x) => el('input', { type: 'checkbox', checked: (s.create_roles || []).includes(x) }));
    F.create_roles = () => createBoxes.map((c, i) => (c.checked ? i : null)).filter((x) => x !== null);
    const writeBoxes = [0, 1, 2].map((x) => el('input', { type: 'checkbox', checked: (s.public_write_roles || []).includes(x) }));
    F.public_write_roles = () => writeBoxes.map((c, i) => (c.checked ? i : null)).filter((x) => x !== null);
    const regen = el('button', { class: 'btn btn-ghost btn-sm', onclick: async () => {
      if (!confirm('Neuen Cron-Schlüssel erzeugen? Die alte Cron-Adresse funktioniert dann nicht mehr.')) return;
      await save({ regenerate_cron_key: true });
      viewAdmin('allgemein');
    } }, 'Cron-Schlüssel neu erzeugen');
    box.replaceChildren(
      el('div', { class: 'panel' },
        el('h2', {}, 'Allgemein'),
        el('div', { class: 'row' }, txt('app_name', 'Name der Plattform'), txt('base_url', 'Basis-URL', { placeholder: 'https://pinnwand.schule.de' })),
        el('div', { class: 'row' },
          txt('imprint_url', 'Link zum Impressum', { placeholder: 'https://www.meine-schule.de/impressum' }),
          txt('privacy_url', 'Link zur Datenschutzerklärung', { placeholder: 'https://www.meine-schule.de/datenschutz' })),
        el('p', { class: 'muted small' }, 'Erscheinen auf der Login-Seite und für Gäste auf öffentlichen Pinnwänden.'),
        el('div', { class: 'section-title' }, 'Rollen'),
        el('div', { class: 'row' }, roleIn.map((i, x) => el('label', {}, 'Rolle ' + x, i))),
        el('div', { class: 'field' }, el('span', { class: 'lbl' }, 'Dürfen eigene Pinnwände anlegen und teilen'),
          el('div', { class: 'row' }, createBoxes.map((c, x) => el('label', { class: 'check' }, c, el('span', {}, S.me.roles[x]))))),
        el('div', { class: 'field' }, el('span', { class: 'lbl' }, 'Dürfen öffentliche Schreib-Links für Gäste ohne Konto anlegen'),
          el('div', { class: 'row' }, writeBoxes.map((c, x) => el('label', { class: 'check' }, c, el('span', {}, S.me.roles[x])))),
          el('span', { class: 'muted small' }, 'Gilt zusätzlich zu „anlegen und teilen“. Alle Haken aus = keine Schreib-Links; bestehende Links funktionieren dann nicht mehr.')),
        chk('admins_manage_all_boards', 'Admins dürfen alle Pinnwände verwalten (z. B. zur Moderation)')),
      el('div', { class: 'panel' },
        el('h2', {}, 'Dateien & Links'),
        el('div', { class: 'row' }, num('upload_max_mb', 'Max. Größe je Datei (MB)', { min: 1, max: 512 }),
          el('div', { class: 'field' }, el('span', { class: 'lbl' }, 'Server-Limit (PHP)'), el('span', { class: 'small' }, ov.uploadLimitServer))),
        txt('upload_ext', 'Erlaubte Dateiendungen (mit Komma getrennt)'),
        el('p', { class: 'muted small' }, 'Office (doc, docx, xls, xlsx, ppt, pptx, odt …), PDF, ZIP und Bilder sind voreingestellt. Office- und ZIP-Dateien werden immer als Download ausgeliefert, nie im Browser ausgeführt.'),
        chk('link_previews', 'Link-Vorschau (Titel, Bild) für Links auf Karten laden', 'Der Server ruft die verlinkte Seite einmal ab und speichert Vorschaubild und Titel lokal. YouTube-Videos laden erst nach Klick.')),
      el('div', { class: 'panel' },
        el('h2', {}, 'Nutzerabgleich'),
        chk('sync_deactivate_missing', 'Beim Cron-Abgleich fehlende Konten deaktivieren'),
        chk('sync_overwrite_passwords', 'Beim Cron-Abgleich Startpasswörter auch bei geänderten Passwörtern neu setzen', 'Normalerweise aus lassen.'),
        el('div', { class: 'copyrow' }, el('input', { readonly: true, value: ov.cronUrl, 'aria-label': 'Cron-Adresse' }), regen)),
      el('div', { class: 'row end sticky-save' }, saveBtn));
  }

  /* ------------------------------------------------------------ Start */

  async function init() {
    try {
      S.me = await api('me');
    } catch (e) {
      render(el('div', { class: 'loading' }, 'Server nicht erreichbar: ' + e.message));
      return;
    }
    S.csrf = S.me.csrf;
    window.addEventListener('hashchange', route);
    route();
  }

  window.KW_START = init;
  if (!window.KW_DEFER_START) init();
})();
