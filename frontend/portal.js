(function () {
  "use strict";

  const portalConfig = window.OTP_PORTAL_CONFIG || {};
  const fetchOtpUrl = portalConfig.fetchOtpUrl || "/fetchOTP";
  const AUTO_DISMISS_MS = 60000;

  let dismissTimer = null;

  const template = `
    <div class="otp-modal" role="dialog" aria-modal="true" aria-labelledby="otp-title">
      <button class="otp-close" type="button" aria-label="Close OTP portal">&times;</button>
      <div class="otp-brand">Netflix OTP</div>
      <h1 id="otp-title">Get your login code</h1>
      <p class="otp-copy">Enter the email address assigned to your account.</p>
      <form class="otp-form">
        <label for="otp-email">Email address</label>
        <input id="otp-email" name="email" type="email" inputmode="email" autocomplete="email" placeholder="user@gmail.com" required />
        <button class="otp-submit" type="submit">Get OTP</button>
      </form>
      <div class="otp-status" role="status" aria-live="polite"></div>
    </div>
  `;

  const styles = `
    .otp-backdrop{position:fixed;inset:0;z-index:2147483647;display:grid;place-items:center;background:rgba(0,0,0,.72);padding:20px;font-family:Inter,Arial,sans-serif;color:#fff}
    .otp-modal{position:relative;width:min(100%,420px);background:#0a0a0a;border:1px solid #242424;border-radius:8px;padding:28px;box-shadow:0 24px 80px rgba(0,0,0,.55)}
    .otp-close{position:absolute;top:12px;right:12px;width:36px;height:36px;border:1px solid #2d2d2d;border-radius:8px;background:#141414;color:#fff;font-size:24px;line-height:1;cursor:pointer}
    .otp-close:focus,.otp-submit:focus,input:focus{outline:2px solid #e50914;outline-offset:2px}
    .otp-brand{display:inline-flex;align-items:center;height:28px;margin-bottom:16px;color:#e50914;font-weight:800;text-transform:uppercase;font-size:13px;letter-spacing:.08em}
    .otp-modal h1{margin:0 0 10px;font-size:28px;line-height:1.1;letter-spacing:0;color:#fff}
    .otp-copy{margin:0 0 22px;color:#b8b8b8;font-size:15px;line-height:1.5}
    .otp-form{display:grid;gap:12px}
    .otp-form label{font-size:13px;font-weight:700;color:#efefef}
    .otp-form input{width:100%;box-sizing:border-box;border:1px solid #2f2f2f;border-radius:8px;background:#121212;color:#fff;font-size:16px;padding:14px 15px}
    .otp-submit{border:0;border-radius:8px;background:#e50914;color:#fff;font-size:16px;font-weight:800;padding:14px 18px;cursor:pointer;min-height:48px}
    .otp-submit:disabled{cursor:not-allowed;opacity:.72}
    .otp-status{min-height:34px;margin-top:18px;color:#f1f1f1;font-size:15px;line-height:1.4}
    .otp-code{display:block;color:#fff;font-size:44px;font-weight:900;letter-spacing:.08em;margin-top:4px}
    .otp-muted{color:#b8b8b8}
    .otp-error{color:#ffb3b7}
    .otp-spinner{display:inline-block;width:18px;height:18px;border:2px solid rgba(255,255,255,.28);border-top-color:#fff;border-radius:50%;animation:otp-spin .8s linear infinite;vertical-align:-4px;margin-right:8px}
    @keyframes otp-spin{to{transform:rotate(360deg)}}
    @media(max-width:420px){.otp-modal{padding:24px 18px}.otp-modal h1{font-size:24px}.otp-code{font-size:36px}}
  `;

  function ensureStyles() {
    if (document.getElementById("otp-portal-styles")) return;
    const style = document.createElement("style");
    style.id = "otp-portal-styles";
    style.textContent = styles;
    document.head.appendChild(style);
  }

  function openPortal() {
    closePortal();
    ensureStyles();

    const backdrop = document.createElement("div");
    backdrop.className = "otp-backdrop";
    backdrop.innerHTML = template;
    document.body.appendChild(backdrop);

    const modal = backdrop.querySelector(".otp-modal");
    const form = backdrop.querySelector(".otp-form");
    const emailInput = backdrop.querySelector("#otp-email");
    const status = backdrop.querySelector(".otp-status");
    const submit = backdrop.querySelector(".otp-submit");

    backdrop.querySelector(".otp-close").addEventListener("click", closePortal);
    backdrop.addEventListener("click", (event) => {
      if (event.target === backdrop) closePortal();
    });
    document.addEventListener("keydown", closeOnEscape);
    modal.addEventListener("click", (event) => event.stopPropagation());

    form.addEventListener("submit", async (event) => {
      event.preventDefault();
      const email = emailInput.value.trim().toLowerCase();
      if (!email) return;

      setLoading(status, submit);
      startDismissTimer();

      try {
        const response = await fetch(fetchOtpUrl, {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ email })
        });
        const data = await response.json();
        renderResult(status, data, response.ok);
      } catch (_) {
        status.innerHTML = '<span class="otp-error">Unable to fetch OTP right now</span>';
      } finally {
        submit.disabled = false;
        submit.textContent = "Get OTP";
      }
    });

    emailInput.focus();
    startDismissTimer();
  }

  function closeOnEscape(event) {
    if (event.key === "Escape") closePortal();
  }

  function closePortal() {
    const existing = document.querySelector(".otp-backdrop");
    if (existing) existing.remove();
    document.removeEventListener("keydown", closeOnEscape);
    if (dismissTimer) clearTimeout(dismissTimer);
  }

  function startDismissTimer() {
    if (dismissTimer) clearTimeout(dismissTimer);
    dismissTimer = setTimeout(closePortal, AUTO_DISMISS_MS);
  }

  function setLoading(status, submit) {
    submit.disabled = true;
    submit.textContent = "Checking...";
    status.innerHTML = '<span class="otp-spinner"></span><span class="otp-muted">Searching latest Netflix email</span>';
  }

  function renderResult(status, data, ok) {
    if (!ok || !data || data.status === "error") {
      status.innerHTML = '<span class="otp-error">Unable to fetch OTP right now</span>';
      return;
    }

    const messages = {
      not_found: '<span class="otp-error">Email not registered</span>',
      no_otp: '<span class="otp-muted">No OTP found in last 10 minutes</span>'
    };

    if (data.status === "success" && data.otp) {
      status.innerHTML = `Your OTP is <span class="otp-code">${escapeHtml(data.otp)}</span>`;
      return;
    }

    status.innerHTML = messages[data.status] || '<span class="otp-error">Unable to fetch OTP right now</span>';
  }

  function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, (char) => ({
      "&": "&amp;",
      "<": "&lt;",
      ">": "&gt;",
      '"': "&quot;",
      "'": "&#039;"
    }[char]));
  }

  window.OTPPortal = { open: openPortal, close: closePortal };

  if (document.currentScript && document.currentScript.dataset.autoOpen !== "false") {
    if (document.readyState === "loading") {
      document.addEventListener("DOMContentLoaded", openPortal);
    } else {
      openPortal();
    }
  }
})();
