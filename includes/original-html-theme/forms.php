<?php
/**
 * The design's own forms, sent, stored and mailed by Jetpack Forms.
 *
 * A form marked `data-send="wordpress"` keeps its HTML. Its fields are read from
 * that HTML each time it is shown, so changing the form changes what is sent.
 * `data-sent` gives the words to show afterwards. `data-send-step="review"` sends
 * it from the design's own review of the message (review.js), with
 * `data-send-label` on the button there.
 * While Jetpack Forms cannot receive it, the form looks as the design made it, and
 * whoever sends it reads that the message was not sent. One that goes to the visitor's
 * mail app, by its address or its script (`data-send-else="mail"`), still goes there.
 *
 * Nothing a visitor sends is dropped. What is not in the form's HTML, such as a
 * row the design's script added, goes along in one field of its own. A form that
 * asks for a file, a password or a card, or goes to another site, is not sent.
 *
 * @package ImportedDesign
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/tags.php';

/** Stands between the design's own fields and Jetpack's in what a visitor sends. */
const IMPORTED_DESIGN_FORM_FIELD = 'imported-design-form';

/** Names of the fields a visitor could see and use when the form was sent, as JSON. */
const IMPORTED_DESIGN_ASKED_FIELD = 'imported-design-asked';

/** Everything a visitor sent that the form's HTML has no field for. */
const IMPORTED_DESIGN_OTHER_FIELD = 'imported-design-other';

/** What a visitor's brackets are until shortcodes have run. */
const IMPORTED_DESIGN_BRACKETS = array(
	'[' => "\u{E05B}",
	']' => "\u{E05D}",
);

// Jetpack leaves its modules out on a site that is not connected yet.
add_action(
	'after_setup_theme',
	static function (): void {
		$loader = 'Automattic\Jetpack\Forms\Jetpack_Forms';
		if ( class_exists( 'Jetpack' ) && Jetpack::is_module_active( 'contact-form' ) && ! class_exists( 'Automattic\Jetpack\Forms\ContactForm\Contact_Form', false ) && class_exists( $loader ) ) {
			$loader::load_contact_form();
		}
	},
	20
);

function imported_design_forms_available(): bool {
	return class_exists( 'Automattic\Jetpack\Forms\ContactForm\Contact_Form' ) && shortcode_exists( 'contact-form' );
}

/** The first of several words that is not empty. */
function imported_design_first( string ...$words ): string {
	return (string) current( array_filter( $words, static fn( string $word ): bool => '' !== $word ) );
}

/** The name Jetpack knows a field by. The prefix keeps a field called `name` from being read as a WordPress address. */
function imported_design_field_key( string $name ): string {
	$bare = (string) preg_replace( '/\[\]$/', '', $name );
	$key  = sanitize_title( $bare );
	if ( '' === $key || str_contains( $key, '%' ) ) {
		return 'f-' . substr( md5( $name ), 0, 8 );
	}
	// Two names that differ in a way the key cannot show stay two fields.
	return 'f-' . $key . ( $key === $bare ? '' : '-' . substr( md5( $bare ), 0, 8 ) );
}

/** A field's name without what makes it one of a list. */
function imported_design_bare_name( string $name ): string {
	return (string) preg_replace( '/\[.*$/', '', $name );
}

/** Whether a tag holds something a visitor sends. */
function imported_design_is_field( string $tag, string $type ): bool {
	return in_array( $tag, array( 'SELECT', 'TEXTAREA' ), true ) || ( 'INPUT' === $tag && ! in_array( $type, array( 'submit', 'button', 'reset', 'image' ), true ) );
}

/**
 * Whether WordPress must not receive this form, also when someone marked it by hand: it asks
 * for a password, a card, a sign-in or a file, or it goes to another site.
 */
function imported_design_is_private( string $form ): bool {
	$is_away = static function ( $address ): bool {
		$address = is_string( $address ) ? trim( $address ) : '';
		return preg_match( '~^(?!mailto:)(?:[a-z][a-z0-9+.-]*:|[/\\\\]{2})~i', $address ) && ! str_starts_with( $address, home_url( '/' ) );
	};
	$tag     = new WP_HTML_Tag_Processor( $form );
	while ( $tag->next_tag() ) {
		$kind = $tag->get_tag();
		if ( 'FORM' === $kind && $is_away( $tag->get_attribute( 'action' ) ) ) {
			return true;
		}
		if ( ! in_array( $kind, array( 'INPUT', 'SELECT', 'TEXTAREA', 'BUTTON' ), true ) ) {
			continue;
		}
		if ( in_array( strtolower( (string) $tag->get_attribute( 'type' ) ), array( 'password', 'file' ), true )
			|| preg_match( '/(?:^|\s)(?:cc-|(?:username|current-password|new-password|one-time-code)(?:\s|$))/i', (string) $tag->get_attribute( 'autocomplete' ) )
			|| preg_match( '~(?:^|[^a-z])(?:cvc|cvv|csc)2?(?![a-z])|(?:card|(?:^|[^a-z])cc)[^a-z]*(?:num|no(?![a-z])|exp|cvc|cvv|csc)~i', $tag->get_attribute( 'name' ) . ' ' . $tag->get_attribute( 'id' ) )
			|| preg_match( '~^\W*(?:[\dx•*#]{4}[ -]?){3}[\dx•*#]{4}\W*$~iu', (string) $tag->get_attribute( 'placeholder' ) )
			|| $is_away( $tag->get_attribute( 'formaction' ) ) ) {
			return true;
		}
	}
	return false;
}

