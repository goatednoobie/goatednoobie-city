// GoatedNoobie City - live visitors server.
// Visitors send their position (about 10 times a second while moving).
// The server sends everyone one combined update 10 times a second, so traffic stays small.
'use strict';
const http = require('http');
const { accept } = require('./ws-lite');
const fs = require('fs'), path = require('path');
// the site's build id (const BUILD='...' in index.html): open pages reload themselves when a new build is uploaded
const INDEX = path.join(__dirname, '..', 'index.html');
const readBuild = () => { try { const m = /const BUILD='([A-Za-z0-9._-]{1,40})'/.exec(fs.readFileSync(INDEX, 'utf8')); return m ? m[1] : ''; } catch { return ''; } };
let BUILD = readBuild();

const PORT = +process.env.PORT || 8787;
const HOST = process.env.HOST || '127.0.0.1';
const MAX_CLIENTS = +process.env.MAX_CLIENTS || 400;
const MAX_PER_IP = +process.env.MAX_PER_IP || 6;
const ORIGINS = (process.env.ORIGINS || 'https://goatednoobie.live,https://www.goatednoobie.live').split(',').map(s => s.trim()).filter(Boolean);
const TICK_MS = 50;   // 20 snapshots a second

const GAMES = new Set(['race', 'tetris', 'racing', 'dish', 'snack', 'farm', 'fame', 'sub']);
const server = http.createServer((req, res) => {
  // leaderboard changed: only from the PHP API on this same machine (nginx never forwards this path)
  if (req.url === '/_notify' && req.method === 'POST') {
    const local = ['127.0.0.1', '::1', '::ffff:127.0.0.1'].includes(req.socket.remoteAddress) && !req.headers['x-forwarded-for'];
    if (!local) { res.writeHead(403); res.end(); return; }
    let body = ''; req.on('data', d => { if (body.length < 4096) body += d; });
    req.on('end', () => { let g = [], fame = null, sub = null; try { const j = JSON.parse(body); g = (j.g || []).filter(x => GAMES.has(x)); fame = cleanFame(j.fame); sub = cleanSub(j.sub); } catch {}
      if (g.includes('sub') && !sub) g = g.filter(x => x !== 'sub');
      if (g.length) { const o = { t: 'b', g }; if (fame && g.includes('fame')) o.fame = fame; if (sub) o.sub = sub; broadcast(o); } res.writeHead(204); res.end(); });
    return;
  }
  if (req.url.startsWith('/_m') || req.url.startsWith('/_v')) return matchLocal(req, res);
  if (req.url.startsWith('/_a')) return accountLocal(req, res);
  if (req.url === '/live/health') { res.writeHead(200, { 'content-type': 'application/json' }); res.end(JSON.stringify({ ok: true, online: clients.size })); return; }
  res.writeHead(404); res.end();
});
const clients = new Map();   // id -> client
const perIp = new Map();
let seq = 0;

const pubRole = r => r === 'broadcaster' ? r : '';   // mods and admins are not shown to other players
const clean = n => String(n || '').replace(/[\u0000-\u001f\u007f<>]/g, '').replace(/\s+/g, ' ').trim().slice(0, 22) || 'Guest';
const num = (v, lim) => (typeof v === 'number' && isFinite(v) && Math.abs(v) <= lim) ? Math.round(v * 100) / 100 : null;
const send = (ws, obj) => { if (ws.readyState === 1 && ws.bufferedAmount < 256 * 1024) ws.send(JSON.stringify(obj)); };

server.on('upgrade', (req, sock, head) => {
  const origin = req.headers.origin || '';
  const ip = (req.headers['x-forwarded-for'] || req.socket.remoteAddress || '').split(',')[0].trim();
  const okOrigin = ORIGINS.includes(origin) || (process.env.ALLOW_IP_ORIGIN === '1' && /^http:\/\/\d+\.\d+\.\d+\.\d+$/.test(origin)) || (process.env.DEV === '1');
  if (!req.url.startsWith('/live') || !okOrigin || clients.size >= MAX_CLIENTS || (perIp.get(ip) || 0) >= MAX_PER_IP) { sock.write('HTTP/1.1 403 Forbidden\r\n\r\n'); sock.destroy(); return; }
  { const ws = accept(req, sock, 2048); if (!ws) return;
    const id = (++seq).toString(36) + Math.random().toString(36).slice(2, 6);
    const c = { id, ws, ip, name: 'Guest', st: null, dirty: false, named: false, tokens: 60, last: Date.now(), vtok: 40, listen: true };
    clients.set(id, c); perIp.set(ip, (perIp.get(ip) || 0) + 1);
    // hello: your id, everyone's names and last positions
    setTimeout(() => { if (ws.readyState === 1 && CHAT.length) send(ws, { t: 'chh', l: CHAT.slice(-30) }); }, 300);
    send(ws, { t: 'w', ts: Date.now(), build: BUILD, you: id, dk: [...clients.values()].filter(o => o.bld === 'dark').map(o => o.id), c: clients.size, cv: CV.id ? cvMsg() : null, all: [...clients.values()].filter(o => o !== c && o.named).map(o => { const st = (o.st || [0, 0, 0, 0, 0, Date.now(), '']).slice(0, 7); if (o.bld && o.bld[0] === 'h' && /\d/.test(o.bld)) st[4] = 0; return [o.id, o.name, ...st, o.look, pubRole(o.role)]; }) });
    send(ws, queueState());
    ws.on('message', raw => {
      c.last = Date.now();
      if (--c.tokens < 0) return;               // more than ~40 messages a second: ignore
      let m; try { m = JSON.parse(raw); } catch { return; }
      if (!m || typeof m !== 'object') return;
      if (m.t === 'n') {
        // The client's name and look are ignored: signed-in players get theirs from their account
        // (see accountBind), guests are "Guest xxxx" with the default look.
        if (!c.voice) { c.name = 'Guest ' + id.slice(-4).toUpperCase(); c.look = {}; }
        const first = !c.named; c.named = true;
        if (first || !c.voice) broadcast({ t: 'n', id, n: c.name, l: c.look || {}, r: pubRole(c.role) }, c);
        send(ws, { t: 'me', n: c.name, l: c.look || {} });
      } else if (m.t === 'p') {
        const x = num(m.x, 5000), y = num(m.y, 500), z = num(m.z, 5000), r = num(typeof m.r === 'number' ? Math.atan2(Math.sin(m.r), Math.cos(m.r)) : 0, 4);
        if (x === null || z === null) return;
        const v = typeof m.v === 'string' && /^[a-z]{0,12}$|^ps[a-z0-9]{1,14}$/.test(m.v) ? m.v : '';   /* ps<id>: sitting next to that driver */
        const now = cTime(c, m.q, Date.now()); if (c.st && now > c.st[5]) { const dt = Math.max(.05, (now - c.st[5]) / 1000); c.vx = Math.max(-14, Math.min(14, (x - c.st[0]) / dt)); c.vz = Math.max(-14, Math.min(14, (z - c.st[2]) / dt)); }
        const u = v && Array.isArray(m.u) && m.u.length === 2 ? m.u.map(n => num(n, 80)) : null;   // vehicle velocity, for smooth curves on other screens
        const bldNow = typeof m.b === 'string' && /^[a-z0-9_-]{0,16}$/.test(m.b) ? m.b : ''; if (bldNow === 'live' && c.bld !== 'live' && chatLog.length) chatToRoom(chatLog.slice(-30), c); if (bldNow === 'studio' && c.bld !== 'studio') { if (VY.id) vyTo(c); for (const cid of VH.keys()) vhSend(cid, c); } if (bldNow !== 'studio' && c.bld === 'studio') vhDrop(c.id); if (bldNow === 'dark' && c.bld !== 'dark') { c.bld = 'dark'; dkEnter(c); } if (bldNow !== 'dark' && c.bld === 'dark') dkLeave(c); if (bldNow === 'snack' && c.bld !== 'snack') { c.bld = 'snack'; if (c.ws.readyState === 1) c.ws.send(kitMsg()); } if (bldNow !== 'snack' && c.bld === 'snack' && KIT.H.has(c.id)) { KIT.H.delete(c.id); KIT.dirty = true; }
        c.st = u && u[0] !== null && u[1] !== null ? [x, y || 0, z, r || 0, m.h ? 1 : 0, now, v, u[0], u[1]] : [x, y || 0, z, r || 0, m.h ? 1 : 0, now, v]; c.dirty = true; c.bld = typeof m.b === 'string' && /^[a-z0-9_-]{0,16}$/.test(m.b) ? m.b : '';
        if (c.voice) { const arr = Date.now(); let ct = arr; const q = +m.q;
          if (Number.isFinite(q) && q > 0) { const off = arr - q; c.qoff = c.qoff === undefined || off < c.qoff ? off : c.qoff + Math.min(off - c.qoff, 2) ; ct = Math.min(arr, Math.max(arr - 250, q + c.qoff)); if (c.qlast && ct < c.qlast) ct = c.qlast; c.qlast = ct; }
          observe(c, x, z, v, ct); }
      } else if (m.t === 'vh') {   // took a record off the shelf / put it away: everyone in the studio sees it in your hand
        if (c.bld !== 'studio') return; const id = typeof m.id === 'string' && /^(s:[^<>]{1,80}|u:\/?music\/[A-Za-z0-9 _\-.()]{1,80}|y:[A-Za-z0-9_-]{11})$/.test(m.id) ? m.id : '';
        if (id) VH.set(c.id, { id, n: String(m.n || '').replace(/[<>]/g, '').slice(0, 80) }); else VH.delete(c.id); vhSend(c.id);
      } else if (m.t === 'vy') {   // a record put on / taken off the deck in the studio
      const now = Date.now(); if (c.bld !== 'studio' || now - (c.vyAt || 0) < 1200) return; c.vyAt = now;
      const id = typeof m.id === 'string' && /^(s:[^<>]{1,80}|u:\/?music\/[A-Za-z0-9 _\-.()]{1,80}|y:[A-Za-z0-9_-]{11})$/.test(m.id) ? m.id : '';
      VY = { id, n: id ? String(m.n || '').replace(/[<>]/g, '').slice(0, 80) : '', by: id ? String(c.name || '').slice(0, 24) : '', at: now }; vyTo(); return;
      } else if (m.t === 'ch') { chatSay(c, m);
      } else if (m.t === 'chd') { chatDel(c, m);
      } else if (m.t === 'ds') { dkShoot(c, m);
      } else if (m.t === 'dp') { dkPick(c, m);
      } else if (m.t === 'dhp') { dkHeal(c, m);
      } else if (m.t === 'kx') {   // the kitchen: grab / put / use / start
        const now2 = Date.now(); if (now2 - (c.kxAt || 0) < 70) return; c.kxAt = now2; kitAct(c, m);
      } else if (m.t === 'em') {
        // emote: an index into the emote list (-1 = stop); at most ~3 a second per visitor
        const e = Number.isInteger(m.e) ? m.e : NaN; if (!(e >= -1 && e < 16) || !c.named) return;
        const now = Date.now(); if (now - (c.emT || 0) < 300) return; c.emT = now;
        broadcast({ t: 'em', id: c.id, e }, c);
      } else if (m.t === 'k') kick(c, m);
      else if (m.t === 'bs') ballState(c, m);
      else if (m.t === 'mq') queueJoin(c, m.tk, m.team);
      else if (m.t === 'vt') voiceBind(c, m.tk);
      else if (m.t === 'vl') c.listen = !!m.on;
    });
    ws.on('binary', buf => voiceFrame(c, buf));
    ws.on('close', () => {
      clients.delete(id); queueGone(c); if (c.bld === 'dark') dkLeave(c); vhDrop(id); if (KIT.H.delete(id)) KIT.dirty = true; const n = (perIp.get(ip) || 1) - 1; if (n > 0) perIp.set(ip, n); else perIp.delete(ip);
      broadcast({ t: 'x', id });
    });
  }
});

