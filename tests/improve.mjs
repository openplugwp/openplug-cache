// What changes a page while it is sent, in a real browser: services that start later, videos on click, only the styles it
// needs. Called by test.mjs, with the cache on.
import { rmSync, writeFileSync } from 'node:fs';
import { open } from './browser.mjs';
import { Browser, check, path, php } from './lib.mjs';
const probe = `${path}/wp-content/mu-plugins/openplug-cache-improve.php`;
const pause = (time) => new Promise((done) => setTimeout(done, time));
export const cleanUp = () => rmSync(probe, { force: true });
const CHAT = 'https://embed.tawk.to/abc/default';
const PIXEL = 'https://connect.facebook.net/en_US/fbevents.js';

export async function improve() {
  const page = await open();
  if (!page) return;
  try {
    // Nothing leaves the server either: a cover that does not come is only a cover without its picture.
    writeFileSync(probe, `<?php
add_action( 'wp_head', function () { echo '<script async src="${CHAT}"></script><script>addEventListener("DOMContentLoaded",()=>{const s=document.createElement("script");s.src="${PIXEL}";document.head.append(s)})</script>'; } );
add_filter( 'pre_http_request', function ( $r, $a, $u ) { return 0 === strpos( $u, home_url() ) ? $r : new WP_Error( 'no', 'no' ); }, 10, 3 );`);
    const link = php(`OpenPlug\\Cache\\settings()->update(array('late'=>1,'frames'=>1,'styles'=>1));return get_permalink(wp_insert_post(array('post_type'=>'page','post_title'=>'Improved','post_status'=>'publish','post_content'=>'<!-- wp:html --><h2 id="top">Hello</h2><iframe id="film" title="My film" width="560" height="315" src="https://www.youtube.com/embed/abcdefgh"></iframe><form><input type="text"><button>Go</button></form><!-- /wp:html -->')));`);
    await pause(3200);
    const state = async () => (await new Browser().open(link)).headers.get('x-opspeed');
    await state();
    check('improved pages are kept', (await state()) === 'hit');
    const asked = (piece) => page.asked.filter((address) => address.includes(piece)).length;
    await page.go(link, 1000);
    check('later: nothing starts before the visitor moves', asked('tawk.to') === 0 && asked('facebook') === 0, page.asked);
    check('videos on click: a cover, and nothing is asked', asked('youtube') === 0 && await page.run(`document.querySelector('#film').contentDocument.body.innerText.includes('Play the video')`) === true, page.asked);
    await page.run(`dispatchEvent(new Event('scroll'));1`);
    await pause(500);
    check('later: each starts once', asked(CHAT) === 1 && asked(PIXEL) === 1, page.asked);
    await page.run(`document.querySelector('#film').contentDocument.querySelector('a').click();1`);
    await pause(500);
    check('videos on click: it plays when pressed', page.asked.some((address) => address.includes('youtube.com/embed/abcdefgh?autoplay=1')), page.asked);
    // The page with only what we wrote in it, and with the complete files.
    const look = (what) => page.run(`(()=>{document.querySelectorAll('style[data-openplug-own]').forEach(s=>{const l=s.nextElementSibling;s.disabled=${what === 'whole'};if(l&&l.tagName==='LINK')l.disabled=${what === 'ours'}});return JSON.stringify([...document.body.querySelectorAll('*')].map(e=>{const s=getComputedStyle(e);return [e.tagName,...['display','color','background-color','font-size','margin','padding','width','border'].map(p=>s.getPropertyValue(p))].join()}))})()`);
    const count = await page.run(`document.querySelectorAll('style[data-openplug-own]').length`);
    check('only the styles it needs: the page looks the same', count > 0 && await look('whole') === await look('ours'), count);
    check('and the complete ones came', await page.run(`document.querySelectorAll('link[data-openplug-media]').length`) === 0);

    // What a visitor has seen or wished for in the shop.
    const seen = async (cookie) => (await new Browser().open(link, { headers: { cookie } })).headers.get('x-opspeed');
    for (const cookie of ['woocommerce_recently_viewed=12', 'yith_wcwl_session_x=1']) {
      php('OpenPlug\\Cache\\purge_all();return 1;');
      check(`${cookie}: the page of who has it is not for the others`, (await seen(cookie)) === 'miss' && (await state()) === 'miss' && (await state()) === 'hit');
    }
    check('no errors', page.errors.length === 0, page.errors);
  } finally {
    await page.close();
    cleanUp();
    php(`OpenPlug\\Cache\\settings()->update(array('late'=>0,'frames'=>0,'styles'=>0));OpenPlug\\Cache\\delete_covers();return 1;`);
  }
}
