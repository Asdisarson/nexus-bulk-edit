<?php
namespace NexusBulkEdit\Rest;

use NexusBulkEdit\Columns\Options;
use NexusBulkEdit\Columns\Registry;
use NexusBulkEdit\Grid\RowLoader;
use NexusBulkEdit\Import\LegacyImport;
use NexusBulkEdit\Plugin;
use NexusBulkEdit\Save\Saver;
use NexusBulkEdit\Search\QueryBuilder;
use NexusBulkEdit\Storage\Store;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * All routes live under nbe/v1 and require the plugin capability. WordPress
 * itself rejects cookie-authenticated REST calls without a valid nonce, so a
 * forged cross-site request never reaches these callbacks as a logged-in user.
 */
final class Controller {

	public const NS            = 'nbe/v1';
	public const MAX_ROWS      = 200;
	public const MAX_PRODUCTS  = 200;
	public const LAZY_OPTIONS_OVER = 300;

	public static function register(): void {
		$routes = array(
			array( '/schema', 'GET', 'schema' ),
			array( '/search', 'POST', 'search' ),
			array( '/rows', 'POST', 'rows' ),
			array( '/options', 'GET', 'options' ),
			array( '/save', 'POST', 'save' ),
			array( '/filters', 'GET', 'filters' ),
			array( '/filters', 'POST', 'save_filter' ),
			array( '/filters/(?P<id>\d+)', 'POST', 'rename_filter' ),
			array( '/filters/(?P<id>\d+)', 'DELETE', 'delete_filter' ),
			array( '/views', 'POST', 'save_view' ),
			array( '/views', 'DELETE', 'delete_view' ),
			array( '/view', 'POST', 'select_view' ),
			array( '/prefs', 'POST', 'prefs' ),
			array( '/settings', 'POST', 'settings' ),
			array( '/import-legacy', 'POST', 'import_legacy' ),
		);
		foreach ( $routes as list( $path, $method, $callback ) ) {
			register_rest_route(
				self::NS,
				$path,
				array(
					'methods'             => $method,
					'permission_callback' => static fn() => Plugin::allowed() && ( ! in_array( $callback, array( 'settings', 'import_legacy' ), true ) || current_user_can( 'manage_woocommerce' ) ),
					'callback'            => static fn( WP_REST_Request $request ) => self::run( $callback, $request ),
				)
			);
		}
	}

	private static function run( string $callback, WP_REST_Request $request ): WP_REST_Response {
		try {
			return new WP_REST_Response( self::$callback( $request ) );
		} catch ( \InvalidArgumentException $e ) {
			return new WP_REST_Response( array( 'message' => $e->getMessage() ), 400 );
		} catch ( \Throwable $e ) {
			wc_get_logger()->error( $e->getMessage(), array( 'source' => 'nexus-bulk-edit' ) );
			return new WP_REST_Response( array( 'message' => __( 'Something went wrong. The details are in the WooCommerce log.', 'nexus-bulk-edit' ) ), 500 );
		}
	}

