<?php
/**
 * Plugin Name: Apiro Auto SEO Metadata Filler
 * Description: Automatically fills Yoast SEO title, meta description, and focus keyphrase from post title/content. Auto-runs when content is published or updated, plus a full admin dashboard to browse, edit, and bulk-process.
 * Version:     1.1.0
 * Author:      Fakhrul Alam
 * License:     GPL-2.0+
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: apiro-auto-seo-metadata-filler
 * Requires at least: 6.0
 * Tested up to: 7.0
 * Requires PHP: 8.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AYAF_BATCH_SIZE', 20 );
define( 'AYAF_OFFSET_OPTION', 'ayaf_bulk_offset' );
define( 'AYAF_STATS_OPTION', 'ayaf_bulk_stats' );
define( 'AYAF_LOG_OPTION', 'ayaf_change_log' );
define( 'AYAF_LOG_LIMIT', 500 );
define( 'AYAF_VERSION', '1.1.0' );
define( 'AYAF_KEY_MASK', '********' );
define( 'AYAF_CIPHER_PREFIX', 'ayaf:enc:' );
// Values filled in while a post was still a draft, so publishing can refresh them.
define( 'AYAF_DRAFT_META', '_ayaf_draft_fill' );

/* -------------------------------------------------------------------------
 * API key storage: encrypted in the database, masked in the browser
 * ---------------------------------------------------------------------- */
function ayaf_encryption_key() {
	return hash( 'sha256', wp_salt( 'auth' ) . wp_salt( 'secure_auth' ), true );
}

function ayaf_encrypt( $value ) {
	if ( '' === $value || 0 === strpos( $value, AYAF_CIPHER_PREFIX ) || ! function_exists( 'openssl_encrypt' ) ) {
		return $value;
	}
	$iv     = random_bytes( 16 );
	$cipher = openssl_encrypt( $value, 'aes-256-cbc', ayaf_encryption_key(), OPENSSL_RAW_DATA, $iv );
	return false === $cipher ? $value : AYAF_CIPHER_PREFIX . base64_encode( $iv . $cipher );
}

function ayaf_get_api_key() {
	$value = (string) get_option( 'ayaf_custom_api_key', '' );
	if ( 0 !== strpos( $value, AYAF_CIPHER_PREFIX ) ) {
		return $value;
	}
	$raw = base64_decode( substr( $value, strlen( AYAF_CIPHER_PREFIX ) ), true );
	if ( ! is_string( $raw ) || strlen( $raw ) <= 16 || ! function_exists( 'openssl_decrypt' ) ) {
		return '';
	}
	$plain = openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', ayaf_encryption_key(), OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
	return is_string( $plain ) ? $plain : '';
}

function ayaf_get_masked_api_key() {
	return '' === (string) get_option( 'ayaf_custom_api_key', '' ) ? '' : AYAF_KEY_MASK;
}

// Encrypt a key that version 1.0.0 saved as plain text.
add_action( 'plugins_loaded', 'ayaf_encrypt_stored_key' );
function ayaf_encrypt_stored_key() {
	$stored    = (string) get_option( 'ayaf_custom_api_key', '' );
	$encrypted = ayaf_encrypt( $stored );
	if ( $encrypted !== $stored ) {
		update_option( 'ayaf_custom_api_key', $encrypted );
	}
}

/* -------------------------------------------------------------------------
 * Stopwords
 * ---------------------------------------------------------------------- */
function ayaf_stopwords() {
	return array(
		'a','about','above','after','again','against','all','am','an','and','any','are',
		'as','at','be','because','been','before','being','below','between','both','but',
		'by','can','could','did','do','does','doing','down','during','each','few','for',
		'from','further','had','has','have','having','he','her','here','hers','herself',
		'him','himself','his','how','i','if','in','into','is','it','its','itself','just',
		'me','more','most','my','myself','no','nor','not','now','of','off','on','once',
		'only','or','other','our','ours','ourselves','out','over','own','same','she',
		'should','so','some','such','than','that','the','their','theirs','them',
		'themselves','then','there','these','they','this','those','through','to','too',
		'under','until','up','very','was','we','were','what','when','where','which',
		'while','who','whom','why','will','with','you','your','yours','yourself',
		'yourselves','best','top','guide','how','vs','new','part','ultimate',
	);
}

/* -------------------------------------------------------------------------
 * Text helpers
 * ---------------------------------------------------------------------- */
function ayaf_plain_text_from_content( $content ) {
	$content = preg_replace( '/<!--.*?-->/s', '', $content );
	$content = strip_shortcodes( $content );
	$content = wp_strip_all_tags( $content );
	$content = html_entity_decode( $content, ENT_QUOTES, 'UTF-8' );
	$content = preg_replace( '/\s+/u', ' ', $content );
	return trim( $content );
}

function ayaf_truncate_at_word( $text, $limit ) {
	$text = trim( $text );
	if ( function_exists( 'mb_strlen' ) ) {
		if ( mb_strlen( $text ) <= $limit ) {
			return array( 'text' => $text, 'truncated' => false );
		}
		$cut = mb_substr( $text, 0, $limit );
	} else {
		if ( strlen( $text ) <= $limit ) {
			return array( 'text' => $text, 'truncated' => false );
		}
		$cut = substr( $text, 0, $limit );
	}
	$last_space = strrpos( $cut, ' ' );
	if ( false !== $last_space && $last_space > 0 ) {
		$cut = substr( $cut, 0, $last_space );
	}
	return array( 'text' => rtrim( $cut, " \t\n\r\0\x0B.,;:-" ), 'truncated' => true );
}

/* -------------------------------------------------------------------------
 * AI Generator (Pollinations.ai)
 * ---------------------------------------------------------------------- */
function ayaf_generate_ai_fields( $post_title, $post_content ) {
	$plain_content = ayaf_plain_text_from_content( $post_content );
	$truncated_content = mb_strimwidth( $plain_content, 0, 1500, '...' );

	$system_prompt = "You are a professional SEO expert. You must respond with ONLY a valid, raw JSON object. Do not wrap your response in markdown code blocks like ```json ... ```. Output exactly the raw JSON and nothing else. The JSON must contain exactly three keys: 'title', 'metadesc', and 'focuskw'.
Guidelines:
1. 'title': Catchy SEO title, maximum 60 characters, containing the main topic.
2. 'metadesc': Captivating search meta description, maximum 155 characters, summarizing the content with a call to action.
3. 'focuskw': A 1-to-3 word focus keyphrase representing the target search query.

Input post:
Title: {$post_title}
Content: {$truncated_content}";

	$body = array(
		'messages' => array(
			array( 'role' => 'system', 'content' => $system_prompt ),
			array( 'role' => 'user', 'content' => "Generate SEO metadata." ),
		),
		'response_format' => array( 'type' => 'json_object' ),
	);

	$response = wp_remote_post( 'https://text.pollinations.ai/', array(
		'headers'     => array( 'Content-Type' => 'application/json' ),
		'body'        => wp_json_encode( $body ),
		'timeout'     => 15,
	) );

	if ( is_wp_error( $response ) ) {
		return array( 'error' => $response->get_error_message() );
	}

	$response_code = wp_remote_retrieve_response_code( $response );
	if ( 200 !== $response_code ) {
		return array( 'error' => 'HTTP status code ' . $response_code );
	}

	$response_body = wp_remote_retrieve_body( $response );
	$response_body = trim( $response_body );

	// Strip reasoning blocks if present
	$response_body = preg_replace( '/<thought>[\s\S]*?<\/thought>/i', '', $response_body );
	$response_body = preg_replace( '/<think>[\s\S]*?<\/think>/i', '', $response_body );
	$response_body = trim( $response_body );

	// Strip markdown blocks if present
	if ( preg_match( '/^```(?:json)?\s*([\s\S]*?)\s*```$/i', $response_body, $matches ) ) {
		$response_body = trim( $matches[1] );
	}

	$data = json_decode( $response_body, true );
	if ( ! is_array( $data ) ) {
		// Try to extract JSON between { and }
		$start = strpos( $response_body, '{' );
		$end = strrpos( $response_body, '}' );
		if ( false !== $start && false !== $end && $end > $start ) {
			$json_candidate = substr( $response_body, $start, $end - $start + 1 );
			$data = json_decode( $json_candidate, true );
		}
	}

	if ( ! is_array( $data ) || ! isset( $data['title'] ) || ! isset( $data['metadesc'] ) || ! isset( $data['focuskw'] ) ) {
		return array( 'error' => 'Invalid or missing fields in AI JSON response.' );
	}

	return array(
		'title'    => sanitize_text_field( $data['title'] ),
		'metadesc' => sanitize_text_field( $data['metadesc'] ),
		'focuskw'  => sanitize_text_field( $data['focuskw'] ),
	);
}

/* -------------------------------------------------------------------------
 * WordPress Core AI Client Generator (WordPress 7.0+)
 * ---------------------------------------------------------------------- */
function ayaf_generate_wp_core_ai_fields( $post_title, $post_content ) {
	if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
		return array( 'error' => 'WordPress Core AI Client is not available (requires WordPress 7.0+).' );
	}

	$plain_content = ayaf_plain_text_from_content( $post_content );
	$truncated_content = mb_strimwidth( $plain_content, 0, 1500, '...' );

	$prompt = "You are a professional SEO expert. Generate SEO metadata (title, metadesc, and focuskw) for the following content.
