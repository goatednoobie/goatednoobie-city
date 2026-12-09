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
  { const ws = accept(req, sock, 1024); if (!ws) return;
    const id = (++seq).toString(36) + Math.random().toString(36).slice(2, 6);
    const c = { id, ws, ip, name: 'Guest', st: null, dirty: false, named: false, tokens: 30, last: Date.now() };
    clients.set(id, c); perIp.set(ip, (perIp.get(ip) || 0) + 1);
    // hello: your id, everyone's names and last positions
    send(ws, { t: 'w', ts: Date.now(), you: id, c: clients.size, all: [...clients.values()].filter(o => o !== c && o.named).map(o => [o.id, o.name, ...(o.st || [0, 0, 0, 0, 0, Date.now(), '']), o.look]) });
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
        c.st = [x, y || 0, z, r || 0, m.h ? 1 : 0, Date.now(), v]; c.dirty = true;
      }
    });
    ws.on('close', () => {
      clients.delete(id); const n = (perIp.get(ip) || 1) - 1; if (n > 0) perIp.set(ip, n); else perIp.delete(ip);
      broadcast({ t: 'x', id });
    });
  }
});

function broadcast(obj, except) { const s = JSON.stringify(obj); for (const c of clients.values()) if (c !== except && c.ws.readyState === 1 && c.ws.bufferedAmount < 256 * 1024) c.ws.send(s); }

// one combined snapshot of everyone who moved, 10 times a second
setInterval(() => {
  const now = Date.now(), moved = [];
  for (const c of clients.values()) {
    c.tokens = Math.min(30, c.tokens + 2);
    if (now - c.last > 60000) { c.ws.terminate(); continue; }   // silent for a minute: drop
    if (c.dirty && c.named) { moved.push([c.id, ...c.st]); c.dirty = false; }
  }
  const s = JSON.stringify({ t: 's', ts: now, c: clients.size, p: moved });
  if (!moved.length && (now / TICK_MS | 0) % 20) return;     // nothing moved: only send the count every 2 s
  for (const c of clients.values()) if (c.ws.readyState === 1 && c.ws.bufferedAmount < 256 * 1024) c.ws.send(s);
}, TICK_MS);

server.listen(PORT, HOST, () => console.log(`gn-live on ${HOST}:${PORT}`));
