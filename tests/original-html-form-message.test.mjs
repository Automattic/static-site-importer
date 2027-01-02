/** What became of a message is seen on a kept design, whatever its script writes or hides when the page starts. */
import assert from 'node:assert/strict';
import test, { after, before } from 'node:test';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { chromium } from 'playwright';

const theme = 'includes/original-html-theme/';
const php = ( words ) =>
	JSON.parse( execFileSync( 'php', [ '-r', `
		define( 'ABSPATH', __DIR__ );
		$heads = array(); $inline = '';
		function add_action( $name, $run, $priority = 10 ) { global $heads; if ( 'wp_head' === $name ) $heads[ $priority ] = $run; }
		function add_filter() {}
		function __( $text ) { return $text; }
		function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
		function wp_add_inline_script( $name, $code ) { global $inline; $inline = $code; }
		eval( 'namespace Automattic\\\\Jetpack\\\\Forms\\\\ContactForm; class Contact_Form {}' );
		function shortcode_exists() { return true; }
		function esc_html( $text ) { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8', false ); }
		function esc_js( $text ) { return $text; }
		class WP_HTML_Tag_Processor { public function __construct( $html ) {} public function next_tag() { return false; } }
		require '${ theme }forms.php';
		imported_design_put_message( '<form>', $argv[1] );
		ksort( $heads ); ob_start(); foreach ( $heads as $run ) $run();
		echo json_encode( array( ob_get_clean(), $inline ) );
	`, words ], { encoding: 'utf8' } ) );
const file = readFileSync( `${ theme }message.js`, 'utf8' );
const kinds = { thanks: [ 'Thank you. Your message was sent.' ], error: [ 'Name &amp; address is required.' ] };
const plain = ( words ) => words.replace( '&amp;', '&' );
const scripts = Object.fromEntries( Object.entries( kinds ).map( ( [ kind, [ words ] ] ) => [ kind, php( words ) ] ) );
const note = 'Nothing is sent yet.';
/** Every case, some at a time. */
const all = async ( cases, run ) => {
	const left = [ ...cases ];
	await Promise.all( Array.from( { length: 6 }, async () => { while ( left.length ) { await run( ...left.shift() ); } } ) );
};
const pairs = ( ...lists ) => lists.reduce( ( made, list ) => made.flatMap( ( one ) => list.map( ( item ) => [ ...one, item ] ) ), [ [] ] );
let browser;
before( async () => { browser = await chromium.launch( { headless: true } ); } );
after( async () => { await browser.close(); } );

/** The form, and what the theme makes of it after sending: its line has the words, the fields what was written. */
const form = ( kind, { line = true } = {} ) => {
	const words = kind ? kinds[ kind ][ 0 ] : '';
	const said = line || kind ? `<p class="note" role="status"${ kind ? ' data-message' : '' }>${ words }</p>` : '';
	return `<form id="ask" data-send="wordpress"${ kind ? ' data-answered' : '' } method="post" action="/#ask"><input name="who" value="${ kind === 'error' ? 'Ada' : '' }"><select name="kind"><option>One<option${ kind === 'error' ? ' selected' : '' }>Two</select>${ said }<button type="button" id="clear">Clear</button><button id="send">Send</button></form>`;
};
const html = ( kind, design ) => {
	const [ head, inline ] = scripts[ kind || 'thanks' ];
	return `<!doctype html><meta name="viewport" content="width=device-width"><style>${ design.css || '' }</style>${ head }<body>${ design.body( form( kind, design ) ) }<script>const line=()=>document.querySelector('.note');${ design.script || '' }</script><script>${ file }</script><script>${ kind ? inline : '' }</script>`;
};
async function visit( kind, design, width = 390 ) {
	const page = await browser.newPage( { viewport: { width, height: width > 500 ? 900 : 700 } } );
	page.errors = [];
	page.on( 'pageerror', ( error ) => page.errors.push( error.message ) );
	await page.route( '**/*', ( route ) => route.fulfill( { contentType: 'text/html', body: html( route.request().method() === 'POST' || design.isBack ? kind : null, design ) } ) );
	await page.goto( 'http://design.test/' );
	return page;
}
/** The page as it is after sending, without having gone there. */
async function back( kind, design, time = 350 ) {
	const page = await visit( kind, { ...design, isBack: true } );
	await page.waitForTimeout( time );
	return page;
}
/** Every status line with words that is on the screen and not under anything. */
const seen = ( page ) =>
	page.evaluate( () => [ ...document.querySelectorAll( '[role=status]' ) ].filter( ( node ) => {
		const box = node.getBoundingClientRect();
		const top = document.elementFromPoint( box.x + 5, box.y + box.height / 2 );
		return node.textContent.trim() && top && node.contains( top );
	} ).map( ( node ) => node.textContent ) );
