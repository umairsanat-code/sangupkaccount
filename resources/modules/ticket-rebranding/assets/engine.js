/*
 * Ticket Rebranding Engine
 * ------------------------------------------------------------------
 * Runs 100% in the browser. Nothing is uploaded anywhere.
 *
 * How it works
 *  1. analyze()  – pdf.js reads every text item, image and vector shape with
 *                  its exact position on every page.
 *  2. plan()     – a format profile (ViewTrip, Sabre, agency portal, GDS text,
 *                  or a generic fallback) decides which elements are the OLD
 *                  agency branding. Everything else is PROTECTED ticket data.
 *  3. safety     – every area we are about to paint is checked against every
 *                  protected text item and image. Any area that would touch
 *                  passenger / flight data is dropped and reported.
 *  4. rebrand()  – pdf-lib ADDS new layers on top of the original pages
 *                  (cover old branding, draw new header, blocks, footer).
 *                  The only change inside the original pages: the old
 *                  agency's own text under the covers is taken out (so a
 *                  search or copy cannot find it). Every other glyph stays
 *                  byte-for-byte the same and in the same place.
 */
(function (root) {
  'use strict';

  const ASC = 0.8;   // ascent ratio used to build text boxes
  const DESC = 0.22; // descent ratio

  const BRAND_WORDS = /\b(travels?|tours?|viajes|agency|agencia|agenzia|reisen|voyages?|turismo|tourism|holidays?|ticketing|travel\s+agent)\b/i;
  const CONTACT_RE = /(@|www\.|https?:\/\/|\btel\b|\btelephone\b|\bphone\b|\btel[eé]fono\b|\bm[oó]vil\b|\bmobile\b|\bwhatsapp\b|\+\d[\d\s-]{6,}|\b\d{9,}\b)/i;
  const PNR_LIKE = /\b(?=[A-Z0-9]*\d)(?=[A-Z0-9]*[A-Z])[A-Z0-9]{5,8}\b/;

  const lib = () => root.pdfjsLib || root['pdfjs-dist/build/pdf'];

  /* ------------------------------------------------------------ geometry */
  const overlaps = (a, b, tol = 0.8) =>
    a.x < b.right - tol && b.x < a.right - tol && a.top < b.bottom - tol && b.top < a.bottom - tol;
  const inside = (a, b, tol = 1) =>
    a.x >= b.x - tol && a.right <= b.right + tol && a.top >= b.top - tol && a.bottom <= b.bottom + tol;
  function union(list) {
    if (!list.length) return null;
    return {
      x: Math.min(...list.map(e => e.x)),
      right: Math.max(...list.map(e => e.right)),
      top: Math.min(...list.map(e => e.top)),
      bottom: Math.max(...list.map(e => e.bottom)),
    };
  }
  const padRect = (r, px, py = px) => ({ x: r.x - px, right: r.right + px, top: r.top - py, bottom: r.bottom + py });
  const W = r => r.right - r.x;
  const Hh = r => r.bottom - r.top;
  const sharedArea = (a, b) => Math.max(0, Math.min(a.right, b.right) - Math.max(a.x, b.x)) * Math.max(0, Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top));
  const clamp = (v, a, b) => Math.max(a, Math.min(b, v));

  /* ------------------------------------------------------------ colours */
  function hexToRgb01(hex) {
    const h = String(hex || '#000000').replace('#', '');
    const f = h.length === 3 ? h.split('').map(c => c + c).join('') : h.padEnd(6, '0');
    return [0, 2, 4].map(i => parseInt(f.substr(i, 2), 16) / 255);
  }
  function luminance([r, g, b]) {
    const c = v => (v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4));
    return 0.2126 * c(r) + 0.7152 * c(g) + 0.0722 * c(b);
  }
  function contrast(a, b) {
    const la = luminance(a), lb = luminance(b);
    return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
  }

  /* ============================================================ ANALYZE */
  async function analyze(bytes, opts = {}) {
    const pdfjs = lib();
    const doc = await pdfjs.getDocument({ data: bytes.slice(0), isEvalSupported: false }).promise;
    const pages = [];
    let uid = 0;
    const O = pdfjs.OPS;
    const IMG_OPS = new Set([O.paintImageXObject, O.paintInlineImageXObject, O.paintImageMaskXObject,
      O.paintImageXObjectRepeat, O.paintSolidColorImageMask, O.paintInlineImageXObjectGroup,
      O.paintImageMaskXObjectGroup, O.paintImageMaskXObjectRepeat].filter(v => v !== undefined));
    const PAINT_OPS = new Set([O.stroke, O.closeStroke, O.fill, O.eoFill, O.fillStroke, O.eoFillStroke,
      O.closeFillStroke, O.closeEOFillStroke].filter(v => v !== undefined));

    for (let p = 1; p <= doc.numPages; p++) {
      const page = await doc.getPage(p);
      const vp = page.getViewport({ scale: 1 });
      const pw = vp.width, ph = vp.height;
      const items = [], images = [], paths = [];

      const tc = await page.getTextContent();
      for (const it of tc.items) {
        if (!it.str || !it.str.trim()) continue;
        const t = pdfjs.Util.transform(vp.transform, it.transform);
        const size = Math.hypot(t[2], t[3]) || it.height || 8;
        const x = t[4], base = t[5];
        const w = Math.max(it.width * vp.scale, 0.5);
        items.push({ id: 't' + uid++, kind: 'text', page: p - 1, str: it.str, x, right: x + w,
          top: base - size * ASC, bottom: base + size * DESC, base, size });
      }

      const ol = await page.getOperatorList();
      let ctm = vp.transform.slice();
      const stack = [];
      const tp = (m, x, y) => [m[0] * x + m[2] * y + m[4], m[1] * x + m[3] * y + m[5]];
      const box = (m, x0, y0, x1, y1) => {
        const pts = [tp(m, x0, y0), tp(m, x1, y0), tp(m, x0, y1), tp(m, x1, y1)];
        const xs = pts.map(q => q[0]), ys = pts.map(q => q[1]);
        return { x: Math.min(...xs), right: Math.max(...xs), top: Math.min(...ys), bottom: Math.max(...ys) };
      };
      for (let k = 0; k < ol.fnArray.length; k++) {
        const fn = ol.fnArray[k], a = ol.argsArray[k];
        if (fn === O.save) stack.push(ctm.slice());
        else if (fn === O.restore) { if (stack.length) ctm = stack.pop(); }
        else if (fn === O.transform) ctm = pdfjs.Util.transform(ctm, a);
        else if (fn === O.paintFormXObjectBegin) { stack.push(ctm.slice()); if (a && a[0]) ctm = pdfjs.Util.transform(ctm, a[0]); }
        else if (fn === O.paintFormXObjectEnd) { if (stack.length) ctm = stack.pop(); }
        else if (IMG_OPS.has(fn)) {
          const b = box(ctm, 0, 0, 1, 1);
          images.push({ id: 'i' + uid++, kind: 'image', page: p - 1, ...b });
        } else if (fn === O.constructPath) {
          const mm = a && a[2];
          const next = ol.fnArray[k + 1];
          if (!mm || !PAINT_OPS.has(next) || !mm.every(Number.isFinite)) continue;
          const b = box(ctm, mm[0], mm[2], mm[1], mm[3]);
          if (W(b) * Hh(b) > pw * ph * 0.8) continue; // page backgrounds
          paths.push({ id: 'p' + uid++, kind: 'path', page: p - 1, ...b });
        }
      }

      const lines = buildLines(items);
      let pixels = null;
      if (opts.render !== false && typeof document !== 'undefined') {
        try {
          const c = document.createElement('canvas');
          c.width = Math.ceil(pw); c.height = Math.ceil(ph);
          const ctx = c.getContext('2d', { willReadFrequently: true });
          await page.render({ canvasContext: ctx, viewport: vp, intent: 'print' }).promise;
          pixels = ctx.getImageData(0, 0, c.width, c.height);
        } catch (e) { pixels = null; }
      }
      pages.push({ index: p - 1, W: pw, H: ph, vp, items, images, paths, lines, pixels });
    }
    const fullText = pages.map(pg => pg.lines.map(l => l.text).join('\n')).join('\n');
    return { doc, pages, numPages: doc.numPages, fullText };
  }

  function buildLines(items) {
    const sorted = items.slice().sort((a, b) => a.base - b.base || a.x - b.x);
    const lines = [];
    for (const it of sorted) {
      const L = lines[lines.length - 1];
      if (L && Math.abs(it.base - L.base) <= Math.max(1.5, Math.min(it.size, L.size) * 0.35)) L.items.push(it);
      else lines.push({ base: it.base, size: it.size, items: [it] });
    }
    for (const L of lines) {
      L.items.sort((a, b) => a.x - b.x);
      L.segs = [];
      let seg = null;
      for (const it of L.items) {
        const gap = seg ? it.x - seg.right : 0;
        if (!seg || gap > Math.max(14, it.size * 1.6)) {
          seg = { items: [], text: '', x: it.x, right: it.right, top: it.top, bottom: it.bottom, size: it.size, page: it.page };
          L.segs.push(seg);
        } else if (gap > it.size * 0.2 && !/\s$/.test(seg.text) && !/^\s/.test(it.str)) seg.text += ' ';
        seg.items.push(it);
        seg.text += it.str;
        seg.right = Math.max(seg.right, it.right);
        seg.top = Math.min(seg.top, it.top);
        seg.bottom = Math.max(seg.bottom, it.bottom);
        seg.size = Math.max(seg.size, it.size);
      }
      L.segs.forEach(s => (s.text = s.text.replace(/\s+/g, ' ').trim()));
      L.text = L.segs.map(s => s.text).join('   ');
      Object.assign(L, union(L.items));
    }
    return lines;
  }

  /* ============================================================ PLAN */
  function newPlan(model, profile) {
    return { profile, branding: new Set(), erase: [], boxes: [], removed: [], warnings: [], pageNumbers: false };
  }
  function brandEls(plan, els) { els.forEach(e => plan.branding.add(e.id)); }
  function brandSeg(plan, seg) {
    brandEls(plan, seg.items);
    plan.removed.push({ page: seg.page, text: seg.text });
  }
  function eraseSeg(plan, seg) {
    brandSeg(plan, seg);
    plan.erase.push({ page: seg.page, rect: padRect(seg, 1.5, 1) });
  }
  const contentBounds = pg => {
    const u = union([...pg.items, ...pg.images].filter(e => W(e) < pg.W * 0.98));
    return u ? { left: clamp(u.x, 12, pg.W / 3), right: clamp(u.right, pg.W * 0.66, pg.W - 12) } : { left: 24, right: pg.W - 24 };
  };

  // cluster of elements at the very top of the page
  function topCluster(pg, maxGap = 22) {
    const els = [...pg.items, ...pg.images].filter(e => Hh(e) > 0.5 && W(e) < pg.W * 0.95).sort((a, b) => a.top - b.top);
    const cluster = [];
    let maxB = -Infinity;
    for (const e of els) {
      if (cluster.length && e.top - maxB > maxGap) break;
      cluster.push(e);
      maxB = Math.max(maxB, e.bottom);
    }
    const rest = [...pg.items, ...pg.images, ...pg.paths].filter(e => !cluster.includes(e) && e.top >= maxB - 1);
    const nextTop = rest.length ? Math.min(...rest.map(e => e.top)) : pg.H;
    return { cluster, bottom: maxB, nextTop };
  }

  /* ---- Profile: Travelport ViewTrip (browser-printed) */
  function planViewTrip(m, plan) {
    for (const pg of m.pages) {
      for (const line of pg.lines) {
        if (line.bottom < 34) line.segs.filter(s => /viewtrip|travelport/i.test(s.text)).forEach(s => eraseSeg(plan, s));
        if (line.top > pg.H - 70 && /viewtrip|travelport|https?:\/\//i.test(line.text)) {
          line.segs.forEach(s => {
            eraseSeg(plan, s);
            if (/^page \d+ of \d+$/i.test(s.text)) plan.removed.pop(); // page numbers are redrawn, not removed
          });
          plan.pageNumbers = true;
        }
        line.segs.filter(s => /©\s*\d{4}\s*travelport/i.test(s.text) && !plan.branding.has(s.items[0].id)).forEach(s => eraseSeg(plan, s));
      }
    }
    // the blue ViewTrip banner on page 1
    const pg = m.pages[0];
    const bannerEls = [...pg.paths, ...pg.images].filter(e => e.top < 120 && W(e) > 250 && Hh(e) > 18);
    let banner = union(bannerEls);
    if (banner) {
      [...pg.paths, ...pg.images, ...pg.items].filter(e => inside(e, banner, 1)).forEach(e => plan.branding.add(e.id));
      plan.removed.push({ page: 0, text: '[ViewTrip banner / logo]' });
      plan.boxes.push({ page: 0, rect: banner, type: 'header' });
    } else {
      const first = pg.lines.find(l => l.top > 34);
      if (first && first.top - 40 > 30) plan.boxes.push({ page: 0, rect: { x: 35, right: pg.W - 35, top: 38, bottom: first.top - 8 }, type: 'header' });
    }
    // agency contact block in the "Help" section
    for (const p of m.pages) {
      const idx = p.lines.findIndex(l => /your reservation code/i.test(l.text));
      if (idx < 0) continue;
      const block = [];
      let prev = p.lines[idx];
      for (let j = idx + 1; j < p.lines.length; j++) {
        const l = p.lines[j];
        if (l.items.some(it => plan.branding.has(it.id))) break; // reached print chrome
        if (l.top - prev.bottom > 24) break;
        block.push(l);
        prev = l;
      }
      if (!block.length) continue;
      block.forEach(l => l.segs.forEach(s => brandSeg(plan, s)));
      const r = padRect(union(block), 2, 2);
      r.right = Math.min(p.W - 35, Math.max(r.right, r.x + 260));
      plan.boxes.push({ page: p.index, rect: r, type: 'block', size: block[0].size });
    }
  }

  /* ---- Profile: Sabre Virtually There */
  function planSabre(m, plan) {
    const pg = m.pages[0];
    const banners = pg.images.filter(im => im.top < pg.H * 0.2 && W(im) > 150);
    if (banners.length) {
      brandEls(plan, banners);
      plan.removed.push({ page: 0, text: '[Sabre "virtually there" banner + logo]' });
      plan.boxes.push({ page: 0, rect: union(banners), type: 'header' });
    }
    for (const p of m.pages) for (const l of p.lines) for (const s of l.segs)
      if (/virtually\s*there|sabre/i.test(s.text) && !plan.branding.has(s.items[0].id)) eraseSeg(plan, s);
  }

  /* ---- Profile: agency booking portal (logo + agency details at top) */
  function planPortal(m, plan) {
    const pg = m.pages[0];
    const tc = topCluster(pg);
    if (!tc.cluster.length || tc.bottom > pg.H * 0.2) return planGeneric(m, plan);
    brandEls(plan, tc.cluster);
    pg.lines.forEach(l => l.segs.forEach(s => { if (s.items.every(it => plan.branding.has(it.id))) plan.removed.push({ page: 0, text: s.text }); }));
    if (tc.cluster.some(e => e.kind === 'image')) plan.removed.push({ page: 0, text: '[old agency logo]' });
    const cb = contentBounds(pg);
    const top = Math.max(8, Math.min(...tc.cluster.map(e => e.top)) - 12);
    const bottom = Math.max(tc.bottom + 4, Math.min(tc.bottom + 16, tc.nextTop - 8));
    plan.boxes.push({ page: 0, rect: { x: cb.left, right: cb.right, top, bottom }, type: 'header' });
  }

  /* ---- Profile: GDS plain-text itinerary (Amadeus / Galileo) */
  function planGds(m, plan) {
    const pg = m.pages[0];
    let stop = pg.lines.findIndex(l => /^(FLIGHT|VUELO|VOL|FLUG|HOTEL|CAR|ITINERARY)\b/i.test(l.text.trim()) || /^-{5,}/.test(l.text.trim()));
    if (stop < 0) stop = Math.min(pg.lines.length, 8);
    const head = pg.lines.slice(0, stop).filter(l => l.top < pg.H * 0.3);
    const segs = head.flatMap(l => l.segs);
    const right = segs.filter(s => s.x > pg.W * 0.35);
    const colX = right.length ? Math.min(...right.map(s => s.x)) : pg.W * 0.45;
    const left = segs.filter(s => s.right <= colX - 4);
    if (!left.length) return planGeneric(m, plan);
    left.forEach(s => brandSeg(plan, s));
    const u = union(left);
    const r = { x: u.x - 5, top: u.top - 5, bottom: u.bottom + 5, right: Math.max(u.right + 5, colX - 10) };
    plan.boxes.push({ page: 0, rect: r, type: 'header' });
    planGdsSignOff(m, plan);
  }

  // The old agency's sign-off under the itinerary (e.g. "TRAVEL EMISSION", or its phone / e-mail on the
  // last lines): replaced by the new agency's name or number. Only lines after the last itinerary line.
  const ITINERARY_LINE = /\b(VUELO|FLIGHT|VOL|SALIDA|LLEGADA|DEPART\w*|ARRIV\w*|TERMINAL|EQUIPO|EQUIPMENT|RESERVA|RESERVATION|LOCALIZADOR|EQUIPAJE|BAGGAGE|COMIDA|MEAL|DURACION|DURATION|OPERADO|OPERATED|PARADAS?|STOPS?|ASIENTO|SEAT|BILLETE|TICKET|TARIFA|FARE|TASAS|TAX(ES)?|TOTAL|PASAJERO|PASSENGER|ITINERARIO|ITINERARY|CLASE|CLASS)\b|\d{1,2}:\d{2}/i;
  function planGdsSignOff(m, plan) {
    const pg = m.pages[m.pages.length - 1];
    const mine = l => l.items.every(it => plan.branding.has(it.id));
    let lastData = -1;
    pg.lines.forEach((l, i) => { if (!mine(l) && ITINERARY_LINE.test(l.text)) lastData = i; });
    if (lastData < 0) return;
    for (const l of pg.lines.slice(lastData + 1)) {
      if (mine(l)) continue;
      for (const s of l.segs) {
        const contact = CONTACT_RE.test(s.text);
        if (!contact && !BRAND_WORDS.test(s.text)) continue;
        if (PNR_LIKE.test(s.text.replace(CONTACT_RE, ' '))) continue; // carries booking data
        eraseSeg(plan, s);
        plan.boxes.push({ page: pg.index, rect: padRect(s, 1.5, 1), type: 'text', role: contact ? 'number' : 'name', size: s.size });
      }
    }
  }

  /* ---- Profile: unknown layout */
  function planGeneric(m, plan) {
    const pg = m.pages[0];
    const tc = topCluster(pg, 26);
    const limit = pg.H * 0.22;
    const lines = pg.lines.filter(l => l.items.some(it => tc.cluster.includes(it)) && l.bottom < limit);
    const segs = lines.flatMap(l => l.segs).filter(s => (BRAND_WORDS.test(s.text) || CONTACT_RE.test(s.text)) && !PNR_LIKE.test(s.text.replace(CONTACT_RE, '')));
    const imgs = segs.length ? tc.cluster.filter(e => e.kind === 'image' && W(e) < pg.W * 0.5 && e.bottom < limit) : [];
    if (segs.length || imgs.length) {
      segs.forEach(s => brandSeg(plan, s));
      brandEls(plan, imgs);
      if (imgs.length) plan.removed.push({ page: 0, text: '[old logo]' });
      const r = padRect(union([...segs, ...imgs]), 4, 4);
      plan.boxes.push({ page: 0, rect: r, type: 'header' });
    } else {
      plan.warnings.push('Could not recognise old agency branding automatically. Add old agency words under "Advanced" to help detection.');
      const firstTop = Math.min(...[...pg.items, ...pg.images].map(e => e.top), pg.H);
      if (firstTop > 46) {
        const cb = contentBounds(pg);
        plan.boxes.push({ page: 0, rect: { x: cb.left, right: cb.right, top: 10, bottom: Math.min(firstTop - 6, 90) }, type: 'header' });
      }
    }
  }

  function isGdsText(m) {
    const t = m.fullText;
    return /CODIGO DE RES|RECORD LOCATOR|BOOKING REF|RESERVATION NUMBER|LOCALIZADOR|C[OÓ]DIGO DE RESERVA/i.test(t) &&
      /(^|\n)\s*(FLIGHT|VUELO|VOL)\b/i.test(t);
  }

  const PROFILES = [
    { id: 'viewtrip', name: 'Travelport ViewTrip itinerary', test: m => /viewtrip|travelport/i.test(m.fullText), plan: planViewTrip },
    { id: 'sabre', name: 'Sabre "Virtually There" itinerary', test: m => /AIRLINE RESERVATION CODE/i.test(m.fullText) && /PREPARED FOR/i.test(m.fullText), plan: planSabre },
    { id: 'portal', name: 'Agency booking-portal e-ticket', test: m => /Agente de viajes|Datos pasajeros|Datos de vuelo|Travel agent\b|Passenger details/i.test(m.fullText), plan: planPortal },
    { id: 'gds', name: 'GDS text itinerary (Amadeus / Galileo style)', test: isGdsText, plan: planGds },
    { id: 'generic', name: 'Unknown layout – smart detection', test: () => true, plan: planGeneric },
  ];

  /* ---- Browser print header / footer
   * A ticket printed from a browser or webmail (Gmail, Outlook, …) gets a small header and footer in the
   * page margins: date & time, the page title (e-mail subject + mailbox), the web address and "1/2".
   * They are covered on every page (the page numbers are redrawn), and the format profiles below work on a
   * copy of the pages without them, so they can't hide the old agency block or fill the footer space. */
  const DATE_TIME = /\b\d{1,4}[/.-]\d{1,2}[/.-]\d{1,4},?\s+\d{1,2}:\d{2}(:\d{2})?(\s?[ap]\.?\s?m\.?)?/i;
  const WEB_ADDRESS = /(https?:\/\/|file:\/\/|about:blank|\bwww\.)/i;
  const PAGE_COUNT = /^(page\s+|p[aá]gina\s+)?\d{1,3}\s*(\/|of|de|von)\s*\d{1,3}$/i;
  function printChrome(m, plan) {
    const ids = new Set();
    for (const pg of m.pages) {
      for (const l of pg.lines) {
        const header = l.bottom <= 30, footer = l.top >= pg.H - 30;
        if (!(header || footer) || l.size > 9.5) continue;
        const texts = l.segs.map(s => s.text.trim());
        if (!texts.some(t => DATE_TIME.test(t) || WEB_ADDRESS.test(t) || PAGE_COUNT.test(t))) continue;
        l.items.forEach(it => ids.add(it.id));
        brandEls(plan, l.items);
        l.segs.forEach(s => plan.erase.push({ page: pg.index, rect: padRect(s, 1.5, 1) }));
        plan.removed.push({ page: pg.index, text: header ? '[browser print header: date, page title]' : '[browser print footer: web address, page number]' });
        if (texts.some(t => PAGE_COUNT.test(t))) plan.pageNumbers = true; // redrawn as "Page x of y"
      }
    }
    return ids;
  }
  function withoutChrome(m, ids) {
    if (!ids.size) return m;
    return Object.assign({}, m, {
      pages: m.pages.map(pg => {
        const items = pg.items.filter(it => !ids.has(it.id));
        return items.length === pg.items.length ? pg : Object.assign({}, pg, { items, lines: buildLines(items) });
      }),
    });
  }

  function keywordPass(m, plan, keywords) {
    const kws = (keywords || '').split(/[,\n]/).map(s => s.trim()).filter(s => s.length >= 3);
    if (!kws.length) return;
    const re = new RegExp(kws.map(k => k.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|'), 'i');
    for (const pg of m.pages) for (const l of pg.lines) for (const s of l.segs) {
      if (!re.test(s.text) || s.items.every(it => plan.branding.has(it.id))) continue;
      if (plan.boxes.some(b => b.page === pg.index && inside(s, b.rect, 2))) { brandEls(plan, s.items); continue; }
      const rest = s.text.replace(new RegExp(re.source, 'gi'), ' ').replace(CONTACT_RE, ' ');
      if (PNR_LIKE.test(rest.toUpperCase()) && /\d/.test(rest)) {
        plan.warnings.push(`Page ${pg.index + 1}: "${s.text}" mentions the old agency but also contains booking data – left untouched.`);
        continue;
      }
      eraseSeg(plan, s);
      plan.boxes.push({ page: pg.index, rect: padRect(s, 1.5, 1), type: 'text', role: CONTACT_RE.test(s.text) ? 'number' : 'name', size: s.size });
    }
  }

  function plan(model, settings = {}) {
    const profile = PROFILES.find(p => p.test(model));
    const pl = newPlan(model, profile);
    const view = withoutChrome(model, printChrome(model, pl)); // the format is still detected on the full text
    profile.plan(view, pl);
    keywordPass(view, pl, settings.oldKeywords);
    // Safety: never paint over protected data
    const check = (page, rect) => model.pages[page].items.concat(model.pages[page].images)
      .filter(e => !pl.branding.has(e.id) && overlaps(e, rect, 1));
    pl.erase = pl.erase.filter(e => {
      const hit = check(e.page, e.rect);
      if (hit.length) pl.warnings.push(`Skipped covering an area on page ${e.page + 1} because it touches ticket data ("${hit[0].str || 'image'}").`);
      return !hit.length;
    });
    pl.boxes = pl.boxes.filter(b => {
      const hit = check(b.page, b.rect);
      if (hit.length) pl.warnings.push(`Skipped a branding area on page ${b.page + 1} because it touches ticket data ("${hit[0].str || 'image'}").`);
      return !hit.length;
    });
    const protectedItems = model.pages.reduce((n, pg) => n + pg.items.filter(it => !pl.branding.has(it.id)).length, 0);
    pl.protectedCount = protectedItems;
    // de-duplicate the removed list
    const seen = new Set();
    pl.removed = pl.removed.filter(r => { const k = r.page + '|' + r.text; if (seen.has(k)) return false; seen.add(k); return true; });
    return pl;
  }

  /* ============================================================ REBRAND */
  function sampleBg(pg, rect) {
    if (!pg.pixels) return [1, 1, 1];
    const { data, width, height } = pg.pixels;
    const counts = new Map();
    const add = (x, y) => {
      x = Math.round(x); y = Math.round(y);
      if (x < 0 || y < 0 || x >= width || y >= height) return;
      const i = (y * width + x) * 4;
      const key = (data[i] >> 3) + ',' + (data[i + 1] >> 3) + ',' + (data[i + 2] >> 3);
      const c = counts.get(key);
      if (c) c.n++; else counts.set(key, { n: 1, rgb: [data[i], data[i + 1], data[i + 2]] });
    };
    const r = padRect(rect, 2.5);
    for (let x = r.x; x <= r.right; x += 2) { add(x, r.top); add(x, r.bottom); }
    for (let y = r.top; y <= r.bottom; y += 2) { add(r.x, y); add(r.right, y); }
    let best = null;
    counts.forEach(v => { if (!best || v.n > best.n) best = v; });
    return best ? best.rgb.map(v => v / 255) : [1, 1, 1];
  }

  // measure(str) -> width in points
  function wrapText(text, measure, maxW) {
    const out = [];
    for (const para of String(text || '').split(/\r?\n/)) {
      const words = para.trim().split(/ +/).filter(Boolean);
      if (!words.length) continue;
      let line = '';
      for (let w of words) {
        while (measure(w) > maxW && w.length > 1) { // hard-break very long words
          let cut = w.length - 1;
          while (cut > 1 && measure(w.slice(0, cut)) > maxW) cut--;
          if (line) { out.push(line); line = ''; }
          out.push(w.slice(0, cut));
          w = w.slice(cut);
        }
        const test = line ? line + ' ' + w : w;
        if (measure(test) <= maxW) line = test;
        else { if (line) out.push(line); line = w; }
      }
      if (line) out.push(line);
    }
    return out;
  }

  function dataUrlToBytes(url) {
    const b64 = url.split(',')[1] || '';
    const bin = atob(b64);
    const arr = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) arr[i] = bin.charCodeAt(i);
    return arr;
  }

  async function rasterBase(bytes, scale = 2.5) {
    const { PDFDocument } = root.PDFLib;
    const doc = await lib().getDocument({ data: bytes.slice(0), isEvalSupported: false }).promise;
    const out = await PDFDocument.create();
    for (let p = 1; p <= doc.numPages; p++) {
      const page = await doc.getPage(p);
      const vp1 = page.getViewport({ scale: 1 });
      const vp = page.getViewport({ scale });
      const c = document.createElement('canvas');
      c.width = Math.ceil(vp.width); c.height = Math.ceil(vp.height);
      const ctx = c.getContext('2d');
      ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
      await page.render({ canvasContext: ctx, viewport: vp, intent: 'print' }).promise;
      const jpg = await out.embedJpg(dataUrlToBytes(c.toDataURL('image/jpeg', 0.92)));
      const np = out.addPage([vp1.width, vp1.height]);
      np.drawImage(jpg, { x: 0, y: 0, width: vp1.width, height: vp1.height });
    }
    return out;
  }

  /* ------------------------------------------------------------ hidden old text
   * The covers hide the old agency's text, but the text itself would still be in the page: a search
   * finds it, copying the ticket's text copies it, screen readers read it out. So every glyph whose
   * middle sits under a cover is taken out of the page's text commands. Its width stays behind as an
   * offset, so every other glyph is drawn exactly where it was. Text that cannot be measured safely
   * (unusual fonts, a drawing shared by several pages, unreadable streams) is left as it was and counted.
   * An image drawn only under covers (the old logo) is replaced by a blank pixel.
   */
  const CS_WS = new Set([0, 9, 10, 12, 13, 32]);
  const CS_DELIM = new Set([40, 41, 60, 62, 91, 93, 123, 125, 47, 37]);
  const CS_NUM = /^[+-]?(\d+\.?\d*|\.\d+)$/;

  // content stream bytes -> [{ op, args, start, end }] (start/end: byte range of operands + operator)
  function parseContent(b) {
    const n = b.length, ops = [];
    let i = 0;
    const skipWs = () => {
      while (i < n) {
        if (CS_WS.has(b[i])) i++;
        else if (b[i] === 37) { while (i < n && b[i] !== 10 && b[i] !== 13) i++; }
        else break;
      }
    };
    const regular = () => {
      const s = i;
      while (i < n && !CS_WS.has(b[i]) && !CS_DELIM.has(b[i])) i++;
      let t = '';
      for (let k = s; k < i; k++) t += String.fromCharCode(b[k]);
      return t;
    };
    function literal() {
      i++;
      const out = [];
      let depth = 1;
      while (i < n) {
        const c = b[i++];
        if (c === 92) {
          const d = b[i++];
          if (d === 110) out.push(10); else if (d === 114) out.push(13); else if (d === 116) out.push(9);
          else if (d === 98) out.push(8); else if (d === 102) out.push(12);
          else if (d === 13) { if (b[i] === 10) i++; } // line continuation
          else if (d === 10) { /* line continuation */ }
          else if (d >= 48 && d <= 55) {
            let v = d - 48;
            for (let k = 0; k < 2 && b[i] >= 48 && b[i] <= 55; k++) v = v * 8 + b[i++] - 48;
            out.push(v & 255);
          } else if (d !== undefined) out.push(d);
        } else if (c === 40) { depth++; out.push(c); }
        else if (c === 41) { if (--depth === 0) return out; out.push(c); }
        else if (c === 13) { out.push(10); if (b[i] === 10) i++; }
        else out.push(c);
      }
      throw new Error('unterminated string');
    }
    function hex() {
      i++;
      const out = [];
      let hi = -1;
      while (i < n && b[i] !== 62) {
        const c = b[i++];
        const v = c >= 48 && c <= 57 ? c - 48 : c >= 65 && c <= 70 ? c - 55 : c >= 97 && c <= 102 ? c - 87 : -1;
        if (v < 0) continue;
        if (hi < 0) hi = v; else { out.push(hi * 16 + v); hi = -1; }
      }
      if (i >= n) throw new Error('unterminated hex string');
      i++;
      if (hi >= 0) out.push(hi * 16);
      return out;
    }
    function value() {
      skipWs();
      if (i >= n) throw new Error('unexpected end');
      const c = b[i];
      if (c === 40) return { s: literal() };
      if (c === 60 && b[i + 1] === 60) {
        i += 2;
        for (;;) { skipWs(); if (i >= n) throw new Error('unterminated dictionary'); if (b[i] === 62 && b[i + 1] === 62) { i += 2; return { d: true }; } value(); }
      }
      if (c === 60) return { s: hex() };
      if (c === 91) {
        i++;
        const a = [];
        for (;;) { skipWs(); if (i >= n) throw new Error('unterminated array'); if (b[i] === 93) { i++; return { a }; } a.push(value()); }
      }
      if (c === 47) { i++; return { name: regular().replace(/#([0-9a-f]{2})/gi, (m, h) => String.fromCharCode(parseInt(h, 16))) }; }
      if (CS_DELIM.has(c)) { i++; return { junk: true }; }
      const t = regular();
      if (CS_NUM.test(t)) return { n: parseFloat(t) };
      if (t === 'true' || t === 'false' || t === 'null') return { k: t };
      return { op: t };
    }
    let args = [], argStart = -1;
    for (;;) {
      skipWs();
      if (i >= n) break;
      const start = i;
      const v = value();
      if (v.op === undefined) { if (argStart < 0) argStart = start; args.push(v); continue; }
      if (v.op === 'BI') { // inline image: skip its data up to "EI"
        for (;;) { const w = value(); if (w.op === 'ID') break; }
        let j = i + 1;
        while (j < n - 1 && !(b[j] === 69 && b[j + 1] === 73 && CS_WS.has(b[j - 1]) && (j + 2 >= n || CS_WS.has(b[j + 2]) || CS_DELIM.has(b[j + 2])))) j++;
        if (j >= n - 1) throw new Error('unterminated inline image');
        i = j + 2;
      }
      ops.push({ op: v.op, args, start: argStart >= 0 ? argStart : start, end: i });
      args = []; argStart = -1;
    }
    return ops;
  }

  function stripCoveredText(pdf, model, pl) {
    const { PDFName, PDFArray, PDFDict, PDFRef, PDFNumber, PDFRawStream, decodePDFRawStream } = root.PDFLib;
    const ctx = pdf.context;
    const N = k => PDFName.of(k);
    const look = (dict, key) => { try { return dict instanceof PDFDict ? ctx.lookup(dict.get(N(key))) : undefined; } catch (e) { return undefined; } };
    const num = o => { const v = ctx.lookup(o); return v instanceof PDFNumber ? v.asNumber() : NaN; };
    const nm = o => (o instanceof PDFName ? o.decodeText() : undefined);
    const mul = (m, k) => [m[0] * k[0] + m[1] * k[2], m[0] * k[1] + m[1] * k[3], m[2] * k[0] + m[3] * k[2],
      m[2] * k[1] + m[3] * k[3], m[4] * k[0] + m[5] * k[2] + k[4], m[4] * k[1] + m[5] * k[3] + k[5]];
    const apply = (m, x, y) => [m[0] * x + m[2] * y + m[4], m[1] * x + m[3] * y + m[5]];
    const ID = [1, 0, 0, 1, 0, 0];
    const fmt = v => { const t = (Math.round(v * 1000) / 1000).toFixed(3).replace(/\.?0+$/, ''); return t === '-0' ? '0' : t; };
    const hexOf = bs => bs.map(x => (x < 16 ? '0' : '') + x.toString(16)).join('');
    const decode = st => decodePDFRawStream(st).decode();

    // glyph widths (1/1000 of the font size) of the fonts we can measure exactly
    const fonts = new Map();
    function fontInfo(res, name) {
      const fd = look(look(res, 'Font'), name);
      if (!(fd instanceof PDFDict)) return null;
      if (fonts.has(fd)) return fonts.get(fd);
      let info = null;
      try {
        const sub = nm(fd.get(N('Subtype')));
        if (sub === 'Type0') {
          const desc = look(fd, 'DescendantFonts');
          const cid = desc instanceof PDFArray ? ctx.lookup(desc.get(0)) : null;
          if (nm(ctx.lookup(fd.get(N('Encoding')))) === 'Identity-H' && cid instanceof PDFDict) {
            const dwo = look(cid, 'DW');
            const dw = dwo ? num(dwo) : 1000;
            const single = new Map(), ranges = [];
            const w = look(cid, 'W');
            const arr = w instanceof PDFArray ? w.asArray().map(o => ctx.lookup(o)) : [];
            for (let k = 0; k < arr.length;) {
              const first = num(arr[k]);
              if (arr[k + 1] instanceof PDFArray) { arr[k + 1].asArray().forEach((o, j) => single.set(first + j, num(o))); k += 2; }
              else { ranges.push([first, num(arr[k + 1]), num(arr[k + 2])]); k += 3; }
            }
            info = { bpc: 2, simple: false, width: c => {
              if (single.has(c)) return single.get(c);
              for (const r of ranges) if (c >= r[0] && c <= r[1]) return r[2];
              return dw;
            } };
          }
        } else if (sub === 'Type1' || sub === 'TrueType' || sub === 'MMType1') {
          const widths = look(fd, 'Widths');
          const first = num(fd.get(N('FirstChar')));
          const mw = look(look(fd, 'FontDescriptor'), 'MissingWidth');
          const missing = mw ? num(mw) : 0;
          if (widths instanceof PDFArray && Number.isFinite(first)) {
            const ws = widths.asArray().map(num);
            info = { bpc: 1, simple: true, width: c => (c >= first && c - first < ws.length && Number.isFinite(ws[c - first]) ? ws[c - first] : missing) };
          } else if (/courier/i.test(nm(fd.get(N('BaseFont'))) || '')) {
            info = { bpc: 1, simple: true, width: () => 600 }; // standard Courier: every glyph is 600 wide
          }
        }
      } catch (e) { info = null; }
      fonts.set(fd, info);
      return info;
    }

    const forms = new Map(); // form ref -> { ref, stream, draws, edited bytes, removed, left }
    const images = new Map(); // image ref -> { ref, draws, hidden (draws completely under a cover) }
    let removed = 0, left = 0;

    // run one content stream; returns the new bytes (or null when nothing changed)
    let runs = 0;
    function run(bytes, res, gs0, covers, vpT, depth) {
      if (++runs > 4000) throw new Error('too many nested drawings');
      const ops = parseContent(bytes);
      let gs = Object.assign({}, gs0);
      const stack = [];
      let Tm = ID, Tlm = ID, lost = false;
      const edits = [];
      let mine = 0, notMine = 0;
      const covered = p => covers.some(r => p[0] > r.x && p[0] < r.right && p[1] > r.top && p[1] < r.bottom);
      const n = (a, k) => (a[k] && a[k].n !== undefined ? a[k].n : NaN);
      const newLine = (tx, ty) => { Tlm = mul([1, 0, 0, 1, tx, ty], Tlm); Tm = Tlm; lost = false; };
      function show(items) { // -> TJ items with the covered glyphs replaced by offsets, or null
        const f = gs.font, k = gs.size * gs.Th;
        const full = () => mul(Tm, mul(gs.ctm, vpT));
        if (lost || !f || !Number.isFinite(k)) {
          if (!lost && covered(apply(full(), 0, 0.3 * gs.size + gs.Ts))) notMine++;
          lost = true; // position of the following text unknown until the next line command
          return null;
        }
        const out = [];
        let cut = 0;
        const pushNum = v => { const l = out[out.length - 1]; if (l && l.n !== undefined) l.n += v; else out.push({ n: v }); };
        const pushBytes = bs => { const l = out[out.length - 1]; if (l && l.s) l.s.push(...bs); else out.push({ s: [...bs] }); };
        const move = tx => { Tm = [Tm[0], Tm[1], Tm[2], Tm[3], Tm[4] + tx * Tm[0], Tm[5] + tx * Tm[1]]; };
        for (const it of items) {
          if (it.n !== undefined) { move(-it.n / 1000 * k); pushNum(it.n); continue; }
          if (!it.s) continue;
          const s = it.s;
          let p = 0;
          for (; p + f.bpc <= s.length; p += f.bpc) {
            const code = f.bpc === 2 ? (s[p] << 8) | s[p + 1] : s[p];
            const w0 = f.width(code) / 1000;
            const tx = (w0 * gs.size + gs.Tc + (f.simple && code === 32 ? gs.Tw : 0)) * gs.Th;
            const mid = apply(full(), w0 / 2 * k, 0.3 * gs.size + gs.Ts);
            if (covered(mid) && k !== 0) { cut++; pushNum(-tx * 1000 / k); }
            else pushBytes(s.slice(p, p + f.bpc));
            move(tx);
          }
          if (p < s.length) pushBytes(s.slice(p));
        }
        if (!cut) return null;
        mine += cut;
        return '[' + out.map(e => (e.s ? '<' + hexOf(e.s) + '>' : fmt(e.n))).join(' ') + '] TJ';
      }
      for (const o of ops) {
        const a = o.args;
        switch (o.op) {
          case 'q': stack.push(gs); gs = Object.assign({}, gs); break;
          case 'Q': if (stack.length) gs = stack.pop(); break;
          case 'cm': { const m = [0, 1, 2, 3, 4, 5].map(k => n(a, k)); if (m.every(Number.isFinite)) gs.ctm = mul(m, gs.ctm); break; }
          case 'BT': Tm = Tlm = ID; lost = false; break;
          case 'Tf': gs.font = a[0] && a[0].name !== undefined ? fontInfo(res, a[0].name) : null; gs.size = n(a, 1); break;
          case 'Tc': gs.Tc = n(a, 0) || 0; break;
          case 'Tw': gs.Tw = n(a, 0) || 0; break;
          case 'Tz': gs.Th = (Number.isFinite(n(a, 0)) ? n(a, 0) : 100) / 100; break;
          case 'TL': gs.TL = n(a, 0) || 0; break;
          case 'Ts': gs.Ts = n(a, 0) || 0; break;
          case 'Td': newLine(n(a, 0) || 0, n(a, 1) || 0); break;
          case 'TD': gs.TL = -(n(a, 1) || 0); newLine(n(a, 0) || 0, n(a, 1) || 0); break;
          case 'Tm': { const m = [0, 1, 2, 3, 4, 5].map(k => n(a, k)); if (m.every(Number.isFinite)) { Tm = Tlm = m; lost = false; } else lost = true; break; }
          case 'T*': newLine(0, -gs.TL); break;
          case 'Tj': case 'TJ': case "'": case '"': {
            let prefix = '';
            if (o.op === '"') { gs.Tw = n(a, 0) || 0; gs.Tc = n(a, 1) || 0; prefix = `${fmt(gs.Tw)} Tw ${fmt(gs.Tc)} Tc `; }
            if (o.op === "'" || o.op === '"') { newLine(0, -gs.TL); prefix += 'T* '; }
            const last = a[a.length - 1];
            const items = o.op === 'TJ' ? (last && last.a ? last.a : []) : (last && last.s ? [last] : []);
            const repl = show(items);
            if (repl) edits.push({ start: o.start, end: o.end, text: prefix + repl });
            break;
          }
          case 'Do': {
            if (depth > 6 || !a[0] || a[0].name === undefined) break;
            const xo = look(res, 'XObject');
            const ref = xo instanceof PDFDict ? xo.get(N(a[0].name)) : undefined;
            const st = ref instanceof PDFRef ? ctx.lookup(ref) : undefined;
            if (!(st instanceof PDFRawStream)) break;
            const subtype = nm(st.dict.get(N('Subtype')));
            if (subtype === 'Image') { // an old logo drawn completely under a cover
              const m = mul(gs.ctm, vpT);
              const pts = [[0, 0], [1, 0], [0, 1], [1, 1]].map(q => apply(m, q[0], q[1]));
              const box = { x: Math.min(...pts.map(q => q[0])), right: Math.max(...pts.map(q => q[0])),
                top: Math.min(...pts.map(q => q[1])), bottom: Math.max(...pts.map(q => q[1])) };
              const img = images.get(ref.toString()) || { ref, draws: 0, hidden: 0 };
              images.set(ref.toString(), img);
              img.draws++;
              if (covers.some(r => inside(box, r, 1))) img.hidden++;
              break;
            }
            if (subtype !== 'Form') break;
            const key = ref.toString();
            const f = forms.get(key) || { ref, stream: st, draws: 0, bytes: null, removed: 0, left: 0 };
            forms.set(key, f);
            const first = ++f.draws === 1; // a drawing used more than once is left alone (see below)
            const mo = look(st.dict, 'Matrix');
            const fm = mo instanceof PDFArray && mo.size() === 6 ? mo.asArray().map(num) : ID;
            const fres = look(st.dict, 'Resources') || res;
            try { // run again on every use, so drawings inside it are counted too
              const r = run(decode(st), fres, Object.assign({}, gs, { ctm: mul(fm.every(Number.isFinite) ? fm : ID, gs.ctm) }), covers, vpT, depth + 1);
              if (first) { f.bytes = r.bytes; f.removed = r.removed; f.left = r.left; }
            } catch (e) { if (first) f.left++; }
            break;
          }
          default: break;
        }
      }
      if (!edits.length) return { bytes: null, removed: 0, left: notMine };
      const enc = new TextEncoder();
      const parts = [];
      let at = 0;
      for (const e of edits) { parts.push(bytes.subarray(at, e.start), enc.encode(e.text)); at = e.end; }
      parts.push(bytes.subarray(at));
      const outBytes = new Uint8Array(parts.reduce((t, p) => t + p.length, 0));
      let off = 0;
      for (const p of parts) { outBytes.set(p, off); off += p.length; }
      return { bytes: outBytes, removed: mine, left: notMine };
    }

    // put new bytes into an existing stream object (same object number, same dictionary)
    function replaceStream(ref, old, bytes) {
      const dict = old.dict.clone(ctx);
      ['Filter', 'DecodeParms', 'DL', 'Length'].forEach(k => dict.delete(N(k)));
      const packed = ctx.flateStream(bytes);
      dict.set(N('Filter'), N('FlateDecode'));
      dict.set(N('Length'), PDFNumber.of(packed.contents.length));
      ctx.assign(ref, PDFRawStream.of(dict, packed.contents));
    }

    const pages = pdf.getPages();
    const contentRefs = pages.map(page => {
      let c = page.node.get(N('Contents'));
      if (c instanceof PDFRef && ctx.lookup(c) instanceof PDFArray) c = ctx.lookup(c);
      return (c instanceof PDFArray ? c.asArray() : [c]).filter(r => r instanceof PDFRef);
    });
    const useCount = new Map();
    contentRefs.flat().forEach(r => useCount.set(r.toString(), (useCount.get(r.toString()) || 0) + 1));

    // every page is read (pages without covers too), so a drawing shared between pages is never cut
    for (const pg of model.pages) {
      const covers = [...pl.erase, ...pl.boxes].filter(e => e.page === pg.index).map(e => e.rect);
      const refs = contentRefs[pg.index];
      if (!refs || !refs.length) continue;
      try {
        const streams = refs.map(r => ctx.lookup(r));
        if (!streams.every(st => st instanceof PDFRawStream)) { if (covers.length) left++; continue; }
        const chunks = streams.map(decode);
        const all = new Uint8Array(chunks.reduce((t, c) => t + c.length + 1, 0));
        let off = 0;
        for (const c of chunks) { all.set(c, off); all[off + c.length] = 10; off += c.length + 1; }
        const res = pages[pg.index].node.Resources();
        const r = run(all, res, { ctm: ID, font: null, size: 0, Tc: 0, Tw: 0, Th: 1, TL: 0, Ts: 0 }, covers, pg.vp.transform, 0);
        left += r.left;
        if (!r.bytes) continue;
        if (refs.some(ref => useCount.get(ref.toString()) > 1)) { left += r.removed; continue; } // shared with another page
        replaceStream(refs[0], streams[0], r.bytes);
        refs.slice(1).forEach((ref, k) => replaceStream(ref, streams[k + 1], new Uint8Array(0)));
        removed += r.removed;
      } catch (e) { if (covers.length) left++; }
    }
    for (const f of forms.values()) {
      left += f.left;
      if (!f.bytes) continue;
      if (f.draws > 1) { left += f.removed; continue; }
      try { replaceStream(f.ref, f.stream, f.bytes); removed += f.removed; } catch (e) { left += f.removed; }
    }
    // an image that is only ever drawn under covers (an old logo) becomes a blank 1×1 pixel
    let images0 = 0;
    for (const img of images.values()) {
      if (!img.draws || img.hidden !== img.draws) continue;
      try {
        const dict = ctx.obj({ Type: 'XObject', Subtype: 'Image', Width: 1, Height: 1, ColorSpace: 'DeviceGray', BitsPerComponent: 8 });
        ctx.assign(img.ref, PDFRawStream.of(dict, new Uint8Array([255])));
        images0++;
      } catch (e) { /* keep it */ }
    }
    return { removed, left, images: images0 };
  }

  async function rebrand(bytes, model, pl, s) {
    const { PDFDocument, StandardFonts, rgb } = root.PDFLib;
    let pdf, raster = false;
    try {
      pdf = await PDFDocument.load(bytes, { ignoreEncryption: true, updateMetadata: false });
      if (pdf.isEncrypted) throw new Error('encrypted');
    } catch (e) {
      pdf = await rasterBase(bytes); // protected/odd PDFs: rebuild from rendered pages
      raster = true;
    }
    // 0) take the old agency's text under the covers out of the pages, before anything is drawn
    let hiddenText = { removed: 0, left: 0, images: 0 };
    if (!raster) {
      try { hiddenText = stripCoveredText(pdf, model, pl); } catch (e) { hiddenText = { removed: 0, left: 1, images: 0 }; }
    }
    const font = await pdf.embedFont(StandardFonts.Helvetica);
    const bold = await pdf.embedFont(StandardFonts.HelveticaBold);
    const clean = str => String(str || '').replace(/\t/g, ' ').replace(/\r/g, '');

    /* ---------- typesetter
     * Latin text (English, Spanish, …) -> real PDF text in Helvetica.
     * Any line with characters Helvetica cannot show (Urdu, Arabic, Hindi, …)
     * -> rendered by the browser (correct right-to-left order and joined
     *    letters, Noto Nastaliq Urdu) and placed as a high-resolution image. */
    const canDraw = typeof document !== 'undefined';
    const URDU_STACK = '"Noto Nastaliq Urdu", "Jameel Noori Nastaleeq", "Urdu Typesetting", "Segoe UI", Helvetica, Arial, sans-serif';
    const simpleCache = new Map();
    const isSimple = str => {
      if (simpleCache.has(str)) return simpleCache.get(str);
      let ok = true;
      for (const ch of str) { try { font.encodeText(ch); } catch (e) { ok = false; break; } }
      simpleCache.set(str, ok);
      return ok;
    };
    const ARABIC = /[؀-ۿݐ-ݿࢠ-ࣿﭐ-﷿ﹰ-﻿]/;
    const RTL_FIRST = /^[^A-Za-zÀ-ɏ֐-ࣿיִ-﻿]*[֐-ࣿיִ-﻿]/;
    const isRtl = str => RTL_FIRST.test(str);
    let mctx = null;
    const cssFont = (size, isBold) => `${isBold ? 700 : 400} ${size}px ${URDU_STACK}`;
    function width(str, size, isBold) {
      if (isSimple(str) || !canDraw) {
        const f = isBold ? bold : font;
        return f.widthOfTextAtSize(isSimple(str) ? str : str.replace(/[^\x20-\x7E]/g, '?'), size);
      }
      if (!mctx) mctx = document.createElement('canvas').getContext('2d');
      mctx.font = cssFont(size * 10, isBold);
      return mctx.measureText(str).width / 10;
    }
    // height a line occupies (Nastaliq needs much more vertical room)
    const lineH = (str, size, mult) => isSimple(str) ? size * mult : size * (ARABIC.test(str) ? 2.05 : 1.45);
    const measurer = (size, isBold) => str => width(str, size, isBold);
    const imgCache = new Map();
    async function lineImage(str, size, isBold, color, boxH) {
      const key = [str, size, isBold, color.join(','), boxH].join('|');
      if (imgCache.has(key)) return imgCache.get(key);
      const k = 6; // px per pt -> ~430 dpi
      const w = width(str, size, isBold);
      const c = document.createElement('canvas');
      const extra = size * 0.6; // room for Nastaliq strokes that overhang
      c.width = Math.ceil((w + 2 * extra) * k); c.height = Math.ceil((boxH + 2 * extra) * k);
      const ctx = c.getContext('2d');
      ctx.scale(k, k);
      ctx.font = cssFont(size, isBold);
      ctx.fillStyle = `rgb(${color.map(v => Math.round(v * 255)).join(',')})`;
      ctx.textBaseline = 'middle';
      const rtl = isRtl(str);
      ctx.direction = rtl ? 'rtl' : 'ltr';
      ctx.textAlign = rtl ? 'right' : 'left';
      ctx.fillText(str, rtl ? extra + w : extra, extra + boxH / 2 + (ARABIC.test(str) ? size * 0.12 : 0));
      const png = await pdf.embedPng(dataUrlToBytes(c.toDataURL('image/png')));
      const res = { png, w: w + 2 * extra, h: boxH + 2 * extra, extra };
      imgCache.set(key, res);
      return res;
    }
    const jobs = []; // image lines are embedded asynchronously, collected here
    // draw one line whose box starts at `top` and is `boxH` tall
    function drawLine(page, pg, str, x, top, size, isBold, color, boxH) {
      if (!str) return;
      if (isSimple(str) || !canDraw) {
        const safeStr = isSimple(str) ? str : str.replace(/[^\x20-\x7E]/g, '?');
        const [px, py] = conv(pg, x, top + size * 0.82);
        page.drawText(safeStr, { x: px, y: py, size, font: isBold ? bold : font, color: C(color) });
        return;
      }
      const convNow = conv; // capture current coordinate mode
      jobs.push(lineImage(str, size, isBold, color, boxH).then(im => {
        const [px, py] = convNow(pg, x - im.extra, top + boxH + im.extra);
        page.drawImage(im.png, { x: px, y: py, width: im.w, height: im.h });
      }));
    }
    if (canDraw && document.fonts && [s.agencyName, s.agencyAddress, s.notes].some(t => ARABIC.test(t || ''))) {
      try { await Promise.all([document.fonts.load('20px "Noto Nastaliq Urdu"', 'اردو'), document.fonts.load('700 20px "Noto Nastaliq Urdu"', 'اردو')]); } catch (e) { /* system fallback */ }
    }

    let logo = null;
    if (s.logo) {
      try {
        const lb = dataUrlToBytes(s.logo);
        logo = /^data:image\/png/i.test(s.logo) ? await pdf.embedPng(lb) : await pdf.embedJpg(lb);
      } catch (e) { pl.warnings.push('The logo image could not be embedded.'); }
    }

    const bg = hexToRgb01(s.bgColor || '#0b3b60');
    const fg = hexToRgb01(s.textColor || '#ffffff');
    const C = a => rgb(a[0], a[1], a[2]);
    const NBSP = ' ';
    const name = clean(s.agencyName).trim();
    const numbers = [s.agencyNumber, s.agencyNumber2].map(n => clean(n).trim()).filter(Boolean);
    const number = numbers.map(n => n.replace(/ /g, NBSP)).join('  ·  '); // keep each number on one line
    const address = clean(s.agencyAddress).trim();
    const notes = clean(s.notes).trim();
    const pdfPages = pdf.getPages();

    let conv = (pg, x, y) => raster ? [x, pg.H - y] : pg.vp.convertToPdfPoint(x, y);
    function rect(page, pg, r, color) {
      const [x0, y0] = conv(pg, r.x, r.bottom);
      const [x1, y1] = conv(pg, r.right, r.top);
      page.drawRectangle({ x: Math.min(x0, x1), y: Math.min(y0, y1), width: Math.abs(x1 - x0), height: Math.abs(y1 - y0), color: C(color), borderWidth: 0 });
    }
    function textColorOn(bgc) { return contrast(fg, bgc) >= 2.6 ? fg : (luminance(bgc) > 0.4 ? [0.07, 0.09, 0.12] : [1, 1, 1]); }

    // --- layout for a brand box (logo + name / address / numbers)
    function drawBrand(page, pg, r, { fill, color, withLogo, align, maxName, minSub }) {
      rect(page, pg, r, fill);
      const w = W(r), h = Hh(r);
      const pad = clamp(Math.min(h, w) * 0.12, 3, 10);
      let lw = 0, lh = 0;
      if (withLogo && logo) {
        const maxH = h - 2 * pad, maxW = Math.min(w * 0.34, maxH * 3.2);
        const sc = Math.min(maxH / logo.height, maxW / logo.width);
        lw = logo.width * sc; lh = logo.height * sc;
        const [lx, ly] = conv(pg, r.x + pad, r.top + (h + lh) / 2);
        page.drawImage(logo, { x: lx, y: ly, width: lw, height: lh });
      }
      const tx0 = r.x + pad + (lw ? lw + pad * 1.4 : 0);
      const tw = r.right - pad - tx0;
      if (tw < 20) return;
      // Two candidate layouts: stacked (address lines + numbers under the name)
      // and condensed (address + numbers joined on one line). Pick the one that
      // lets the agency name be largest – condensed wins in short, wide strips.
      // When Urdu/Arabic is mixed in, wrap each part in Unicode bidi isolates so
      // phone numbers and Latin words keep their own left-to-right order.
      const mixed = /[\u0590-\u08FF\uFB1D-\uFEFF]/.test(name + address);
      const iso = t => mixed ? '\u2068' + t + '\u2069' : t;
      const numIso = mixed ? numbers.map(n => '\u2066' + n.replace(/ /g, NBSP) + '\u2069').join('  ·  ') : number;
      const condensed = [address.split(/\r?\n/).map(t => t.trim()).filter(Boolean).map(iso).join(', '), numIso].filter(Boolean).join('  ·  ');
      const fit = (mode) => {
        for (let ns = Math.min(maxName || 18, h * (mode === 'condensed' ? 0.5 : 0.34)); ns >= 4.5; ns -= 0.25) {
          const ss = Math.max(minSub || 0, ns * (mode === 'condensed' ? 0.58 : 0.64));
          const nameLines = name ? wrapText(name, measurer(ns, true), tw) : [];
          const sm = measurer(ss, false);
          const subLines = mode === 'condensed'
            ? (condensed ? wrapText(condensed, sm, tw) : [])
            : [...(address ? wrapText(address, sm, tw) : []), ...(number ? wrapText(number, sm, tw) : [])];
          const gap = nameLines.length && subLines.length ? ss * 0.45 : 0;
          const total = nameLines.reduce((t, l) => t + lineH(l, ns, 1.15), 0) + gap + subLines.reduce((t, l) => t + lineH(l, ss, 1.22), 0);
          if (total <= h - 2 * pad && nameLines.length <= 2 && (mode === 'stacked' || subLines.length <= 2)) return { ns, ss, nameLines, subLines, gap, total };
        }
        return null;
      };
      const A = fit('stacked'), B = minSub ? null : fit('condensed');
      const L = A && B ? (B.ns > A.ns * (mixed ? 1.6 : 1.25) ? B : A) : (A || B);
      if (!L) return pl.warnings.push(`Page ${pg.index + 1}: agency details too long for the available space – shorten them.`);
      let y = r.top + (h - L.total) / 2;
      const put = (str, size, isBold, mult) => {
        const bh = lineH(str, size, mult);
        const tw2 = width(str, size, isBold);
        const x = align === 'right' ? r.right - pad - tw2 : tx0;
        drawLine(page, pg, str, x, y, size, isBold, color, bh);
        y += bh;
      };
      L.nameLines.forEach(t => put(t, L.ns, true, 1.15));
      y += L.gap;
      L.subLines.forEach(t => put(t, L.ss, false, 1.22));
    }

    // 1) cover old branding (single text pieces / chrome)
    for (const e of pl.erase) {
      const pg = model.pages[e.page];
      rect(pdfPages[e.page], pg, e.rect, sampleBg(pg, e.rect));
    }
    // 2) brand boxes
    for (const b of pl.boxes) {
      const pg = model.pages[b.page], page = pdfPages[b.page];
      if (b.type === 'header') {
        drawBrand(page, pg, b.rect, { fill: bg, color: fg, withLogo: true, align: W(b.rect) >= 380 && logo ? 'right' : 'left' });
      } else if (b.type === 'block') {
        const pbg = sampleBg(pg, b.rect);
        drawBrand(page, pg, b.rect, { fill: pbg, color: textColorOn(pbg), withLogo: false, align: 'left', maxName: (b.size || 10) * 1.1, minSub: Math.min(8, (b.size || 10) * 0.85) });
      } else if (b.type === 'text') {
        const pbg = sampleBg(pg, b.rect);
        rect(page, pg, b.rect, pbg);
        const str = b.role === 'number' ? (number || name) : (name || number);
        const isBold = b.role === 'name';
        let size = b.size || 9;
        while (size > 4 && width(str, size, isBold) > W(b.rect) + 30) size -= 0.25;
        const bh = Hh(b.rect);
        drawLine(page, pg, str, b.rect.x + 1.5, b.rect.top + (bh - size) / 2 - size * 0.05, size, isBold, textColorOn(pbg), size);
      }
    }

    // 3) footer notes
    const footerPages = [];
    const pnText = (i, n) => `Page ${i + 1} of ${n}`;
    const total = pdfPages.length;
    function footerSpace(pg) {
      const painted = [...pl.erase.filter(e => e.page === pg.index).map(e => e.rect)];
      const boxes = pl.boxes.filter(b => b.page === pg.index).map(b => b.rect);
      const obstacles = [
        ...[...pg.items, ...pg.images, ...pg.paths].filter(e => !pl.branding.has(e.id) && !painted.some(r => inside(e, r, 1))),
        ...boxes,
      ];
      const left = 20, right = pg.W - 20;
      let y0 = 0;
      for (const o of obstacles) if (o.right > left && o.x < right && o.top < pg.H - 4) y0 = Math.max(y0, o.bottom);
      return { left, right, y0: y0 + 6, y1: pg.H - 10 };
    }
    // Bilingual notes (English + Urdu) can sit side by side: English on the
    // left, Urdu on the right – whichever layout is shorter is used.
    const paras = notes.split(/\n/).map(t => t.trim()).filter(Boolean);
    const rtlParas = paras.filter(isRtl), ltrParas = paras.filter(t => !isRtl(t));
    function layoutFooter(sp) {
      const pad = 6, pnW = pl.pageNumbers ? 62 : 0, gap = 16;
      const inner = sp.right - sp.left - 2 * pad - pnW, L = sp.left + pad;
      const col = (text, size, x0, x1) => {
        const lines = wrapText(text, measurer(size, false), x1 - x0);
        const hs = lines.map(l => lineH(l, size, 1.28));
        return { lines, hs, x0, x1, h: hs.reduce((t, v) => t + v, 0) };
      };
      for (let size = 8.5; size >= 6; size -= 0.25) {
        const options = [[col(notes, size, L, L + inner)]];
        if (rtlParas.length && ltrParas.length) {
          const cw = (inner - gap) / 2;
          options.push([col(ltrParas.join('\n'), size, L, L + cw), col(rtlParas.join('\n'), size, L + cw + gap, L + inner)]);
        }
        const best = options.map(cols => ({ cols, h: Math.max(...cols.map(c => c.h)) })).sort((x, y) => x.h - y.h)[0];
        const need = best.h + 2 * pad;
        if (need <= sp.y1 - sp.y0) return { cols: best.cols, size, rect: { x: sp.left, right: sp.right, top: sp.y1 - need, bottom: sp.y1 }, pad, pnW };
      }
      return null;
    }
    function drawNotesLines(page, pg, lines, hs, size, x0, x1, top) {
      let y = top;
      lines.forEach((l, i) => {
        const x = isRtl(l) ? x1 - width(l, size, false) : x0; // Urdu lines are right-aligned
        drawLine(page, pg, l, x, y, size, false, fg, hs[i]);
        y += hs[i];
      });
    }
    function drawFooter(page, pg, F, idx) {
      rect(page, pg, F.rect, bg);
      F.cols.forEach(c => drawNotesLines(page, pg, c.lines, c.hs, F.size, c.x0, c.x1, F.rect.top + F.pad));
      if (F.cols.length === 2) { // thin divider between English and Urdu
        const mx = (F.cols[0].x1 + F.cols[1].x0) / 2;
        const [ax, ay] = conv(pg, mx, F.rect.top + F.pad);
        const [bx, by] = conv(pg, mx, F.rect.bottom - F.pad);
        page.drawLine({ start: { x: ax, y: ay }, end: { x: bx, y: by }, thickness: 0.5, color: C(fg), opacity: 0.35 });
      }
      if (pl.pageNumbers) {
        const t = pnText(idx, total);
        drawLine(page, pg, t, F.rect.right - F.pad - width(t, 7, false), F.rect.bottom - F.pad - 7, 7, false, fg, 7);
      }
    }
    let addedPage = false;
    for (const pg of model.pages) {
      const page = pdfPages[pg.index];
      const F = notes ? layoutFooter(footerSpace(pg)) : null;
      if (F) { drawFooter(page, pg, F, pg.index); footerPages.push(pg.index + 1); }
      else if (pl.pageNumbers) {
        const t = pnText(pg.index, total);
        drawLine(page, pg, t, pg.W - 20 - width(t, 7, false), pg.H - 20, 7, false, [0.3, 0.3, 0.3], 7);
      }
    }
    if (notes && !footerPages.includes(total)) {
      // last page is full – add a branded notes page (ticket pages stay untouched)
      const last = model.pages[total - 1];
      const np = pdf.addPage([last.W, last.H]);
      const fake = { index: total, W: last.W, H: last.H, vp: null };
      const prevConv = conv;
      conv = (pg, x, y) => [x, pg.H - y];
      drawBrand(np, fake, { x: 30, right: last.W - 30, top: 30, bottom: 110 }, { fill: bg, color: fg, withLogo: true, align: logo ? 'right' : 'left' });
      const lines = wrapText(notes, measurer(10, false), last.W - 80);
      const hs = lines.map(l => lineH(l, 10, 1.35));
      rect(np, fake, { x: 30, right: last.W - 30, top: 130, bottom: 130 + 42 + hs.reduce((a, b) => a + b, 0) }, bg);
      drawLine(np, fake, 'Important information', 40, 141, 11, true, fg, 11);
      drawNotesLines(np, fake, lines, hs, 10, 40, last.W - 40, 160);
      conv = prevConv;
      addedPage = true;
    }
    await Promise.all(jobs);

    // 3b) clickable links on the replaced branding go too (e.g. the old agency's address → maps and its
    //     phone → tel:), otherwise the new header would still open the old agency's details
    let linksRemoved = 0;
    if (!raster) {
      const { PDFName, PDFArray, PDFRef } = root.PDFLib;
      const replaced = [...pl.erase, ...pl.boxes];
      const dropped = [];
      for (const pg of model.pages) {
        const page = pdfPages[pg.index];
        const annots = page.node.Annots();
        if (!annots) continue;
        const keep = [];
        for (let i = 0; i < annots.size(); i++) {
          let drop = false;
          try {
            const a = annots.lookup(i);
            const r0 = a.lookup(PDFName.of('Rect'), PDFArray);
            if (String(a.get(PDFName.of('Subtype'))) === '/Link' && r0) {
              const v = pg.vp.convertToViewportRectangle(r0.asArray().map(n => n.asNumber()));
              const r = { x: Math.min(v[0], v[2]), right: Math.max(v[0], v[2]), top: Math.min(v[1], v[3]), bottom: Math.max(v[1], v[3]) };
              drop = W(r) > 0 && Hh(r) > 0 && replaced.some(e => e.page === pg.index && sharedArea(r, e.rect) >= 0.5 * W(r) * Hh(r));
            }
          } catch (e) { drop = false; }
          if (drop) { linksRemoved++; if (annots.get(i) instanceof PDFRef) dropped.push(annots.get(i)); }
          else keep.push(annots.get(i));
        }
        if (keep.length !== annots.size()) page.node.set(PDFName.of('Annots'), pdf.context.obj(keep));
      }
      // blank the link objects themselves, so their old web address / phone number is not left in the file
      const stillUsed = new Set(pdfPages.flatMap(p => { const a = p.node.Annots(); return a ? a.asArray().map(String) : []; }));
      dropped.filter(r => !stillUsed.has(String(r))).forEach(r => pdf.context.assign(r, root.PDFLib.PDFNull));
    }

    // 4) neutral document metadata with the new agency (no ticket data touched)
    try {
      pdf.setTitle(`${name || 'Travel'} – Travel Itinerary`);
      pdf.setAuthor(name || '');
      pdf.setCreator(name || '');
      pdf.setProducer(name || '');
      pdf.setSubject('Travel itinerary / e-ticket');
      pdf.setKeywords([]);
    } catch (e) { /* ignore */ }

    // 5) objects nothing uses any more (the old links, their addresses, replaced lists) leave the file
    if (!raster) { try { dropUnusedObjects(pdf); } catch (e) { /* keep them rather than risk the file */ } }

    const out = await pdf.save();
    return { bytes: out, footerPages, addedPage, raster, linksRemoved, hiddenTextRemoved: hiddenText.removed, hiddenTextLeft: hiddenText.left, hiddenImagesRemoved: hiddenText.images };
  }

  // Remove every object that can no longer be reached from the document (like "garbage collection" in
  // qpdf / mutool clean): pdf-lib writes all objects it read, used or not.
  function dropUnusedObjects(pdf) {
    const { PDFRef, PDFDict, PDFArray, PDFStream, PDFInvalidObject } = root.PDFLib;
    const ctx = pdf.context;
    const seen = new Set();
    const todo = [ctx.trailerInfo.Root, ctx.trailerInfo.Info, ctx.trailerInfo.Encrypt, ctx.trailerInfo.ID].filter(Boolean);
    while (todo.length) {
      const o = todo.pop();
      if (o instanceof PDFRef) {
        if (seen.has(o.toString())) continue;
        seen.add(o.toString());
        const v = ctx.lookup(o);
        if (v) todo.push(v);
      } else if (o instanceof PDFDict) o.values().forEach(v => todo.push(v));
      else if (o instanceof PDFArray) o.asArray().forEach(v => todo.push(v));
      else if (o instanceof PDFStream) todo.push(o.dict);
      else if (o instanceof PDFInvalidObject) return; // cannot see its references: keep everything
    }
    for (const [ref] of ctx.enumerateIndirectObjects()) if (!seen.has(ref.toString())) ctx.delete(ref);
  }

  /* Optional: turn every page into an image so the hidden old text is gone too */
  async function flatten(bytes, scale = 2.5) {
    const doc = await rasterBase(bytes, scale);
    try { // keep the new agency's document details (title, author, …)
      const src = await root.PDFLib.PDFDocument.load(bytes, { ignoreEncryption: true, updateMetadata: false });
      const t = src.getTitle(), a = src.getAuthor(), sub = src.getSubject(), c = src.getCreator(), pr = src.getProducer();
      if (t) doc.setTitle(t);
      if (a) doc.setAuthor(a);
      if (sub) doc.setSubject(sub);
      if (c) doc.setCreator(c);
      if (pr) doc.setProducer(pr);
    } catch (e) { /* metadata is optional */ }
    return doc.save();
  }

  root.TicketEngine = { analyze, plan, rebrand, flatten, PROFILES };
})(typeof window !== 'undefined' ? window : globalThis);