// a visitor's own clock (q) turned into server time: network jitter no longer makes others speed up and slow down
function cTime(c, q, now) {
  if (typeof q !== 'number' || !isFinite(q)) return now;
  const d = now - q; c.qo = (c.qo == null || d < c.qo || d - c.qo > 3000) ? d : c.qo + Math.min(.5, d - c.qo);
  return Math.min(now, Math.round(q + c.qo));
}
function broadcast(obj, except) { const s = JSON.stringify(obj); for (const c of clients.values()) if (c !== except && c.ws.readyState === 1 && c.ws.bufferedAmount < 256 * 1024) c.ws.send(s); }

// one combined snapshot of everyone who moved, 10 times a second
setInterval(() => {
  const now = Date.now(), moved = [];
  for (const c of clients.values()) {
    c.tokens = Math.min(60, c.tokens + 4); c.vtok = Math.min(40, c.vtok + 3);
    if (now - c.last > 60000) { c.ws.terminate(); continue; }   // silent for a minute: drop
    if (c.dirty && c.named) { moved.push({ k: c.bld || '', row: [c.id, ...c.st] }); c.dirty = false; }
  }
  // full speed only for people in the same place (same building, or both outside); everyone else once a second
  const slow = (now / TICK_MS | 0) % 20 === 0, cache = new Map();
  for (const c of clients.values()) {
    if (c.ws.readyState !== 1 || c.ws.bufferedAmount >= 256 * 1024) continue;
    const key = c.bld || ''; let s = cache.get(key);
    if (s === undefined) {
      const p = moved.filter(m => m.k === key).map(m => m.row);
      if (slow) for (const o of clients.values()) if (o.named && o.st && (o.bld || '') !== key && !(o.bld && o.bld[0] === 'h' && /\d/.test(o.bld))) p.push([o.id, ...o.st]);
      s = p.length || slow ? JSON.stringify({ t: 's', ts: now, c: clients.size, p }) : null; cache.set(key, s);
    }
    if (s) c.ws.send(s);
  }
}, TICK_MS);



// ================= GN Kitchen: a co-op cooking rush (the server runs the clock, the stations and the score) =================
const KB = [3400, 1000];   // where the kitchen is (same as the game)
const KST = { cb: ['crate', -8, -6.4, 'bread'], ck: ['crate', -6.4, -6.4, 'kefta'], cc: ['crate', -4.8, -6.4, 'chicken'], cp: ['crate', -3.2, -6.4, 'potato'],
  g1: ['grill', -.8, -6.4], g2: ['grill', .8, -6.4], g3: ['grill', 2.4, -6.4], f1: ['fryer', 4.4, -6.4], f2: ['fryer', 6, -6.4], t1: ['tea', 8, -6.4],
  b1: ['board', -8.6, -3.4], b2: ['board', -8.6, -1.6], k1: ['counter', -3, -.6], k2: ['counter', -1.5, -.6], k3: ['counter', 0, -.6], k4: ['counter', 1.5, -.6], k5: ['counter', 3, -.6],
  w1: ['window', -3, 6.2], x1: ['bin', 8.6, 1.8] };
const KREC = { kefta: [20, 115], chicken: [22, 120], special: [36, 150], fries: [14, 100], tea: [10, 90] };   // points, patience (s)
const KCOOK = { grill: 7, fryer: 6, tea: 6 };   // seconds to cook; burns at twice that
let KIT = null; KIT = kitNew();
function kitNew() { const S = {}; for (const id in KST) S[id] = { item: null, prog: 0 }; return { st: 'idle', at: 0, end: 0, score: 0, served: 0, missed: 0, orders: [], S, H: new Map(), next: 0, oid: 0, who: new Map(), dirty: true, best: 0 }; }
function kitHere() { return [...clients.values()].filter(c => c.bld === 'snack' && c.named); }
function kitRecipe(it) { if (!it) return null; if (it.k === 'tea') return 'tea'; if (it.k === 'fries' && it.d === 1) return 'fries';
  if (it.k === 'sand') { const p = it.p.slice().sort().join(','); return p === 'kefta' ? 'kefta' : p === 'chicken' ? 'chicken' : p === 'fries,kefta' ? 'special' : null; } return null; }
function kitFilling(it) { return it && ((it.k === 'kefta' || it.k === 'chicken' || it.k === 'fries') && it.d === 1) ? it.k : null; }
// put a cooked filling into bread (or a sandwich): kefta or chicken, plus fries; nothing twice
function kitCombine(a, b) {
  const base = a && (a.k === 'bread' || a.k === 'sand') ? a : b && (b.k === 'bread' || b.k === 'sand') ? b : null, oth = base === a ? b : a, f = kitFilling(oth);
  if (!base || !f) return null; const p = base.k === 'sand' ? base.p.slice() : [];
  if (p.includes(f) || (f !== 'fries' && p.some(x => x !== 'fries')) || p.length >= 2) return null; p.push(f); return { k: 'sand', p };
}
function kitScale() { return Math.max(1, kitHere().length); }
function kitMsg(c) { const now = Date.now(), K = KIT, S = {}; for (const id in K.S) { const x = K.S[id]; if (x.item || x.prog) S[id] = [x.item, Math.round(x.prog * 100) / 100]; }
  const H = {}; for (const [cid, it] of K.H) if (it) H[cid] = it;
  return JSON.stringify({ t: 'ks', st: K.st, now, left: K.st === 'play' ? Math.max(0, K.end - now) : K.st === 'count' ? Math.max(0, K.at - now) : 0, score: K.score, served: K.served, missed: K.missed, best: K.best,
    orders: K.orders.map(o => [o.id, o.r, Math.max(0, o.pat * 1000 - (now - o.born)) / (o.pat * 1000), o.pat]), S, H, n: kitScale(), res: K.res || null, last: K.last || null }); }
function kitSend(force) { if (!force && !KIT.dirty) return; KIT.dirty = false; const m = kitMsg(); for (const c of kitHere()) if (c.ws.readyState === 1) c.ws.send(m); }
function kitOrder(now) { const n = kitScale(), el = (now - (KIT.end - KIT.len)) / 1000, pool = el < 40 ? ['kefta', 'fries', 'tea'] : el < 90 ? ['kefta', 'fries', 'tea', 'chicken'] : ['kefta', 'fries', 'tea', 'chicken', 'special', 'special'];
  const r = pool[Math.floor(Math.random() * pool.length)]; KIT.orders.push({ id: ++KIT.oid, r, born: now, pat: KREC[r][1] }); KIT.next = now + (24000 - Math.min(8000, el * 60)) / (1 + .5 * (n - 1)); KIT.dirty = true; }