const low = ( inner ) => `<main style="padding-top:900px">${ inner }</main>`;

const at = {
	'at once': ( code ) => code,
	'on DOMContentLoaded': ( code ) => `document.addEventListener('DOMContentLoaded',()=>{${ code }})`,
	'on load': ( code ) => `window.addEventListener('load',()=>{${ code }})`,
	'on load, set late': ( code ) => `document.addEventListener('DOMContentLoaded',()=>window.addEventListener('load',()=>{${ code }}))`,
	'shortly after load': ( code ) => `window.addEventListener('load',()=>setTimeout(()=>{${ code }},150))`,
	'again and again': ( code ) => `setInterval(()=>{${ code }},40)`,
};
const ways = {
	text: `line().textContent='${ note }'`,
	markup: `line().innerHTML='<b>${ note }</b>'`,
	'a new line': `line().outerHTML='<p class="note" role="status">${ note }</p>'`,
	hidden: `line().hidden=true`,
	emptied: `line().textContent=''`,
};
for ( const [ kind, [ words ] ] of Object.entries( kinds ) ) {
	test( `the ${ kind } is seen, whatever the design writes there`, async () => {
		await all( pairs( Object.entries( at ), Object.entries( ways ) ), async ( [ when, wrapped ], [ way, code ] ) => {
			const page = await back( kind, { body: low, script: wrapped( code ) } );
			assert.deepEqual( await seen( page ), [ plain( words ) ], `${ way }, ${ when }` );
			assert.deepEqual( page.errors, [], `${ way }, ${ when }` );
			await page.close();
		} );
	} );
}

const thanks = kinds.thanks[ 0 ];
test( 'the line is the design\'s again once the visitor uses the form', async () => {
	const own = `${ at[ 'shortly after load' ]( ways.text ) };ask.addEventListener('input',()=>{line().textContent='Looks good.'});clear.onclick=()=>{line().textContent='Cleared.'}`;
	for ( const css of [ '', '.note:not(.on){display:none}' ] ) {
		const script = own + ( css ? `;ask.addEventListener('input',()=>line().classList.add('on'));clear.addEventListener('click',()=>line().classList.add('on'))` : '' );
		let page = await back( 'thanks', { body: low, script, css } );
		assert.deepEqual( await seen( page ), [ thanks ] );
		await page.locator( '[name=who]' ).pressSequentially( 'A' );
		assert.deepEqual( await seen( page ), [ 'Looks good.' ], `after a change ${ css }` );
		await page.close();
		page = await back( 'thanks', { body: low, script, css } );
		await page.locator( '#clear' ).click();
		assert.deepEqual( await seen( page ), [ 'Cleared.' ], `after a button ${ css }` );
		await page.close();
	}
} );

test( 'other scripts', async () => {
	for ( const [ name, design, expected ] of [
		[ 'one that acts by itself is not the visitor', { script: `ask.addEventListener('input',()=>{${ ways.text }});${ at[ 'shortly after load' ]( `ask.who.dispatchEvent(new Event('input',{bubbles:true}));clear.click();${ ways.text }` ) }` }, [ thanks ] ],
		[ 'one that shows the line later', { script: at[ 'shortly after load' ]( `line().classList.add('on');${ ways.text }` ), css: '.note:not(.on){display:none}' }, [ thanks ] ],
		[ 'one that insists does not stop the page', { script: `new MutationObserver(()=>{if(line().textContent!=='${ note }')line().textContent='${ note }'}).observe(ask,{childList:true,characterData:true,subtree:true});${ ways.text }` }, [ note, thanks ] ],
		[ 'one that fades the form in when it is scrolled to', { script: `new IntersectionObserver(e=>e.forEach(x=>x.isIntersecting&&ask.classList.add('in'))).observe(ask)`, css: '#ask{opacity:0;transition:opacity .2s}#ask.in{opacity:1}' }, [ thanks ] ],
	] ) {
		const page = await back( 'thanks', { body: low, ...design }, 900 );
		assert.deepEqual( await seen( page ), expected, name );
		await page.close();
	}
} );

