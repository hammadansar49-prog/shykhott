"use strict";

const http = require("http");
const fs = require("fs");
const path = require("path");
const tls = require("tls");

const ROOT = __dirname;
const PORT = Number(process.env.PORT || 8080);
const PROJECT_ID = "shykh-otp";
const API_KEY = "AIzaSyDF7XlSjzLHGdYXgTClvYSGMqYnhbx3JcM";

const MIME = {
  ".html": "text/html; charset=utf-8",
  ".js": "text/javascript; charset=utf-8",
  ".css": "text/css; charset=utf-8",
  ".png": "image/png",
  ".svg": "image/svg+xml",
  ".xml": "application/xml; charset=utf-8",
  ".txt": "text/plain; charset=utf-8",
  ".php": "application/json; charset=utf-8"
};

http.createServer(async (req, res) => {
  try {
    const url = new URL(req.url, `http://${req.headers.host}`);
    if (url.pathname === "/otp-fetch.php") {
      await handleOtp(req, res);
      return;
    }
    if (url.pathname === "/otp-health.php") {
      sendJson(res, 200, {
        local_node_server: true,
        imap_supported: true,
        firestore_project: PROJECT_ID,
        fetch_method: "POST /otp-fetch.php"
      });
      return;
    }
    serveFile(url.pathname, res);
  } catch (error) {
    sendJson(res, 500, { status: "error", message: error.message });
  }
}).listen(PORT, () => {
  console.log(`SHYKHOTT OTP local server running: http://localhost:${PORT}`);
  console.log(`Open admin: http://localhost:${PORT}/otp-admin.html`);
});

async function handleOtp(req, res) {
  if (req.method === "OPTIONS") {
    res.writeHead(204, corsHeaders());
    res.end();
    return;
  }
  if (req.method !== "POST") {
    sendJson(res, 405, { status: "error", message: "POST only" });
    return;
  }

  const body = await readJson(req);
  const email = String(body.email || "").trim().toLowerCase();
  const linkToken = String(body.linkToken || "").trim();
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
    sendJson(res, 400, { status: "error", message: "Valid email is required" });
    return;
  }
  if (!linkToken) {
    sendJson(res, 400, { status: "error", message: "Customer code is required" });
    return;
  }

  const validLink = await validateOtpLink(email, linkToken);
  if (!validLink) {
    sendJson(res, 403, { status: "error", message: "Customer code invalid or expired" });
    return;
  }

  const account = await findAccount(email);
  if (!account) {
    sendJson(res, 200, { status: "not_found" });
    return;
  }

  try {
    const result = await fetchNetflixOtp(account.email, account.appPassword);
    if (result?.otp) {
      await storeNetflixCode(email, result.otp);
      sendJson(res, 200, { status: "success", otp: result.otp });
      return;
    }
    if (result?.needsCodeRequest) {
      sendJson(res, 200, { status: "needs_code_request" });
      return;
    }
    sendJson(res, 200, { status: "no_otp" });
  } catch (error) {
    sendJson(res, 500, { status: "error", message: error.message });
  }
}

async function storeNetflixCode(email, code) {
  const endpoint = `https://firestore.googleapis.com/v1/projects/${PROJECT_ID}/databases/(default)/documents/netflixCodes?key=${API_KEY}`;
  await fetch(endpoint, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({
      fields: {
        email: { stringValue: email },
        code: { stringValue: String(code) },
        type: { stringValue: "netflix" },
        createdAt: { timestampValue: new Date().toISOString() },
        expiresAt: { timestampValue: new Date(Date.now() + 10 * 60 * 1000).toISOString() }
      }
    })
  });
}

async function findAccount(email) {
  const endpoint = `https://firestore.googleapis.com/v1/projects/${PROJECT_ID}/databases/(default)/documents:runQuery?key=${API_KEY}`;
  const payload = {
    structuredQuery: {
      from: [{ collectionId: "accounts" }],
      where: {
        fieldFilter: {
          field: { fieldPath: "email" },
          op: "EQUAL",
          value: { stringValue: email }
        }
      },
      limit: 1
    }
  };

  const response = await fetch(endpoint, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(payload)
  });
  if (!response.ok) throw new Error(`Firestore error ${response.status}`);
  const rows = await response.json();
  for (const row of rows) {
    const fields = row.document?.fields;
    if (!fields) continue;
    const storedEmail = fields.email?.stringValue?.toLowerCase();
    const appPassword = String(fields.appPassword?.stringValue || "").replace(/\s+/g, "");
    if (storedEmail === email && appPassword) return { email: storedEmail, appPassword };
  }
  return null;
}

