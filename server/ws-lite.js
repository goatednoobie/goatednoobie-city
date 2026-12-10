// Minimal WebSocket server side (RFC 6455) using only Node's built-in modules.
// Text and binary messages, no extensions. Enough for small JSON messages and short voice frames.
'use strict';
const crypto = require('crypto');
const { EventEmitter } = require('events');
const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

class Conn extends EventEmitter {
  constructor(sock, maxPayload) {
    super(); this.sock = sock; this.max = maxPayload; this.buf = Buffer.alloc(0); this.readyState = 1;
    sock.setNoDelay(true);
    sock.on('data', d => this._data(d));
    sock.on('close', () => this._closed());
    sock.on('error', () => this._closed());
  }
  get bufferedAmount() { return this.sock.writableLength; }
  send(str) { if (this.readyState !== 1) return; this.sock.write(frame(0x1, Buffer.from(str))); }
  sendBinary(buf) { if (this.readyState !== 1) return; this.sock.write(frame(0x2, buf)); }
  close() { if (this.readyState !== 1) return; this.readyState = 2; try { this.sock.end(frame(0x8, Buffer.alloc(0))); } catch {} }
  terminate() { this.sock.destroy(); this._closed(); }
  _closed() { if (this.readyState === 3) return; this.readyState = 3; this.emit('close'); }
  _data(d) {
    this.buf = this.buf.length ? Buffer.concat([this.buf, d]) : d;
    if (this.buf.length > this.max * 64) return this.terminate();
    while (this.buf.length >= 2) {
      const b0 = this.buf[0], b1 = this.buf[1], fin = b0 & 0x80, op = b0 & 0x0f, masked = b1 & 0x80;
      let len = b1 & 0x7f, off = 2;
      if (!masked) return this.terminate();            // clients must mask
      if (len === 126) { if (this.buf.length < 4) return; len = this.buf.readUInt16BE(2); off = 4; }
      else if (len === 127) return this.terminate();   // far too big for us
      if (len > this.max) return this.terminate();
      if (this.buf.length < off + 4 + len) return;
      const mask = this.buf.subarray(off, off + 4), data = Buffer.from(this.buf.subarray(off + 4, off + 4 + len));
      for (let i = 0; i < data.length; i++) data[i] ^= mask[i & 3];
      this.buf = this.buf.subarray(off + 4 + len);
      if (!fin) return this.terminate();                // no fragmented messages
      if (op === 0x1) this.emit('message', data.toString('utf8'));
      else if (op === 0x2) this.emit('binary', data);
      else if (op === 0x8) { this.close(); this.sock.destroy(); }
      else if (op === 0x9) { if (this.readyState === 1) this.sock.write(frame(0xA, data)); }
    }
  }
}

function frame(op, payload) {
  const n = payload.length, head = n < 126 ? Buffer.from([0x80 | op, n]) : Buffer.from([0x80 | op, 126, n >> 8, n & 255]);
  if (n > 65535) throw new Error('frame too big');
  return Buffer.concat([head, payload]);
}

// Complete the HTTP upgrade. Returns a Conn, or null if the request is not a valid WebSocket handshake.
function accept(req, sock, maxPayload = 1024) {
  const key = req.headers['sec-websocket-key'];
  if (!key || (req.headers.upgrade || '').toLowerCase() !== 'websocket' || req.headers['sec-websocket-version'] !== '13') { sock.write('HTTP/1.1 400 Bad Request\r\n\r\n'); sock.destroy(); return null; }
  const acc = crypto.createHash('sha1').update(key + GUID).digest('base64');
  sock.write('HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: ' + acc + '\r\n\r\n');
  return new Conn(sock, maxPayload);
}

module.exports = { accept };