// Forms that only the design's own buttons bring into view.
const review = '<div id="review" class="panel" hidden><p>Your words</p></div>';
const hide = { 'by hidden': [ 'hidden', 'n.hidden=!on' ], 'by a class': [ 'data-x', `n.classList.toggle('on',on)` ] };
const off = '.panel:not(.on)[data-x]{display:none}';
const popup = ( [ attribute, set ] ) => ( {
	css: `${ off }dialog{width:300px}dialog::backdrop{background:rgb(0 0 0/.7)}`,
	body: ( inner ) => `<main style="padding:900px 0"><button id="open">Write to us</button><button id="other">Hours</button></main><dialog id="box"><button class="close" aria-label="Close">×</button><div id="a" class="panel" ${ attribute }><p>Open all day</p></div><div id="contact" class="panel" ${ attribute }><h2>Contact</h2>${ inner }${ review }</div></dialog>`,
	script: `const put=(n,on)=>{${ set }};const go=id=>{for(const n of [a,contact])put(n,n.id===id);if(id==='contact')ask.reset();box.showModal()};document.getElementById('open').onclick=()=>go('contact');other.onclick=()=>go('a');document.querySelector('.close').onclick=()=>{box.close();put(a,false);put(contact,false)}`,
	open: [ '#open' ],
	close: '.close',
} );
const designs = {
	...Object.fromEntries( Object.entries( hide ).map( ( [ name, way ] ) => [ `a pop-up with panels hidden ${ name }`, popup( way ) ] ) ),
	'a pop-up made with a class': {
		css: '.pop{position:fixed;inset:0;background:rgb(0 0 0/.7);display:none}.pop.on{display:grid;place-items:center}.pop>div{background:#fff}',
		body: ( inner ) => `<main style="padding:900px 0"><button id="open">Write to us</button></main><div class="pop"><div><button class="close">×</button>${ inner }</div></div>`,
		script: `const pop=document.querySelector('.pop');document.getElementById('open').onclick=()=>{pop.classList.add('on');ask.who.value=''};document.querySelector('.close').onclick=()=>pop.classList.remove('on')`,
		open: [ '#open' ],
		close: '.close',
	},
	'tabs in a menu that slides in': {
		css: `${ off }.menu{position:fixed;inset:0 0 0 auto;width:320px;background:#fff;transform:translateX(100%);transition:transform .3s}.menu.on{transform:none}`,
		body: ( inner ) => `<main style="padding:900px 0"><a id="open" href="#menu">Menu</a></main><div class="menu"><button class="close">×</button><button role="tab" id="t1">Hours</button><button role="tab" id="t2">Contact</button><div class="panel on" data-x>Open all day</div><div class="panel" data-x>${ inner }</div></div>`,
		script: `const menu=document.querySelector('.menu'),panels=[...menu.querySelectorAll('.panel')];document.getElementById('open').onclick=e=>{e.preventDefault();menu.classList.add('on')};t1.onclick=()=>panels.forEach((n,i)=>n.classList.toggle('on',i===0));t2.onclick=()=>panels.forEach((n,i)=>n.classList.toggle('on',i===1));document.querySelector('.close').onclick=()=>{menu.classList.remove('on');t1.click()}`,
		open: [ '#open', '#t2' ],
		close: '.close',
	},
	'a part folded to no height': {
		css: '.fold{max-height:0;overflow:hidden;transition:max-height .3s}.fold.on{max-height:600px}',
		body: ( inner ) => `<main style="padding:900px 0"><h3 id="open"><button>Contact</button></h3><div class="fold">${ inner }</div></main>`,
		script: `document.querySelector('#open button').onclick=()=>document.querySelector('.fold').classList.toggle('on')`,
		open: [ '#open button' ],
		close: '#open button',
	},
};
const isUsable = ( page ) => page.locator( '#send' ).evaluate( ( node ) => {
	node.scrollIntoView( { block: 'nearest' } );
	const box = node.getBoundingClientRect();
	return document.elementFromPoint( box.x + box.width / 2, box.y + box.height / 2 ) === node;
} );
for ( const [ name, design ] of Object.entries( designs ) ) {
	test( `sent from ${ name }`, async () => {
		await all( pairs( [ 390, 1300 ], [ true, false ], Object.entries( kinds ) ), async ( width, line, [ kind, [ words ] ] ) => {
			const where = `${ kind } at ${ width }${ line ? '' : ', no line of its own' }`;
			const page = await visit( kind, { ...design, line }, width );
			const openIt = async () => { for ( const step of design.open ) { await page.locator( step ).click(); await page.waitForTimeout( 350 ); } };
			await openIt();
			// Twice, as an error can come back.
			for ( let i = 0; i < 2; i++ ) {
				await page.locator( '[name=who]' ).fill( 'Ada' );
				await page.locator( 'select' ).selectOption( 'Two' );
				await Promise.all( [ page.waitForNavigation( { waitUntil: 'load' } ), page.locator( '#send' ).click() ] );
				// Nothing is opened again for the visitor. The words are on the page itself, and the form is where it was.
				await page.waitForTimeout( 1200 );
				assert.deepEqual( await seen( page ), [ plain( words ) ], where );
				assert.equal( await page.evaluate( () => document.querySelectorAll( 'dialog[open]' ).length ), 0, where );
				await page.locator( '[popover] button' ).click();
				assert.deepEqual( await seen( page ), [], where );
				await openIt();
				assert.ok( await isUsable( page ), `the form can be used: ${ where }` );
				if ( kind === 'error' ) {
					assert.equal( await page.evaluate( () => ask.kind.value ), 'Two', where );
				}
			}
			await page.locator( design.close ).click();
			await page.waitForTimeout( 350 );
			assert.deepEqual( await page.evaluate( () => [ document.querySelectorAll( 'dialog[open],.on:not(.panel)' ).length, document.querySelectorAll( '[popover]' ).length ] ), [ 0, 0 ], `closed: ${ where }` );
			await openIt();
			assert.ok( await isUsable( page ), `opened again: ${ where }` );
			assert.deepEqual( page.errors, [], where );
			await page.close();
		} );
	} );
}

