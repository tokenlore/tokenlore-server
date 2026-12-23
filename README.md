# tokenlore-server

tokenlore shows how much you work with Claude Code: tokens, models, accounts and devices. The tokenlore plugin sends only numbers and metadata, never content, to this server; the server checks them strictly, stores them in SQLite and shows them on a website in German or English, for a whole team with roles if you like. It is plain PHP and runs on ordinary web hosting: upload the files, set it up in the browser, no SSH, Docker or Composer needed on the server.

- Running the server (installation, sending mail, data folder, updates, team, emergency access, troubleshooting): [docs/betrieb.md](docs/betrieb.md) <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->
- Plugin for your devices: [tokenlore/tokenlore](https://github.com/tokenlore/tokenlore)
- Data format and validation rules: [PROTOCOL.md in the plugin repo](https://github.com/tokenlore/tokenlore/blob/main/plugin/PROTOCOL.md)
- Changes: [CHANGELOG.md](CHANGELOG.md)
- Found a security hole? Please report it privately: [SECURITY.md](SECURITY.md)

**Contents:** [Requirements](#requirements) · [Installation](#installation) · [Usage](#usage) · [License](#license)

## Requirements

| What | For | Check |
|---|---|---|
| PHP 8.2 or newer with `pdo_sqlite`, `json`, `openssl`, `mbstring`, `ctype`, `sodium` and Argon2id (if `sodium` is missing: switch it on in your host's control panel under "PHP settings") | Running the server | Setup page, part "Server check" |
| SQLite 3.27 or newer with JSON1 | Database | Setup page |
| PHP may write to the folder `data/` | Database and backups | Setup page, part "Server check" |
| HTTPS with a valid certificate | Sign-in and pairing | `https://<server>/healthz` shows `ok` |
| Apache with `.htaccess` (nginx: a rule of its own) | Access blocks and rewrite rules | Setup page, part "Database and addresses" |
| A mailbox with SMTP access (or PHP's `mail()`, only with PHP-FPM or LiteSpeed), set in the file `mail.local.php` | Invitations, codes for "Forgot your password?" and for confirming addresses; required | Page "Set up sending mail" after the first sign-in, "Check again" |

The setup page follows your browser's language (German or English) and has a DE/EN switch. PHP limits and details: [docs/betrieb.md](docs/betrieb.md#1-requirements). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->

## Installation

1. Download a version as ZIP: on GitHub under "Tags", "Source code (zip)" for the version you want, or the latest version at `https://github.com/tokenlore/tokenlore-server/archive/refs/heads/main.zip`.
2. Unpack it. The ZIP contains one folder (such as `tokenlore-server-1.2.3`); upload its content, not the folder itself.
3. Upload the content via FTP into your web folder, including the hidden `.htaccess` files.
4. Open the address in your browser: the setup page checks your server.
5. Save the code shown there as `setup-code.txt` in `data/` via FTP and create the first account; it becomes the admin.
6. Sign in with your username. The page "Set up sending mail" follows: create the file `mail.local.php` from its template with the details of your mailbox, directly in your host's file manager or on your computer with an upload via FTP, next to `index.php`, and click "Check again" ([guide](docs/betrieb.md#sending-mail)). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->
7. Check: the confirmation showed the "Public address", and the code to confirm your email address arrives by mail. Once the address is confirmed, you can also sign in with it.

In detail, also via Git at your host: [docs/betrieb.md](docs/betrieb.md#2-installation). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->

## Usage

- **Pair devices:** on the website under "Settings", "Devices & accounts", "Add a device", create a pairing code and enter the command `/tokenlore:connect …` shown there in Claude Code ([guide](docs/betrieb.md#4-pairing-devices)). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->
- **One computer stays one device,** whether you revoke it, pair it again or reinstall the plugin. Pairing again revokes the old key. The computer's older numbers (history) arrive on every server and never count twice; a day that another device already has with exactly the same values counts only there. If you restore `~/.claude` from a backup or copy it to another computer, `/tokenlore:connect` asks whether it is the old device, with a recommendation and what each answer leads to; you can also give the answer later in the device list. If one computer appears as two devices, Settings → Devices & accounts shows the question "Merge?" under "Needs your attention"; the devices are merged only if you confirm ([guide](docs/betrieb.md#one-computer-stays-one-device)). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->
- **Keep the plugin up to date:** the server does not accept plugins that are too old. The device then shows "plugin outdated" in the settings; the numbers wait in the archive on the computer and arrive after the update ([guide](docs/betrieb.md#4-pairing-devices)). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->
- **Analyse:** "Overview", "Sessions", "Models", "Costs" and "Technical" on the website, filtered by account and device.
- **Estimated API costs:** "Costs" shows what your usage would have cost at Anthropic's list prices, for the period you choose at the top. It is an estimate; with a subscription you don't pay per token. The prices are part of the program: the server never loads them from the internet, so a new model has a price only after an update ([guide](docs/betrieb.md#10-estimated-api-costs)). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->
- **Team:** one admin, invite members by mail (they choose their user name and password themselves), every account confirms its email address and resets a forgotten password itself with a code by mail, hand over the admin role, team statistics ([guide](docs/betrieb.md#6-team)). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->
- **Updates:** install a new version via ZIP and FTP or via Git at your host ([guide](docs/betrieb.md#5-updates)). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->
- **Password protection:** you can additionally protect the website with Basic Auth; the plugins' addresses stay open ([guide](docs/betrieb.md#password-protection-for-the-website-optional)). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->
- **Lost admin access:** [emergency access](docs/betrieb.md#7-emergency-access). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->

## License

MIT, see [LICENSE](LICENSE). The bundled font and the website's libraries are under their own licenses; their texts are in [THIRD_PARTY_NOTICES](THIRD_PARTY_NOTICES). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->

tokenlore is not a product of Anthropic and is not affiliated with Anthropic. "Claude" and "Claude Code" are trademarks of Anthropic.
