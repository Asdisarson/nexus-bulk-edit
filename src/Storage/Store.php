<?php
namespace NexusBulkEdit\Storage;

use NexusBulkEdit\Columns\Registry;

defined( 'ABSPATH' ) || exit;

/** Saved filters (a private post type) and views (one option, shared by all editors). */
final class Store {

	public const FILTER_TYPE  = 'nbe_filter';
	public const VIEWS_OPTION = 'nbe_views';
	public const VIEW_META    = 'nbe_selected_view';
	public const PREFS_META   = 'nbe_prefs';
	public const SETTINGS     = 'nbe_settings';

	/** The only capabilities the editor can be tied to. Anything else stored in the option is ignored. */
	public const CAPABILITIES = array( 'manage_woocommerce', 'manage_options', 'edit_others_products' );

	public const MAX_VIEWS    = 100;
	public const MAX_FILTERS  = 500;
	public const MAX_NAME     = 100;
	public const MAX_FILTER_BYTES = 32768;

	public static function register(): void {
		register_post_type(
			self::FILTER_TYPE,
			array(
				'label'        => 'Nexus Bulk Edit filters',
				'public'       => false,
				'show_ui'      => false,
				'show_in_rest' => false,
				'rewrite'      => false,
				'query_var'    => false,
				'supports'     => array( 'title' ),
				'can_export'   => true,
			)
		);
	}

	/* ---------- site-wide settings ---------- */

	/**
	 * @return array{capability:string,chunk:int,default_view:string,auto_create:bool,new_values_only:bool,imported:bool}
	 */
	public static function settings(): array {
		$saved = get_option( self::SETTINGS, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'capability'      => in_array( (string) ( $saved['capability'] ?? '' ), self::CAPABILITIES, true ) ? (string) $saved['capability'] : 'manage_woocommerce',
			'chunk'           => max( 1, min( 200, (int) ( $saved['chunk'] ?? 50 ) ) ),
			'default_view'    => (string) ( $saved['default_view'] ?? 'all' ),
			'auto_create'     => ! empty( $saved['auto_create'] ),
			'new_values_only' => ! empty( $saved['new_values_only'] ),
			'imported'        => ! empty( $saved['imported'] ),
		);
	}

	public static function save_settings( array $change ): void {
		// Only what was actually set is stored, so a later change to a default still reaches this site.
		$saved = get_option( self::SETTINGS, array() );
		update_option( self::SETTINGS, array_merge( is_array( $saved ) ? $saved : array(), $change ), true );
	}

	/* ---------- filters ---------- */