Input post:
Title: {$post_title}
Content: {$truncated_content}";

	$schema = array(
		'type' => 'object',
		'properties' => array(
			'title'    => array( 'type' => 'string', 'description' => 'Catchy SEO title, max 60 chars' ),
			'metadesc' => array( 'type' => 'string', 'description' => 'Search meta description, max 155 chars' ),
			'focuskw'  => array( 'type' => 'string', 'description' => '1-to-3 word focus keyphrase' ),
		),
		'required' => array( 'title', 'metadesc', 'focuskw' ),
	);

	$response = wp_ai_client_prompt( $prompt )
		->as_json_response( $schema )
		->generate_text();

	if ( is_wp_error( $response ) ) {
		return array( 'error' => $response->get_error_message() );
	}

	$data = json_decode( $response, true );
	if ( ! is_array( $data ) || empty( $data['title'] ) || empty( $data['metadesc'] ) || empty( $data['focuskw'] ) ) {
		return array( 'error' => 'Invalid or missing fields in WordPress Core AI Client response.' );
	}

	return array(
		'title'    => sanitize_text_field( $data['title'] ),
		'metadesc' => sanitize_text_field( $data['metadesc'] ),
		'focuskw'  => sanitize_text_field( $data['focuskw'] ),
	);
}

/* -------------------------------------------------------------------------
 * Custom AI Generator
 * ---------------------------------------------------------------------- */
function ayaf_generate_custom_ai_fields( $post_title, $post_content ) {
	$url   = get_option( 'ayaf_custom_api_url', '' );
	$key   = ayaf_get_api_key();
	$model = get_option( 'ayaf_custom_api_model', '' );

	if ( empty( $url ) || empty( $key ) || empty( $model ) ) {
		return array( 'error' => 'Custom AI credentials not configured in settings.' );
	}

	$base_url = rtrim( $url, '/' );
	if ( false === strpos( $base_url, '/chat/completions' ) ) {
		$endpoint = $base_url . '/chat/completions';
	} else {
		$endpoint = $base_url;
	}

	$plain_content = ayaf_plain_text_from_content( $post_content );
	$truncated_content = mb_strimwidth( $plain_content, 0, 1500, '...' );

	$system_prompt = "You are a professional SEO expert. You must respond with ONLY a valid, raw JSON object. Do not wrap your response in markdown code blocks like ```json ... ```. Output exactly the raw JSON and nothing else. The JSON must contain exactly three keys: 'title', 'metadesc', and 'focuskw'.
Guidelines:
1. 'title': Catchy SEO title, maximum 60 characters, containing the main topic.
2. 'metadesc': Captivating search meta description, maximum 155 characters, summarizing the content with a call to action.
3. 'focuskw': A 1-to-3 word focus keyphrase representing the target search query.

Input post:
Title: {$post_title}
Content: {$truncated_content}";

	$body = array(
		'model'           => $model,
		'messages'        => array(
			array( 'role' => 'system', 'content' => $system_prompt ),
			array( 'role' => 'user', 'content' => "Generate SEO metadata." ),
		),
		'response_format' => array( 'type' => 'json_object' ),
	);

	$response = wp_remote_post( $endpoint, array(
		'headers'     => array(
			'Content-Type'  => 'application/json',
			'Authorization' => 'Bearer ' . $key,
		),
		'body'        => wp_json_encode( $body ),
		'timeout'     => 20,
	) );

	if ( is_wp_error( $response ) ) {
		return array( 'error' => $response->get_error_message() );
	}

	$response_code = wp_remote_retrieve_response_code( $response );
	if ( 200 !== $response_code ) {
		$body_msg = wp_remote_retrieve_body( $response );
		$err_payload = json_decode( $body_msg, true );
		if ( is_array( $err_payload ) && isset( $err_payload['error']['message'] ) ) {
			return array( 'error' => 'API Error: ' . $err_payload['error']['message'] );
		}
		return array( 'error' => 'HTTP Status ' . $response_code );
	}

	$response_body = wp_remote_retrieve_body( $response );
	$response_body = trim( $response_body );

	// Strip reasoning blocks if present
	$response_body = preg_replace( '/<thought>[\s\S]*?<\/thought>/i', '', $response_body );
	$response_body = preg_replace( '/<think>[\s\S]*?<\/think>/i', '', $response_body );
	$response_body = trim( $response_body );

	// Strip markdown blocks if present
	if ( preg_match( '/^```(?:json)?\s*([\s\S]*?)\s*```$/i', $response_body, $matches ) ) {
		$response_body = trim( $matches[1] );
	}

	$data = json_decode( $response_body, true );
	if ( ! is_array( $data ) ) {
		$start = strpos( $response_body, '{' );
		$end = strrpos( $response_body, '}' );
		if ( false !== $start && false !== $end && $end > $start ) {
			$json_candidate = substr( $response_body, $start, $end - $start + 1 );
			$data = json_decode( $json_candidate, true );
		}
	}

	if ( ! is_array( $data ) || ! isset( $data['title'] ) || ! isset( $data['metadesc'] ) || ! isset( $data['focuskw'] ) ) {
		return array( 'error' => 'Invalid or missing fields in API JSON response.' );
	}

	return array(
		'title'    => sanitize_text_field( $data['title'] ),
		'metadesc' => sanitize_text_field( $data['metadesc'] ),
		'focuskw'  => sanitize_text_field( $data['focuskw'] ),
	);
}

/* -------------------------------------------------------------------------
 * Generators (Classic)
 * ---------------------------------------------------------------------- */
function ayaf_generate_seo_title( $post_title ) {
	$site_name = get_bloginfo( 'name' );
	$suffix    = $site_name ? ' - ' . $site_name : '';
	$max_total = 60;
	$max_title = $max_total - strlen( $suffix );

	if ( $max_title < 10 ) {
		$trimmed = ayaf_truncate_at_word( $post_title, $max_total );
		return $trimmed['text'];
	}

	if ( strlen( $post_title ) > $max_title ) {
		$trimmed = ayaf_truncate_at_word( $post_title, $max_title );
		return $trimmed['text'] . $suffix;
	}

	return $post_title . $suffix;
}

function ayaf_generate_meta_description( $post_content ) {
	$plain = ayaf_plain_text_from_content( $post_content );
	if ( '' === $plain ) {
		return '';
	}
	$result = ayaf_truncate_at_word( $plain, 155 );
	$desc   = $result['text'];
	if ( $result['truncated'] ) {
		$desc .= '...';
	}
	return $desc;
}

function ayaf_generate_focus_keyphrase( $post_title ) {
	$stopwords = ayaf_stopwords();
	$title     = strtolower( $post_title );
	$title     = preg_replace( '/[^\p{L}\p{N}\s\-]/u', ' ', $title );
	$words     = preg_split( '/\s+/', trim( $title ) );

	$tagged = array();
	foreach ( $words as $word ) {
		$clean = trim( $word, '-' );
		if ( '' === $clean ) {
			continue;
		}
		$is_significant = strlen( $clean ) > 2 && ! in_array( $clean, $stopwords, true );
		$tagged[] = array(
			'word'         => $word,
			'clean'        => $clean,
			'significant'  => $is_significant,
		);
	}

	if ( empty( $tagged ) ) {
		return '';
	}

	$best_run    = array();
	$current_run = array();
	foreach ( $tagged as $t ) {
		if ( $t['significant'] ) {
			$current_run[] = $t;
		} else {
			if ( count( $current_run ) > count( $best_run ) ) {
				$best_run = $current_run;
			}
			$current_run = array();
		}
	}
	if ( count( $current_run ) > count( $best_run ) ) {
		$best_run = $current_run;
	}

	if ( count( $best_run ) >= 2 ) {
		$phrase = array_slice( $best_run, 0, 4 );
		return implode( ' ', array_column( $phrase, 'clean' ) );
	}

	$significant = array();
	foreach ( $tagged as $t ) {
		if ( $t['significant'] ) {
			$significant[] = $t['clean'];
			if ( count( $significant ) >= 3 ) {
				break;
			}
		}
	}

	if ( empty( $significant ) ) {
		return '';
	}

	return implode( ' ', $significant );
}

/* -------------------------------------------------------------------------
 * Change log helpers
 * ---------------------------------------------------------------------- */
function ayaf_log_change( $post_id, $field, $old_value, $new_value ) {
	$post = get_post( $post_id );
	if ( ! $post ) {
		return;
	}
	$log   = get_option( AYAF_LOG_OPTION, array() );
	$entry = array(
		'id'         => $post_id,
		'title'      => $post->post_title,
		'type'       => $post->post_type,
		'field'      => $field,
		'old_value'  => $old_value,
		'new_value'  => $new_value,
		'timestamp'  => current_time( 'mysql' ),
	);
	array_unshift( $log, $entry );
	if ( count( $log ) > AYAF_LOG_LIMIT ) {
		$log = array_slice( $log, 0, AYAF_LOG_LIMIT );
	}
	update_option( AYAF_LOG_OPTION, $log, false );
}

