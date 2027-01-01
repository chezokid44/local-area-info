# Cheslyn Hay & Great Wyrley

A community website for the two villages: news, events, a business directory, a picture gallery and a forum.
It has an HTML and JavaScript front end, a PHP API and a MySQL (MariaDB) database, with no framework or build step.

**Built so far (steps 1 to 3 of 4):** accounts, an admin area with roles and bans, news, an events calendar, a
business directory with claims, a forum, a picture gallery, reports, a blocked words filter, and dark mode. Still to
come: final checks on the real hosting, a privacy notice and house rules.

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

No SSH is needed.

1. Create a **Linux** hosting package and set PHP to 8.4.
2. Create a MySQL database, and a mailbox for the site to send from, such as `noreply@your-domain`.
3. Upload the `app` and `public_html` folders, using the File Manager or FTP. `public_html` already exists, so its
   contents go into it. `app` goes beside it, not inside it. Remove any holding page 20i put in `public_html`.
4. Open `/install.php` on the site's address and fill in the form. It asks for a code from
   `app/storage/install-code.txt`, so nobody else can set the site up before you do.
5. Log in, open **Admin**, and check that the IP address shown is yours. If it isn't, IP bans would hit the wrong
   people: see `client_ip_key` in `app/config.example.php`. Check again once your own domain is in use.

**Uploading a new version:** make a backup, upload both folders over the old ones, then open `/install.php` again. It
updates the database if the new version needs it. `app/config.php` and `app/storage` are not part of the download, so
they are left alone.

**Backups:** photos are files in `app/storage/photos`. Back up that folder as well as the database.

**Changing the site's address:** edit `base_url` in `app/config.php` with the File Manager, and turn on **Force SSL**
for the new domain. Links in emails use this address.

With SSH, `php app/bin/migrate.php` and `php app/bin/create-admin.php <username> <email>` do the same jobs.

## How bans work

- Bans are checked on every request, so a banned person is logged out straight away.
- They block signing up and logging in. Public pages can still be read, because an IP address is often shared.
- Email bans ignore `+tags` and Gmail dots. `@example.com` bans a whole domain.
- IP bans accept ranges. A single IPv6 address is widened to its `/64` block, which is normally one household.
- Moderators and admins can't be banned until their role is changed, and an IP ban never locks them out.
- No ban is airtight: someone with a new email address on a different connection can sign up again.

## How the directory works

- Anyone with an account can add a business or an event. Staff approve it before it appears.
- Staff can add listings themselves. Those have no owner until someone claims one and staff approve the claim.
- Owners' edits go live straight away. Staff see each edit at the bottom of the listing and can undo it.
- Distance is a straight line from midway between the villages. Postcodes are looked up with
  [postcodes.io](https://postcodes.io), which is free, and remembered in the database. Only the postcode is sent.
- A member who edits an approved event sends it back for approval.

## How the forum, gallery and reports work

- Forum posts appear straight away once they pass the blocked words filter. Anyone can read; members can post.
- Photos from members wait for approval. Each one is shrunk and saved again as a JPEG, which removes hidden details
  such as where it was taken.
- Anyone, with or without an account, can report a forum post, photo, event or business. Reports go to **Admin**.
- Hiding a post keeps it in the database, so staff can restore it. The same goes for posts that members delete.
- When banning someone, staff can also hide everything that person has posted.

## Running it on your own computer

You need PHP 8.3 or later with `pdo_mysql` and `gd`, and MariaDB or MySQL. Make `app/config.php` with `base_url`
`http://localhost:8080` and mail transport `log` (emails are written to `app/storage/mail.log`), then:

```
php app/bin/migrate.php
php -S localhost:8080 -t public_html
```

To run the tests, see the notes at the top of `app/tests/api_test.php`. They empty the database they use, so they
only run on one whose name ends in `_test`.

Fonts: Gabarito and Figtree, under the SIL Open Font License (see `public_html/assets/fonts/`).