async function validateOtpLink(email, token) {
  const endpoint = `https://firestore.googleapis.com/v1/projects/${PROJECT_ID}/databases/(default)/documents:runQuery?key=${API_KEY}`;
  const payload = {
    structuredQuery: {
      from: [{ collectionId: "otpLinks" }],
      where: {
        fieldFilter: {
          field: { fieldPath: "token" },
          op: "EQUAL",
          value: { stringValue: token }
        }
      }
    }
  };

  const response = await fetch(endpoint, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(payload)
  });
  if (!response.ok) throw new Error(`Firestore link error ${response.status}`);
  const rows = await response.json();
  for (const row of rows) {
    const fields = row.document?.fields;
    if (!fields) continue;
    const linkedEmail = fields.email?.stringValue?.toLowerCase();
    const expiresAt = fields.expiresAt?.timestampValue ? Date.parse(fields.expiresAt.timestampValue) : 0;
    if (linkedEmail === email && expiresAt > Date.now()) return true;
  }
  return false;
}

function fetchNetflixOtp(email, appPassword) {
  return new Promise((resolve, reject) => {
    const settings = getProviderSettings(email);
    const socket = tls.connect(993, settings.host, { servername: settings.host });
    let buffer = "";
    let tagNo = 1;
    let current = null;
    const messages = [];
    const sinceDate = formatImapDate(new Date(Date.now() - 10 * 60 * 1000));

    const timeout = setTimeout(() => {
      socket.destroy();
      reject(new Error(`${settings.label} IMAP timeout`));
    }, 25000);

    socket.setEncoding("utf8");
    socket.on("error", (err) => {
      clearTimeout(timeout);
      reject(new Error(`${settings.label} IMAP error: ${err.message}`));
    });
    socket.on("data", (chunk) => {
      buffer += chunk;
      pump();
    });
    socket.on("secureConnect", () => waitGreeting());

    function nextTag() {
      return `A${tagNo++}`;
    }
    function send(command, done) {
      const tag = nextTag();
      current = { tag, done };
      socket.write(`${tag} ${command}\r\n`);
    }
    function waitGreeting() {
      current = { tag: "*", done: () => {
        send(`LOGIN "${escapeImap(email)}" "${escapeImap(appPassword)}"`, afterLogin);
      }};
    }
    function afterLogin(ok, text) {
      if (!ok) return fail(`${settings.label} login failed. Check app password/IMAP. ${text}`);
      send("SELECT INBOX", (selectOk, selectText) => {
        if (!selectOk) return fail(`Could not open ${settings.label} inbox. ${selectText}`);
        send(`UID SEARCH FROM "info@account.netflix.com" SINCE ${sinceDate}`, afterSearch);
      });
    }
    function afterSearch(ok, text, lines) {
      if (!ok) return fail(`${settings.label} search failed. ${text}`);
      const searchLine = lines.find((line) => line.startsWith("* SEARCH")) || "";
      const ids = searchLine.replace("* SEARCH", "").trim().split(/\s+/).filter(Boolean).slice(-10).reverse();
      if (ids.length === 0) return done(null);
      fetchNext(ids);
    }
    function fetchNext(ids) {
      const uid = ids.shift();
      if (!uid) {
        const recentMessages = messages.filter(isMessageFromLast10Minutes);
        const otp = recentMessages.map(extractOtp).find(Boolean);
        if (otp) return done({ otp });
        const needsCodeRequest = recentMessages.some(needsCodeRequestEmail);
        return done(needsCodeRequest ? { needsCodeRequest: true } : null);
      }
      send(`UID FETCH ${uid} (BODY.PEEK[])`, (ok, text, lines) => {
        if (!ok) return fail(`${settings.label} fetch failed. ${text}`);
        messages.push(lines.join("\n"));
        fetchNext(ids);
      });
    }
    function done(result) {
      clearTimeout(timeout);
      socket.write(`${nextTag()} LOGOUT\r\n`);
      socket.end();
      resolve(result);
    }
    function fail(message) {
      clearTimeout(timeout);
      socket.end();
      reject(new Error(message));
    }
    function pump() {
      if (!current) return;
      const tag = current.tag;
      if (tag === "*") {
        const idx = buffer.indexOf("\r\n");
        if (idx < 0) return;
        buffer = buffer.slice(idx + 2);
        const done = current.done;
        current = null;
        done(true, "", []);
        return;
      }
      const endRe = new RegExp(`\\r\\n${tag} (OK|NO|BAD)([^\\r]*)\\r\\n`);
      const match = buffer.match(endRe);
      if (!match) return;
      const endIndex = match.index + match[0].length;
      const chunk = buffer.slice(0, endIndex);
      buffer = buffer.slice(endIndex);
      const lines = chunk.split(/\r?\n/).filter(Boolean);
      const ok = match[1] === "OK";
      const text = match[2] || "";
      const done = current.done;
      current = null;
      done(ok, text, lines);
    }
  });
}