function ayaf_get_yoast_fields( $post_id ) {
	return array(
		'title'    => get_post_meta( $post_id, '_yoast_wpseo_title', true ),
		'metadesc' => get_post_meta( $post_id, '_yoast_wpseo_metadesc', true ),
		'focuskw'  => get_post_meta( $post_id, '_yoast_wpseo_focuskw', true ),
	);
}

/* -------------------------------------------------------------------------
 * Core fill function
 *
 * Only empty fields are filled, plus any field names listed in $refresh.
 * ---------------------------------------------------------------------- */
function ayaf_fill_yoast_fields( $post_id, $refresh = array() ) {
	$result = array(
		'title_filled'  => false,
		'desc_filled'   => false,
		'kw_filled'     => false,
		'fully_skipped' => false,
		'failed'        => false,
		'error_message' => '',
	);

	$post = get_post( $post_id );
	if ( ! $post ) {
		return $result;
	}

	$enabled_types = get_option( 'ayaf_post_types', array( 'post' ) );
	if ( ! in_array( $post->post_type, $enabled_types, true ) ) {
		return $result;
	}

	$existing_title = get_post_meta( $post_id, '_yoast_wpseo_title', true );
	$existing_desc  = get_post_meta( $post_id, '_yoast_wpseo_metadesc', true );
	$existing_kw    = get_post_meta( $post_id, '_yoast_wpseo_focuskw', true );

	$needs_title = '' === $existing_title || in_array( 'title', $refresh, true );
	$needs_desc  = '' === $existing_desc || in_array( 'metadesc', $refresh, true );
	$needs_kw    = '' === $existing_kw || in_array( 'focuskw', $refresh, true );

	if ( ! $needs_title && ! $needs_desc && ! $needs_kw ) {
		$result['fully_skipped'] = true;
		return $result;
	}

	$engine = get_option( 'ayaf_engine_type', 'classic' );
	if ( 'wp_core_ai' === $engine && ! function_exists( 'wp_ai_client_prompt' ) ) {
		$engine = 'classic';
	}
	$ai_data = false;

	if ( 'ai_pollinations' === $engine ) {
		$res = ayaf_generate_ai_fields( $post->post_title, $post->post_content );
		if ( is_array( $res ) && isset( $res['error'] ) ) {
			$result['failed'] = true;
			$result['error_message'] = $res['error'];
		} elseif ( is_array( $res ) ) {
			$ai_data = $res;
		}
	} elseif ( 'wp_core_ai' === $engine ) {
		$res = ayaf_generate_wp_core_ai_fields( $post->post_title, $post->post_content );
		if ( is_array( $res ) && isset( $res['error'] ) ) {
			$result['failed'] = true;
			$result['error_message'] = $res['error'];
		} elseif ( is_array( $res ) ) {
			$ai_data = $res;
		}
	} elseif ( 'custom_api' === $engine ) {
		$res = ayaf_generate_custom_ai_fields( $post->post_title, $post->post_content );
		if ( is_array( $res ) && isset( $res['error'] ) ) {
			$result['failed'] = true;
			$result['error_message'] = $res['error'];
		} elseif ( is_array( $res ) ) {
			$ai_data = $res;
		}
	}

	$did_anything = false;
	$filled       = array();

	if ( $needs_title ) {
		$new_title = '';
		if ( $ai_data && ! empty( $ai_data['title'] ) ) {
			$new_title = $ai_data['title'];
		} else {
			$new_title = ayaf_generate_seo_title( $post->post_title );
		}

		if ( '' !== $new_title ) {
			update_post_meta( $post_id, '_yoast_wpseo_title', $new_title );
			ayaf_log_change( $post_id, 'title', $existing_title, $new_title );
			$result['title_filled'] = true;
			$filled['title'] = $new_title;
			$did_anything = true;
		}
	}

	if ( $needs_desc ) {
		$new_desc = '';
		if ( $ai_data && ! empty( $ai_data['metadesc'] ) ) {
			$new_desc = $ai_data['metadesc'];
		} else {
			$new_desc = ayaf_generate_meta_description( $post->post_content );
		}

		if ( '' !== $new_desc ) {
			update_post_meta( $post_id, '_yoast_wpseo_metadesc', $new_desc );
			ayaf_log_change( $post_id, 'metadesc', $existing_desc, $new_desc );
			$result['desc_filled'] = true;
			$filled['metadesc'] = $new_desc;
			$did_anything = true;
		}
	}

	if ( $needs_kw ) {
		$new_kw = '';
		if ( $ai_data && ! empty( $ai_data['focuskw'] ) ) {
			$new_kw = $ai_data['focuskw'];
		} else {
			$new_kw = ayaf_generate_focus_keyphrase( $post->post_title );
		}

		if ( '' !== $new_kw ) {
			update_post_meta( $post_id, '_yoast_wpseo_focuskw', $new_kw );
			ayaf_log_change( $post_id, 'focuskw', $existing_kw, $new_kw );
			$result['kw_filled'] = true;
			$filled['focuskw'] = $new_kw;
			$did_anything = true;
		}
	}

	if ( ! $did_anything ) {
		$result['fully_skipped'] = true;
	} elseif ( ayaf_is_unfinished( $post->post_status ) ) {
		$previous = get_post_meta( $post_id, AYAF_DRAFT_META, true );
		update_post_meta( $post_id, AYAF_DRAFT_META, wp_slash( array_merge( is_array( $previous ) ? $previous : array(), $filled ) ) );
	}

	return $result;
}

function ayaf_is_unfinished( $status ) {
	return in_array( $status, array( 'auto-draft', 'draft', 'pending' ), true );
}

/** Names of the fields whose current value is still exactly the given one. */
function ayaf_fields_matching( $post_id, $values ) {
	$matching = array();
	foreach ( ayaf_get_yoast_fields( $post_id ) as $field => $current ) {
		// Meta is stored sanitized by Yoast, so compare it the same way.
		if ( '' !== $current && isset( $values[ $field ] ) && sanitize_text_field( $values[ $field ] ) === sanitize_text_field( $current ) ) {
			$matching[] = $field;
		}
	}
	return $matching;
}

/** Fields that still hold the Classic fallback, i.e. nobody has edited them. */
function ayaf_fallback_fields( $post_id ) {
	$post = get_post( $post_id );
	if ( ! $post ) {
		return array();
	}
	return ayaf_fields_matching( $post_id, array(
		'title'    => ayaf_generate_seo_title( $post->post_title ),
		'metadesc' => ayaf_generate_meta_description( $post->post_content ),
		'focuskw'  => ayaf_generate_focus_keyphrase( $post->post_title ),
	) );
}

/* -------------------------------------------------------------------------
 * Hook: auto-fill on save
 * ---------------------------------------------------------------------- */
add_action( 'save_post', 'ayaf_maybe_fill_on_save', 20, 3 );
function ayaf_maybe_fill_on_save( $post_id, $post, $update ) {
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}
	if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
		return;
	}
	// Wait until the post is finished: SEO text made from a half-written draft would stick.
	if ( 'trash' === $post->post_status || ayaf_is_unfinished( $post->post_status ) ) {
		return;
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	$enabled_types = get_option( 'ayaf_post_types', array( 'post' ) );
	if ( ! in_array( $post->post_type, $enabled_types, true ) ) {
		return;
	}

	// Refresh what bulk processing filled in while this was a draft, unless it was edited since.
	$draft_values = get_post_meta( $post_id, AYAF_DRAFT_META, true );
	$refresh      = is_array( $draft_values ) ? ayaf_fields_matching( $post_id, $draft_values ) : array();
	delete_post_meta( $post_id, AYAF_DRAFT_META );

	ayaf_fill_yoast_fields( $post_id, $refresh );
}

/* -------------------------------------------------------------------------
 * Admin page registration
 * ---------------------------------------------------------------------- */
add_action( 'admin_menu', 'ayaf_register_admin_page' );
function ayaf_register_admin_page() {
	add_management_page(
		'Apiro Auto SEO Metadata Filler',
		'Auto SEO Metadata',
		'manage_options',
		'ayaf-bulk-filler',
		'ayaf_render_admin_page'
	);
}

add_action( 'admin_enqueue_scripts', 'ayaf_admin_assets' );
function ayaf_admin_assets( $hook ) {
	if ( 'tools_page_ayaf-bulk-filler' !== $hook ) {
		return;
	}
	$plugin_url = plugin_dir_url( __FILE__ );
	wp_enqueue_style( 'ayaf-admin', $plugin_url . 'assets/admin.css', array(), AYAF_VERSION );
	wp_enqueue_script( 'ayaf-admin', $plugin_url . 'assets/admin.js', array(), AYAF_VERSION, true );

	// Localize script data instead of echoing inline scripts in the page body
	$total             = ayaf_count_eligible_posts();
	$last_processed_id = (int) get_option( 'ayaf_last_processed_id', 0 );
	$saved_stats       = get_option( AYAF_STATS_OPTION, array(
		'title_filled' => 0,
		'desc_filled'  => 0,
		'kw_filled'    => 0,
		'skipped'      => 0,
		'processed'    => 0,
	) );
	$nonce             = wp_create_nonce( 'ayaf_nonce' );

	wp_localize_script( 'ayaf-admin', 'AYAF', array(
		'ajaxUrl' => admin_url( 'admin-ajax.php' ),
		'nonce'   => $nonce,
		'total'   => (int) $total,
		'last_id' => (int) $last_processed_id,
		'stats'   => array(
			'processed'    => (int) $saved_stats['processed'],
			'title_filled' => (int) $saved_stats['title_filled'],
			'desc_filled'  => (int) $saved_stats['desc_filled'],
			'kw_filled'    => (int) $saved_stats['kw_filled'],
			'skipped'      => (int) $saved_stats['skipped'],
		),
	) );
}

