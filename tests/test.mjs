import { existsSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { gunzipSync } from 'node:zlib';
import { Browser, check, finish, form, path, php, settingsPages, suite, uninstall, url, wp } from './lib.mjs';
import { attacks, cleanUp } from './attacks.mjs';
import { improve, cleanUp as cleanImprove } from './improve.mjs';
import { speed, cleanUp as cleanSpeed } from './speed.mjs';
const PAGE = '/wp-admin/admin.php?page=openplug-cache&tab=settings';
const SPEED = '/wp-admin/admin.php?page=openplug-cache';
const config = () => readFileSync(`${path}/wp-config.php`, 'utf8');
const htaccess = `${path}/.htaccess`;
const dropin = `${path}/wp-content/advanced-cache.php`;
const pause = (time) => new Promise((done) => setTimeout(done, time));
// The site may already use the cache: the tests start without, and give back wp-config.php as it was.
const original = config();
const rules = existsSync(htaccess) ? readFileSync(htaccess) : null;
process.on('exit', () => {
  cleanUp();
  cleanSpeed();
  cleanImprove();
  rmSync(quiet, { force: true });
  if (config() !== original) writeFileSync(`${path}/wp-config.php`, original);
  if (rules === null) rmSync(htaccess, { force: true });
  else writeFileSync(htaccess, rules);
});
// The planned work runs only when a test asks for it: otherwise it would make copies in the middle of the others.
const quiet = `${path}/wp-content/mu-plugins/openplug-cache-quiet.php`;
writeFileSync(quiet, "<?php add_filter( 'pre_get_ready_cron_jobs', '__return_empty_array' );");
php("delete_option('openplug_cache');return 1;");
await pause(3200);
const before = config();
const admin = new Browser();
const guest = new Browser();
const state = async (target, browser = guest, options) => (await browser.open(target, options)).headers.get('x-opspeed');
await admin.login();
await settingsPages(admin, PAGE, 'openplug_cache');
await suite(admin, 'openplug-cache');
php("delete_option('openplug_cache');return 1;");
check('starts turned off', config() === before && !existsSync(`${path}/wp-content/advanced-cache.php`));
await admin.save(PAGE, 'openplug_cache', { on: 1 });
check('constant added', config().includes("define( 'WP_CACHE', true ); // OPSpeed") && config().replace(/.*\/\/ OPSpeed\n/, '') === before);
check('drop-in added', existsSync(`${path}/wp-content/advanced-cache.php`));
check('no complaints', !/notice-(error|warning)/.test((await admin.open(PAGE)).text), (await admin.open(PAGE)).text.match(/<div[^>]*notice-(error|warning)[\s\S]{0,300}/)?.[0]);

check('first visit', (await state('/')) === 'miss');
check('second visit', (await state('/')) === 'hit');
const zipped = await guest.open('/', { headers: { 'accept-encoding': 'gzip' } });
const plain = await guest.open('/', { headers: { 'accept-encoding': 'identity' } });
check('same page plain and compressed', zipped.text === plain.text && plain.text.includes('<!-- OPSpeed') && plain.headers.get('content-type') === 'text/html; charset=UTF-8', plain.headers.get('content-type'));
check('compressed file is right', gunzipSync(readFileSync(`${path}/wp-content/cache/openplug-cache/pages/${new URL(url).host.replace(':', '_')}/index.html.gz`)).toString() === plain.text);
check('not modified', (await guest.open('/', { headers: { 'if-modified-since': zipped.headers.get('last-modified') } })).status === 304);
for (const accept of ['text/markdown', 'text/markdown, text/html;q=0.8, */*;q=0.1', 'application/json']) check(`no HTML copy for ${accept}`, (await state('/', guest, { headers: { accept } })) === 'skip');
for (const accept of ['*/*', 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7']) check(`a copy for ${accept}`, (await state('/', guest, { headers: { accept } })) === 'hit');
// A site with more languages changes home_url() during the visit.
const languages = `${path}/wp-content/mu-plugins/languages.php`;
writeFileSync(languages, "<?php add_filter('home_url',function($u){return 0===strpos($_SERVER['REQUEST_URI']??'','/it/')?str_replace('.local','.local/it',$u):$u;});");
await pause(3200);
php("delete_transient('openplug_cache_heal');return 1;");
await guest.open('/it/');
check('another language does not stop the cache', (await state('/')) === 'hit' && readFileSync(`${path}/wp-content/cache/openplug-cache/config.php`, 'utf8').includes("'/' =>"));
rmSync(languages);
await pause(3200);
check('tracking parameters', (await state('/?utm_source=x&fbclid=1')) === 'hit');
check('other parameters skip', (await state('/?s=hello')) === 'skip' && (await state('/?p=1')) === 'skip');
check('logged in skip', (await state('/', admin)) === 'skip');
for (const c of ['woocommerce_items_in_cart=1', 'comment_author_x=1', 'wp-postpass_x=1']) check(`cookie ${c} skips`, (await state('/', guest, { headers: { cookie: c } })) === 'skip');
check('posts skip', (await state('/', guest, { method: 'POST', body: 'a=1' })) === 'skip');
check('not found is not kept', (await state('/nothing/')) === 'miss' && (await state('/nothing/')) === 'miss');
check('feeds skip', (await state('/feed/')) === 'skip');
const evil = await guest.open('/%2e%2e/%2e%2e/wp-config.php');
check('no way out of the folder', evil.headers.get('x-opspeed') !== 'hit');

const id = php(`return wp_insert_post(['post_title'=>'Secret','post_name'=>'secret','post_status'=>'publish','post_password'=>'x','post_content'=>'y']);`);
check('new post clears', (await state('/')) === 'miss');
await guest.open('/secret/');
check('password page is not kept', (await state('/secret/')) === 'miss', id);
const hello = php(`return get_permalink(1);`).replace(url, '');
await guest.open(hello);
check('post kept', (await state(hello)) === 'hit');
wp('post', 'update', '1', '--post_title=New title');
check('edit shows at once', (await guest.open(hello)).text.includes('New title'));
await admin.save(PAGE, 'openplug_cache', { clear: 'related' });
const page = php(`return get_permalink(wp_insert_post(['post_type'=>'page','post_title'=>'Other','post_status'=>'publish']));`).replace(url, '');
await guest.open(page); await guest.open('/'); await guest.open(hello);
wp('post', 'update', '1', '--post_title=Another title');
check('related: post cleared', (await state(hello)) === 'miss');
check('related: home cleared', (await state('/')) === 'miss');
check('related: other page stays', (await state(page)) === 'hit');
wp('comment', 'create', '--comment_post_ID=1', '--comment_content=Hello', '--comment_approved=1', '--comment_author=X');
check('comment clears the post', (await state(hello)) === 'miss');

await guest.open('/');
const clear = await admin.follow(await admin.post('/wp-admin/admin-post.php', form((await admin.open(SPEED)).text, 'openplug_cache_clear')));
check('clear button', /notice-success/.test(clear.text) && (await state('/')) === 'miss');
await admin.save(PAGE, 'openplug_cache', { preload: 1 });
php(`\\OpenPlug\\Cache\\purge_all();do_action('openplug_cache_preload');return 1;`);
check('made in advance', (await state(page)) === 'hit' && (await state('/')) === 'hit');
await admin.save(PAGE, 'openplug_cache', { skip_urls: `${page}*` });
check('exception', (await state(page)) === 'skip', php(`return get_option('openplug_cache');`).skip_urls);
await admin.save(PAGE, 'openplug_cache', { skip_urls: '', preload: null, clear: 'all' });
await attacks(admin);
await improve();
await admin.save(PAGE, 'openplug_cache', { on: null });
await speed(admin);
await admin.save(PAGE, 'openplug_cache', { on: 1 });

// Rules for browsers: the file goes back as it was.
writeFileSync(htaccess, '# Mine\n\nOptions -Indexes');
await admin.save(PAGE, 'openplug_cache', { browser: 1 });
const added = readFileSync(htaccess, 'utf8');
check('browser rules', added.startsWith('# Mine\n\nOptions -Indexes\n# BEGIN OPSpeed\n') && added.indexOf('mod_filter.c') < added.indexOf('AddOutputFilterByType') && added.match(/<IfModule/g).length === added.match(/<\/IfModule/g).length, added);
await admin.save(PAGE, 'openplug_cache', { browser: null });
check('browser rules go away', readFileSync(htaccess, 'utf8') === '# Mine\n\nOptions -Indexes\n', readFileSync(htaccess, 'utf8'));

await admin.save(PAGE, 'openplug_cache', { on: null });
check('turning off removes everything', config() === before && !existsSync(dropin) && !existsSync(`${path}/wp-content/cache/openplug-cache`), [config() === before, existsSync(dropin), existsSync(`${path}/wp-content/cache/openplug-cache`)]);

// wp-config.php, as people write it. What cannot be changed safely stays as it is, and always comes back.
const start = "<?php\ndefine( 'DB_NAME', 'x' );\n";
const texts = {
  plain: [start, true],
  windows: [start.replaceAll('\n', '\r\n'), true],
  'byte order mark': [`\uFEFF${start}`, true],
  'line that turns it off': [`<?php\n  define('WP_CACHE', false); // No cache\ndefine( 'DB_NAME', 'x' );\n`, true],
  'line in a comment': [`<?php\n/*\ndefine('WP_CACHE', true);\n*/\n`, true],
  'other words after it': [`<?php define( 'A', 1 );\ndefine( 'B', 1 );\n`, true],
  'already on': [`${start}define( "WP_CACHE", TRUE );\n`, false],
  'off, next to something else': [`<?php\ndefine('WP_CACHE', false); define( 'DB_NAME', 'x' );\n`, false],
  'off, in a condition': [`<?php\nif ( ! defined( 'WP_CACHE' ) ) { define( 'WP_CACHE', false ); }\n`, false],
  constant: [`<?php\nconst WP_CACHE = false;\n`, false],
  'strict types': [`<?php\ndeclare(strict_types=1);\n`, false],
  namespace: [`<?php\nnamespace Mine;\n`, false],
  'comment on the first line': [`<?php /**\n * Settings\n */\n`, false],
  broken: ['<?php\ndefine( ;\n', false],
};
const encoded = Buffer.from(JSON.stringify(Object.values(texts).map(([text]) => text))).toString('base64');
const results = php(`return array_map(function($t){$on=OpenPlug\\Cache\\with_constant($t,true);return array($on,OpenPlug\\Cache\\with_constant($on,true),OpenPlug\\Cache\\with_constant($on,false));},json_decode(base64_decode('${encoded}'),true));`);
Object.entries(texts).forEach(([name, [text, changes]], i) => {
  const [on, twice, off] = results[i];
  check(`wp-config.php: ${name}`, on.includes("define( 'WP_CACHE', true ); // OPSpeed\n") === changes && (changes || on === text) && twice === on && off === text, JSON.stringify(results[i]));
});

// Another cache was here first.
writeFileSync(dropin, '<?php // Another cache\n');
await admin.save(PAGE, 'openplug_cache', { on: 1 });
let status = (await admin.open(SPEED)).text;
check('the drop-in of others stays', readFileSync(dropin, 'utf8') === '<?php // Another cache\n' && config() === before && /openplug-status openplug-bad/.test(status) && status.includes('Another plugin already keeps copies'));
rmSync(dropin);
await admin.open(SPEED);
await pause(3200);
check('once it is gone, the cache starts by itself', (await state('/')) === 'miss' && (await state('/')) === 'hit');
// Another one takes its place.
writeFileSync(dropin, '<?php // Another cache\n');
wp('plugin', 'deactivate', 'openplug-cache');
check('what others need stays', readFileSync(dropin, 'utf8') === '<?php // Another cache\n' && config().includes("define( 'WP_CACHE', true );\n") && !config().includes('OPSpeed'));
rmSync(dropin);
writeFileSync(`${path}/wp-config.php`, before);
await pause(3200);
wp('plugin', 'activate', 'openplug-cache');
await pause(3200);
await guest.open('/');
check('back at work', (await state('/')) === 'hit');
const left = uninstall('openplug-cache');
check('nothing left', left.length === 0 && config() === before && !existsSync(`${path}/wp-content/advanced-cache.php`) && !existsSync(`${path}/wp-content/cache/openplug-cache`), left);
check('site still works', (await guest.open('/')).status === 200);
finish('cache');
