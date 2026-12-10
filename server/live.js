// GoatedNoobie City - live visitors server.
// Visitors send their position (about 10 times a second while moving).
// The server sends everyone one combined update 10 times a second, so traffic stays small.
'use strict';
const http = require('http');
const { accept } = require('./ws-lite');

const PORT = +process.env.PORT || 8787;
const HOST = process.env.HOST || '127.0.0.1';
const MAX_CLIENTS = +process.env.MAX_CLIENTS || 400;
const MAX_PER_IP = +process.env.MAX_PER_IP || 6;
const ORIGINS = (process.env.ORIGINS || 'https://goatednoobie.live,https://www.goatednoobie.live').split(',').map(s => s.trim()).filter(Boolean);
const TICK_MS = 100;

const GAMES = new Set(['race', 'tetris', 'racing', 'dish', 'snack', 'farm']);
const server = http.createServer((req, res) => {
  // leaderboard changed: only from the PHP API on this same machine (nginx never forwards this path)
  if (req.url === '/_notify' && req.method === 'POST') {
    const local = ['127.0.0.1', '::1', '::ffff:127.0.0.1'].includes(req.socket.remoteAddress) && !req.headers['x-forwarded-for'];
    if (!local) { res.writeHead(403); res.end(); return; }
    let body = ''; req.on('data', d => { if (body.length < 512) body += d; });
    req.on('end', () => { let g = []; try { g = (JSON.parse(body).g || []).filter(x => GAMES.has(x)); } catch {}
      if (g.length) broadcast({ t: 'b', g }); res.writeHead(204); res.end(); });
    return;
  }
  if (req.url.startsWith('/_m') || req.url.startsWith('/_v')) return matchLocal(req, res);
  if (req.url === '/live/health') { res.writeHead(200, { 'content-type': 'application/json' }); res.end(JSON.stringify({ ok: true, online: clients.size })); return; }
  res.writeHead(404); res.end();
});
const clients = new Map();   // id -> client
const perIp = new Map();
let seq = 0;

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
    const c = { id, ws, ip, name: 'Guest', st: null, dirty: false, named: false, tokens: 30, last: Date.now(), vtok: 40, listen: true };
    clients.set(id, c); perIp.set(ip, (perIp.get(ip) || 0) + 1);
    // hello: your id, everyone's names and last positions
    send(ws, { t: 'w', ts: Date.now(), you: id, c: clients.size, all: [...clients.values()].filter(o => o !== c && o.named).map(o => [o.id, o.name, ...(o.st || [0, 0, 0, 0, 0, Date.now(), '']), o.look]) });
    send(ws, queueState());
    ws.on('message', raw => {
      c.last = Date.now();
      if (--c.tokens < 0) return;               // more than ~20 messages a second: ignore
      let m; try { m = JSON.parse(raw); } catch { return; }
      if (!m || typeof m !== 'object') return;
      if (m.t === 'n') {
        c.name = clean(m.n); c.named = true;
        if (m.l && typeof m.l === 'object') { const L = {}; for (const k of ['skin', 'hat', 'top', 'bottom', 'shoes', 'pet', 'car']) if (typeof m.l[k] === 'string' && /^[a-z0-9_]{1,24}$/.test(m.l[k])) L[k] = m.l[k]; c.look = L; }
        broadcast({ t: 'n', id, n: c.name, l: c.look || {} }, c);
      } else if (m.t === 'p') {
        const x = num(m.x, 5000), y = num(m.y, 500), z = num(m.z, 5000), r = num(typeof m.r === 'number' ? Math.atan2(Math.sin(m.r), Math.cos(m.r)) : 0, 4);
        if (x === null || z === null) return;
        const v = typeof m.v === 'string' && /^[a-z]{0,12}$/.test(m.v) ? m.v : '';
        const now = Date.now(); if (c.st && now > c.st[5]) { const dt = Math.max(.05, (now - c.st[5]) / 1000); c.vx = Math.max(-14, Math.min(14, (x - c.st[0]) / dt)); c.vz = Math.max(-14, Math.min(14, (z - c.st[2]) / dt)); }
        c.st = [x, y || 0, z, r || 0, m.h ? 1 : 0, now, v]; c.dirty = true;
      } else if (m.t === 'k') kick(c, m);
      else if (m.t === 'mq') queueJoin(c, m.tk);
      else if (m.t === 'vt') voiceBind(c, m.tk);
      else if (m.t === 'vl') c.listen = !!m.on;
    });
    ws.on('binary', buf => voiceFrame(c, buf));
    ws.on('close', () => {
      clients.delete(id); queueGone(c); const n = (perIp.get(ip) || 1) - 1; if (n > 0) perIp.set(ip, n); else perIp.delete(ip);
      broadcast({ t: 'x', id });
    });
  }
});

