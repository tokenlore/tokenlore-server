# Security

## Supported versions

Security fixes are made only for the latest version (the newest tag or the branch `main`). So keep your
installation up to date; how to do that is in [docs/betrieb.md](docs/betrieb.md#5-updates). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->

## Reporting a vulnerability

Please do **not** report security holes in a public issue, but privately via GitHub: tab "Security" of this
repo, "Report a vulnerability". Only the project's maintainers see the report.

Helpful details:

- affected version (file `VERSION`) and PHP version,
- web server (Apache, nginx, hosting provider),
- the steps to reproduce the hole, and what an attacker can achieve with it.

You get a reply as soon as the report has been reviewed. If the hole is confirmed, the fix comes out as a new
version; the [CHANGELOG](CHANGELOG.md) then says what you need to do.

## What is in scope

- the server in this repo: PHP code, `.htaccess`, the bundled website,
- the data intake from the plugin (`/api/plugin/…`) and the operations guide, insofar as it advises insecure
  settings.

Report holes in the plugin itself in the repo [tokenlore/tokenlore](https://github.com/tokenlore/tokenlore). Bugs in
PHP, in the web server or at your hosting provider belong to their maintainers.

## What is stored about sign-ins

For each sign-in on the website the server stores the name of browser and system (such as "Firefox" and "Linux") and
when it was last active, so you can recognise it under Settings → Security; it does not store an IP address or the
full user agent there. The security log in the server's error log records the IP address and the account number on
sign-in, sign-out, password and name changes, requesting and redeeming codes sent by mail (also wrong codes and failed
sends), confirming an email address, pairing, rejected deliveries, actions on devices, every admin action (including
invitations, setting a member's address, mail checks and test mails, handing over the admin role) and on redeeming an
invitation; user names, email addresses, links and codes never appear there. Each entry is one line such as `security {"event":"login_failed","user":3,"ip":"192.0.2.7"}`. For rate limiting the server remembers the IP address
(for IPv6 only the front part) for a few minutes.

You sign in with your username or your email address. The sign-in page gives the same answer and takes the same effort
for an unknown name or address, a wrong password and an account locked after ten wrong passwords, so it does not show
whether an address belongs to an account; only the security log tells these cases apart. Emergency access checks the
file `reset-admin.txt` before it asks for an account, so without write access to the data folder it tells nothing
about accounts either.

## Email addresses and sending mail

Each account has one email address; the server stores it with a mark whether it is confirmed, and while a change is
waiting for its code, the new address. The admin sees the addresses of all accounts. Addresses are not written to the
security log.

The details for sending mail, including the password of the mailbox, are only in the file `mail.local.php` in the
installation folder, which you create yourself. They never go into the database and never reach the browser; the
website shows method, server, port, encryption, sender and return address, never username or password, and never asks for
the password or writes the file. tokenlore only reads the file and never runs code from it; an error message names the
field or the line, never a value.

The password is in plain text in this file, because sending needs it. If the file belongs to the user PHP runs as,
tokenlore restricts it to that user when reading it (permissions 600; stricter ones stay). If it belongs to another
user, the permissions stay as you set them. Use a mailbox only for tokenlore, with a password used nowhere else.

If someone fetches the file, the web server runs it as PHP and does not deliver it as text, and
the `.htaccess` locks `mail.local.php` and copies such as `mail.local.php.bak` in addition; nginx needs a rule of
its own ([guide](docs/betrieb.md#nginx)). The database holds only a check value of the last successfully checked details <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->
(PBKDF2-SHA256 with a random salt), so that a change shows, and the last failed send with its time, the kind of error
and the answer of the mail server, from which username and password are removed. SMTP is always encrypted (STARTTLS or
TLS, version 1.2 or newer) with a checked certificate and with sign-in. Mails are plain text; no input can add a header
line.

## What is stored about invitations and codes

An invitation consists of a long random value in the link that goes only by mail to the invited address. The server
stores only its check value (SHA-256), never the link itself; it does not appear in any response to the admin. In
addition the server stores the invited address, the language of the mail, who created the invitation, expiry and, for
an invitation that became invalid early, when and why. The link sits in the part of the address after `#` and reaches
the server only in the body of a request, so that it does not end up in the web server's logs. A redeemed invitation is
deleted at once; an expired or withdrawn one 7 days after it became invalid, or as soon as the admin removes it.

Codes sent by mail (for "Forgot your password?" and for confirming an address) have 8 characters and are stored only
as HMAC-SHA256 with a random salt per code, together with purpose, account, expiry and number of wrong attempts. A code
is valid for 15 minutes and is used up after 5 wrong attempts; a redeemed code is deleted at once, changing the
account's address or blocking the account deletes its open codes. For the limits the server notes when it sent a code
mail (account and purpose, no address, no code); notes older than a day go with the next code mail. Limits: codes for "Forgot your
password?" and codes for confirming an address each per account at most 1 a minute and 5 a day, all code mails of the server together at most 20 an hour, and per IP address like signing in.

"Forgot your password?" gives the same answer whether an account with the address exists or not, and redeeming a code
answers an unknown address the same way as a wrong code. So that the duration gives nothing away either, code mails go
out after the answer. If PHP can finish the request before that (PHP-FPM or LiteSpeed), the request ends right away;
otherwise the server sends the answer with `Content-Length` and `Connection: close`, stops an SMTP send after 4 seconds
and lets the request end only 5 seconds after that answer, so each such request keeps a PHP process busy for 5 seconds.
These mails name your server's address only if it is stored as "Public address", never one taken from the request.
The account keeps only the time of its last password reset.

## Who sees which numbers

- **A member** sees their own numbers.
- **The admin** sees all numbers of every account, as the account itself does, and the email address of every account.
- **A member with the team overview** (switched on by the admin per member, off for every new account) sees the team
  page: totals, estimated API costs, models, days, times of day (tokens per hour of a single day) and leaderboards of
  all accounts, with user names. On the page "Costs" they see the costs of all accounts together or of one member in
  detail: per day, per hour of a single day, per model and token kind, the number of web searches, and the first day,
  last day and token total of the history from before tokenlore. The server answers these members (`/api/team/…`) only
  with the keys of these pages and rejects every filter except user and time range, so they get no device, account,
  project or tool names (the number of web searches is the only figure about a tool), no email addresses, no device
  counts, no "last seen" and no role or block of others. They cannot manage anything: every endpoint under `/api/admin/`
  answers them 403. The server reads the switch on every request, so turning it off takes effect with the member's next
  request. Each switch is an admin action in the security log (`admin_team_view_on`, `admin_team_view_off`,
  `admin_team_view_all_on`, `admin_team_view_all_off`).

## What tokenlore deliberately does not do

The [known limits](docs/betrieb.md#8-known-limits) in the operations guide (for example: whoever runs the server <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->
sees all numbers) are not vulnerabilities but documented properties.