function kitStart(c) { if (KIT.st !== 'idle' && KIT.st !== 'end') return; const best = KIT.best; KIT = kitNew(); KIT.best = best; const now = Date.now(); KIT.st = 'count'; KIT.at = now + 3500; KIT.len = process.env.DEV && +process.env.KIT_LEN ? +process.env.KIT_LEN : 180000; KIT.dirty = true; }
function kitTick() {
  const now = Date.now(), K = KIT;
  if (K.st === 'count' && now >= K.at) { K.st = 'play'; K.end = now + K.len; K.next = now + 1500; K.dirty = true; }
  if (K.st === 'play') {
    for (const c of kitHere()) if (c.voice) K.who.set(c.voice, c.name);
    const dt = .1;
    for (const id in K.S) { const x = K.S[id], kind = KST[id][0];
      if ((kind === 'grill' && x.item && (x.item.k === 'kefta' || x.item.k === 'chicken')) || (kind === 'fryer' && x.item && (x.item.k === 'chips' || x.item.k === 'fries'))) {
        x.prog = Math.min(2.2, x.prog + dt / KCOOK[kind]); const d = x.prog >= 2 ? 2 : x.prog >= 1 ? 1 : 0;
        if (kind === 'fryer' && d >= 1 && x.item.k === 'chips') { x.item = { k: 'fries', d }; K.dirty = true; } else if (x.item.d !== d && x.item.k !== 'chips') { x.item.d = d; K.dirty = true; } }
      if (kind === 'tea' && x.prog > 0 && !x.item) { x.prog = Math.min(1, x.prog + dt / KCOOK.tea); if (x.prog >= 1) { x.item = { k: 'tea' }; x.prog = 0; K.dirty = true; } }
    }
    for (let i = K.orders.length - 1; i >= 0; i--) { const o = K.orders[i]; if (now - o.born > o.pat * 1000) { K.orders.splice(i, 1); K.missed++; K.score = Math.max(0, K.score - 8); K.dirty = true; } }
    if (now >= K.next && K.orders.length < 2 + kitScale()) kitOrder(now);
    if (now >= K.end) kitFinish(now);
  }
  if (K.st === 'end' && now > K.at) { const best = K.best; KIT = kitNew(); KIT.best = best; }
  kitSend(K.st === 'play' && (now / 100 | 0) % 3 === 0);
}
function kitFinish(now) { const K = KIT, n = Math.max(1, K.who.size, kitScale()), f = 1 + .5 * (n - 1), stars = K.score >= 170 * f ? 3 : K.score >= 100 * f ? 2 : K.score >= 40 * f ? 1 : 0;
  K.st = 'end'; K.at = now + 12000; K.best = Math.max(K.best, K.score); K.res = { score: K.score, stars, served: K.served, missed: K.missed, n };
  for (const [uid] of K.who) { const S = seen(uid); (S.kit || (S.kit = [])).push({ at: now, score: K.score, stars, n }); if (S.kit.length > 20) S.kit.shift(); }
  K.orders = []; K.dirty = true; kitSend(true); }
function kitNear(c, id) { const P = KST[id]; if (!P || !c.st || c.bld !== 'snack') return false; return Math.hypot(c.st[0] - KB[0] - P[1], c.st[2] - KB[1] - P[2]) < 3; }
function kitAct(c, m) {
  const K = KIT, a = String(m.a || '');
  if (a === 'start') { if (c.bld === 'snack') kitStart(c); return; }
  if (K.st !== 'play') return; const id = String(m.s || ''); if (!kitNear(c, id)) return;
  const [kind, , , src] = KST[id], X = K.S[id], hand = K.H.get(c.id) || null;
  if (a === 'use') {
    if (kind === 'board' && X.item && X.item.k === 'potato') { X.prog = Math.min(1, X.prog + .34); if (X.prog >= 1) { X.item = { k: 'chips' }; X.prog = 0; } K.dirty = true; }
    if (kind === 'tea' && !X.item && X.prog === 0) { X.prog = .01; K.dirty = true; }
    return;
  }
  if (a !== 'act') return; let put = null, take = false;
  if (kind === 'crate') { if (!hand) K.H.set(c.id, { k: src }); else if (src === 'bread' && kitFilling(hand)) K.H.set(c.id, kitCombine({ k: 'bread' }, hand)); }
  else if (kind === 'bin') { if (hand) K.H.delete(c.id); }
  else if (kind === 'window') {
    const r = kitRecipe(hand); if (!r) return; const os = K.orders.filter(o => o.r === r).sort((x, y) => (x.born + x.pat * 1000) - (y.born + y.pat * 1000)); if (!os.length) return;
    const o = os[0], left = Math.max(0, o.pat * 1000 - (Date.now() - o.born)) / (o.pat * 1000), pts = KREC[r][0] + Math.round(KREC[r][0] * .6 * left);
    K.orders.splice(K.orders.indexOf(o), 1); K.score += pts; K.served++; K.H.delete(c.id); K.last = { r, pts, by: c.name, at: Date.now() }; }
  else if (!hand && kind === 'board' && X.item && X.item.k === 'potato') { X.prog = Math.min(1, X.prog + .34); if (X.prog >= 1) { X.item = { k: 'chips' }; X.prog = 0; } }
  else if (!hand && kind === 'tea' && !X.item) { if (X.prog === 0) X.prog = .01; }
  else if (!hand) { if (X.item) { K.H.set(c.id, X.item); X.item = null; X.prog = kind === 'grill' || kind === 'fryer' ? 0 : X.prog; if (kind === 'board') X.prog = 0; } }
  else if (!X.item) {
    if (kind === 'grill' && (hand.k === 'kefta' || hand.k === 'chicken')) { X.item = hand; X.prog = hand.d === 1 ? 1 : hand.d === 2 ? 2 : 0; K.H.delete(c.id); }
    else if (kind === 'fryer' && (hand.k === 'chips' || hand.k === 'fries')) { X.item = hand; X.prog = hand.k === 'fries' ? (hand.d === 2 ? 2 : 1) : 0; K.H.delete(c.id); }
    else if (kind === 'counter' || kind === 'board') { X.item = hand; X.prog = 0; K.H.delete(c.id); }
  } else { const mix = kitCombine(hand, X.item); if (mix) { if (kind === 'counter') { X.item = mix; K.H.delete(c.id); } else { K.H.set(c.id, mix); X.item = null; X.prog = 0; } } }
  K.dirty = true;
}
setInterval(kitTick, 100);


// ================= the Dark Side: the same city upside down, criminals and PVP (the server keeps health, hits and kills) =================
const DFREE = [[-66,-24],[-66,-18],[-66,-12],[-66,-6],[-66,0],[-66,6],[-66,12],[-66,18],[-66,30],[-60,-30],[-60,-24],[-60,-18],[-60,-12],[-60,-6],[-60,0],[-60,6],[-60,12],[-60,18],[-60,24],[-60,30],[-60,36],[-54,-36],[-54,-30],[-54,-24],[-54,-18],[-54,-12],[-54,0],[-54,24],[-54,30],[-54,36],[-54,42],[-48,-42],[-48,-36],[-48,-30],[-48,-24],[-48,-18],[-48,-12],[-48,-6],[-48,0],[-48,6],[-48,12],[-48,30],[-48,36],[-48,48],[-42,-54],[-42,-48],[-42,-42],[-42,-36],[-42,-24],[-42,-6],[-42,0],[-42,6],[-42,24],[-42,30],[-42,36],[-42,42],[-42,48],[-42,54],[-36,-60],[-36,-54],[-36,-48],[-36,-30],[-36,-18],[-36,-12],[-36,0],[-36,12],[-36,18],[-36,42],[-36,48],[-36,60],[-30,-60],[-30,-54],[-30,-30],[-30,-24],[-30,-18],[-30,0],[-30,30],[-30,36],[-30,48],[-30,54],[-30,60],[-24,-60],[-24,-54],[-24,-42],[-24,-36],[-24,-18],[-24,0],[-24,30],[-24,48],[-24,54],[-24,60],[-18,-60],[-18,-48],[-18,-42],[-18,-36],[-18,0],[-18,18],[-18,24],[-18,36],[-18,42],[-18,54],[-18,60],[-12,-60],[-12,0],[-12,48],[-12,54],[-12,60],[-6,-60],[-6,-48],[-6,-42],[-6,-36],[-6,36],[-6,42],[-6,48],[-6,54],[0,-60],[0,-54],[0,-48],[0,-42],[0,-36],[0,-30],[0,-24],[0,-18],[0,12],[0,18],[0,24],[0,30],[0,36],[0,42],[0,48],[0,54],[0,60],[6,-60],[6,-48],[6,-42],[6,-36],[6,36],[6,42],[6,48],[6,54],[6,60],[12,-60],[12,-54],[12,-48],[12,0],[12,30],[12,48],[12,54],[12,60],[18,-60],[18,-54],[18,-48],[18,-42],[18,-36],[18,0],[18,36],[18,42],[18,54],[24,-60],[24,-54],[24,-42],[24,-36],[24,-30],[24,0],[24,18],[24,36],[24,42],[24,54],[24,60],[30,-60],[30,-54],[30,-48],[30,-42],[30,-30],[30,0],[30,12],[30,18],[30,24],[30,30],[30,36],[30,54],[30,60],[36,-60],[36,-54],[36,-48],[36,-42],[36,-18],[36,-12],[36,0],[36,12],[36,18],[36,30],[36,54],[36,60],[42,-54],[42,-42],[42,-36],[42,-30],[42,-24],[42,-6],[42,0],[42,6],[42,24],[42,54],[42,60],[48,-48],[48,-42],[48,-36],[48,-30],[48,-24],[48,-18],[48,-12],[48,-6],[48,0],[48,6],[48,12],[48,18],[48,24],[48,30],[48,36],[48,48],[48,54],[48,60],[54,-42],[54,-36],[54,-30],[54,-24],[54,-18],[54,-12],[54,-6],[54,0],[54,6],[54,12],[54,18],[54,24],[54,30],[54,36],[54,42],[54,48],[54,54],[54,60],[60,-36],[60,-30],[60,-24],[60,-18],[60,-12],[60,-6],[60,0],[60,6],[60,12],[60,18],[60,24],[60,30],[60,36],[60,42],[60,48],[60,54],[60,60],[66,-30],[66,-24],[66,-18],[66,-12],[66,-6],[66,0],[66,6],[66,18],[66,24],[66,30],[66,36],[66,42],[66,54],[66,60],[72,-18],[72,-12],[72,-6],[72,0],[72,6],[72,12],[72,18],[72,24],[72,30],[72,36],[72,48],[78,-18],[78,-12],[78,-6],[78,0],[78,6],[78,12],[78,18],[78,24],[78,30],[78,36],[78,42],[78,48]];   // open ground in the city (6 m grid): criminals stay near it so they don't walk through buildings
const DNPC_HOME = [];
const DPICK = [[36,-18,'rifle'],[0,-24,'shotgun'],[36,-60,'rifle'],[54,30,'shotgun'],[24,36,'rifle'],[-60,6,'shotgun']];
const DRESP = [[-12,0],[12,0],[-12,-60],[60,-12],[-42,-6],[-48,-42],[-18,24],[-6,-42],[-6,48],[30,-42]];
const DWP = { pistol: { dmg: 18, cd: 380, rng: 30 }, rifle: { dmg: 12, cd: 140, rng: 36 }, shotgun: { dmg: 42, cd: 900, rng: 12 } };
const DNPC_HP = 60, DHP = 100;
const DN = DNPC_HOME.map((h, i) => ({ i, hx: h[0], hz: h[1], x: h[0], z: h[1], r: 0, hp: DNPC_HP, dead: 0, cd: 0, wx: h[0], wz: h[1], wt: 0 }));
const DLB_FILE = path.join(__dirname, 'dark_kills.json');
let DLB = {}; try { DLB = JSON.parse(fs.readFileSync(DLB_FILE, 'utf8')) || {}; } catch { DLB = {}; }
let dlbSave = null;
const dlbKey = c => c.voice ? 'u' + c.voice : 'g' + String(c.name || '').slice(0, 24);
const dlbTop = () => Object.values(DLB).sort((a, b) => b.k - a.k).slice(0, 5).map(e => [e.n, e.k]);
function dlbAdd(c) { const k = dlbKey(c), e = DLB[k] || (DLB[k] = { n: '', k: 0 }); e.n = String(c.name || '?').slice(0, 24); e.k++;
  dkSend({ t: 'dlb', top: dlbTop() }); clearTimeout(dlbSave); dlbSave = setTimeout(() => { fs.writeFile(DLB_FILE, JSON.stringify(DLB), () => {}); }, 3000); }