function broadcast(obj, except) { const s = JSON.stringify(obj); for (const c of clients.values()) if (c !== except && c.ws.readyState === 1 && c.ws.bufferedAmount < 256 * 1024) c.ws.send(s); }

// one combined snapshot of everyone who moved, 10 times a second
setInterval(() => {
  const now = Date.now(), moved = [];
  for (const c of clients.values()) {
    c.tokens = Math.min(30, c.tokens + 2); c.vtok = Math.min(40, c.vtok + 3);
    if (now - c.last > 60000) { c.ws.terminate(); continue; }   // silent for a minute: drop
    if (c.dirty && c.named) { moved.push([c.id, ...c.st]); c.dirty = false; }
  }
  const s = JSON.stringify({ t: 's', ts: now, c: clients.size, p: moved });
  if (!moved.length && (now / TICK_MS | 0) % 20) return;     // nothing moved: only send the count every 2 s
  for (const c of clients.values()) if (c.ws.readyState === 1 && c.ws.bufferedAmount < 256 * 1024) c.ws.send(s);
}, TICK_MS);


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
  c.kickAt = now + 300; B.sendT = 0; B.touch = c.id;
}
function stepBall(k, dt, now) {
  const P = PITCHES[k], B = balls[k];
  if (B.resetAt) { if (now < B.resetAt) { B.vx *= .9; B.vz *= .9; return; } B.resetAt = 0; ballCenter(B, P); B.sendT = 0; }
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
  const ex = B.x - P.cx, ez = B.z - P.cz;
  if (Math.abs(ez) > P.hw - .3) { B.z = P.cz + Math.sign(ez) * (P.hw - .3); B.vz = -B.vz * .6; }
  if (Math.abs(ex) > P.hl - .3) {
    if (Math.abs(ez) < P.goal - .2 && B.y < 1.6) {   // goal! +x end is team 0's target
      const team = ex > 0 ? 0 : 1; B.s[team]++; B.lastGoal = now; B.resetAt = now + 2600; B.vx *= .15; B.vz *= .15;
      broadcast({ t: 'g', k, team, s: B.s, by: B.touch || '', ts: now });
      if (k === 'pro' && match) match.s = B.s;
    } else { B.x = P.cx + Math.sign(ex) * (P.hl - .3); B.vx = -B.vx * .6; }
  }
  if (k === 'derb' && (B.s[0] + B.s[1] > 0) && now - B.lastGoal > 300000) { B.s = [0, 0]; B.sendT = 0; }   // quiet for 5 minutes: new game
}

