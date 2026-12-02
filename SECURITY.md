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
sign-in, sign-out, password and name changes, pairing, rejected deliveries, actions on devices, every admin action
(including invitations, reset links, handing over the admin role) and on redeeming a link or entering a wrong code
for it; user names, notes, links and codes never appear there. Each entry is one line such as `security {"event":"login_failed","user":3,"ip":"192.0.2.7"}`. For rate limiting the server remembers the IP address
(for IPv6 only the front part) for a few minutes.

## What is stored about links

Invite and reset links consist of a long random value in the link and a 6-digit code. The server stores only check
values of these, never the link or the code itself: the link as SHA-256, the code as HMAC-SHA256 with the link as
key. Link and code appear only once, in the response to the admin. In addition the server stores type, expiry,
number of wrong codes, who created the link, for an invitation the admin's optional note and for a reset the
account. The link sits in the part of the address after `#` and reaches the server only in the body of a request, so
that it does not end up in the web server's logs. A redeemed link is deleted at once, including its note; an
expired, used up or withdrawn one 7 days after it became invalid. The account keeps only the time of its last
password reset.

## What tokenlore deliberately does not do

The [known limits](docs/betrieb.md#8-known-limits) in the operations guide (for example: whoever runs the server <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->
sees all numbers) are not vulnerabilities but documented properties.
