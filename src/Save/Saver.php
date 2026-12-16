<?php
namespace NexusBulkEdit\Save;

use NexusBulkEdit\Columns\Attributes;
use NexusBulkEdit\Columns\Options;
use NexusBulkEdit\Columns\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Applies edited cells. Each product is loaded once, changed through
 * WooCommerce's own setters and saved once, so lookup tables, caches and the
 * hooks other plugins listen to all stay correct.
 */
final class Saver {

	private const MAX_LIST = 500;

	/** @var array<int,true> parents of the variations saved in this call */
	private array $parents = array();

	private bool $attributes_changed = false;

	/** True while a save request is being applied. */
	public static bool $running = false;

	/**
	 * @param array $changes  [ { id: int, fields: { columnKey: value } }, ... ]
	 * @param array $options  { auto_create: bool, new_values_only: bool }
	 * @return array{saved:int[],deleted:int[],created:int[],errors:array<int,string>,parents:int[]}
	 */
	public function save( array $changes, array $options = array() ): array {
		$result = array( 'saved' => array(), 'deleted' => array(), 'created' => array(), 'errors' => array(), 'parents' => array() );
		self::$running = true;
		do_action( 'nbe_before_save', $changes );

		foreach ( $changes as $change ) {
			$id     = (int) ( $change['id'] ?? 0 );
			$fields = is_array( $change['fields'] ?? null ) ? $change['fields'] : array();
			if ( ! $id || ! $fields ) {
				continue;
			}
			try {
				$outcome = $this->save_one( $id, $fields, $options );
				if ( 'deleted' === $outcome['state'] ) {
					$result['deleted'][] = $id;
				} else {
					$result['saved'][] = $id;
				}
				$result['created'] = array_merge( $result['created'], $outcome['created'] );
			} catch ( Refusal | \WC_Data_Exception $e ) {
				// Raised on purpose, by this class or by WooCommerce's own validation: safe to show.
				$result['errors'][ $id ] = wp_strip_all_tags( $e->getMessage() );
			} catch ( \Throwable $e ) {
				wc_get_logger()->error( "Product {$id}: " . $e->getMessage(), array( 'source' => 'nexus-bulk-edit' ) );
				$result['errors'][ $id ] = __( 'Could not be saved. The details are in the WooCommerce log.', 'nexus-bulk-edit' );
			}
		}

		// Each variable product whose variations changed gets its price range and stock status rebuilt once.
		foreach ( array_keys( $this->parents ) as $parent_id ) {
			if ( ! in_array( $parent_id, $result['deleted'], true ) && get_post( $parent_id ) ) {
				\WC_Product_Variable::sync( $parent_id );
				$result['parents'][] = (int) $parent_id;
			}
		}
		$this->parents = array();
		if ( $this->attributes_changed ) {
			Attributes::flush();
			$this->attributes_changed = false;
		}

		self::$running = false;
		do_action( 'nbe_after_save', $result, $changes );
		return $result;
	}

