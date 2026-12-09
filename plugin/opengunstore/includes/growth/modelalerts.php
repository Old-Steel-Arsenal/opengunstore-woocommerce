<?php
/**
 * Growth — Model alerts
 *
 * "Tell me when the next <model> lists." Single used/surplus guns sell in 1-5
 * days, so a visitor on a model hub or a buyer's guide who finds nothing in
 * stock has nowhere to leave an email except the generic footer band. This
 * module gives them a per-model form and records the interest as a FluentCRM tag
 * `model-alert-<hub_slug>` (when FluentCRM is there) and tells the POS: asking
 * for an alert subscribes, so the POS gets contact.subscribed (tag
 * `model-alert-<hub_slug>`) and alert.requested.
 *
 * Delivery is NOT here. Nothing is sent when a gun lists: the manual new-arrivals
 * send (newarrivals.php) reads these tags and pins the matching pieces first for
 * the people who asked (owner decision: no automatic send).
 *
 * MODEL KEY. A model is a /firearms/<slug>/ hub: a row of the theme's Customizer
 * list `osa_model_links` ("Label | URL | Image | filter,slugs"). The hub slug is
 * the last path segment of the row URL; a product belongs to the hub when one of
 * its pa_model term slugs is among the row's filter slugs. No slug table lives
 * here: adding a hub stays the zero-code Customizer step, and the theme's own
 * parser is used when the theme is active.
 *
 * PUBLIC CONTRACT (for the theme):
 *   do_action( 'osa_model_alert_form', $hub_slug );   // echoes the form, or nothing
 * `$hub_slug` = last path segment of the hub row URL, e.g. 'mosin-nagant'. An
 * unknown slug renders nothing (and the submit handler refuses it too).
 * Single blog posts get the form appended automatically (see
 * osa_ma_append_to_post()).
 *
 * The form is a capture.php form (src=model_alert): same AJAX endpoint, same
 * contact path, same welcome email. Only the pieces capture.php cannot know live
 * here: the hub check, the tag and the alert event.
 *
 * Function prefix: osa_ma_*.
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'OSA_MA_TAG_PREFIX' ) ) {
	define( 'OSA_MA_TAG_PREFIX', 'model-alert-' );
}

/* -------------------------------------------------------------------------
 * 1) Hubs: parsed from the theme's `osa_model_links` rows.
 * ---------------------------------------------------------------------- */

/**
 * The theme's row text -> rows, same format and same skipping rule as the
 * theme's osa_model_links_items(): "Label | URL | ImageURL? | FilterSlugs?",
 * a row without label or URL is dropped. Only used when the theme (or a child
 * of it) does not provide that function.
 *
 * @return array<int,array{label:string,url:string,img:string,slugs:string}>
 */
function osa_ma_parse_rows( $raw ) {
	$out = array();
	foreach ( preg_split( "/\r?\n/", (string) $raw ) as $line ) {
		$parts = array_map( 'trim', explode( '|', (string) $line ) );
		$label = isset( $parts[0] ) ? $parts[0] : '';
		$url   = isset( $parts[1] ) ? $parts[1] : '';
		if ( '' === $label || '' === $url ) {
			continue;
		}
		$out[] = array(
			'label' => $label,
			'url'   => $url,
			'img'   => isset( $parts[2] ) ? $parts[2] : '',
			'slugs' => isset( $parts[3] ) ? $parts[3] : '',
		);
	}
	return $out;
}

/** Last path segment of a hub URL, lower-case: '/firearms/mosin-nagant/' -> 'mosin-nagant'. */
function osa_ma_hub_slug( $url ) {
	$path = wp_parse_url( (string) $url, PHP_URL_PATH );
	$path = trim( (string) $path, '/' );
	if ( '' === $path ) {
		return '';
	}
	$segments = explode( '/', $path );
	return preg_replace( '/[^a-z0-9-]/', '', strtolower( end( $segments ) ) );
}

/**
 * Rows -> hubs keyed by hub slug. A row with no filter slugs matches no product
 * (same rule as the theme's osa_model_link_for_product(): otherwise the first
 * slug-less row would swallow everything), so it is not a hub here either.
 * The first row wins when two rows share a slug.
 *
 * @return array<string,array{slug:string,label:string,url:string,path:string,filter:string[]}>
 */