// In these the words stand in the form itself, though it is beside something else.
const inside = [ 'a row beside words', 'a row beside words in a grid', 'a row beside words that set its width', 'lines below each other, beside words' ];
// As the theme prints them: what it adds stands at the end of the form.
const signup = ( kind ) => `<form id="ask"${ kind ? ' data-answered' : '' } method="post" action="/#ask"><input type="email" name="who"><button id="send">Sign me up</button>${ kind ? `<p data-message data-imported role="status">${ kinds[ kind ][ 0 ] }</p>` : '' }<span style="display:none" data-imported><input type="hidden" name="contact-form-id" value="1"></span></form>`;
const layouts = {
	'a row': '#ask{display:flex;gap:8px}#ask input{flex:1;min-width:0}',
	'a row that may wrap': '#ask{display:flex;flex-wrap:wrap;gap:8px}#ask input{flex:1}',
	'a grid': '#ask{display:grid;grid-template-columns:1fr auto;gap:8px}',
	'a grid as wide as its words': '#ask{display:grid;grid-template-columns:auto auto;justify-content:start;gap:8px}',
	'a grid that flows in columns': '#ask{display:grid;grid-auto-flow:column;gap:8px}',
	'a grid of one column': '#ask{display:grid;gap:8px}',
	'a row beside words': '.panel{display:flex;align-items:center;gap:20px}h2{flex:1}#ask{display:flex;gap:8px;flex:1}#ask input{flex:1;min-width:0}',
	'a row beside words, with fields as high as those': '.panel{display:flex;gap:20px}h2{flex:1}#ask{display:flex;gap:8px;flex:1}#ask input{flex:1;min-width:0}',
	'a row beside words in a grid': '.panel{display:grid;align-items:center;grid-template-columns:1fr 1fr}#ask{display:flex;gap:8px}#ask input{flex:1;min-width:0}',
	'a row beside words that set its width': '.panel{display:flex;gap:20px;align-items:center;justify-content:space-between}#ask{display:flex;gap:8px}#ask input{width:90px}',
	'a row beside words, with fields that shrink': '.panel{display:flex;gap:20px}h2,#ask{flex:1;min-width:0}#ask{display:flex;gap:8px}#ask input{width:100%;min-width:0}',
	'lines below each other, beside words': '.panel{display:flex;gap:20px}#ask input,#ask button{display:block}',
	'lines below each other': '#ask input,#ask button{display:block;width:100%;box-sizing:border-box}',
};
for ( const [ name, css ] of Object.entries( layouts ) ) {
	test( `what became of a message stands on its own line: ${ name }`, async () => {
		// What lies outside the rounded panel can be scrolled to by the browser, not by the visitor.
		const design = { css: `body{margin:0}.panel{position:relative;overflow:hidden;border-radius:20px;padding:30px;margin:0 10px}.panel::after{content:"";position:absolute;left:0;top:100%;width:50px;height:600px}${ css }`, body: ( inner ) => `<main style="padding:900px 0"><section class="panel"><h2>Letters</h2>${ inner }</section></main>` };
		const look = ( page ) => page.evaluate( () => {
			const box = ( node ) => { const { top, bottom, width, height } = node.getBoundingClientRect(); return { top, bottom, width: Math.round( width ), height: Math.round( height ) }; };
			const panel = document.querySelector( '.panel' );
			const controls = [ ...ask.querySelectorAll( '[name=who],#send' ) ].map( box );
			const said = [ ...document.querySelectorAll( '[role=status]' ) ].filter( ( node ) => node.textContent.trim() ).map( ( node ) => ( { ...box( node ), text: node.textContent } ) );
			return { sizes: [ ...controls, { ...box( panel.querySelector( 'h2' ) ), height: 0 } ].map( ( { width, height } ) => [ width, height ] ), isApart: said.every( ( line ) => controls.every( ( one ) => line.top >= one.bottom - 1 || line.bottom <= one.top + 1 ) ), shift: [ panel.scrollTop, panel.scrollLeft ], said: said.map( ( { text } ) => text ), isInView: box( panel.querySelector( 'h2' ) ).top >= 0 };
		} );
		for ( const width of [ 390, 1300 ] ) {
			const before = await visit( null, { ...design, body: () => design.body( signup() ) }, width );
			const { sizes } = await look( before );
			await before.close();
			for ( const [ kind, [ words ] ] of Object.entries( kinds ) ) {
				const page = await visit( kind, { ...design, isBack: true, body: () => design.body( signup( kind ) ) }, width );
				await page.goto( 'http://design.test/?sent#ask' );
				await page.waitForTimeout( 500 );
				assert.deepEqual( await look( page ), { sizes, isApart: true, shift: [ 0, 0 ], said: [ plain( words ) ], isInView: true }, `${ kind } at ${ width }` );
				assert.deepEqual( await seen( page ), [ plain( words ) ], `${ kind } at ${ width }` );
				assert.equal( await page.locator( '#ask [role=status]' ).count() > 0 || ! inside.includes( name ), true, 'in the form' );
				assert.equal( await page.locator( '[popover]' ).count(), 0 );
				assert.deepEqual( page.errors, [] );
				await page.close();
			}
		}
	} );
}