/** Name the fields the design left without a name, by their place in the form. A browser sends no field without one. */
function imported_design_name_fields( string $form ): string {
	$tag   = new WP_HTML_Tag_Processor( $form );
	$place = 0;
	while ( $tag->next_tag() ) {
		if ( ! imported_design_is_field( (string) $tag->get_tag(), strtolower( (string) $tag->get_attribute( 'type' ) ) ) ) {
			continue;
		}
		++$place;
		if ( in_array( $tag->get_attribute( 'name' ), array( null, '', true ), true ) ) {
			$id = $tag->get_attribute( 'id' );
			$tag->set_attribute( 'name', is_string( $id ) && '' !== $id ? $id : 'field-' . $place );
		}
	}
	return $tag->get_updated_html();
}

/**
 * What Jetpack gets of one field, and the values that are more than its form could send.
 *
 * @param array<int,string> $values What the browser sent under the field's name.
 * @param array<int,string> $marks  The form's fields: with a star those with several values, with a plus those that are written in
 *                                  more than once, with a question mark a box that a hidden value stands in for when it is empty.
 * @return array{0:string|array<int,string>,1:array<int,string>}
 */
function imported_design_sent_value( string $key, array $values, array $marks ): array {
	if ( in_array( '+' . $key, $marks, true ) ) {
		return array( implode( ', ', array_filter( $values, static fn( string $value ): bool => '' !== trim( $value ) ) ), array() );
	}
	if ( in_array( '?' . $key, $marks, true ) ) {
		return array( $values[1] ?? '', array_slice( $values, 2 ) );
	}
	return in_array( '*' . $key, $marks, true ) ? array( $values, array() ) : array( $values[0], array_slice( $values, 1 ) );
}

/** Whether a value is the number of a card: by its length, how it begins (ISO/IEC 7812) and its check digit. */
function imported_design_is_card_number( string $value ): bool {
	$digits = (string) preg_replace( '/[\s-]+/u', '', $value );
	if ( ! preg_match( '/^(?:[2-6]\d{15}|3[47]\d{13}|3[068]\d{12})$/', $digits ) ) {
		return false;
	}
	$sum = 0;
	foreach ( str_split( strrev( $digits ) ) as $place => $digit ) {
		$sum += $place % 2 ? array_sum( str_split( (string) ( 2 * (int) $digit ) ) ) : (int) $digit;
	}
	return 0 === $sum % 10;
}

/** Whether the message was held back because of a card number in it. */
function imported_design_has_card( ?bool $found = null ): bool {
	static $has = false;
	$has        = $found ?? $has;
	return $has;
}

/** What the theme writes in a form about its fields, signed together with the form it is for, so that a visitor cannot add to it. */
function imported_design_sign_marks( array $marks, string $hash ): string {
	$marks = implode( ' ', $marks );
	return wp_hash( $hash . ' ' . $marks ) . ' ' . $marks;
}

/** The marks of the form that was sent, or none when they are not as the theme wrote them. @return array<int,string> */
function imported_design_marks(): array {
	// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Compared whole with a signature of the same words.
	$sent  = wp_unslash( $_POST[ IMPORTED_DESIGN_FORM_FIELD ] ?? '' );
	$hash  = wp_unslash( $_POST['contact-form-hash'] ?? '' );
	$marks = is_string( $sent ) ? array_slice( explode( ' ', $sent ), 1 ) : array();
	return is_string( $hash ) && is_string( $sent ) && hash_equals( imported_design_sign_marks( $marks, $hash ), $sent ) ? $marks : array();
	// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
}

/**
 * Hand a sent form's fields to Jetpack under the names it knows.
 *
 * The page keeps the design's own names, which its scripts use. PHP keeps one
 * value of several with the same name, so the values are read from the request
 * itself. The design's fields come first in it, then the mark, then Jetpack's.
 * What the form's HTML did not have goes into one field together, with its value
 * only when the theme's script vouches for it: a secret one is named and no more.
 * A message with a card number in it is not handed on at all.
 */