function osa_ma_normalize_rows( array $rows ) {
	$hubs = array();
	foreach ( $rows as $row ) {
		$slug = osa_ma_hub_slug( $row['url'] );
		if ( '' === $slug || isset( $hubs[ $slug ] ) ) {
			continue;
		}
		$filter = array();
		foreach ( explode( ',', (string) $row['slugs'] ) as $s ) {
			$s = strtolower( trim( $s ) );
			if ( '' !== $s ) {
				$filter[] = $s;
			}
		}
		if ( ! $filter ) {
			continue;
		}
		$hubs[ $slug ] = array(
			'slug'   => $slug,
			'label'  => (string) $row['label'],
			'url'    => (string) $row['url'],
			'path'   => '/' . trim( (string) wp_parse_url( (string) $row['url'], PHP_URL_PATH ), '/' ) . '/',
			'filter' => array_values( array_unique( $filter ) ),
		);
	}
	return $hubs;
}

/** The live hub list. */
function osa_ma_hubs() {
	if ( function_exists( 'osa_model_links_items' ) ) {
		$rows = osa_model_links_items();
	} else {
		$default = defined( 'OSA_MODEL_LINKS_DEFAULT' ) ? OSA_MODEL_LINKS_DEFAULT : '';
		$rows    = osa_ma_parse_rows( get_theme_mod( 'osa_model_links', $default ) );
	}
	return osa_ma_normalize_rows( (array) $rows );
}

/** One hub by slug, or null. */
function osa_ma_hub( $slug, $hubs = null ) {
	$hubs = ( null === $hubs ) ? osa_ma_hubs() : $hubs;
	$slug = strtolower( trim( (string) $slug ) );
	return isset( $hubs[ $slug ] ) ? $hubs[ $slug ] : null;
}

/** pa_model term slugs -> the hub slugs that own them (a piece can match several). */
function osa_ma_match_hubs( array $term_slugs, array $hubs ) {
	$term_slugs = array_map( 'strtolower', $term_slugs );
	$out        = array();
	foreach ( $hubs as $slug => $hub ) {
		if ( array_intersect( $hub['filter'], $term_slugs ) ) {
			$out[] = $slug;
		}
	}
	return $out;
}

/** Hub slugs a product belongs to. */
function osa_ma_product_hubs( $product_id, array $hubs ) {
	if ( ! $hubs || ! function_exists( 'wc_get_product_terms' ) ) {
		return array();
	}
	$terms = wc_get_product_terms( (int) $product_id, 'pa_model', array( 'fields' => 'slugs' ) );
	return is_array( $terms ) ? osa_ma_match_hubs( $terms, $hubs ) : array();
}

/** Tag slug <-> hub slug. */
function osa_ma_tag_slug( $hub_slug ) {
	return OSA_MA_TAG_PREFIX . $hub_slug;
}
function osa_ma_hub_from_tag_slug( $tag_slug ) {
	return ( 0 === strpos( (string) $tag_slug, OSA_MA_TAG_PREFIX ) ) ? substr( (string) $tag_slug, strlen( OSA_MA_TAG_PREFIX ) ) : '';
}

/* -------------------------------------------------------------------------
 * 2) The form.
 * ---------------------------------------------------------------------- */

/**
 * The form markup for a hub, '' when the hub is unknown.
 *
 * @param string $context 'hub' (under a catalog grid) or 'post' (appended to an article).
 */
function osa_ma_form_html( $hub_slug, $context = 'hub' ) {
	$hub = osa_ma_hub( $hub_slug );
	if ( ! $hub ) {
		return '';
	}
	$label = $hub['label'];
	$form  = osa_capture_form_html(
		'model_alert',
		array(
			'btn' => 'Alert me &rarr;',
			'hub' => $hub['slug'],
		)
	);
	// The consent line sits inside the form so it is read next to the button and
	// disappears with it on success.
	$consent = '<p class="osa-ma__fine">' . esc_html( sprintf( 'We\'ll email you when we list more %s. Unsubscribe anytime.', $label ) ) . '</p>';
	$form    = str_replace( '</form>', $consent . '</form>', $form );

	return '<div class="osa-ma osa-ma--' . esc_attr( $context ) . '" data-hub="' . esc_attr( $hub['slug'] ) . '">'
		. '<div class="osa-ma__head">' . esc_html( sprintf( 'Want an email when we list more %s?', $label ) ) . '</div>'
		. '<div class="osa-cap-inline">' . $form . '</div>'
		. '</div>';
}

