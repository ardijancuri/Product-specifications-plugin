<?php
/**
 * B2B single-product specifications zip downloads.
 *
 * @package WoodmakB2BSpecDownload
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WM_B2B_Spec_Download {
	/**
	 * Download action slug.
	 */
	private const DOWNLOAD_ACTION = 'wm_b2b_download_specs';

	/**
	 * Enqueued style handle.
	 */
	private const STYLE_HANDLE = 'wm-b2b-spec-download';

	/**
	 * Track whether the button was already rendered on the current request.
	 *
	 * @var bool
	 */
	private static $button_rendered = false;

	/**
	 * Initialize plugin hooks.
	 *
	 * @return void
	 */
	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'render_summary_button' ), 25 );
		add_action( 'woocommerce_product_additional_information', array( __CLASS__, 'render_additional_information_button' ), 5 );
		add_action( 'admin_post_' . self::DOWNLOAD_ACTION, array( __CLASS__, 'handle_download_request' ) );
	}

	/**
	 * Render the button in the summary area above the visible specs block.
	 *
	 * @return void
	 */
	public static function render_summary_button() {
		global $product;

		if ( self::$button_rendered || ! $product instanceof WC_Product || ! self::should_render_button_for_product( $product ) ) {
			return;
		}

		self::render_button_markup( $product, 'summary' );
	}

	/**
	 * Enqueue frontend styles for the button.
	 *
	 * @return void
	 */
	public static function enqueue_assets() {
		if ( ! is_product() || ! self::current_user_can_download_specs() ) {
			return;
		}

		$css_path = WM_B2B_SPEC_DOWNLOAD_PATH . 'assets/css/frontend.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : WM_B2B_SPEC_DOWNLOAD_VERSION;

		wp_enqueue_style(
			self::STYLE_HANDLE,
			WM_B2B_SPEC_DOWNLOAD_URL . 'assets/css/frontend.css',
			array(),
			$css_ver
		);
	}

	/**
	 * Render the button above the attributes section.
	 *
	 * @param WC_Product $product Product object.
	 * @return void
	 */
	public static function render_additional_information_button( $product ) {
		if ( self::$button_rendered || ! $product instanceof WC_Product || ! self::should_render_button_for_product( $product ) ) {
			return;
		}

		self::render_button_markup( $product, 'tab' );
	}

	/**
	 * Handle the secure zip download.
	 *
	 * @return void
	 */
	public static function handle_download_request() {
		if ( ! self::current_user_can_download_specs() ) {
			self::deny_request( __( 'You are not allowed to download these specifications.', 'woodmak-b2b-spec-download' ), 403 );
		}

		$product_id = isset( $_GET['product_id'] ) ? absint( wp_unslash( $_GET['product_id'] ) ) : 0;
		if ( ! $product_id ) {
			self::deny_request( __( 'Invalid product.', 'woodmak-b2b-spec-download' ), 400 );
		}

		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::get_download_nonce_action( $product_id ) ) ) {
			self::deny_request( __( 'Invalid download link.', 'woodmak-b2b-spec-download' ), 403 );
		}

		$product = wc_get_product( $product_id );
		if ( ! $product instanceof WC_Product ) {
			self::deny_request( __( 'Product not found.', 'woodmak-b2b-spec-download' ), 404 );
		}

		if ( ! self::product_is_accessible_to_current_b2b_user( $product ) ) {
			self::deny_request( __( 'You are not allowed to download these specifications.', 'woodmak-b2b-spec-download' ), 403 );
		}

		if ( ! class_exists( 'PclZip' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		}

		$archive_path = self::create_archive_for_product( $product );
		if ( is_wp_error( $archive_path ) ) {
			self::deny_request( $archive_path->get_error_message(), 500 );
		}

		self::stream_archive( $archive_path, $product );
	}

	/**
	 * Check whether the current user can use the download feature.
	 *
	 * @return bool
	 */
	private static function current_user_can_download_specs() {
		return is_user_logged_in()
			&& class_exists( 'WM_Utils' )
			&& method_exists( 'WM_Utils', 'is_approved_b2b' )
			&& WM_Utils::is_approved_b2b();
	}

	/**
	 * Check whether the button should render for a product.
	 *
	 * @param WC_Product $product Product object.
	 * @return bool
	 */
	private static function should_render_button_for_product( $product ) {
		return self::current_user_can_download_specs() && self::product_is_accessible_to_current_b2b_user( $product );
	}

	/**
	 * Check storefront visibility for the current user.
	 *
	 * @param WC_Product $product Product object.
	 * @return bool
	 */
	private static function product_is_accessible_to_current_b2b_user( $product ) {
		if ( ! $product instanceof WC_Product ) {
			return false;
		}

		if ( ! class_exists( 'WM_Utils' ) || ! method_exists( 'WM_Utils', 'get_storefront_mode' ) || ! method_exists( 'WM_Utils', 'is_product_visible_in_mode' ) ) {
			return false;
		}

		$visibility_id = method_exists( 'WM_Utils', 'resolve_visibility_product_id' )
			? WM_Utils::resolve_visibility_product_id( $product->get_id() )
			: $product->get_id();

		return WM_Utils::is_product_visible_in_mode( $visibility_id, WM_Utils::get_storefront_mode() );
	}

	/**
	 * Render the button markup.
	 *
	 * @param WC_Product $product Product object.
	 * @param string     $context Render context.
	 * @return void
	 */
	private static function render_button_markup( $product, $context ) {
		$url = self::get_download_url( $product );
		self::$button_rendered = true;

		echo '<div class="wm-b2b-spec-download wm-b2b-spec-download--' . esc_attr( $context ) . '">';
		echo '<a class="button wm-b2b-spec-download__button" href="' . esc_url( $url ) . '">' . esc_html__( 'Download Specifications', 'woodmak-b2b-spec-download' ) . '</a>';
		echo '</div>';
	}

	/**
	 * Build the secure download URL.
	 *
	 * @param WC_Product $product Product object.
	 * @return string
	 */
	private static function get_download_url( $product ) {
		$product_id = absint( $product->get_id() );
		$args       = array(
			'action'     => self::DOWNLOAD_ACTION,
			'product_id' => $product_id,
		);
		$lang_slug  = self::get_request_language_slug();

		if ( '' !== $lang_slug ) {
			$args['lang'] = $lang_slug;
		}

		return wp_nonce_url(
			add_query_arg(
				$args,
				admin_url( 'admin-post.php' )
			),
			self::get_download_nonce_action( $product_id )
		);
	}

	/**
	 * Get the nonce action for a product download.
	 *
	 * @param int $product_id Product ID.
	 * @return string
	 */
	private static function get_download_nonce_action( $product_id ) {
		return 'wm_b2b_spec_download_' . absint( $product_id );
	}

	/**
	 * Create the archive and return its path.
	 *
	 * @param WC_Product $product Product object.
	 * @return string|WP_Error
	 */
	private static function create_archive_for_product( $product ) {
		$temp_dir = self::get_temp_directory();
		if ( is_wp_error( $temp_dir ) ) {
			return $temp_dir;
		}

		$archive_path = trailingslashit( $temp_dir ) . uniqid( 'wm-b2b-spec-', true ) . '.zip';
		$archive      = new PclZip( $archive_path );
		$entries      = self::build_archive_entries( $product );
		$result       = $archive->create( $entries );

		if ( 0 === $result || ! file_exists( $archive_path ) ) {
			if ( file_exists( $archive_path ) ) {
				wp_delete_file( $archive_path );
			}

			return new WP_Error(
				'wm_b2b_spec_archive_failed',
				__( 'Unable to build the specifications archive.', 'woodmak-b2b-spec-download' )
			);
		}

		return $archive_path;
	}

	/**
	 * Build the archive entries for a product.
	 *
	 * @param WC_Product $product Product object.
	 * @return array
	 */
	private static function build_archive_entries( $product ) {
		$entries = array();

		foreach ( self::get_product_image_archive_items( $product ) as $item ) {
			$entries[] = array(
				PCLZIP_ATT_FILE_NAME     => $item['source_path'],
				PCLZIP_ATT_FILE_NEW_FULL_NAME => $item['archive_name'],
			);
		}

		$entries[] = array(
			PCLZIP_ATT_FILE_NAME    => 'specifications.txt',
			PCLZIP_ATT_FILE_CONTENT => self::build_note_contents( $product ),
		);

		return $entries;
	}

	/**
	 * Collect product images as zip-ready file items.
	 *
	 * @param WC_Product $product Product object.
	 * @return array<int,array{source_path:string,archive_name:string}>
	 */
	private static function get_product_image_archive_items( $product ) {
		$image_ids = array();

		if ( $product->get_image_id() ) {
			$image_ids[] = absint( $product->get_image_id() );
		}

		$image_ids = array_merge( $image_ids, array_map( 'absint', $product->get_gallery_image_ids() ) );
		$image_ids = array_values( array_unique( array_filter( $image_ids ) ) );

		$items        = array();
		$used_names   = array();
		$image_number = 1;

		foreach ( $image_ids as $image_id ) {
			$source_path = self::get_original_attachment_path( $image_id );
			if ( '' === $source_path ) {
				continue;
			}

			$extension = strtolower( (string) pathinfo( $source_path, PATHINFO_EXTENSION ) );
			if ( ! in_array( $extension, array( 'jpg', 'jpeg', 'png' ), true ) ) {
				continue;
			}

			$archive_name = self::get_unique_archive_filename( 'Image' . $image_number . '.' . $extension, $image_id, $used_names );

			$items[] = array(
				'source_path'  => wp_normalize_path( $source_path ),
				'archive_name' => $archive_name,
			);
			$image_number++;
		}

		return $items;
	}

	/**
	 * Get the original upload file path for an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	private static function get_original_attachment_path( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( ! $attachment_id ) {
			return '';
		}

		$candidates = array();

		if ( function_exists( 'wp_get_original_image_path' ) ) {
			$candidates[] = wp_get_original_image_path( $attachment_id );
		}

		$candidates[] = get_attached_file( $attachment_id, true );

		foreach ( $candidates as $candidate ) {
			$candidate = wp_normalize_path( (string) $candidate );

			if ( '' !== $candidate && file_exists( $candidate ) && is_file( $candidate ) ) {
				return $candidate;
			}
		}

		return '';
	}

	/**
	 * Ensure archive filenames stay unique.
	 *
	 * @param string $filename Original basename.
	 * @param int    $attachment_id Attachment ID.
	 * @param array  $used_names Used archive names.
	 * @return string
	 */
	private static function get_unique_archive_filename( $filename, $attachment_id, &$used_names ) {
		$filename = sanitize_file_name( $filename );
		if ( '' === $filename ) {
			$filename = 'image-' . absint( $attachment_id ) . '.jpg';
		}

		$archive_name = $filename;
		$index        = 1;

		while ( isset( $used_names[ strtolower( $archive_name ) ] ) ) {
			$info         = pathinfo( $filename );
			$base         = isset( $info['filename'] ) ? $info['filename'] : 'image-' . absint( $attachment_id );
			$extension    = isset( $info['extension'] ) && '' !== $info['extension'] ? '.' . $info['extension'] : '';
			$archive_name = $base . '-' . absint( $attachment_id ) . '-' . $index . $extension;
			$index++;
		}

		$used_names[ strtolower( $archive_name ) ] = true;

		return $archive_name;
	}

	/**
	 * Build the note text file contents.
	 *
	 * @param WC_Product $product Product object.
	 * @return string
	 */
	private static function build_note_contents( $product ) {
		$short_description = self::normalize_multiline_text( $product->get_short_description() );
		$gtin              = method_exists( $product, 'get_global_unique_id' ) ? (string) $product->get_global_unique_id() : '';
		$spec_rows         = self::get_specification_rows( $product );
		$labels            = self::get_note_labels();
		$lines             = array(
			$labels['name'] . ': ' . self::value_or_not_available( $product->get_name() ),
			$labels['sku'] . ': ' . self::value_or_not_available( $product->get_sku() ),
			$labels['gtin'] . ': ' . self::value_or_not_available( $gtin ),
			'',
			$labels['short_description'] . ':',
			'' !== $short_description ? $short_description : 'N/A',
		);

		if ( ! empty( $spec_rows ) ) {
			$lines[] = '';
			$lines[] = $labels['specifications'] . ':';

			foreach ( $spec_rows as $row ) {
				$lines[] = $row['label'] . ': ' . $row['value'];
			}
		}

		return implode( "\r\n", $lines ) . "\r\n";
	}

	/**
	 * Get human-readable specification rows for a product.
	 *
	 * @param WC_Product $product Product object.
	 * @return array<int,array{label:string,value:string}>
	 */
	private static function get_specification_rows( $product ) {
		$rows               = array();
		$display_dimensions = apply_filters( 'wc_product_enable_dimensions_display', $product->has_weight() || $product->has_dimensions() );

		if ( $display_dimensions && $product->has_weight() ) {
			$rows[] = array(
				'label' => (string) __( 'Weight', 'woocommerce' ),
				'value' => self::normalize_plain_text_value( wc_format_weight( $product->get_weight() ) ),
			);
		}

		if ( $display_dimensions && $product->has_dimensions() ) {
			$rows[] = array(
				'label' => (string) __( 'Dimensions', 'woocommerce' ),
				'value' => self::normalize_plain_text_value( wc_format_dimensions( $product->get_dimensions( false ) ) ),
			);
		}

		$attributes = array_filter( $product->get_attributes(), 'wc_attributes_array_filter_visible' );

		foreach ( $attributes as $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute ) {
				continue;
			}

			$values = array();

			if ( $attribute->is_taxonomy() ) {
				$attribute_values = wc_get_product_terms( $product->get_id(), $attribute->get_name(), array( 'fields' => 'all' ) );

				foreach ( $attribute_values as $attribute_value ) {
					if ( $attribute_value instanceof WP_Term ) {
						$values[] = self::normalize_plain_text_value( $attribute_value->name );
					}
				}
			} else {
				$values = array_map(
					static function ( $value ) {
						return self::normalize_plain_text_value( $value );
					},
					$attribute->get_options()
				);
			}

			$values = array_values( array_filter( array_map( 'trim', $values ) ) );
			if ( empty( $values ) ) {
				continue;
			}

			$rows[] = array(
				'label' => html_entity_decode( wp_strip_all_tags( wc_attribute_label( $attribute->get_name() ) ), ENT_QUOTES, 'UTF-8' ),
				'value' => self::normalize_plain_text_value( implode( ', ', $values ) ),
			);
		}

		return $rows;
	}

	/**
	 * Get the localized note heading for the specification section.
	 *
	 * @return string
	 */
	private static function get_specifications_heading() {
		if ( class_exists( 'WM_Localization' ) && method_exists( 'WM_Localization', 'is_macedonian_storefront' ) && WM_Localization::is_macedonian_storefront() ) {
			return self::decode_unicode_string( '\u0421\u043f\u0435\u0446\u0438\u0444\u0438\u043a\u0430\u0446\u0438\u0438 \u043d\u0430 \u043f\u0440\u043e\u0438\u0437\u0432\u043e\u0434\u043e\u0442' );
		}

		return 'Specifications';
	}

	/**
	 * Get localized note labels.
	 *
	 * Plain text files cannot carry real bold formatting, so section labels are
	 * emphasized with uppercase text.
	 *
	 * @return array<string,string>
	 */
	private static function get_note_labels() {
		if ( self::is_macedonian_request() ) {
			return array(
				'name'              => self::decode_unicode_string( '\u0418\u041c\u0415' ),
				'sku'               => 'SKU',
				'gtin'              => 'GTIN / UPC / EAN / ISBN',
				'short_description' => self::decode_unicode_string( '\u041a\u0420\u0410\u0422\u041e\u041a \u041e\u041f\u0418\u0421' ),
				'specifications'    => self::decode_unicode_string( '\u0421\u041f\u0415\u0426\u0418\u0424\u0418\u041a\u0410\u0426\u0418\u0418 \u041d\u0410 \u041f\u0420\u041e\u0418\u0417\u0412\u041e\u0414\u041e\u0422' ),
			);
		}

		return array(
			'name'              => 'NAME',
			'sku'               => 'SKU',
			'gtin'              => 'GTIN / UPC / EAN / ISBN',
			'short_description' => 'SHORT DESCRIPTION',
			'specifications'    => 'SPECIFICATIONS',
		);
	}

	/**
	 * Normalize HTML/text fragments into plain-text note values.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function normalize_plain_text_value( $value ) {
		$value = str_replace( "\xc2\xa0", ' ', (string) $value );
		$value = str_replace( '&times;', '×', $value );
		$value = html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' );
		$value = preg_replace( '/\s+/u', ' ', $value );
		$value = trim( (string) $value );

		return rtrim( $value, ", \t\n\r\0\x0B" );
	}

	/**
	 * Decode an ASCII-safe unicode escape string.
	 *
	 * @param string $escaped Escaped unicode string.
	 * @return string
	 */
	private static function decode_unicode_string( $escaped ) {
		$decoded = json_decode( '"' . $escaped . '"' );
		return is_string( $decoded ) ? $decoded : (string) $escaped;
	}

	/**
	 * Resolve the active request language slug for the specs plugin.
	 *
	 * @return string
	 */
	private static function get_request_language_slug() {
		foreach ( array( 'lang', 'glang' ) as $query_key ) {
			if ( ! empty( $_GET[ $query_key ] ) ) {
				$lang = self::normalize_language_slug( wp_unslash( (string) $_GET[ $query_key ] ) );
				if ( '' !== $lang ) {
					return $lang;
				}
			}

			if ( ! empty( $_REQUEST[ $query_key ] ) ) {
				$lang = self::normalize_language_slug( wp_unslash( (string) $_REQUEST[ $query_key ] ) );
				if ( '' !== $lang ) {
					return $lang;
				}
			}
		}

		if ( ! empty( $_SERVER['HTTP_X_GT_LANG'] ) ) {
			$lang = self::normalize_language_slug( wp_unslash( (string) $_SERVER['HTTP_X_GT_LANG'] ) );
			if ( '' !== $lang ) {
				return $lang;
			}
		}

		if ( ! empty( $_COOKIE['googtrans'] ) ) {
			$cookie_lang = self::extract_language_from_urlish_string( wp_unslash( (string) $_COOKIE['googtrans'] ) );
			if ( '' !== $cookie_lang ) {
				return $cookie_lang;
			}
		}

		if ( ! empty( $_SERVER['HTTP_REFERER'] ) ) {
			$referer_lang = self::extract_language_from_urlish_string( wp_unslash( (string) $_SERVER['HTTP_REFERER'] ) );
			if ( '' !== $referer_lang ) {
				return $referer_lang;
			}
		}

		if ( ! empty( $_SERVER['REQUEST_URI'] ) ) {
			$request_lang = self::extract_language_from_urlish_string( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) );
			if ( '' !== $request_lang ) {
				return $request_lang;
			}
		}

		return 'mk';
	}

	/**
	 * Check whether the current specs request should use Macedonian labels.
	 *
	 * @return bool
	 */
	private static function is_macedonian_request() {
		return 'mk' === self::get_request_language_slug();
	}

	/**
	 * Extract a supported language slug from a URL, path, or cookie string.
	 *
	 * @param string $value Raw URL-ish string.
	 * @return string
	 */
	private static function extract_language_from_urlish_string( $value ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return '';
		}

		$query = wp_parse_url( $value, PHP_URL_QUERY );
		if ( is_string( $query ) && '' !== $query ) {
			parse_str( $query, $query_args );

			foreach ( array( 'lang', 'glang' ) as $query_key ) {
				if ( ! empty( $query_args[ $query_key ] ) ) {
					$lang = self::normalize_language_slug( (string) $query_args[ $query_key ] );
					if ( '' !== $lang ) {
						return $lang;
					}
				}
			}
		}

		if ( false !== strpos( $value, '/en/' ) || '/en' === substr( $value, -3 ) ) {
			return 'en';
		}

		if ( false !== strpos( $value, '/mk/' ) || '/mk' === substr( $value, -3 ) ) {
			return 'mk';
		}

		if ( preg_match( '#/(en|mk)(?:/|$)#i', $value, $matches ) ) {
			return self::normalize_language_slug( $matches[1] );
		}

		return '';
	}

	/**
	 * Normalize raw language slugs for this plugin.
	 *
	 * @param string $lang Raw language slug.
	 * @return string
	 */
	private static function normalize_language_slug( $lang ) {
		$lang = sanitize_key( (string) $lang );
		return in_array( $lang, array( 'mk', 'en' ), true ) ? $lang : '';
	}

	/**
	 * Normalize text content to readable plain text with preserved paragraph breaks.
	 *
	 * @param string $html HTML string.
	 * @return string
	 */
	private static function normalize_multiline_text( $html ) {
		$html = (string) $html;
		if ( '' === $html ) {
			return '';
		}

		$replacements = array(
			'</p>'   => "\n\n",
			'<br>'   => "\n",
			'<br />' => "\n",
			'<br/>'  => "\n",
			'</li>'  => "\n",
		);

		$text = str_ireplace( array_keys( $replacements ), array_values( $replacements ), $html );
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( "/\r\n|\r/u", "\n", $text );
		$text = preg_replace( "/[ \t]+\n/u", "\n", $text );
		$text = preg_replace( "/\n{3,}/u", "\n\n", $text );

		return trim( (string) $text );
	}

	/**
	 * Render a value or N/A text.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function value_or_not_available( $value ) {
		$value = trim( html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' ) );
		return '' !== $value ? $value : 'N/A';
	}

	/**
	 * Get a writable temp directory for archives.
	 *
	 * @return string|WP_Error
	 */
	private static function get_temp_directory() {
		$upload_dir = wp_upload_dir();
		$base_dir   = isset( $upload_dir['basedir'] ) ? wp_normalize_path( (string) $upload_dir['basedir'] ) : '';

		if ( '' === $base_dir ) {
			return new WP_Error(
				'wm_b2b_spec_no_temp_dir',
				__( 'Unable to prepare a download directory.', 'woodmak-b2b-spec-download' )
			);
		}

		$temp_dir = trailingslashit( $base_dir ) . 'wm-b2b-spec-download';

		if ( ! wp_mkdir_p( $temp_dir ) || ! is_dir( $temp_dir ) || ! wp_is_writable( $temp_dir ) ) {
			return new WP_Error(
				'wm_b2b_spec_temp_dir_unwritable',
				__( 'Unable to prepare a writable download directory.', 'woodmak-b2b-spec-download' )
			);
		}

		return $temp_dir;
	}

	/**
	 * Stream the archive to the browser.
	 *
	 * @param string     $archive_path Zip file path.
	 * @param WC_Product $product Product object.
	 * @return void
	 */
	private static function stream_archive( $archive_path, $product ) {
		$archive_path  = wp_normalize_path( (string) $archive_path );
		$product_name  = trim( (string) $product->get_name() );
		$product_sku   = trim( (string) $product->get_sku() );
		$download_base = $product_name;

		if ( '' !== $product_sku ) {
			$download_base = '' !== $download_base ? $download_base . ' - ' . $product_sku : $product_sku;
		}

		if ( '' === $download_base ) {
			$download_base = 'product-' . $product->get_id();
		}

		$download_name = sanitize_file_name( $download_base ) . '.zip';

		if ( ! file_exists( $archive_path ) ) {
			self::deny_request( __( 'Archive file is missing.', 'woodmak-b2b-spec-download' ), 500 );
		}

		if ( function_exists( 'wc_nocache_headers' ) ) {
			wc_nocache_headers();
		} else {
			nocache_headers();
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . str_replace( '"', '', $download_name ) . '"' );
		header( 'Content-Length: ' . (string) filesize( $archive_path ) );
		header( 'X-Content-Type-Options: nosniff' );

		readfile( $archive_path );
		wp_delete_file( $archive_path );
		exit;
	}

	/**
	 * Reject the request with a message.
	 *
	 * @param string $message Message.
	 * @param int    $status_code HTTP status.
	 * @return void
	 */
	private static function deny_request( $message, $status_code ) {
		status_header( absint( $status_code ) );
		wp_die( esc_html( $message ) );
	}
}