	/** @return array{state:string,created:int[]} */
	private function save_one( int $id, array $fields, array $options ): array {
		if ( ! current_user_can( 'edit_product', $id ) ) {
			throw new Refusal( __( 'You are not allowed to edit this product.', 'nexus-bulk-edit' ) );
		}
		$product = wc_get_product( $id );
		if ( ! $product ) {
			throw new Refusal( __( 'Product not found.', 'nexus-bulk-edit' ) );
		}
		$is_variation = $product->is_type( 'variation' );

		// Resolve and check every field before anything is written.
		$todo = array();
		foreach ( $fields as $key => $value ) {
			$col = Registry::get( (string) $key );
			if ( ! $col || $col['readonly'] ) {
				throw new Refusal( sprintf( 'Field "%s" cannot be edited.', sanitize_text_field( (string) $key ) ) );
			}
			if ( ! $this->in_scope( $col, $product ) ) {
				/* translators: %s: column name */
				throw new Refusal( sprintf( __( '"%s" cannot be edited on this row.', 'nexus-bulk-edit' ), $col['label'] ) );
			}
			$todo[ $col['key'] ] = array( $col, $value );
		}

		if ( isset( $todo['status'] ) && in_array( $todo['status'][1], array( Options::DELETE, 'trash' ), true ) ) {
			if ( ! current_user_can( 'delete_product', $id ) ) {
				throw new Refusal( __( 'You are not allowed to delete this product.', 'nexus-bulk-edit' ) );
			}
			if ( $is_variation ) {
				$this->parents[ $product->get_parent_id() ] = true; // its price range and stock status change
			}
			// "Move to trash" can be undone from the Products screen; "Delete permanently" cannot.
			$product->delete( Options::DELETE === $todo['status'][1] );
			return array( 'state' => 'deleted', 'created' => array() );
		}

		// A type change swaps the class, so it happens first and the rest applies to the new object.
		$original_type = null;
		if ( isset( $todo['type'] ) && ! $is_variation ) {
			$type = (string) $todo['type'][1];
			if ( ! array_key_exists( $type, wc_get_product_types() ) ) {
				throw new Refusal( __( 'Unknown product type.', 'nexus-bulk-edit' ) );
			}
			if ( $type !== $product->get_type() ) {
				$original_type = $product->get_type();
				$class         = \WC_Product_Factory::get_product_classname( $id, $type );
				$product = new $class( $id );
				$product->save();
			}
			unset( $todo['type'] );
		}

		$after       = array();
		$new_values  = array();
		try {
			// A download's name and file are one object, so both cells are applied together.
			if ( isset( $todo['download_name'] ) || isset( $todo['download_file'] ) ) {
				$this->apply_download(
					$product,
					isset( $todo['download_name'] ) ? $this->text( $todo['download_name'][1] ) : null,
					isset( $todo['download_file'] ) ? $this->text( $todo['download_file'][1] ) : null
				);
				unset( $todo['download_name'], $todo['download_file'] );
			}
			foreach ( $todo as $key => list( $col, $value ) ) {
				$this->apply( $product, $col, $value, $after, $new_values, $options );
			}
			// "Published" means published now. WordPress would keep a product with a later publish
			// date as "Scheduled", so that date moves to now unless a date was typed in this same save.
			$date = $product->get_date_created();
			if ( isset( $todo['status'] ) && 'publish' === $product->get_status() && ! isset( $todo['date_created'] ) && $date && $date->getTimestamp() > time() ) {
				$product->set_date_created( time() );
			}
			$product->save();
		} catch ( \Throwable $e ) {
			if ( null !== $original_type ) {
				// The row is refused as a whole, so the type goes back to what it was.
				$class = \WC_Product_Factory::get_product_classname( $id, $original_type );
				( new $class( $id ) )->save();
			}
			throw $e;
		}
		foreach ( $after as $callback ) {
			$callback( $product );
		}

		$created = array();
		if ( ! empty( $options['auto_create'] ) && $new_values && $product->is_type( Registry::variable_types() ) ) {
			$created = ( new VariationCreator() )->create( $product->get_id(), ! empty( $options['new_values_only'] ) ? $new_values : array() );
		}

		if ( $product->is_type( 'variation' ) ) {
			$this->parents[ $product->get_parent_id() ] = true;
		}
		return array( 'state' => 'saved', 'created' => $created );
	}

	private function in_scope( array $col, \WC_Product $product ): bool {
		$is_variation = $product->is_type( 'variation' );
		switch ( $col['scope'] ) {
			case 'parent':
				return ! $is_variation;
			case 'variation':
				return $is_variation;
			case 'parent_variation':
				return $is_variation || ! $product->is_type( Registry::variable_types() );
		}
		return true;
	}

	private function bool( $value ): bool {
		return in_array( strtolower( trim( (string) ( is_scalar( $value ) ? $value : '' ) ) ), array( 'yes', 'true', '1', 'on' ), true );
	}