const DP = DPICK.map(() => 0);   // when each weapon crate comes back (0 = there)
// health kits: +50 health (up to 100), back after 25 s; only taken when you're hurt
const DHEALP = [[78, 48], [-36, -60], [-66, 30], [12, -48], [-30, 54], [36, 12], [60, -36], [-36, 18]];
const DHT = DHEALP.map(() => 0);
function dkHeal(c, m) { const i = m.i | 0, P = DHEALP[i]; if (c.bld !== 'dark' || !P || DHT[i] || !c.st || c.hp <= 0 || c.hp >= DHP || Math.hypot(c.st[0] - P[0], c.st[2] - P[1]) > 3) return;
  DHT[i] = Date.now() + 25000; c.hp = Math.min(DHP, c.hp + 50); dkSend({ t: 'dme', hp: c.hp, wp: c.wp, kills: c.kills || 0, heal: 1 }, c); dkSend({ t: 'dh', id: c.id, hp: c.hp }); dkSend({ t: 'dhk', a: DHT.map(t => t ? 0 : 1) }); }
const dkIn = () => [...clients.values()].filter(c => c.bld === 'dark' && c.named);
function dkSend(o, only) { const s = JSON.stringify(o); for (const c of only ? [only] : dkIn()) if (c.ws.readyState === 1 && c.ws.bufferedAmount < 256 * 1024) c.ws.send(s); }
function dkOpen(x, z) { for (const f of DFREE) if (Math.abs(f[0] - x) < 4.6 && Math.abs(f[1] - z) < 4.6) return true; return false; }
function dkResp() { return DRESP[Math.floor(Math.random() * DRESP.length)]; }
function dkEnter(c) { c.hp = DHP; c.wp = 'pistol'; c.kills = c.kills || 0; c.shotAt = 0; broadcast({ t: 'dk', id: c.id, on: 1 });
  dkSend({ t: 'dme', hp: c.hp, wp: c.wp, kills: c.kills }, c); dkSend({ t: 'dpk', a: DP.map(t => t ? 0 : 1) }, c); dkSend({ t: 'dhk', a: DHT.map(t => t ? 0 : 1) }, c); dkSend({ t: 'dlb', top: dlbTop() }, c);
  for (const o of dkIn()) if (o !== c) dkSend({ t: 'dh', id: o.id, hp: o.hp }, c); }
function dkLeave(c) { broadcast({ t: 'dk', id: c.id, on: 0 }); }
// damage a player; at 0 they're taken out and sent to a respawn point
function dkHurt(v, dmg, byName, w, by) {
  if (v.bld !== 'dark' || v.hp <= 0) return; v.hp = Math.max(0, v.hp - dmg); dkSend({ t: 'dh', id: v.id, hp: v.hp });
  if (v.hp > 0) { dkSend({ t: 'dme', hp: v.hp, wp: v.wp, kills: v.kills || 0, hit: 1 }, v); return; }
  dkSend({ t: 'dme', hp: 0, dead: 1, by: byName, wp: v.wp, kills: v.kills || 0 }, v);
  if (by) { by.kills = (by.kills || 0) + 1; dkSend({ t: 'dme', hp: by.hp, wp: by.wp, kills: by.kills }, by); dlbAdd(by); }
  dkSend({ t: 'dkill', k: byName, v: v.name, w, ki: by ? by.id : '', vi: v.id });
  const r = dkResp(); setTimeout(() => { if (v.bld !== 'dark') return; v.hp = DHP; v.wp = 'pistol'; dkSend({ t: 'dres', x: r[0], z: r[1], hp: v.hp, wp: v.wp, kills: v.kills || 0, by: byName }, v); dkSend({ t: 'dh', id: v.id, hp: v.hp }); }, 2500);
}
function dkShoot(c, m) {
  if (c.bld !== 'dark' || !c.st || c.hp <= 0) return; const W = DWP[c.wp] || DWP.pistol, now = Date.now(); if (now - (c.shotAt || 0) < W.cd * .8) return; c.shotAt = now;
  const sx = c.st[0], sz = c.st[2]; let ax = +m.ax, az = +m.az; if (!Number.isFinite(ax) || !Number.isFinite(az)) return;
  const d0 = Math.hypot(ax - sx, az - sz) || 1; if (d0 > W.rng) { ax = sx + (ax - sx) / d0 * W.rng; az = sz + (az - sz) / d0 * W.rng; }
  const tg = String(m.tg || ''); let hx = ax, hz = az;
  if (tg[0] === 'n') { const n = DN[+tg.slice(1)]; if (n && !n.dead && Math.hypot(n.x - sx, n.z - sz) <= W.rng + 2) { hx = n.x; hz = n.z; n.hp -= W.dmg; n.aggro = c.id;
      if (n.hp <= 0) { n.dead = now + 20000; n.hp = 0; c.kills = (c.kills || 0) + 1; dkSend({ t: 'dme', hp: c.hp, wp: c.wp, kills: c.kills }, c); dkSend({ t: 'dkill', k: c.name, v: '🦹', w: c.wp }); } } }
  else if (tg) { const v = clients.get(tg); if (v && v !== c && v.bld === 'dark' && v.st && v.hp > 0 && Math.hypot(v.st[0] - sx, v.st[2] - sz) <= W.rng + 2.5) { hx = v.st[0]; hz = v.st[2]; dkHurt(v, W.dmg, c.name, c.wp, c); } }
  dkSend({ t: 'dt', id: c.id, x: sx, z: sz, x2: hx, z2: hz, w: c.wp });
}
function dkPick(c, m) { const i = m.i | 0, P = DPICK[i]; if (c.bld !== 'dark' || !P || DP[i] || !c.st || Math.hypot(c.st[0] - P[0], c.st[2] - P[1]) > 3) return;
  DP[i] = Date.now() + 30000; c.wp = P[2]; dkSend({ t: 'dme', hp: c.hp, wp: c.wp, kills: c.kills || 0, got: P[2] }, c); dkSend({ t: 'dpk', a: DP.map(t => t ? 0 : 1) }); }