function imported_design_receive_form( string $sent ): void {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Jetpack checks the signed form it receives.
	if ( ! isset( $_POST[ IMPORTED_DESIGN_FORM_FIELD ] ) || ! is_string( $_POST[ IMPORTED_DESIGN_FORM_FIELD ] ) ) {
		return;
	}
	$vouched = array();
	$there   = imported_design_asked() ?? array();
	array_walk_recursive(
		$there,
		static function ( $name ) use ( &$vouched ): void {
			$vouched[ imported_design_bare_name( (string) $name ) ] = true;
		}
	);
	$marks   = imported_design_marks();
	$known   = array_map( static fn( string $mark ): string => ltrim( $mark, '*+?' ), $marks );
	$own     = array();
	$extra   = array();
	$jetpack = array();
	$passed  = false;
	$names   = array();
	foreach ( explode( '&', $sent ) as $pair ) {
		list( $name, $value ) = array_map( 'urldecode', explode( '=', $pair, 2 ) ) + array( '', '' );
		if ( IMPORTED_DESIGN_FORM_FIELD === $name ) {
			$passed = true;
		} elseif ( $passed ) {
			$jetpack[ $name ] = true;
		} elseif ( '' !== $name ) {
			if ( imported_design_is_card_number( $value ) ) {
				imported_design_has_card( true );
				$value = '';
			}
			$bare           = imported_design_bare_name( $name );
			$names[ $bare ] = true;
			$key            = imported_design_field_key( $name );
			if ( in_array( $key, $known, true ) ) {
				$own[ $key ]['name']   ??= $bare;
				$own[ $key ]['values'][] = $value;
			} else {
				$extra[ $name ][] = $value;
			}
		}
	}
	foreach ( array_keys( array_diff_key( $names, $jetpack ) ) as $name ) {
		unset( $_POST[ $name ], $_REQUEST[ $name ] );
	}
	foreach ( $own as $key => $field ) {
		list( $value, $more ) = imported_design_sent_value( $key, $field['values'], $marks );
		$_POST[ $key ]        = wp_slash( $value );
		if ( $more ) {
			$extra[ $field['name'] ] = array_merge( $extra[ $field['name'] ] ?? array(), $more );
		}
	}
	$other = array();
	foreach ( $extra as $name => $values ) {
		$values = array_filter( $values, static fn( string $value ): bool => '' !== trim( $value ) );
		if ( $values ) {
			$other[] = $name . ': ' . ( isset( $vouched[ imported_design_bare_name( (string) $name ) ] ) ? implode( ', ', $values ) : __( '(left out, as it may be private)', 'imported-design' ) ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- The generated theme's own domain.
		}
	}
	$_POST[ IMPORTED_DESIGN_OTHER_FIELD ] = wp_slash( implode( "\n", $other ) );
	if ( imported_design_has_card() || ! $names ) {
		// Without this word Jetpack takes no message, and the page shows the form again. One without a field it can read would arrive empty.
		unset( $_POST['action'], $_REQUEST['action'] );
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing
}
imported_design_receive_form( isset( $_POST[ IMPORTED_DESIGN_FORM_FIELD ] ) ? (string) file_get_contents( 'php://input' ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Jetpack checks the signed form it receives.

// Jetpack mails whoever wrote the page, and here that is whoever imported the design. The site's own address is meant.
add_filter(
	'contact_form_to',
	static function ( $to ) {
		return imported_design_marks() ? array( get_option( 'admin_email' ) ) : $to;
	},
	5
);

/**
 * What the theme's script says the sent form had, or null when it says nothing.
 *
 * The names of the fields the visitor could see, and in a list of its own each name
 * of one that was hidden. Names of secret fields are not among them.
 */
function imported_design_asked(): ?array {
	$asked = $_POST[ IMPORTED_DESIGN_ASKED_FIELD ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Only compared with names; Jetpack checks the signed form.
	$asked = is_string( $asked ) ? json_decode( wp_unslash( $asked ), true ) : null;
	return is_array( $asked ) ? $asked : null;
}

/**
 * Whether the sent form asked for a field.
 *
 * The design may hide a field or switch it off, so the page says which ones the
 * visitor could fill in. Without that word a missing text field was not asked for,
 * as a browser sends an empty one, and a missing choice was.
 */
function imported_design_was_asked( string $key, bool $is_choice ): bool {
	// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Only compared with a name; Jetpack checks the signed form.
	if ( ! isset( $_POST[ IMPORTED_DESIGN_FORM_FIELD ] ) ) {
		return true;
	}
	$asked = imported_design_asked();
	return null !== $asked ? in_array( $key, array_map( 'imported_design_field_key', array_filter( $asked, 'is_string' ) ), true ) : $is_choice || isset( $_POST[ $key ] );
	// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
}

// `imported` is on the fields of this file only, and is part of what Jetpack signs.
add_filter(
	'shortcode_atts_contact-field',
	static function ( $out, $pairs, $atts ) {
		// Jetpack takes an answer of 0 for none.
		$answer = wp_unslash( $_POST[ $atts['id'] ?? '' ] ?? null ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Only compared.
		if ( ! empty( $atts['imported'] ) && ! empty( $out['required'] ) && ( '0' === $answer || ! imported_design_was_asked( (string) ( $atts['id'] ?? '' ), 'choice' === $atts['imported'] ) ) ) {
			$out['required'] = '';
		}
		return $out;
	},
	10,
	3
);

// Without other details the message has no empty line for them.
add_filter(
	'pre_do_shortcode_tag',
	static function ( $out, $tag, $atts ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only looks whether there is something.
		return 'contact-field' === $tag && IMPORTED_DESIGN_OTHER_FIELD === ( $atts['id'] ?? '' ) && isset( $_POST[ IMPORTED_DESIGN_FORM_FIELD ] ) && empty( $_POST[ IMPORTED_DESIGN_OTHER_FIELD ] ) ? '' : $out;
	},
	10,
	3
);

/**
 * The fields of a form, as Jetpack describes them.
 *
 * @return array<string,array{label:string,type:string,options:array<int,string>,required:bool,choice:bool,choices?:array<int,string>,joined?:bool,box?:bool}>
 */
function imported_design_form_fields( string $form ): array {
	$document = new DOMDocument();
	$previous = libxml_use_internal_errors( true );
	$document->loadHTML( '<?xml encoding="utf-8"?>' . $form );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	$find  = new DOMXPath( $document );
	$words = static fn( ?DOMNode $node ): string => null === $node ? '' : trim( (string) preg_replace( '~\s+~u', ' ', $node->textContent ) );
	// A label around its field holds the field's own words too, such as the choices of a select.
	$name_of = static function ( ?DOMElement $label ) use ( $find ): string {
		$said  = '';
		$parts = null === $label ? false : $find->query( './/text()[not(ancestor::select or ancestor::textarea or ancestor::button)]', $label );
		foreach ( false === $parts ? array() : $parts as $part ) {
			$said .= $part->nodeValue;
		}
		return trim( (string) preg_replace( '~\s+~u', ' ', $said ) );
	};
	/** @return array<int,DOMElement> */
	$all    = static function ( string $path, ?DOMElement $from = null ) use ( $find ): array {
		$found = $find->query( $path, $from );
		return false === $found ? array() : array_values( array_filter( iterator_to_array( $found, false ), static fn( $node ): bool => $node instanceof DOMElement ) );
	};
	$labels = array();
	foreach ( $all( '//label[@for]' ) as $label ) {
		$labels[ $label->getAttribute( 'for' ) ] ??= $name_of( $label );
	}
	$controls = array();
	$same     = array();
	foreach ( $all( '//input|//select|//textarea' ) as $control ) {
		$type = 'input' === $control->nodeName ? strtolower( $control->getAttribute( 'type' ) ) : $control->nodeName;
		$name = $control->getAttribute( 'name' );
		if ( '' === $name || ! imported_design_is_field( strtoupper( $control->nodeName ), $type ) ) {
			continue;
		}
		$key            = imported_design_field_key( $name );
		$controls[]     = array( $control, $type, $name );
		$same[ $key ][] = $type;
	}
	$fields = array();
	foreach ( $controls as list( $control, $type, $name ) ) {
		$key    = imported_design_field_key( $name );
		$is_box = array( 'hidden', 'checkbox' ) === $same[ $key ];
		if ( $is_box && 'hidden' === $type ) {
			continue; // Sent for the box when it is empty.
		}
		$readable = ucfirst( trim( str_replace( array( '[]', '-', '_' ), array( '', ' ', ' ' ), $name ) ) );
		$label    = imported_design_first( $labels[ $control->getAttribute( 'id' ) ] ?? '', $name_of( $all( 'ancestor::label', $control )[0] ?? null ) );
		// A field the design hides or switches off cannot be asked for.
		$required = $control->hasAttribute( 'required' ) && 'hidden' !== $type && ! $control->hasAttribute( 'readonly' ) && ! $all( 'ancestor-or-self::*[@hidden or @disabled]', $control );
		if ( 'radio' === $type || ( 'checkbox' === $type && ! $is_box && ( count( $same[ $key ] ) > 1 || str_ends_with( $name, '[]' ) ) ) ) {
			$fields[ $key ]           ??= array(
				'label'    => imported_design_first( $words( $all( 'ancestor::fieldset[1]/legend', $control )[0] ?? null ), $readable ),
				'type'     => 'radio' === $type ? 'radio' : 'checkbox-multiple',
				'options'  => array(),
				'required' => false,
				'choice'   => true,
			);
			$fields[ $key ]['required'] = $fields[ $key ]['required'] || ( $required && 'radio' === $type );

			$value = $control->getAttribute( 'value' );
			// A browser sends `on` for a choice without a value, whichever it is. Then its label is the value.
			$fields[ $key ]['options'][] = imported_design_first( $value, $label, (string) ( count( $fields[ $key ]['options'] ) + 1 ) );
			continue;
		}
		$options = array();
		foreach ( $all( './/option', $control ) as $option ) {
			$options[] = $option->hasAttribute( 'value' ) ? $option->getAttribute( 'value' ) : $words( $option );
		}
		$choices = $options;
		$options = array_values( array_filter( $options, static fn( string $option ): bool => '' !== $option ) );
		if ( 'select' === $type && $control->hasAttribute( 'multiple' ) ) {
			$type = 'checkbox-multiple';
		} elseif ( 'select' === $type && ! $options ) {
			$type = 'text'; // Its choices are made by the design's script.
		}
		// Written in more than once: one answer with all of it.
		$joined = count( $same[ $key ] ) > 1 && ! in_array( $type, array( 'checkbox', 'checkbox-multiple' ), true );
		if ( $joined ) {
			$type     = 'textarea' === $type ? $type : 'text';
			$options  = array();
			$required = $required || ! empty( $fields[ $key ]['required'] );
			$label    = imported_design_first( $fields[ $key ]['label'] ?? '', $label );
		}
		$types          = array(
			'email'             => 'email',
			'tel'               => 'telephone',
			'url'               => 'url',
			'number'            => 'number',
			'textarea'          => 'textarea',
			'select'            => 'select',
			'checkbox'          => 'checkbox',
			'checkbox-multiple' => 'checkbox-multiple',
		);
		$fields[ $key ] = array(
			'label'    => imported_design_first( $label, $control->getAttribute( 'aria-label' ), $control->getAttribute( 'placeholder' ), $readable ),
			'type'     => $types[ $type ] ?? ( preg_match( '~^(?:full-?)?name$~', sanitize_title( $name ) ) ? 'name' : 'text' ),
			'options'  => $options,
			'required' => $required,
			'choice'   => 'select' === $control->nodeName || 'checkbox' === $type,
			'choices'  => $choices,
		) + ( $joined ? array( 'joined' => true ) : array() ) + ( $is_box ? array( 'box' => true ) : array() );
	}
	return $fields;
}

/**
 * What Jetpack makes of the same fields: its hidden inputs, and errors if the form came back.
 *
 * @param array<string,array<string,mixed>> $fields
 * @return array{hidden:string,errors:string,hash:string}
 */
function imported_design_jetpack_form( array $fields ): array {
	$quote = static fn( string $value ): string => str_replace( array( '&', '"', '[', ']', '<', '>' ), array( '&amp;', '&quot;', '&#91;', '&#93;', '&lt;', '&gt;' ), $value );
	$code  = '';
	foreach ( $fields as $key => $field ) {
		$options = implode( ',', array_map( static fn( string $option ): string => str_replace( ',', '&#044;', $quote( $option ) ), $field['options'] ) );
		$code   .= '[contact-field id="' . $quote( $key ) . '" label="' . $quote( $field['label'] ) . '" type="' . $field['type'] . '" imported="' . ( $field['choice'] ? 'choice' : 'text' ) . '"' . ( $field['required'] ? ' required="1"' : '' ) . ( '' === $options ? '' : ' options="' . $options . '"' ) . '/]';
	}
	$code .= '[contact-field id="' . IMPORTED_DESIGN_OTHER_FIELD . '" label="' . $quote( __( 'Other details', 'imported-design' ) ) . '" type="textarea"/]'; // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- The generated theme's own domain.
	// Jetpack shows its own thanks in place of a form just sent; here the form stays, so a second message can follow.
	$sent = $_GET['contact-form-sent'] ?? null; // phpcs:ignore WordPress.Security -- Put back as it was.
	unset( $_GET['contact-form-sent'] );
	$made = do_shortcode( '[contact-form]' . $code . '[/contact-form]' );
	if ( null !== $sent ) {
		$_GET['contact-form-sent'] = $sent;
	}
	$hidden = '';
	$hash   = '';
	preg_match_all( '~<input\b[^>]*>~', $made, $inputs );
	foreach ( $inputs[0] as $input ) {
		$tag = new WP_HTML_Tag_Processor( $input );
		if ( ! $tag->next_tag() || 'hidden' !== $tag->get_attribute( 'type' ) || str_starts_with( (string) $tag->get_attribute( 'name' ), 'f-' ) ) {
			continue;
		}
		$hidden .= $input;
		if ( 'contact-form-hash' === $tag->get_attribute( 'name' ) ) {
			$hash = (string) $tag->get_attribute( 'value' );
		}
	}
	preg_match_all( "~form-error-message'>(.*?)</li>~s", $made, $errors );
	return array(
		'hidden' => $hidden,
		'errors' => implode( ' ', array_map( 'wp_strip_all_tags', $errors[1] ) ),
		'hash'   => $hash,
	);
}

/**
 * Words in a form that are not the design's.
 *
 * Shortcodes run on the page after this, so brackets stand as two private
 * characters until canvas.php has the finished page. Other templates do not put
 * them back, so there they become round ones.
 */
function imported_design_words( string $words ): string {
	return strtr(
		$words,
		defined( 'IMPORTED_DESIGN_CANVAS' ) ? IMPORTED_DESIGN_BRACKETS : array(
			'[' => '(',
			']' => ')',
		)
	);
}

/** Give a form that came back with an error what the visitor had written. Outside canvas.php it comes back empty. */
function imported_design_refill( WP_HTML_Tag_Processor $tag, string $key, string $type, string $choice = '' ): void {
	// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Shown back to its sender; the tag processor escapes it.
	if ( ! defined( 'IMPORTED_DESIGN_CANVAS' ) || ! isset( $_POST[ $key ] ) ) {
		return;
	}
	$values = array_map( 'strval', array_values( array_filter( (array) wp_unslash( $_POST[ $key ] ), 'is_scalar' ) ) ) + array( '' );
	// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
	if ( 'OPTION' === $tag->get_tag() ) {
		$tag->set_attribute( 'selected', in_array( $choice, $values, true ) );
		return;
	}
	if ( 'TEXTAREA' === $tag->get_tag() ) {
		$tag->set_modifiable_text( imported_design_words( $values[0] ) );
	} elseif ( in_array( $type, array( 'radio', 'checkbox' ), true ) ) {
		$tag->set_attribute( 'checked', in_array( (string) ( $tag->get_attribute( 'value' ) ?? 'on' ), $values, true ) );
	} elseif ( 'INPUT' === $tag->get_tag() ) {
		$tag->set_attribute( 'value', imported_design_words( $values[0] ) );
	}
}

/**
 * Write in the form what became of its message: in the design's own line for it, or below the fields.
 *
 * A line with more than words in it is the design's to fill. See message.js for the rest.
 */
function imported_design_put_message( string $form, string $message ): string {
	$words = array( trim( html_entity_decode( $message, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), __( 'Close', 'imported-design' ) ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- The generated theme's own domain.
	wp_add_inline_script( 'imported-design-message', 'window.importedDesignMessage.say(...' . wp_json_encode( $words, JSON_HEX_TAG | JSON_HEX_AMP ) . ');' );
	$tag = new Imported_Design_Tags( $form );
	while ( $tag->next_tag() ) {
		if ( 'status' !== strtolower( (string) $tag->get_attribute( 'role' ) ) ) {
			continue;
		}
		$name                 = $tag->get_tag();
		list( $start, $from ) = $tag->place();
		if ( ! $tag->next_tag( array( 'tag_closers' => 'visit' ) ) || ! $tag->is_tag_closer() || $name !== $tag->get_tag() ) {
			break;
		}
		$line = new WP_HTML_Tag_Processor( substr( $form, $start, $from - $start ) );
		$line->next_tag();
		$line->set_attribute( 'data-message', true );
		$line->remove_attribute( 'hidden' );
		return substr( $form, 0, $start ) . $line->get_updated_html() . esc_html( imported_design_words( $message ) ) . substr( $form, $tag->place()[0] );
	}
	return $form . '<p data-message data-imported role="status">' . esc_html( imported_design_words( $message ) ) . '</p>';
}

/** One form of the design, without its closing tag, ready to be sent. */
function imported_design_form( string $form ): string {
	$form   = imported_design_name_fields( $form );
	$fields = imported_design_form_fields( $form );
	$tag    = new WP_HTML_Tag_Processor( $form );
	$tag->next_tag( array( 'tag_name' => 'form' ) );
	$thanks = (string) $tag->get_attribute( 'data-sent' );
	if ( imported_design_is_private( $form ) ) {
		$tag->remove_attribute( 'data-send' );
		return $tag->get_updated_html();
	}
	$jetpack = imported_design_forms_available() ? imported_design_jetpack_form( $fields ) : array( 'hash' => '' );
	if ( '' === $jetpack['hash'] && 'mail' === $tag->get_attribute( 'data-send-else' ) ) {
		$tag->remove_attribute( 'data-send' );
		return $tag->get_updated_html();
	}
	wp_enqueue_script( 'imported-design-message', get_theme_file_uri( 'message.js' ), array(), (string) filemtime( __DIR__ . '/message.js' ), true );
	if ( '' === $jetpack['hash'] ) {
		$tag->remove_attribute( 'data-send' );
		$tag->set_attribute( 'data-unsent', __( 'Your message was not sent. This form cannot receive messages at the moment.', 'imported-design' ) ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- The generated theme's own domain.
		$tag->set_attribute( 'data-unsent-close', __( 'Close', 'imported-design' ) ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- The generated theme's own domain.
		return $tag->get_updated_html();
	}
	// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- The nonce is checked here, and the form sent is only compared with this one.
	$sent    = (int) ( $_GET['contact-form-sent'] ?? 0 );
	$is_sent = $sent && ( $_GET['contact-form-hash'] ?? '' ) === $jetpack['hash'] && wp_verify_nonce( sanitize_key( $_GET['_wpnonce'] ?? '' ), 'contact-form-sent-' . $sent );
	// Jetpack leads on from a message it took. A form still here was refused, also when Jetpack does not say why.
	$returned = ! $is_sent && ( '' !== $jetpack['errors'] || ( isset( $_POST[ IMPORTED_DESIGN_FORM_FIELD ] ) && ( $_POST['contact-form-hash'] ?? '' ) === $jetpack['hash'] ) );
	// phpcs:enable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
	$message = '';
	if ( $is_sent ) {
		$message = '' !== $thanks ? $thanks : __( 'Thank you. Your message was sent.', 'imported-design' ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- The generated theme's own domain.
	} elseif ( $returned ) {
		$message = imported_design_has_card() ? __( 'Your message was not sent, because it has a card number in it. Please take the number out and send the message again.', 'imported-design' ) : ''; // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- The generated theme's own domain.
		$message = imported_design_first( $message, $jetpack['errors'], __( 'Your message was not sent. Please try again.', 'imported-design' ) ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- The generated theme's own domain.
	}

	$id = (string) $tag->get_attribute( 'id' );
	if ( '' === $id ) {
		$id = 'form-' . substr( $jetpack['hash'], 0, 8 );
		$tag->set_attribute( 'id', $id );
	}
	$tag->set_attribute( 'method', 'post' );
	if ( '' !== $message ) {
		$tag->set_attribute( 'data-answered', true );
	}
	if ( 'review' === $tag->get_attribute( 'data-send-step' ) ) {
		wp_enqueue_script( 'imported-design-review', get_theme_file_uri( 'review.js' ), array(), (string) filemtime( __DIR__ . '/review.js' ), true );
		wp_add_inline_script( 'imported-design-review', 'window.importedDesignSend=' . wp_json_encode( __( 'Send message', 'imported-design' ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- The generated theme's own domain.
	}
	// The address being shown, which on a list of articles is not that of the article at hand.
	$address = remove_query_arg( array( 'contact-form-id', 'contact-form-sent', 'contact-form-hash', '_wpnonce' ), wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Escaped as an address below.
	// Escaping drops characters, so only after it is the start sure to be one slash.
	// A `#` in it could only be part of a character's code, which the browser would read as that character.
	$tag->set_attribute( 'action', str_replace( '#', '%23', '/' . ltrim( esc_url_raw( '/' . ltrim( $address, '/' ) ), '/\\' ) ) . '#' . $id );
	foreach ( array( 'enctype', 'target', 'data-sent' ) as $attribute ) {
		$tag->remove_attribute( $attribute );
	}
	$key  = '';
	$seen = array();
	while ( $tag->next_tag() ) {
		$kind = $tag->get_tag();
		if ( in_array( $kind, array( 'INPUT', 'SELECT', 'TEXTAREA' ), true ) ) {
			$key = imported_design_field_key( (string) $tag->get_attribute( 'name' ) );
		} elseif ( 'OPTION' !== $kind && 'BUTTON' !== $kind ) {
			continue;
		}
		// A button may send the form elsewhere, or in a way WordPress cannot read.
		foreach ( array( 'formaction', 'formmethod', 'formenctype', 'formtarget' ) as $attribute ) {
			$tag->remove_attribute( $attribute );
		}
		$field = $fields[ $key ] ?? null;
		if ( null === $field || 'BUTTON' === $kind || ( 'INPUT' === $kind && ! imported_design_is_field( $kind, strtolower( (string) $tag->get_attribute( 'type' ) ) ) ) ) {
			continue;
		}
		$type   = strtolower( (string) $tag->get_attribute( 'type' ) );
		$is_one = 'INPUT' === $kind && in_array( $field['type'], array( 'radio', 'checkbox-multiple' ), true );
		$choice = '';
		if ( $is_one || 'OPTION' === $kind ) {
			$seen[ $key ] = ( $seen[ $key ] ?? -1 ) + 1;
			$choice       = ( $field['choices'] ?? $field['options'] )[ $seen[ $key ] ] ?? '';
		}
		if ( $is_one && in_array( $tag->get_attribute( 'value' ), array( null, '', true ), true ) ) {
			$tag->set_attribute( 'value', $choice );
		}
		if ( $returned && empty( $field['joined'] ) && ( empty( $field['box'] ) || 'hidden' !== $type ) ) {
			imported_design_refill( $tag, $key, $type, $choice );
		}
	}
	$html = $tag->get_updated_html();
	if ( '' !== $message ) {
		$html = imported_design_put_message( $html, $message );
	}
	$marks = array();
	foreach ( $fields as $key => $field ) {
		$marks[] = match ( true ) {
			! empty( $field['joined'] )          => '+',
			! empty( $field['box'] )             => '?',
			'checkbox-multiple' === $field['type'] => '*',
			default                              => '',
		} . $key;
	}
	return $html . '<span style="display:none" data-imported><input type="hidden" name="' . IMPORTED_DESIGN_FORM_FIELD . '" value="' . esc_attr( imported_design_sign_marks( $marks, $jetpack['hash'] ) ) . '"><input type="hidden" name="' . IMPORTED_DESIGN_ASKED_FIELD . '" disabled>' . $jetpack['hidden'] . '</span>';
}

/** Make the marked forms in a piece of the page ready to be sent, each by itself. */
function imported_design_connect_forms( string $html ): string {
	$tag  = new Imported_Design_Tags( $html );
	$made = '';
	$from = 0;
	$open = null;
	while ( $tag->next_tag(
		array(
			'tag_name'    => 'FORM',
			'tag_closers' => 'visit',
		)
	) ) {
		list( $start ) = $tag->place();
		if ( ! $tag->is_tag_closer() ) {
			$open = $open ?? ( 'wordpress' === $tag->get_attribute( 'data-send' ) ? $start : null ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- The value of an attribute.
			continue;
		}
		if ( null !== $open ) {
			$form = substr( $html, $open, $start - $open );
			// A block inside this one may have done it already.
			$made .= substr( $html, $from, $open - $from ) . ( str_contains( $form, 'name="' . IMPORTED_DESIGN_FORM_FIELD . '"' ) ? $form : imported_design_form( $form ) );
			$from  = $start;
			$open  = null;
		}
	}
	return $made . substr( $html, $from );
}

add_filter(
	'render_block_core/html',
	static function ( $html ) {
		return str_contains( $html, 'data-send' ) ? imported_design_connect_forms( $html ) : $html;
	},
	30
);

// The design's own script may show a preview or open a mail app instead, when the form is sent or its button is clicked.
// It must not stop the real sending. Pressing twice sends once. What the script added comes before WordPress' own fields,
// and the names of all but secret fields go with it, however it is sent. Which ones a visitor saw can only be seen here,
// as the design may have hidden fields or switched them off. Where WordPress cannot receive the form, the visitor is told
// so and the design's script hears nothing of it, as it may say thank you. A form to a mail address opens the mail app.
add_action(
	'wp_head',
	static function (): void {
		// phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- The value of an attribute.
		echo "<script>(function(){var secret='[type=password],[autocomplete*=\"cc-\" i],[autocomplete~=username i],[autocomplete~=current-password i],[autocomplete~=new-password i],[autocomplete~=one-time-code i]',bare=function(c){return c.name.replace(/\[.*$/,'')},asked=window.importedDesignAsked=function(f){var all=Array.from(f.elements).filter(function(c){return c.name}),no=all.filter(function(c){return c.matches(secret)}).map(bare);return JSON.stringify(all.filter(function(c){return !c.matches(':disabled')&&no.indexOf(bare(c))<0&&!c.closest('[data-imported]')}).map(function(c){return c.getClientRects().length&&getComputedStyle(c).visibility!=='hidden'?c.name:[c.name]}))},gone=new WeakSet();window.addEventListener('pageshow',function(e){if(e.persisted)gone=new WeakSet()});window.addEventListener('formdata',function(e){var f=e.target,d=e.formData,a=f.elements['" . esc_js( IMPORTED_DESIGN_ASKED_FIELD ) . "'],all=Array.from(d),ours;if(f.dataset.send!=='wordpress'||!a)return;ours=all.splice(all.findIndex(function(p){return p[0]==='" . esc_js( IMPORTED_DESIGN_FORM_FIELD ) . "'}),a.parentNode.querySelectorAll('input:enabled').length).concat([[a.name,asked(f)]]);all.concat(ours).map(function(p){d.delete(p[0]);return p}).forEach(function(p){d.append(p[0],p[1])})},true);window.addEventListener('click',function(e){var b=e.target.closest&&e.target.closest('button,input'),f=b&&b.form;if(f&&/^(submit|image)$/.test(b.type)&&(f.dataset.unsent||f.dataset.send==='wordpress'&&f.dataset.sendStep!=='review'))e.stopImmediatePropagation()},true);window.addEventListener('submit',function(e){var f=e.target;if(f.dataset.unsent){e.stopImmediatePropagation();if(/^\s*mailto:/i.test(f.getAttribute('action')))return;e.preventDefault();window.importedDesignMessage&&window.importedDesignMessage.say(f.dataset.unsent,f.dataset.unsentClose,f);return}if(f.dataset.send!=='wordpress')return;if(f.dataset.sendStep==='review'&&window.importedDesignReview&&window.importedDesignReview(e))return;e.stopImmediatePropagation();if(gone.has(f)){e.preventDefault();return}gone.add(f)},true)})()</script>\n";
	},
	1
);