/* -------------------------------------------------------------------------
 * Count eligible posts
 * ---------------------------------------------------------------------- */
function ayaf_count_eligible_posts() {
	$enabled_types = get_option( 'ayaf_post_types', array( 'post' ) );
	$total  = 0;
	foreach ( $enabled_types as $type ) {
		$counts = wp_count_posts( $type );
		foreach ( array( 'publish', 'future', 'private' ) as $status ) {
			if ( isset( $counts->$status ) ) {
				$total += (int) $counts->$status;
			}
		}
	}
	return $total;
}

/** Published items of the enabled types, and how many have each SEO field. */
function ayaf_get_coverage() {
	global $wpdb;
	$types    = (array) get_option( 'ayaf_post_types', array( 'post' ) );
	$coverage = array( 'total' => 0, 'title' => 0, 'metadesc' => 0, 'focuskw' => 0 );
	foreach ( $types as $type ) {
		$counts             = wp_count_posts( $type );
		$coverage['total'] += isset( $counts->publish ) ? (int) $counts->publish : 0;
	}
	if ( ! $types || ! $coverage['total'] ) {
		return $coverage;
	}
	$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery -- $in holds placeholders only.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT pm.meta_key AS k, COUNT(DISTINCT pm.post_id) AS n FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key IN ('_yoast_wpseo_title','_yoast_wpseo_metadesc','_yoast_wpseo_focuskw') AND pm.meta_value <> '' AND p.post_status = 'publish' AND p.post_type IN ($in) GROUP BY pm.meta_key", $types ) );
	foreach ( (array) $rows as $row ) {
		$coverage[ str_replace( '_yoast_wpseo_', '', $row->k ) ] = (int) $row->n;
	}
	return $coverage;
}

/* -------------------------------------------------------------------------
 * Render admin page
 * ---------------------------------------------------------------------- */