// criminals: wait near their hideout, chase whoever comes close, shoot, go back if they wander too far
setInterval(() => {
  const P = dkIn().filter(c => c.st && c.hp > 0), now = Date.now(); let pk = false;
  DP.forEach((t, i) => { if (t && now > t) { DP[i] = 0; pk = true; } }); if (pk) dkSend({ t: 'dpk', a: DP.map(t => t ? 0 : 1) });
  let hk = false; DHT.forEach((t, i) => { if (t && now > t) { DHT[i] = 0; hk = true; } }); if (hk) dkSend({ t: 'dhk', a: DHT.map(t => t ? 0 : 1) });
  if (!P.length) return;
  for (const n of DN) {
    if (n.dead) { if (now > n.dead) { n.dead = 0; n.hp = DNPC_HP; n.x = n.hx; n.z = n.hz; } else continue; }
    let tgt = null, bd = 22; for (const c of P) { const d = Math.hypot(c.st[0] - n.x, c.st[2] - n.z); if (d < bd || c.id === n.aggro && d < 34) { bd = d; tgt = c; } }
    let gx = n.wx, gz = n.wz, sp = 1.6;
    if (tgt && Math.hypot(n.x - n.hx, n.z - n.hz) < 30) { const dx = tgt.st[0] - n.x, dz = tgt.st[2] - n.z, d = Math.hypot(dx, dz) || 1; const want = d > 9 ? 1 : d < 5 ? -1 : 0; const side = Math.sin(now / 900 + n.i) * .7;
      gx = n.x + (dx / d * want - dz / d * side) * 3; gz = n.z + (dz / d * want + dx / d * side) * 3; sp = 3.2; n.r = Math.atan2(dx, dz);
      if (d < 16 && now > n.cd) { n.cd = now + 1100 + Math.random() * 700; const hit = Math.random() < (d < 8 ? .55 : .35);
        dkSend({ t: 'dt', id: 'n' + n.i, x: n.x, z: n.z, x2: tgt.st[0] + (hit ? 0 : (Math.random() - .5) * 3), z2: tgt.st[2] + (hit ? 0 : (Math.random() - .5) * 3), w: 'npc' }); if (hit) dkHurt(tgt, 7, '🦹', 'npc', null); } }
    else { n.aggro = null; if (now > n.wt || Math.hypot(gx - n.x, gz - n.z) < .5) { n.wt = now + 3000 + Math.random() * 4000; n.wx = n.hx + (Math.random() - .5) * 10; n.wz = n.hz + (Math.random() - .5) * 10; } }
    const dx = gx - n.x, dz = gz - n.z, d = Math.hypot(dx, dz); if (d > .2) { const st = Math.min(d, sp * .1), nx = n.x + dx / d * st, nz = n.z + dz / d * st; if (dkOpen(nx, nz)) { n.x = nx; n.z = nz; } if (!tgt) n.r = Math.atan2(dx, dz); }
  }
  if (DN.length) dkSend({ t: 'dn', n: DN.map(n => [n.i, Math.round(n.x * 100) / 100, Math.round(n.z * 100) / 100, Math.round(n.r * 100) / 100, n.dead ? 0 : n.hp]) });
}, 100);

// ================= football =================
// Two pitches in the sports area: the free derb pitch (anyone who walks in plays) and the fenced
// pitch for paid 3v3 matches. The server owns the ball so everyone sees the same game.
// Pitches run along x: hl = half length (x), hw = half width (z), goal = half goal width.
const PITCHES = {
  derb: { cx: 104, cz: 12, hl: 12, hw: 7, goal: 1.6 },
  pro: { cx: 104, cz: 36, hl: 13, hw: 8, goal: 1.8 },
};
const MATCH_MS = +process.env.MATCH_MS || 240000, COUNT_MS = +process.env.COUNT_MS || 6000, NEED = 6;
const balls = {};
for (const k in PITCHES) balls[k] = { x: PITCHES[k].cx, z: PITCHES[k].cz, y: 0, vx: 0, vz: 0, vy: 0, s: [0, 0], resetAt: 0, lastGoal: Date.now(), sendT: 0, moving: false };
function ballCenter(B, P) { B.x = P.cx; B.z = P.cz; B.y = .6; B.vx = B.vz = 0; B.vy = 0; }
function onPitch(c, P, m) { return c.st && Math.abs(c.st[0] - P.cx) < P.hl + m && Math.abs(c.st[2] - P.cz) < P.hw + m && !c.st[6]; }
function pitchPlayers(k) {
  const P = PITCHES[k];
  if (k === 'pro') return match && match.st === 'play' ? match.players.filter(p => p.c && clients.has(p.c.id) && onPitch(p.c, P, 1.5)).map(p => p.c) : [];
  return [...clients.values()].filter(c => onPitch(c, P, 1));
}
function kick(c, m) {
  const k = m.k === 'pro' ? 'pro' : 'derb', B = balls[k], now = Date.now();
  if (!c.st || B.resetAt || (c.kickAt || 0) > now) return;
  if (!pitchPlayers(k).includes(c)) return;
  const d = Math.hypot(B.x - c.st[0], B.z - c.st[2]); if (d > 1.9) return;
  const a = typeof m.a === 'number' && isFinite(m.a) ? m.a : c.st[3], pw = Math.max(0, Math.min(1, +m.pw || 0));
  const sp = 8 + 11 * pw; B.vx = Math.sin(a) * sp; B.vz = Math.cos(a) * sp; B.vy = 1.5 + 5 * pw * pw; B.y = Math.max(B.y, .4);
  c.kickAt = now + 300; B.sendT = 0; B.touch = c.id; B.owner = c.id; B.stAt = now;
}
// The player nearest the ball "drives" it: their browser moves the ball with no delay and sends
// its state here; the server checks it (no teleporting, no speeding the ball up from a distance,
// a speed limit) and passes it on. When someone else gets to the ball first, it becomes theirs.
// With nobody near, the server moves the ball itself.
function pickOwner(k) {
  const B = balls[k]; if (B.resetAt) { B.owner = null; return; }
  const ps = pitchPlayers(k); let best = null, bd = 1e9;
  for (const c of ps) { const d = Math.hypot(B.x - c.st[0], B.z - c.st[2]); if (d < bd) { bd = d; best = c; } }
  const cur = B.owner ? ps.find(c => c.id === B.owner) : null;
  if (!cur) { const o = best && bd < 2.5 ? best.id : null; if (o !== B.owner) { B.owner = o; B.sendT = 0; } return; }
  const cd = Math.hypot(B.x - cur.st[0], B.z - cur.st[2]);
  if (best && best !== cur && bd < 1.3 && bd + .3 < cd) { B.owner = best.id; B.sendT = 0; }
  else if (cd > 7 && !(best && bd < 2.5)) { B.owner = null; B.sendT = 0; }
}
function ballState(c, m) {
  const k = m.k === 'pro' ? 'pro' : 'derb', B = balls[k], P = PITCHES[k];
  if (B.owner !== c.id || B.resetAt || !c.st) return;
  const b = m.b; if (!Array.isArray(b) || b.length < 6 || !b.every(v => typeof v === 'number' && isFinite(v))) return;
  let [x, z, y, vx, vz, vy] = b; const now = Date.now(), dt = Math.min(1, Math.max(.03, (now - (B.stAt || now - 50)) / 1000));
  let sp = Math.hypot(vx, vz); if (sp > 21) { vx *= 21 / sp; vz *= 21 / sp; sp = 21; }
  const was = Math.hypot(B.vx, B.vz);
  if (Math.hypot(x - B.x, z - B.z) > Math.max(was, sp) * dt + 2.5) return;                 // no teleporting the ball
  if (sp > was + 3 && Math.hypot(x - c.st[0], z - c.st[2]) > 2.4) return;                  // only a foot near the ball speeds it up
  B.x = Math.max(P.cx - P.hl - 1, Math.min(P.cx + P.hl + 1, x)); B.z = Math.max(P.cz - P.hw, Math.min(P.cz + P.hw, z));
  B.y = Math.max(0, Math.min(8, y)); B.vx = vx; B.vz = vz; B.vy = Math.max(-20, Math.min(9, vy)); B.stAt = cTime(c, m.q, now); B.touch = c.id;
}
function stepBall(k, dt, now) {
  const P = PITCHES[k], B = balls[k];
  if (B.resetAt) { if (now < B.resetAt) { B.vx *= .9; B.vz *= .9; return; } B.resetAt = 0; ballCenter(B, P); B.sendT = 0; }
  pickOwner(k);
  if (B.owner) { goalCheck(k, P, B, now); return; }   // the owner's browser moves it
  for (const c of pitchPlayers(k)) {           // dribble: walking into the ball pushes it along
    const dx = B.x - c.st[0], dz = B.z - c.st[2], d = Math.hypot(dx, dz);
    if (d < .8 && d > 1e-4 && B.y < 1) {
      const nx = dx / d, nz = dz / d, pv = (c.vx || 0) * nx + (c.vz || 0) * nz, bv = B.vx * nx + B.vz * nz, want = Math.max(1.5, pv * 1.3 + 1);
      if (bv < want) { B.vx += nx * (want - bv); B.vz += nz * (want - bv); }
      B.x = c.st[0] + nx * .8; B.z = c.st[2] + nz * .8; B.touch = c.id;
    }
  }
  B.vy -= 20 * dt; B.y += B.vy * dt; if (B.y <= 0) { B.y = 0; B.vy = B.vy < -2 ? -B.vy * .45 : 0; }
  const f = B.y > .05 ? Math.exp(-.25 * dt) : Math.exp(-1.15 * dt); B.vx *= f; B.vz *= f;
  if (Math.hypot(B.vx, B.vz) < .05) B.vx = B.vz = 0;
  B.x += B.vx * dt; B.z += B.vz * dt;
  goalCheck(k, P, B, now);
  if (k === 'derb' && (B.s[0] + B.s[1] > 0) && now - B.lastGoal > 300000) { B.s = [0, 0]; B.sendT = 0; }   // quiet for 5 minutes: new game
}
function goalCheck(k, P, B, now) {
  const ex = B.x - P.cx, ez = B.z - P.cz;
  if (Math.abs(ez) > P.hw - .3) { B.z = P.cz + Math.sign(ez) * (P.hw - .3); B.vz = -B.vz * .6; }
  if (Math.abs(ex) > P.hl - .3) {
    if (Math.abs(ez) < P.goal - .2 && B.y < 1.6) {   // goal! +x end is team 0's target
      const team = ex > 0 ? 0 : 1; B.s[team]++; B.lastGoal = now; B.resetAt = now + 2600; B.vx *= .15; B.vz *= .15;
      B.owner = null; broadcast({ t: 'g', k, team, s: B.s, by: B.touch || '', ts: now });
      goalCredit(k, P, team, B, now);
      if (k === 'pro' && match) match.s = B.s;
    } else { B.x = P.cx + Math.sign(ex) * (P.hl - .3); B.vx = -B.vx * .6; }
  }
}