	/** A request value that should be text; anything else (an array, say) becomes ''. */
	private static function text( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function body( WP_REST_Request $request ): array {
		$body = $request->get_json_params();
		return is_array( $body ) ? $body : array();
	}

	/** Everything the page needs to draw itself. */
	public static function schema( ?WP_REST_Request $request = null ): array {
		$columns = array();
		foreach ( Registry::all() as $col ) {
			$columns[] = array(
				'key'        => $col['key'],
				'label'      => $col['label'],
				'type'       => $col['type'],
				'scope'      => $col['scope'],
				'options'    => $col['options'],
				'sortable'   => (bool) $col['sortable'] && 'special' !== $col['src'],
				'readonly'   => (bool) $col['readonly'],
				'filterable' => (bool) $col['filterable'] && null !== QueryBuilder::kind( $col ),
				'kind'       => QueryBuilder::kind( $col ),
				'isAttr'     => isset( $col['attr'] ) && 'values' === $col['attr'],
			);
		}
		// A choice list with thousands of entries (authors, publishers) is fetched when first needed.
		$options = Options::all();
		$lazy    = array();
		foreach ( $options as $name => $pairs ) {
			if ( count( $pairs ) > self::LAZY_OPTIONS_OVER ) {
				$lazy[]           = $name;
				$options[ $name ] = array();
			}
		}
		return array(
			'columns'       => $columns,
			'options'       => $options,
			'lazyOptions'   => $lazy,
			'operators'     => QueryBuilder::OPERATORS,
			'views'         => Store::views(),
			'selectedView'  => Store::selected_view(),
			'filters'       => Store::filters(),
			'prefs'         => Store::prefs(),
			'settings'      => array( 'chunk' => Store::settings()['chunk'], 'default_view' => Store::settings()['default_view'] ),
			'variableTypes' => Registry::variable_types(),
			'deleteValue'   => Options::DELETE,
			'decimals'      => wc_get_price_decimals(),
			'legacy'        => current_user_can( 'manage_woocommerce' ) ? LegacyImport::available() : null,
			'limits'        => array( 'rows' => self::MAX_ROWS, 'products' => max( 1, min( self::MAX_PRODUCTS, (int) apply_filters( 'nbe_save_chunk_size', Store::settings()['chunk'] ) ) ) ),
		);
	}

	/** @return string[]|null the column keys the browser asked for, or null for all */
	private static function fields( array $body ): ?array {
		return isset( $body['fields'] ) && is_array( $body['fields'] ) ? array_slice( array_values( array_filter( $body['fields'], 'is_string' ) ), 0, 1000 ) : null;
	}

	/**
	 * Adds the names of the choices these rows use from the long lists that are not in the
	 * start-up data, so their cells read properly without fetching thousands of entries.
	 */
	private static function with_labels( array $payload ): array {
		$labels  = array();
		$options = null;
		$present = $payload['rows'] ? $payload['rows'][0]['v'] : array();
		foreach ( array_intersect_key( Registry::all(), $present ) as $key => $col ) {
			if ( 'select' !== $col['type'] || ! $col['options'] ) {
				continue;
			}
			$values = array();
			foreach ( $payload['rows'] as $row ) {
				$value = $row['v'][ $key ] ?? '';
				if ( is_scalar( $value ) && '' !== (string) $value ) {
					$values[ (string) $value ] = true;
				}
			}
			if ( ! $values ) {
				continue;
			}
			$options = $options ?? Options::all();
			$set     = $options[ $col['options'] ] ?? array();
			if ( count( $set ) <= self::LAZY_OPTIONS_OVER ) {
				continue;
			}
			foreach ( $set as $pair ) {
				if ( isset( $values[ (string) $pair[0] ] ) ) {
					$labels[ $col['options'] ][ (string) $pair[0] ] = $pair[1];
				}
			}
		}
		$payload['labels'] = $labels;
		return $payload;
	}

	public static function search( WP_REST_Request $request ): array {
		$body   = self::body( $request );
		$result = ( new QueryBuilder() )->search( $body );
		// The first screenful comes back with the list itself, saving a round trip.
		$result['first'] = self::with_labels( ( new RowLoader() )->load( array_slice( $result['ids'], 0, self::MAX_ROWS ), self::fields( $body ) ) );
		return $result;
	}

	public static function rows( WP_REST_Request $request ): array {
		$body = self::body( $request );
		$ids  = array_slice( array_map( 'intval', (array) ( $body['ids'] ?? array() ) ), 0, self::MAX_ROWS );
		return self::with_labels( ( new RowLoader() )->load( $ids, self::fields( $body ) ) );
	}

	/** One choice list, for the long ones that are left out of the page's start-up data. */
	public static function options( WP_REST_Request $request ): array {
		$name = $request->get_param( 'name' );
		$name = is_string( $name ) ? $name : '';
		$all  = Options::all();
		if ( ! isset( $all[ $name ] ) ) {
			throw new \InvalidArgumentException( 'Unknown choice list.' );
		}
		return array( 'name' => $name, 'options' => $all[ $name ] );
	}

	public static function save( WP_REST_Request $request ): array {
		$body    = self::body( $request );
		$changes = array_values( array_filter( (array) ( $body['changes'] ?? array() ), 'is_array' ) );
		if ( count( $changes ) > self::MAX_PRODUCTS ) {
			throw new \InvalidArgumentException( 'Too many products in one request.' );
		}
		$options = array(
			'auto_create'     => ! empty( $body['auto_create'] ),
			'new_values_only' => ! empty( $body['new_values_only'] ),
		);
		$result  = ( new Saver() )->save( $changes, $options );
		// The parents come back too: a variation's change moves its product's price range and stock status.
		$fresh   = self::with_labels( ( new RowLoader() )->load( array_merge( $result['saved'], array_keys( $result['errors'] ), $result['parents'] ), self::fields( $body ) ) );
		return $result + array( 'rows' => $fresh['rows'], 'images' => $fresh['images'], 'labels' => $fresh['labels'] );
	}

	public static function filters(): array {
		return Store::filters();
	}

	public static function save_filter( WP_REST_Request $request ): array {
		$body = self::body( $request );
		$id   = Store::save_filter( self::text( $body['name'] ?? '' ), (array) ( $body['state'] ?? array() ), (int) ( $body['id'] ?? 0 ) );
		return array( 'id' => $id, 'filters' => Store::filters() );
	}

	public static function rename_filter( WP_REST_Request $request ): array {
		Store::rename_filter( (int) $request['id'], self::text( self::body( $request )['name'] ?? '' ) );
		return array( 'filters' => Store::filters() );
	}

	public static function delete_filter( WP_REST_Request $request ): array {
		Store::delete_filter( (int) $request['id'] );
		return array( 'filters' => Store::filters() );
	}

	public static function save_view( WP_REST_Request $request ): array {
		$body = self::body( $request );
		$id   = Store::save_view( self::text( $body['name'] ?? '' ), (array) ( $body['hidden'] ?? array() ) );
		return array( 'id' => $id, 'views' => Store::views() );
	}

	public static function delete_view( WP_REST_Request $request ): array {
		Store::delete_view( self::text( self::body( $request )['id'] ?? '' ) );
		return array( 'views' => Store::views(), 'selectedView' => Store::selected_view() );
	}

	public static function select_view( WP_REST_Request $request ): array {
		Store::select_view( self::text( self::body( $request )['id'] ?? '' ) );
		return array( 'selectedView' => Store::selected_view() );
	}

	public static function prefs( WP_REST_Request $request ): array {
		Store::save_prefs( self::body( $request ) );
		return Store::prefs();
	}

	public static function settings( WP_REST_Request $request ): array {
		$body   = self::body( $request );
		$change = array();
		if ( isset( $body['chunk'] ) ) {
			$change['chunk'] = max( 1, min( self::MAX_PRODUCTS, (int) $body['chunk'] ) );
		}
		if ( isset( $body['default_view'] ) && is_string( $body['default_view'] ) && isset( Store::views()[ $body['default_view'] ] ) ) {
			$change['default_view'] = (string) $body['default_view'];
		}
		if ( $change ) {
			Store::save_settings( $change );
		}
		$settings = Store::settings();
		return array( 'chunk' => $settings['chunk'], 'default_view' => $settings['default_view'] );
	}

	public static function import_legacy(): array {
		$report = LegacyImport::run();
		return $report + array( 'filters' => Store::filters(), 'views' => Store::views() );
	}
}
