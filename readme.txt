=== OPSpeed ===
Contributors: openplugwp
Tags: cache, page cache, speed
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Keeps ready-made copies of your pages, so visitors get them without waiting for WordPress.

== Description ==

The first visitor makes the page. Everyone after gets the copy, before WordPress even loads.

= Features =

* One button makes the site faster, and shows the times before and after, measured with real visits. If something is wrong, it goes back and says why.
* A private trial: only you see the site as visitors would, then you switch it on for everybody or leave it off.
* Fonts from Google, copied to your site with one button. One more button goes back.
* "Is this page fast?" in the bar at the top of each page: the answer in plain words, why not, what to do, and what weighs on the page: which plugin, which picture, which other site.
* Chats, ads and statistics that start when the visitor moves. Never before OPConsent has a yes.
* Videos and maps on click, with a cover that is on your site.
* The first big picture of each kind of page, sooner.
* Experimental: only the styles a page needs first, and the complete ones right after.
* Each of these four is off until you have seen it in a private trial.
* With Cloudflare, clears its copies together with ours, if it keeps your pages.
* Looks every day whether visitors really get the copies, and says it on its page, on Home, in Site Health and in the weekly summary.
* Keeps a copy of each page on disk, plain and compressed.
* Clears copies when content, menus, widgets or settings change: the whole site, or only the pages related to the change.
* Makes the copies in advance, if you want.
* Always skips logged-in users, carts, currencies, checkouts, accounts, searches, forms sent and password-protected pages, and whatever a plugin marks as personal.
* Ignores tracking parameters such as utm_source, so campaigns use the same copy.
* Makes a new copy before the security codes of the forms on the page expire.
* Lets scheduled posts come out on time also when every visitor gets a copy.
* On Apache, tells browsers to keep pictures, styles and scripts.
* Works on a network of sites, each with its own settings.

= What it changes on your server =

It starts turned off. When you turn it on, it adds the file wp-content/advanced-cache.php and one line in wp-config.php, both marked as its own. Turning it off removes them. The copies take up to 2 GB. The fonts you copy from Google go in the uploads, in the folder openplug-fonts, and the covers of the videos in openplug-covers.

= What it leaves out =

* It does not combine or shorten your scripts, and never touches the files of the theme or of the plugins: what changes is only the page that is sent.
* It delays only the chats, ads and statistics it knows. Who leaves within ten seconds without moving is not counted by those statistics.
* If your site has another cookie banner, the scripts and the videos written in the page are left to it.
* Videos that play by themselves, those a script commands, and maps drawn by a script are left as they are.
* It gives no score, and promises none. It shows the times it measured.
* It does not change the fonts that a file of the theme or a script asks Google for by itself: it says which ones they are.
* It has no separate copies for phones. Responsive themes don't need them.
* Pages with a one-time code in Content-Security-Policy are not kept.
* A plugin that reads tracking parameters on the server doesn't see them on pages that can be kept. Statistics that run in the browser do.

= For developers =

* Define `DONOTCACHEPAGE` to skip a page.
* `openplug_cache_store` decides whether a page is kept.
* `openplug_cache_related_urls` filters the addresses to clear when something changes.
* `openplug_cache_post_types` filters the post types that have no page of their own and clear everything when they change, such as patterns and menus.
* `openplug_cache_late` filters the services that start when the visitor moves.
* `openplug_cache_cover_text` filters what visitors read on the cover of a video or a map.
* `openplug_cache_config` filters the settings the cache reads, among them `space`, the most bytes it may take.
* `openplug_cache_cleared` and `openplug_cache_cleared_url` fire after clearing.

== Frequently Asked Questions ==

= Can I use it with another cache plugin? =

No. If another plugin already keeps the pages, OPSpeed says so and stays off. Once the other one is gone, open its page and it starts.

= A page is never kept. Why? =

Open the page while you are logged in and press Speed in the bar at the top: it says why, and what to do.

= Something looks wrong after I switched on an improvement =

Open OpenPlugWP, Speed and press "Switch off" next to it: the pages load as they did before. If only one script or video is the problem, write its address in Settings, Advanced, "Files to leave as they are", and keep the rest.

= My statistics count fewer visits =

If "Chats, ads and statistics start later" is on, who leaves within ten seconds without moving is not counted. Switch it off to count everybody.

== External services ==

None, until you make one of these three choices.

* You press the button that copies the fonts: your server downloads them once from fonts.googleapis.com and fonts.gstatic.com, two addresses of Google. The request does not say which site it is for. Google sees the address of the server. Its [privacy policy](https://policies.google.com/privacy) and [terms](https://policies.google.com/terms) apply.
* You try or switch on "Videos and maps on click": your server asks once for the cover of each video to i.ytimg.com (Google, as above) or to vimeo.com and i.vimeocdn.com (Vimeo: [privacy policy](https://vimeo.com/privacy), [terms](https://vimeo.com/terms)). It sends the number of the video, and not which site it is for.
* You connect Cloudflare with a key: when something changes, your server tells api.cloudflare.com which pages to clear, or to clear them all. Its [privacy policy](https://www.cloudflare.com/privacypolicy/) and [terms](https://www.cloudflare.com/terms/) apply.

Everything else stays on your site: to make copies in advance, to time the pages and to check them, it visits your own pages.

== Changelog ==

= 1.1.0 =
* From openplugwp.com: new versions show in Dashboard, Updates, and install with a click. Each one is signed, and one that is not ours is refused.

= 1.0.1 =
* Ready for the WordPress.org directory: the actions for AI tools are offered only where WordPress knows them.
* Its description lists the other services it can contact, what they receive and when.

= 1.0.0 =
* First public version.