// goals for the scorers leaderboard: GN ARENA only, signed-in scorer only; outside a match it needs 2+ players there
// (nobody farms an empty pitch), in a 3v3 match an own goal never counts. The PHP API collects them via /_agoals.
// cinema screen (YouTube): set by mods / the broadcaster through the PHP API (/_acinema); everyone plays it at the same moment
let CV = { id: '', st: 0, paused: false, pos: 0, vol: 70, by: '', at: 0 };
// Kick chat for the wall in the Kick building: the PHP webhook posts each message here (/_achat);
// it goes only to visitors inside that building, and the last 30 are sent to anyone who walks in
// GN Records studio: the record on the DJ deck, heard by everyone inside the studio
let VY = { id: '', n: '', by: '', at: 0 };
const VH = new Map();   // who carries which record in the studio (client id -> { id, n })
function vhSend(cid, to) { const h = VH.get(cid), s = JSON.stringify({ t: 'vh', c: cid, id: h ? h.id : '', n: h ? h.n : '' }); if (to) { if (to.ws.readyState === 1) to.ws.send(s); return; } for (const o of clients.values()) if (o.bld === 'studio' && o.id !== cid && o.ws.readyState === 1) o.ws.send(s); }
function vhDrop(cid) { if (VH.delete(cid)) vhSend(cid); }
function vyTo(c) { const s = JSON.stringify({ t: 'vy', ...VY, el: VY.id ? Date.now() - VY.at : 0 }); /* el: how far into the record it is */ if (c) { if (c.ws.readyState === 1) c.ws.send(s); return; } for (const o of clients.values()) if (o.bld === 'studio' && o.ws.readyState === 1) o.ws.send(s); }
const chatLog = [];
function chatToRoom(list, c) { const s = JSON.stringify({ t: 'kc', l: list, all: !!c }); if (c) { if (c.ws.readyState === 1) c.ws.send(s); return; } for (const o of clients.values()) if (o.bld === 'live' && o.ws.readyState === 1 && o.ws.bufferedAmount < 256 * 1024) o.ws.send(s); }
function cvMsg() { return { t: 'cv', id: CV.id, st: CV.st, paused: CV.paused, pos: CV.pos, vol: CV.vol, by: CV.by, ts: Date.now() }; }
const goalLog = [];
function goalCredit(k, P, team, B, now) {
  if (k !== 'pro') return;   // only the GN ARENA counts for the board, never the derb pitch
  const c = B.touch && clients.get(B.touch); if (!c || !c.voice) return;
  if (k === 'pro' && match && match.st === 'play') { const p = match.players.find(q => q.c && q.c.id === c.id); if (!p || p.team !== team) return; }
  else { let n = 0; for (const o of clients.values()) if (onPitch(o, P, 3)) n++; if (n < 2) return; }
  goalLog.push({ uid: c.voice, name: String(c.name || '').slice(0, 24), k, at: Math.floor(now / 1000) }); if (goalLog.length > 3000) goalLog.shift();
}

// ---------- 3v3 queue and matches ----------
// Money is handled by the PHP API: it takes the 5 GNCOINS, gives a ticket here (local only), and later
// asks this server how the ticket ended (win, loss, draw or refund) before paying out.
const pending = new Map();   // ticket -> { uid, name, exp }
const tickets = new Map();   // ticket -> { uid, name, c, st: 'queued'|'playing'|'done'|'refund', r, at, goneAt }
let queue = [];              // tickets waiting, in order
let match = null, matchSeq = 0;
function tkOk(tk) { return typeof tk === 'string' && /^[a-f0-9]{32}$/.test(tk); }
function tkReady(T) { return !!(T && T.c && clients.has(T.c.id)); }
// tm: each queued player's team (0 red, 1 blue); rd: 1 when that player is connected right now
function queueState() { const Q = queue.map(tk => tickets.get(tk)); return { t: 'mQ', n: queue.length, need: NEED, names: Q.map(T => T.name), tm: Q.map(T => T.team), rd: Q.map(T => tkReady(T) ? 1 : 0), m: match ? matchMsg() : null, ts: Date.now() }; }
function teamOf(team) { if (team === 0 || team === 1) return team; let r = 0, b = 0; for (const tk of queue) { const T = tickets.get(tk); if (T && T.st === 'queued') T.team ? b++ : r++; } return b < r ? 1 : 0; }   // no choice: the smaller team
function matchMsg() { return { id: match.id, st: match.st, start: match.start, end: match.end, s: match.s, w: match.w, p: match.players.map(p => [p.c ? p.c.id : '', p.team, p.name]) }; }
function queueJoin(c, tk, team) {
  if (!tkOk(tk)) return;
  const now = Date.now(); let T = tickets.get(tk);
  if (!T) {
    const P = pending.get(tk); if (!P || P.exp < now) return; pending.delete(tk);
    for (const [k2, o] of tickets) if (o.uid === P.uid && (o.st === 'queued' || o.st === 'playing') && k2 !== tk) return;   // one ticket per person
    T = { uid: P.uid, name: P.name, c, st: 'queued', at: now, team: teamOf(team) }; tickets.set(tk, T); queue.push(tk);
  } else if (T.st === 'queued' || T.st === 'playing') { T.c = c; T.goneAt = 0; if (T.st === 'queued' && (team === 0 || team === 1)) T.team = team;   /* switching sides while waiting */ if (match) for (const p of match.players) if (p.tk === tk) p.c = c; }
  else return;
  c.tk = tk; broadcast(queueState()); tryStart();
}
function queueGone(c) { if (c.tk) { const T = tickets.get(c.tk); if (T && T.c === c) T.goneAt = Date.now(); } }
function tryStart() {
  if (match) return;
  queue = queue.filter(tk => { const T = tickets.get(tk); return T && T.st === 'queued'; });
  const ready = queue.filter(tk => tkReady(tickets.get(tk)));
  const per = NEED / 2, red = ready.filter(tk => !tickets.get(tk).team), blue = ready.filter(tk => tickets.get(tk).team === 1);
  if (red.length < per || blue.length < per) return;   // 3 red + 3 blue, first come first served on each side
  const take = red.slice(0, per).concat(blue.slice(0, per)); queue = queue.filter(tk => !take.includes(tk));
  const now = Date.now();
  match = { id: ++matchSeq, st: 'count', start: now + COUNT_MS, end: now + COUNT_MS + MATCH_MS, s: [0, 0], w: -1,
    players: take.map(tk => { const T = tickets.get(tk); T.st = 'playing'; return { tk, c: T.c, team: T.team ? 1 : 0, name: T.name }; }) };
  balls.pro.s = [0, 0]; ballCenter(balls.pro, PITCHES.pro); balls.pro.resetAt = 0;
  broadcast(queueState());
}
function finishMatch(now, forfeit) {
  const s = match.s, w = forfeit !== undefined ? forfeit : s[0] > s[1] ? 0 : s[1] > s[0] ? 1 : -1;
  match.st = 'end'; match.w = w; match.endedAt = now;
  for (const p of match.players) { const T = tickets.get(p.tk); if (T) { T.st = 'done'; T.r = w < 0 ? 'draw' : p.team === w ? 'win' : 'loss'; T.at = now; } }
  broadcast(queueState());
}
function matchTick(now) {
  for (const [tk, P] of pending) if (P.exp < now) pending.delete(tk);
  for (const [tk, T] of tickets) {
    if (T.st === 'queued' && T.goneAt && now - T.goneAt > 30000) { T.st = 'refund'; T.at = now; queue = queue.filter(x => x !== tk); broadcast(queueState()); }
    if ((T.st === 'done' || T.st === 'refund') && now - T.at > 172800000) tickets.delete(tk);
  }
  if (!match) { if (now - (matchTick.tryT || 0) > 1000) { matchTick.tryT = now; const rd = queue.map(tk => tkReady(tickets.get(tk)) ? 1 : 0).join(''); if (rd !== matchTick.rd) { matchTick.rd = rd; broadcast(queueState()); } tryStart(); } return; }
  if (match.st === 'count' && now >= match.start) { match.st = 'play'; broadcast(queueState()); }
  else if (match.st === 'play') {
    const here = [0, 1].map(team => match.players.some(p => p.team === team && p.c && clients.has(p.c.id)));
    if (now >= match.end) finishMatch(now);
    else if (!here[0] && !here[1]) finishMatch(now, -1);
    else if (!here[0] || !here[1]) { match.lonely = match.lonely || now; if (now - match.lonely > 20000) finishMatch(now, here[0] ? 0 : 1); }
    else match.lonely = 0;
  } else if (match.st === 'end' && now - match.endedAt > 8000) { match = null; balls.pro.s = [0, 0]; broadcast(queueState()); tryStart(); }
}
// local-only endpoints for the PHP API
function matchLocal(req, res) {
  const local = ['127.0.0.1', '::1', '::ffff:127.0.0.1'].includes(req.socket.remoteAddress) && !req.headers['x-forwarded-for'];
  const out = (o, code) => { res.writeHead(code || 200, { 'content-type': 'application/json' }); res.end(JSON.stringify(o)); };
  if (!local) return out({ error: 'forbidden' }, 403);
  const u = new URL(req.url, 'http://x'), tk = u.searchParams.get('tk') || '';
  if (u.pathname === '/_mres') {
    if (!tkOk(tk)) return out({ st: 'unknown' });
    const T = tickets.get(tk); if (T) return out({ st: T.st, r: T.r || null });
    return out({ st: pending.has(tk) ? 'pending' : 'unknown' });
  }
  if (req.method !== 'POST') return out({ error: 'method' }, 405);
  let body = ''; req.on('data', d => { if (body.length < 1024) body += d; });
  req.on('end', () => {
    let b = {}; try { b = JSON.parse(body); } catch {}
    if (u.pathname === '/_vjoin') {
      if (!tkOk(b.tk) || !(+b.uid > 0)) return out({ ok: false });
      vpending.set(b.tk, { uid: +b.uid, name: clean(b.name), look: cleanLook(b.look), mute: +b.mute || 0, role: ['broadcaster', 'admin', 'mod'].includes(b.role) ? b.role : '', exp: Date.now() + 120000 }); return out({ ok: true });
    }
    if (u.pathname === '/_mjoin') {
      if (!tkOk(b.tk) || !(+b.uid > 0)) return out({ ok: false });
      pending.set(b.tk, { uid: +b.uid, name: clean(b.name), exp: Date.now() + 90000 }); return out({ ok: true });
    }
    if (u.pathname === '/_mleave') {
      if (pending.delete(b.tk)) return out({ ok: true });
      const T = tickets.get(b.tk); if (!T) return out({ ok: true });
      if (T.st === 'queued' || T.st === 'refund') { T.st = 'refund'; T.at = Date.now(); queue = queue.filter(x => x !== b.tk); broadcast(queueState()); return out({ ok: true }); }
      return out({ ok: false, st: T.st });
    }
    out({ error: 'unknown' }, 404);
  });
}
let footLast = Date.now();
setInterval(() => {
  const now = Date.now(), dt = Math.min(.1, (now - footLast) / 1000); footLast = now;
  for (const k in balls) {
    const B = balls[k]; stepBall(k, dt, now);
    const moving = B.vx || B.vz || B.y > 0 || B.vy || B.owner;
    B.sendT -= dt;
    if ((moving && B.sendT <= 0) || (!moving && B.moving) || B.sendT < -1) {
      B.sendT = .05; broadcast({ t: 'f', k, b: [B.x, B.z, B.y, B.vx, B.vz, B.vy].map(v => Math.round(v * 100) / 100), s: B.s, r: B.resetAt ? 1 : 0, o: B.owner || '', ts: B.owner ? (B.stAt || now) : now });
    }
    B.moving = !!moving;
  }
  matchTick(now);
}, 33);

