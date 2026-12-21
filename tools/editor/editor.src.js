// Kartenwand – Mini-Editor für Kartentexte (Tiptap).
// Erlaubt genau das, was der Server (src/richtext.php) durchlässt:
// Absätze, Listen, Zitat, fett/kursiv/unterstrichen/durchgestrichen, Links.
import { Editor } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import Placeholder from '@tiptap/extension-placeholder';

const h = (tag, attrs = {}, ...kids) => {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (k.startsWith('on')) n.addEventListener(k.slice(2), v);
    else if (v !== false && v != null) n.setAttribute(k, v === true ? '' : v);
  }
  n.append(...kids);
  return n;
};

/**
 * Erzeugt einen Editor in `host`.
 * opts: content (ProseMirror-JSON oder null), placeholder, onFiles(files[]) für eingefügte/abgelegte Dateien,
 *       onChange()
 */
export function createEditor(host, opts = {}) {
  host.classList.add('rte');
  const bar = h('div', { class: 'rte-bar', role: 'toolbar', 'aria-label': 'Textformat' });
  const area = h('div', { class: 'rte-area' });
  const linkBox = h('div', { class: 'rte-link', hidden: true });
  host.append(bar, linkBox, area);

  const filesFrom = (dt) => (dt && dt.files && dt.files.length ? [...dt.files] : []);

  const editor = new Editor({
    element: area,
    content: opts.content || '',
    extensions: [
      StarterKit.configure({
        heading: false, code: false, codeBlock: false, horizontalRule: false,
        link: {
          openOnClick: false, autolink: true, linkOnPaste: true, defaultProtocol: 'https',
          protocols: ['http', 'https', 'mailto'],
          isAllowedUri: (url) => /^(https?:|mailto:)/i.test(url),
          HTMLAttributes: { rel: 'noopener noreferrer nofollow', target: '_blank' },
        },
      }),
      Placeholder.configure({ placeholder: opts.placeholder || 'Text …' }),
    ],
    editorProps: {
      attributes: { class: 'rte-content', 'aria-label': 'Kartentext', 'aria-multiline': 'true', role: 'textbox' },
      handlePaste: (view, ev) => {
        const files = filesFrom(ev.clipboardData);
        if (files.length && opts.onFiles) { opts.onFiles(files); return true; }
        return false;
      },
      handleDrop: (view, ev) => {
        const files = filesFrom(ev.dataTransfer);
        if (files.length && opts.onFiles) { ev.preventDefault(); opts.onFiles(files); return true; }
        return false;
      },
    },
    onUpdate: () => opts.onChange && opts.onChange(),
    onSelectionUpdate: () => sync(),
    onTransaction: () => sync(),
  });

  const buttons = [];
  // Symbole aus assets/icons.js (Lucide); ohne die Datei steht der Buchstabe da.
  const icon = (n, fallback) => (window.KW_ICON ? window.KW_ICON(n) : fallback);
  const btn = (label, title, name, run, cls = '') => {
    const b = h('button', { type: 'button', class: 'rte-btn ' + cls, title, 'aria-label': title, 'aria-pressed': 'false',
      onmousedown: (e) => e.preventDefault(), onclick: run }, label);
    buttons.push([b, name]);
    bar.append(b);
    return b;
  };
  const chain = () => editor.chain().focus();
  btn(icon('bold', 'F'), 'Fett (Strg+B)', 'bold', () => chain().toggleBold().run(), 'b');
  btn(icon('italic', 'K'), 'Kursiv (Strg+I)', 'italic', () => chain().toggleItalic().run(), 'i');
  btn(icon('underline', 'U'), 'Unterstrichen (Strg+U)', 'underline', () => chain().toggleUnderline().run(), 'u');
  btn(icon('strike', 'S'), 'Durchgestrichen', 'strike', () => chain().toggleStrike().run(), 's');
  bar.append(h('span', { class: 'rte-sep' }));
  btn(icon('list', '•'), 'Aufzählung', 'bulletList', () => chain().toggleBulletList().run());
  btn(icon('listOrdered', '1.'), 'Nummerierte Liste', 'orderedList', () => chain().toggleOrderedList().run());
  btn(icon('quote', '„“'), 'Zitat', 'blockquote', () => chain().toggleBlockquote().run());
  bar.append(h('span', { class: 'rte-sep' }));
  btn(icon('link', 'Link'), 'Link setzen (Strg+K)', 'link', () => openLink());

  // Link-Eingabe direkt unter der Werkzeugleiste statt window.prompt
  const linkInput = h('input', { type: 'url', placeholder: 'https://…', 'aria-label': 'Linkadresse' });
  const applyLink = () => {
    let url = linkInput.value.trim();
    if (url && !/^(https?:|mailto:)/i.test(url)) url = 'https://' + url;
    if (url) chain().extendMarkRange('link').setLink({ href: url }).run();
    else chain().extendMarkRange('link').unsetLink().run();
    linkBox.hidden = true;
  };
  linkInput.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') { e.preventDefault(); e.stopPropagation(); applyLink(); }
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); linkBox.hidden = true; editor.commands.focus(); }
  });
  linkBox.append(linkInput,
    h('button', { type: 'button', class: 'btn btn-sm', onclick: applyLink }, 'Übernehmen'),
    h('button', { type: 'button', class: 'btn btn-sm btn-ghost', onclick: () => { linkInput.value = ''; applyLink(); } }, 'Entfernen'));
  function openLink() {
    linkInput.value = editor.getAttributes('link').href || '';
    linkBox.hidden = false;
    linkInput.focus();
    linkInput.select();
  }
  area.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); openLink(); }
  });

  function sync() {
    for (const [b, name] of buttons) {
      const on = editor.isActive(name);
      b.classList.toggle('on', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
    }
  }
  sync();

  return {
    getJSON: () => editor.getJSON(),
    isEmpty: () => editor.isEmpty,
    focus: () => editor.commands.focus('end'),
    destroy: () => editor.destroy(),
  };
}
