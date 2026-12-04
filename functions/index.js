"use strict";

const cors = require("cors")({ origin: true });
const functions = require("firebase-functions");
const admin = require("firebase-admin");
const Imap = require("imap");
const { simpleParser } = require("mailparser");

admin.initializeApp();

const db = admin.firestore();
const NETFLIX_SENDER = "info@account.netflix.com";
const OTP_WINDOW_MINUTES = 10;
const IMAP_TIMEOUT_MS = 20000;

exports.fetchOTP = functions.https.onRequest((req, res) => {
  cors(req, res, async () => {
    if (req.method === "OPTIONS") {
      res.status(204).send("");
      return;
    }

    if (req.method !== "POST") {
      res.status(405).json({ status: "error", message: "POST only" });
      return;
    }

    const email = normalizeEmail(req.body && req.body.email);
    if (!email) {
      res.status(400).json({ status: "error", message: "Valid email is required" });
      return;
    }

    try {
      const account = await findAccount(email);
      if (!account) {
        res.json({ status: "not_found" });
        return;
      }

      const otp = await getLatestNetflixOtp({
        email: account.email,
        appPassword: account.appPassword
      });

      res.json(otp ? { status: "success", otp } : { status: "no_otp" });
    } catch (error) {
      functions.logger.error("fetchOTP failed", {
        email,
        message: error.message,
        stack: error.stack
      });
      res.status(500).json({ status: "error", message: "Unable to fetch OTP right now" });
    }
  });
});

function normalizeEmail(value) {
  if (typeof value !== "string") return "";
  const email = value.trim().toLowerCase();
  return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) ? email : "";
}

async function findAccount(email) {
  const snapshot = await db
    .collection("accounts")
    .where("email", "==", email)
    .limit(1)
    .get();

  if (snapshot.empty) return null;
  const data = snapshot.docs[0].data();
  if (!data.appPassword) return null;

  return {
    email: data.email,
    appPassword: String(data.appPassword).replace(/\s+/g, "")
  };
}

function getLatestNetflixOtp({ email, appPassword }) {
  return new Promise((resolve, reject) => {
    const imap = new Imap({
      user: email,
      password: appPassword,
      host: "imap.gmail.com",
      port: 993,
      tls: true,
      tlsOptions: { servername: "imap.gmail.com" },
      authTimeout: IMAP_TIMEOUT_MS,
      connTimeout: IMAP_TIMEOUT_MS
    });

    let settled = false;
    const finish = (error, otp) => {
      if (settled) return;
      settled = true;
      try {
        imap.end();
      } catch (_) {
        // Connection may already be closed.
      }
      if (error) reject(error);
      else resolve(otp || null);
    };

    imap.once("ready", () => {
      imap.openBox("INBOX", true, (openError) => {
        if (openError) {
          finish(openError);
          return;
        }

        const since = new Date(Date.now() - OTP_WINDOW_MINUTES * 60 * 1000);
        imap.search([["FROM", NETFLIX_SENDER], ["SINCE", since]], (searchError, results) => {
          if (searchError) {
            finish(searchError);
            return;
          }

          if (!results || results.length === 0) {
            finish(null, null);
            return;
          }

          const sorted = results.sort((a, b) => b - a);
          const fetch = imap.fetch(sorted.slice(0, 10), { bodies: "", markSeen: false });
          const messages = [];

          fetch.on("message", (message) => {
            const chunks = [];
            message.on("body", (stream) => {
              stream.on("data", (chunk) => chunks.push(chunk));
            });
            message.once("end", () => messages.push(Buffer.concat(chunks)));
          });

          fetch.once("error", (fetchError) => finish(fetchError));

          fetch.once("end", async () => {
            try {
              const otp = await parseNewestOtp(messages, since);
              finish(null, otp);
            } catch (parseError) {
              finish(parseError);
            }
          });
        });
      });
    });

    imap.once("error", (error) => finish(error));
    imap.once("end", () => {
      if (!settled) finish(null, null);
    });
    imap.connect();
  });
}

async function parseNewestOtp(rawMessages, since) {
  const parsedMessages = await Promise.all(
    rawMessages.map(async (raw) => {
      const parsed = await simpleParser(raw);
      return {
        date: parsed.date ? parsed.date.getTime() : 0,
        text: [parsed.subject, parsed.text, parsed.html].filter(Boolean).join("\n")
      };
    })
  );

  parsedMessages.sort((a, b) => b.date - a.date);

  for (const message of parsedMessages) {
    if (message.date && message.date < since.getTime()) continue;
    const otp = extractOtp(message.text);
    if (otp) return otp;
  }

  return null;
}

function extractOtp(text) {
  if (!text) return null;
  const normalized = String(text).replace(/<[^>]*>/g, " ");
  if (!/netflix/i.test(normalized)) return null;
  if (isBlockedNetflixAccountAction(normalized)) return null;
  const preferred = normalized.match(/\b(?:netflix\s+)?(?:code|otp|passcode|verification code|sign-in code|login code|household code|household verification code|temporary access code|tv code)\D{0,90}(\d{4,6})\b/i);
  if (preferred) return preferred[1];
  const fallback = normalized.match(/\b(\d{4,6})\D{0,90}(?:netflix|code|otp|passcode|verification|sign-in|login|household|temporary access|tv)\b/i);
  return fallback ? fallback[1] : null;
}

function isBlockedNetflixAccountAction(text) {
  return /\b(change|changing|changed|update|updating|updated|verify|confirm|confirmation)\s+(your\s+)?(email|e-mail|mail|password|phone|payment|billing)\b/i.test(text)
    || /\b(email|e-mail|mail|password|phone|payment|billing)\s+(change|update|verification|confirmation|reset)\b/i.test(text)
    || /\b(reset password|password reset|security code|account recovery|recover your account|protect your account)\b/i.test(text);
}