// ================= text chat (bottom left of the page) =================
// Only players signed in with Kick can write; players muted by a mod can't. 5 messages per 10 s, no repeats.
// The last 40 messages are kept in memory and sent to people who join. Mods can delete a message.
const CHAT = []; let CHN = 0;
function chatSay(c, m) {
  if (!c.voice) return send(c.ws, { t: 'chx', e: 'join' });
  if (c.vmute && c.vmute > Date.now()) return send(c.ws, { t: 'chx', e: 'muted', until: c.vmute });
  const text = String(m.m || '').replace(/[\u0000-\u001f\u007f\u200b-\u200f\u2028-\u202e]/g, '').replace(/\s+/g, ' ').trim().slice(0, 160); if (!text) return;
  const now = Date.now(); c.chT = (c.chT || []).filter(t => now - t < 10000);
  if (c.chT.length >= 5) return send(c.ws, { t: 'chx', e: 'slow' });
  if (c.chLast === text && now - (c.chLastT || 0) < 30000) return send(c.ws, { t: 'chx', e: 'same' });
  c.chT.push(now); c.chLast = text; c.chLastT = now;
  const e = { id: ++CHN, u: c.id, uid: c.voice, n: c.name, r: pubRole(c.role), m: text, ts: now };
  CHAT.push(e); if (CHAT.length > 40) CHAT.shift();
  broadcast(Object.assign({ t: 'ch' }, e));
}
function chatDel(c, m) {
  if (!['broadcaster', 'admin', 'mod'].includes(c.role)) return;
  const id = +m.id, i = CHAT.findIndex(e => e.id === id); if (i >= 0) CHAT.splice(i, 1);
  broadcast({ t: 'chd', id });
}

// ================= voice chat (push to talk) =================
// Only signed-in visitors can talk: the PHP API gives them a one-time ticket. Frames are 16 kHz
// mu-law audio; the server passes each frame to the people within earshot who have voice on.
const vpending = new Map();
const EARSHOT = 56;   // 45 x 1.25
function voiceBind(c, tk) {
  const P = tkOk(tk) && vpending.get(tk); if (!P || P.exp < Date.now()) return;
  vpending.delete(tk); c.voice = P.uid; c.name = P.name || c.name; c.look = P.look || {}; c.vmute = P.mute || 0; c.role = P.role || '';
  send(c.ws, { t: 'vok' }); send(c.ws, { t: 'me', n: c.name, l: c.look, r: c.role }); if (c.vmute > Date.now()) send(c.ws, { t: 'muted', until: c.vmute });
  if (c.named) broadcast({ t: 'n', id: c.id, n: c.name, l: c.look, r: pubRole(c.role) }, c);
  seen(P.uid).live = Date.now();
}
function voiceFrame(c, buf) {
  if (!c.voice || !c.st || buf.length < 2 || buf.length > 1400) return;
  if (c.vmute && c.vmute > Date.now()) return;            // muted by a moderator
  if (--c.vtok < 0) return;
  const idb = Buffer.from(c.id, 'latin1'), out = Buffer.concat([Buffer.from([idb.length]), idb, buf]);
  for (const o of clients.values()) {
    if (o === c || !o.listen || !o.st || o.ws.readyState !== 1 || o.ws.bufferedAmount > 128 * 1024) continue;
    if (Math.hypot(o.st[0] - c.st[0], o.st[2] - c.st[2]) > EARSHOT) continue;
    o.ws.sendBinary(out);
  }
}
setInterval(() => { const now = Date.now(); for (const [k, P] of vpending) if (P.exp < now) vpending.delete(k); }, 30000);

