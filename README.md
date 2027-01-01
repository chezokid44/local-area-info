# Cheslyn Hay & Great Wyrley

A community website for the two villages: news, events, a business directory, a picture gallery and a forum.
It has an HTML and JavaScript front end, a PHP API and a MySQL (MariaDB) database, with no framework or build step.

**Built so far (step 1 of 4):** home page, sign-up with email confirmation, login, password reset, and an admin
area with roles, settings and bans by email, username and IP address.

## What is where

| Folder | What it holds |
| --- | --- |
| `public_html/` | Everything visitors can load: pages, styles, scripts, and `api/index.php`, which lists every API address |
| `app/src/` | The PHP code behind the API |
| `app/migrations/` | The database tables. Add a new numbered file for each change; never edit one that has been run |
| `app/bin/` | Commands for setting up the database and the first admin |
| `app/tests/` | API tests |

`app/` must sit **next to** `public_html/` on the server, not inside it.

## Setting up on 20i

1. Create a **Linux** hosting package, set PHP to 8.4, and create a MySQL database and a mailbox such as `noreply@your-domain`.
2. Turn on the free SSL certificate and **Force SSL**.
3. Upload `app/` and the contents of `public_html/`.
4. Copy `app/config.example.php` to `app/config.php` and fill it in. Never commit that file.
5. Over SSH, in the folder that holds `app/`, run:
   ```
   php app/bin/migrate.php
   php app/bin/create-admin.php YourName you@example.com
   ```
6. Log in, open **Admin**, and check that the IP address shown is yours. If it isn't, IP bans would hit the wrong
   people: see `client_ip_key` in `app/config.example.php`.

## How bans work

- Bans are checked on every request, so a banned person is logged out straight away.
- They block signing up and logging in. Public pages can still be read, because an IP address is often shared.
- Email bans ignore `+tags` and Gmail dots. `@example.com` bans a whole domain.
- IP bans accept ranges. A single IPv6 address is widened to its `/64` block, which is normally one household.
- Moderators and admins can't be banned until their role is changed, and an IP ban never locks them out.
- No ban is airtight: someone with a new email address on a different connection can sign up again.

## Running it on your own computer

You need PHP 8.3 or later with `pdo_mysql`, and MariaDB or MySQL. Make `app/config.php` with `base_url`
`http://localhost:8080` and mail transport `log` (emails are written to `app/storage/mail.log`), then:

```
php app/bin/migrate.php
php -S localhost:8080 -t public_html
```

To run the tests, see the notes at the top of `app/tests/api_test.php`. They empty the database they use, so they
only run on one whose name ends in `_test`.

Fonts: Gabarito and Figtree, under the SIL Open Font License (see `public_html/assets/fonts/`).