function ayaf_render_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Insufficient permissions.' );
	}

	$total         = ayaf_count_eligible_posts();
	$last_processed_id = (int) get_option( 'ayaf_last_processed_id', 0 );
	$saved_stats   = get_option( AYAF_STATS_OPTION, array(
		'title_filled' => 0,
		'desc_filled'  => 0,
		'kw_filled'    => 0,
		'skipped'      => 0,
		'processed'    => 0,
	) );
	$nonce         = wp_create_nonce( 'ayaf_nonce' );
	$site_name     = get_bloginfo( 'name' );

	$post_counts   = wp_count_posts( 'post' );
	$page_counts   = wp_count_posts( 'page' );
	$woo_active    = class_exists( 'WooCommerce' );
	$product_total = 0;
	if ( $woo_active ) {
		$product_counts = wp_count_posts( 'product' );
		$product_total  = isset( $product_counts->publish ) ? (int) $product_counts->publish : 0;
	}

	$engine       = get_option( 'ayaf_engine_type', 'classic' );
	$engine_names = array(
		'classic'         => 'Classic (on your server)',
		'ai_pollinations' => 'Pollinations.ai',
		'wp_core_ai'      => 'WordPress AI Client',
		'custom_api'      => 'Your own AI provider',
	);
	$type_names   = array( 'post' => 'Posts', 'page' => 'Pages', 'product' => 'Products' );
	$coverage     = ayaf_get_coverage();
	$fields       = array(
		'title'    => 'SEO titles',
		'metadesc' => 'Meta descriptions',
		'focuskw'  => 'Focus keyphrases',
	);
	?>
	<div class="ayaf-wrap">
		<div class="ayaf-bar">
			<div class="ayaf-brand">
				<img src="<?php echo esc_url( plugins_url( 'branding/logo.svg', __FILE__ ) ); ?>" alt="" width="36" height="36" />
				<div><h1>Apiro Auto SEO Metadata Filler</h1> <span><?php echo esc_html( AYAF_VERSION ); ?></span></div>
			</div>
			<div class="ayaf-tabs">
				<button class="ayaf-tab ayaf-tab-active" data-tab="overview">Overview</button>
				<button class="ayaf-tab" data-tab="browse">Browse &amp; Edit</button>
				<button class="ayaf-tab" data-tab="bulk">Bulk Fill</button>
				<button class="ayaf-tab" data-tab="changelog">Change Log</button>
				<button class="ayaf-tab" data-tab="settings">Settings</button>
			</div>
			<a class="ayaf-support" href="https://wordpress.org/support/plugin/apiro-auto-seo-metadata-filler/" target="_blank" rel="noopener">Support</a>
		</div>

		<?php if ( ! defined( 'WPSEO_VERSION' ) ) : ?>
		<div class="ayaf-notice"><strong>Yoast SEO is not active.</strong> This plugin fills Yoast's fields, so nothing appears in search results until Yoast SEO is installed and active.</div>
		<?php endif; ?>

		<!-- Tab: Overview -->
		<div class="ayaf-tab-content ayaf-tab-content-active" id="ayaf-tab-overview">
			<div class="ayaf-card">
				<div class="ayaf-card-header-row">
					<h3>SEO coverage</h3>
					<span class="ayaf-muted"><?php echo esc_html( number_format_i18n( $coverage['total'] ) ); ?> published items</span>
				</div>
				<div class="ayaf-coverage">
					<?php foreach ( $fields as $field => $label ) : ?>
						<?php $pct = $coverage['total'] ? min( 100, (int) floor( $coverage[ $field ] / $coverage['total'] * 100 ) ) : 0; ?>
					<div class="ayaf-meter">
						<div class="ayaf-meter-head"><span><?php echo esc_html( $label ); ?></span><strong><?php echo esc_html( $pct ); ?>%</strong></div>
						<div class="ayaf-progress-bar-wrap"><div class="ayaf-progress-bar" style="width:<?php echo esc_attr( $pct ); ?>%"></div></div>
						<p><?php echo esc_html( number_format_i18n( max( 0, $coverage['total'] - $coverage[ $field ] ) ) ); ?> missing</p>
					</div>
					<?php endforeach; ?>
				</div>
				<div class="ayaf-bulk-actions">
					<button type="button" class="ayaf-btn ayaf-btn-primary" data-ayaf-goto="bulk">Fill missing fields</button>
					<button type="button" class="ayaf-btn ayaf-btn-secondary" data-ayaf-goto="browse">Review content</button>
				</div>
			</div>

			<div class="ayaf-columns">
				<div class="ayaf-card">
					<h3>Current setup</h3>
					<dl class="ayaf-facts">
						<div><dt>Fills when published</dt><dd><?php echo esc_html( implode( ', ', array_intersect_key( $type_names, array_flip( (array) get_option( 'ayaf_post_types', array( 'post' ) ) ) ) ) ); ?></dd></div>
						<div><dt>Text written by</dt><dd><?php echo esc_html( isset( $engine_names[ $engine ] ) ? $engine_names[ $engine ] : $engine ); ?></dd></div>
						<div><dt>Fields filled in bulk</dt><dd><?php echo esc_html( number_format_i18n( (int) $saved_stats['title_filled'] + (int) $saved_stats['desc_filled'] + (int) $saved_stats['kw_filled'] ) ); ?></dd></div>
					</dl>
					<button type="button" class="ayaf-btn ayaf-btn-secondary" data-ayaf-goto="settings">Change settings</button>
				</div>
				<div class="ayaf-card">
					<h3>What to expect</h3>
					<ul class="ayaf-list">
						<li><strong>Your own text is kept.</strong> Only empty fields are filled.</li>
						<li><strong>Drafts are left alone.</strong> Fields are filled when a post is published.</li>
						<li><strong>Every change can be undone.</strong> The change log keeps the last 500, each with a revert button.</li>
						<li><strong>If the AI is unavailable,</strong> Classic text is used and the item is listed for retry.</li>
					</ul>
				</div>
			</div>
		</div>

		<!-- Tab: Bulk Process -->
		<div class="ayaf-tab-content" id="ayaf-tab-bulk">
			<div class="ayaf-card">
				<h3>Fill missing fields in bulk</h3>
				<p>Goes through your existing content <?php echo esc_html( AYAF_BATCH_SIZE ); ?> items at a time and fills the empty Yoast fields. Keep this tab open while it runs; you can stop and resume.</p>

				<div class="ayaf-progress-section">
					<div class="ayaf-progress-info">
						<span>Progress: <strong id="ayaf-offset"><?php echo esc_html( $saved_stats['processed'] ); ?></strong> / <strong id="ayaf-total-prog"><?php echo esc_html( $total ); ?></strong></span>
						<span id="ayaf-pct"><?php echo esc_html( $total > 0 ? min( 100, round( ( $saved_stats['processed'] / $total ) * 100 ) ) : 0 ); ?>%</span>
					</div>
					<div class="ayaf-progress-bar-wrap">
						<div class="ayaf-progress-bar" id="ayaf-progress-bar" style="width:<?php echo esc_attr( $total > 0 ? min( 100, round( ( $saved_stats['processed'] / $total ) * 100 ) ) : 0 ); ?>%"></div>
					</div>
				</div>

				<div class="ayaf-bulk-stats">
					<div class="ayaf-bulk-stat">
						<span class="ayaf-bulk-stat-num" id="ayaf-processed"><?php echo esc_html( $saved_stats['processed'] ); ?></span>
						<span class="ayaf-bulk-stat-label">Processed</span>
					</div>
					<div class="ayaf-bulk-stat">
						<span class="ayaf-bulk-stat-num" id="ayaf-title-filled"><?php echo esc_html( $saved_stats['title_filled'] ); ?></span>
						<span class="ayaf-bulk-stat-label">Titles Filled</span>
					</div>
					<div class="ayaf-bulk-stat">
						<span class="ayaf-bulk-stat-num" id="ayaf-desc-filled"><?php echo esc_html( $saved_stats['desc_filled'] ); ?></span>
						<span class="ayaf-bulk-stat-label">Descriptions Filled</span>
					</div>
					<div class="ayaf-bulk-stat">
						<span class="ayaf-bulk-stat-num" id="ayaf-kw-filled"><?php echo esc_html( $saved_stats['kw_filled'] ); ?></span>
						<span class="ayaf-bulk-stat-label">Keyphrases Filled</span>
					</div>
					<div class="ayaf-bulk-stat">
						<span class="ayaf-bulk-stat-num" id="ayaf-skipped"><?php echo esc_html( $saved_stats['skipped'] ); ?></span>
						<span class="ayaf-bulk-stat-label">Skipped</span>
					</div>
				</div>

				<div class="ayaf-bulk-actions">
					<button id="ayaf-start" class="ayaf-btn ayaf-btn-primary">Start or resume</button>
					<button id="ayaf-stop" class="ayaf-btn ayaf-btn-secondary">Stop</button>
					<button id="ayaf-reset" class="ayaf-btn ayaf-btn-secondary">Reset progress</button>
				</div>
				<p class="ayaf-status" id="ayaf-status"></p>

				<!-- Failure Section -->
				<div class="ayaf-failures-card" id="ayaf-failures-card" style="display: none;">
					<h3>Items to retry (<span id="ayaf-failure-count">0</span>)</h3>
					<p>The AI did not answer for these, usually because of a timeout or rate limit. They have Classic text for now. Retrying replaces that text and keeps anything you wrote.</p>
					<div class="ayaf-table-wrap ayaf-table-short">
						<table class="ayaf-table">
							<thead>
								<tr>
									<th>ID</th>
									<th>Title</th>
									<th>Reason</th>
								</tr>
							</thead>
							<tbody id="ayaf-failures-list">
								<!-- Dynamically populated -->
							</tbody>
						</table>
					</div>

					<div class="ayaf-bulk-actions">
						<button id="ayaf-retry-failures" class="ayaf-btn ayaf-btn-primary">Retry these items</button>
						<button id="ayaf-clear-failures" class="ayaf-btn ayaf-btn-secondary">Clear list</button>
					</div>
				</div>
			</div>
			<div class="ayaf-card ayaf-danger-card">
				<div><h3>Delete all Yoast values</h3><p>Removes every SEO title, meta description and focus keyphrase from the enabled content types, including those you wrote yourself. This cannot be undone.</p></div>
				<button id="ayaf-bulk-delete" class="ayaf-btn ayaf-btn-danger">Delete all values</button>
			</div>
		</div>

		<!-- Tab: Change Log -->
		<div class="ayaf-tab-content" id="ayaf-tab-changelog">
			<div class="ayaf-card">
				<div class="ayaf-card-header-row">
					<h3>Change log</h3>
					<div class="ayaf-log-filters">
						<select id="ayaf-log-field-filter">
							<option value="all">All Fields</option>
							<option value="title">SEO Title</option>
							<option value="metadesc">Meta Description</option>
							<option value="focuskw">Focus Keyphrase</option>
						</select>
						<button id="ayaf-log-clear" class="ayaf-btn ayaf-btn-danger ayaf-btn-sm">Clear log</button>
					</div>
				</div>
				<div class="ayaf-table-wrap">
					<table class="ayaf-table" id="ayaf-log-table">
						<thead>
							<tr>
								<th>Date</th>
								<th>Post</th>
								<th>Type</th>
								<th>Field</th>
								<th>Old Value</th>
								<th>New Value</th>
								<th>Actions</th>
							</tr>
						</thead>
						<tbody id="ayaf-log-body">
							<tr><td colspan="7" class="ayaf-empty">Loading...</td></tr>
						</tbody>
					</table>
				</div>
			</div>
		</div>

		<!-- Tab: Browse & Edit -->
		<div class="ayaf-tab-content" id="ayaf-tab-browse">
			<div class="ayaf-card">
				<div class="ayaf-card-header-row">
					<h3>Browse and edit</h3>
					<div class="ayaf-browse-filters">
						<select id="ayaf-browse-type">
							<option value="all">All Types</option>
							<option value="post">Posts</option>
							<option value="page">Pages</option>
							<?php if ( $woo_active ) : ?>
							<option value="product">Products</option>
							<?php endif; ?>
						</select>
						<select id="ayaf-browse-status">
							<option value="all">All Statuses</option>
							<option value="publish">Published</option>
							<option value="draft">Draft</option>
							<option value="pending">Pending</option>
							<option value="private">Private</option>
						</select>
						<input type="text" id="ayaf-browse-search" placeholder="Search by title..." class="ayaf-search-input" />
						<button id="ayaf-browse-refresh" class="ayaf-btn ayaf-btn-secondary ayaf-btn-sm">Refresh</button>
					</div>
				</div>
				<div class="ayaf-table-wrap">
					<table class="ayaf-table" id="ayaf-browse-table">
						<thead>
							<tr>
								<th class="ayaf-col-id">ID</th>
								<th class="ayaf-col-title">Title</th>
								<th class="ayaf-col-type">Type</th>
								<th class="ayaf-col-status">Status</th>
								<th>SEO Title</th>
								<th>Meta Description</th>
								<th>Focus Keyphrase</th>
								<th class="ayaf-col-actions">Actions</th>
							</tr>
						</thead>
						<tbody id="ayaf-browse-body">
							<tr><td colspan="8" class="ayaf-empty">Loading...</td></tr>
						</tbody>
					</table>
				</div>
				<div class="ayaf-pagination" id="ayaf-browse-pagination"></div>
			</div>
		</div>

		<!-- Tab: Settings -->
		<div class="ayaf-tab-content" id="ayaf-tab-settings">
			<div class="ayaf-card">
				<h3>Settings</h3>
				<form id="ayaf-settings-form">
					<!-- Generation Engine -->
					<div class="ayaf-form-group">
						<label for="ayaf-setting-engine">Who writes the text</label>
						<select id="ayaf-setting-engine" name="engine" class="ayaf-input">
							<option value="classic" <?php selected( $engine, 'classic' ); ?>>Classic: shortens your own title and content, on your server</option>
							<option value="ai_pollinations" <?php selected( $engine, 'ai_pollinations' ); ?>>Pollinations.ai: free AI, no key needed</option>
							<?php if ( function_exists( 'wp_ai_client_prompt' ) ) : ?>
								<option value="wp_core_ai" <?php selected( $engine, 'wp_core_ai' ); ?>>WordPress AI Client: uses the AI set up for this site</option>
							<?php endif; ?>
							<option value="custom_api" <?php selected( $engine, 'custom_api' ); ?>>Your own AI provider: OpenAI, DeepSeek, OpenRouter and others</option>
						</select>
						<p class="ayaf-help">Classic sends nothing outside your site. The AI options send the title and up to 1,500 characters of the content to the service you choose.</p>
					</div>

					<!-- Custom API Configuration -->
					<div id="ayaf-custom-api-fields" class="ayaf-subform" style="<?php echo esc_attr( 'custom_api' === $engine ? 'display: block;' : 'display: none;' ); ?>">
						<div class="ayaf-form-group">
							<label for="ayaf-custom-url">API Base URL</label>
							<input type="url" id="ayaf-custom-url" class="ayaf-input" placeholder="https://api.openai.com/v1" value="<?php echo esc_attr( get_option( 'ayaf_custom_api_url', 'https://api.openai.com/v1' ) ); ?>" />
							<p class="ayaf-help">The endpoint for the Chat Completion API. For OpenAI, use <code>https://api.openai.com/v1</code>. For OpenRouter, use <code>https://openrouter.ai/api/v1</code>. For DeepSeek, use <code>https://api.deepseek.com</code>.</p>
						</div>
						<div class="ayaf-form-group">
							<label for="ayaf-custom-key">API Key</label>
							<input type="password" id="ayaf-custom-key" class="ayaf-input" placeholder="sk-..." value="<?php echo esc_attr( ayaf_get_masked_api_key() ); ?>" autocomplete="new-password" />
							<p class="ayaf-help">Stored encrypted and never shown again. Leave the dots in place to keep the saved key.</p>
						</div>
						<div class="ayaf-form-group">
							<label for="ayaf-custom-model">Model Name</label>
							<input type="text" id="ayaf-custom-model" class="ayaf-input" placeholder="gpt-4o-mini" value="<?php echo esc_attr( get_option( 'ayaf_custom_api_model', 'gpt-4o-mini' ) ); ?>" />
							<p class="ayaf-help">Name of the model to use (e.g. <code>gpt-4o-mini</code>, <code>deepseek-chat</code>, <code>meta-llama/llama-3-8b-instruct</code>, etc.)</p>
						</div>
						<div class="ayaf-inline">
							<button type="button" class="ayaf-btn ayaf-btn-secondary" id="ayaf-verify-custom">Test connection</button>
							<span id="ayaf-verify-status"></span>
						</div>
					</div>

					<!-- Enabled Post Types -->
					<div class="ayaf-form-group">
						<label>Content to fill</label>
						<div class="ayaf-checks">
							<?php
							$enabled_types = get_option( 'ayaf_post_types', array( 'post' ) );
							?>
							<label>
								<input type="checkbox" name="post_types[]" value="post" checked disabled /> Posts (always on)
							</label>
							<label>
								<input type="checkbox" id="ayaf-opt-page" name="post_types[]" value="page" <?php checked( in_array( 'page', $enabled_types, true ) ); ?> /> Pages
							</label>
							<?php if ( $woo_active ) : ?>
							<label>
								<input type="checkbox" id="ayaf-opt-product" name="post_types[]" value="product" <?php checked( in_array( 'product', $enabled_types, true ) ); ?> /> Products (WooCommerce)
							</label>
							<?php endif; ?>
						</div>
						<p class="ayaf-help">Used when content is published and for bulk filling.</p>
					</div>

					<button type="submit" class="ayaf-btn ayaf-btn-primary" id="ayaf-save-settings">Save settings</button>
				</form>
			</div>
		</div>

		<!-- Edit Modal -->
		<div class="ayaf-modal-overlay" id="ayaf-modal-overlay">
			<div class="ayaf-modal">
				<div class="ayaf-modal-header">
					<h3 id="ayaf-modal-title">Edit SEO fields</h3>
					<button class="ayaf-modal-close" id="ayaf-modal-close">&times;</button>
				</div>
				<div class="ayaf-modal-body">
					<input type="hidden" id="ayaf-edit-post-id" />
					<div class="ayaf-serp" aria-hidden="true"><span class="ayaf-serp-url"><?php echo esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ); ?></span><span class="ayaf-serp-title" id="ayaf-serp-title"></span><span class="ayaf-serp-desc" id="ayaf-serp-desc"></span></div>
					<div class="ayaf-form-group">
						<label for="ayaf-edit-title">SEO Title</label>
						<input type="text" id="ayaf-edit-title" class="ayaf-input" maxlength="70" />
						<span class="ayaf-char-count"><span id="ayaf-edit-title-count">0</span> / 60</span>
					</div>
					<div class="ayaf-form-group">
						<label for="ayaf-edit-metadesc">Meta Description</label>
						<textarea id="ayaf-edit-metadesc" class="ayaf-textarea" rows="3" maxlength="170"></textarea>
						<span class="ayaf-char-count"><span id="ayaf-edit-metadesc-count">0</span> / 155</span>
					</div>
					<div class="ayaf-form-group">
						<label for="ayaf-edit-focuskw">Focus Keyphrase</label>
						<input type="text" id="ayaf-edit-focuskw" class="ayaf-input" />
					</div>
				</div>
				<div class="ayaf-modal-footer">
					<div class="ayaf-modal-generate">
						<button class="ayaf-btn ayaf-btn-secondary" id="ayaf-modal-generate">Generate</button>
						<span>Free AI can be busy. If nothing comes back, try again.</span>
					</div>
					<button class="ayaf-btn ayaf-btn-secondary" id="ayaf-modal-cancel">Cancel</button>
					<button class="ayaf-btn ayaf-btn-primary" id="ayaf-modal-save">Save changes</button>
				</div>
			</div>
		</div>

		<!-- Toast -->
		<div class="ayaf-toast-container" id="ayaf-toast-container"></div>
	</div>

	<?php
}

