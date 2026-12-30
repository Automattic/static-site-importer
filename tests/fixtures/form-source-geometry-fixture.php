<?php
/**
 * Seed reduced source forms and export what the source geometry test renders
 * on three surfaces: the source page, the front end (a model of Jetpack's
 * server render of the seeded block markup through the provider runtime
 * filters) and the editor canvas (built by the test from the parsed blocks).
 *
 * Each case is one form layout shape importers meet on real sites.
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI fixture: stubs Jetpack and WordPress symbols outside a WordPress runtime.

namespace {
	require_once __DIR__ . '/form-seeder-cli-stubs.php';
	require_once __DIR__ . '/form-jetpack-render.php';
	$transformer_root = getenv( 'STATIC_SITE_IMPORTER_BLOCKS_ENGINE_PATH' ) ?: dirname( __DIR__, 2 ) . '/vendor/automattic/blocks-engine-php-transformer';
	$transformer      = rtrim( (string) $transformer_root, '/\\' ) . '/php-transformer.php';
	if ( ! is_readable( $transformer ) ) {
		fwrite( STDERR, "blocks engine transformer is unavailable\n" );
		exit( 1 );
	}
	require_once $transformer;

	// Controls inherit the page font, as reset stylesheets make them.
	$base     = 'body{margin:0;font-family:Arial,sans-serif;font-size:16px;line-height:1.5}input,select,textarea,button{font:inherit}';
	$tailwind = '*,::before,::after{box-sizing:border-box}'
		. '.space-y-5>:not([hidden])~:not([hidden]){--tw-space-y-reverse:0;margin-top:calc(1.25rem * calc(1 - var(--tw-space-y-reverse)));margin-bottom:calc(1.25rem * var(--tw-space-y-reverse))}'
		. '.grid{display:grid}.grid-cols-1{grid-template-columns:repeat(1,minmax(0,1fr))}.gap-2{gap:8px}.gap-5{gap:1.25rem}'
		. '@media (min-width:640px){.sm\\:grid-cols-2{grid-template-columns:repeat(2,minmax(0,1fr))}.sm\\:col-span-2{grid-column:span 2/span 2}}'
		. '.block{display:block}.mb-2{margin-bottom:.5rem}.text-sm{font-size:14px}.w-full{width:100%}.h-11{height:2.75rem}'
		. '.px-4{padding-left:16px;padding-right:16px}.py-3{padding-top:12px;padding-bottom:12px}.border{border:1px solid #d4d4d8}'
		. '.btn{background-color:#18181b;color:#fff;padding:12px 24px;border:0;font-size:16px}';
	$input    = 'w-full px-4 py-3 border';
	// The checkbox is as large as Jetpack's editor forces its own to be (`1em`).
	$consent  = '.fields label{display:block;margin-bottom:4px}.fields input[type="email"]{box-sizing:border-box;width:100%;height:40px;padding:8px;border:1px solid #777}'
		. '.fields input[type="checkbox"]{width:16px;height:16px;margin:0 5px 0 0;padding:0}';
	$wrapping_row = '*,::before,::after{box-sizing:border-box}.signup{display:flex;flex-wrap:wrap}.group{flex:1 0 100%;margin-bottom:16px}.group input{width:100%;padding:12px;border:1px solid #777}'
		. '.send{display:flex;align-items:center;justify-content:center;padding:12px;border:0;background:#246;color:#fff}';
	$cases    = array(
		'full_width_submit' => array(
			'*,::before,::after{box-sizing:border-box}.send{width:100%;padding:5px 10px!important}',
			'<form style="width:100%;padding:0"><input name="name" aria-label="Name" style="width:100%"><div style="padding:0"><button class="send" type="submit">Send</button></div></form>',
		),
		// Carrd sizes its submit to the viewport and caps it at its container.
		'capped_viewport_submit' => array(
			'*,::before,::after{box-sizing:border-box}.form .actions button{max-width:100%}.form .actions button{display:inline-block;width:100vw;height:3rem;padding:0 1.5rem}',
			'<form class="form" style="width:450px"><input name="name" aria-label="Name" style="width:100%"><div class="actions"><button type="submit">Send</button></div></form>',
		),
		// A stacked form whose first row is a responsive two-column grid.
		'two_column_grid'  => array(
			$tailwind,
			'<form class="space-y-5"><div class="grid grid-cols-1 sm:grid-cols-2 gap-5">'
				. '<div><label for="n" class="block mb-2 text-sm">Name</label><input id="n" name="n" class="' . $input . '"></div>'
				. '<div><label for="e" class="block mb-2 text-sm">Email</label><input id="e" name="e" type="email" class="' . $input . '"></div></div>'
				. '<div><label for="m" class="block mb-2 text-sm">Message</label><textarea id="m" name="m" rows="4" class="' . $input . '"></textarea></div>'
				. '<button type="submit" class="btn">Send</button></form>',
		),
		// The form itself is a padded two-column grid card with spanning rows.
		'grid_card'        => array(
			$tailwind . '.card{padding:24px;border:1px solid #444}',
			'<form class="grid gap-5 card sm:grid-cols-2"><h3 class="sm:col-span-2" style="margin:0">Request an appointment</h3>'
				. '<div class="grid gap-2"><label for="n">Full name</label><input id="n" name="n" class="' . $input . '"></div>'
				. '<div class="grid gap-2"><label for="p">Phone</label><input id="p" name="p" class="' . $input . '"></div>'
				. '<div class="grid gap-2 sm:col-span-2"><label for="m">Message</label><textarea id="m" name="m" class="' . $input . '"></textarea></div>'
				. '<button class="sm:col-span-2 btn" type="submit">Send</button></form>',
		),
		// A two-column field grid whose submit spans the full row through an
		// unconditional class rule.
		'grid_full_row_submit' => array(
			'*,::before,::after{box-sizing:border-box}.fields{display:grid;grid-template-columns:1fr 1fr;gap:18px 16px}'
				. '.field{display:flex;flex-direction:column;gap:8px}.field input{width:100%;padding:12px}.send{grid-column:1 / -1;padding:16px;border:0;background:#222;color:#fff}',
			'<form><div class="fields">'
				. '<div class="field"><label for="n">Name</label><input id="n" name="n"></div>'
				. '<div class="field"><label for="e">Email</label><input id="e" name="e" type="email"></div>'
				. '<button class="send" type="submit">Send</button></div></form>',
		),
		// Sized phone, select and rows-sized textarea controls.
		'sized_controls'   => array(
			$tailwind,
			'<form class="grid gap-5">'
				. '<div class="grid gap-2"><label for="p">Phone</label><input id="p" name="p" type="tel" class="h-11 ' . $input . '"></div>'
				. '<div class="grid gap-2"><label for="t">Topic</label><select id="t" name="t" class="h-11 ' . $input . '"><option>One</option><option>Two</option></select></div>'
				. '<div class="grid gap-2"><label for="m">Message</label><textarea id="m" name="m" rows="4" class="' . $input . '"></textarea></div>'
				. '<button type="submit" class="btn">Send</button></form>',
		),
		// A column-flex form with a context heading and disclaimer whose type
		// comes from form custom properties, a 12-track grid row, a note between
		// fields and a first-column submit cell with a minimum height.
		'grid_span'        => array(
			'*,::before,::after{box-sizing:border-box}.stack{display:flex;flex-direction:column;gap:24px;padding:13px 17px;background:#123456;color:#fff;--context-family:Georgia;--context-line-height:1.75}'
				. '.stack label{display:block;margin-bottom:8px}.stack input,.stack textarea{display:block;width:100%}.send{min-height:56px}'
				. '.stack .intro-note,.stack .disclaimer-note{margin:0 0 24px;padding:8px 0 16px}form.stack .intro-note,form.stack .disclaimer-note{font-family:var(--context-family);line-height:var(--context-line-height)}'
				. '.stack .responsive-intro{font-size:16px}@media(min-width:1024px){.send{min-height:68px}.stack .responsive-intro{font-size:24px;padding-top:12px}}',
			'<form class="stack"><h2 class="intro-note responsive-intro">Contact us</h2>'
				. '<div style="display:grid;grid-template-columns:repeat(12,1fr);column-gap:24px">'
				. '<div style="grid-column:1 / span 6"><label for="f">First name</label><input id="f" name="f"></div>'
				. '<p class="interleaved-note">Information between fields.</p>'
				. '<div style="grid-column:7 / span 6"><label for="l">Last name</label><input id="l" name="l"></div>'
				. '<div style="grid-column:1 / span 12"><label for="m">Message</label><textarea id="m" name="m"></textarea></div>'
				. '<div style="grid-column:1 / span 3;min-height:64px"><button class="send" type="submit" style="margin-left:auto">Send</button></div>'
				. '</div><p class="disclaimer-note">We will reply soon.</p></form>',
		),
		// Tailwind stacking (#2159): a reversible calc margin between groups and
		// a two-column row whose gap differs from that margin, with labels not
		// associated through `for`.
		'stacking_rhythm'  => array(
			$tailwind . '.space-y-5>:not([hidden])~:not([hidden]){--tw-space-y-reverse:0;margin-top:calc(1.25rem * calc(1 - var(--tw-space-y-reverse)));margin-bottom:calc(1.25rem * var(--tw-space-y-reverse))}'
				. '.gap-4{gap:1rem}.mb-1\\.5{margin-bottom:.375rem}',
			'<form class="space-y-5">'
				. '<div class="grid grid-cols-1 sm:grid-cols-2 gap-4"><div><label class="block mb-1.5">Name</label><input class="w-full" name="name"></div><div><label class="block mb-1.5">Email</label><input class="w-full" name="email" type="email"></div></div>'
				. '<div><label class="block mb-1.5">Message</label><textarea class="w-full" name="message"></textarea></div>'
				. '<button type="submit">Send</button></form>',
		),
		// Two floated halves of a name row that stack below 768px.
		'floated_name_row' => array(
			'.field-group{display:block;padding-bottom:18px}.name-row:after{content:"";display:table;clear:both}'
				. 'form .name-half{float:left;width:calc(50% - 10px)}.name-last{margin-left:20px}label{display:block}input{box-sizing:border-box;width:100%}'
				. '@media(max-width:768px){form .name-half{width:100%;margin-left:0;float:none}.name-first{margin-bottom:18px}}',
			'<form><div class="field-group"><label>Name</label><div class="name-row">'
				. '<div class="name-half name-first"><input id="first" name="first"><label for="first">First</label></div>'
				. '<div class="name-half name-last"><input id="last" name="last"><label for="last">Last</label></div></div></div>'
				. '<div class="field-group"><label for="email">Email</label><input id="email" name="email" type="email"></div>'
				. '<button type="submit">Send</button></form>',
		),
		// Label boxes that wrap their control and size a wrapping flex row, a
		// consent checkbox with a link, alternating painted field boxes, and a
		// submit placed by its own align-self.
		'label_boxes'      => array(
			'*,::before,::after{box-sizing:border-box}.f{display:flex;flex-direction:column;gap:18px}.row{display:flex;flex-wrap:wrap;gap:16px}'
				. '.row>label{flex:1 1 240px;display:flex;flex-direction:column;gap:6px;font-family:Verdana;font-size:16px;font-weight:600}'
				. '.row input,.row select{min-height:48px;padding:12px 14px;border:1.5px solid #777;border-radius:12px;font:inherit}'
				. '.alt{padding:14px 18px;background:#f0f4f8}.consent{display:flex;align-items:flex-start;gap:10px;font-size:14px}',
			'<form class="f"><div class="row">'
				. '<label>Name<input name="name" autocomplete="name"></label>'
				. '<label class="alt">Email<input name="email" type="email"></label>'
				. '<label>Location<select name="loc"><option>North</option><option>South</option></select></label></div>'
				. '<label class="consent"><input type="checkbox" name="ok"><span>I agree to the <a href="/privacy/">privacy policy</a>.</span></label>'
				. '<button style="align-self:flex-end" type="submit">Send</button></form>',
		),
		// A block label wraps its checkbox and the text flows inline after it: the
		// text starts on the checkbox's line and wraps under it.
		'inline_consent_text' => array(
			$consent,
			'<form class="fields"><div><label for="e">Email</label><input id="e" name="e" type="email"></div>'
				. '<div><label> <input type="checkbox" name="ok"> By checking this box and sending this form you agree that we may write to you about upcoming events. You can stop these messages at any time.</label></div>'
				. '<button type="submit">Send</button></form>',
			'<div style="max-width:600px">',
		),
		// The same label with its text in an inline element, centred. The
		// editor's missing space before the text shifts the centred line there.
		'inline_consent_span' => array(
			$consent . '.fields .consent{text-align:center}',
			'<form class="fields"><div><label for="e">Email</label><input id="e" name="e" type="email"></div>'
				. '<div><label class="consent"> <input type="checkbox" name="ok"> <span>By checking this box and sending this form you agree that we may write to you about upcoming events. You can stop these messages at any time.</span></label></div>'
				. '<button type="submit">Send</button></form>',
			'<div style="max-width:600px">',
			false,
		),
		// The same label with its checkbox out of the layout: only the text has a box.
		'hidden_consent_input' => array(
			$consent . '.fields .consent input{display:none}',
			'<form class="fields"><div><label for="e">Email</label><input id="e" name="e" type="email"></div>'
				. '<div><label class="consent"> <input type="checkbox" name="ok"> By checking this box and sending this form you agree that we may write to you about upcoming events. You can stop these messages at any time.</label></div>'
				. '<button type="submit">Send</button></form>',
			'<div style="max-width:600px">',
		),
		// A caption that is a block of its own starts below the checkbox.
		'block_consent_text' => array(
			$consent,
			'<form class="fields"><div><label for="e">Email</label><input id="e" name="e" type="email"></div>'
				. '<div><label> <input type="checkbox" name="ok"> <div>By checking this box and sending this form you agree that we may write to you about upcoming events. You can stop these messages at any time.</div></label></div>'
				. '<button type="submit">Send</button></form>',
			'<div style="max-width:600px">',
		),
		// The same, where the caption is a block by its own rule rather than its tag.
		'block_consent_span' => array(
			$consent . '.fields .caption{display:block}',
			'<form class="fields"><div><label for="e">Email</label><input id="e" name="e" type="email"></div>'
				. '<div><label> <input type="checkbox" name="ok"> <span class="caption">By checking this box and sending this form you agree that we may write to you about upcoming events. You can stop these messages at any time.</span></label></div>'
				. '<button type="submit">Send</button></form>',
			'<div style="max-width:600px">',
		),
		// A caption that is one inline box drops below the checkbox when it is too wide.
		'inline_block_consent_span' => array(
			$consent . '.fields .caption{display:inline-block}',
			'<form class="fields"><div><label for="e">Email</label><input id="e" name="e" type="email"></div>'
				. '<div><label> <input type="checkbox" name="ok"> <span class="caption">By checking this box and sending this form you agree that we may write to you about upcoming events. You can stop these messages at any time.</span></label></div>'
				. '<button type="submit">Send</button></form>',
			'<div style="max-width:600px">',
		),
		// The same caption stays on the checkbox's line when it fits.
		'short_inline_block_consent' => array(
			$consent . '.fields .caption{display:inline-block}',
			'<form class="fields"><div><label for="e">Email</label><input id="e" name="e" type="email"></div>'
				. '<div><label> <input type="checkbox" name="ok"> <span class="caption">I agree to updates.</span></label></div>'
				. '<button type="submit">Send</button></form>',
			'<div style="max-width:600px">',
		),
		// A centered flex column parent: the provider container holds the form
		// box's old slot now, so it must carry the form's own parent-referencing
		// item sizing or a `width:100%` card collapses to its content width.
		'centered_card'    => array(
			$tailwind . '.column{display:flex;flex-direction:column;align-items:center;width:648px}'
				. '.card{width:100%;padding:24px;border:1px solid #444;background:#fff}.field{width:288px;height:40px}',
			'<form class="card">'
				. '<div><label for="n" class="block mb-2 text-sm">Name</label><input id="n" name="n" class="field"></div>'
				. '<div><label for="e" class="block mb-2 text-sm">Email</label><input id="e" name="e" type="email" class="field"></div>'
				. '<div><button type="submit" class="btn">Send</button></div></form>',
			'<div class="column">',
		),
		// Fields whose control sits in a relative frame with an absolutely
		// placed leading icon, the caption outside that frame (#3203): the
		// frame stays around the control alone, below the caption gap. Only
		// the front end is held to the source here: the runtime moves the
		// frame in Jetpack's render, and the editor canvas still shows the
		// field inside the frame.
		'decorated_control_frame' => array(
			'*,::before,::after{box-sizing:border-box}.grid{display:grid;grid-template-columns:1fr;gap:16px}@media(min-width:640px){.grid{grid-template-columns:1fr 1fr}}'
				. '.field{display:flex;flex-direction:column;gap:8px}.field label{font-size:14px}.wrap{position:relative;display:flex;align-items:center}'
				. '.lead{position:absolute;left:14px;width:16px;height:16px;pointer-events:none}.wrap input{width:100%;padding:13px 16px 13px 40px;border:1px solid #ccc;background:#fff}'
				. '.full{grid-column:1 / -1}.full textarea{width:100%;padding:12px}',
			'<form><div class="grid">'
				. '<div class="field"><label for="n">Name</label><div class="wrap"><img class="lead" alt="" src="data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 16 16%22%3E%3Ccircle cx=%228%22 cy=%228%22 r=%226%22/%3E%3C/svg%3E"><input id="n" name="n"></div></div>'
				. '<div class="field"><label for="e">Email</label><div class="wrap"><img class="lead" alt="" src="data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 16 16%22%3E%3Crect width=%2216%22 height=%2216%22/%3E%3C/svg%3E"><input id="e" name="e" type="email"></div></div>'
				. '<div class="field"><label for="p">Phone</label><div class="wrap"><img class="lead" alt="" src="data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 16 16%22%3E%3Crect width=%2216%22 height=%228%22/%3E%3C/svg%3E"><input id="p" name="p" type="tel"></div></div>'
				. '<div class="field full"><label for="m">Message</label><textarea id="m" name="m" rows="3"></textarea></div>'
				. '</div><button type="submit">Send</button></form>',
			'',
			false,
		),
		// Pin the font metrics, not the width, for Chromium across platforms.
		'intrinsic_width'  => array(
			'input[type=text],textarea{font-family:"Courier New",monospace;font-size:12.5px}',
			'<form name="contact-form"><p></p>Name<br><input class="contact-form-name" id="ContactForm1_contact-form-name" name="name" size="30" type="text">'
				. '<p></p>Email <span style="font-weight:bolder">*</span><br><input class="contact-form-email" id="ContactForm1_contact-form-email" name="email" size="30" type="text">'
				. '<p></p>Message <span style="font-weight:bolder">*</span><br><textarea class="contact-form-email-message" id="ContactForm1_contact-form-email-message" name="email-message" cols="25" rows="5"></textarea>'
				. '<p></p>Subject<br><input name="subject" size="30" type="text" style="width:100%;box-sizing:border-box">'
				// Reproduce the bounded fallback preview cutting through a control tag.
				. '<p></p><input class="contact-form-button contact-form-button-submit" id="ContactForm1_contact-form-submit" type="button" value="Send" data-capture-detail="' . str_repeat( 'x', 2000 ) . '">'
				. '<p></p><div style="text-align:center;max-width:222px;width:100%"><p class="contact-form-error-message"></p><p class="contact-form-success-message"></p></div></form>',
			'<div style="width:284px;padding:0 16px">',
			false,
		),
		// The form's column has no width, so it is as wide as its content asks:
		// the full-width controls' `size` and `cols` fill the row. Jetpack's
		// editor renders neither attribute, so only the front end is compared.
		'percentage_width_column' => array(
			'*,::before,::after{box-sizing:border-box}.row{display:flex;flex-wrap:wrap;width:360px}input[type=text],textarea{display:block;width:100%;margin:0;font-size:20px;padding:12px 30px}',
			'<form><input type="text" name="n" size="40" aria-label="Name"><textarea name="m" cols="40" rows="3" aria-label="Message"></textarea><button type="submit">Send</button></form>',
			'<div class="row"><div>',
			false,
			array( 'close' => '</div></div>' ),
		),
		// A one-line signup row: the form is a flex row of an email input with a
		// minimum width and its submit. The provider field wrapper stands where
		// the input stood, so it is the row's item and keeps the input's size.
		'inline_signup_row' => array(
			$tailwind . '.flex{display:flex}.gap-3{gap:12px}.min-w-260{min-width:260px}',
			'<form class="w-full flex gap-3">'
				. '<input type="email" required placeholder="Your email" class="px-4 py-3 border text-sm min-w-260">'
				. '<button type="submit" class="btn">Subscribe</button></form>',
		),
		// A signup row that stacks on phones: the input grows into the
		// row (`flex: 1`, zero basis) and the submit keeps its caption width.
		// The provider field wrapper takes the input's growth, so the submit's
		// caption stays on one line.
		'growing_signup_row' => array(
			$tailwind . '.flex{display:flex}.flex-col{flex-direction:column}.flex-1{flex:1 1 0%}.gap-3{gap:12px}'
				. '.sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border-width:0}'
				. '.px-5{padding-left:20px;padding-right:20px}.py-4{padding-top:16px;padding-bottom:16px}'
				. '.cta{padding:16px 32px;border:0;font-weight:700;font-size:18px;background:#fde68a;color:#18181b}'
				. '@media (min-width:640px){.sm\\:flex-row{flex-direction:row}}',
			'<form class="flex flex-col sm:flex-row gap-3">'
				. '<label for="signup-email" class="sr-only">Email</label>'
				. '<input id="signup-email" type="email" required placeholder="you@example.com" class="flex-1 px-5 py-4">'
				. '<button type="submit" class="cta">Join the list</button></form>',
		),
		// A framework's generic control rule sets a padding shorthand, and the
		// page's own later rule of the same specificity widens single sides. That
		// rule also wins the reset's colour, so the producer lists it first.
		'later_padding_longhands' => array(
			'*,::before,::after{box-sizing:border-box}input,textarea{color:inherit}.input{display:block;width:100%;margin:0 0 10px;padding:8px 12px;border:1px solid #777;vertical-align:middle}.button{display:inline-block;padding:9px 15px;border:0;background:#222;color:#fff}'
				. '.field{background-color:#fff;color:#111;border-radius:8px;padding-top:14px;padding-bottom:14px}.send{background-color:#0152db;border-radius:8px;width:100%;padding-top:15px;padding-bottom:15px}',
			'<form><input class="input field" name="name" placeholder="Name"><textarea class="input field" name="message" placeholder="Message" rows="3"></textarea><input class="button send" type="submit" value="Send"></form>',
		),
		// The controls themselves are the items of the form's grid: bare inputs,
		// a select, a phone and a textarea span its tracks through their own
		// placement rules, and the submit is centred in a full row. On phones
		// the form is a flex column. Each provider field wrapper stands where
		// its control stood, so it takes the control's placement.
		'grid_item_controls' => array(
			'*,::before,::after{box-sizing:border-box}.form{display:grid;grid-template-columns:auto auto auto auto;gap:10px}'
				. '.field{display:block;width:100%;height:48px;padding:8px 12px;border:1px solid #777}.area{height:100px}'
				. '.half{grid-area:span 1 / span 2 / span 1 / span 2}.full{grid-area:span 1 / span 4 / span 1 / span 4}'
				. '.send{grid-column:1 / 5;place-self:center;padding:10px 20px;border:0;background:#222;color:#fff}'
				. '@media (max-width:767px){.form{display:flex;flex-direction:column}.half,.full{grid-area:span 1 / span 1 / span 1 / span 1}}',
			'<form class="form"><input class="field half" name="first" placeholder="First"><input class="field half" name="last" placeholder="Last">'
				. '<input class="field full" name="email" type="email" placeholder="Email">'
				. '<select class="field half" name="topic" aria-label="Topic"><option>One</option><option>Two</option></select><input class="field half" name="phone" type="tel" placeholder="Phone">'
				. '<textarea class="field area full" name="message" placeholder="Message"></textarea>'
				. '<input class="send" type="submit" value="Send"></form>',
		),
		// The form grid ends in an empty item that holds only a hidden input. It
		// has no height, but it still takes a row, and a row gap, of the grid.
		'grid_empty_item'  => array(
			'*,::before,::after{box-sizing:border-box}input,button{margin:0}'
				. 'form{display:grid;grid-template-columns:1fr 1fr;gap:10px}.field{width:100%;height:40px}.send{grid-column:1/-1;justify-self:center;height:40px}',
			'<form><input class="field" name="first" placeholder="First"><input class="field" name="email" type="email" placeholder="Email">'
				. '<button class="send" type="submit">Send</button><div><div></div><input type="hidden" name="token" value=""></div></form>',
		),
		// The form is a wrapping flex row whose submit is a direct item. Jetpack
		// gives every form button a full-row basis on phones: a submit with no
		// authored width keeps its caption width there, and so does a fixed one.
		'wrapping_row_submit' => array(
			$wrapping_row,
			'<form class="signup"><div class="group"><input name="email" type="email" placeholder="Your email"></div><button class="send" type="submit">Subscribe</button></form>',
		),
		'wrapping_row_fixed_submit' => array(
			$wrapping_row . '.send{width:180px}',
			'<form class="signup"><div class="group"><input name="email" type="email" placeholder="Your email"></div><button class="send" type="submit">Subscribe</button></form>',
		),
		// The same row with a submit the source never styles.
		'wrapping_row_plain_submit' => array(
			$wrapping_row,
			'<form class="signup"><div class="group"><input name="email" type="email" placeholder="Your email"></div><button type="submit">Subscribe</button></form>',
		),
		// The submits the source does stretch stay full width: by width, by
		// basis, by growth, and only on phones.
		'wrapping_row_full_submit' => array(
			$wrapping_row . '.send{width:100%}',
			'<form class="signup"><div class="group"><input name="email" type="email" placeholder="Your email"></div><button class="send" type="submit">Subscribe</button></form>',
		),
		'wrapping_row_basis_submit' => array(
			$wrapping_row . '.send{flex:0 0 100%}',
			'<form class="signup"><div class="group"><input name="email" type="email" placeholder="Your email"></div><button class="send" type="submit">Subscribe</button></form>',
		),
		'wrapping_row_growing_submit' => array(
			$wrapping_row . '.send{flex-grow:1}',
			'<form class="signup"><div class="group"><input name="email" type="email" placeholder="Your email"></div><button class="send" type="submit">Subscribe</button></form>',
		),
		'wrapping_row_phone_full_submit' => array(
			$wrapping_row . '@media (max-width:480px){.send{width:100%}}',
			'<form class="signup"><div class="group"><input name="email" type="email" placeholder="Your email"></div><button class="send" type="submit">Subscribe</button></form>',
		),
		// A form narrower than its parent keeps that width through its own box
		// facts (width with auto margins), with or without the provider
		// wrappers between it and the parent.
		'inset_card'       => array(
			$tailwind . '.wrap{width:648px}.inset{width:400px;margin:0 auto;padding:24px;border:1px solid #444;background:#fff}.field{width:288px;height:40px}',
			'<form class="inset">'
				. '<div><label for="n" class="block mb-2 text-sm">Name</label><input id="n" name="n" class="field"></div>'
				. '<div><label for="e" class="block mb-2 text-sm">Email</label><input id="e" name="e" type="email" class="field"></div>'
				. '<div><button type="submit" class="btn">Send</button></div></form>',
			'<div class="wrap">',
		),
		// A light band whose form is pulled up over the section above it by a
		// negative top margin, and pushes the next section down by a bottom
		// margin. The band has no padding or border, so both margins collapse
		// through it: the band itself moves up and paints over the section
		// above.
		'collapsed_margins' => array(
			$tailwind . '.band{background:#eee}'
				. '.band form{margin-top:-40px;margin-bottom:24px;padding:8px;background:#fff}.field{width:288px;height:40px}',
			'<form>'
				. '<div><label for="n" class="block mb-2 text-sm">Name</label><input id="n" name="n" class="field"></div>'
				. '<div><button type="submit" class="btn">Send</button></div></form>',
			'<div class="band">',
		),
		// A joined email and submit group in one column of a row, with terms
		// copy after it. The copy keeps the source form a page group, so the
		// provider form stands where the column stood: it takes the column's
		// share of the row, the field wrapper takes the input's share of the
		// group, and the outer corners stay round. The column is the form box
		// here. The editor holds the same blocks, so it follows the front end.
		'joined_input_group' => array(
			'*,::before,::after{box-sizing:border-box}input,button{margin:0}.wrap{width:300px}@media(min-width:768px){.wrap{width:474px}}'
				. '.line{display:flex;flex-wrap:wrap}.ten{position:relative;width:100%;flex:0 0 83.3333%;max-width:83.3333%;padding:0 15px}'
				. '.joined{position:relative;display:flex;flex-wrap:wrap;align-items:stretch;width:100%}'
				. '.entry{display:block;width:100%;height:40px;padding:8px 10px;border:1px solid #ccc;border-radius:50px;font-size:12px}'
				. '.joined>.entry{position:relative;flex:1 1 auto;width:1%;min-width:0;border-top-right-radius:0;border-bottom-right-radius:0}'
				. '.joined-end{display:flex}.go{display:inline-block;height:40px;padding:6px 20px;border:1px solid #b45309;background:#b45309;color:#fff;border-radius:0;font-size:12px}'
				. '.joined .joined-end>.go{border-top-right-radius:50px;border-bottom-right-radius:50px}.terms{margin-top:15px;font-size:12px}',
			'<form><div class="line"><div class="ten"><div class="joined"><input class="entry" type="email" name="email" placeholder="Your email address">'
				. '<div class="joined-end"><button type="submit" class="go">Sign up</button></div></div></div>'
				. '<div class="terms">Read the full terms <a href="/terms/">here</a></div></div></form>',
			'<div class="wrap">',
			true,
			array(
				'form'  => 'main .ten',
				'open'  => '<div class="wrap"><div class="line">',
				'close' => '<div class="terms">Read the full terms <a href="/terms/">here</a></div></div></div>',
			),
		),
		// A full-width email that shrinks beside its submit without growing:
		// the input fills the row, so the submit stays at the row's end.
		'full_width_email_row' => array(
			'*,::before,::after{box-sizing:border-box}input,button{margin:0}.wrap{width:384px}.line{display:flex;align-items:center;border-bottom:1px solid #999}'
				. '.entry{width:100%;padding:12px 0;border:0;background:transparent;font-size:14px;line-height:20px}.go{margin-left:12px;padding:12px 0;border:0;background:transparent;font-size:11px;line-height:16px}',
			'<form><div class="line"><input class="entry" type="email" name="email" placeholder="your@email.com"><button type="submit" class="go">Subscribe</button></div></form>',
			'<div class="wrap">',
		),
	);

	$forms = array();
	foreach ( $cases as $name => list( $css, $form_html ) ) {
		$wrap     = (string) ( $cases[ $name ][2] ?? '' );
		$close    = str_repeat( '</div>', substr_count( $wrap, '<div' ) );
		$source   = '<style>' . $base . $css . '</style><main>' . $wrap . $form_html . $close . '</main>';
		$compiled = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( array( 'entrypoint' => 'contact.html', 'files' => array( 'contact.html' => $source ) ) )->toArray();
		$fallback = $compiled['fallbacks'][0] ?? array();
		if ( 'intrinsic_width' === $name ) {
			// Use the provider manifest, including its canonical replacement anchor,
			// rather than treating the diagnostic fallback as the manifest itself.
			$lifecycle = Static_Site_Importer_Entity_Materializer_Registry::plan_runtime_lifecycle( $compiled['source_reports']['wordpress_site_plan'], array() );
			$provider  = current( $lifecycle['entities'] ?? array() );
			$valid     = $provider['manifest'] ?? array();
		} else {
			$valid = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $fallback ) ) );
		}
		$row      = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $valid['forms'] ?? array() ) )['forms'][0] ?? array();
		if ( 'mapped' !== ( $row['status'] ?? null ) ) {
			fwrite( STDERR, "source form {$name} did not map: " . wp_json_encode( array( 'status' => $row['status'] ?? null, 'reason' => $row['reason'] ?? null, 'losses' => $row['form_receipt_unaccepted_losses'] ?? null ) ) . "\n" );
			exit( 1 );
		}
		// The imported theme serves the stylesheets the compile emits (engine
		// support rules, then the projected source CSS), not the raw source.
		$page_css = implode( "\n", array_map( static fn ( array $asset ): string => (string) $asset['content'], array_filter( $compiled['assets'] ?? array(), static fn ( array $asset ): bool => 'css' === ( $asset['kind'] ?? null ) ) ) );
		$writes   = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( '/theme', 'Source Geometry', $page_css, array(), array(), array( $row['provider_layout_overlay_css'] ) );
		$blocks  = ssi_role_box_parse_blocks( (string) $row['block_markup'] );
		$forms[] = array(
			'name'       => $name,
			'readable'   => Static_Site_Importer_Form_Readable_Substitution::supports( $valid['forms'][0] ?? array() ),
			'sourceHtml' => $source,
			'blocks'     => $blocks,
			'frontHtml'  => ssi_role_box_render_form( $blocks[0] ),
			'outerWrap'  => $cases[ $name ][4]['open'] ?? $wrap,
			'outerClose' => $cases[ $name ][4]['close'] ?? '</div>',
			// The source box the provider form replaces, when it is not the form.
			'sourceForm' => $cases[ $name ][4]['form'] ?? null,
			'editorParity' => (bool) ( $cases[ $name ][3] ?? true ),
			// The frontend loads style.css before the scoped form overlay stylesheet.
			'css'        => implode( "\n", array_diff_key( $writes, array( '/theme/assets/css/editor-style.css' => true ) ) ),
			'editorCss'  => $writes['/theme/assets/css/editor-style.css'],
		);
	}
	echo (string) wp_json_encode( array( 'forms' => $forms ), JSON_UNESCAPED_SLASHES );
}
