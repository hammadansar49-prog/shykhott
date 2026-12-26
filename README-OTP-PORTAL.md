# OTP Portal

Standalone Firebase + Gmail/Outlook/Hotmail IMAP portal for fetching recent Netflix OTP codes.

## Files

- `frontend/portal.html` - standalone user portal page.
- `frontend/portal.js` - embeddable modal script.
- `frontend/admin.html` - simple password-protected account manager.
- `frontend/firebase-config.js` - Firebase web config and portal settings.
- `functions/index.js` - `fetchOTP` HTTPS Cloud Function.
- `functions/package.json` - Node dependencies.
- `firebase.json` - Firebase Functions + Hosting setup.
- `firestore.rules` - demo Firestore rules for the admin panel.

## Setup

1. Create a Firebase project and enable Firestore.
2. Replace `YOUR_FIREBASE_PROJECT_ID` in `.firebaserc`.
3. Replace all placeholders in `frontend/firebase-config.js`.
4. Change `adminPassword` in `frontend/firebase-config.js`.
5. Install and deploy:

```bash
cd functions
npm install
cd ..
firebase deploy --only functions,hosting,firestore:rules
```

## Embedding

Add this script tag to any page hosted on the same Firebase Hosting site:

```html
<script src="/firebase-config.js"></script>
<script src="/portal.js"></script>
```

To load the script without opening the modal immediately:

```html
<script src="/firebase-config.js"></script>
<script src="/portal.js" data-auto-open="false"></script>
<button onclick="OTPPortal.open()">Get OTP</button>
```

For Hostinger or any non-Firebase website, keep `fetchOtpUrl` in `frontend/firebase-config.js` set to:

```js
https://us-central1-shykh-otp.cloudfunctions.net/fetchOTP
```

## Mailbox Requirements

For each Gmail inbox:

- IMAP must be enabled in Gmail settings.
- The Gmail account must have 2-Step Verification enabled.
- Use a Gmail App Password, not the normal mailbox password.

For Outlook/Hotmail inboxes (Microsoft no longer accepts passwords or app passwords over IMAP):

1. Once: at https://entra.microsoft.com open App registrations > New registration. For supported account types choose one that includes personal Microsoft accounts. Under Authentication, set "Allow public client flows" to Yes.
2. Put the Application (client) ID in `ms-config.php` and upload it with `otp-lib.php`, `otp-fetch.php`, `otp-outlook.php`, `otp-health.php`, `admin.html` and `index.html`.
3. For each account: click Connect in the admin panel, open the Microsoft link, enter the code and sign in to that mailbox.

Sign-ins are saved in `otp-private`, one level above the website folder. `/otp-health.php` shows whether the client ID and that folder are ready. The Node versions (`local-otp-server.js`, `functions/`) do not support Microsoft sign-in.

## Security Notes

This matches the requested simple admin flow, but it is not production-secure because the admin password and Firebase client access are exposed in browser JavaScript. For production, protect the admin panel with Firebase Authentication and restrict Firestore rules to admin users.
