# WP Mailchimp Subscribe

Newsletter signup form for Mailchimp — one shortcode, no JavaScript, no extra database tables, no page-builder dependency.

## Why

Most Mailchimp form plugins load their own JavaScript, tracking scripts and bloated builders. If all you need is a simple "join the newsletter" box, a plain HTML form that talks straight to the Mailchimp API is faster, lighter, and has nothing to break when the next theme update lands.

## Usage

1. In Mailchimp, copy your **API key** (Account → Extras → API keys) and your **Audience ID** (Audience → Settings → Audience name and defaults).
2. Paste both into **Settings → Mailchimp Subscribe**.
3. Put the form on any page, post or widget:

   ```
   [mailchimp_form]
   ```

   Override the button text per form: `[mailchimp_form button="Join free"]`

## Features

- **Double opt-in** (on by default) — Mailchimp sends the confirmation email; subscribers are only added once they confirm. Turn it off for immediate signup.
- **Friendly already-subscribed message** — Mailchimp's "Member Exists" error is translated into a warm welcome-back note instead of an error.
- **Spam protection** — nonce + hidden honeypot field + per-IP rate limit (default 5 submissions/hour) — no CAPTCHA for real visitors.
- **No JavaScript** — a plain POST form, so it works with every theme, cache plugin and ad blocker.
- **Custom messages** — edit the button text, success message and already-subscribed message from the settings page.
- **Safe errors** — API-key problems are never shown to visitors; they get a generic "try again later" instead.

## Requirements

- WordPress 5.8+
- PHP 7.4+
- A Mailchimp account with an API key and an audience

## License

GPL-2.0-or-later — see [LICENSE](LICENSE).
