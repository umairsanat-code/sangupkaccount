(function () {
  'use strict';

  const STORE_KEY = 'ticketRebranding.defaults.v2';
  const $ = id => document.getElementById(id);
  const pdfjs = window.pdfjsLib || window['pdfjs-dist/build/pdf'];
  pdfjs.GlobalWorkerOptions.workerSrc = 'assets/vendor/pdf.worker.min.js';

  const TEXT_FIELDS = ['agencyName', 'agencyNumber', 'agencyNumber2', 'agencyAddress', 'notes', 'bgColor', 'textColor', 'oldKeywords'];
  const CHECK_FIELDS = ['autoConvert', 'flatten'];
  // Built-in defaults (Planet Sangu Travels). Used until the user saves their own defaults.
  const FACTORY = {
    agencyName: 'Planet Sangu Travels',
    agencyNumber: '+34-631-028-871',
    agencyNumber2: '+34-672-068-148',
    agencyAddress: 'Av. Alfonso XIII-496, 08913 Badalona\nBarcelona, Spain',
    notes: [
      '• Please arrive at the airport at least 3 hours before your departure time.',
      '• Etihad Airways tickets to Pakistan are non-refundable.',
      '• Please reconfirm your ticket at least 2 days before departure; otherwise we cannot be held responsible.',
      '• براہ کرم اپنی روانگی کے وقت سے کم از کم 3 گھنٹے پہلے ایئرپورٹ پہنچیں۔',
      '• پاکستان کے لیے اتحاد ایئرویز کا ٹکٹ ناقابلِ واپسی (نان ریفنڈ ایبل) ہے۔',
      '• براہ کرم روانگی سے کم از کم 2 دن پہلے اپنے ٹکٹ کی تصدیق کر لیں، ورنہ ہم ذمہ دار نہیں ہوں گے۔',
    ].join('\n'),
    bgColor: '#100564',
    textColor: '#ffffff',
    oldKeywords: '',
    logo: window.TR_DEFAULT_LOGO || null,
    autoConvert: true,
    flatten: false,
  };

  const state = { file: null, bytes: null, logo: null, out: null, outUrl: null, view: 'new', busy: false };

  /* ---------------------------------------------------------------- defaults */
  function readStore() {
    try { return JSON.parse(localStorage.getItem(STORE_KEY) || 'null'); } catch (e) { return null; }
  }
  function applySettings(s) {
    s = Object.assign({}, FACTORY, s || {});
    TEXT_FIELDS.forEach(k => { if ($(k)) $(k).value = s[k] || ''; });
    CHECK_FIELDS.forEach(k => { $(k).checked = !!s[k]; });
    $('bgColor').value = normHex(s.bgColor) || FACTORY.bgColor;
    $('textColor').value = normHex(s.textColor) || FACTORY.textColor;
    $('bgColorHex').value = $('bgColor').value;
    $('textColorHex').value = $('textColor').value;
    setLogo(s.logo || null);
    paintSwatch();
  }
  function collect() {
    const s = {};
    TEXT_FIELDS.forEach(k => { s[k] = $(k).value; });
    CHECK_FIELDS.forEach(k => { s[k] = $(k).checked; });
    s.logo = state.logo;
    return s;
  }
  $('saveDefaults').addEventListener('click', () => {
    try {
      localStorage.setItem(STORE_KEY, JSON.stringify(collect()));
      toast('Defaults saved. They will load automatically next time.');
    } catch (e) {
      toast('Could not save – the logo may be too large, or your browser blocks storage.');
    }
  });
  $('clearDefaults').addEventListener('click', () => {
    if (!confirm('Restore the original Planet Sangu Travels defaults? Your saved defaults in this browser will be removed.')) return;
    try { localStorage.removeItem(STORE_KEY); } catch (e) { /* ignore */ }
    applySettings(null);
    toast('Original Planet Sangu Travels defaults restored.');
  });

  /* ---------------------------------------------------------------- colours */
  function normHex(v) {
    v = String(v || '').trim().toLowerCase();
    if (!v.startsWith('#')) v = '#' + v;
    if (/^#[0-9a-f]{3}$/.test(v)) v = '#' + v.slice(1).split('').map(c => c + c).join('');
    return /^#[0-9a-f]{6}$/.test(v) ? v : null;
  }
  function paintSwatch() {
    $('swatch').style.background = $('bgColor').value;
    $('swatch').style.color = $('textColor').value;
    const n = $('agencyName').value.trim();
    $('swatch').querySelector('b').textContent = n || 'Your Agency';
  }
  [['bgColor', 'bgColorHex'], ['textColor', 'textColorHex']].forEach(([c, h]) => {
    $(c).addEventListener('input', () => { $(h).value = $(c).value; paintSwatch(); });
    $(h).addEventListener('input', () => { const v = normHex($(h).value); if (v) { $(c).value = v; paintSwatch(); } });
    $(h).addEventListener('blur', () => { $(h).value = $(c).value; });
  });
  $('agencyName').addEventListener('input', paintSwatch);

  /* ---------------------------------------------------------------- logo */
  function setLogo(dataUrl) {
    state.logo = dataUrl;
    const box = $('logoPreview');
    box.innerHTML = '';
    if (dataUrl) {
      const img = new Image();
      img.alt = 'Agency logo';
      img.src = dataUrl;
      box.appendChild(img);
    } else {
      box.innerHTML = '<span>No logo</span>';
    }
    $('logoRemove').hidden = !dataUrl;
  }
  $('logo').addEventListener('change', async e => {
    const f = e.target.files[0];
    e.target.value = '';
    if (!f) return;
    try { setLogo(await normaliseLogo(f)); }
    catch (err) { toast('That image could not be read. Please use PNG or JPG.'); }
  });
  $('logoRemove').addEventListener('click', () => setLogo(null));

  // Re-encode any image (png/jpg/webp/svg/gif) to a compact PNG (max 700 px), trimmed of empty borders
  function normaliseLogo(file) {
    return new Promise((resolve, reject) => {
      const url = URL.createObjectURL(file);
      const img = new Image();
      img.onload = () => {
        try {
          let w = img.naturalWidth || 600, h = img.naturalHeight || 600;
          const k = Math.min(1, 700 / Math.max(w, h));
          w = Math.max(1, Math.round(w * k)); h = Math.max(1, Math.round(h * k));
          const c = document.createElement('canvas');
          c.width = w; c.height = h;
          const ctx = c.getContext('2d');
          ctx.drawImage(img, 0, 0, w, h);
          const t = trim(ctx, w, h);
          const o = document.createElement('canvas');
          o.width = t.w; o.height = t.h;
          o.getContext('2d').drawImage(c, t.x, t.y, t.w, t.h, 0, 0, t.w, t.h);
          URL.revokeObjectURL(url);
          resolve(o.toDataURL('image/png'));
        } catch (e) { reject(e); }
      };
      img.onerror = () => { URL.revokeObjectURL(url); reject(new Error('bad image')); };
      img.src = url;
    });
  }
  function trim(ctx, w, h) {
    const d = ctx.getImageData(0, 0, w, h).data;
    let x0 = w, y0 = h, x1 = -1, y1 = -1;
    for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) {
      const i = (y * w + x) * 4;
      const blank = d[i + 3] < 10 || (d[i] > 248 && d[i + 1] > 248 && d[i + 2] > 248);
      if (!blank) { if (x < x0) x0 = x; if (x > x1) x1 = x; if (y < y0) y0 = y; if (y > y1) y1 = y; }
    }
    if (x1 < 0) return { x: 0, y: 0, w, h };
    const p = 2;
    x0 = Math.max(0, x0 - p); y0 = Math.max(0, y0 - p); x1 = Math.min(w - 1, x1 + p); y1 = Math.min(h - 1, y1 + p);
    return { x: x0, y: y0, w: x1 - x0 + 1, h: y1 - y0 + 1 };
  }

  /* ---------------------------------------------------------------- ticket */
  const drop = $('drop');
  drop.addEventListener('click', () => $('ticket').click());
  drop.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); $('ticket').click(); } });
  ['dragenter', 'dragover'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.add('over'); }));
  ['dragleave', 'drop'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.remove('over'); }));
  drop.addEventListener('drop', e => { const f = e.dataTransfer.files[0]; if (f) pickTicket(f); });
  // allow dropping anywhere on the page
  window.addEventListener('dragover', e => e.preventDefault());
  window.addEventListener('drop', e => { e.preventDefault(); const f = e.dataTransfer && e.dataTransfer.files[0]; if (f && !drop.contains(e.target)) pickTicket(f); });
  $('ticket').addEventListener('change', e => { const f = e.target.files[0]; e.target.value = ''; if (f) pickTicket(f); });

  async function pickTicket(file) {
    if (!/\.pdf$/i.test(file.name) && file.type !== 'application/pdf') return toast('Please select a PDF ticket.');
    state.file = file;
    state.bytes = new Uint8Array(await file.arrayBuffer());
    drop.classList.add('has-file');
    $('dropTitle').textContent = file.name;
    $('dropSub').textContent = (file.size / 1024).toFixed(0) + ' KB · click to change';
    if (!state.busy) resetOutput();
    if ($('autoConvert').checked && $('agencyName').value.trim()) convert();
    else if (!$('agencyName').value.trim()) { setStatus('Enter your agency name, then click Convert ticket.'); $('agencyName').focus(); }
    else setStatus('Ticket ready. Click Convert ticket.');
  }

  /* ---------------------------------------------------------------- convert */
  $('form').addEventListener('submit', e => { e.preventDefault(); convert(); });

  async function convert() {
    if (state.busy) { state.again = true; return; } // re-run once the current job ends
    state.again = false;
    if (!state.bytes) { toast('Select a ticket PDF first.'); return drop.focus(); }
    const s = collect();
    if (!s.agencyName.trim()) { toast('Agency Name is required.'); return $('agencyName').focus(); }
    state.busy = true;
    $('convert').disabled = true;
    $('convert').classList.add('busy');
    resetOutput();
    try {
      setStatus('Reading the ticket…', true);
      const model = await TicketEngine.analyze(state.bytes);
      setStatus('Detecting the old agency branding…', true);
      const plan = TicketEngine.plan(model, s);
      setStatus('Applying your branding…', true);
      const res = await TicketEngine.rebrand(state.bytes, model, plan, s);
      let bytes = res.bytes;
      if (s.flatten) {
        setStatus('Flattening pages (secure output)…', true);
        bytes = await TicketEngine.flatten(bytes);
      }
      state.out = bytes;
      const blob = new Blob([bytes], { type: 'application/pdf' });
      state.outUrl = URL.createObjectURL(blob);
      const dl = $('download');
      dl.href = state.outUrl;
      dl.download = outName(state.file.name, s.agencyName);
      dl.classList.remove('disabled');
      dl.removeAttribute('aria-disabled');
      $('openPdf').disabled = false;
      $('tabNew').disabled = $('tabOld').disabled = false;
      renderReport(plan, res, s, model);
      setStatus('');
      await showView('new');
      model.doc.destroy();
    } catch (err) {
      console.error(err);
      setStatus('Could not convert this file: ' + (err && err.message ? err.message : err) + '. Make sure it is a valid, unlocked PDF ticket.', false, true);
    } finally {
      state.busy = false;
      $('convert').disabled = false;
      $('convert').classList.remove('busy');
      if (state.again) convert();
    }
  }

  function outName(orig, agency) {
    const base = orig.replace(/\.pdf$/i, '')
      .replace(/\s+-\s+\S+@\S+\s+-\s+(Gmail|Outlook|Yahoo Mail|Mail)$/i, '') // title of a webmail print: "… - me@x.com - Gmail"
      .replace(/[\s_–—-]+$/, '');
    const slug = agency.trim().replace(/[^\w\- ]+/g, '').replace(/\s+/g, '-').slice(0, 40);
    return `${base}${slug ? ' - ' + slug : ''}.pdf`;
  }

  function resetOutput() {
    if (state.outUrl) URL.revokeObjectURL(state.outUrl);
    state.out = null; state.outUrl = null;
    const dl = $('download');
    dl.removeAttribute('href');
    dl.classList.add('disabled');
    dl.setAttribute('aria-disabled', 'true');
    $('openPdf').disabled = true;
    $('report').hidden = true;
  }

  /* ---------------------------------------------------------------- report */
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  function renderReport(plan, res, s, model) {
    const rows = [];
    rows.push(['Format detected', esc(plan.profile.name)]);
    const removed = [...new Map(plan.removed.filter(r => r.text).map(r => [r.text, r])).values()];
    rows.push(['Old branding replaced', removed.length
      ? '<div class="chips">' + removed.map(r => `<span class="chip" title="${esc(r.text)}">${esc(r.text)}</span>`).join('') + '</div>'
      : '<span>Nothing recognised – new header added in free space where possible.</span>']);
    const added = ['Header with ' + (s.logo ? 'logo, ' : '') + 'name' + (s.agencyAddress.trim() ? ', address' : '') + ([s.agencyNumber, s.agencyNumber2].filter(n => n.trim()).length === 2 ? ', 2 numbers' : (s.agencyNumber.trim() || s.agencyNumber2.trim()) ? ', number' : '')];
    if (s.notes.trim()) added.push(res.footerPages.length ? `notes footer on page ${res.footerPages.join(', ')}` : 'notes footer');
    if (res.addedPage) added.push('an extra notes page at the end (last page was full)');
    rows.push(['New branding', esc(added.join(' · '))]);
    const gone = [];
    if (res.hiddenTextRemoved) gone.push('the old text under the new branding (search and copy no longer find it)');
    if (res.hiddenImagesRemoved) gone.push(`${res.hiddenImagesRemoved} old logo image${res.hiddenImagesRemoved > 1 ? 's' : ''}`);
    if (res.linksRemoved) gone.push(`${res.linksRemoved} old link${res.linksRemoved > 1 ? 's' : ''} (address / phone / website)`);
    if (s.flatten) gone.push('all selectable text (secure output: pages are images)');
    if (gone.length) rows.push(['Removed from the file', esc(gone.join(' · '))]);
    rows.push(['Ticket data', `<span class="ok">✓ ${plan.protectedCount} passenger / flight text items kept exactly as they were, none covered</span>`, 'safe']);
    plan.warnings.forEach(w => rows.push(['Note', esc(w), 'warnrow']));
    if (res.raster) rows.push(['Note', 'This PDF is protected, so pages were rebuilt as images.', 'warnrow']);
    if (res.hiddenTextLeft && !s.flatten) rows.push(['Note', 'Some old text under the new branding could not be taken out of this PDF. It is hidden, but a search could still find it: tick Advanced → Secure output to remove it completely.', 'warnrow']);
    $('report').innerHTML = rows.map(([k, v, cls]) => `<div class="row ${cls || ''}"><div class="k">${k}</div><div class="v">${v}</div></div>`).join('');
    $('report').hidden = false;
  }

  /* ---------------------------------------------------------------- preview */
  $('tabNew').addEventListener('click', () => showView('new'));
  $('tabOld').addEventListener('click', () => showView('old'));
  $('openPdf').addEventListener('click', () => { if (state.outUrl) window.open(state.outUrl, '_blank', 'noopener'); });

  let renderToken = 0;
  async function showView(which) {
    state.view = which;
    $('tabNew').classList.toggle('active', which === 'new');
    $('tabOld').classList.toggle('active', which === 'old');
    $('tabNew').setAttribute('aria-selected', which === 'new');
    $('tabOld').setAttribute('aria-selected', which === 'old');
    const bytes = which === 'new' ? state.out : state.bytes;
    if (!bytes) return;
    const token = ++renderToken;
    const wrap = $('pages');
    const doc = await pdfjs.getDocument({ data: bytes.slice(0), isEvalSupported: false }).promise;
    const frag = document.createDocumentFragment();
    const dpr = Math.min(window.devicePixelRatio || 1, 2);
    const cssW = Math.min(820, wrap.clientWidth - 32);
    for (let p = 1; p <= doc.numPages; p++) {
      const page = await doc.getPage(p);
      const base = page.getViewport({ scale: 1 });
      const vp = page.getViewport({ scale: (cssW / base.width) * dpr });
      const c = document.createElement('canvas');
      c.width = Math.floor(vp.width); c.height = Math.floor(vp.height);
      await page.render({ canvasContext: c.getContext('2d'), viewport: vp, intent: 'print' }).promise;
      if (token !== renderToken) { doc.destroy(); return; }
      const d = document.createElement('div');
      d.className = 'pg';
      d.appendChild(c);
      const tag = document.createElement('span');
      tag.textContent = `Page ${p} / ${doc.numPages}`;
      d.appendChild(tag);
      frag.appendChild(d);
    }
    wrap.innerHTML = '';
    wrap.appendChild(frag);
    doc.destroy();
  }

  /* ---------------------------------------------------------------- ui helpers */
  function setStatus(msg, spin, error) {
    const el = $('status');
    if (!msg) { el.hidden = true; return; }
    el.hidden = false;
    el.className = 'status' + (error ? ' error' : '');
    el.innerHTML = (spin ? '<span class="spinner"></span>' : '') + '<span></span>';
    el.lastChild.textContent = msg;
  }
  let toastTimer;
  function toast(msg) {
    const t = $('toast');
    t.textContent = msg;
    t.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { t.hidden = true; }, 3200);
  }

  // test hook (used for automated checks)
  window.TicketApp = { pickTicket, convert };

  applySettings(readStore());
})();