test( 'the message goes whatever the design\'s script does, with what it added and with the names of all that is not secret', async () => {
	const fields = `<input name="who"><button type="submit" id="send">Send</button><span style="display:none" data-imported><input type="hidden" name="imported-design-form" value="f-who"><input type="hidden" name="imported-design-asked" disabled><input type="hidden" name="contact-form-id" value="1"></span>`;
	for ( const [ name, script ] of Object.entries( {
		'nothing': '',
		'its button cancels the click': `send.addEventListener('click',(e)=>{e.preventDefault();document.title='Sent!'})`,
		'the page cancels the click': `document.addEventListener('click',(e)=>{if(e.target.closest('#send'))e.preventDefault()},true)`,
		'it cancels the sending': `ask.addEventListener('submit',(e)=>e.preventDefault())`,
		'it hides a field': `document.forms.ask.who.style.display='none'`,
		'it adds fields': `ask.insertAdjacentHTML('beforeend','<input name="guest[]" value="Bo"><input name="guest[]" value="Cy"><input type="password" name="pin" value="1"><input name="card" autocomplete="cc-number" value="2"><input name="code" autocomplete="One-Time-Code" value="3"><input name="user" autocomplete="section-a username" value="4">')`,
		'it adds a password and sends by itself': `send.addEventListener('click',()=>{ask.insertAdjacentHTML('beforeend','<input type="password" name="pin" value="1">');ask.submit()});send.type='button'`,
		'it reads the fields itself': `send.type='button';send.addEventListener('click',()=>{ask.insertAdjacentHTML('beforeend','<input type="password" name="pin" value="1">');const all=new URLSearchParams();for(const field of ask.elements)if(field.name)all.append(field.name,field.value);fetch('/',{method:'POST',body:all})})`,
	} ) ) {
		const page = await browser.newPage();
		const sent = [];
		await page.route( '**/*', ( route ) => {
			if ( route.request().method() === 'POST' ) {
				sent.push( [ ...new URLSearchParams( route.request().postData() ) ].map( ( pair ) => pair.join( '=' ) ) );
			}
			return route.fulfill( { contentType: 'text/html', body: `<!doctype html>${ scripts.thanks[ 0 ] }<form id="ask" data-send="wordpress" method="post" action="/">${ fields }</form><script>${ script }</script>` } );
		} );
		await page.goto( 'http://design.test/' );
		await page.evaluate( () => ( document.forms.ask.who.value = 'Ada' ) );
		await page.locator( '#send' ).click();
		await page.waitForTimeout( 300 );
		// A secret is not among the names, and the server keeps the value of no field without them.
		const [ added, asked ] = {
			'it hides a field': [ [], '[["who"]]' ],
			'it adds fields': [ [ 'guest[]=Bo', 'guest[]=Cy', 'pin=1', 'card=2', 'code=3', 'user=4' ], '["who","guest[]","guest[]"]' ],
			'it adds a password and sends by itself': [ [ 'pin=1' ], '["who"]' ],
		}[ name ] || [ [], '["who"]' ];
		const ours = [ 'imported-design-form=f-who', 'contact-form-id=1', `imported-design-asked=${ asked }` ];
		assert.deepEqual( sent, [ name === 'it reads the fields itself' ? [ 'who=Ada', 'imported-design-form=f-who', 'imported-design-asked=', 'contact-form-id=1', 'pin=1' ] : [ 'who=Ada', ...added, ...ours ] ], name );
		await page.close();
	}
} );