function osa_ma_render_form( $hub_slug = '' ) {
	echo osa_ma_form_html( is_string( $hub_slug ) ? $hub_slug : '', 'hub' ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
}

/* -------------------------------------------------------------------------
 * 3) Auto-append to articles that link to one hub.
 * ---------------------------------------------------------------------- */

/**
 * The hub a piece of content is "about": the hub it links to most often. A
 * guide that links two hubs the same number of times is a roundup, not about
 * either, and gets no form. Links are matched on the path of the hub URL, with
 * or without host (own host only), query and fragment ignored.
 *
 * @return array|null hub row, or null.
 */
function osa_ma_content_hub( $content, array $hubs, $home_host = '' ) {
	if ( ! $hubs || false === stripos( (string) $content, '<a' ) ) {
		return null;
	}
	$by_path = array();
	foreach ( $hubs as $slug => $hub ) {
		$by_path[ $hub['path'] ] = $slug;
	}
	if ( ! preg_match_all( '/<a\b[^>]*?\shref\s*=\s*(["\'])(.*?)\1/is', (string) $content, $m ) ) {
		return null;
	}
	$counts = array(); // hub slug => links; insertion order = first linked.
	foreach ( $m[2] as $href ) {
		$parts = wp_parse_url( html_entity_decode( trim( $href ) ) );
		if ( ! $parts || empty( $parts['path'] ) ) {
			continue;
		}
		if ( ! empty( $parts['host'] ) && strcasecmp( preg_replace( '/^www\./i', '', $parts['host'] ), preg_replace( '/^www\./i', '', (string) $home_host ) ) !== 0 ) {
			continue;
		}
		$path = '/' . trim( $parts['path'], '/' ) . '/';
		if ( isset( $by_path[ $path ] ) ) {
			$slug            = $by_path[ $path ];
			$counts[ $slug ] = isset( $counts[ $slug ] ) ? $counts[ $slug ] + 1 : 1;
		}
	}
	if ( ! $counts ) {
		return null;
	}
	arsort( $counts ); // stable on PHP 8; ties are rejected below so order among them is moot.
	$slugs = array_keys( $counts );
	if ( isset( $slugs[1] ) && $counts[ $slugs[0] ] === $counts[ $slugs[1] ] ) {
		return null;
	}
	return $hubs[ $slugs[0] ];
}

function osa_ma_append_to_post( $content ) {
	// Priority 20: after wpautop (10), so the form markup is never re-wrapped.
	if ( is_admin() || is_feed() || ! is_main_query() || ! in_the_loop() || doing_filter( 'get_the_excerpt' ) ) {
		return $content;
	}
	if ( ! is_singular( apply_filters( 'osa_ma_post_types', array( 'post' ) ) ) ) {
		return $content;
	}
	static $done = array();
	$pid = get_the_ID();
	if ( isset( $done[ $pid ] ) ) {
		return $content;
	}
	$hub = osa_ma_content_hub( $content, osa_ma_hubs(), (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	if ( ! $hub ) {
		return $content;
	}
	$done[ $pid ] = true;
	return $content . osa_ma_form_html( $hub['slug'], 'post' );
}

/* -------------------------------------------------------------------------
 * 4) Submission guard, called from osa_capture_handle() for src=model_alert,
 *    after its own nonce and rate limit.
 * ---------------------------------------------------------------------- */

/**
 * Validate a model_alert submission. Returns the hub row, or sends the JSON
 * error and exits.
 */
function osa_ma_request_hub() {
	$hub = osa_ma_hub( isset( $_POST['hub'] ) ? sanitize_text_field( wp_unslash( $_POST['hub'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- osa_capture_guard() verified it.
	if ( ! $hub ) {
		wp_send_json_error( array( 'msg' => 'Something went wrong — please try again.' ), 400 );
	}
	return $hub;
}

/**
 * Tag the contact for a hub. Creates the tag on demand.
 *
 * @return bool true when the contact did NOT already carry the tag.
 */
function osa_ma_tag_contact( $contact, array $hub ) {
	$slug = osa_ma_tag_slug( $hub['slug'] );
	$had  = $contact->tags && $contact->tags->pluck( 'slug' )->contains( $slug );
	// "Interest:" is the title prefix the CRM groups interest tags under.
	$tag = osa_capture_get_tag( $slug, 'Interest: Model Alert - ' . $hub['label'] );
	if ( $tag ) {
		$contact->attachTags( array( $tag->id ) );
	}
	// Dual-report to the POS (pos-events.php), every time the alert is
	// (re-)requested: the POS dedupes. Outside the tag check on purpose: a
	// FluentCRM tag that cannot be resolved must not hide the request from the
	// POS. The contact.subscribed that goes with it is the caller's (capture.php).
	osa_ma_emit_alert( (string) $contact->email, $hub );
	return ! $had;
}

/** Tell the POS this address asked about the hub's model. */
function osa_ma_emit_alert( $email, array $hub ) {
	return osa_pos_emit( 'alert.requested', osa_pos_alert_payload( array(
		'email'       => $email,
		'kind'        => 'model',
		'model_key'   => $hub['slug'],
		'model_label' => $hub['label'],
	) ) );
}

/* -------------------------------------------------------------------------
 * 5) Who asked: contact id -> hub slugs, for the manual send.
 * ---------------------------------------------------------------------- */

/**
 * Every contact carrying a `model-alert-*` tag, as contact id => hub slugs.
 * Status is NOT filtered here (the sender hydrates only the contacts it needs
 * and filters on 'subscribed' there).
 *
 * @return array<int,string[]>|null null = the lookup FAILED. An empty array
 *         means nobody asked; the caller must keep the two apart, like
 *         osa_na_recipients() does for the main audience.
 */
function osa_ma_alert_map() {
	if ( ! function_exists( 'fluentCrmDb' ) ) {
		return array();
	}
	try {
		$tags = fluentCrmDb()->table( 'fc_tags' )->where( 'slug', 'like', OSA_MA_TAG_PREFIX . '%' )->get();
		if ( is_object( $tags ) && method_exists( $tags, 'all' ) ) {
			$tags = $tags->all();
		}
		$hub_by_tag = array();
		foreach ( (array) $tags as $t ) {
			$hub = osa_ma_hub_from_tag_slug( $t->slug );
			if ( '' !== $hub ) {
				$hub_by_tag[ (int) $t->id ] = $hub;
			}
		}
		if ( ! $hub_by_tag ) {
			return array();
		}
		$rows = fluentCrmDb()->table( 'fc_subscriber_pivot' )
			->where( 'object_type', 'FluentCrm\App\Models\Tag' )
			->whereIn( 'object_id', array_keys( $hub_by_tag ) )
			->get();
		if ( is_object( $rows ) && method_exists( $rows, 'all' ) ) {
			$rows = $rows->all();
		}
		$map = array();
		foreach ( (array) $rows as $r ) {
			$map[ (int) $r->subscriber_id ][] = $hub_by_tag[ (int) $r->object_id ];
		}
		foreach ( $map as $id => $hubs ) {
			$map[ $id ] = array_values( array_unique( $hubs ) );
		}
		return $map;
	} catch ( \Throwable $e ) {
		error_log( '[osa-growth/modelalerts] alert lookup failed: ' . get_class( $e ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return null;
	}
}

/** Subscribed contacts by id (the alert-only recipients of a send). null = lookup failed. */
function osa_ma_subscribed_contacts( array $ids ) {
	if ( ! $ids ) {
		return array();
	}
	try {
		$subs = \FluentCrm\App\Models\Subscriber::whereIn( 'id', array_map( 'intval', $ids ) )
			->where( 'status', 'subscribed' )
			->orderBy( 'id', 'asc' )
			->get();
		return $subs ? $subs->all() : array();
	} catch ( \Throwable $e ) {
		error_log( '[osa-growth/modelalerts] contact lookup failed: ' . get_class( $e ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return null;
	}
}

/** The hooks. Plugin::boot() calls this while the module runs. */
function osa_ma_register() {
	add_action( 'osa_model_alert_form', 'osa_ma_render_form', 10, 1 );
	add_filter( 'the_content', 'osa_ma_append_to_post', 20 );
}
