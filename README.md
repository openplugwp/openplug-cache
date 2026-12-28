# OPSpeed

**Serves ready-made pages so visitors wait less.**

The first visitor makes the page. Everyone after gets the copy, before WordPress even loads.

Requires WordPress 6.4 and PHP 7.4, or newer. Tested up to WordPress 7.2. Part of OpenPlugWP: open source WordPress plugins, written from scratch.

![The Speed page: whether visitors get the ready-made pages, the times before and after, and the fonts](.github/screenshot.png)

## What it does

- One button makes the site faster, and shows the times before and after: the middle one of three real visits. If something is wrong, it goes back and says why.
- A private trial: only you see the site as visitors would, then you switch it on for everybody or leave it off.
- Copies the fonts from Google to your site with one button. One more button goes back.
- “Is this page fast?” in the bar at the top of each page: the answer in plain words, why not, and what to do. Below, what weighs on the page: which plugin, which picture, which other site, and where to find it.
- Four ways to show the page sooner. Each one is off until you have seen it in a private trial, and goes off with one button:
  - **Chats, ads and statistics start later**, when the visitor moves, touches or scrolls, or after ten seconds. Never before OPConsent has a yes.
  - **Videos and maps on click**: visitors see a cover and press it. The covers of YouTube and Vimeo are copied to your site.
  - **The first big picture comes sooner**: your browser finds it, on one page of each kind, as wide as a phone and as a computer.
  - **Only the styles a page needs, first** (experimental): the complete ones come right after.
- With Cloudflare, clears its copies together with ours. It offers this only when Cloudflare keeps your pages, and not just pictures and styles.
- Looks every day whether visitors really get the copies. What is wrong is on its page, on Home, in Site Health and in the weekly summary, with the button that solves it.
- Keeps a copy of each page on disk, plain and compressed.
- Clears copies when content, menus, widgets or settings change: the whole site, or only the pages related to the change.
- Makes the copies in advance, if you want.
- Always skips logged-in users, carts, currencies, checkouts, accounts, searches, forms sent and password-protected pages, and whatever a plugin marks as personal: sessions, cookies, `no-cache` headers.
- Ignores tracking parameters such as utm_source, so campaigns use the same copy. They never end up inside it.
- Makes a new copy before the security codes of the forms on the page expire.
- Keeps the protection headers of your pages, such as `Content-Security-Policy`.
- Wakes WordPress every ten minutes at most, so that scheduled posts come out on time also when every visitor gets a copy.
- On Apache, tells browsers to keep pictures, styles and scripts.
- Works on a network of sites, each with its own settings.

## What it changes on your server

It starts turned off. When you turn it on, it adds the file wp-content/advanced-cache.php and one line in wp-config.php, both marked as its own. Turning it off removes them. If another cache is already there, it touches nothing and says so. If `wp-config.php` is written in a way it cannot change safely, it asks you to add the line by hand.

## Install

Clone the repository into the plugins folder of your site, then activate OPSpeed from the Plugins page:

```
git clone https://github.com/openplugwp/openplug-cache.git wp-content/plugins/openplug-cache
```

Without git: **Code → Download ZIP**, unzip it, rename the folder to `openplug-cache` and copy it to `wp-content/plugins`.

## First steps

1. Go to **OpenPlugWP → Speed** and press **Make my site faster**. To see it before your visitors do, press **Try it privately first**.
2. Open a page of your site and press **Speed** in the bar at the top: it says whether that page is fast.
3. Under **Show the page sooner**, press **Try it privately** on what is of use to your site, look around, then choose **Switch on for everybody** or **Leave it off**.
4. If a page must always be fresh, add its address in **Settings → Advanced**.

## Your data