// ================= what the server saw a signed-in player do =================
// The PHP API asks these questions before it pays coins or accepts a score, instead of
// believing the browser: verified race laps, where the player has been, what they drove.
const TRACK = require('./track.json'), COAST = require('./coast.json');
const LAP_A0 = -Math.PI * .25, TW = 7, LAP_MIN_MS = 3500, MAX_SPEED = 120;   // cars are 1.6x faster now: fastest real laps about 4.5 s
const LOOK_SLOTS = ['skin', 'hat', 'top', 'bottom', 'shoes', 'back', 'pet', 'car'];
// Wall of Fame data pushed by the Kick bot: top chatters this week + last champion
// a Kick sub / resub / gifted subs event for the celebration at the spawn
function cleanSub(v) {
  if (!v || typeof v !== 'object' || !['new', 'renew', 'gift'].includes(v.kind)) return null;
  const n = (x, hi) => Math.max(1, Math.min(hi, +x || 1)) | 0;
  return { kind: v.kind, name: clean(v.name).slice(0, 24), count: n(v.count, 100), months: n(v.months, 120) };
}
fs.watchFile(INDEX, { interval: 4000 }, () => { const b = readBuild(); if (b && b !== BUILD) { BUILD = b; broadcast({ t: 'build', build: b }); } });
function cleanFame(f) {
  if (!f || typeof f !== 'object') return null; const s = v => String(v || '').slice(0, 24), n = v => Math.max(0, Math.min(1e7, +v || 0)) | 0;
  return { week: (Array.isArray(f.week) ? f.week : []).slice(0, 7).map(r => ({ n: s(r && r.n), x: n(r && r.x) })), champ: f.champ && typeof f.champ === 'object' ? { n: s(f.champ.n), w: s(f.champ.w), x: n(f.champ.x) } : null };
}
function cleanLook(l) { const L = {}; if (l && typeof l === 'object') for (const k of LOOK_SLOTS) if (typeof l[k] === 'string' && /^[a-z0-9_]{1,24}$/.test(l[k])) L[k] = l[k]; return L; }
function ring(arr, a) { a = Math.atan2(Math.sin(a), Math.cos(a)); const f = (a + Math.PI) / (Math.PI * 2) * 720, i = Math.min(719, Math.max(0, Math.floor(f))), k = f - i; return arr[i] * (1 - k) + arr[i + 1] * k; }
function rectS(R, x, z) { const qx = Math.abs(x - R.x) - R.hx + R.r, qz = Math.abs(z - R.z) - R.hz + R.r; return Math.hypot(Math.max(qx, 0), Math.max(qz, 0)) + Math.min(Math.max(qx, qz), 0) - R.r; }
const LANDS = [{ x: -101, z: -2, hx: 26, hz: 40, r: 10 }, { x: 96, z: 14, hx: 29, hz: 36, r: 10 }];
function inSea(x, z) { return Math.hypot(x, z) > ring(COAST, Math.atan2(z, x)) + 2 && LANDS.every(R => rectS(R, x, z) > 2); }
const seenBy = new Map();   // uid -> { live, veh:Set, sea, trail:[[t,x,z]], laps:[{ms,at}] }
function seen(uid) { let S = seenBy.get(uid); if (!S) { S = { live: 0, veh: new Set(), sea: 0, trail: [], laps: [] }; seenBy.set(uid, S); } return S; }
function observe(c, x, z, v, now) {
  const S = seen(c.voice); S.live = now;
  if (v && !v.startsWith('ps')) S.veh.add(v);
  if (!v && inSea(x, z)) S.sea = now;
  const last = S.trail[S.trail.length - 1];
  if (!last || now - last[0] > 400) { S.trail.push([now, x, z]); while (S.trail.length && now - S.trail[0][0] > 300000) S.trail.shift(); }
  lapStep(c, S, x, z, v, now);
}
// the same lap rules as the game: four quarter sectors in order, on track, without stopping or teleporting
function lapStep(c, S, x, z, v, now) {
  const L = c.lap || (c.lap = { prev: null, on: false });
  if (v !== 'race') { L.prev = null; L.on = false; return; }
  const a = Math.atan2(z, x), td = Math.abs(Math.hypot(x, z) - ring(TRACK, a));
  const rel = (((a - LAP_A0) % (Math.PI * 2)) + Math.PI * 2) % (Math.PI * 2), sec = Math.floor(rel / (Math.PI / 2));
  if (L.prev !== null) {
    const dt = (now - L.t) / 1000, d = Math.hypot(x - L.x, z - L.z);
    if (dt > 1.5 || d > MAX_SPEED * Math.max(dt, .2) + 3) L.valid = false;   // a gap or a jump: this lap does not count
    L.wd = (L.wd || 0) + d; L.wt = (L.wt || 0) + dt; if (L.wt >= .6) { if (L.wd / L.wt > MAX_SPEED) L.valid = false; L.wd = 0; L.wt = 0; }
    if (td < TW) {
      if (L.prev === 3 && sec === 0) {
        const back = Math.PI * 2 - L.rel, f = back / Math.max(1e-6, back + rel), tc = L.t + (now - L.t) * f;
        if (L.on && L.exp === 4 && L.valid) { const ms = Math.round(tc - L.t0); if (ms >= LAP_MIN_MS) { S.laps.push({ ms, at: Math.round(tc) }); if (S.laps.length > 30) S.laps.shift(); } }
        L.on = true; L.t0 = tc; L.exp = 1; L.valid = true; L.off = 0;
      } else if (L.prev === 0 && sec === 3) L.on = false;
    }
    if (L.on) {
      if (sec === L.exp && L.exp < 4) L.exp++;
      else if (sec !== L.exp - 1 && !(L.exp === 4 && sec === 3)) L.valid = false;
      if (td > TW / 2 + 2.6) { L.off = (L.off || 0) + dt; if (L.off > 1.2) L.valid = false; }
    }
  }
  L.prev = sec; L.rel = rel; L.t = now; L.x = x; L.z = z;
}
function accountLocal(req, res) {
  const local = ['127.0.0.1', '::1', '::ffff:127.0.0.1'].includes(req.socket.remoteAddress) && !req.headers['x-forwarded-for'];
  const out = (o, code) => { res.writeHead(code || 200, { 'content-type': 'application/json' }); res.end(JSON.stringify(o)); };
  if (!local) return out({ error: 'forbidden' }, 403);
  const u = new URL(req.url, 'http://x'), uid = +u.searchParams.get('uid') || 0, S = seenBy.get(uid), now = Date.now();
  if (u.pathname === '/_agoals') return out({ g: goalLog.splice(0, goalLog.length) });
  // a house was bought or redecorated: everyone inside it sees the change at once
  if (u.pathname === '/_ahouse' && req.method === 'POST') {
    let body = ''; req.on('data', d => { if (body.length < 65536) body += d; });
    req.on('end', () => { let b = {}; try { b = JSON.parse(body); } catch {}
      const h = String(b.h || ''); if (!/^-?\d{1,5}_-?\d{1,5}$/.test(h)) return out({ error: 'bad' }, 400);
      const s = JSON.stringify({ t: 'hs', h, d: b.d && typeof b.d === 'object' ? b.d : null, o: String(b.o || '').slice(0, 24) });
      for (const o of clients.values()) if (o.ws.readyState === 1 && (o.bld === 'h' + h || o.bld === '')) { if (o.bld === '' && !b.own) continue; o.ws.send(s); }
      out({ ok: true }); });
    return;
  }
  if (u.pathname === '/_achat' && req.method === 'POST') {
    let body = ''; req.on('data', d => { if (body.length < 4096) body += d; });
    req.on('end', () => { let b = {}; try { b = JSON.parse(body); } catch {}
      const n = String(b.n || '').slice(0, 26), m = String(b.m || '').slice(0, 300), col = /^#[0-9a-fA-F]{6}$/.test(String(b.c || '')) ? b.c : '';
      if (!n || !m) return out({ error: 'bad' }, 400);
      const e = { n, m, c: col, t: Date.now() }; chatLog.push(e); if (chatLog.length > 30) chatLog.shift(); chatToRoom([e]); out({ ok: true }); });
    return;
  }
  if (u.pathname === '/_acinema' && req.method === 'POST') {
    let body = ''; req.on('data', d => { if (body.length < 2048) body += d; });
    req.on('end', () => { let b = {}; try { b = JSON.parse(body); } catch {}
      const now = Date.now(), a = String(b.a || ''), vol = Number.isFinite(+b.vol) ? Math.max(0, Math.min(100, Math.round(+b.vol))) : CV.vol;
      if (a === 'play' && /^[A-Za-z0-9_-]{11}$/.test(String(b.id || ''))) CV = { id: String(b.id), st: now + 1500, paused: false, pos: 0, vol, by: String(b.by || '').slice(0, 24), at: now };   // starts 1.5 s from now on every screen
      else if (a === 'pause' && CV.id && !CV.paused) { CV.pos = Math.max(0, (now - CV.st) / 1000); CV.paused = true; }
      else if (a === 'resume' && CV.id && CV.paused) { CV.st = now + 800 - CV.pos * 1000; CV.paused = false; }
      else if (a === 'vol' && CV.id) CV.vol = vol;
      else if (a === 'seek' && CV.id && Number.isFinite(+b.pos)) { const pos = Math.max(0, Math.min(86400, +b.pos)); if (CV.paused) CV.pos = pos; else CV.st = now + 400 - pos * 1000; }
      else if (a === 'stop') CV = { id: '', st: 0, paused: false, pos: 0, vol: CV.vol, by: '', at: now };
      else return out({ error: 'bad' }, 400);
      broadcast(cvMsg()); out({ ok: true, cv: cvMsg() }); });
    return;
  }
  if (u.pathname === '/_acinema') return out({ cv: cvMsg() });
  if (u.pathname === '/_agf' && req.method === 'POST') { req.resume(); req.on('end', () => { broadcast({ t: 'gf' }); out({ ok: true }); }); return; }   // the graffiti wall changed
  if (u.pathname === '/_alook' && req.method === 'POST') {      // the player changed outfit: show it to everyone
    let body = ''; req.on('data', d => { if (body.length < 2048) body += d; });
    req.on('end', () => { let b = {}; try { b = JSON.parse(body); } catch {}
      const look = cleanLook(b.look), id2 = +b.uid || 0;
      for (const c of clients.values()) if (c.voice === id2) { c.look = look; broadcast({ t: 'n', id: c.id, n: c.name, l: look }); }
      out({ ok: true }); });
    return;
  }
  if (u.pathname === '/_akit') { const since = +u.searchParams.get('since') || 0; return out({ kit: S && S.kit ? S.kit.filter(k => k.at > since) : [] }); }
  if (u.pathname === '/_alaps') { const since = +u.searchParams.get('since') || 0; return out({ laps: S ? S.laps.filter(l => l.at > since) : [] }); }
  if (u.pathname === '/_anear') {
    const x = +u.searchParams.get('x'), z = +u.searchParams.get('z'), r = Math.min(30, +u.searchParams.get('r') || 5), secs = Math.min(300, +u.searchParams.get('s') || 30);
    const hit = !!S && S.trail.some(p => now - p[0] <= secs * 1000 && Math.hypot(p[1] - x, p[2] - z) <= r);
    return out({ near: hit });
  }
  if (u.pathname === '/_aplayers') return out({ players: [...clients.values()].filter(c => c.named).map(c => ({ id: c.id, uid: c.voice || 0, name: c.name, role: c.role || '', b: c.bld || '', x: c.st ? c.st[0] : 0, z: c.st ? c.st[2] : 0, muted: c.vmute > now ? c.vmute : 0 })) });
  if ((u.pathname === '/_amute' || u.pathname === '/_arole') && req.method === 'POST') {
    let body = ''; req.on('data', d => { if (body.length < 512) body += d; });
    req.on('end', () => { let b = {}; try { b = JSON.parse(body); } catch {}
      for (const c of clients.values()) if (c.voice && c.voice === +b.uid) {
        if (u.pathname === '/_amute') { c.vmute = +b.until || 0; send(c.ws, { t: 'muted', until: c.vmute }); }
        else { c.role = ['broadcaster', 'admin', 'mod'].includes(b.role) ? b.role : ''; broadcast({ t: 'n', id: c.id, n: c.name, l: c.look || {}, r: pubRole(c.role) }); send(c.ws, { t: 'me', n: c.name, l: c.look || {}, r: c.role }); }
      }
      out({ ok: true }); });
    return;
  }
  if (u.pathname === '/_aseen') return out(S ? { live: S.live, veh: [...S.veh], sea: S.sea, laps: S.laps.length } : { live: 0, veh: [], sea: 0, laps: 0 });
  out({ error: 'unknown' }, 404);
}

server.listen(PORT, HOST, () => console.log(`gn-live on ${HOST}:${PORT}`));