test( 'a form nobody receives says so at every press, and the design\'s script does not get to thank', async () => {
	const words = 'Your message was not sent. This form cannot receive messages at the moment.';
	const said = 'Thanks, we got it!';
	const thank = `line().textContent='${ said }'`;
	const mark = `data-unsent="${ words }" data-unsent-close="Close"`;
	for ( const [ name, [ line, script, pop ] ] of Object.entries( {
		'on sending': [ '<p class="note" role="status"></p>', `ask.addEventListener('submit',(e)=>{e.preventDefault();${ thank }})` ],
		'on the click': [ '<p class="note" role="status">Ready</p>', `send.addEventListener('click',(e)=>{e.preventDefault();${ thank }})` ],
		'anywhere on the page': [ '<p class="note" role="status"></p>', `document.addEventListener('submit',(e)=>{e.preventDefault();${ thank }},true)` ],
		'in a line of more parts': [ '<div class="note" role="status"><b>Ready</b></div>', `ask.onsubmit=(e)=>{e.preventDefault();${ thank }}` ],
		'by opening the mail app': [ '<p class="note" role="status"></p>', `ask.onsubmit=(e)=>{e.preventDefault();location.href='mailto:a@example.com';${ thank }}` ],
		'with that commented out': [ '<p class="note" role="status"></p>', `ask.onsubmit=(e)=>{e.preventDefault();/* location.href='mailto:a@example.com'; */${ thank }}` ],
		'with that only for a ticked box': [ '<p class="note" role="status"></p>', `ask.onsubmit=(e)=>{e.preventDefault();if(document.querySelector('#copy:checked'))location.href='mailto:a@example.com';${ thank }}` ],
		'without a line': [ '', `ask.onsubmit=(e)=>{e.preventDefault();ask.hidden=true;document.title='${ said }'}` ],
		'in a pop-up': [ '', `pop.showModal()`, true ],
	} ) ) {
		const page = await browser.newPage();
		const posts = [];
		await page.route( '**/*', ( route ) => {
			if ( route.request().method() === 'POST' || route.request().url().includes( 'who=' ) ) {
				posts.push( 1 );
			}
			const ask = `<form id="ask" ${ mark }><input name="who" required>${ line }<button id="send">Send</button></form>`;
			return route.fulfill( { contentType: 'text/html', body: `<!doctype html>${ scripts.thanks[ 0 ] }<body>${ pop ? `<dialog id="pop">${ ask }</dialog>` : ask }<form id="sum"><button id="add">Add</button></form><script>const line=()=>document.querySelector('.note');sum.onsubmit=(e)=>{e.preventDefault();document.title='Added'};${ script }</script><script>${ file }</script>` } );
		} );
		await page.goto( 'http://design.test/' );
		await page.locator( '#send' ).click();
		assert.deepEqual( await seen( page ), line.includes( 'Ready' ) ? [ 'Ready' ] : [], `${ name }: a required field comes first` );
		await page.locator( '[name=who]' ).fill( 'Ada' );
		for ( const press of [ 1, 2, 3 ] ) {
			if ( press === 3 ) {
				await page.locator( '[name=who]' ).fill( 'Bo' );
			}
			await page.locator( '#send' ).click();
			await page.waitForTimeout( 150 );
			assert.deepEqual( ( await seen( page ) ).filter( ( text ) => text !== 'Ready' ), [ words ], `${ name }, press ${ press }` );
		}
		assert.equal( await page.locator( '[name=who]' ).inputValue(), 'Bo', `${ name }: what was written stays` );
		assert.equal( await page.title(), '', name );
		assert.equal( await page.locator( '.note b' ).count(), line.includes( '<b>' ) ? 1 : 0, `${ name }: a line of more parts stays whole` );
		assert.deepEqual( posts, [], name );
		if ( ! pop ) {
			await page.locator( '#add' ).click();
			assert.equal( await page.title(), 'Added', `${ name }: other forms are the design's` );
		}
		await page.close();
	}
} );