- Copies of public pages, in `wp-content/cache/openplug-cache`, up to 2 GB. Pages of people who are logged in are never kept.
- A few options: the settings, the pages waiting to be prepared, the last check, the times measured, the fonts and the services found, the first picture of each kind of page, and the key of Cloudflare if you connect it.
- The fonts you copied from Google, in `wp-content/uploads/openplug-fonts`, and the covers of the videos, in `wp-content/uploads/openplug-covers`.
- It contacts other servers only after a choice of yours, and never says which site it is for, except to Cloudflare:
  - `fonts.googleapis.com` and `fonts.gstatic.com`, once, when you press the button that copies the fonts;
  - `i.ytimg.com`, `vimeo.com` and `i.vimeocdn.com`, once for each video, when you try or switch on **Videos and maps on click**;
  - `api.cloudflare.com`, when a page changes, if you connect Cloudflare. It receives the addresses of the pages, or the request to clear them all.
- For everything else it visits your own pages.
- Deleting the plugin removes all of this, `advanced-cache.php` and the line in `wp-config.php` included.
- The copy from openplugwp.com asks our site for the list of the new versions, when WordPress looks for its own. The list is the same for everybody: the question does not say which site asks, nor which plugins it has. `add_filter( 'openplug_updates', '__return_false' );` turns it off.

## What it leaves out

- It does not combine or shorten your scripts, and never touches the files of the theme or of the plugins: what changes is only the page that is sent.
- It delays only the chats, ads and statistics it knows. Payments, forms, protections from robots and tests of two versions of a page start as before.
- Who leaves within ten seconds without moving is not counted by the statistics that start later.
- If your site has another cookie banner, the scripts and the videos written in the page are left to it. With OPConsent on the site, a script that needs no yes and is written in the page as a tag starts as before.
- Videos that play by themselves, those a script commands, and maps drawn by a script are left as they are.
- On sites with a `Content-Security-Policy` for scripts or styles, only the first big picture works.
- It gives no score, and promises none. It shows the times it measured.
- It does not change the fonts that a file of the theme or a script asks Google for by itself. It says which ones they are.
- It has no separate copies for phones. Responsive themes don't need them.
- Pages with a one-time code in `Content-Security-Policy` are not kept: a copy would give everybody the same one.
- A plugin that reads tracking parameters on the server doesn't see them on pages that can be kept. Statistics that run in the browser do. If you need them, take the parameter out of **Parameters to ignore**.

## For developers

- What the plugin can do is described for programs and AI too: `GET /wp-json/openplug/v1/actions` lists every action with what it needs, `POST /wp-json/openplug/v1/actions/openplug-cache/{action}` does it. With WP-CLI: `wp openplug actions --user=<login>`. From WordPress 6.9 they are also abilities. Always with the permissions of who is signed in.
- Define `DONOTCACHEPAGE` to skip a page.
- `openplug_cache_store` decides whether a page is kept.
- `openplug_cache_related_urls` filters the addresses to clear when something changes.
- `openplug_cache_post_types` filters the post types that have no page of their own and clear everything when they change, such as patterns and menus.
- `openplug_cache_late` filters the services that start when the visitor moves.
- `openplug_cache_cover_text` filters what visitors read on the cover of a video or a map.
- `openplug_cache_config` filters the settings the cache reads, among them `space`, the most bytes it may take.
- `openplug_cache_cleared` and `openplug_cache_cleared_url` fire after clearing.

## Tests

They need Node 22, WP-CLI and a throwaway WordPress with only this plugin active, user and password `admin`. **Never run them on a real site**: they change content, and at the end they delete the plugin.

```
SITE_URL=http://localhost:8080 SITE_PATH=/path/to/wordpress WP=wp node tests/test.mjs
```

## Contributing

Issues and pull requests are welcome, in English. For a new feature, open an issue first: every plugin does one job, and stays small on purpose.

Some files are the same in every OpenPlugWP plugin and are not changed here: `includes/suite.php`, `includes/actions.php`, `includes/leave.php`, `includes/settings.php` with its `.css` and `.js`, `includes/visitor.php`, `includes/icon.svg` and `tests/lib.mjs`.

What changed in each version is in the changelog of [readme.txt](readme.txt).

## License

[GPL-2.0-or-later](LICENSE)