	/** @return array<int,array{id:int,name:string,state:array}> */
	public static function filters(): array {
		$posts = get_posts(
			array(
				'post_type'      => self::FILTER_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => 500,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		$out = array();
		foreach ( $posts as $post ) {
			$state = json_decode( $post->post_content, true );
			$out[] = array(
				'id'    => $post->ID,
				'name'  => $post->post_title,
				'state' => is_array( $state ) ? $state : array(),
			);
		}
		return $out;
	}

	private static function filter_post( int $id ): ?\WP_Post {
		$post = $id ? get_post( $id ) : null;
		// Only this plugin's own posts may ever be touched through these routes.
		return ( $post && self::FILTER_TYPE === $post->post_type ) ? $post : null;
	}

	public static function save_filter( string $name, array $state, int $id = 0 ): int {
		$name = mb_substr( sanitize_text_field( $name ), 0, self::MAX_NAME );
		if ( '' === $name ) {
			throw new \InvalidArgumentException( __( 'A filter needs a name.', 'nexus-bulk-edit' ) );
		}
		if ( ! $id && (int) wp_count_posts( self::FILTER_TYPE )->private >= self::MAX_FILTERS ) {
			throw new \InvalidArgumentException( __( 'There are too many saved filters. Delete some first.', 'nexus-bulk-edit' ) );
		}
		$json = (string) wp_json_encode( $state, JSON_HEX_TAG | JSON_HEX_AMP );
		if ( strlen( $json ) > self::MAX_FILTER_BYTES ) {
			throw new \InvalidArgumentException( __( 'That filter is too large to save.', 'nexus-bulk-edit' ) );
		}
		if ( isset( $state['filter'] ) && is_array( $state['filter'] ) ) {
			\NexusBulkEdit\Search\QueryBuilder::check_shape( $state['filter'] );
		}
		$data = array(
			'post_type'    => self::FILTER_TYPE,
			'post_status'  => 'private',
			'post_title'   => $name,
			// Hex-escaped so kses never sees anything that looks like a tag.
			'post_content' => wp_slash( $json ),
		);
		if ( $id ) {
			if ( ! self::filter_post( $id ) ) {
				throw new \InvalidArgumentException( __( 'Filter not found.', 'nexus-bulk-edit' ) );
			}
			$data['ID'] = $id;
		}
		$result = wp_insert_post( $data, true );
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( $result->get_error_message() );
		}
		return (int) $result;
	}

	public static function rename_filter( int $id, string $name ): void {
		$name = sanitize_text_field( $name );
		if ( ! self::filter_post( $id ) || '' === $name ) {
			throw new \InvalidArgumentException( __( 'Filter not found.', 'nexus-bulk-edit' ) );
		}
		wp_update_post( array( 'ID' => $id, 'post_title' => $name ) );
	}

	public static function delete_filter( int $id ): void {
		if ( ! self::filter_post( $id ) ) {
			throw new \InvalidArgumentException( __( 'Filter not found.', 'nexus-bulk-edit' ) );
		}
		wp_delete_post( $id, true );
	}

	/* ---------- views ---------- */

	/** @return array<string,array{name:string,hidden:string[],builtin:bool}> keyed by view id */
	public static function views(): array {
		$non_standard = array();
		foreach ( Registry::all() as $key => $col ) {
			if ( ! $col['standard'] ) {
				$non_standard[] = $key;
			}
		}
		$views = array(
			'all'      => array( 'name' => __( 'All Columns', 'nexus-bulk-edit' ), 'hidden' => array(), 'builtin' => true ),
			'standard' => array( 'name' => __( 'Standard Columns', 'nexus-bulk-edit' ), 'hidden' => $non_standard, 'builtin' => true ),
		);
		$custom = get_option( self::VIEWS_OPTION, array() );
		if ( is_array( $custom ) ) {
			ksort( $custom, SORT_NATURAL | SORT_FLAG_CASE );
			foreach ( $custom as $name => $hidden ) {
				$views[ 'custom:' . $name ] = array(
					'name'    => (string) $name,
					'hidden'  => array_values( array_filter( (array) $hidden, 'is_string' ) ),
					'builtin' => false,
				);
			}
		}
		return $views;
	}

	public static function save_view( string $name, array $hidden ): string {
		$name = mb_substr( sanitize_text_field( $name ), 0, self::MAX_NAME );
		if ( '' === $name ) {
			throw new \InvalidArgumentException( __( 'A view needs a name.', 'nexus-bulk-edit' ) );
		}
		$known  = Registry::all();
		$hidden = array_values( array_unique( array_filter( array_map( 'strval', array_filter( $hidden, 'is_scalar' ) ), static fn( $key ) => isset( $known[ $key ] ) ) ) );
		$custom = get_option( self::VIEWS_OPTION, array() );
		$custom = is_array( $custom ) ? $custom : array();
		if ( ! isset( $custom[ $name ] ) && count( $custom ) >= self::MAX_VIEWS ) {
			throw new \InvalidArgumentException( __( 'There are too many views. Delete some first.', 'nexus-bulk-edit' ) );
		}
		$custom[ $name ] = $hidden;
		update_option( self::VIEWS_OPTION, $custom, false );
		self::select_view( 'custom:' . $name );
		return 'custom:' . $name;
	}

	public static function delete_view( string $id ): void {
		$custom = get_option( self::VIEWS_OPTION, array() );
		$name   = str_starts_with( $id, 'custom:' ) ? substr( $id, 7 ) : '';
		if ( ! is_array( $custom ) || ! isset( $custom[ $name ] ) ) {
			throw new \InvalidArgumentException( __( 'View not found.', 'nexus-bulk-edit' ) );
		}
		unset( $custom[ $name ] );
		update_option( self::VIEWS_OPTION, $custom, false );
	}

	public static function selected_view(): string {
		$views = self::views();
		$id    = (string) get_user_meta( get_current_user_id(), self::VIEW_META, true );
		if ( isset( $views[ $id ] ) ) {
			return $id;
		}
		// Someone who has not picked a view yet starts on the site's default.
		$default = self::settings()['default_view'];
		return isset( $views[ $default ] ) ? $default : 'all';
	}

	public static function select_view( string $id ): void {
		if ( isset( self::views()[ $id ] ) ) {
			update_user_meta( get_current_user_id(), self::VIEW_META, $id );
		}
	}

	/* ---------- per-user preferences ---------- */

	public static function prefs(): array {
		$prefs = get_user_meta( get_current_user_id(), self::PREFS_META, true );
		if ( ! is_array( $prefs ) ) {
			$prefs = self::settings(); // not chosen yet: the site's defaults
		}
		return array(
			'auto_create'     => ! empty( $prefs['auto_create'] ),
			'new_values_only' => ! empty( $prefs['new_values_only'] ),
		);
	}

	public static function save_prefs( array $prefs ): void {
		update_user_meta(
			get_current_user_id(),
			self::PREFS_META,
			array(
				'auto_create'     => ! empty( $prefs['auto_create'] ),
				'new_values_only' => ! empty( $prefs['new_values_only'] ),
			)
		);
	}
}