test( 'a form in a row that nobody receives says so once, below the row', async () => {
	const page = await browser.newPage();
	await page.route( '**/*', ( route ) => route.fulfill( { contentType: 'text/html', body: `<!doctype html><style>#ask{display:flex}#ask input{flex:1;min-width:0}</style>${ scripts.thanks[ 0 ] }<form id="ask" data-unsent="Not sent." data-unsent-close="Close"><input name="who"><button>Send</button></form><script>${ file }</script>` } ) );
	await page.goto( 'http://design.test/' );
	const width = () => page.locator( '[name=who]' ).evaluate( ( node ) => node.offsetWidth );
	const before = await width();
	for ( const press of [ 1, 2, 3 ] ) {
		await page.locator( 'button' ).click();
		await page.waitForTimeout( 150 );
		assert.deepEqual( [ await seen( page ), await width() ], [ [ 'Not sent.' ], before ], `press ${ press }` );
	}
	await page.close();
} );

test( 'a form to a mail address nobody else receives opens the mail app, and the design\'s script does not get to thank', async () => {
	for ( const [ action, opens ] of [ [ 'mailto:a@example.com', true ], [ ' MAILTO:a@example.com', true ], [ '/mailto:', false ] ] ) {
		const page = await browser.newPage();
		await page.route( '**/*', ( route ) => route.fulfill( { contentType: 'text/html', body: `<!doctype html><script>addEventListener('submit',(e)=>{window.sent=e},true)</script>${ scripts.thanks[ 0 ] }<form id="ask" action="${ action }" data-unsent="Not sent." data-unsent-close="Close"><input name="who"><button>Send</button></form><script>ask.onsubmit=(e)=>{e.preventDefault();document.title='Thanks!'}</script><script>${ file }</script>` } ) );
		await page.goto( 'http://design.test/' );
		await page.locator( 'button' ).click();
		await page.waitForTimeout( 150 );
		assert.deepEqual( [ await page.evaluate( () => window.sent.defaultPrevented ), await seen( page ), await page.title() ], [ ! opens, opens ? [] : [ 'Not sent.' ], '' ], action );
		await page.close();
	}
} );
