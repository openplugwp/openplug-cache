// The one button, the private trial, the fonts, "Is this page fast?" and the check. Called by test.mjs, with the cache off.
import { existsSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { Browser, check, form, path, php, url } from './lib.mjs';
import { open } from './browser.mjs';
const PAGE = '/wp-admin/admin.php?page=openplug-cache';
const content = `${path}/wp-content`;
const dropin = `${content}/advanced-cache.php`;
const probe = `${content}/mu-plugins/openplug-cache-speed.php`;
const config = () => readFileSync(`${path}/wp-config.php`, 'utf8');
const settle = () => new Promise((done) => setTimeout(done, 3200));
export const cleanUp = () => rmSync(probe, { force: true });

// A site that behaves in the ways of the option "probe", and a Google of ours.
const PROBE = `<?php
$GLOBALS['probe'] = (array) get_option( 'probe', array() );
add_filter( 'pre_get_ready_cron_jobs', function ( $r ) { return probe( 'cron' ) ? array_filter( array_map( function ( $e ) { return array_intersect_key( $e, array( 'openplug_cache_job' => 1 ) ); }, array_filter( _get_cron_array(), function ( $t ) { return $t <= time(); }, ARRAY_FILTER_USE_KEY ) ) ) : $r; }, 20 );
function probe( $n ) { return $GLOBALS['probe'][ $n ] ?? ''; }
add_filter( 'pre_http_request', function ( $r, $args, $url ) {
	$host = parse_url( $url, PHP_URL_HOST );
	$answer = function ( $body, $type, $code = 200 ) { return array( 'headers' => array( 'content-type' => $type ), 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null ); };
	if ( in_array( $host, array( 'fonts.googleapis.com', 'fonts.gstatic.com' ), true ) ) {
		update_option( 'probe_asked', array_merge( (array) get_option( 'probe_asked', array() ), array( $url . ' ' . $args['user-agent'] . ' ' . wp_json_encode( $args['headers'] ) ) ), false );
		if ( 'down' === probe( 'google' ) ) { return new WP_Error( 'http_request_failed', 'cURL error 28: too slow' ); }
		if ( false !== strpos( $url, 'Missing' ) ) { return $answer( 'no', 'text/html', 400 ); }
		if ( 'fonts.googleapis.com' === $host ) {
			$file = 'evil' === probe( 'google' ) ? 'https://evil.example/x.woff2' : 'https://fonts.gstatic.com/s/inter/v1/' . md5( $url ) . '.woff2';
			return $answer( "/* latin */\\n@font-face {\\n  font-family: 'Inter';\\n  font-style: normal;\\n  font-weight: 100 900;\\n  font-display: swap;\\n  src: url($file) format('woff2');\\n  unicode-range: U+0000-00FF, U+0131;\\n}\\n.x{background:url(https://evil.example/pixel.gif)}\\n.material-icons { font-family: 'Material Icons'; font-size: 24px; }", 'text/css; charset=utf-8' );
		}
		if ( 'php' === probe( 'google' ) ) { return $answer( '<?php echo 1;', 'font/woff2' ); }
		if ( 'type' === probe( 'google' ) ) { return $answer( 'wOF2xxxx', 'text/html' ); }
		if ( 'big' === probe( 'google' ) ) { return $answer( 'wOF2' . str_repeat( 'x', 5 * MB_IN_BYTES ), 'font/woff2' ); }
		return $answer( 'wOF2' . $url, 'font/woff2' );
	}
	if ( probe( 'closed' ) && false !== strpos( home_url(), $host ) ) { return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' ); }
	return $r;
}, 10, 3 );
add_action( 'template_redirect', function () {
	if ( 'breaks' === probe( 'site' ) && defined( 'OPENPLUG_CACHE_RUN' ) ) { status_header( 500 ); exit( 'broken' ); }
	if ( 'none' === probe( 'site' ) ) { define( 'DONOTCACHEPAGE', true ); }
	if ( 'slow' === probe( 'site' ) ) { usleep( 300000 ); }
	if ( 'cookie' === probe( 'site' ) ) { setcookie( 'probe_visitor', '1' ); }
	if ( 'banner' === probe( 'site' ) ) { add_action( 'wp_footer', function () { echo '<p id="answer">[' . ( isset( $_COOKIE['cookie_notice_accepted'] ) || isset( $_COOKIE['my_country'] ) ? 'yes: tracker.js' : 'no answer' ) . ']</p>'; } ); }
}, 0 );
add_action( 'wp_head', function () { echo probe( 'head' ); } );
`;

export async function speed(admin) {
  const guest = new Browser();
  const before = config();
  const option = () => php("return get_option('openplug_cache');");
  const set = (values) => php(`update_option('probe',json_decode(base64_decode('${Buffer.from(JSON.stringify(values)).toString('base64')}'),true));return 1;`);
  const job = () => php('return OpenPlug\\Cache\\job();');
  const state = async (target, browser = guest, options) => (await browser.open(target, options)).headers.get('x-opspeed');
  const clean = () => config() === before && !existsSync(dropin) && !existsSync(`${content}/cache/openplug-cache`);
  writeFileSync(probe, PROBE);
  set({ site: 'slow' });
  await settle();
  const press = async (label, find = 'openplug_cache_job', page = PAGE) => {
    const { text } = await admin.open(page);
    const part = [...text.matchAll(/<form\b[^>]*>[\s\S]*?<\/form>/gi)].map((m) => m[0]).find((f) => f.includes(find) && f.includes(`>${label}<`));
    if (!part) throw new Error(`no button "${label}" -- ${text.match(/<h2>[\s\S]*?<\/h2>/g)}`);
    const button = [...part.matchAll(/<button\b[^>]*>[^<]*/g)].map((m) => m[0]).find((b) => b.endsWith(`>${label}`));
    const name = button.match(/ name="([^"]+)" value="([^"]+)"/);
    return admin.follow(await admin.post('/wp-admin/admin-post.php', [...form(part, find), ...(name ? [[name[1], name[2]]] : [])]));
  };
  // Without JavaScript: "Go on" until it ends.
  const goOn = async () => { let page; for (let i = 0; i < 12 && job().state === 'running'; i++) page = await press('Go on'); return (page ?? await admin.open(PAGE)).text; };

  // First steps, and the one button.
  php("delete_option('openplug_cache');delete_option('openplug_cache_speed');delete_option('openplug_cache_check');OpenPlug\\Cache\\settings()->begin();return 1;");
  let page = await admin.open(PAGE);
  check('first steps: one button', page.text.includes('openplug-setup') && page.text.includes('Make my site faster') && page.text.includes('Try it privately first'));
  check('nothing on before it', clean() && !option().on);
  page = await admin.follow(await admin.post('/wp-admin/admin-post.php', form(page.text, 'openplug-cache-setup')));
  check('the button shows the work', page.text.includes('data-openplug-job') && page.text.includes('Making your site faster') && !page.text.includes('openplug-setup'));
  let text = await goOn();
  check('one button: it is on', option().on === 1 && option().preload === 1 && existsSync(dropin) && config().includes('// OPSpeed'), JSON.stringify(job()));
  check('one button: before and after', /Ready\. Your server took [\d.]+ s to send a page, now it takes/.test(text) && text.includes('openplug-status openplug-good'), text.match(/notice-\w+ inline[\s\S]{0,300}/)?.[0]);
  const measured = Object.values(php("return OpenPlug\\Cache\\speed()['pages'];"));
  check('times of real visits', measured.length > 0 && measured[0].before > 0.3 && measured[0].after > 0 && measured[0].after < measured[0].before, JSON.stringify(measured));
  check('said once', !(await admin.open(PAGE)).text.includes('Ready. Your server'));
  check('no browser rules where nobody reads them', option().browser !== 1);
  check('no page of the timing is left behind', (await state('/?openplug-speed=x')) === 'skip');
  text = JSON.stringify(php("return apply_filters('openplug_weekly',array());"));
  check('weekly summary', /ready for your visitors/.test(text) && /Without a copy it takes/.test(text), text);
  check('Site Health', php("return OpenPlug\\Cache\\health_test()['status'];") === 'good');
  check('Home says it', (await admin.open('/wp-admin/admin.php?page=openplug')).text.includes('Visitors get ready-made pages'));

  // The check: never green without having looked.
  await admin.save(`${PAGE}&tab=settings`, 'openplug_cache', { hours: 12 });
  page = await admin.open(PAGE);
  check('after a change, not green until checked', page.text.includes('not checked yet') && page.text.includes('data-openplug-check') && !page.text.includes('openplug-status openplug-good'));
  php("do_action('openplug_cache_check');return 1;");
  check('the planned check looks', (await admin.open(PAGE)).text.includes('openplug-status openplug-good'));
  set({ site: 'cookie' });
  php("OpenPlug\\Cache\\purge_all();do_action('openplug_cache_check');return 1;");
  text = (await admin.open(PAGE)).text;
  check('says when no page can be kept, and why', text.includes('No page can be kept ready') && text.includes('probe_visitor') && text.includes('openplug-status openplug-warning'));
  set({ closed: 1 });
  php("do_action('openplug_cache_check');return 1;");
  text = (await admin.open(PAGE)).text;
  check('says when it cannot look, with the other way', text.includes('We could not look at your site') && text.includes('Check with my browser'));
  set({ site: 'slow' });
  php("OpenPlug\\Cache\\purge_all();do_action('openplug_cache_check');return 1;");

  // Who asks why. Only us.
  check('nobody else is told why', (await guest.open('/?a=1')).headers.get('x-opspeed-why') === null && (await guest.open('/?a=1', { headers: { 'x-opspeed-ask': `${Math.floor(Date.now() / 1000)}.x` } })).headers.get('x-opspeed-why') === null);
  const look = (address) => php(`$l=OpenPlug\\Cache\\look_at('${address}');unset($l['page']);return array($l,OpenPlug\\Cache\\verdict($l+array('page'=>array())));`);
  let [seen, said] = look(`${url}/`);
  check('a fast page', seen.state === 'hit' && said.state === 'good', JSON.stringify([seen, said]));
  [seen, said] = look(`${url}/?color=red`);
  check('a parameter is named', seen.why === 'query:color' && said.text.includes('color') && said.url.includes('tab=settings'), JSON.stringify([seen, said]));
  const members = php("return get_permalink(wp_insert_post(array('post_type'=>'page','post_status'=>'publish','post_title'=>'Members','post_password'=>'x')));");
  [seen, said] = look(members);
  check('a page with a password', seen.why === 'password' && said.text.includes('password'), JSON.stringify(seen));
  [seen, said] = look(`${url}/nothing-here/`);
  check('a page that is not there', said.text.includes('no page at this address') && said.state === 'warning', JSON.stringify([seen, said]));

  // From the bar at the top.
  const bar = (await admin.open('/')).text;
  const nonce = bar.match(/openplugCachePage = \{[^\n]*?"nonce":"(\w+)"/)?.[1];
  check('in the bar, for who runs the site', bar.includes('Is this page fast?') && nonce && !(await guest.open('/')).text.includes('openplugCachePage'));
  const answer = async (fields, browser = admin) => { const r = await browser.post('/wp-admin/admin-ajax.php', { action: 'openplug_cache_page', _wpnonce: nonce, page: `${url}/`, ...fields }); try { return JSON.parse(r.text); } catch { return r.text; } };
  check('the answer', (await answer({})).data?.state === 'good');
  check('only pages of this site', (await answer({ page: 'http://127.0.0.1:1/' })).success === false);
  check('not for others', [0, -1, '0', '-1'].includes(await answer({}, guest)) || !(await answer({}, guest)).success);
  await state('/'); const other = members.replace(url, '');
  const hello = php('return get_permalink(1);').replace(url, '');
  await state(hello); await state('/');
  check('a new copy of this page only', (await answer({ what: 'one' })).data?.note.includes('this is the new one') && (await state(hello)) === 'hit', other);
  await answer({ what: 'all' });
  check('and of every page', (await state(hello)) === 'miss');
  page = await admin.open(`${PAGE}&look=${encodeURIComponent(`${url}${hello}`)}`);
  check('without JavaScript, on the page of the plugin', page.text.includes('Yes, your server answers at once'));

  // Answers to a cookie banner, and countries: right for one visitor, never the copy of everybody.
  set({ site: 'banner' });
  for (const cookie of ['cookie_notice_accepted=true', 'my_country=IT']) {
    php('OpenPlug\\Cache\\purge_all();return 1;');
    page = await guest.open('/', { headers: { cookie } });
    check(`${cookie}: gets a right page`, page.text.includes('[yes: tracker.js]'));
    page = await guest.open('/');
    check(`${cookie}: and nobody else`, page.text.includes('[no answer]') && page.headers.get('x-opspeed') === 'miss' && (await state('/')) === 'hit');
  }
  check('chosen currency: a fresh page', (await state('/', guest, { headers: { cookie: 'woocommerce_multicurrency_x=EUR' } })) === 'skip');
  check('the answer to our own banner changes nothing', (await state('/', guest, { headers: { cookie: 'openplug_consent=x' } })) === 'hit');

  // The button, when it cannot work: everything goes back.
  const off = async () => { await admin.save(`${PAGE}&tab=settings`, 'openplug_cache', { on: null, preload: null }); await settle(); };
  await off();
  check('off again', clean());
  const failed = async (name, mode, expected) => {
    set(mode);
    await press('Make my site faster');
    text = await goOn();
    check(`${name}: goes back`, clean() && !option().on && !option().preload && job().state === 'failed', JSON.stringify([clean(), option(), job()]));
    check(`${name}: and says it`, expected.every((words) => text.includes(words)), text.match(/notice-error inline[\s\S]{0,500}/)?.[0]);
    await settle();
  };
  await failed('a site that breaks', { site: 'breaks' }, ['did not answer as it should', 'as it was before']);
  await failed('no page can be kept', { site: 'none' }, ['None of the pages we tried can be kept ready', 'A plugin asks to make this page new', 'as it was before']);
  set({ site: 'slow' });
  writeFileSync(dropin, '<?php // Another cache\n');
  await press('Make my site faster');
  text = await goOn();
  check('another cache: nothing changes', config() === before && readFileSync(dropin, 'utf8') === '<?php // Another cache\n' && !option().on && text.includes('Nothing has changed') && text.includes('Go to Plugins'), text.match(/notice-error inline[\s\S]{0,400}/)?.[0]);
  rmSync(dropin);
  const strict = before.replace('<?php', '<?php\ndeclare(strict_types=1);');
  writeFileSync(`${path}/wp-config.php`, strict);
  await settle();
  await press('Make my site faster');
  text = await goOn();
  check('wp-config.php we cannot change: the line to add', config() === strict && !existsSync(dropin) && text.includes('Nothing has changed') && text.includes('define( &#039;WP_CACHE&#039;, true );'), text.match(/notice-error inline[\s\S]{0,900}/)?.[0]);
  writeFileSync(`${path}/wp-config.php`, before);
  await settle();
  // Stopped half way.
  await press('Make my site faster');
  await press('Stop');
  check('stopped: nothing has changed', clean() && job().state === 'stopped' && !option().on);

  // Closed page: the site goes on by itself.
  await press('Make my site faster');
  set({ site: 'slow', cron: 1 });
  php("wp_clear_scheduled_hook('openplug_cache_job');wp_schedule_single_event(time()-5,'openplug_cache_job');return 1;");
  await guest.open('/wp-cron.php');
  for (let i = 0; i < 40 && job().state === 'running'; i++) { await new Promise((done) => setTimeout(done, 1000)); if (i === 25) { php("wp_clear_scheduled_hook('openplug_cache_job');wp_schedule_single_event(time()-5,'openplug_cache_job');return 1;"); await guest.open('/wp-cron.php'); } }
  check('with the page closed it goes on by itself', job().state === 'done' && option().on === 1 && php("return wp_next_scheduled('openplug_cache_job');") === false, JSON.stringify(job()));
  set({ site: 'slow' });
  await off();

  // The private trial.
  const start = (await admin.open(PAGE)).text.match(/href="([^"]*openplug_cache_trial[^"]*)"/)[1];
  page = await admin.follow(await admin.open(start));
  check('trial: the bar', page.text.includes('id="openplug-cache-trial"') && page.text.includes('Visitors will get this page ready-made') && page.text.includes('Switch on for everybody') && page.text.includes('Leave it off'), page.text.match(/openplug-cache-trial"[\s\S]{0,200}/)?.[0]);
  check('trial: as a visitor, never kept', !page.text.includes('id="wpadminbar"') && /no-store/.test(page.headers.get('cache-control')));
  check('trial: nothing for the others', !(await guest.open('/')).text.includes('openplug-cache-trial') && clean());
  check('trial: the dashboard stays', (await admin.open('/wp-admin/')).status === 200 && (await admin.open(PAGE)).text.includes('Your private trial is on'));
  const draft = php("return wp_insert_post(array('post_title'=>'Draft','post_content'=>'Only mine','post_status'=>'draft'));");
  check('trial: drafts can be seen', (await admin.open(`/?p=${draft}&preview=true`)).text.includes('Only mine'));
  check('trial: a page that will not be kept says so', (await admin.open(members)).text.includes('It asks for a password'));
  const reply = (html, value) => admin.post('/wp-admin/admin-post.php', [...form(html, 'openplug_cache_trial'), ['answer', value]]);
  check('trial: not without the right code', (await guest.post('/wp-admin/admin-post.php', { action: 'openplug_cache_trial', answer: 'yes' })).status !== 200 || !option().on);
  page = await admin.follow(await reply(page.text, 'no'));
  check('trial: left off', page.text.includes('nothing has changed') && clean() && (await admin.open('/')).text.includes('id="wpadminbar"'));
  page = await admin.follow(await admin.open(start));
  page = await admin.follow(await reply(page.text, 'yes'));
  check('trial: switched on goes through the same checks', page.text.includes('data-openplug-job'));
  await goOn();
  check('trial: on for everybody', option().on === 1 && (await state('/')) !== null && (await admin.open('/')).text.includes('id="wpadminbar"'));

  // Fonts.
  const list = 'https://fonts.googleapis.com/css2?family=Inter:wght@100..900&display=swap';
  const head = `<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link rel="stylesheet" id="f" href="${list.replace('&', '&#038;')}" media="all">`;
  const folder = php('return OpenPlug\\Cache\\fonts_place()[0];');
  set({ head });
  php("OpenPlug\\Cache\\purge_all();delete_option('probe_asked');return 1;");
  await press('Look for fonts from Google');
  text = await goOn();
  check('fonts: found, by name', text.includes('They come from Google: <strong>Inter</strong>') && php("return get_option('probe_asked');") === false);
  check('fonts: nothing changes by looking', (await guest.open('/')).text.includes('fonts.googleapis.com/css2'));
  for (const [google, words] of [['down', 'could not reach Google'], ['php', 'not a font'], ['type', 'not a font'], ['big', 'too big'], ['evil', 'not a font']]) {
    set({ head, google });
    await press('Copy them to my site');
    text = await goOn();
    check(`fonts, ${google}: refused, still from Google`, text.includes(words) && text.includes('Nothing has changed') && !option().fonts && !php(`return (bool)glob('${folder}/*.{css,woff2}',GLOB_BRACE);`), text.match(/notice-error inline[\s\S]{0,300}/)?.[0]);
  }
  set({ head });
  php("delete_option('probe_asked');return 1;");
  await press('Try it privately first', 'openplug_cache_job');
  await goOn();
  page = await admin.open('/');
  check('fonts, trial: only for who tries', page.text.includes('come from your site') && !page.text.includes('fonts.googleapis.com') && (await guest.open('/')).text.includes('fonts.googleapis.com'), page.text.match(/openplug-cache-trial" role[\s\S]{0,100}/)?.[0]);
  page = await admin.follow(await reply(page.text, 'yes'));
  text = await goOn();
  page = await guest.open('/');
  const sheet = page.text.match(/href="(\/[^"]*openplug-fonts\/\w+\.css)"/)?.[1];
  check('fonts: from the site, without hints of Google', option().fonts === 1 && sheet && !/fonts\.(googleapis|gstatic)/.test(page.text), page.text.match(/<link[^>]*font[^>]*>/g));
  check('fonts: in the copy too', (await guest.open('/')).headers.get('x-opspeed') === 'hit' && (await guest.open('/')).text.includes(sheet));
  const css = await guest.open(sheet ?? '/x');
  check('fonts: only what belongs to a font', css.status === 200 && css.text.includes("font-family:'Inter'") && css.text.includes('.material-icons{') && !css.text.includes('evil') && !css.text.includes('https:'), css.text);
  const file = await guest.open(`${sheet?.replace(/[^/]+$/, '')}${css.text.match(/url\((\w+\.woff2)\)/)?.[1]}`);
  check('fonts: the file arrives', file.status === 200 && file.text.startsWith('wOF2'));
  const asked = php("return get_option('probe_asked');");
  check('fonts: Google is asked once, and not told who asks', asked.length === 2 && !asked.some((a) => a.includes('openplug') || a.includes('WordPress')), JSON.stringify(asked));
  await admin.save(`${PAGE}&tab=settings`, 'openplug_cache', { hours: 24 });
  check('fonts: saving the settings leaves them', option().fonts === 1 && (await guest.open('/')).text.includes(sheet));
  check('fonts: said', text.includes('no longer ask Google'), text.match(/notice-\w+ inline[\s\S]{0,300}/)?.[0]);
  set({ head: `${head}<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Missing"><style>@import url("${list}");a{color:red}</style><script>WebFontConfig={}</script>` });
  php('OpenPlug\\Cache\\purge_all();return 1;');
  page = await guest.open('/');
  check('fonts: one without a copy stays, the hints too', page.text.includes('family=Missing') && page.text.includes('rel="preconnect"') && page.text.includes(`@import url("${sheet}")`), page.text.match(/@import[^;]*;/)?.[0]);
  await press('Look again');
  text = await goOn();
  check('fonts: a new one is offered', text.includes('They come from Google: <strong>Missing</strong>') && text.includes('Copy these too') && text.includes('Web Font Loader'));
  await press('Copy these too');
  text = await goOn();
  check('fonts: what cannot be copied is said, not hidden', text.includes('Google does not give this font') && !text.includes('no longer ask Google') && option().fonts === 1);
  set({ head });
  await press('Go back to Google', 'openplug_cache_fonts');
  check('fonts: one button goes back', !option().fonts && (await guest.open('/')).text.includes('fonts.googleapis.com/css2') && existsSync(folder));
  php("do_action('openplug_cache_fonts_gone');return 1;");
  check('fonts: a day later the copies go', !existsSync(folder));

  // In a real browser.
  await off();
  const chrome = await open();
  if (chrome) {
    try {
      await chrome.go('/wp-login.php');
      await chrome.run(`document.querySelector('#user_login').value='admin';document.querySelector('#user_pass').value='admin';document.querySelector('#loginform').submit();1`);
      await new Promise((done) => setTimeout(done, 2500));
      const until = async (expression, seconds = 60) => { for (let i = 0; i < seconds * 4; i++) { if (await chrome.run(expression) === true) return true; await new Promise((done) => setTimeout(done, 250)); } return false; };
      for (const [name, mode] of [['server', { site: 'slow' }], ['browser', { site: 'slow', closed: 1 }]]) {
        set(mode);
        await chrome.go(PAGE);
        await chrome.run(`[...document.querySelectorAll('button')].find(b=>b.textContent==='Make my site faster').click();1`);
        check(`browser: the button works by itself (${name})`, await until(`document.body.innerText.includes('Ready. Your server')&&!!document.querySelector('.openplug-good')`) && option().on === 1 && php('return OpenPlug\\Cache\\speed();').by === name, await chrome.run('document.querySelector(".openplug").innerText.slice(0,700)'));
        chrome.asked.length = 0;
        await new Promise((done) => setTimeout(done, 2500));
        check(`browser: then the page rests (${name})`, chrome.asked.length === 0, chrome.asked);
        if (name === 'server') await off();
      }
      set({ site: 'slow' });
      await admin.save(`${PAGE}&tab=settings`, 'openplug_cache', { hours: 10 });
      await chrome.go(PAGE);
      check('browser: checks when it is open', await until(`!!document.querySelector('.openplug-good')`, 20));
      await chrome.go('/');
      const dialog = `document.querySelector('body > div:last-of-type')`;
      const inside = `[...document.querySelectorAll('div')].find(d=>d.shadowRoot?.querySelector('.weight')).shadowRoot`;
      await chrome.press('#wp-admin-bar-openplug-cache > a');
      check('browser: is this page fast?', await until(`${inside}.querySelector('.answer.good')!==null`, 20) && await chrome.run(`${inside}.querySelector('dialog').open&&/files\\./.test(${inside}.querySelector('.weight').innerText)`) === true, await chrome.run(`${inside}.querySelector('dialog').innerText`) ?? dialog);
      await chrome.run(`${inside}.querySelector('.clear').click();1`);
      check('browser: a new copy, and it says so', await until(`!${inside}.querySelector('.note').hidden`, 20));
      await chrome.key('Escape', 27);
      check('browser: Escape closes it', await chrome.run(`${inside}.querySelector('dialog').open`) === false);
      check('browser: no errors', chrome.errors.length === 0, chrome.errors);
    } finally { await chrome.close(); }
  } else await admin.save(`${PAGE}&tab=settings`, 'openplug_cache', { on: 1 });

  set({});
  cleanUp();
  php("delete_option('probe');delete_option('probe_asked');return 1;");
  await off();
}