	private function text( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	private function html( $value ): string {
		$value = $this->text( $value );
		return current_user_can( 'unfiltered_html' ) ? $value : wp_kses_post( $value );
	}

	private function decimal( $value ): string {
		$value = trim( $this->text( $value ) );
		if ( '' === $value ) {
			return '';
		}
		// Only digits, a minus sign and one decimal mark (a dot, or the store's own separator) are accepted.
		// Anything else is refused instead of guessed at: "250,50" must never quietly become 25050.
		$separator = preg_quote( wc_get_price_decimal_separator(), '/' );
		if ( ! preg_match( '/^-?\d*(?:(?:\.|' . $separator . ')\d+)?$/', $value ) || ! preg_match( '/\d/', $value ) ) {
			throw new Refusal( __( 'A number is required.', 'nexus-bulk-edit' ) );
		}
		return (string) wc_format_decimal( str_replace( wc_get_price_decimal_separator(), '.', $value ) );
	}

	private function choice( array $col, $value ): string {
		$value = $this->text( $value );
		if ( ! in_array( $value, Options::values( (string) $col['options'] ), true ) ) {
			/* translators: %s: column name */
			throw new Refusal( sprintf( __( 'That choice is not valid for "%s".', 'nexus-bulk-edit' ), $col['label'] ) );
		}
		return $value;
	}

	/** @return int[] existing term IDs of the taxonomy */
	private function term_ids( string $taxonomy, $value ): array {
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', (array) $value ) ) ) ), 0, self::MAX_LIST );
		return array_values( array_filter( $ids, static fn( $id ) => (bool) term_exists( $id, $taxonomy ) ) );
	}

	private function date( $value, string $time = '' ): string {
		$value = trim( $this->text( $value ) );
		if ( '' === $value ) {
			return '';
		}
		$ts = strtotime( $value );
		if ( false === $ts ) {
			throw new Refusal( __( 'That date is not valid.', 'nexus-bulk-edit' ) );
		}
		return '' === $time ? gmdate( 'Y-m-d H:i:s', $ts ) : gmdate( 'Y-m-d', $ts ) . ' ' . $time;
	}

	/**
	 * @param callable[] $after      callbacks to run after save() (term writes that have no setter)
	 * @param string[]   $new_values attribute values added by this edit, as "name=value"
	 */
	private function apply( \WC_Product $product, array $col, $value, array &$after, array &$new_values, array $options ): void {
		$key = $col['key'];

		// Categories, tags, brands and attributes: the right WordPress asks for on the product screen.
		if ( ( isset( $col['attr'] ) || 'tax' === $col['src'] ) && ! current_user_can( 'assign_product_terms' ) ) {
			throw new Refusal( __( 'You are not allowed to change categories, tags or attributes.', 'nexus-bulk-edit' ) );
		}

		if ( isset( $col['attr'] ) ) {
			$this->apply_attribute( $product, $col, $value, $new_values, $options );
			return;
		}

		switch ( $key ) {
			case 'name':
				$name = sanitize_text_field( $this->text( $value ) );
				if ( '' === $name ) {
					throw new Refusal( __( 'A product needs a name.', 'nexus-bulk-edit' ) );
				}
				$product->set_name( $name );
				return;
			case 'status':
				$status = $this->choice( $col, $value );
				if ( $product->is_type( 'variation' ) && ! in_array( $status, array( 'publish', 'private' ), true ) ) {
					throw new Refusal( __( 'A variation can only be enabled (published) or disabled (private).', 'nexus-bulk-edit' ) );
				}
				// Taking a product out of the trash needs the same right WordPress asks for when restoring it.
				if ( 'trash' === $product->get_status() && ! current_user_can( 'delete_product', $product->get_id() ) ) {
					throw new Refusal( __( 'You are not allowed to restore this product from the trash.', 'nexus-bulk-edit' ) );
				}
				// "Scheduled" is not offered as a choice, so publishing is the only status that needs this right.
				if ( 'publish' === $status && 'publish' !== $product->get_status() && ! current_user_can( 'publish_products' ) ) {
					throw new Refusal( __( 'You are not allowed to publish products.', 'nexus-bulk-edit' ) );
				}
				// The editor itself already asks for this right; checked again for code that calls the saver directly.
				if ( 'private' === $status && 'private' !== $product->get_status() && ! current_user_can( 'edit_private_products' ) ) {
					throw new Refusal( __( 'You are not allowed to make products private.', 'nexus-bulk-edit' ) );
				}
				$product->set_status( $status );
				return;
			case 'regular_price':
				$product->set_regular_price( $this->decimal( $value ) );
				return;
			case 'sale_price':
				$product->set_sale_price( $this->decimal( $value ) );
				return;
			case 'sale_from':
				$product->set_date_on_sale_from( $this->date( $value, '00:00:00' ) );
				return;
			case 'sale_to':
				$product->set_date_on_sale_to( $this->date( $value, '23:59:59' ) );
				return;
			case 'description':
			case 'variation_description':
				$product->set_description( $this->html( $value ) );
				return;
			case 'short_description':
				$product->set_short_description( $this->html( $value ) );
				return;
			case 'sku':
				$product->set_sku( wc_clean( $this->text( $value ) ) );
				return;
			case 'categories':
				$product->set_category_ids( $this->term_ids( 'product_cat', $value ) );
				return;
			case 'tags':
				$product->set_tag_ids( $this->term_ids( 'product_tag', $value ) );
				return;
			case 'tax_status':
				$product->set_tax_status( $this->choice( $col, $value ) );
				return;
			case 'tax_class':
				$class = $this->text( $value );
				if ( 'parent' === $class && ! $product->is_type( 'variation' ) ) {
					$class = '';
				}
				if ( 'parent' !== $class ) {
					$class = $this->choice( $col, $class );
				}
				$product->set_tax_class( $class );
				return;
			case 'weight':
			case 'length':
			case 'width':
			case 'height':
				$product->{"set_{$key}"}( $this->decimal( $value ) );
				return;
			case 'shipping_class':
				$ids = $this->term_ids( 'product_shipping_class', array( $value ) );
				$product->set_shipping_class_id( $ids[0] ?? 0 );
				return;
			case 'manage_stock':
				$product->set_manage_stock( $this->bool( $value ) );
				return;
			case 'stock':
				$stock = $this->decimal( $value );
				$product->set_stock_quantity( '' === $stock ? null : wc_stock_amount( $stock ) );
				return;
			case 'backorders':
				$product->set_backorders( $this->choice( $col, $value ) );
				return;
			case 'low_stock':
				$amount = $this->decimal( $value );
				$product->set_low_stock_amount( '' === $amount ? '' : absint( $amount ) );
				return;
			case 'stock_status':
				$product->set_stock_status( $this->choice( $col, $value ) );
				return;
			case 'sold_individually':
				$product->set_sold_individually( $this->bool( $value ) );
				return;
			case 'product_url':
			case 'button_text':
				if ( ! $product->is_type( 'external' ) ) {
					throw new Refusal( __( 'Only external products have this field.', 'nexus-bulk-edit' ) );
				}
				if ( 'product_url' === $key ) {
					$product->set_product_url( esc_url_raw( $this->text( $value ) ) );
				} else {
					$product->set_button_text( sanitize_text_field( $this->text( $value ) ) );
				}
				return;
			case 'virtual':
				$product->set_virtual( $this->bool( $value ) );
				return;
			case 'downloadable':
				$product->set_downloadable( $this->bool( $value ) );
				return;
			case 'download_limit':
			case 'download_expiry':
				$number = $this->decimal( $value );
				$product->{"set_{$key}"}( '' === $number ? -1 : absint( $number ) );
				return;
			case 'upsells':
				$product->set_upsell_ids( $this->linked_ids( $value, $product->get_id() ) );
				return;
			case 'cross_sells':
				$product->set_cross_sell_ids( $this->linked_ids( $value, $product->get_id() ) );
				return;
			case 'purchase_note':
				$product->set_purchase_note( wp_kses_post( $this->text( $value ) ) );
				return;
			case 'reviews':
				$product->set_reviews_allowed( $this->bool( $value ) );
				return;
			case 'slug':
				$product->set_slug( sanitize_title( $this->text( $value ) ) );
				return;
			case 'menu_order':
				$product->set_menu_order( (int) $this->decimal( $value ) );
				return;
			case 'visibility':
				$product->set_catalog_visibility( $this->choice( $col, $value ) );
				return;
			case 'featured':
				$product->set_featured( $this->bool( $value ) );
				return;
			case 'date_created':
				$date = $this->date( $value );
				if ( '' === $date ) {
					throw new Refusal( __( 'A publish date is required.', 'nexus-bulk-edit' ) );
				}
				// The grid shows site-local time and WooCommerce reads the string the same way.
				$product->set_date_created( trim( $this->text( $value ) ) );
				return;
			case 'image':
				$product->set_image_id( $this->attachment( $value ) );
				return;
			case 'gallery':
				$ids = array_filter( array_map( array( $this, 'attachment' ), array_slice( explode( ',', $this->text( $value ) ), 0, self::MAX_LIST ) ) );
				$product->set_gallery_image_ids( array_values( $ids ) );
				return;
		}

		if ( 'tax' === $col['src'] ) {
			$taxonomy = $col['ref'];
			$ids      = $this->term_ids( $taxonomy, (array) $value );
			$after[]  = static function ( \WC_Product $p ) use ( $taxonomy, $ids ) {
				wp_set_object_terms( $p->get_id(), $ids, $taxonomy );
			};
			return;
		}

		if ( 'meta' === $col['src'] ) {
			// Columns added through the nbe_columns filter: plain meta, cleaned by type.
			$clean = match ( $col['type'] ) {
				'checkbox'           => $this->bool( $value ) ? ( $col['checked'] ?? 'yes' ) : ( $col['unchecked'] ?? 'no' ),
				'number', 'currency' => $this->decimal( $value ),
				'textarea'           => $this->html( $value ),
				'select'             => $this->choice( $col, $value ),
				default              => sanitize_text_field( $this->text( $value ) ),
			};
			$clean = apply_filters( 'nbe_save_meta_value', $clean, $col, $product );
			if ( '' === $clean ) {
				$product->delete_meta_data( $col['ref'] );
			} else {
				$product->update_meta_data( $col['ref'], $clean );
			}
			return;
		}

		if ( ! apply_filters( 'nbe_save_special', false, $col, $value, $product ) ) {
			throw new Refusal( sprintf( 'Field "%s" has no save handler.', $key ) );
		}
	}

	/**
	 * A comma-separated list of SKUs or #IDs, turned into product IDs.
	 *
	 * @return int[]
	 */
	private function linked_ids( $value, int $self ): array {
		$ids = array();
		foreach ( array_slice( array_filter( array_map( 'trim', explode( ',', $this->text( $value ) ) ), 'strlen' ), 0, self::MAX_LIST ) as $token ) {
			$id = str_starts_with( $token, '#' ) ? absint( substr( $token, 1 ) ) : (int) wc_get_product_id_by_sku( $token );
			if ( ! $id && ctype_digit( $token ) ) {
				$id = (int) $token;
			}
			// The same answer whether the product is missing, trashed or not the user's to see, so nothing can be probed.
			if ( ! $id || 'product' !== get_post_type( $id ) || 'trash' === get_post_status( $id ) || ! current_user_can( 'read_post', $id ) ) {
				/* translators: %s: what the user typed */
				throw new Refusal( sprintf( __( 'No product found for "%s". Use a SKU, or # followed by the product ID.', 'nexus-bulk-edit' ), sanitize_text_field( $token ) ) );
			}
			if ( $id !== $self ) {
				$ids[ $id ] = $id;
			}
		}
		return array_values( $ids );
	}

	private function attachment( $value ): int {
		$id = absint( is_scalar( $value ) ? $value : 0 );
		return ( $id && 'attachment' === get_post_type( $id ) && current_user_can( 'read_post', $id ) ) ? $id : 0;
	}

	/** @param string|null $name null leaves the name as it is; same for $file */
	private function apply_download( \WC_Product $product, ?string $name, ?string $file ): void {
		$downloads = $product->get_downloads();
		// WooCommerce only notices a change when the object is a new one, so edit a copy.
		$first     = $downloads ? clone reset( $downloads ) : new \WC_Product_Download();
		if ( null !== $name ) {
			$first->set_name( sanitize_text_field( $name ) );
		}
		if ( null !== $file ) {
			$first->set_file( esc_url_raw( $file ) );
		}
		if ( $downloads ) {
			array_shift( $downloads );
		}
		if ( '' !== (string) $first->get_file() ) {
			if ( ! $first->get_id() ) {
				$first->set_id( wp_generate_uuid4() );
			}
			array_unshift( $downloads, $first );
		} elseif ( '' !== (string) $first->get_name() ) {
			throw new Refusal( __( 'A download needs a file URL as well as a name.', 'nexus-bulk-edit' ) );
		}
		$product->set_downloads( array_values( $downloads ) );
	}

	private function apply_attribute( \WC_Product $product, array $col, $value, array &$new_values, array $options ): void {
		$name = $col['ref'];
		$attr = Attributes::get( $name );
		if ( ! $attr ) {
			throw new Refusal( __( 'Unknown attribute.', 'nexus-bulk-edit' ) );
		}

		if ( 'variation' === $col['attr'] ) {
			$attributes          = $product->get_attributes();
			$attributes[ $name ] = $attr['taxonomy'] ? sanitize_title( $this->text( $value ) ) : sanitize_text_field( $this->text( $value ) );
			$product->set_attributes( $attributes );
			return;
		}
		if ( 'default' === $col['attr'] ) {
			$defaults = $product->get_default_attributes();
			$default  = $attr['taxonomy'] ? sanitize_title( $this->text( $value ) ) : sanitize_text_field( $this->text( $value ) );
			if ( '' === $default ) {
				unset( $defaults[ $name ] );
			} else {
				$defaults[ $name ] = $default;
			}
			$product->set_default_attributes( $defaults );
			return;
		}

		$attributes = $product->get_attributes();
		$existing   = $attributes[ $name ] ?? ( $attributes[ sanitize_title( $name ) ] ?? null );
		// WooCommerce only notices a change when the object is a new one, so edit a copy.
		$existing   = $existing instanceof \WC_Product_Attribute ? clone $existing : null;

		if ( 'visible' === $col['attr'] ) {
			if ( ! $existing instanceof \WC_Product_Attribute ) {
				throw new Refusal( __( 'This product does not have that attribute.', 'nexus-bulk-edit' ) );
			}
			$existing->set_visible( $this->bool( $value ) );
			$attributes[ isset( $attributes[ $name ] ) ? $name : sanitize_title( $name ) ] = $existing;
			$product->set_attributes( $attributes );
			return;
		}

		// The attribute's values.
		$values = array_slice( array_values( array_unique( array_filter( array_map( static fn( $v ) => is_scalar( $v ) ? trim( (string) $v ) : '', (array) $value ), 'strlen' ) ) ), 0, self::MAX_LIST );
		if ( ! $values ) {
			unset( $attributes[ $name ], $attributes[ sanitize_title( $name ) ] );
			$product->set_attributes( $attributes );
			return;
		}

		if ( $attr['taxonomy'] ) {
			$option_ids = array();
			foreach ( $values as $slug ) {
				$term = get_term_by( 'slug', sanitize_title( $slug ), $name );
				if ( ! $term ) {
					throw new Refusal( __( 'Unknown attribute value.', 'nexus-bulk-edit' ) );
				}
				$option_ids[ $term->slug ] = (int) $term->term_id;
			}
			$before  = $existing instanceof \WC_Product_Attribute ? array_map( 'intval', $existing->get_options() ) : array();
			$added   = array_keys( array_diff( $option_ids, $before ) );
			$options_to_set = array_values( $option_ids );
		} else {
			$values  = array_map( 'sanitize_text_field', $values );
			$before  = $existing instanceof \WC_Product_Attribute ? $existing->get_options() : array();
			$added   = array_values( array_diff( $values, $before ) );
			if ( $added ) {
				// Only a new value of a custom attribute changes the list of choices.
				$this->attributes_changed = true;
			}
			$options_to_set = $values;
		}
		foreach ( $added as $added_value ) {
			$new_values[] = $name . '=' . $added_value;
		}

		if ( ! $existing instanceof \WC_Product_Attribute ) {
			$existing = new \WC_Product_Attribute();
			$existing->set_id( $attr['taxonomy'] ? wc_attribute_taxonomy_id_by_name( $name ) : 0 );
			$existing->set_name( $attr['taxonomy'] ? $name : $attr['label'] );
			$existing->set_visible( true );
			$existing->set_variation( ! empty( $options['auto_create'] ) );
			$existing->set_position( count( $attributes ) );
		}
		$existing->set_options( $options_to_set );
		$attributes[ $attr['taxonomy'] ? $name : sanitize_title( $name ) ] = $existing;
		$product->set_attributes( $attributes );
	}
}