// ---------- 3v3 queue and matches ----------
// Money is handled by the PHP API: it takes the 5 GNCOINS, gives a ticket here (local only), and later
// asks this server how the ticket ended (win, loss, draw or refund) before paying out.
const pending = new Map();   // ticket -> { uid, name, exp }
const tickets = new Map();   // ticket -> { uid, name, c, st: 'queued'|'playing'|'done'|'refund', r, at, goneAt }
let queue = [];              // tickets waiting, in order
let match = null, matchSeq = 0;
function tkOk(tk) { return typeof tk === 'string' && /^[a-f0-9]{32}$/.test(tk); }
function queueState() { return { t: 'mQ', n: queue.length, need: NEED, names: queue.map(tk => tickets.get(tk).name), m: match ? matchMsg() : null, ts: Date.now() }; }
function matchMsg() { return { id: match.id, st: match.st, start: match.start, end: match.end, s: match.s, w: match.w, p: match.players.map(p => [p.c ? p.c.id : '', p.team, p.name]) }; }
function queueJoin(c, tk) {
  if (!tkOk(tk)) return;
  const now = Date.now(); let T = tickets.get(tk);
  if (!T) {
    const P = pending.get(tk); if (!P || P.exp < now) return; pending.delete(tk);
    for (const [k2, o] of tickets) if (o.uid === P.uid && (o.st === 'queued' || o.st === 'playing') && k2 !== tk) return;   // one ticket per person
    T = { uid: P.uid, name: P.name, c, st: 'queued', at: now }; tickets.set(tk, T); queue.push(tk);
  } else if (T.st === 'queued' || T.st === 'playing') { T.c = c; T.goneAt = 0; if (match) for (const p of match.players) if (p.tk === tk) p.c = c; }
  else return;
  c.tk = tk; broadcast(queueState()); tryStart();
}
function queueGone(c) { if (c.tk) { const T = tickets.get(c.tk); if (T && T.c === c) T.goneAt = Date.now(); } }
function tryStart() {
  if (match) return;
  queue = queue.filter(tk => { const T = tickets.get(tk); return T && T.st === 'queued'; });
  const ready = queue.filter(tk => { const T = tickets.get(tk); return T.c && clients.has(T.c.id); });
  if (ready.length < NEED) return;
  const take = ready.slice(0, NEED); queue = queue.filter(tk => !take.includes(tk));
  const now = Date.now();
  match = { id: ++matchSeq, st: 'count', start: now + COUNT_MS, end: now + COUNT_MS + MATCH_MS, s: [0, 0], w: -1,
    players: take.map((tk, i) => { const T = tickets.get(tk); T.st = 'playing'; return { tk, c: T.c, team: i % 2, name: T.name }; }) };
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
  if (!match) return;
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
      vpending.set(b.tk, { uid: +b.uid, exp: Date.now() + 120000 }); return out({ ok: true });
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
    const moving = B.vx || B.vz || B.y > 0 || B.vy;
    B.sendT -= dt;
    if ((moving && B.sendT <= 0) || (!moving && B.moving) || B.sendT < -1) {
      B.sendT = .066; broadcast({ t: 'f', k, b: [B.x, B.z, B.y, B.vx, B.vz, B.vy].map(v => Math.round(v * 100) / 100), s: B.s, r: B.resetAt ? 1 : 0, ts: now });
    }
    B.moving = !!moving;
  }
  matchTick(now);
}, 33);

// ================= voice chat (push to talk) =================
// Only signed-in visitors can talk: the PHP API gives them a one-time ticket. Frames are 16 kHz
// mu-law audio; the server passes each frame to the people within earshot who have voice on.
const vpending = new Map();
const EARSHOT = 45;
function voiceBind(c, tk) {
  const P = tkOk(tk) && vpending.get(tk); if (!P || P.exp < Date.now()) return;
  vpending.delete(tk); c.voice = P.uid; send(c.ws, { t: 'vok' });
}
function voiceFrame(c, buf) {
  if (!c.voice || !c.st || buf.length < 2 || buf.length > 1400) return;
  if (--c.vtok < 0) return;
  const idb = Buffer.from(c.id, 'latin1'), out = Buffer.concat([Buffer.from([idb.length]), idb, buf]);
  for (const o of clients.values()) {
    if (o === c || !o.listen || !o.st || o.ws.readyState !== 1 || o.ws.bufferedAmount > 128 * 1024) continue;
    if (Math.hypot(o.st[0] - c.st[0], o.st[2] - c.st[2]) > EARSHOT) continue;
    o.ws.sendBinary(out);
  }
}
setInterval(() => { const now = Date.now(); for (const [k, P] of vpending) if (P.exp < now) vpending.delete(k); }, 30000);

server.listen(PORT, HOST, () => console.log(`gn-live on ${HOST}:${PORT}`));
