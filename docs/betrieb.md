# Running a tokenlore server

tokenlore shows you how much you work with Claude Code: tokens, models, accounts, devices. The server runs on ordinary
web hosting with PHP. You need no SSH, no command line, no database you set up yourself, and no Docker. Everything
works via FTP and in the browser.

This guide is written for private people. Work through the sections in order:

1. [Requirements](#1-requirements)
2. [Installation](#2-installation)
3. [Data folder and security](#3-data-folder-and-security)
4. [Pairing devices](#4-pairing-devices)
5. [Updates](#5-updates)
6. [Team](#6-team)
7. [Emergency access](#7-emergency-access)
8. [Known limits](#8-known-limits)
9. [Troubleshooting](#9-troubleshooting)
10. [Estimated API costs](#10-estimated-api-costs)

**Language of the website.** The tokenlore website comes in German and English. It picks German if your browser is set
to German, English otherwise. You can switch with the "DE"/"EN" switch on the sign-in page and in the menu. The setup
page and the page about an old database have the same switch at the top. One choice applies to all of them, no matter
where you switch; a cookie in your browser remembers it. This guide quotes the English labels.

---

## 1. Requirements

Your web hosting needs:

| What | Value |
|---|---|
| PHP | Version **8.2 or newer** |
| PHP extensions | `pdo_sqlite`, `json`, `openssl`, `mbstring`, `ctype`, **`sodium`** for the plugins' signatures, and **Argon2id** for passwords (with most hosts, Argon2id comes with `sodium`). If `sodium` is missing: turn on the extension `sodium` in your host's control panel under the PHP settings. |
| SQLite | Version **3.27 or newer** with the JSON functions (JSON1). Both are part of PHP; with PHP 8.2 they are almost always included. |
| Address | **HTTPS** (a valid certificate, with most hosts Let's Encrypt). Without HTTPS you cannot sign in. |
| Write access | PHP must be allowed to create files in the folder `data/` |
| Web server | Apache with `.htaccess` (the usual case, e.g. with Plesk). Only nginx? See [section 3](#nginx). |
| Mailbox | An email address whose outgoing mail server (SMTP) tokenlore may use, usually included with your web hosting. Instead of SMTP, PHP's `mail()` also works if PHP runs with PHP-FPM or LiteSpeed. You set it up right after creating the admin account; until then the website shows only the page "Set up sending mail" ([sending mail](#sending-mail)). |

**PHP limits.** The server expects your host to allow at least these values:

| Setting | At least |
|---|---|
| `max_execution_time` (run time) | 30 seconds (or 0 = unlimited) |
| `memory_limit` (memory) | 128 MB |
| `post_max_size` (size of one request) | 8 MB |

You don't need to check any of this beforehand: the setup page ([section 2](#2-installation)) tests everything and
tells you clearly what is missing. Missing extensions, an outdated PHP or SQLite, missing Argon2id and a data folder
PHP cannot write to are **errors** (setup stops there). Limits that are too low and missing HTTPS are **warnings**. You
set limits and the PHP version in your host's control panel (in Plesk under "Websites & Domains", "PHP Settings").

---

## 2. Installation

There are two ways: **via ZIP and FTP** (the steps here) or **via Git at your host**, if your control panel offers it
(see [below](#installing-and-updating-via-git-at-your-host)). The Git way makes later updates easier.

**Step 1: Download the ZIP.** The versions are in the repository
[tokenlore/tokenlore-server](https://github.com/tokenlore/tokenlore-server) on GitHub. Under "Tags" you find each
version with "Source code (zip)"; you can also get the newest one directly at
`https://github.com/tokenlore/tokenlore-server/archive/refs/heads/main.zip`. Unpack the ZIP on your computer. It
contains a folder such as `tokenlore-server-main`; you upload its **contents**, not the folder itself.

**Step 2: Choose a folder.** Decide where tokenlore should be reachable:

- In the **root folder** of a domain or subdomain, e.g. `https://tokenlore.example.com/`. This is the simplest way.
- In a **subfolder**, e.g. `https://example.com/tokenlore/`. For this, create a folder `tokenlore` in your web folder
  (in Plesk `httpdocs`).

> **Careful:** if the chosen folder already holds a website, its `index.php` and `.htaccess` get overwritten. Use a
> subfolder in that case.

**Step 3: Upload via FTP.** Upload the **contents** of the folder `tokenlore-server-…` into the chosen folder.
`index.php`, `.htaccess`, `app/`, `data/`, `docs/`, `_app/` and the remaining files must end up side by side.

> **Important: hidden files.** `.htaccess` starts with a dot, and many FTP programs hide such files and then don't
> upload them either. Turn on showing hidden files (FileZilla: menu "Server", "Force showing hidden files") and check
> after uploading that `.htaccess` arrived in the main folder as well as in `app/` and `data/`. These files lock the
> folders that hold the program code and your data.

If your host has a file manager in the browser, you can instead upload the ZIP file and unpack it there. The server
then has a folder `tokenlore-server-…`: move its contents (including the hidden files) into the chosen folder and
delete the empty folder.

**Step 4: Open the setup page.** Open the address in your browser, e.g. `https://example.com/tokenlore/`. You see the
page "Set up tokenlore". It has four parts:

1. **"Server check"**: PHP version, extensions (including `sodium`), SQLite, Argon2id, data folder, limits and HTTPS.
   Everything should say "OK". Next to "Warning" or "Error" it says what to do. As long as there is an error, the page
   shows nothing further. Sending mail is not part of setup; you set it up after the first sign-in.
2. **"Database and addresses"**:
   - **Data folder:** the page checks with a test file whether the data folder can be fetched from outside. If the
     serious warning "the database can be reached from outside" appears, work
     through [section 3](#3-data-folder-and-security). Only then can you finish setup. This lock protects you from a
     mistake; whether the folder really is protected it only shows when the server could reach itself. If it says
     "please check by hand", the server could not reach itself: open the data folder address
     shown there in your browser. You must see "Forbidden" (403) or "Not Found" (404).
   - **Rewrite rules:** if they don't work, the page tells you. Then everything runs via `…/index.php`
     (e.g. `https://example.com/tokenlore/index.php`), and the address in the pairing commands contains `index.php`.
     That is fine. If it says "Unclear", check it yourself after setup: open `…/api/healthz`. If you get a
     short message in curly brackets (`{"error":…}`), the rules work; if the web server shows its own error page,
     enter the server address with `/index.php` at the end under "Settings", tab "Server", "Public address".
   - **Authorization header:** if the header carrying the plugins' device key does not reach PHP (Apache with
     CGI/FastCGI), the page warns you and names the lines your host must allow (`CGIPassAuth On` or
     `SetEnvIf Authorization …`). Without them the plugins cannot send anything.
3. **"Prove you own the server"**: the page shows a code. Create a text file `setup-code.txt` on your
   computer that contains only this code, and upload it via FTP into the folder `data` (it already holds `.htaccess`
   and `index.html`). If you moved the data folder with `config.local.php` ([section 3](#3-data-folder-and-security)),
   upload it there instead. Only someone who can upload files to the server gets past this step, so a stranger who
   finds the address before you cannot take over the setup. Make sure the file is not called `setup-code.txt.txt`
   (Windows often hides file endings). Save it as plain text, e.g. with Windows Notepad. The code only works in the
   browser in which you opened the page, and only as long as you reload the page at least every two hours. Otherwise
   the page shows a new code, and you replace the contents of the file. After setup the server deletes the file itself.
4. **"Create the admin account"**: the form (step 5).

**Step 5: Create the first account.** Enter a username and a password (twice). Username: 3 to 32 characters made of
lowercase letters a to z, digits, dot, underscore and hyphen. Password: at least 12 characters. The switch "This
server is behind a proxy" stays off, unless a proxy sits in front of the server; the page ticks it for you if it
detects a proxy ("Proxy detected"). You can change it later under
"Settings", tab "Server".
Then click "Finish setup". **The first account automatically becomes admin.** After that the
setup page is locked for good.

> **Do this step soon after uploading.** Without the file `setup-code.txt` nobody can create the first account, but
> until then the setup page is visible to anyone.

The confirmation page names the saved "Public address" (it appears in the pairing commands later), checks the data
folder once more and lists the next steps. "Continue to sign in" takes you to the sign-in page. After signing in you
see the page "Set up sending mail": create `mail.local.php` as described in [sending mail](#sending-mail) and click
"Check again". Then the page "Your email address" follows: enter your address, click "Send code" and type in the code
from the mail. This is the first real mail from your server. Then you can [pair devices](#4-pairing-devices).

### Sending mail

tokenlore sends invitations, codes for "Forgot your password?" and for confirming an address, and short notices (for
example "Your tokenlore password was changed") by mail. Sending mail is required: until it works, the admin sees only
the page "Set up sending mail" after signing in, right after setup as well as later.

The details are in a file `mail.local.php` in the installation folder, next to `index.php`. You create it yourself:
directly in your host's file manager, or on your computer, and then upload it via FTP. The website never asks for the
password of the mailbox, never shows or stores it, and it is not in the database. The file is **not** part of
tokenlore, so an update (via ZIP or Git) never overwrites it.

**Step 1: Choose a mailbox.** It's best to create a separate mailbox that only tokenlore uses, such as
`tokenlore@example.com`; you do that in your host's control panel (in Plesk under "Mail"). Give it a password that you
use nowhere else, because it is readable in the file. Note the password.

**Step 2: Create the file.** Create a text file named `mail.local.php` with the content below. There are two ways:

- **Directly at your host:** open your host's file manager (in Plesk "Files"), go to the installation folder, where
  `index.php` is, create the file there and paste the content into it. Then you need no FTP program, and no copy with
  the password stays on your computer.
- **On your computer:** create the file with a text editor and upload it in step 3.

The page "Set up sending mail" shows the same template, with comments in your language, in three steps: "Copy the template",
"Enter your values", "Upload and check". "Copy template" below the template copies it; the button then shows "✓ Copied"
until you reload the page, and you can click it again at any time. If copying doesn't work, the button goes back to
"Copy template" and the template is selected, so you can copy it with Ctrl+C (Mac: ⌘C).

```php
<?php
// Mail settings for tokenlore. Replace the example values right of => with your mailbox data.
// <?php must stay in the first line, or a browser can show this file, password included.
// Keep the quotes ' and the comma at the end of each line.
return [
    'transport'  => 'smtp',                          // keep it: sending through your mailbox
    'host'       => 'mail.example.com',              // outgoing mail server (SMTP) of the host
    'port'       => 587,                             // 587, else 465 – your host tells you
    'encryption' => 'starttls',                      // 'starttls' for 587, 'tls' (SSL) for 465
    'username'   => 'tokenlore@example.com',         // mailbox user name, often the address
    'password'   => 'your-password',                 // password of the mailbox
    'from'       => 'tokenlore-noreply@example.com', // sender; no real mailbox needed
    'bounce_to'  => 'tokenlore@example.com',         // your mailbox, for undeliverable mails
];
```

Replace the example values to the right of `=>` (green on the page) with your own. You find the details for server,
port, username and password at your host, in the mail settings, often in the guide for setting up a mail program.
Everything after `//` is only explanation and can stay. This is what the fields mean:

| Field | What goes in |
|---|---|
| `transport` | `'smtp'`. Use `'mail'` only in the case described below. |
| `host` | The name of the outgoing mail server, without `https://` and without a port. |
| `port` | `587` (together with `'starttls'`) or `465` (together with `'tls'`). |
| `encryption` | `'starttls'` or `'tls'` (hosts often call it "SSL"). tokenlore always sends encrypted and checks the mail server's certificate. |
| `username` | The username of the mailbox, usually the whole email address. |
| `password` | The password of the mailbox. If it contains a `'` or a `\`, put a `\` in front of it, see below. |
| `from` | The sender the recipients see ("From"). This may be an address that doesn't exist, such as `tokenlore-noreply@example.com`, see "A sender without replies" below. If your mail server refuses it, enter the address of the mailbox. |
| `bounce_to` | The address of a real mailbox, usually the same as `username`. Reports about mails that couldn't be delivered (for example to a misspelled address) go there. Required, also with `'mail'`. |

Keep the quotes and the comma at the end of each line. `<?php` must stand at the very beginning of the file, with
nothing before it, not even an empty line. **Without `<?php` at the beginning, the web server can show the whole file
to anyone who opens its address, including your mailbox password.** Save the file as plain text (for example with
Windows Notepad) and with the encoding UTF-8, so that umlauts and other special characters arrive correctly.

**A password with `'` or `\`.** Put a `\` in front of every `'` and every `\`. All other characters stay as they are. The
same goes for the username.

| Your password | In the file |
|---|---|
| `it's` | `'it\'s'` |
| `ab\cd` | `'ab\\cd'` |

**Only fixed values.** tokenlore reads the file but doesn't run it. Text in quotes and numbers count, as in the template;
PHP code of your own, such as `getenv(…)`, doesn't work, and the page names the line.

**Example for a mailbox at a Plesk host.** For the mailbox `tokenlore@example.com` on the domain `example.com`:
`host` is the name of your domain (`example.com`) or the mail server name your host gives in its help pages, `port`
`587` with `'starttls'` (or `465` with `'tls'`), `username` and `bounce_to` both `tokenlore@example.com`, `from`
`tokenlore-noreply@example.com` (or `tokenlore@example.com` if your mail server refuses the other sender). Don't use
`localhost` as `host`, even if the server runs on the same machine: the mail server's certificate is issued for your
domain name, so tokenlore reports "certificate invalid" for `localhost`.

**Step 3: Upload and check.** If you created the file directly at your host, save it there. Otherwise upload it via FTP
or with your host's file manager into the installation folder, where `index.php` is. Then click "Check again" on the
page "Set up sending mail". The server signs in to the mail server without sending a mail; the state of the file shows
in step 3, next to the button. If something is wrong, the page names the field or the line in the file, or the reason
in plain words: no connection (check `host` and `port`), sign-in refused (check `username` and
`password`), certificate invalid, encryption didn't work (port and encryption swapped), mail server answers too slowly,
or the answer of the mail server. It never shows the password.

**Sending with `'mail'` instead of SMTP.** With `'transport' => 'mail'` the web server sends through PHP's function
`mail()`; then `host`, `port`, `encryption`, `username` and `password` are not needed, only `from` and `bounce_to`. This
works only if PHP on your web hosting runs with PHP-FPM or LiteSpeed; otherwise the page "Set up sending mail" says so and advises
`'smtp'`. The check then only shows that `mail()` is available; whether mails arrive, only the first mail shows. With
`'mail'`, invitations and test mails go out while you wait on the page; if your host's mail program is slow, the page
waits without a time limit. With SMTP it gives up after at most 20 seconds. If in doubt, use SMTP.

**A sender without replies.** `from` is only what the recipients see. It may be an address that doesn't exist, such
as `tokenlore-noreply@example.com`, if your mail server allows a sender other than the mailbox. Then nobody fills your
mailbox with replies: anyone who replies gets an error message back. Every mail is also marked as sent automatically, so
out-of-office replies and similar automatic answers don't come. `bounce_to` must be a real mailbox: reports about mails
that couldn't be delivered go there. Whether your mail server accepts the other sender, the first real mail shows (the
code for confirming your address, or the test mail under "Settings", tab "Server"; the check with "Check again" sends
no mail). If it refuses, that mail fails with the answer of the mail server. Then enter
the address of the mailbox as `from`, save or upload the file again and click "Check again".

**Changing the details later.** Change the file in your host's file manager, or change it on your computer and upload
it again. This is the only way to change the password; the website has no setting for it. Until "Check again" has
worked with the new details, the admin sees only the page "Set up sending mail", and members see a note that the admin
is setting up sending mail. If you change only `bounce_to`, sending stays set up and no "Check again" is needed. Signing in, pairing
and the plugins' deliveries keep working all the time.

**As admin** you see under "Settings", tab "Server", "Sending mail" whether sending is set up, with method, server,
port, encryption, sender and return address (`bounce_to`; never username or password), and "Send test mail" to your own
address. If a mail fails, the notice "Sending mail is failing" with the reason and the time appears at the top of every
page, until a mail goes out again. Mails that failed don't count against the [limits for codes](#limits-for-mails).

**Protection of the file.** The `.htaccess` in the installation folder locks `mail.local.php` and copies of it such
as `mail.local.php.bak` or `mail.local.php~`. With nginx without Apache, add the rule from
[option B in section 3](#nginx). Still, don't leave copies of the file in the web folder, and delete the copy on your
computer if you don't need it.

**File permissions.** The password is in plain text in the file, and after an upload other customers on the same server
can often read it (permissions 644). When tokenlore reads the file, it restricts it to its owner by itself (600), if
the file belongs to the user PHP runs as. Permissions that are stricter already stay as they are. If PHP runs as a
different user at your host, tokenlore can't do that: the file stays as it is, and sending mail works all the same.
Don't set 600 by hand in that case, or PHP can't read the file; if the page then says that the file can't be read, set
640 and, if that isn't enough, 644.

### Installing and updating via Git at your host

Many control panels can fetch a Git repository themselves and place it in a folder; in Plesk under "Websites &
Domains", "Git". Then you need no FTP program for installation and updates. This is how it works in Plesk:

1. Open "Git", choose "Remote Git hosting like GitHub or BitBucket" and enter `https://github.com/tokenlore/tokenlore-server.git` as the
   address. The repository is public, you need no login.
2. Choose the **deployment mode "Manual deployment"**. Then an update only happens when you trigger it, and you can back up the
   data folder first ([section 5](#5-updates)).
3. Under **"Change branch and path"** set the folder in which tokenlore should run, e.g. `httpdocs` or
   `httpdocs/tokenlore` (see step 2 above), and the branch `main`, which always holds the newest version.
4. Click "Deploy". Then continue with step 4 above (open the setup page).

**The folder `.git` does not belong in the web folder.** It contains the whole repository and has no business on the
web. After the first deployment, check via FTP (with hidden files shown) that there is **no** folder `.git` in the
deployment path. If there is one, use the ZIP and FTP way instead; the `.htaccess` does lock it, but only as long as
your web server reads it.

Automatic deployment of each new version would need a webhook in tokenlore's GitHub repository, which only its
maintainers can set up. So fetch new versions yourself ([section 5](#5-updates)).

The database, backups, `config.local.php` and `mail.local.php` are not part of the repository, so deploying should
leave them untouched.
Still, back up the data folder before the first deployment and before every update ([section 5](#5-updates)),
especially when you switch from a ZIP installation to Git.

Other control panels (such as cPanel with "Git Version Control") work similarly; there too it matters that the
repository itself lives outside the web folder.

---

## 3. Data folder and security

**If the setup page shows no warning for the data folder ("Database protected" or "Data folder outside the web
folder"), you are done here.** Then read only
["Manual backup"](#manual-backup) at the end of this section; the password protection is optional.

The folder `data/` holds everything you don't want to lose: the database (a file
`tokenlore-<32 random characters>.sqlite`, plus `…-wal` and `…-shm` while the server is working), the automatic backups
(`backup-…sqlite`) and now and then short-lived helper files (`setup-code.txt`, `reset-admin.txt`, lock files).
**None of it may be reachable from the internet.** Several layers take care of that:

1. `data/.htaccess` forbids any access on Apache, and `data/index.html` is an empty page.
2. The database file has a random name that nobody can guess.
3. The setup page checks by itself whether access from outside would be possible. If so, setup can only be finished
   once that is fixed.

Hidden paths (`.git/`, `.env`, anything starting with a dot except `.well-known`) are locked by the `.htaccess` in the
installation folder. A folder like `.git/` would be open, though, if your Apache has neither mod_rewrite nor mod_alias
(or ignores `.htaccess` entirely); so never upload such folders into the web folder.

**Why a warning can appear:** some hosts ignore `.htaccess` (setting `AllowOverride None`), and nginx does not know
`.htaccess` at all. Then one of the following options helps.

### Option A (safest): data folder outside the web folder

Create a folder **next to** your web folder that no browser can reach. In Plesk your web folder is, for example,
`/var/www/vhosts/example.com/httpdocs`; the new folder would be `/var/www/vhosts/example.com/tokenlore-data`.

The file `config.local.php`, which tells the server the folder, always looks like this:

```php
<?php
return ['data_dir' => '/var/www/vhosts/example.com/tokenlore-data'];
```

Instead of the full path you can also give a path starting from the installation folder. If tokenlore lives in
`httpdocs/tokenlore` and the data folder next to `httpdocs`, that is `'../../tokenlore-data'`. The file is **not** part
of tokenlore, so an update (via ZIP or Git) never overwrites it.

**Case 1: new installation (no account exists).**

1. Create the new folder via FTP. PHP must be allowed to write in it.
2. Create `config.local.php` on your computer with the content above (with your path) and upload it into the
   installation folder, next to `index.php`.
3. Reload the setup page. The data folder line reads "Data folder outside the web folder". Put `setup-code.txt`
   into the **new** folder (not into `data/`), then create the account.

**Case 2: running installation (accounts and data already exist).**

1. Create the new folder via FTP. PHP must be allowed to write in it.
2. **Don't use the website until you're done**, and let the devices rest as far as possible (a plugin that is sending
   writes to the database). Otherwise you copy a half-written database.
3. Copy **all files `tokenlore-*.sqlite*`** (database, `-wal` and `-shm` if present) from `data/` into the new folder.
   You can take the backups `backup-*.sqlite` along.
4. Create `config.local.php` with the content above and upload it into the installation folder, next to `index.php`.
   From then on the server uses the new folder.
5. Sign in and check that your numbers are there. Only then delete the database files from the old folder `data/`
   (the files `.htaccess` and `index.html` there stay).

Your host's control panel or help pages tell you the full path of your web space. Some hosts only allow PHP paths
inside your own web space; a folder next to `httpdocs` is usually still inside it.

### <a id="nginx"></a>Option B: rule for nginx

If an nginx that does not read `.htaccess` runs in front of or instead of Apache, lock the folders with a rule in the
nginx configuration. In Plesk you enter it under "Websites & Domains", "Apache & nginx Settings" in the field
"Additional nginx directives". Example for the subfolder `/tokenlore/` (for an installation in the root folder, drop
the prefix):

```nginx
location ^~ /tokenlore/data/ { return 404; }
location ^~ /tokenlore/app/  { return 404; }
location ^~ /tokenlore/mail.local.php   { return 404; }
location ^~ /tokenlore/config.local.php { return 404; }
location ~* \.(sqlite3?|db)(-wal|-shm|-journal)?$ { return 404; }
location ~ /(mail|config)\.local\.php { return 404; }
```

The lines with `mail.local.php` and `config.local.php` lock the file with the password of your mailbox
([sending mail](#sending-mail)), `config.local.php` and copies of both next to `index.php`, such as
`mail.local.php.bak`. Thanks to `^~` they work no matter where your nginx configuration has its rule for PHP files,
above or below these lines. The last line also locks copies in other folders, but copies whose name ends in `.php`
only if it stands above your PHP rule. So don't keep copies of these files in other folders.

If you are not familiar with this, ask your host or use option A. Afterwards check on the setup page or in your browser
that `https://example.com/tokenlore/data/index.html` and `https://example.com/tokenlore/mail.local.php` are **no
longer** reachable (they should return 404 or 403).

If `mail.local.php` shows anything other than 404 or 403, even an empty page, check that the line for it starts with
`location ^~` and has your folder in it (`/tokenlore/` in the example, nothing in the root folder). **Without that
line, nginx can show the whole file, including your mailbox password,** if `<?php` is missing at its beginning.

### Password protection for the website (optional)

Anyone who knows the address sees tokenlore's sign-in page. If you want strangers to see nothing at all, put your web
server's password protection (basic auth) in front: the browser then first asks for a second username and password.
The website works normally behind it.

**Four addresses must stay open:** `…/api/plugin/pair`, `…/api/plugin/ingest`, `…/api/plugin/ca` and
`…/api/plugin/info`. The plugins send through them. They send their device key in the same header that the password
protection needs, and cannot send a second password. Plesk's built-in "Password-Protected Directories" cannot make
such exceptions, so use one of the rules below. They also leave `/.well-known/acme-challenge/` open, so the automatic
renewal of your certificate (Let's Encrypt) keeps working.

**Turn it on only after setup.** For its checks the setup page fetches pages from its own server, without a password.
With password protection it then reports wrong results (such as "Umschreibregeln wirken nicht", rewrite rules don't
work).

**Step 1: Create the password file.** The file is usually called `.htpasswd` and contains one line per person,
`name:encrypted-password`. Store it **outside** the web folder, in Plesk e.g. in
`/var/www/vhosts/example.com/tokenlore-password/.htpasswd`.

You create the line on your computer with `openssl`. On Windows, open "Git Bash" for this (it comes with Git for
Windows, which Claude Code needs on Windows anyway); on macOS and Linux, open the Terminal:

```
openssl passwd -apr1
```

The command asks for the password twice (it does not appear on screen while you type) and prints a line like
`$apr1$…`. The line in the password file is then `operator:` followed directly by this output, i.e.
`operator:$apr1$…`. Apache and nginx both understand this format.

**Step 2: Enter the rule (Apache, the usual case, also with Plesk).** The rule must **not** go into tokenlore's
`.htaccess`: every update replaces it. Depending on where tokenlore is installed:

- **tokenlore is in a subfolder** (e.g. `httpdocs/tokenlore`): put the rule into a `.htaccess` in the folder
  **above** it (`httpdocs/.htaccess`, at the top if the file already exists):

  ```apache
  SetEnvIf Request_URI "^/tokenlore/(index\.php/)?api/plugin/(pair|ingest|ca|info)$" TL_FREI=1
  SetEnvIf Request_URI "^/\.well-known/acme-challenge/" TL_FREI=1
  AuthType Basic
  AuthName "tokenlore"
  AuthUserFile /var/www/vhosts/example.com/tokenlore-password/.htpasswd
  <RequireAny>
      Require env TL_FREI REDIRECT_TL_FREI
      Require valid-user
  </RequireAny>
  ```

  Replace `/tokenlore/` with your subfolder and the path after `AuthUserFile` with yours. Careful: the rule then also
  protects everything else in `httpdocs`.

- **tokenlore is in the root folder of a domain:** in Plesk, enter the rule under "Websites & Domains", "Apache &
  nginx Settings" in **both** fields "Additional Apache directives" (HTTP and HTTPS):

  ```apache
  <Directory "/var/www/vhosts/example.com/httpdocs">
      SetEnvIf Request_URI "^/(index\.php/)?api/plugin/(pair|ingest|ca|info)$" TL_FREI=1
      SetEnvIf Request_URI "^/\.well-known/acme-challenge/" TL_FREI=1
      AuthType Basic
      AuthName "tokenlore"
      AuthUserFile /var/www/vhosts/example.com/tokenlore-password/.htpasswd
      <RequireAny>
          Require env TL_FREI REDIRECT_TL_FREI
          Require valid-user
      </RequireAny>
  </Directory>
  ```

Why two names (`TL_FREI` and `REDIRECT_TL_FREI`)? Apache passes `…/api/plugin/ingest` on to `index.php` internally and
checks a second time; the marker then carries the prefix `REDIRECT_`. It cannot be set from outside.

**Plesk with nginx in front:** with Plesk, an nginx often sits in front of Apache and delivers files such as images,
fonts and scripts itself, without asking Apache and thus without the password protection. These files are the public
parts of the website (the same as in the repository on GitHub); your numbers are not among them. If you want to
protect them too, turn off "Serve static files directly by nginx" under "Apache & nginx Settings".

**Only nginx (no Apache behind it):** the rule goes into the nginx configuration, into the same `server { … }` as the
locks from [option B](#nginx), which you need there as well. The example is for the subfolder `/tokenlore/` with
PHP-FPM; adjust paths and `fastcgi_pass` to your configuration. In the root folder, drop `/tokenlore` everywhere
(`/tokenlore/index.php` becomes `/index.php`, `location /tokenlore/` becomes `location /`). The `map` block goes
outside `server { … }`.

```nginx
map $request_uri $tl_auth {
    "~^/tokenlore/(index\.php/)?api/plugin/(pair|ingest|ca|info)(\?.*)?$" off;
    default "tokenlore";
}

server {
    # … your other settings and the locks from option B …
    location /tokenlore/ {
        auth_basic $tl_auth;
        auth_basic_user_file /var/www/vhosts/example.com/tokenlore-password/.htpasswd;
        index index.php;
        try_files $uri $uri/ /tokenlore/index.php$is_args$args;

        # Never deliver hidden files (.htaccess, .gitattributes …).
        location ~ /\. { return 404; }
        # index.html only via index.php (it sets the page's security headers).
        location = /tokenlore/index.html { rewrite ^ /tokenlore/index.php last; }

        location ~ ^/tokenlore/index\.php(/|$) {
            auth_basic $tl_auth;
            auth_basic_user_file /var/www/vhosts/example.com/tokenlore-password/.htpasswd;
            fastcgi_split_path_info ^(.+\.php)(/.*)$;
            include fastcgi_params;
            fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
            fastcgi_param PATH_INFO $fastcgi_path_info;
            fastcgi_param HTTP_AUTHORIZATION $http_authorization;
            fastcgi_pass unix:/run/php/php-fpm.sock;
        }
    }
}
```

**Step 3: Check.** Open in a private browser window:

- the website: first the password prompt appears, then tokenlore's sign-in;
- `…/favicon.svg`: the password prompt appears here too (otherwise see "Plesk with nginx in front");
- `…/api/plugin/ca`: this address answers **without** a password prompt (without your own CA, with the short message
  `{"error":"Not found","code":"not_found"}`).

Finally run `/tokenlore:sync` on one device; afterwards "Last seen" for that device must update under "Settings", tab
"Devices & accounts". Checks from outside such as `curl …/healthz` then need the password (`curl -u name …`).

### Manual backup

The server makes a backup by itself before every change to the database structure ([section 5](#5-updates)). That
does not replace a regular copy: now and then download **all files `tokenlore-*.sqlite*`** from the data folder
(database, `-wal` and `-shm` always together; they belong together).
---

## 4. Pairing devices

A "device" is a computer on which Claude Code runs. There, the tokenlore **plugin** sends only numbers and metadata to
your server, never content. The "Privacy" page shows exactly what is sent. The plugin first stores every request,
signed, in an archive on the computer and sends from there, at the start and after the end of every Claude Code
session. After the end of a session it sends at most every 5 minutes: if the last sync was less than 5 minutes ago,
the session's last request follows with a later sync, at the latest with the first one that runs at least 5 minutes
after that request. Nothing gets lost and nothing counts twice. If your server is unreachable for a while, nothing gets
lost either; your server only accepts lines with a valid signature from the device.

**Keep the plugin up to date.** It checks your server's certificate like a browser and understands addresses with a
path. A server does not accept plugins that are too old: it neither pairs them nor accepts their data. Update the
plugin as in step 1. If you already use another tokenlore server, pair each device with this
one in addition; the plugin then also sends the older numbers to this server ([see below](#one-computer-stays-one-device)).

**Step 1: Install or update the plugin.** On the device, in a `claude` session in the terminal:

```
/plugin marketplace add tokenlore/tokenlore
/plugin install tokenlore@tokenlore
```

Already installed? Then update it: in a terminal run `claude plugin marketplace update tokenlore`, then
`claude plugin update tokenlore@tokenlore`, and in Claude Code run `/reload-plugins`.

**Step 2: Get the pairing line.** Sign in to your website, open "Settings", the tab "Devices & accounts", click "Add a
device", then "Create code". The page shows the finished line:

```
/tokenlore:connect https://example.com/tokenlore 123456
```

The code has 6 digits and is valid for **10 minutes** and **only once**. A new code makes your previous one invalid.

**Step 3: Paste the line into Claude Code.** Paste the line into Claude Code on the device. With `--name "My laptop"`
at the end you give the device a name (otherwise the plugin uses the computer's name).

> Only paste lines that **your own server** showed you. A stranger's line pairs your device with a stranger's server.

**About `--ca`.** The address is normally all the plugin needs, because your server has an ordinary certificate from
your host. `--ca <fingerprint>` only appears in the line if you (as admin) stored a certificate of **your own CA** under
"Settings", tab "Server", "Certificate of your own CA", for example for a server in your home network with a
self-issued certificate. The website then adds it itself; you don't need to type anything.

**About the address.** The server works out the address in the line by itself. If it is wrong (for example behind a
proxy), correct it as admin under "Settings", tab "Server", "Public address": enter the address your members open in
the browser. If the server is in a subfolder and the rewrite rules don't work, it contains `/index.php`. That is
correct too. A space or umlaut in the name of the folder appears the way browsers write it: `zähler` becomes
`z%C3%A4hler`, `my numbers` becomes `my%20numbers`. Under "Public address" you can type the name as it is; tokenlore
converts it when saving.

**For testing:** the plugin only connects via HTTPS. On `http://localhost` you can therefore try out the server itself,
but not pair it with the real plugin. Test pairing on your real web hosting: after pairing, your device and, shortly
after, the first numbers should appear under "Settings", tab "Devices & accounts". Until an account has its first
numbers, its overview shows only a welcome sentence; the charts appear with the first delivery.

### One computer stays one device

On your server a computer always stays **one** device, whether you revoke it, pair it again or reinstall the plugin.
For this, the plugin puts a small file `tokenlore-id` into the computer's Claude folder (usually `~/.claude`) at the
first pairing and never deletes it. That is how the server recognises the computer. A second computer has its own file
and becomes a device of its own; its numbers add to those of the first.

**Pairing again.** If you pair a computer the server already knows with a new code, it lands on the same device. Its
numbers stay, the old key is revoked, and a revocation of the device is lifted. Claude Code then reports that an
existing device was paired again. This is also how you get a revoked device back. The device keeps its name, e.g. one
you gave it in the settings. Only with `--name` does it get the new name.

**Code for a specific device.** If the server does not recognise the computer (for example because the file
`tokenlore-id` was deleted), click "Pair again" at the device under "Settings", tab "Devices & accounts". The pairing
page then shows which device the code is for. With this code exactly this device is paired again, instead of a new
one being created. If the computer already belongs to another of your devices, the server rejects the code and nothing
changes.

**Older numbers (legacy data).** Claude Code keeps a daily summary on every computer, including from the time before
tokenlore. The plugin takes it over into its archive once and sends it after every pairing, to every server you pair
with. For each day the server keeps the figures that arrived first and never changes them. So the legacy data arrives
everywhere and never counts twice, even if you pair the same device several times. A day that another device already
has with exactly the same values counts only there.

**Merging.** If two of your devices show the same completed days, it is probably the same computer (for example after
the file `tokenlore-id` got lost). As soon as they share three such days, the tab "Devices & accounts" in the settings
shows at the top under "Needs your attention": "… has the same days as … Merge?". Only when you click "Merge …" and
confirm do both become one device: numbers, keys and identifiers move to the remaining device, nothing counts twice,
and the plugin keeps sending without pairing again. This cannot be undone. The server never merges devices without
your confirmation. If you answered "No" to the question about the predecessor (see below), the page never suggests
these two devices for merging.

**Claude folder copied or restored from a backup.** If you set up a computer again and restored `~/.claude` from a
backup, or copied the folder from another computer, the plugin sends nothing there until you pair again. If the
original computer is one of your devices on your server, `/tokenlore:connect` asks in Claude Code, in a choice dialog,
whether this computer is the old device. The question names the old device and its last delivery, each answer says
briefly what happens next, and the recommended one comes first:

- If the old device sent data in the last 24 hours, it seems to be in use. The question warns about that and
  recommends "No".
- Otherwise it recommends "Yes", for example after a computer was set up again.

You have to decide; the server never decides on its own. What happens after each answer:

- **"Yes":** this computer carries on as the old device, with all its numbers. The older days from the restored folder
  don't count on top of days for which the old device already sent individual requests. If another computer was
  sending as this device, it sends nothing afterwards until you pair it again.
- **"No":** this computer becomes a device of its own, the old one keeps sending as before. Old days that both have
  from the same folder can count twice. For these two devices the question never comes again, neither in Claude Code
  nor on the website.
- **"Later":** this computer becomes a device of its own and sends. The tab "Devices & accounts" in the settings shows
  the question at the top under "Needs your attention", with the same details, the same recommendation and the
  consequences of each answer, plus the number of days both devices have in common. "Yes, the same computer" merges
  both devices right away and acts like "Yes" in Claude Code; this cannot be undone. "No, a different computer" acts
  like "No" in Claude Code.

If you close the dialog without answering, nothing is paired; the code stays valid until it expires, and Claude Code
shows the three ready-made commands for answering. You can also give the answer right away when pairing, e.g.
`/tokenlore:connect … --vorgaenger gleich` (yes), `--vorgaenger neu` (no) or `--vorgaenger spaeter` (later).

No question comes if the original computer is not one of your devices on your server, if you use a code for a specific
device, or if the server already knows the computer. Pairing then works as described above; requests the original
computer already sent don't count twice. If you move completely to a new computer without taking the folder along,
revoke the old device under "Settings", tab "Devices & accounts".

**Note "already stored under another user or device".** Every request and every session counts only once on the
server, for the user who sent it first. If another user sends the same request or continues working in the same
session, it counts only for the first one. Likewise, a legacy day that another device already has with exactly the same
values counts only there, for example with a copied Claude folder. The tab "Devices & accounts" in the settings then
shows under "Needs your attention" how many requests and days this affects for which device. This is not an error: the
pairing is valid, and everything else counts normally.

---

## 5. Updates

There is **no automatic update**. That is on purpose, because a server that fetches programs by itself would be a
security risk. An update means: install the new version, via ZIP and FTP or via Git at your host. What changes in each
version is listed in `CHANGELOG.md`.

**Via Git at your host** (if you installed that way, [see section 2](#installing-and-updating-via-git-at-your-host)):

1. **First copy your data folder to your computer** (as in step 2 of the ZIP way below).
2. In Plesk, under "Git", click "Pull Updates" and then "Deploy".
3. Open the website once in your browser (as in step 5 below). The file `VERSION` in the installation folder then
   shows the new version.

**Via ZIP and FTP:**

1. Download the new version as a ZIP ([section 2](#2-installation), step 1) and unpack it on your computer.
2. **First copy your data folder to your computer. This is mandatory.** This means `data/` in the installation folder,
   or the folder named in your `config.local.php` (see ["Manual backup"](#manual-backup) in section 3). Don't use the
   website meanwhile.
3. On the server, delete the folder `app/` (it contains only program code, no data), so no outdated files are left
   behind.

   > **Delete only `app/`, never `data/`.** The names look alike, and `_app/` (files of the website) sits next to
   > them. `data/` holds your database and the backups. What you delete there is gone.

4. Upload the contents of the folder `tokenlore-server-…` via FTP into the same folder as during installation and
   overwrite the existing files. **Don't upload the folder `data/` with it** (deselect it in the FTP program or choose
   "Skip" when asked). It only contains the two lock files `data/.htaccess` and `data/index.html` anyway. If your FTP
   program does upload it, exactly these two files get replaced, **never your data**: the ZIP contains no database, no
   backup, no `config.local.php` and no `mail.local.php`.
5. Open the website once in your browser. On this first visit the server brings the database up to date **by itself**.

**While you upload.** Every version comes with a list of all its program files (`install-manifest.json` in the
installation folder). On every visit the server first checks that each of these files is there and unchanged. As long
as one is missing or only half uploaded, the server does nothing else and touches neither the program in `app/` nor
the database:

- The browser shows the page "Update in progress" instead of the website. It names the files that are missing or
  don't match (the first ten, then "and … more") and reloads itself every few seconds.
- A website that is already open shows the notice "Update in progress" at the bottom and tries again by itself.
- The plugins get the answer "try again later". Their numbers wait on the computer and arrive after the update;
  nothing gets lost.

As soon as the last file is there, everything runs as usual, and the server brings the database up to date. You don't
need to click anything. If the page "Update in progress" stays for a long time, upload the files it names again. This
also happens if you change a file of the program by hand: the page then names that file until you upload the original
again. `.htaccess`, `config.local.php`, `mail.local.php` and the data folder are not on the list, so you may change
them.

**Sending mail after an update.** If the installation folder has no valid `mail.local.php` after an update, first create
the file for sending mail: as admin you see only the page "Set up sending mail" with a template and "Check again"
([sending mail](#sending-mail)). After that, every account confirms its email address once on the page "Your email
address", the admin first. Until the admin has set up sending mail, members see only a note that the admin is setting it
up. The plugins keep sending the whole time, and signing in keeps working. Invitation links and reset links created
before such an update no longer work; invite people again by mail ([section 6](#6-team)).

**Backups happen automatically.** If the database structure has to change, the server first puts a copy into the data
folder: `backup-<old version>-<time>-<random characters>.sqlite`. The five newest stay, older ones are deleted. If
something goes wrong during the change, the database stays unchanged.

**Totals for fast statistics.** So that pages load quickly even with lots of data, the server pre-computes totals. If
an update needs new totals, the server builds them up bit by bit, a small piece each time someone opens the website or
a plugin sends data. You don't need to do anything. Until the totals are complete, all numbers are correct; the pages
just load more slowly. As admin you can see the progress under "Settings", tab "Server", "Fast statistics". The totals
make the database about 8 % larger.

**Some databases cannot be converted.** If your database comes from a version that stored the numbers differently,
the server changes nothing in it. The website then shows the page "The database is from an older version" with the
steps: back up the data folder,
delete the database, set up tokenlore again and pair the computers again. The plugins then send everything from their
archive again, including the older numbers. See [Troubleshooting](#9-troubleshooting).

**New prices come with an update.** The prices for the page "Costs" are part of the program. For a new Claude model the
page shows "Price unknown" until you install a version that contains its price. After that, the days before are
calculated as well ([section 10](#10-estimated-api-costs)).

The running version is in the file `VERSION` in the installation folder.

**Restoring a backup:** don't use the website meanwhile. Download the current database (`tokenlore-*.sqlite` together
with `-wal` and `-shm`) from the data folder and delete it there. Then rename the backup you want to
`tokenlore-<any characters>.sqlite`. There must only ever be **one** database `tokenlore-*.sqlite` in the data folder.
On the next visit the server brings the restored database up to date by itself.

---

## 6. Team

An installation works like a team account at Claude: there are several accounts, and the admin sees the team's usage
data. If you use tokenlore alone, the first account you created during setup is enough.

**Signing in.** On the sign-in page, every account signs in with its username or its email address (upper and lower
case don't matter for the address) and its password. A new address counts only once its code has been typed in. Ten
wrong passwords lock an account for 15 minutes; meanwhile the sign-in page answers exactly as for a wrong password.

**Roles**

- **Admin:** there is exactly one. The admin sees all of the team's numbers, invites members by mail, sets or changes
  a member's email address, blocks accounts and changes the server settings (address, certificate, proxy, sending
  mail). The first account is the admin. Nobody can block the admin. Like every account, the admin resets a forgotten
  password with "Forgot your password?"; if that doesn't help, [emergency access](#7-emergency-access) does.
- **Member:** sees their own numbers and pairs their own devices. If the admin turns on "Team overview" for them, they
  also see the team overview (see [Team overview for members](#team-overview-for-members)).

**Where?** As admin you find the group "Team" in the menu. "Overview" shows each member's statistics and the total for
the team. Under "Members" you invite new members and manage the existing ones. A member with the team overview finds
the group "Team" with only "Overview".

### Email addresses

Every account needs a confirmed email address; codes for "Forgot your password?" and notices go there. After signing
in, an account without one sees only the page "Your email address": enter the address, click "Send code" and type in
the code from the mail. Only then does the website open. If the admin has set an address for the account, it is
already filled in. "Send a new code" sends another code to the same address, "Different address" lets you correct it.

- A code has 8 characters, letters and digits, shown like `ABCD-EFGH`; upper and lower case, hyphen and spaces don't
  matter when typing. It is valid for **15 minutes** and is used up after 5 wrong attempts. A new code replaces the
  previous one.
- **Changing your own address:** under "Settings", tab "Security", "Email address", "Change address …", with your
  current password. A code
  goes to the new address; the new address only counts once you have typed in the code, until then the old one stays.
  Afterwards the old address gets the notice "Your tokenlore address was changed".
- **Setting a member's address (admin):** on the member's card, "Set address …" or "Change address …", for example if
  the member has no address or can no longer get into their mailbox. The new address works for "Forgot your password?"
  right away and counts as confirmed with the first code redeemed there. The old address, if there was one, gets the
  notice. Your own address as admin you change only under "Settings", tab "Security".
- An address belongs to at most one account.

### Inviting someone

Under "Members", click **"Invite"**, enter the email address and choose the language of the mail (German or English;
the language of the page is preselected). "Next" shows the address once more to check; "Send invitation" sends the
mail. The mail contains a link, your server's address and three steps: open the link and choose a username and
password, install the plugin in Claude Code (`/plugin marketplace add tokenlore/tokenlore` and
`/plugin install tokenlore@tokenlore`), then open "Add a device" in tokenlore.

The invited person opens the link, sees the invited address and chooses a username (3 to 32 characters: a to z,
digits, dot, underscore and hyphen) and a password (at least 12 characters), then clicks "Create account". After that
they are signed in as a member, their address counts as confirmed, and the page "Add a device" opens. If someone is
already signed in in that browser, the page says that creating the account ends that sign-in; to avoid that, open the
link in a private window.

- An invitation is valid for **7 days** and works only once.
- Until it is redeemed, it is listed under "Invited" with address and expiry date. "Send again" sends a new link in the
  language chosen when inviting; the old link no longer works. "Withdraw" makes the invitation invalid.
- An invitation that expired or was withdrawn stays listed for 7 more days, then it disappears; until then you can
  still send it again. If its address has meanwhile been given to an account, it shows "address already in use" and
  can't be sent again. "Remove" takes an invitation that is no longer valid off the list at once, without asking. Once
  redeemed, only the new account appears in the list.
- "Invite" refuses an address that already belongs to an account (also your own) and an address with an open
  invitation; for that one, use "Send again".
- If the mail cannot be sent, there is no invitation, and the page shows the reason. If "Send again" fails, the old
  link no longer works anyway; the invitation stays open, and you can send it again.

If someone opens an invalid link, the page says: "This invitation is no longer valid. Ask the admin to send it again."

### Forgot your password?

Every account that is not blocked can choose a new password itself, the admin included. You never see or choose
someone else's password.

1. On the sign-in page, click **"Forgot your password?"**, enter the email address of the account and click "Send
   code". The page always gives the same answer, whether an account with this address exists or not.
2. A code goes to the account's address (confirmed, or set by the admin). Type it in on the same page and click
   "Check code". Every wrong code counts as a failed attempt, including one that is too short or too long; after 5 the
   code is used up. No code yet, or it has expired? "Send a new code" sends another one, at most once a minute; the
   new code replaces the old one.
3. Only after the check, the field for the new password appears. Choose one (at least 12 characters) and click "Set
   password". If the code has expired or was replaced by a newer one in the meantime, the page goes back to the code.
4. You are signed in. All other sign-ins of the account end, a lock after too many wrong passwords is lifted, and the
   address gets the notice "Your tokenlore password was changed". Paired devices keep sending.

The admin sees on the member's card when the member last reset a password. A member without an address asks the admin
to set one. Blocking an account makes its open codes invalid.

The mails for "Forgot your password?" name your server's address only if it is stored as "Public address" under
"Settings", tab "Server" (only `https://` addresses can be stored). Without it the mails name no server address. The
server never takes the address for these mails from the request, so a stranger cannot slip a different address into
them.

### Limits for mails

So that nobody can flood a mailbox or your server with codes, the server sends only within these limits:

| What | Limit |
|---|---|
| Codes for "Forgot your password?" | per account at most 1 a minute and 5 a day |
| Codes for confirming an address | per account at most 1 a minute and 5 a day |
| All code mails of the server together | at most 20 an hour |
| Requests per IP address | like signing in; beyond that the page says "Too many requests" (error 429) |

When a limit is reached, no mail goes out. For "Forgot your password?" the answer on the page stays the same; when
confirming your own address, the page names the waiting time. Mails that failed don't count against the limits per
account and of the server, so wrong mail settings cannot lock you out.

### Managing members

**The page "Members".** Every account and every invitation is a card of its own, grouped under "Admin", "Invited",
"Members" and "Blocked" (the blocked ones fold out). An open invitation has "Send again" and "Withdraw" side by side,
one that is no longer valid has "Remove". A member's card opens with a click and shows the actions. Above the groups,
the card "Team overview" switches the team overview for all members at once
([Team overview for members](#team-overview-for-members)).

**Handing over the admin role.** A member's card has "Hand over admin role …". To confirm, you type their username.
After that they are the admin, and you are a member. You only get the role back if they hand it back to you or you use
[emergency access](#7-emergency-access) (which needs access to the data folder via FTP).

**Blocking.** "Block …" signs the member out everywhere; their devices cannot send. "Unblock" lifts this.

**Changing the username.** Every account changes its own username under "Settings", tab "Security", "Change username
…", with the account's password. After that you sign in with the new name or, if the account has one, your email
address; the old name doesn't work. Numbers, devices and sign-ins stay. Nobody changes someone else's username. Every account changes its own
password under "Settings", tab "Security", "Change password …".

**Settings.** Every setting shows its current value. Its form opens only with its "Change …" button (for example
"Change username …", "Change address …", "Change password …") and closes with "Cancel".

**Tell members.** Tell every member **beforehand** that the admin can see their usage data. Visible is only what the
plugin sends anyway: numbers and metadata such as times, models, tool names and devices, never content (depending on
the email level chosen for the device, also the email address of the Claude account). Besides that, the admin sees the
email address of each tokenlore account in the list of members. Members see a clear notice about this in their own
account: "The admin of this installation can see your usage data. Members the admin gives the team overview see your
totals, models, days and times of day, your estimated API costs with the number of web searches, and the period and
tokens of your history from before tokenlore." If you give members the [team overview](#team-overview-for-members), tell
everyone that as well. The page "Privacy" lists what these members see.

### Team overview for members

As admin you decide for each member whether they see the team overview. Every member starts with it off, also new
members after an invitation.

- **One member:** open the member's card and click the switch **"Team overview"**, the first button in the row. Green
  with the knob on the right means on, grey means off. The click saves right away.
- **All at once:** the card "Team overview" above the group "Admin" shows how many members see it ("2 of 3 members")
  and has **"All off"** and **"All on"**. The count and the two buttons cover only members who are not blocked; you
  as admin always see the team overview.
- A member who sees the team overview has a green eye next to their name in the list.
- A blocked member has neither switch nor eye. Blocking keeps the setting; after "Unblock" it is back as before. "All
  on" and "All off" don't change it.
- Turning it off takes effect with the member's next request; the menu entry disappears when they next load the page.

**What these members see:** the page "Overview" of the group "Team" like you: headline, tiles, estimated API costs,
model mix, iceberg, tokens per day, tokens per hour of a single day (so when someone worked), the leaderboards and the
selection per member, with the numbers of all accounts, yours included. On the page "Costs" they can also choose
"Everyone together" or a single member ([section 10](#10-estimated-api-costs)). There they see that member's estimated
API costs per day, per hour of a single day, per model and token kind, the number of web searches, and the period and
total tokens of the history from before tokenlore. They don't see device, account, project or tool names (the only
exception is the line "Web search" with its number), email addresses, the number of devices, when someone was last seen,
or who is blocked. They can't manage anything: inviting, blocking, switches and server settings stay with you.

Every switch, one or all at once, is recorded in the security log like your other admin actions.

### Server settings

You find the server settings under "Settings" in the tab "Server", which only the admin sees. Each setting with a form
shows its value and opens its form with its own button ("Change address …", "Change …", "Add certificate …" or "Change
certificate …"); "Save" saves only this setting. At the top it shows under
"Plugin signatures" whether the PHP extension `sodium` is turned on; if it is missing, it says where to turn it on. At
the very bottom, "Fast statistics" shows whether the totals for the statistics are complete ([section 5](#5-updates));
there you can have them recalculated.

---

## 7. Emergency access

If the admin can no longer get in, first try "Forgot your password?" on the sign-in page ([section 6](#forgot-your-password)).
If that doesn't help (no access to the mailbox, sending mail broken), you get back in with access to the data folder
via FTP. Without this access it deliberately doesn't work.

1. Open the sign-in page and click **"Locked out as admin?"**. You land on the page "Emergency access".
2. Click **"Show code"**. The page shows a code and the file name `reset-admin.txt`. The code appears only on this
   page. If you reload it, you need a new one.
3. On your computer, create a **fresh** text file named `reset-admin.txt` that contains only the code (spaces at the
   edges don't matter), and upload it via FTP into the **data folder** (`data/`, or the folder from your
   `config.local.php`).
   - The file must be **new**: its modification date must not be older than one hour. Some FTP programs keep the date
     from your computer, so save the file again right before uploading.
   - If it doesn't work, check that your computer's clock is roughly right.
4. Click **"Check file"**. If the file is missing or does not match, the page says so and shows no further fields.
   Once the check passes, enter the **username or email address** of the account that should become admin and a
   **new password** (at least 12 characters), and click "Reset access".

The server replaces the password, makes the account the only admin, lifts any block, signs it out everywhere and then
deletes the file and the code. The account that was admin until then becomes a member. The page names the account
by its username and, if it has one, its email address. Then you sign in as usual, with your username or, if the account
has one, your email address.
Emergency access works without sending mail; if sending mail is not set up, you then see the page "Set up sending mail"
([section 2](#sending-mail)).

**Security:** code and file are valid for at most **one hour**, after which both are deleted. Without write access to
the data folder nobody can create the file. So a stranger cannot abuse the process, not even with a leftover file,
because it belongs to a code only you have seen.

**Message "The emergency file is missing, older than an hour, or contains a different code":** check the file name
(exactly `reset-admin.txt`), the folder (the data folder, where the database also is), the content (only the code
the page **shows**) and the age of the file (under one hour).

---

## 8. Known limits

tokenlore is meant for private use, i.e. for you and a small circle. That is deliberate and stated openly here:

- **Failed pairing attempts are counted globally.** A wrong pairing code counts against the open codes of all
  accounts (a code carries no username). Five failed attempts make them invalid. An attacker who knows the address can
  thereby **temporarily disrupt** pairing: then simply get a new code. They **cannot take over devices** this way and
  see no data.
- **PHP warnings with `display_errors=On`.** In rare cases PHP may then show file paths in a response. Ask your host to
  turn `display_errors` off (or set it to `Off` in the control panel yourself).
- **Apache error pages have no security headers.** Pages that Apache creates itself (such as the 403 page for locked
  folders) don't carry the security headers the server otherwise sets. They contain no data.
- **Whoever runs the server sees all numbers** (no content, but times, models, tool names and, depending on the email
  level, the address). This also applies to the admin ([section 6](#6-team)). On rented web hosting, your host can also
  read the database file in the data folder and the logs.
- **The note at a device gives something away.** If a device shows that requests or days were already stored
  elsewhere, its user knows: exactly this request or exactly these daily values are already stored with someone on
  this server. Who, they don't see.
- **Not built for large teams.** The server is meant for a few people and devices. There is no check that usage data
  is genuine and no leaderboard.
- **No automatic update** ([section 5](#5-updates)).
- **Without PHP-FPM or LiteSpeed, "Forgot your password?" keeps PHP busy for 5 seconds.** So that the duration of
  the answer gives nothing away, the server sends code mails only after the answer. If PHP can finish the request
  before that (PHP-FPM or LiteSpeed), the request ends right away. Otherwise every request for "Forgot your password?"
  and for a code to confirm an address keeps a PHP process for about 5 seconds, although the browser already has its answer;
  an SMTP send stops after 4 seconds there. Many such requests at once can keep the PHP processes of a small web
  hosting busy; the limit per IP address slows down a single sender.
- **With `'mail'` as method, the admin waits for slow mail programs.** Invitations and test mails go out while the page
  waits. With SMTP that takes at most 20 seconds; with PHP's `mail()` it has no time limit ([sending mail](#sending-mail)).
- **The server's limit for code mails can be used up from outside.** Someone who knows several addresses of your team
  can request codes for them until the server reaches 20 code mails an hour ([limits](#limits-for-mails)); for the rest
  of that hour nobody gets a code. They don't get into any account this way.
- **A newly set up server means new devices.** The plugin recognises a server by its identifier, which is created
  once when the server is set up and is stored in the database. If you move to another address with your data folder,
  every computer stays its previous device after pairing again. If you set the server up from scratch, every computer
  appears as a new device.

---

## 9. Troubleshooting

**The setup page reports an error in the requirements.** In your host's control panel, set PHP 8.2 or newer and turn
on the extension named (`pdo_sqlite`, `json`, `openssl`, `mbstring`, `ctype`, `sodium`). For `sodium` that means:
turn on the extension `sodium` in the PHP settings (in Plesk in the area "Extensions"). If Argon2id is missing, or
SQLite is older than 3.27 or lacks the JSON functions, choose a different PHP version or ask your host. If the data
folder is not writable, set the permissions for `data/` to 755 or 775 in your FTP program (depends on the host; if in
doubt, check its help pages).

**The setup page loads very slowly (several seconds).** For its checks the page fetches pages from its own server. If
your web hosting has very few PHP processes free, this fetch waits until the page itself is finished and only times
out after a few seconds. The checks then say "please check by hand" or "Unclear".
That is harmless: check the data folder yourself in the browser as described there. After setup these checks do not
run.

**"File not found yet" during setup, although `setup-code.txt` is uploaded.** Check in
this order:
- The name is exactly `setup-code.txt` (not `setup-code.txt.txt`), and the file is in the data folder (`data`, or the
  folder from your `config.local.php`), not in the installation folder next to it.
- It contains only the code the page shows **in this browser**. If you opened the page in another browser
  or did not reload it for more than two hours, there is a new code. If the code changes with every reload, the
  browser does not accept cookies (for example in a private window): allow them for this site.
- It is saved as plain text (ASCII or UTF-8), e.g. with Windows Notepad. A word processor like Word, or Windows
  PowerShell with `>`, saves in a different format.
- The file's modification date is no more than five minutes in the future and no more than one day in the past. If
  your computer's clock is far off, create the file in your host's file manager.

**The page "Update in progress" doesn't go away.** The page names the files that are missing or don't match. Upload
these files again from the ZIP of the version you are installing. If it names
`install-manifest.json`, upload that file again. If you changed a file in `app/` by hand, upload the original. See
["While you upload"](#5-updates) in section 5.

**I see a white page or "Internal Server Error".** Look into your host's error log (in the control panel under "Logs"
or similar). Common causes: PHP version too old, `.htaccess` only half uploaded, or files transferred incompletely.
Upload the files again.

**The setup page warns that the database can be reached from outside.** Use
[option A or B from section 3](#3-data-folder-and-security) and only create the account afterwards.

**After signing in I land right back on the sign-in page.** Signing in needs HTTPS. Open the website with `https://`.
If a proxy of your own sits in front of your server, turn on the switch "Behind a proxy" as admin under "Settings", tab
"Server". Only then, because otherwise anyone could fake the proxy's information. With Plesk and nginx in front of
Apache, the setup page suggests the switch.

**The pairing command shows a wrong address.** Correct it as admin under "Settings", tab "Server", "Public address".

**`/tokenlore:connect` says the code is wrong or expired.** Get a new code. It is valid for 10 minutes and only once.
Enter the line exactly as the page shows it. When copying from some programs, line breaks sneak in.

**The plugin reports a certificate error.** Is your host's certificate correct (validity, domain)? Check it in the
browser. If you have your own certificate, store the CA under "Settings", tab "Server", "Certificate of your own CA",
and pair with the line the website shows afterwards (with `--ca`).

**"Too many attempts" (error 429).** Wait a few seconds to minutes and try again. Sign-in, pairing, invitation links,
"Forgot your password?", codes for email addresses and emergency access have a brake against guessing.

**An account is locked after too many failed attempts.** Ten wrong passwords lock an account for 15 minutes. The
sign-in page then shows the same message as for a wrong password, even with the right password. Wait, or
use "Forgot your password?" on the sign-in page ([section 6](#forgot-your-password)). A new password with the code lifts
the lock. If the admin is locked out and gets no mail, [emergency access](#7-emergency-access) helps.

**The page "Set up sending mail" reports a problem with sending mail.** The message names the field
or line in `mail.local.php`, or the reason. Until it is fixed, the admin sees only this page; signing in, pairing and
the plugins' deliveries keep working.

| The message says | What to do |
|---|---|
| "has an error in line …" | Usually a comma, a quote or a bracket is missing there or in the line before, or there are two commas in a row. If the password contains a `'` or a `\`, a `\` belongs in front of it. |
| "contains something other than a fixed value in line …" | Only text in quotes and numbers are allowed, no PHP code of your own. Here too, a `'` or `\` in the password without a `\` in front of it can be the reason. |
| "doesn't start with `<?php`" | `<?php` is missing at the very beginning, or something comes before it, even an empty line. |
| "contains characters that aren't saved as UTF-8" | Save the file as UTF-8; in the editor often under "Save as", "Encoding". |
| "contains a line break, a tab or another invisible control character" | Put the value on one line and type it in again. |
| "is too long" | The message names the field, the line and the limits. |
| "can't be read" | Set the permissions of the file to 640 and, if that isn't enough, to 644. |
| "No connection to the mail server" | Check `host` and `port`. |
| "can be reached but answers too slowly" | Check `port`. If it is right, try again later; if it stays that way, ask your provider. |
| "refused the sign-in" | Check `username` (usually the whole address) and `password`, also the `\` in front of a `'` or `\`. |
| "certificate is invalid" | Enter as `host` the name the certificate is issued for, usually your domain name instead of `localhost`. |
| "Encryption to the mail server didn't work" | Use 587 with `'starttls'` or 465 with `'tls'`. |
| "has 'mail' as transport" | It needs PHP-FPM or LiteSpeed, which your server doesn't use: take `'smtp'`. |

Details in [sending mail](#sending-mail).

**Mails don't arrive.** As admin, look at the top of the page: "Sending mail is failing" names the reason and the
answer of the mail server. Under "Settings", tab "Server", "Send test mail" sends a mail to your own address. If the
test mail doesn't arrive either, look in the spam folder. "refuses the return address (bounce_to)": enter the address
of the mailbox you sign in with as `bounce_to`. If the mail fails with another answer of the mail server and `from` is
not the address of the mailbox, enter the address of the mailbox as `from`, save or upload the file again and click "Check
again". With `'mail'` as method, only your host knows
what happened to the mail; switch to `'smtp'`. If the test mail arrives but a member gets no code, the address of the
account may be wrong (the admin can correct it on the member's card), or a [limit](#limits-for-mails) has been reached.

**Members only see "Just a moment" after signing in.** The admin has not set up sending mail, or changed a field
other than `bounce_to` in `mail.local.php` without "Check again". As admin, sign in and follow the page "Set up sending
mail".

**The website shows "Internal error" ("Interner Fehler" if your browser prefers German), and the error log says
"More than one database in the data folder".** There must be only **one** file `tokenlore-*.sqlite` in the
data folder. Move the other one (and its `-wal`/`-shm`) out of the folder.

**After an update, pages load slowly for a while.** The server is building the totals for fast statistics
([section 5](#5-updates)). This carries on by itself while the website is used and the plugins send data. As admin you
see the progress under "Settings", tab "Server", "Fast statistics".

**Numbers look wrong to me.** As admin, click "Recalculate totals" under "Settings", tab "Server", "Fast statistics".
The server then rebuilds the totals from all stored requests; until it is done, it calculates directly from the
requests.

**After an update the website shows "Internal error" ("Interner Fehler" if your browser prefers German), and the
error log says "Database is newer than this tokenlore version".** You installed an older version over a
newer installation. Install the newest version; the data is intact.

**The website shows "The database is from an older version", and
Claude Code reports when pairing or sending that the server's database comes from an older version.** Follow the steps
on that page: download the data folder via FTP to your computer, delete the file `tokenlore-….sqlite` on the server
(with `-wal` and `-shm`, if present), reload the page and set up tokenlore again. Then pair every computer again; the
plugin then sends everything from its archive again.

**No numbers arrive from a device.** On the device, check with `/tokenlore:status` whether it is paired. With
`/tokenlore:sync` you start the sync right away. If the tab "Devices & accounts" in the settings shows "plugin
outdated" at the device, your server accepts nothing from this plugin version; Claude Code then asks you to update
tokenlore to at least a certain version. Update the plugin as in [section 4](#4-pairing-devices), step 1. The numbers
wait in the computer's archive until then and arrive afterwards.

**Claude Code reports that the signing key is missing and asks you to pair again.** The plugin signs every line with
a key stored on the computer. If it is missing, it sends nothing. Pair the device again; it stays the same device, and
the server keeps checking older lines with the key they were signed with.

**Claude Code reports that the server no longer knows this device's signing key.** Another device reported the same
signing key when pairing and thereby took it over, usually because the plugin's data folder including the key was
copied to another computer. Until you pair again, this device sends nothing; nothing gets lost. Pair it again, and it
takes the key back.

**Claude Code reports that older archive lines are not going to the server.** Another device took over an earlier
signing key of this computer, and the computer itself no longer has this key. The device keeps sending new numbers.
The plugin holds back the older lines with this key; whatever of them was never sent is missing on your server. If the
other device is the same computer, merge both under "Settings", tab "Devices & accounts"
([section 4](#one-computer-stays-one-device)), and pair the device again afterwards. Then the plugin sends the older
lines along, and nothing counts twice. Pairing again without merging is not enough for this.

**Claude Code reports that this device was paired again elsewhere.** The same device was paired on another computer
or with a newer code, so the key on this computer is revoked. If this computer should keep sending, get a code on the
website and pair it again.

**Claude Code reports that this device was revoked on the server.** You revoked the device on the website (or the
admin blocked its user). If it should send again, pair it with a new code; it stays the same device with its numbers.
If the admin blocked the user, the admin unblocks them first ("Unblock" under "Members").

**Claude Code reports that this folder comes from another computer or another pairing.** The file `tokenlore-id` in
the Claude folder does not match the pairing, for example because it was replaced or the folder was copied. Until you
pair again, nothing goes to the server; nothing gets lost. Pair the device again; with a code for this specific device
("Pair again" at the device) it reliably lands on the right device.

**`/tokenlore:connect` reports that pairing was refused because this computer is already another device on the
server.** You used a code for a specific device, but the computer already belongs to another of your devices. Nothing
has changed. Get a normal code under "Add a device"; then the computer lands on its own device. If both devices are the
same computer, merge them under "Settings", tab "Devices & accounts".

**A computer is listed twice among the devices.** Probably the file `tokenlore-id` got lost. As soon as both devices
have three identical completed days, the tab "Devices & accounts" in the settings suggests "Merge?"
([section 4](#one-computer-stays-one-device)).

---

## 10. Estimated API costs

The page "Costs" shows what your usage would have cost if you had paid Anthropic per token. The time filter at the top
of the website sets the period, as on the other pages; for a single day you see the costs per hour. The bars under
"Months" show the last twelve months, and a click on one sets the time filter to that month. The overview has a tile
with the costs of the chosen period; a click on it opens the page. The team overview has the same tile with the costs of
everyone together or of the chosen member.

**"Period before"** has the same number of days and ends the day before your period starts. For November these are the
30 days up to October 31, not the whole of October.

**It is an estimate, not a bill.** The server multiplies your tokens by Anthropic's list prices in US dollars. With a
Claude subscription you don't pay per token, so nobody charges you this amount.

**What is included:** each model's own prices for input, output, writing to the cache and reading from it, the
surcharges for fast mode, for processing only in the US and for large requests of Claude Haiku 5.5, the discount for
batch requests, and web searches. If a price changes, each request keeps the price of its day. "How this is calculated"
at the bottom of the page lists the prices used and the day they were last checked.

**What is missing or can differ:**

- **Negotiated discounts, and the prices of Amazon and Google.** The server doesn't know them and always uses
  Anthropic's prices.
- **Models that are not from Anthropic.** They are not counted. A small grey line under "By model" names them with
  their tokens.
- **Models without a price.** If your version doesn't know a Claude model, the page shows "Price unknown" with its tokens
  and says that the total is incomplete. An update brings the price ([section 5](#5-updates)).
- **The history from before tokenlore.** Its token kinds are not known, so it has no costs. The page names its period
  and its tokens under "Months".
- **Web searches.** Every call counts as one search, also one that failed. The tokens Claude Code needs for the
  search itself are probably missing.

**Who sees what:** everyone sees their own costs and can filter them by account and device. You as admin, and members
with the [team overview](#team-overview-for-members), can also choose "Everyone together" or a single member under "Whose
costs?".

**Where do the prices come from?** They are part of the program. Your server never loads prices from the internet; new
prices come only with a new version.