/* -------------------------------------------------------------------------
 * AJAX: process batch (Keyset Pagination)
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_process_batch', 'ayaf_ajax_process_batch' );
function ayaf_ajax_process_batch() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}

	$last_id = isset( $_POST['last_id'] ) ? absint( $_POST['last_id'] ) : 0;
	$enabled_types = get_option( 'ayaf_post_types', array( 'post' ) );

	$args = array(
		'post_type'      => $enabled_types,
		'post_status'    => array( 'publish', 'future', 'private' ), // Drafts are filled when they are published.
		'posts_per_page' => AYAF_BATCH_SIZE,
		'orderby'        => 'ID',
		'order'          => 'ASC',
		'fields'         => 'ids',
		'no_found_rows'  => true,
		'update_post_meta_cache' => false,
		'update_post_term_cache' => false,
	);

	if ( $last_id > 0 ) {
		$args['ayaf_last_id'] = $last_id;
		add_filter( 'posts_where', 'ayaf_filter_posts_where_id_gt', 10, 2 );
	}

	$query = new WP_Query( $args );

	if ( $last_id > 0 ) {
		remove_filter( 'posts_where', 'ayaf_filter_posts_where_id_gt', 10, 2 );
	}

	$ids = $query->posts;
	$count_in_batch = count( $ids );

	$batch_title_filled = 0;
	$batch_desc_filled  = 0;
	$batch_kw_filled    = 0;
	$batch_skipped      = 0;

	$max_id_in_batch = $last_id;
	$batch_failures = array();
	foreach ( $ids as $post_id ) {
		if ( $post_id > $max_id_in_batch ) {
			$max_id_in_batch = $post_id;
		}
		$result = ayaf_fill_yoast_fields( $post_id );
		if ( $result['failed'] ) {
			$batch_failures[ $post_id ] = array(
				'id'    => $post_id,
				'title' => get_the_title( $post_id ),
				'error' => $result['error_message'],
			);
		}
		if ( $result['title_filled'] ) {
			$batch_title_filled++;
		}
		if ( $result['desc_filled'] ) {
			$batch_desc_filled++;
		}
		if ( $result['kw_filled'] ) {
			$batch_kw_filled++;
		}
		if ( $result['fully_skipped'] ) {
			$batch_skipped++;
		}
	}

	if ( ! empty( $batch_failures ) ) {
		$failures = get_option( 'ayaf_bulk_failures', array() );
		foreach ( $batch_failures as $pid => $f ) {
			$failures[ $pid ] = $f;
		}
		update_option( 'ayaf_bulk_failures', $failures );
	}

	$done = $count_in_batch < AYAF_BATCH_SIZE;

	update_option( 'ayaf_last_processed_id', $max_id_in_batch, false );

	$stats = get_option( AYAF_STATS_OPTION, array(
		'title_filled' => 0,
		'desc_filled'  => 0,
		'kw_filled'    => 0,
		'skipped'      => 0,
		'processed'    => 0,
	) );
	$stats['title_filled'] += $batch_title_filled;
	$stats['desc_filled']  += $batch_desc_filled;
	$stats['kw_filled']    += $batch_kw_filled;
	$stats['skipped']      += $batch_skipped;
	$stats['processed']    += $count_in_batch;
	update_option( AYAF_STATS_OPTION, $stats, false );

	wp_send_json_success( array(
		'batch_processed'    => $count_in_batch,
		'batch_title_filled' => $batch_title_filled,
		'batch_desc_filled'  => $batch_desc_filled,
		'batch_kw_filled'    => $batch_kw_filled,
		'batch_skipped'      => $batch_skipped,
		'last_id'            => $max_id_in_batch,
		'done'               => $done,
	) );
}

add_filter( 'posts_where', 'ayaf_filter_posts_where_id_gt', 10, 2 );
function ayaf_filter_posts_where_id_gt( $where, $wp_query ) {
	global $wpdb;
	$last_id = $wp_query->get( 'ayaf_last_id' );
	if ( $last_id ) {
		$where .= " AND {$wpdb->posts}.ID > " . intval( $last_id );
	}
	return $where;
}

/* -------------------------------------------------------------------------
 * AJAX: reset progress
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_reset_progress', 'ayaf_ajax_reset_progress' );
function ayaf_ajax_reset_progress() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}
	delete_option( 'ayaf_last_processed_id' );
	delete_option( AYAF_STATS_OPTION );
	wp_send_json_success( array( 'reset' => true ) );
}

/* -------------------------------------------------------------------------
 * AJAX: get change log
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_get_log', 'ayaf_ajax_get_log' );
function ayaf_ajax_get_log() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}

	$log   = get_option( AYAF_LOG_OPTION, array() );
	$field = isset( $_POST['field'] ) ? sanitize_text_field( $_POST['field'] ) : 'all';

	if ( 'all' !== $field ) {
		$log = array_filter( $log, function( $entry ) use ( $field ) {
			return $entry['field'] === $field;
		} );
		$log = array_values( $log );
	}

	wp_send_json_success( $log );
}

/* -------------------------------------------------------------------------
 * AJAX: revert a log entry
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_revert_entry', 'ayaf_ajax_revert_entry' );
function ayaf_ajax_revert_entry() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}

	$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
	$field   = isset( $_POST['field'] ) ? sanitize_text_field( $_POST['field'] ) : '';
	$old_val = isset( $_POST['old_value'] ) ? sanitize_text_field( wp_unslash( $_POST['old_value'] ) ) : '';

	if ( ! $post_id || ! $field ) {
		wp_send_json_error( array( 'message' => 'Invalid parameters.' ) );
	}

	$meta_key = '';
	switch ( $field ) {
		case 'title':
			$meta_key = '_yoast_wpseo_title';
			break;
		case 'metadesc':
			$meta_key = '_yoast_wpseo_metadesc';
			break;
		case 'focuskw':
			$meta_key = '_yoast_wpseo_focuskw';
			break;
	}

	if ( ! $meta_key ) {
		wp_send_json_error( array( 'message' => 'Unknown field.' ) );
	}

	$current = get_post_meta( $post_id, $meta_key, true );
	update_post_meta( $post_id, $meta_key, $old_val );
	ayaf_log_change( $post_id, $field, $current, $old_val );

	wp_send_json_success( array( 'reverted' => true ) );
}

/* -------------------------------------------------------------------------
 * AJAX: clear log
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_clear_log', 'ayaf_ajax_clear_log' );
function ayaf_ajax_clear_log() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}
	delete_option( AYAF_LOG_OPTION );
	wp_send_json_success( array( 'cleared' => true ) );
}

/* -------------------------------------------------------------------------
 * AJAX: browse posts
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_browse_posts', 'ayaf_ajax_browse_posts' );
function ayaf_ajax_browse_posts() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}

	$type     = isset( $_POST['type'] ) ? sanitize_text_field( $_POST['type'] ) : 'all';
	$status   = isset( $_POST['status'] ) ? sanitize_text_field( $_POST['status'] ) : 'all';
	$search   = isset( $_POST['search'] ) ? sanitize_text_field( $_POST['search'] ) : '';
	$page_num = isset( $_POST['paged'] ) ? max( 1, absint( $_POST['paged'] ) ) : 1;
	$per_page = 20;

	$post_types = array( 'post', 'page' );
	if ( class_exists( 'WooCommerce' ) ) {
		$post_types[] = 'product';
	}

	$args = array(
		'post_type'      => 'all' === $type ? $post_types : array( $type ),
		'posts_per_page' => $per_page,
		'paged'          => $page_num,
		'orderby'        => 'ID',
		'order'          => 'DESC',
		'post_status'    => 'all' === $status ? 'any' : $status,
	);

	if ( '' !== $search ) {
		$args['s'] = $search;
	}

	$query   = new WP_Query( $args );
	$results = array();

	foreach ( $query->posts as $post ) {
		$yoast = ayaf_get_yoast_fields( $post->ID );
		$results[] = array(
			'id'       => $post->ID,
			'title'    => $post->post_title,
			'type'     => $post->post_type,
			'status'   => $post->post_status,
			'yoast'    => $yoast,
			'edit_url' => get_edit_post_link( $post->ID, 'raw' ),
		);
	}

	wp_send_json_success( array(
		'posts'      => $results,
		'total'      => $query->found_posts,
		'total_pages' => $query->max_num_pages,
		'page'       => $page_num,
	) );
}

/* -------------------------------------------------------------------------
 * AJAX: save yoast fields
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_save_fields', 'ayaf_ajax_save_fields' );
function ayaf_ajax_save_fields() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}

	$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
	if ( ! $post_id ) {
		wp_send_json_error( array( 'message' => 'Invalid post ID.' ) );
	}

	$fields = array(
		'title'    => '_yoast_wpseo_title',
		'metadesc' => '_yoast_wpseo_metadesc',
		'focuskw'  => '_yoast_wpseo_focuskw',
	);

	$saved = array();
	foreach ( $fields as $key => $meta_key ) {
		if ( isset( $_POST[ $key ] ) ) {
			$new_val = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
			$old_val = get_post_meta( $post_id, $meta_key, true );
			if ( $old_val !== $new_val ) {
				update_post_meta( $post_id, $meta_key, $new_val );
				ayaf_log_change( $post_id, $key, $old_val, $new_val );
			}
			$saved[ $key ] = $new_val;
		}
	}

	wp_send_json_success( array( 'saved' => $saved ) );
}

/* -------------------------------------------------------------------------
 * AJAX: get single post yoast data
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_get_post_fields', 'ayaf_ajax_get_post_fields' );
function ayaf_ajax_get_post_fields() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}

	$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
	if ( ! $post_id ) {
		wp_send_json_error( array( 'message' => 'Invalid post ID.' ) );
	}

	$post = get_post( $post_id );
	if ( ! $post ) {
		wp_send_json_error( array( 'message' => 'Post not found.' ) );
	}

	wp_send_json_success( array(
		'id'     => $post->ID,
		'title'  => $post->post_title,
		'type'   => $post->post_type,
		'yoast'  => ayaf_get_yoast_fields( $post_id ),
	) );
}

/* -------------------------------------------------------------------------
 * AJAX: save settings
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_save_settings', 'ayaf_ajax_save_settings' );
function ayaf_ajax_save_settings() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}

	$engine = isset( $_POST['engine'] ) ? sanitize_text_field( $_POST['engine'] ) : 'classic';
	$post_types = isset( $_POST['post_types'] ) ? array_map( 'sanitize_text_field', explode( ',', $_POST['post_types'] ) ) : array( 'post' );

	if ( ! in_array( 'post', $post_types, true ) ) {
		$post_types[] = 'post';
	}

	$url = isset( $_POST['url'] ) ? esc_url_raw( trim( $_POST['url'] ) ) : '';
	$key = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
	$model = isset( $_POST['model'] ) ? sanitize_text_field( trim( $_POST['model'] ) ) : '';

	update_option( 'ayaf_engine_type', $engine );
	update_option( 'ayaf_post_types', $post_types );
	update_option( 'ayaf_custom_api_url', $url );
	if ( AYAF_KEY_MASK !== $key ) {
		update_option( 'ayaf_custom_api_key', ayaf_encrypt( $key ) );
	}
	update_option( 'ayaf_custom_api_model', $model );

	wp_send_json_success( array( 'saved' => true ) );
}

/* -------------------------------------------------------------------------
 * AJAX: get settings
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_get_settings', 'ayaf_ajax_get_settings' );
function ayaf_ajax_get_settings() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}

	$engine = get_option( 'ayaf_engine_type', 'classic' );
	$post_types = get_option( 'ayaf_post_types', array( 'post' ) );
	$url = get_option( 'ayaf_custom_api_url', 'https://api.openai.com/v1' );
	$key = ayaf_get_masked_api_key();
	$model = get_option( 'ayaf_custom_api_model', 'gpt-4o-mini' );

	wp_send_json_success( array(
		'engine'     => $engine,
		'post_types' => $post_types,
		'url'        => $url,
		'key'        => $key,
		'model'      => $model,
	) );
}

/* -------------------------------------------------------------------------
 * AJAX: verify custom API connection
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_verify_custom_api', 'ayaf_ajax_verify_custom_api' );
function ayaf_ajax_verify_custom_api() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}

	$url   = isset( $_POST['url'] ) ? esc_url_raw( trim( $_POST['url'] ) ) : '';
	$key   = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
	if ( AYAF_KEY_MASK === $key ) {
		$key = ayaf_get_api_key();
	}
	$model = isset( $_POST['model'] ) ? sanitize_text_field( trim( $_POST['model'] ) ) : '';

	if ( empty( $url ) ) {
		wp_send_json_error( array( 'message' => 'API Base URL is required.' ) );
	}
	if ( empty( $key ) ) {
		wp_send_json_error( array( 'message' => 'API Key is required.' ) );
	}
	if ( empty( $model ) ) {
		wp_send_json_error( array( 'message' => 'Model Name is required.' ) );
	}

	$base_url = rtrim( $url, '/' );
	if ( false === strpos( $base_url, '/chat/completions' ) ) {
		$endpoint = $base_url . '/chat/completions';
	} else {
		$endpoint = $base_url;
	}

	$body = array(
		'model'      => $model,
		'messages'   => array(
			array( 'role' => 'user', 'content' => 'Hello, respond with exactly the word Ping.' )
		),
		'max_tokens' => 5,
	);

	$response = wp_remote_post( $endpoint, array(
		'headers'     => array(
			'Content-Type'  => 'application/json',
			'Authorization' => 'Bearer ' . $key,
		),
		'body'        => wp_json_encode( $body ),
		'timeout'     => 15,
	) );

	if ( is_wp_error( $response ) ) {
		wp_send_json_error( array( 'message' => 'Connection failed: ' . $response->get_error_message() ) );
	}

	$code = wp_remote_retrieve_response_code( $response );
	$response_body = wp_remote_retrieve_body( $response );

	if ( 200 !== $code ) {
		$err_msg = '';
		$data = json_decode( $response_body, true );
		if ( is_array( $data ) && isset( $data['error']['message'] ) ) {
			$err_msg = $data['error']['message'];
		} elseif ( is_array( $data ) && isset( $data['error'] ) && is_string( $data['error'] ) ) {
			$err_msg = $data['error'];
		} else {
			$err_msg = 'HTTP code ' . $code;
		}

		if ( 401 === $code ) {
			$err_msg = 'Authentication failed (401 Unauthorized). Please check your API key.';
		} elseif ( 404 === $code ) {
			$err_msg = 'Endpoint not found (404 Not Found). Please verify that your Base URL is correct and supports Chat Completions.';
		}

		wp_send_json_error( array( 'message' => $err_msg ) );
	}

	$data = json_decode( $response_body, true );
	if ( ! is_array( $data ) || ! isset( $data['choices'][0]['message']['content'] ) ) {
		wp_send_json_error( array( 'message' => 'API responded with success (200 OK) but the response format is not standard OpenAI Chat Completions. Response body: ' . mb_strimwidth( $response_body, 0, 100, '...' ) ) );
	}

	wp_send_json_success( array( 'message' => 'Success! Connection verified. Response received: "' . trim( $data['choices'][0]['message']['content'] ) . '"' ) );
}

/* -------------------------------------------------------------------------
 * AJAX: get total eligible count
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_get_total_eligible', 'ayaf_ajax_get_total_eligible' );
function ayaf_ajax_get_total_eligible() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}

	wp_send_json_success( array( 'total' => ayaf_count_eligible_posts() ) );
}

/* -------------------------------------------------------------------------
 * AJAX: generate post fields
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_generate_post_fields', 'ayaf_ajax_generate_post_fields' );
function ayaf_ajax_generate_post_fields() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}

	$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
	if ( ! $post_id ) {
		wp_send_json_error( array( 'message' => 'Invalid post ID.' ) );
	}

	$post = get_post( $post_id );
	if ( ! $post ) {
		wp_send_json_error( array( 'message' => 'Post not found.' ) );
	}

	$engine = get_option( 'ayaf_engine_type', 'classic' );
	if ( 'wp_core_ai' === $engine && ! function_exists( 'wp_ai_client_prompt' ) ) {
		$engine = 'classic';
	}
	$ai_data = false;
	$ai_error = '';

	if ( 'ai_pollinations' === $engine ) {
		$res = ayaf_generate_ai_fields( $post->post_title, $post->post_content );
		if ( is_array( $res ) && isset( $res['error'] ) ) {
			$ai_error = $res['error'];
		} elseif ( is_array( $res ) ) {
			$ai_data = $res;
		}
	} elseif ( 'wp_core_ai' === $engine ) {
		$res = ayaf_generate_wp_core_ai_fields( $post->post_title, $post->post_content );
		if ( is_array( $res ) && isset( $res['error'] ) ) {
			$ai_error = $res['error'];
		} elseif ( is_array( $res ) ) {
			$ai_data = $res;
		}
	} elseif ( 'custom_api' === $engine ) {
		$res = ayaf_generate_custom_ai_fields( $post->post_title, $post->post_content );
		if ( is_array( $res ) && isset( $res['error'] ) ) {
			$ai_error = $res['error'];
		} elseif ( is_array( $res ) ) {
			$ai_data = $res;
		}
	}

	// Title
	$title = '';
	if ( $ai_data && ! empty( $ai_data['title'] ) ) {
		$title = $ai_data['title'];
	} else {
		$title = ayaf_generate_seo_title( $post->post_title );
	}

	// Description
	$metadesc = '';
	if ( $ai_data && ! empty( $ai_data['metadesc'] ) ) {
		$metadesc = $ai_data['metadesc'];
	} else {
		$metadesc = ayaf_generate_meta_description( $post->post_content );
	}

	// Focus Keyphrase
	$focuskw = '';
	if ( $ai_data && ! empty( $ai_data['focuskw'] ) ) {
		$focuskw = $ai_data['focuskw'];
	} else {
		$focuskw = ayaf_generate_focus_keyphrase( $post->post_title );
	}

	wp_send_json_success( array(
		'title'    => $title,
		'metadesc' => $metadesc,
		'focuskw'  => $focuskw,
		'fallback' => ( ( 'ai_pollinations' === $engine || 'custom_api' === $engine ) && ! $ai_data ),
		'ai_error' => $ai_error,
	) );
}

/* -------------------------------------------------------------------------
 * AJAX: bulk delete all yoast fields
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_bulk_delete_yoast_fields', 'ayaf_ajax_bulk_delete_yoast_fields' );
function ayaf_ajax_bulk_delete_yoast_fields() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}

	global $wpdb;
	$enabled_types = get_option( 'ayaf_post_types', array( 'post' ) );
	$placeholders = implode( ',', array_fill( 0, count( $enabled_types ), '%s' ) );
	
	$query = $wpdb->prepare(
		"DELETE pm FROM {$wpdb->postmeta} pm
		 INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
		 WHERE p.post_type IN ($placeholders)
		 AND pm.meta_key IN ('_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_focuskw')",
		...array_values( $enabled_types )
	);

	$deleted = $wpdb->query( $query );

	// Reset bulk stats and last processed ID since everything is deleted
	delete_option( 'ayaf_last_processed_id' );
	delete_option( AYAF_STATS_OPTION );

	wp_send_json_success( array( 'deleted' => $deleted ) );
}

/* -------------------------------------------------------------------------
 * AJAX: delete single post fields
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_delete_post_fields', 'ayaf_ajax_delete_post_fields' );
function ayaf_ajax_delete_post_fields() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}

	$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
	if ( ! $post_id ) {
		wp_send_json_error( array( 'message' => 'Invalid post ID.' ) );
	}

	$old_title = get_post_meta( $post_id, '_yoast_wpseo_title', true );
	$old_desc  = get_post_meta( $post_id, '_yoast_wpseo_metadesc', true );
	$old_kw    = get_post_meta( $post_id, '_yoast_wpseo_focuskw', true );

	delete_post_meta( $post_id, '_yoast_wpseo_title' );
	delete_post_meta( $post_id, '_yoast_wpseo_metadesc' );
	delete_post_meta( $post_id, '_yoast_wpseo_focuskw' );

	if ( '' !== $old_title ) ayaf_log_change( $post_id, 'title', $old_title, '' );
	if ( '' !== $old_desc ) ayaf_log_change( $post_id, 'metadesc', $old_desc, '' );
	if ( '' !== $old_kw ) ayaf_log_change( $post_id, 'focuskw', $old_kw, '' );

	wp_send_json_success( array( 'deleted' => true ) );
}

/* -------------------------------------------------------------------------
 * AJAX: get failed items
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_get_failures', 'ayaf_ajax_get_failures' );
function ayaf_ajax_get_failures() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}

	$failures = get_option( 'ayaf_bulk_failures', array() );
	wp_send_json_success( array_values( $failures ) );
}

/* -------------------------------------------------------------------------
 * AJAX: clear failures list
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_clear_failures', 'ayaf_ajax_clear_failures' );
function ayaf_ajax_clear_failures() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}

	delete_option( 'ayaf_bulk_failures' );
	wp_send_json_success( array( 'cleared' => true ) );
}

/* -------------------------------------------------------------------------
 * AJAX: process failed batch (Retry Failures)
 * ---------------------------------------------------------------------- */
