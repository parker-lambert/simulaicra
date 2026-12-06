/* ══════════════════════════════════════════════════════════════
   MERIDIAN — viewer
   Builds the city as SVG, wires hover/select/zoom/pan, renders
   the rail panels. Read-only: it never mutates the world.
   ══════════════════════════════════════════════════════════════ */

(function () {
  'use strict';

  /* ── geometry ─────────────────────────────────────────────── */

  var CELL  = 36;          // a city block, four corner lots wide enough to read
  var ROAD  = 8;           // a street or avenue
  var PITCH = CELL + ROAD; // 36
  var GUT   = 46;          // margin reserved for road-name index
  var NS    = 'http://www.w3.org/2000/svg';

  var BOARD = 0;           // set once the grid size is known
  var GRID_MID = 10;       // labels flip to the left past this column

  function cellPos(i) { return ROAD + i * PITCH; }
  function roadPos(i) { return i * PITCH; }
  function roadMid(i) { return i * PITCH + ROAD / 2; }

  /* ── tiny dom helpers ─────────────────────────────────────── */

  function svg(tag, attrs) {
    var el = document.createElementNS(NS, tag);
    for (var k in attrs) if (attrs[k] != null) el.setAttribute(k, attrs[k]);
    return el;
  }

  function $(id) { return document.getElementById(id); }

  function money(cents) {
    if (cents == null) return '—';
    return '$' + (cents / 100).toLocaleString('en-US', { maximumFractionDigits: 0 });
  }

  function abbr(name) { return name.slice(0, 3).toUpperCase(); }

  /* Signs carry text an owner wrote. It is untrusted and never becomes markup. */
  function escapeHtml(t) {
    return String(t == null ? '' : t)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  /* ── state ────────────────────────────────────────────────── */

  var S = {
    world: null,
    cells: [],
    buildings: [],
    agents: [],
    ticker: [],
    traffic: [],
    market: {},
    stats: {},
    clock: {},
    poll: 5
  };

  var view    = { x: 0, y: 0, w: 0, h: 0 };
  var base    = { x: 0, y: 0, w: 0, h: 0 };
  var hovered = null;
  var locked  = null;
  var demo    = false;
  var built   = false;

  var map    = $('map');
  var stage  = $('stage');
  var tip    = $('tip');
  var layers = {};

  /* ── palette (mirrors viewer.css) ─────────────────────────── */

  var ZONE = {
    agricultural: { fill: '#9aa84f', name: 'Farmland' },
    mixed:        { fill: '#5f7a63', name: 'Mixed' },
    downtown:     { fill: '#7a7684', name: 'Downtown' },
    civic:        { fill: '#5f7d94', name: 'Civic' }
  };

  /** Derived from the building catalog server-side; it went stale twice here. */
  function zonePermits(z) {
    if (z === 'civic') return 'City property. Not for sale.';
    var list = (S.zones && S.zones[z]) || [];
    return list.length ? list.join(', ') : '—';
  }

  var JOB_COLOR = {
    farmer: '#c3cd63', miller: '#d9cfae', rancher: '#c98f4a', cook: '#c05a44',
    merchant: '#7fb0c9', hauler: '#9a8fc0', laborer: '#98a189', resident: '#98a189'
  };

  /* ══ BUILD ════════════════════════════════════════════════ */

  function buildDefs() {
    var defs = svg('defs');

    // Farmland: furrows.
    var ag = svg('pattern', { id: 'p-ag', width: 8, height: 8, patternUnits: 'userSpaceOnUse' });
    ag.appendChild(svg('rect', { width: 8, height: 8, fill: '#9aa84f' }));
    ag.appendChild(svg('rect', { y: 2, width: 8, height: 1, fill: '#87944a' }));
    ag.appendChild(svg('rect', { y: 6, width: 8, height: 1, fill: '#87944a' }));
    defs.appendChild(ag);

    // Mixed: 2×2 dither.
    var mx = svg('pattern', { id: 'p-mx', width: 4, height: 4, patternUnits: 'userSpaceOnUse' });
    mx.appendChild(svg('rect', { width: 4, height: 4, fill: '#5f7a63' }));
    mx.appendChild(svg('rect', { width: 2, height: 2, fill: '#69866d' }));
    mx.appendChild(svg('rect', { x: 2, y: 2, width: 2, height: 2, fill: '#69866d' }));
    defs.appendChild(mx);

    // Downtown: dense block speckle.
    var dt = svg('pattern', { id: 'p-dt', width: 8, height: 8, patternUnits: 'userSpaceOnUse' });
    dt.appendChild(svg('rect', { width: 8, height: 8, fill: '#7a7684' }));
    dt.appendChild(svg('rect', { x: 1, y: 1, width: 3, height: 3, fill: '#878392' }));
    dt.appendChild(svg('rect', { x: 5, y: 4, width: 2, height: 3, fill: '#6f6b79' }));
    defs.appendChild(dt);

    // Civic: cross-hatch.
    var cv = svg('pattern', { id: 'p-cv', width: 6, height: 6, patternUnits: 'userSpaceOnUse' });
    cv.appendChild(svg('rect', { width: 6, height: 6, fill: '#5f7d94' }));
    cv.appendChild(svg('rect', { width: 6, height: 1, fill: '#6d8ca4' }));
    cv.appendChild(svg('rect', { width: 1, height: 6, fill: '#6d8ca4' }));
    defs.appendChild(cv);

    map.appendChild(defs);
  }

  var PATTERN = {
    agricultural: 'url(#p-ag)', mixed: 'url(#p-mx)',
    downtown: 'url(#p-dt)', civic: 'url(#p-cv)'
  };

  function buildBoard() {
    var g = svg('g');

    // Asphalt underlay — the roads are the gaps between blocks.
    g.appendChild(svg('rect', { x: 0, y: 0, width: BOARD, height: BOARD, fill: '#34373a' }));

    // Center lines.
    var i, n = S.world.avenues.length;
    for (i = 0; i < n; i++) {
      g.appendChild(svg('rect', {
        x: roadMid(i) - 0.5, y: 0, width: 1, height: BOARD,
        fill: '#c8b060', opacity: 0.28
      }));
    }
    for (i = 0; i < S.world.streets.length; i++) {
      g.appendChild(svg('rect', {
        x: 0, y: roadMid(i) - 0.5, width: BOARD, height: 1,
        fill: '#c8b060', opacity: 0.28
      }));
    }

    // Board frame.
    g.appendChild(svg('rect', {
      x: 0, y: 0, width: BOARD, height: BOARD,
      fill: 'none', stroke: '#20241e', 'stroke-width': 2
    }));

    map.appendChild(g);
  }

  function buildCells() {
    var g = svg('g', { id: 'layer-cells' });

    S.cells.forEach(function (c) {
      var r = svg('rect', {
        x: cellPos(c.x), y: cellPos(c.y), width: CELL, height: CELL,
        fill: PATTERN[c.z] || '#555', class: 'm-cell',
        'data-x': c.x, 'data-y': c.y, 'data-z': c.z
      });
      g.appendChild(r);
    });

    map.appendChild(g);
    layers.cells = g;
  }

  function buildGutter() {
    var g = svg('g', { id: 'layer-gutter' });
    var i;

    for (i = 0; i < S.world.avenues.length; i++) {
      var ax = roadMid(i);
      var at = svg('text', {
        x: ax, y: -13, 'text-anchor': 'start', 'font-size': 9,
        transform: 'rotate(-90 ' + ax + ' -13)',
        'data-av': i, class: 'm-gut m-gut-av'
      });
      at.textContent = abbr(S.world.avenues[i]);
      g.appendChild(at);
    }

    for (i = 0; i < S.world.streets.length; i++) {
      var sy = roadMid(i);
      var st = svg('text', {
        x: -13, y: sy + 3, 'text-anchor': 'end', 'font-size': 9,
        'data-st': i, class: 'm-gut m-gut-st'
      });
      st.textContent = abbr(S.world.streets[i]);
      g.appendChild(st);
    }

    // Corner mark — the plat sheet's origin.
    var o = svg('text', { x: -13, y: -13, 'text-anchor': 'end', 'font-size': 8, class: 'm-gut' });
    o.textContent = 'NW';
    g.appendChild(o);

    map.appendChild(g);
    layers.gutter = g;
  }

  var BONE = '#d9cfae', DARK = '#24261f', AMB = '#e0a63c', GREEN = '#8fae56';

  /** Icons are drawn in a 16x16 box and scaled to fit their footprint. */
  function iconParts(type) {
    switch (type) {
      case 'granary':      return [[6,1,4,2,BONE],[4,3,8,3,BONE],[3,6,10,10,BONE],[6,11,4,5,DARK]];
      case 'notice_board': return [[4,11,2,5,DARK],[10,11,2,5,DARK],[2,1,12,10,BONE],
                                   [4,3,8,1,DARK],[4,6,6,1,DARK],[4,9,7,1,DARK]];
      case 'exchange':     return [[5,0,6,2,BONE],[3,2,10,2,BONE],[2,4,12,2,BONE],
                                   [4,6,2,8,BONE],[7,6,2,8,BONE],[10,6,2,8,BONE],[1,14,14,2,BONE]];
      case 'hiring_post':  return [[5,1,2,14,DARK],[7,2,7,5,AMB],[3,15,8,1,BONE]];
      case 'farm':         return [[1,3,14,1,GREEN],[1,6,14,1,GREEN],[1,9,14,1,GREEN],
                                   [1,12,14,1,GREEN],[0,0,16,1,'#6f7d3a'],[0,15,16,1,'#6f7d3a']];
      case 'lumberyard':   return [[2,8,3,8,'#8a6b3f'],[7,5,3,11,'#8a6b3f'],[12,9,2,7,'#8a6b3f'],
                                   [1,4,5,4,GREEN],[6,1,5,4,GREEN],[11,5,4,4,GREEN]];
      case 'mill':         return [[6,6,4,10,BONE],[7,0,2,6,DARK],[2,1,5,2,BONE],
                                   [9,1,5,2,BONE],[2,4,5,2,BONE],[9,4,5,2,BONE]];
      case 'store':        return [[2,5,12,11,BONE],[1,2,14,3,AMB],[6,9,4,7,DARK]];
      case 'warehouse':    return [[1,5,14,11,BONE],[1,2,14,3,DARK],[4,8,3,8,DARK],[9,8,3,8,DARK]];
      case 'silo':         return [[5,2,6,14,BONE],[4,0,8,2,DARK],[5,7,6,1,DARK]];
      case 'house':        return [[2,7,12,9,BONE],[7,0,2,4,DARK],[1,4,14,3,'#9a6b52'],[6,11,4,5,DARK]];
      case 'ranch':        return [[1,9,14,7,'#c98f4a'],[2,5,12,4,BONE],[4,11,2,5,DARK],
                                   [10,11,2,5,DARK],[6,2,4,3,'#d9cfae']];
      case 'pasture':      return [[0,10,16,6,'#7d8f5c'],[3,4,7,5,'#8a6b3f'],[2,9,2,3,DARK],
                                   [8,9,2,3,DARK],[10,3,2,2,'#8a6b3f'],[1,0,14,1,'#6f7d3a']];
      case 'garden':       return [[1,2,3,12,'#6f9a4a'],[6,2,3,12,'#6f9a4a'],[11,2,3,12,'#6f9a4a'],
                                   [1,14,14,2,'#8a6b3f']];
      case 'orchard':      return [[2,8,2,8,'#8a6b3f'],[10,8,2,8,'#8a6b3f'],
                                   [0,2,7,7,'#5f8a45'],[8,2,7,7,'#5f8a45'],
                                   [2,4,1,1,'#c0503f'],[12,5,1,1,'#c0503f']];
      case 'restaurant':   return [[1,4,14,12,BONE],[0,1,16,3,'#c05a44'],[3,7,3,3,DARK],
                                   [10,7,3,3,DARK],[6,11,4,5,DARK],[7,0,2,1,AMB]];
      default:             return [[4,4,8,8,BONE]];
    }
  }

  function icon(type, size, scale) {
    var g = svg('g');
    var k = (size || 16) / 16;
    iconParts(type).forEach(function (p) {
      g.appendChild(svg('rect', {
        x: (p[0] * k).toFixed(2), y: (p[1] * k).toFixed(2),
        width: Math.max(0.6, p[2] * k).toFixed(2), height: Math.max(0.6, p[3] * k).toFixed(2),
        fill: p[4]
      }));
    });
    return g;
  }

  /** Where a corner lot sits inside its block. */
  function quadOffset(q, size) {
    var pad = 1.5, far = CELL - size - pad;
    switch (q) {
      case 'NW': return [pad, pad];
      case 'NE': return [far, pad];
      case 'SW': return [pad, far];
      case 'SE': return [far, far];
    }
    return [(CELL - size) / 2, (CELL - size) / 2];
  }

  function buildBuildings() {
    var g = layers.buildings || svg('g', { id: 'layer-buildings', 'pointer-events': 'none' });
    g.textContent = '';

    // owned lots: a dashed claim, and a brighter ring when it is on the market
    (S.plots || []).forEach(function (p) {
      var size = p.q === 'WHOLE' ? CELL - 3 : 14;
      var off = p.q === 'WHOLE' ? [1.5, 1.5] : quadOffset(p.q, size);
      g.appendChild(svg('rect', {
        x: cellPos(p.x) + off[0], y: cellPos(p.y) + off[1],
        width: size, height: size, fill: 'none',
        stroke: p.for_sale ? '#7fb0c9' : '#e0a63c',
        'stroke-width': p.for_sale ? 2 : 1,
        'stroke-dasharray': p.for_sale ? null : '2 2',
        opacity: p.for_sale ? 0.95 : 0.55
      }));
    });

    S.buildings.forEach(function (b) {
      var whole = (b.q === 'WHOLE' || b.q === 'CIVIC');
      var size = whole ? CELL - 6 : 14;
      var off = whole ? [3, 3] : quadOffset(b.q, size);
      var wrap = svg('g', {
        transform: 'translate(' + (cellPos(b.x) + off[0]) + ',' + (cellPos(b.y) + off[1]) + ')'
      });
      wrap.appendChild(svg('rect', {
        x: -1, y: -1, width: size + 2, height: size + 2,
        fill: '#1d201c', opacity: b.complete === false ? 0.35 : 0.55,
        stroke: b.owner === 'City of Meridian' ? '#e0a63c' : '#cfd6bd',
        'stroke-width': 1, 'stroke-dasharray': b.complete === false ? '2 2' : null
      }));
      var ic = icon(b.type, size);
      if (b.complete === false) ic.setAttribute('opacity', '0.45');
      wrap.appendChild(ic);
      g.appendChild(wrap);
    });

    if (!layers.buildings) { map.appendChild(g); layers.buildings = g; }
  }

  function buildOverlays() {
    layers.cross = svg('g', { id: 'layer-cross', 'pointer-events': 'none' });
    map.appendChild(layers.cross);

    layers.mark = svg('g', { id: 'layer-mark', 'pointer-events': 'none' });
    map.appendChild(layers.mark);

    /* Residents draw last so their name plates sit above the selection outline
       and the civic buildings rather than under them. */
    layers.agents = svg('g', { id: 'layer-agents', 'pointer-events': 'none' });
    map.appendChild(layers.agents);
  }

  function build() {
    BOARD = S.world.avenues.length * ROAD + S.world.width * CELL;
    GRID_MID = Math.floor(S.world.width * 0.62);
    map.textContent = '';
    buildDefs();
    buildBoard();
    buildCells();
    buildGutter();
    buildBuildings();
    buildOverlays();

    base = { x: -GUT, y: -GUT, w: BOARD + GUT + 22, h: BOARD + GUT + 22 };
    view = { x: base.x, y: base.y, w: base.w, h: base.h };
    applyView();
    built = true;
  }

  /* ══ VIEW ═════════════════════════════════════════════════ */

  function applyView() {
    map.setAttribute('viewBox', view.x + ' ' + view.y + ' ' + view.w + ' ' + view.h);
    $('z-val').textContent = Math.round((base.w / view.w) * 100) + '%';
    if (built) renderAgents();   // label visibility depends on zoom
  }

  function zoomAt(factor, px, py) {
    var nw = Math.max(base.w * 0.18, Math.min(base.w * 1.6, view.w / factor));
    var k  = nw / view.w;
    view.x = px - (px - view.x) * k;
    view.y = py - (py - view.y) * k;
    view.w = nw;
    view.h = nw;
    applyView();
  }

  function toUser(ev) {
    var r = map.getBoundingClientRect();
    var side = Math.min(r.width, r.height);          // preserveAspectRatio meet
    var ox = r.left + (r.width - side) / 2;
    var oy = r.top + (r.height - side) / 2;
    return {
      x: view.x + ((ev.clientX - ox) / side) * view.w,
      y: view.y + ((ev.clientY - oy) / side) * view.h
    };
  }

  /* ══ INTERACTION ══════════════════════════════════════════ */

  function crosshair(x, y) {
    layers.cross.textContent = '';
    if (x == null) return;
    layers.cross.appendChild(svg('rect', {
      x: roadPos(x), y: 0, width: ROAD, height: BOARD, fill: '#e0a63c', opacity: 0.22
    }));
    layers.cross.appendChild(svg('rect', {
      x: 0, y: roadPos(y), width: BOARD, height: ROAD, fill: '#e0a63c', opacity: 0.22
    }));
  }

  function markCell(x, y, color) {
    layers.mark.textContent = '';
    if (x == null) return;
    layers.mark.appendChild(svg('rect', {
      x: cellPos(x) - 1, y: cellPos(y) - 1, width: CELL + 2, height: CELL + 2,
      fill: 'none', stroke: color, 'stroke-width': 2
    }));
  }

  function litGutter(x, y) {
    if (!layers.gutter) return;
    layers.gutter.querySelectorAll('.m-gut-lit').forEach(function (t) {
      t.classList.remove('m-gut-lit');
    });
    if (x == null) return;
    var av = layers.gutter.querySelector('[data-av="' + x + '"]');
    var st = layers.gutter.querySelector('[data-st="' + y + '"]');
    if (av) av.classList.add('m-gut-lit');
    if (st) st.classList.add('m-gut-lit');
  }

  function addressOf(x, y) {
    return S.world.avenues[x] + ' Ave & ' + S.world.streets[y] + ' St';
  }

  function cellAt(x, y) {
    return S.cells.find(function (c) { return c.x === x && c.y === y; });
  }

  function buildingAt(x, y) {
    return S.buildings.find(function (b) { return b.x === x && b.y === y; });
  }

  function agentsAt(x, y) {
    return S.agents.filter(function (a) { return a.x === x && a.y === y; });
  }

  function showTip(ev, x, y) {
    var b = buildingAt(x, y);
    var who = agentsAt(x, y);
    var html = '<b>' + addressOf(x, y) + '</b>';
    if (b) html += '<br><span>' + b.name + '</span>';
    if (who.length === 1) html += '<br><span>' + who[0].name + '</span>';
    else if (who.length > 1) html += '<br><span>' + who.length + ' residents</span>';

    tip.innerHTML = html;
    tip.hidden = false;

    var sr = stage.getBoundingClientRect();
    var tx = ev.clientX - sr.left + 14;
    var ty = ev.clientY - sr.top + 14;
    if (tx + tip.offsetWidth > sr.width - 8) tx = ev.clientX - sr.left - tip.offsetWidth - 12;
    if (ty + tip.offsetHeight > sr.height - 8) ty = ev.clientY - sr.top - tip.offsetHeight - 12;
    tip.style.left = tx + 'px';
    tip.style.top = ty + 'px';
  }

  var dragging = false, last = null, panMoved = false;

  function wireMap() {
    layers.cells.addEventListener('mousemove', function (ev) {
      var t = ev.target;
      if (!t.classList.contains('m-cell')) return;
      var x = +t.dataset.x, y = +t.dataset.y;
      if (!hovered || hovered.x !== x || hovered.y !== y) {
        hovered = { x: x, y: y };
        crosshair(x, y);
        litGutter(x, y);
        if (!locked) markCell(x, y, '#e2e6cf');
        renderInspect(x, y, false);
      }
      showTip(ev, x, y);
    });

    layers.cells.addEventListener('mouseleave', function () {
      hovered = null;
      tip.hidden = true;
      crosshair(null);
      if (locked) { litGutter(locked.x, locked.y); renderInspect(locked.x, locked.y, true); }
      else { litGutter(null); markCell(null); renderInspect(null); }
    });

    layers.cells.addEventListener('click', function (ev) {
      var t = ev.target;
      if (!t.classList.contains('m-cell')) return;
      if (panMoved) return;
      var x = +t.dataset.x, y = +t.dataset.y;
      if (locked && locked.x === x && locked.y === y) {
        locked = null;
        markCell(null);
      } else {
        locked = { x: x, y: y };
        markCell(x, y, '#e0a63c');
      }
      renderInspect(x, y, !!locked);
      renderAgents();
    });

    // wheel zoom
    stage.addEventListener('wheel', function (ev) {
      ev.preventDefault();
      var p = toUser(ev);
      zoomAt(ev.deltaY < 0 ? 1.18 : 1 / 1.18, p.x, p.y);
    }, { passive: false });

    // drag pan
    stage.addEventListener('pointerdown', function (ev) {
      if (ev.button !== 0) return;
      dragging = true;
      panMoved = false;
      last = toUser(ev);
      stage.classList.add('is-panning');
      stage.setPointerCapture(ev.pointerId);
    });
    stage.addEventListener('pointermove', function (ev) {
      if (!dragging) return;
      var p = toUser(ev);
      if (Math.abs(p.x - last.x) > 1 || Math.abs(p.y - last.y) > 1) panMoved = true;
      view.x -= (p.x - last.x);
      view.y -= (p.y - last.y);
      applyView();
    });
    ['pointerup', 'pointercancel'].forEach(function (e) {
      stage.addEventListener(e, function (ev) {
        dragging = false;
        stage.classList.remove('is-panning');
        if (stage.hasPointerCapture && stage.hasPointerCapture(ev.pointerId)) {
          stage.releasePointerCapture(ev.pointerId);
        }
      });
    });
  }

  /* ══ PANELS ═══════════════════════════════════════════════ */

  function renderInspect(x, y, isLocked) {
    var el = $('inspect');
    if (x == null) {
      el.innerHTML = '<p class="m-empty">Point at the map to read a parcel.</p>';
      return;
    }

    var c = cellAt(x, y);
    if (!c) { el.innerHTML = '<p class="m-empty">Point at the map to read a parcel.</p>'; return; }
    var z = ZONE[c.z];
    var b = buildingAt(x, y);
    var who = agentsAt(x, y);

    var html = '<p class="m-inspect-addr">' + addressOf(x, y) + '</p>';
    html += '<dl class="m-inspect-rows">';
    html += '<dt>Grid</dt><dd>' + x + ', ' + y + '</dd>';
    html += '<dt>Zone</dt><dd>' + z.name + '</dd>';
    html += '<dt>Permits</dt><dd>' + zonePermits(c.z) + '</dd>';
    /* A block can hold four separately owned corner lots. Naming one owner for
       the whole block was simply wrong. */
    var lots = (S.plots || []).filter(function (p) { return p.x === x && p.y === y; });
    if (!lots.length) {
      html += '<dt>Land</dt><dd>' + (c.z === 'civic' ? 'City of Meridian' : 'Unclaimed') + '</dd>';
    } else if (lots.length === 1 && lots[0].q === 'WHOLE') {
      html += '<dt>Land</dt><dd>' + escapeHtml(lots[0].owner)
            + (lots[0].for_sale ? ' <span style="color:#7fb0c9">— for sale $'
               + lots[0].for_sale + '</span>' : '') + '</dd>';
    } else {
      html += '<dt>Land</dt><dd>' + lots.map(function (p) {
        return p.q + ' ' + escapeHtml(p.owner)
             + (p.for_sale ? ' <span style="color:#7fb0c9">— for sale $' + p.for_sale + '</span>' : '');
      }).join('<br>') + (lots.length < 4 ? '<br>' + (4 - lots.length) + ' unclaimed' : '') + '</dd>';
    }
    if (who.length) {
      html += '<dt>Present</dt><dd>' + who.map(function (a) {
        return escapeHtml(a.name);
      }).join(', ') + '</dd>';
    }
    html += '</dl>';

    /* Every sign standing on this block. A sign is public — it is in the street. */
    var structures = (S.buildings || []).filter(function (s2) { return s2.x === x && s2.y === y; });
    structures.forEach(function (s2) {
      var body;
      if (s2.sign) {
        // the generated sign already names the building on its first line
        body = escapeHtml(s2.sign).split('\n').join('<br>');
        html += '<div class="m-sign">' + body + '</div>';
        return;
      }
      body = (s2.type || '')
           + (s2.q && s2.q !== 'WHOLE' && s2.q !== 'CIVIC' ? ' · ' + s2.q + ' corner' : '')
           + (s2.owner ? '<br>Prop. ' + escapeHtml(s2.owner) : '')
           + (s2.complete === false ? '<br>Under construction' : '');
      html += '<div class="m-sign"><b>' + escapeHtml(s2.name) + '</b>' + body + '</div>';
    });
    if (isLocked) {
      html += '<p class="m-empty" style="margin-top:8px">Pinned. Click again to release.</p>';
    }
    el.innerHTML = html;
  }

  function renderStats() {
    $('s-pop').textContent = S.agents.length;
    $('s-dead').textContent = S.stats.deaths || 0;
    $('s-claimed').textContent = (S.stats.claimed || 0) + ' / ' + (S.stats.lots || 0);
    var sb = $('s-buildings');
    if (sb) sb.textContent = (S.stats.buildings || 0);
    $('s-money').textContent = money(S.stats.money_supply);
    $('s-treasury').textContent = money(S.stats.treasury);

    var eng = $('s-engine');
    if (demo) {
      eng.textContent = 'SIMULATED';
      eng.className = 'm-flag-off';
    } else if (S.stats.engine) {
      eng.textContent = 'running';
      eng.className = 'm-flag-on';
    } else if (S.stats.db) {
      eng.textContent = 'stalled';
      eng.className = 'm-flag-off';
    } else {
      eng.textContent = 'offline';
      eng.className = 'm-flag-off';
    }

    $('plat').hidden = S.agents.length > 0;
    if (!S.agents.length) {
      $('plat').querySelector('.m-plat-body').innerHTML =
        (S.stats.lots || 0) + ' lots surveyed · ' + (S.stats.claimed || 0) +
        ' claimed · no residents<br>The Civic Quarter stands open. Nothing else is built.';
    }
  }

  function renderClock() {
    var c = S.clock;
    if (!c || c.day == null) return;
    $('c-day').textContent = 'Day ' + c.day;
    $('c-tick').textContent = String(c.tick_of_day).padStart(2, '0');
    $('c-phase').textContent = c.phase;
    $('c-season').textContent = c.season;
  }

  var namesOn = true;

  /**
   * Residents are drawn as labeled markers. Position is the whole point of the
   * map, so it should be legible without clicking anything.
   *
   * Several residents can stand on one parcel. They are laid out in a small grid
   * inside the cell rather than jittered, so the same person does not appear to
   * twitch between polls.
   */
  function renderAgents() {
    var g = layers.agents;
    if (!g) return;
    g.textContent = '';
    if (!S.agents.length) return;

    // group by parcel
    var cells = {};
    S.agents.forEach(function (a) {
      var k = a.x + ',' + a.y;
      (cells[k] = cells[k] || []).push(a);
    });

    var zoomFactor = base.w / view.w;
    var showLabels = namesOn && (S.agents.length <= 40 || zoomFactor >= 1.5);

    Object.keys(cells).forEach(function (k) {
      var here = cells[k];
      var x = here[0].x, y = here[0].y;
      var cx = cellPos(x), cy = cellPos(y);

      // lay out up to 9 markers in a 3x3 grid inside the parcel
      var n = Math.min(here.length, 9);
      var cols = n <= 1 ? 1 : (n <= 4 ? 2 : 3);
      var rows = Math.ceil(n / cols);
      var step = 9;
      var ox = cx + CELL / 2 - ((cols - 1) * step) / 2;
      var oy = cy + CELL / 2 - ((rows - 1) * step) / 2;

      here.slice(0, 9).forEach(function (a, i) {
        var px = ox + (i % cols) * step;
        var py = oy + Math.floor(i / cols) * step;
        var ring = a.condition >= 70 ? '#8fae56' : (a.condition >= 35 ? '#e0a63c' : '#c05a44');

        g.appendChild(svg('rect', {
          x: px - 4, y: py - 4, width: 8, height: 8,
          fill: JOB_COLOR[a.occupation] || '#cfd6bd',
          stroke: ring, 'stroke-width': 1.5
        }));
      });

      if (here.length > 9) {
        var more = svg('text', {
          x: cx + CELL - 2, y: cy + CELL - 2, 'text-anchor': 'end',
          'font-size': 8, fill: '#e0a63c'
        });
        more.textContent = '+' + (here.length - 9);
        g.appendChild(more);
      }

      var pinned = locked && locked.x === x && locked.y === y;
      if (!showLabels && !pinned) return;

      // one name, or a count — never a pile of overlapping names
      var text = here.length === 1 ? here[0].name : here.length + ' residents';
      var left = x > GRID_MID;
      var lx = left ? cx - 5 : cx + CELL + 5;
      var ly = cy + CELL / 2 + 3;
      var w = text.length * 5.1 + 8;

      g.appendChild(svg('rect', {
        x: left ? lx - w : lx, y: ly - 9, width: w, height: 12,
        fill: '#14161a', opacity: 0.82,
        stroke: pinned ? '#e0a63c' : '#2a2d28', 'stroke-width': 1
      }));

      var t = svg('text', {
        x: left ? lx - 4 : lx + 4, y: ly,
        'text-anchor': left ? 'end' : 'start',
        'font-size': 9, fill: pinned ? '#e0a63c' : '#e2e6cf'
      });
      t.textContent = text;
      g.appendChild(t);
    });
  }

  function renderTicker() {
    var el = $('ticker');

    var rows = S.ticker.slice();

    if (!rows.length) {
      el.innerHTML = '<li class="m-empty">Nothing has happened yet. '
                   + 'Movement is not news — watch the map for that.</li>';
      return;
    }
    el.innerHTML = rows.slice(0, 50).map(function (t, i) {
      var cls = (i === 0 ? 'm-t-new ' : '') + 'm-t-' + (t.type || 'other');
      return '<li class="' + cls + '">' +
        '<span class="m-t-day">D' + t.day + '·' + String(t.tick).padStart(2, '0') + '</span> ' +
        t.text + '</li>';
    }).join('');
  }

  function sparkline(series) {
    if (!series || series.length < 2) return '';
    var lo = Math.min.apply(null, series), hi = Math.max.apply(null, series);
    var span = (hi - lo) || 1;
    var pts = series.map(function (v, i) {
      return (i / (series.length - 1) * 52 + 1).toFixed(1) + ',' +
             (14 - ((v - lo) / span) * 12).toFixed(1);
    }).join(' ');
    return '<svg class="m-spark" viewBox="0 0 54 16" preserveAspectRatio="none">' +
           '<polyline points="' + pts + '" fill="none" stroke="#e0a63c" stroke-width="1"/></svg>';
  }

  function renderMarket() {
    var el = $('market');
    var goods = Object.keys(S.market);
    if (!goods.length) {
      el.innerHTML = '<p class="m-empty">No trades recorded.</p>';
      return;
    }
    el.innerHTML = (demo ? '<p class="m-empty" style="color:#c05a44">Invented prices. '
      + 'Nothing here was traded.</p>' : '') + goods.map(function (g) {
      var m = S.market[g];
      return '<div class="m-mrow">' +
        '<span class="m-mrow-good">' + g + '</span>' +
        '<span class="m-mrow-px">' + money(m.last) + '</span>' +
        sparkline(m.series) + '</div>';
    }).join('');
  }

  function renderRoster() {
    var el = $('roster');
    if (!S.agents.length) {
      el.innerHTML = '<li class="m-empty">Nobody lives here yet.</li>';
      return;
    }
    el.innerHTML = S.agents.slice(0, 60).map(function (a) {
      return '<li data-x="' + a.x + '" data-y="' + a.y + '">' +
        '<i class="m-roster-dot" style="background:' + (JOB_COLOR[a.occupation] || '#98a189') + '"></i>' +
        '<span class="m-roster-name">' + a.name + '</span>' +
        '<span class="m-roster-job">' + a.occupation + '</span></li>';
    }).join('');
  }

  function renderAll() {
    renderClock();
    renderStats();
    renderAgents();
    renderTicker();
    renderMarket();
    renderRoster();
    if (locked) renderInspect(locked.x, locked.y, true);
  }

  /* ══ DEMO ═════════════════════════════════════════════════
     Phantom residents so the interface can be judged before the
     tick engine exists. Nothing here touches the server.
     ═══════════════════════════════════════════════════════════ */

  var FIRST = ['Kestrel', 'Wren', 'Alder', 'Juno', 'Bracket', 'Fennel', 'Osric', 'Mabel',
               'Cassius', 'Thorn', 'Petra', 'Quill', 'Rook', 'Sable', 'Vesper', 'Hollis',
               'Iris', 'Dram', 'Corbin', 'Nettle', 'Marlow', 'Piper', 'Ash', 'Bel'];
  var LAST  = ['Vance', 'Abbott', 'Crane', 'Doyle', 'Ferris', 'Grieve', 'Holt', 'Ives',
               'Keel', 'Larkin', 'Mott', 'Nash', 'Oakes', 'Pike', 'Reeve', 'Sloan',
               'Tarn', 'Vale', 'Wick', 'Yarrow', 'Bly', 'Colter', 'Dane', 'Ewell'];
  var JOBS  = ['farmer', 'farmer', 'farmer', 'miller', 'rancher', 'cook', 'merchant', 'hauler', 'laborer'];

  var demoAgents = [], demoTimer = null, demoTick = 0;

  function demoStart() {
    demoAgents = [];
    for (var i = 0; i < 26; i++) {
      var job = JOBS[i % JOBS.length];
      var edge = (job === 'farmer' || job === 'rancher');
      demoAgents.push({
        id: i + 1,
        name: '[sim] ' + FIRST[i % FIRST.length] + ' ' + LAST[(i * 5 + 3) % LAST.length],
        occupation: job,
        x: edge ? (Math.random() < 0.5 ? rnd(0, 2) : rnd(17, 19)) : rnd(5, 14),
        y: edge ? (Math.random() < 0.5 ? rnd(0, 2) : rnd(17, 19)) : rnd(5, 14),
        condition: rnd(38, 100),
        net_worth: rnd(4000, 22000) * 100
      });
    }

    S.market = {
      grain:  { last: 7800,  series: series(7800, 30) },
      flour:  { last: 13100, series: series(13100, 30) },
      egg:    { last: 4100,  series: series(4100, 30) },
      meal:   { last: 24000, series: series(24000, 30) },
      labor: { last: 9500,  series: series(9500, 30) }
    };

    S.stats.money_supply = 26 * 1000000;
    S.stats.treasury = 4820000;
    S.stats.claimed = 31;
    S.stats.deaths = 3;

    S.ticker = [];
    for (var k = 0; k < 6; k++) demoEvent();

    demoTimer = setInterval(demoStep, 2200);
    demoStep();
  }

  function demoStop() {
    clearInterval(demoTimer);
    demoTimer = null;
    demoAgents = [];
    S.agents = [];
    S.ticker = [];
    S.market = {};
    S.stats.money_supply = null;
    S.stats.treasury = null;
    S.stats.claimed = 0;
    S.stats.deaths = 0;
    renderAll();
  }

  function rnd(a, b) { return a + Math.floor(Math.random() * (b - a + 1)); }

  function series(mid, n) {
    var out = [], v = mid;
    for (var i = 0; i < n; i++) { v += (Math.random() - 0.5) * mid * 0.08; out.push(Math.round(v)); }
    return out;
  }

  function demoEvent() {
    var a = demoAgents[rnd(0, demoAgents.length - 1)];
    var b = demoAgents[rnd(0, demoAgents.length - 1)];
    if (!a || !b) return;
    var lines = [
      '<span class="m-t-who">' + a.name + '</span> sold ' + rnd(6, 40) + ' grain for ' + money(rnd(400, 3200) * 100) + '.',
      '<span class="m-t-who">' + a.name + '</span> took a shift at ' + b.name + "'s mill.",
      '<span class="m-t-who">' + a.name + '</span> claimed a parcel on ' + S.world.avenues[rnd(0, 19)] + ' Ave.',
      '<span class="m-t-who">' + a.name + '</span> offered ' + b.name + ' a forward contract.',
      '<span class="m-t-who">' + a.name + '</span> ate at ' + b.name + "'s table.",
      '<span class="m-t-who">' + a.name + '</span> posted a billboard on ' + S.world.streets[rnd(0, 19)] + ' St.'
    ];
    S.ticker.unshift({
      day: S.clock.day || 0,
      tick: (S.clock.tick_of_day || 0),
      text: lines[rnd(0, lines.length - 1)]
    });
    if (S.ticker.length > 40) S.ticker.pop();
  }

  function demoStep() {
    demoTick++;
    demoAgents.forEach(function (a) {
      if (Math.random() < 0.55) {
        a.x = Math.max(0, Math.min(19, a.x + rnd(-1, 1)));
        a.y = Math.max(0, Math.min(19, a.y + rnd(-1, 1)));
      }
      a.condition = Math.max(12, Math.min(100, a.condition + rnd(-4, 4)));
    });
    S.agents = demoAgents;
    if (demoTick % 2 === 0) demoEvent();
    renderAll();
  }

  /* ══ DATA ═════════════════════════════════════════════════ */

  var wired = false;

  function ensureBuilt() {
    if (built) return;
    build();
    if (!wired) { wireMap(); wired = true; }
  }

  function load(first) {
    /* Relative, not absolute — viewer.js is only ever loaded from
       legacy/index.php, one level below the app root, so '../api/...'
       reaches api/world.php correctly regardless of whether the app
       itself lives at a domain's root or under a subfolder. An
       absolute '/api/...' path would silently assume one specific
       structure and break under the other. */
    return fetch('../api/world.php', { cache: 'no-store' })
      .then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      })
      .then(function (d) {
        /* Anything that throws past this point is a bug in the viewer, not a
           problem with the feed. Reporting it as "no signal" sent us looking
           at the server for a fault that was in this file. */
        try {
          S.world = d.world;
          S.cells = d.cells;
          S.buildings = d.buildings;
          S.plots = d.plots || [];
          S.zones = d.zones || {};
          S.clock = d.clock;
          S.poll = d.poll || 5;
          if (!demo) {
            S.agents = d.agents || [];
            S.ticker = d.ticker || [];
            S.market = d.market || {};
            S.stats = d.stats || {};
          } else {
            S.stats.lots = d.stats.lots;
          S.stats.blocks = d.stats.blocks;
          }
          ensureBuilt();
          $('plat').querySelector('.m-plat-title').textContent = 'Unincorporated';
          if (built) buildBuildings();
          renderAll();
        } catch (err) {
          fault('Viewer error', (err && err.message ? err.message : String(err))
              + '<br>The feed was read fine. This is a fault in viewer.js.');
          if (window.console) console.error('Meridian viewer:', err);
        }
      })
      .catch(function (e) {
        fault('No signal',
          'Could not read api/world.php (' + e.message + ').<br>'
        + 'Check the bundle deployed intact and PHP is running in this folder.');
      });
  }

  function fault(title, html) {
    var p = $('plat');
    if (!p) return;
    p.hidden = false;
    p.querySelector('.m-plat-title').textContent = title;
    p.querySelector('.m-plat-body').innerHTML = html;
  }

  /* ══ CONTROLS ═════════════════════════════════════════════ */

  function toggle(btn, on, fn) {
    btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    fn(on);
  }

  function wireControls() {
    var labels = $('t-labels'), scan = $('t-scan'), dem = $('t-demo'), nm = $('t-names');

    nm.addEventListener('click', function () {
      namesOn = nm.getAttribute('aria-pressed') !== 'true';
      nm.setAttribute('aria-pressed', namesOn ? 'true' : 'false');
      renderAgents();
    });
    labels.addEventListener('click', function () {
      var on = labels.getAttribute('aria-pressed') !== 'true';
      toggle(labels, on, function (v) {
        if (layers.gutter) layers.gutter.style.display = v ? '' : 'none';
      });
    });

    scan.addEventListener('click', function () {
      var on = scan.getAttribute('aria-pressed') !== 'true';
      toggle(scan, on, function (v) { stage.classList.toggle('no-scan', !v); });
    });

    /* Only present when the page was opened with ?demo=1. The city viewer is
       public; a button that invents 26 residents and a grain market has no
       business sitting on it where a visitor can click it by accident. */
    if (dem) {
      dem.addEventListener('click', function () {
        demo = dem.getAttribute('aria-pressed') !== 'true';
        dem.setAttribute('aria-pressed', demo ? 'true' : 'false');
        var banner = $('fake');
        if (banner) banner.hidden = !demo;
        stage.classList.toggle('is-fake', demo);
        if (demo) demoStart(); else demoStop();
      });
    }

    $('z-in').addEventListener('click', function () {
      zoomAt(1.25, view.x + view.w / 2, view.y + view.h / 2);
    });
    $('z-out').addEventListener('click', function () {
      zoomAt(1 / 1.25, view.x + view.w / 2, view.y + view.h / 2);
    });
    $('z-fit').addEventListener('click', function () {
      view = { x: base.x, y: base.y, w: base.w, h: base.h };
      applyView();
    });

    $('roster').addEventListener('click', function (ev) {
      var li = ev.target.closest('li[data-x]');
      if (!li) return;
      var x = +li.dataset.x, y = +li.dataset.y;
      locked = { x: x, y: y };
      markCell(x, y, '#e0a63c');
      litGutter(x, y);
      renderInspect(x, y, true);
      renderAgents();
    });

    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape') { locked = null; markCell(null); renderInspect(null); renderAgents(); }
      if (ev.key === '+' || ev.key === '=') zoomAt(1.25, view.x + view.w / 2, view.y + view.h / 2);
      if (ev.key === '-') zoomAt(1 / 1.25, view.x + view.w / 2, view.y + view.h / 2);
      if (ev.key === '0') { view = { x: base.x, y: base.y, w: base.w, h: base.h }; applyView(); }
    });
  }

  /* ══ GO ═══════════════════════════════════════════════════ */

  wireControls();
  load(true).then(function () {
    setInterval(function () { load(false); }, (S.poll || 5) * 1000);
  });

})();
