# 🔧 Troubleshooting

> Common issues and how to resolve them.

---

## Web PWA

Following a worship leader or your church's live service and it's not working? See the "If it doesn't work" section of [Live Follow & Live Services](live-follow.md) for the full list of symptoms and fixes.

### Songs not loading

- **Check your internet connection** — the first load requires an internet connection
- **Clear browser cache** — go to browser settings and clear cached data for iHymns.app
- **Try a different browser** — we recommend Chrome, Firefox, Edge, or Safari

### PWA not installing

- **Ensure you're using HTTPS** — PWA install requires a secure connection
- **Use a supported browser** — Chrome, Edge, and Samsung Internet support PWA install natively
- **Safari (iOS)**: Tap the Share button → "Add to Home Screen"

### Search not working

- **Wait for data to load** — the search index builds after songs are loaded
- **Try fewer search terms** — broader searches return more results
- **Check spelling** — although fuzzy matching is enabled, very different spellings may not match

### Offline mode not working

- **Visit the site once while online** — the service worker needs an initial online visit to cache data
- **Check browser settings** — ensure service workers are not disabled
- **Clear and revisit** — clear the site data and visit again while online

---

## Apple (iOS / iPadOS / tvOS)

### App crashes on launch

- **Update to the latest version** — check the App Store for updates
- **Restart your device** — a simple restart often resolves transient issues
- **Reinstall the app** — delete and re-download from the App Store

### Songs not displaying

- **Check for updates** — song data may need an update
- **Force close and reopen** — swipe up on the app in the app switcher, then reopen

---

## Android

### App not installing

- **Check storage space** — ensure you have enough free space
- **Enable unknown sources** — if installing via APK, enable "Install unknown apps" in settings

---

## What does the line "Synced", "changes waiting", "Offline" or "Couldn't sync" mean?

When you are signed in, a short line in the account menu (the person icon) and at the top of **Settings → Account** says where your changes stand:

- **Synced 2 min ago** - everything you changed has reached your account.
- **3 changes waiting** - you changed things and they have not been sent yet. They are kept safely on this device and are sent by themselves.
- **Offline** - this device cannot reach the internet. Your changes are kept here and are sent when it is back.
- **Couldn't sync** - the last try did not reach your account. Press **Retry**. Nothing is lost; the changes stay on this device until they are sent.

If a notice says **Saving is paused. Your changes are kept on this device.**, saving to accounts has been paused on this site. You can keep using iHymns. Your changes are kept here and are sent when saving is switched back on, and the notice goes away by itself.

## I got an email saying something on my account changed

We email you when your password, email address or username changes, or when a request to delete your account is made. For an email address change, the email goes to the OLD address.

1. **If it was you**, there is nothing to do.
2. **If it was not you**, open the link in the email and press **This wasn't me**. We sign you out everywhere, put your earlier email address back if that was the change, cancel a waiting deletion, and email you a link to choose a new password.
3. Opening the link does nothing by itself; only the button does. The button works once, for 7 days.
4. **"This link has expired or has already been used"** means the button was already pressed or the 7 days are over. Use **Forgot password?** on the sign-in window instead.
5. If your earlier address could not be put back (for example, someone else now uses it), we do not email the new one; ask the site's administrator for help.

## I forgot my password, or I cannot sign in

1. On the sign-in screen choose **Forgot password?**, give your username or email address and tap **Email me a link**.
2. The message is always the same, whether or not we found an account, so it does not tell you if the address is right. Check your inbox (and spam) for the link. It works once and for one hour.
3. Open the link and choose a new password on the page that appears. You do not need to copy or paste anything.
4. A message that the link "has expired or has already been used" means you need a new one: choose **Email me a new link**.
5. **No email on your account?** Ask your church admin, or the site's administrator, for help.
6. If the site has not set up email sending, the link will not arrive; tell the site's administrator.

## Times show as "UTC"

Times are normally shown in your own time zone, with the zone name beside them. If your browser cannot tell us its time zone, times are shown in UTC and labelled "UTC". Check your device's date and time settings, or whether a privacy setting hides your time zone, then reload the page.

---

## Still Having Issues?

If none of the above solutions work, please [open an issue](https://github.com/MWBMPartners/iHymns/issues) on GitHub with:

1. Your device and OS version
2. The browser or app version
3. A description of the problem
4. Steps to reproduce the issue

---

Copyright &copy; 2026 MWBM Partners Ltd. All rights reserved.