add_action( 'wp_ajax_ayaf_process_failed_batch', 'ayaf_ajax_process_failed_batch' );
function ayaf_ajax_process_failed_batch() {
	check_ajax_referer( 'ayaf_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}

	$failures = get_option( 'ayaf_bulk_failures', array() );
	if ( empty( $failures ) ) {
		wp_send_json_success( array( 'batch_processed' => 0, 'done' => true ) );
	}

	// Process 5 failed items at a time
	$batch_size = 5;
	$ids_to_process = array_slice( array_keys( $failures ), 0, $batch_size );

	$batch_processed = 0;
	$batch_title_filled = 0;
	$batch_desc_filled  = 0;
	$batch_kw_filled    = 0;
	$batch_failures     = array();
	$successful_ids     = array();

	foreach ( $ids_to_process as $post_id ) {
		// Replace only the fallback text; fields someone has written or edited are kept
		$result = ayaf_fill_yoast_fields( $post_id, ayaf_fallback_fields( $post_id ) );
		if ( $result['failed'] ) {
			$batch_failures[ $post_id ] = array(
				'id'    => $post_id,
				'title' => get_the_title( $post_id ),
				'error' => $result['error_message']
			);
		} else {
			$successful_ids[] = $post_id;
			if ( $result['title_filled'] ) $batch_title_filled++;
			if ( $result['desc_filled'] ) $batch_desc_filled++;
			if ( $result['kw_filled'] ) $batch_kw_filled++;
		}
		$batch_processed++;
	}

	// Remove successful IDs from failures list
	foreach ( $successful_ids as $sid ) {
		unset( $failures[ $sid ] );
	}
	// Update failures with new error details if they failed again
	foreach ( $batch_failures as $fid => $f ) {
		$failures[ $fid ] = $f;
	}

	update_option( 'ayaf_bulk_failures', $failures );

	$done = count( $failures ) === 0;

	wp_send_json_success( array(
		'batch_processed'    => $batch_processed,
		'batch_title_filled' => $batch_title_filled,
		'batch_desc_filled'  => $batch_desc_filled,
		'batch_kw_filled'    => $batch_kw_filled,
		'remaining'          => count( $failures ),
		'done'               => $done,
	) );
}