function detectProvider(email) {
  if (/@(outlook|hotmail|live|msn)\./i.test(String(email || ""))) return "outlook";
  return "gmail";
}

function getProviderSettings(email) {
  return detectProvider(email) === "outlook"
    ? { host: "outlook.office365.com", label: "Outlook/Hotmail" }
    : { host: "imap.gmail.com", label: "Gmail" };
}

function extractOtp(text) {
  const clean = String(text || "").replace(/<[^>]*>/g, " ").replace(/\s+/g, " ");
  if (!/netflix/i.test(clean)) return null;
  if (isBlockedNetflixAccountAction(clean)) return null;
  let match = clean.match(/\b(?:netflix\s+)?(?:code|otp|passcode|verification code|sign-in code|login code|household code|household verification code|temporary access code|tv code)\D{0,90}(\d{4,6})\b/i);
  if (match) return match[1];
  match = clean.match(/\b(\d{4,6})\D{0,90}(?:netflix|code|otp|passcode|verification|sign-in|login|household|temporary access|tv)\b/i);
  return match ? match[1] : null;
}

function isMessageFromLast10Minutes(rawMessage) {
  const match = String(rawMessage || "").match(/^Date:\s*(.+)$/im);
  if (!match) return false;
  const messageTime = Date.parse(match[1].trim());
  if (!Number.isFinite(messageTime)) return false;
  return messageTime >= Date.now() - 10 * 60 * 1000;
}

function needsCodeRequestEmail(text) {
  const clean = String(text || "").replace(/<[^>]*>/g, " ").replace(/\s+/g, " ");
  return /netflix/i.test(clean)
    && !isBlockedNetflixAccountAction(clean)
    && /\b(get|request|send)\s+(a\s+)?(code|verification code|sign-in code)\b/i.test(clean);
}

function isBlockedNetflixAccountAction(text) {
  return /\b(change|changing|changed|update|updating|updated|verify|confirm|confirmation)\s+(your\s+)?(email|e-mail|mail|password|phone|payment|billing)\b/i.test(text)
    || /\b(email|e-mail|mail|password|phone|payment|billing)\s+(change|update|verification|confirmation|reset)\b/i.test(text)
    || /\b(reset password|password reset|security code|account recovery|recover your account|protect your account)\b/i.test(text);
}

function formatImapDate(date) {
  const months = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
  return `${date.getDate()}-${months[date.getMonth()]}-${date.getFullYear()}`;
}

function escapeImap(value) {
  return String(value).replace(/\\/g, "\\\\").replace(/"/g, '\\"');
}

function readJson(req) {
  return new Promise((resolve, reject) => {
    let body = "";
    req.on("data", (chunk) => body += chunk);
    req.on("end", () => {
      try {
        resolve(body ? JSON.parse(body) : {});
      } catch (error) {
        reject(new Error("Invalid JSON"));
      }
    });
  });
}

function serveFile(urlPath, res) {
  const clean = decodeURIComponent(urlPath === "/" ? "/index.html" : urlPath);
  const filePath = path.normalize(path.join(ROOT, clean));
  if (!filePath.startsWith(ROOT)) {
    res.writeHead(403);
    res.end("Forbidden");
    return;
  }
  fs.readFile(filePath, (err, data) => {
    if (err) {
      res.writeHead(404);
      res.end("Not found");
      return;
    }
    const ext = path.extname(filePath).toLowerCase();
    res.writeHead(200, {
      "Content-Type": MIME[ext] || "application/octet-stream",
      "Cache-Control": "no-store, no-cache, must-revalidate, max-age=0"
    });
    res.end(data);
  });
}

function corsHeaders() {
  return {
    "Access-Control-Allow-Origin": "*",
    "Access-Control-Allow-Methods": "POST, OPTIONS",
    "Access-Control-Allow-Headers": "Content-Type"
  };
}

function sendJson(res, status, payload) {
  res.writeHead(status, { ...corsHeaders(), "Content-Type": "application/json; charset=utf-8" });
  res.end(JSON.stringify(payload));
}
