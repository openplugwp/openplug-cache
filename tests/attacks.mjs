// Tries to make the cache give somebody what belongs to others, keep what it must not, or miss a change. Called by test.mjs, with the cache on.
import { existsSync, mkdirSync, readFileSync, readdirSync, rmSync, statSync, utimesSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { Browser, check, path, php, url, wp, wpAsync } from './lib.mjs';
const PAGE = '/wp-admin/admin.php?page=openplug-cache&tab=settings';
const SPEED = '/wp-admin/admin.php?page=openplug-cache';
const content = `${path}/wp-content`;
const cache = `${content}/cache/openplug-cache`;
const pages = `${cache}/pages/${new URL(url).host.replace(':', '_')}`;
const probe = `${content}/mu-plugins/openplug-cache-probe.php`;
// Up to three seconds before PHP reads again a file changed from outside.
const settle = () => new Promise((done) => setTimeout(done, 3200));
export const cleanUp = () => rmSync(probe, { force: true });

// A theme or a plugin that does, at some addresses, what real ones do.
const PROBE = `<?php
add_action( 'init', function () { register_post_type( 'probe_log', array( 'public' => false, 'show_ui' => true ) ); } );
add_action( 'admin_menu', function () { add_menu_page( 'Mine', 'Mine', 'manage_options', 'mine', function () { if ( isset( $_POST['color'] ) ) { update_option( 'mine_color', $_POST['color'] ); } } ); } );
add_filter( 'openplug_cache_config', function ( $c ) { $s = get_option( 'probe_space' ); return $s ? array( 'space' => (int) $s ) + $c : $c; } );
add_filter( 'page_link', function ( $l, $id ) { return get_post_meta( $id, 'probe_link', true ) ?: $l; }, 10, 2 );
add_action( 'template_redirect', function () {
	$p = trim( explode( '?', $_SERVER['REQUEST_URI'] )[0], '/' );
	$say = function ( $t ) { add_action( 'wp_footer', function () use ( $t ) { echo '<p id="probe">[' . esc_html( $t ) . ']</p>'; } ); };
	if ( 'p-nocache' === $p ) { header( 'Cache-Control: no-cache, must-revalidate, max-age=0' ); }
	if ( 'p-setcookie' === $p ) { setcookie( 'x', '1' ); }
	if ( 'p-session' === $p ) { session_cache_limiter( '' ); session_start(); $_SESSION['n'] = $_SESSION['n'] ?? uniqid( 'person' ); $say( $_SESSION['n'] ); session_write_close(); }
	if ( 'p-vary' === $p ) { header( 'Vary: User-Agent' ); $say( $_SERVER['HTTP_USER_AGENT'] ); }
	if ( 'p-headers' === $p ) { header( 'X-Frame-Options: DENY' ); header( "Content-Security-Policy: frame-ancestors 'none'" ); header( 'X-Robots-Tag: noindex' ); header( 'Access-Control-Allow-Origin: https://evil.example' ); }
	if ( 'p-csp' === $p ) { header( "Content-Security-Policy: script-src 'nonce-abc'" ); }
	if ( 'p-nonce' === $p ) { $say( wp_create_nonce( 'probe' ) ); }
	if ( 'p-echo' === $p ) { $say( rawurldecode( $_SERVER['REQUEST_URI'] ) . '|' . rawurldecode( $_SERVER['QUERY_STRING'] ?? '' ) . '|' . wp_json_encode( $_GET + $_REQUEST ) ); }
	if ( 'p-slow' === $p ) { $t = get_post()->post_title; usleep( 1500000 ); $say( $t ); }
	if ( 'p-log' === $p ) { wp_insert_post( array( 'post_type' => 'probe_log', 'post_title' => 'x', 'post_status' => 'publish' ) ); define( 'DONOTCACHEPAGE', true ); }
	if ( 'p-other' === $p ) { $say( 'https ' . (int) is_ssl() ); }
	if ( 'p-meta' === $p ) { $say( 'price ' . get_post_meta( get_the_ID(), 'price', true ) ); }
}, 0 );
`;

export async function attacks(admin) {
  const guest = new Browser();
  const state = async (target, browser = guest, options) => (await browser.open(target, options)).headers.get('x-opspeed');
  const kept = async (target, options) => { await new Browser().open(target, options); return (await state(target, new Browser(), options)) === 'hit'; };
  mkdirSync(`${content}/mu-plugins`, { recursive: true });
  writeFileSync(probe, PROBE);
  const slugs = ['p-plain', 'p-nocache', 'p-setcookie', 'p-session', 'p-vary', 'p-headers', 'p-csp', 'p-nonce', 'p-echo', 'p-slow', 'p-log', 'p-meta', 'p-members', 'p-trash', 'p-draft', 'p-slug', 'p-parts', 'p-gone', 'p-other'];
  const id = php(`$r=array();foreach(${JSON.stringify(slugs).replace('[', 'array(').replace(']', ')')} as $s)$r[$s]=wp_insert_post(array('post_type'=>'page','post_status'=>'publish','post_name'=>$s,'post_title'=>$s,'comment_status'=>'open','post_content'=>'p-parts'===$s?'Part one<!--nextpage-->Part two':'Words'));return $r;`);

  // What belongs to one person.
  const person = new Browser({ 'user-agent': 'Phone' });
  await person.open('/p-session/');
  const name = (await person.open('/p-session/')).text.match(/\[(person\w+)\]/)?.[1];
  check('session page stays personal', name && !(await guest.open('/p-session/')).text.includes(name), name);
  for (const s of ['p-nocache', 'p-setcookie', 'p-vary', 'p-csp', 'p-log']) check(`${s} is not kept`, !(await kept(`/${s}/`)));
  check('ordinary page is kept', await kept('/p-plain/'));
  for (const c of ['wordpress_logged_in_x=1', 'wordpress_rec_x=1', 'wp_woocommerce_session_x=1']) check(`cookie ${c} skips`, (await state('/p-plain/', guest, { headers: { cookie: c } })) === 'skip');
  check('authorization skips', (await state('/p-plain/', guest, { headers: { authorization: 'Basic eDp5' } })) === 'skip');
  await kept('/p-headers/');
  const hit = await guest.open('/p-headers/');
  check('protection headers stay', hit.headers.get('x-opspeed') === 'hit' && hit.headers.get('x-frame-options') === 'DENY' && hit.headers.get('content-security-policy') === "frame-ancestors 'none'" && hit.headers.get('x-robots-tag') === 'noindex', [...hit.headers].join(' '));
  check('headers made for one visitor do not', hit.headers.get('access-control-allow-origin') === null);
  check('page with a nonce is kept', await kept('/p-nonce/'));
  const left = php(`$m=json_decode((string)@file_get_contents('${pages}/p-nonce/index.html.json'),true);$half=apply_filters('nonce_life',DAY_IN_SECONDS)/2;return array(isset($m['until'])?$m['until']:PHP_INT_MAX,(ceil(time()/$half)+1)*$half);`);
  check('and never outlives it', left[0] <= left[1] - 1800 && left[0] > Date.now() / 1000, left);

  // Poisoning.
  await guest.open('/p-echo/?utm_source=EVIL');
  let page = await guest.open('/p-echo/');
  check('parameters do not end up in the copy', page.headers.get('x-opspeed') === 'hit' && !page.text.includes('EVIL') && !page.text.includes('utm_source'), page.text.match(/id="probe">.*/)?.[0]);
  php('OpenPlug\\Cache\\purge_all();return 1;');
  await guest.open('/p-echo/?=EVIL&&');
  check('nor what has no name', !(await guest.open('/p-echo/')).text.includes('EVIL'));
  page = await guest.open('/p-echo?utm_source=news&fbclid=1');
  check('redirects keep the parameters', page.status === 301 && /\/p-echo\/\?utm_source=news&fbclid=1$/.test(page.to), page.to);
  await kept('/p-plain/');
  check('another host', (await state('/p-plain/', guest, { headers: { 'x-forwarded-host': 'evil.example' } })) === 'hit');
  // Behind a proxy the server may believe the header, and then it is true for WordPress too.
  page = await guest.open('/p-other/', { headers: { 'x-forwarded-proto': 'https' } });
  check('a made-up https is not https', existsSync(`${pages}/p-other/index-https.html`) === page.text.includes('[https 1]') && page.text.includes('[https ') && (await state('/p-other/')) === 'miss');
  php('OpenPlug\\Cache\\purge_all();return 1;');
  check('one page, one copy', !(await kept('/p%2Dplain/')) && !(await kept('/%70-plain/')) && !(await kept('/P-PLAIN/')) && !(await kept('/~p-plain/')));
  check('head makes no copy', (await state('/p-members/', guest, { method: 'HEAD' })) === 'miss' && (await state('/p-members/')) === 'miss' && (await state('/p-members/', guest, { method: 'HEAD' })) === 'hit');
  await admin.save(PAGE, 'openplug_cache', { skip_urls: `/p-members\n${url}/p-other/\n/caffè/*`, skip_cookies: 'my.cookie' });
  check('addresses never cached, as people write them', (await state('/p-members/')) === 'skip' && (await state('/p-other/')) === 'skip' && (await state('/caff%C3%A8/x/')) === 'skip' && (await state('/p-plain/')) !== 'skip');
  check('cookie with a dot', (await state('/p-plain/', guest, { headers: { cookie: 'my.cookie=1' } })) === 'skip');
  await admin.save(PAGE, 'openplug_cache', { skip_urls: '', skip_cookies: '' });

  // What changes must be seen.
  for (const clear of ['all', 'related']) {
    await admin.save(PAGE, 'openplug_cache', { clear });
    const fresh = async (label, target, change, expected = 'miss') => {
      const before = await kept(target);
      change();
      const after = await guest.open(target);
      check(`${clear}: ${label}`, before && after.headers.get('x-opspeed') === expected, `${before} ${after.headers.get('x-opspeed')} ${after.status}`);
      return after;
    };
    await fresh('to the trash', '/p-trash/', () => wp('post', 'update', id['p-trash'], '--post_status=trash'));
    wp('post', 'update', id['p-trash'], '--post_status=publish', '--post_name=p-trash');
    await fresh('back to draft', '/p-draft/', () => wp('post', 'update', id['p-draft'], '--post_status=draft'));
    wp('post', 'update', id['p-draft'], '--post_status=publish');
    await fresh('deleted for good', '/p-gone/', () => php(`wp_delete_post(${id['p-gone']},true);return 1;`));
    id['p-gone'] = php(`return wp_insert_post(array('post_type'=>'page','post_status'=>'publish','post_name'=>'p-gone','post_title'=>'x','post_content'=>'x'));`);
    await fresh('new address, old copy', '/p-slug/', () => wp('post', 'update', id['p-slug'], '--post_name=p-slug-new'));
    wp('post', 'update', id['p-slug'], '--post_name=p-slug');
    await fresh('second part of a post', '/p-parts/2/', () => wp('post', 'update', id['p-parts'], '--post_content=One<!--nextpage-->New two'));
    page = await fresh('changed without saving the post', '/p-meta/', () => php(`update_post_meta(${id['p-meta']},'price','${clear}');clean_post_cache(${id['p-meta']});return 1;`));
    check(`${clear}: and it is the new one`, page.text.includes(`price ${clear}`));
    const comment = php(`return wp_insert_comment(array('comment_post_ID'=>${id['p-plain']},'comment_content'=>'Old words','comment_approved'=>1,'comment_author'=>'X'));`);
    await fresh('comment corrected', '/p-plain/', () => wp('comment', 'update', comment, '--comment_content=New words'));
    await fresh('widget changed', '/p-plain/', () => php(`$w=get_option('widget_block');$w=is_array($w)?$w:array();$w[90]=array('content'=>uniqid());update_option('widget_block',$w);return 1;`));
    await fresh('name of an author', '/p-plain/', () => wp('user', 'update', 'admin', `--display_name=${clear}`));
    // The page is being made while its post changes.
    php('OpenPlug\\Cache\\purge_all();return 1;');
    const slow = guest.open('/p-slow/');
    await new Promise((done) => setTimeout(done, 400));
    await wpAsync('post', 'update', id['p-slow'], `--post_title=After ${clear}`);
    await slow;
    check(`${clear}: no copy of what was changing`, (await guest.open('/p-slow/')).text.includes(`[After ${clear}]`));
  }
  check('related: the others stay', await kept('/p-other/') && (wp('post', 'update', id['p-meta'], '--post_title=Again'), (await state('/p-other/')) === 'hit'));
  await admin.save(PAGE, 'openplug_cache', { clear: 'all' });
  await kept('/p-plain/');
  await guest.open('/p-log/');
  check('visitors cannot clear the cache', (await state('/p-plain/')) === 'hit');
  const insert = (type, user) => php(`wp_set_current_user(${user});wp_delete_post(wp_insert_post(array('post_type'=>'${type}','post_title'=>'x','post_content'=>'x','post_status'=>'publish')),true);return 1;`);
  const member = php("return wp_insert_user(array('user_login'=>'member','user_pass'=>wp_generate_password(),'role'=>'subscriber'));");
  insert('probe_log', member); insert('probe_log', 0);
  check('nor members and planned work, with what no page shows', (await state('/p-plain/')) === 'hit');
  insert('probe_log', 1);
  check('an editor does', (await state('/p-plain/')) === 'miss' && (await kept('/p-plain/')));
  insert('wp_block', 0);
  check('and so do patterns, by anybody', (await state('/p-plain/')) === 'miss');

  // Planned work goes on, even when every visitor gets a copy.
  if (existsSync(`${cache}/cron`)) utimesSync(`${cache}/cron`, 1e9, 1e9);
  check('now and then WordPress wakes up', (await state('/p-plain/')) === 'miss' && (await state('/p-plain/')) === 'hit');

  // The disk.
  php(`update_option('probe_space',1);OpenPlug\\Cache\\apply_settings();return 1;`);
  await settle();
  await guest.open('/p-plain/');
  check('the space has a limit', !(await kept('/p-other/')));
  check('and the page says it', /is full/.test((await admin.open(SPEED)).text));
  php(`delete_option('probe_space');OpenPlug\\Cache\\apply_settings();return 1;`);
  await settle();
  await Promise.all(Array.from({ length: 12 }, () => guest.open('/p-plain/')));
  const files = readdirSync(`${pages}/p-plain`);
  check('no half files', files.length > 0 && !files.some((f) => f.endsWith('.tmp')), files);

  // An old copy: one visitor makes the new one, the others don't wait.
  await kept('/p-slow/');
  const meta = `${pages}/p-slow/index.html.json`;
  if (existsSync(meta)) {
    writeFileSync(meta, JSON.stringify({ ...JSON.parse(readFileSync(meta)), until: Math.floor(Date.now() / 1000) - 5 }));
    const first = state('/p-slow/');
    await new Promise((done) => setTimeout(done, 500));
    check('no crowd on an old copy', (await state('/p-slow/')) === 'hit' && (await first) === 'miss');
  } else check('no crowd on an old copy', false);

  // In advance: only pages of this site.
  let outside = 0;
  const other = createServer((_, r) => { outside++; r.end('x'); });
  await new Promise((done) => other.listen(0, '127.0.0.1', done));
  php(`update_post_meta(${id['p-other']},'probe_link','http://127.0.0.1:${other.address().port}/');return 1;`);
  await wpAsync('eval', `OpenPlug\\Cache\\purge_all();OpenPlug\\Cache\\preload();`);
  other.close();
  check('copies in advance stay on the site', outside === 0 && (await state('/p-plain/')) === 'hit', outside);

  await kept('/p-plain/');
  await admin.post('/wp-admin/admin.php?page=mine', { color: `red${Date.now()}` });
  check('a page of settings that saves by itself clears', (await state('/p-plain/')) === 'miss');
  await kept('/p-plain/');
  php("wp_set_current_user(0);update_option('mine_color','x');return 1;");
  check('what a plugin notes while the site works does not', (await state('/p-plain/')) === 'hit');
  php("update_option('woocommerce_currency','USD');delete_option('mine_color');return 1;");
  check('the currency of the shop does', (await state('/p-plain/')) === 'miss');
  php("delete_option('woocommerce_currency');return 1;");

  // Files that disappear, and pages that must not be kept without the plugin.
  rmSync(cache, { recursive: true });
  php("delete_transient('openplug_cache_heal');return 1;");
  await guest.open('/');
  check('a wiped cache folder comes back', await kept('/p-plain/'));
  check('closed to visitors on Apache', existsSync(`${cache}/.htaccess`) && /denied/.test(readFileSync(`${cache}/.htaccess`, 'utf8')));
  writeFileSync(`${content}/advanced-cache.php`, readFileSync(`${content}/advanced-cache.php`, 'utf8').replaceAll('/engine.php', '/moved.php'));
  await settle();
  php("delete_transient('openplug_cache_heal');return 1;");
  await guest.open('/p-other/');
  await settle();
  check('a site moved to another folder', (await state('/p-plain/')) !== null);
  php("OpenPlug\\Cache\\purge_all();$GLOBALS['wpdb']->query(\"UPDATE {$GLOBALS['wpdb']->options} SET option_value='a:0:{}' WHERE option_name='active_plugins'\");wp_cache_flush();return 1;");
  check('nothing is kept while the plugin is not active', !(await kept('/p-plain/')));
  php("update_option('active_plugins',array('openplug-cache/openplug-cache.php'));return 1;");
  // Pages being made and visits under way when the cache is turned off.
  await admin.save(PAGE, 'openplug_cache', { on: 1 });
  const last = guest.open('/p-slow/');
  await new Promise((done) => setTimeout(done, 400));
  await admin.save(PAGE, 'openplug_cache', { on: null });
  await last;
  check('a page under way does not bring the folder back', !existsSync(cache));
  // This one still believes it is on.
  writeFileSync(`${content}/mu-plugins/openplug-cache-probe.php`, "<?php add_filter( 'option_openplug_cache', function () { return array( 'on' => 1 ); } );");
  await guest.open('/');
  check('visits under way do not turn it on again', !existsSync(`${content}/advanced-cache.php`) && !existsSync(cache));
  cleanUp();
  await admin.save(PAGE, 'openplug_cache', { on: 1 });
}
