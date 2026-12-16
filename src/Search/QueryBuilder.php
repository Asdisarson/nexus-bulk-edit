<?php
namespace NexusBulkEdit\Search;

use InvalidArgumentException;
use NexusBulkEdit\Columns\Attributes;
use NexusBulkEdit\Columns\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a filter tree into two ID-only queries (products, variations) and an
 * ordered row list. Each rule adds only the subquery it needs; nothing is
 * joined for columns the filter does not mention.
 *
 * Filter tree:
 *   group: { "type": "group", "join": "and"|"or", "items": [ rule|group, ... ] }
 *   rule:  { "type": "rule", "field": <column key>, "op": <operator>, "value": ..., "value2": ..., "values": [...] }
 */
final class QueryBuilder {

	public const OPERATORS = array(
		'string'  => array( 'contains', 'not_contains', 'is', 'is_not', 'begins', 'ends', 'empty', 'not_empty' ),
		'numeric' => array( 'is', 'is_not', 'gt', 'lt', 'between', 'empty', 'not_empty' ),
		'select'  => array( 'any', 'none', 'empty', 'not_empty' ),
		'multi'   => array( 'any', 'none', 'all', 'empty', 'not_empty' ),
		'boolean' => array( 'checked', 'unchecked' ),
		'image'   => array( 'set', 'not_set' ),
	);

	/** Columns that describe the product as a whole: a variation row never matches them. */
	private const PARENT_ONLY = array( 'type', 'tax_status', 'visibility' );

	private const MAX_DEPTH  = 10;
	private const MAX_RULES  = 100;
	private const MAX_VALUES = 500;
	private const MAX_LENGTH = 500; // characters in one typed filter value

	private int $rules = 0;

	private \wpdb $db;

	public function __construct() {
		global $wpdb;
		$this->db = $wpdb;
	}

	public static function kind( array $col ): ?string {
		return match ( $col['type'] ) {
			'text', 'textarea'   => 'string',
			'number', 'currency' => 'numeric',
			'select'             => 'select',
			'multiselect'        => 'multi',
			'checkbox'           => 'boolean',
			'image'              => 'image',
			default              => null,
		};
	}

	/**
	 * @param array $request { filter: group, sort: {field, dir}|{preset}, show_all_variations: bool }
	 * @return array{ids:int[],parents:int[],products:int,variations:int}
	 */
	public function search( array $request ): array {
		$filter   = isset( $request['filter'] ) && is_array( $request['filter'] ) ? $request['filter'] : array( 'type' => 'group', 'join' => 'and', 'items' => array() );
		$show_all = ! empty( $request['show_all_variations'] );
		$sort     = $this->sort_spec( $request['sort'] ?? array() );

		$this->rules       = 0;
		self::check_shape( $filter );

		$products   = $this->products( $this->group_sql( $filter, false, 0 ), $sort );
		$variations = $this->variations( $this->group_sql( $filter, true, 0 ), $sort );

		// A product is shown when it matches itself or any of its variations does.
		$missing = array();
		foreach ( $variations as $v ) {
			if ( ! isset( $products[ $v['parent'] ] ) ) {
				$missing[ $v['parent'] ] = true;
			}
		}
		if ( $missing ) {
			foreach ( array_chunk( array_keys( $missing ), 2000 ) as $chunk ) {
				$products += $this->products( 'r.ID IN (' . implode( ',', array_map( 'intval', $chunk ) ) . ')', $sort );
			}
		}
		if ( $show_all && $products ) {
			$variations = array();
			foreach ( array_chunk( array_keys( $products ), 2000 ) as $chunk ) {
				$variations += $this->variations( 'r.post_parent IN (' . implode( ',', array_map( 'intval', $chunk ) ) . ')', $sort );
			}
		}

		$children = array();
		foreach ( $variations as $id => $v ) {
			if ( $v['listed'] && isset( $products[ $v['parent'] ] ) ) {
				$children[ $v['parent'] ][ $id ] = $v;
			}
		}

		$order = $this->order_products( $products, $children, $sort );

		$ids     = array();
		$parents = array();
		$count   = 0;
		foreach ( $order as $pid ) {
			$ids[]     = $pid;
			$parents[] = 0;
			if ( isset( $children[ $pid ] ) ) {
				$kids = $children[ $pid ];
				uasort( $kids, static fn( $a, $b ) => array( $a['mo'], $a['id'] ) <=> array( $b['mo'], $b['id'] ) );
				foreach ( $kids as $vid => $unused ) {
					$ids[]     = $vid;
					$parents[] = $pid;
					++$count;
				}
			}
		}

		return array(
			'ids'        => $ids,
			'parents'    => $parents,
			'products'   => count( $order ),
			'variations' => $count,
		);
	}

	/* ---------- queries ---------- */

	private function status_guard( string $alias ): string {
		// Trashed products are listed, as in the old editor; a Status filter narrows them out.
		return "{$alias}.post_status <> 'auto-draft'";
	}

	/** @return array<int,array{id:int,sv:?string}> */
	private function products( string $where, array $sort ): array {
		$sv   = $this->sort_sql( $sort, false );
		$rows = $this->db->get_results(
			"SELECT r.ID AS id, {$sv} AS sv FROM {$this->db->posts} r
			 WHERE r.post_type = 'product' AND {$this->status_guard( 'r' )} AND ( {$where} )",
			ARRAY_A
		);
		$this->fail_on_error();
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['id'] ] = array( 'id' => (int) $row['id'], 'sv' => $row['sv'] );
		}
		return $out;
	}

	/**
	 * Variations matching the condition. `listed` is false for a variation whose
	 * parent is not a variable product (left over after a type change): such a
	 * variation is never shown, but a match still brings its parent into the list,
	 * as it did in the old editor.
	 *
	 * @return array<int,array{id:int,parent:int,mo:int,sv:?string,listed:bool}>
	 */
	private function variations( string $where, array $sort ): array {
		$in  = $this->quote_list( Registry::variable_types() );
		$sv  = $this->sort_sql( $sort, true );
		$sql = "SELECT r.ID AS id, r.post_parent AS parent, r.menu_order AS mo, {$sv} AS sv,
			   EXISTS (
			     SELECT 1 FROM {$this->db->term_relationships} ptr
			     JOIN {$this->db->term_taxonomy} ptt ON ptt.term_taxonomy_id = ptr.term_taxonomy_id AND ptt.taxonomy = 'product_type'
			     JOIN {$this->db->terms} pt ON pt.term_id = ptt.term_id
			     WHERE ptr.object_id = par.ID AND pt.slug IN ( {$in} ) ) AS listed
			 FROM {$this->db->posts} r
			 JOIN {$this->db->posts} par ON par.ID = r.post_parent AND par.post_type = 'product' AND {$this->status_guard( 'par' )}
			 WHERE r.post_type = 'product_variation' AND r.post_status <> 'auto-draft'
			   AND ( {$where} )";
		$rows = $this->db->get_results( $sql, ARRAY_A );
		$this->fail_on_error();
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['id'] ] = array(
				'id'     => (int) $row['id'],
				'parent' => (int) $row['parent'],
				'mo'     => (int) $row['mo'],
				'sv'     => $row['sv'],
				'listed' => (bool) $row['listed'],
			);
		}
		return $out;
	}

	private function fail_on_error(): void {
		if ( $this->db->last_error ) {
			throw new \RuntimeException( 'Search query failed: ' . $this->db->last_error );
		}
	}

	/* ---------- ordering ---------- */

	private function sort_spec( $sort ): array {
		$sort   = is_array( $sort ) ? $sort : array();
		$preset = (string) ( $sort['preset'] ?? '' );
		if ( in_array( $preset, array( 'popularity', 'newest', 'oldest' ), true ) ) {
			return array( 'preset' => $preset, 'desc' => 'oldest' !== $preset, 'numeric' => 'popularity' === $preset, 'raw' => true );
		}
		$col = Registry::get( (string) ( $sort['field'] ?? 'name' ) );
		if ( ! $col || ! $col['sortable'] || 'special' === $col['src'] ) {
			$col = Registry::get( 'name' );
		}
		return array(
			'col'     => $col,
			'desc'    => 'desc' === strtolower( (string) ( $sort['dir'] ?? 'asc' ) ),
			'numeric' => in_array( $col['type'], array( 'number', 'currency' ), true ),
			// Dates and codes sort correctly byte by byte and need no language rules.
			'raw'     => in_array( $col['type'], array( 'date', 'datetime', 'select', 'checkbox' ), true ),
		);
	}

	private function sort_sql( array $sort, bool $variation ): string {
		if ( isset( $sort['preset'] ) ) {
			$subject = $variation ? 'par' : 'r';
			return 'popularity' === $sort['preset'] ? $this->meta_sql( $subject, 'total_sales' ) : "{$subject}.post_date";
		}
		$sql = $this->value_sql( $sort['col'], $variation );
		// Long text is ordered by its start; fetching whole descriptions for every row would be megabytes.
		return 'textarea' === $sort['col']['type'] ? "LEFT( {$sql}, 191 )" : $sql;
	}

	/**
	 * Orders the product groups. A group sorts by its product's own value; a
	 * variable product with no value of its own (prices) sorts by the best value
	 * among its shown variations.
	 *
	 * @return int[] product IDs in display order
	 */
	private function order_products( array $products, array $children, array $sort ): array {
		$desc    = $sort['desc'];
		$numeric = $sort['numeric'];
		$keys    = array();
		foreach ( $products as $pid => $p ) {
			$value = $p['sv'];
			if ( ( null === $value || '' === $value ) && isset( $children[ $pid ] ) ) {
				// In the order the variations are listed, so a text sort does not depend on how the database returned them.
				$kids = $children[ $pid ];
				uasort( $kids, static fn( $a, $b ) => array( $a['mo'], $a['id'] ) <=> array( $b['mo'], $b['id'] ) );
				foreach ( $kids as $v ) {
					if ( null === $v['sv'] || '' === $v['sv'] ) {
						continue;
					}
					if ( null === $value || '' === $value ) {
						$value = $v['sv'];
					} elseif ( $numeric ) {
						$value = $desc ? max( (float) $value, (float) $v['sv'] ) : min( (float) $value, (float) $v['sv'] );
					}
				}
			}
			$keys[ $pid ] = $value;
		}

		// Rows with no value always go last; the rest are ordered on a precomputed key, which is
		// several times faster on tens of thousands of rows than comparing pair by pair.
		ksort( $keys ); // ties fall back to ID order, because the sorts below are stable
		$empty  = array();
		$filled = array();
		$plain  = $numeric || ! empty( $sort['raw'] ) || ! class_exists( '\Collator' );
		$collator = $plain ? null : new \Collator( get_locale() );
		foreach ( $keys as $pid => $value ) {
			if ( null === $value || '' === $value ) {
				$empty[] = $pid;
			} elseif ( $numeric ) {
				$filled[ $pid ] = (float) $value;
			} else {
				$filled[ $pid ] = $collator ? (string) $collator->getSortKey( (string) $value ) : (string) $value;
			}
		}
		$flag = $numeric ? SORT_NUMERIC : SORT_STRING;
		if ( $desc ) {
			arsort( $filled, $flag );
		} else {
			asort( $filled, $flag );
		}
		return array_merge( array_keys( $filled ), $empty );
	}

	/* ---------- conditions ---------- */

	/**
	 * Refuses a filter that is nested too deeply, has too many rules or carries an over-long value.
	 * Looks at the shape only, so it also fits a saved filter whose rules are not finished yet.
	 *
	 * @throws InvalidArgumentException
	 */
	public static function check_shape( array $group, int $depth = 0, int &$rules = 0 ): void {
		if ( $depth > self::MAX_DEPTH ) {
			throw new InvalidArgumentException( 'Filter groups are nested too deeply.' );
		}
		foreach ( (array) ( $group['items'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) ) {
				throw new InvalidArgumentException( 'Malformed filter.' );
			}
			if ( 'group' === ( $item['type'] ?? '' ) ) {
				self::check_shape( $item, $depth + 1, $rules );
				continue;
			}
			if ( ++$rules > self::MAX_RULES ) {
				throw new InvalidArgumentException( 'Too many filter rules.' );
			}
			foreach ( array_merge( array( $item['value'] ?? '', $item['value2'] ?? '' ), array_slice( (array) ( $item['values'] ?? array() ), 0, self::MAX_VALUES ) ) as $typed ) {
				if ( is_scalar( $typed ) && mb_strlen( (string) $typed ) > self::MAX_LENGTH ) {
					throw new InvalidArgumentException( 'A filter value is too long.' );
				}
			}
		}
	}

	private function group_sql( array $group, bool $variation, int $depth ): string {
		if ( $depth > self::MAX_DEPTH ) {
			throw new InvalidArgumentException( 'Filter groups are nested too deeply.' );
		}
		$join  = 'or' === strtolower( (string) ( $group['join'] ?? 'and' ) ) ? ' OR ' : ' AND ';
		$parts = array();
		foreach ( (array) ( $group['items'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) ) {
				throw new InvalidArgumentException( 'Malformed filter.' );
			}
			if ( 'group' === ( $item['type'] ?? '' ) ) {
				$parts[] = '( ' . $this->group_sql( $item, $variation, $depth + 1 ) . ' )';
			} else {
				$parts[] = '( ' . $this->rule_sql( $item, $variation ) . ' )';
			}
		}
		return $parts ? implode( $join, $parts ) : '1=1';
	}

	private function rule_sql( array $rule, bool $variation ): string {
		if ( ++$this->rules > self::MAX_RULES * 2 ) { // each rule is built twice: product rows and variation rows
			throw new InvalidArgumentException( 'Too many filter rules.' );
		}
		$key = (string) ( $rule['field'] ?? '' );
		$col = Registry::get( $key );
		if ( ! $col || ! $col['filterable'] ) {
			throw new InvalidArgumentException( sprintf( 'Unknown filter field "%s".', $key ) );
		}
		$kind = self::kind( $col );
		$op   = (string) ( $rule['op'] ?? '' );
		if ( ! $kind || ! in_array( $op, self::OPERATORS[ $kind ], true ) ) {
			throw new InvalidArgumentException( sprintf( 'Operator "%s" is not valid for "%s".', $op, $key ) );
		}

		if ( $variation && in_array( $key, self::PARENT_ONLY, true ) ) {
			return '1=0';
		}
		if ( ! $variation && 'variation' === $col['scope'] ) {
			return '1=0';
		}

		$value  = is_scalar( $rule['value'] ?? '' ) ? (string) ( $rule['value'] ?? '' ) : '';
		$value2 = is_scalar( $rule['value2'] ?? '' ) ? (string) ( $rule['value2'] ?? '' ) : '';
		$values = array_values( array_filter( (array) ( $rule['values'] ?? array() ), 'is_scalar' ) );
		$values = array_slice( array_map( 'strval', $values ), 0, self::MAX_VALUES );

		if ( 'type' === $key ) {
			return $this->select_sql( "COALESCE( " . $this->type_sql( 'r' ) . ", 'simple' )", $op, $values );
		}
		if ( 'visibility' === $key ) {
			return $this->visibility_sql( $op, $values );
		}
		if ( 'featured' === $key ) {
			$exists = $this->term_exists_sql( $variation ? 'par' : 'r', 'product_visibility', 'slug', array( 'featured' ) );
			return 'checked' === $op ? $exists : "NOT {$exists}";
		}
		if ( isset( $col['attr'] ) && 'values' === $col['attr'] ) {
			return $this->attribute_sql( $col['ref'], $op, $values, $variation );
		}
		if ( 'tax' === $col['src'] ) {
			$alias = ( $variation && 'both' !== $col['scope'] ) ? 'par' : 'r';
			return $this->taxonomy_sql( $alias, $col['ref'], 'term_id', $op, $values );
		}

		$expr = $this->value_sql( $col, $variation );
		switch ( $kind ) {
			case 'string':
				return $this->string_sql( $expr, $op, $value );
			case 'numeric':
				$sql = $this->numeric_sql( $expr, $op, $value, $value2 );
				if ( 'empty' === $op && ! $variation && in_array( $key, array( 'regular_price', 'sale_price' ), true ) ) {
					// A variable product has no price of its own; "is empty" should not list every one of them.
					$sql = "( {$sql} ) AND NOT EXISTS ( SELECT 1 FROM {$this->db->posts} kid WHERE kid.post_parent = r.ID AND kid.post_type = 'product_variation' )";
				}
				return $sql;
			case 'select':
				return $this->select_sql( $expr, $op, $values );
			case 'boolean':
				$on = "LOWER(TRIM(COALESCE({$expr},''))) IN ('yes','true','1')";
				return 'checked' === $op ? $on : "NOT ( {$on} )";
			case 'image':
				$placeholder = (int) get_option( 'woocommerce_placeholder_image', 0 );
				// "0" counts as set, as it did in the old editor, so saved image filters give the same rows.
				$set         = "COALESCE(TRIM({$expr}),'') NOT IN (''" . ( $placeholder ? ",'{$placeholder}'" : '' ) . ')';
				return 'set' === $op ? $set : "NOT ( {$set} )";
		}
		throw new InvalidArgumentException( sprintf( 'Field "%s" cannot be filtered.', $key ) );
	}

	/** SQL for a column's stored value on the row (or on its parent, for product-level columns). */
	private function value_sql( array $col, bool $variation ): string {
		$alias = ( $variation && in_array( $col['scope'], array( 'parent' ), true ) ) ? 'par' : 'r';
		if ( 'post' === $col['src'] ) {
			$field = $col['ref'];
			if ( ! in_array( $field, array( 'ID', 'post_title', 'post_content', 'post_excerpt', 'post_name', 'post_status', 'post_date', 'post_modified', 'menu_order', 'comment_status' ), true ) ) {
				throw new InvalidArgumentException( 'Unknown post field.' );
			}
			return "{$alias}.{$field}";
		}
		if ( 'meta' === $col['src'] ) {
			return $this->meta_sql( $alias, $col['ref'] );
		}
		throw new InvalidArgumentException( sprintf( 'Field "%s" has no stored value to compare.', $col['key'] ) );
	}

	private function meta_sql( string $alias, string $meta_key ): string {
		return $this->db->prepare(
			"( SELECT m.meta_value FROM {$this->db->postmeta} m WHERE m.post_id = {$alias}.ID AND m.meta_key = %s LIMIT 1 )",
			$meta_key
		);
	}

	private function type_sql( string $alias ): string {
		return "( SELECT tt_t.slug FROM {$this->db->term_relationships} tt_r
			JOIN {$this->db->term_taxonomy} tt_x ON tt_x.term_taxonomy_id = tt_r.term_taxonomy_id AND tt_x.taxonomy = 'product_type'
			JOIN {$this->db->terms} tt_t ON tt_t.term_id = tt_x.term_id
			WHERE tt_r.object_id = {$alias}.ID LIMIT 1 )";
	}

	private function like( string $value ): string {
		// "%" stays a wildcard the user may type, as in the old editor; "_" and "\" are literal.
		return str_replace( array( '\\', '_' ), array( '\\\\', '\\_' ), $value );
	}

	private function string_sql( string $expr, string $op, string $value ): string {
		$e = "COALESCE({$expr},'')";
		switch ( $op ) {
			case 'contains':
				return $this->db->prepare( "{$e} LIKE %s", '%' . $this->like( $value ) . '%' );
			case 'not_contains':
				return $this->db->prepare( "{$e} NOT LIKE %s", '%' . $this->like( $value ) . '%' );
			case 'is':
				return $this->db->prepare( "{$e} LIKE %s", $this->like( $value ) );
			case 'is_not':
				return $this->db->prepare( "{$e} NOT LIKE %s", $this->like( $value ) );
			case 'begins':
				return $this->db->prepare( "{$e} LIKE %s", $this->like( $value ) . '%' );
			case 'ends':
				return $this->db->prepare( "{$e} LIKE %s", '%' . $this->like( $value ) );
			case 'empty':
				return "TRIM({$e}) = ''";
			default:
				return "TRIM({$e}) <> ''";
		}
	}

	private function number( string $value ): float {
		$value = str_replace( array( ' ', ',' ), array( '', '.' ), trim( $value ) );
		if ( ! is_numeric( $value ) || ! is_finite( (float) $value ) ) {
			throw new InvalidArgumentException( 'A number is required for this filter.' );
		}
		return (float) $value;
	}

	private function numeric_sql( string $expr, string $op, string $value, string $value2 ): string {
		$has = "COALESCE(TRIM({$expr}),'') <> ''";
		$num = "CAST({$expr} AS DECIMAL(24,6))";
		switch ( $op ) {
			case 'empty':
				return "NOT ( {$has} )";
			case 'not_empty':
				return $has;
			case 'is':
				return $this->db->prepare( "{$has} AND {$num} = %f", $this->number( $value ) );
			case 'is_not':
				return $this->db->prepare( "NOT ( {$has} AND {$num} = %f )", $this->number( $value ) );
			case 'gt':
				return $this->db->prepare( "{$has} AND {$num} > %f", $this->number( $value ) );
			case 'lt':
				return $this->db->prepare( "{$has} AND {$num} < %f", $this->number( $value ) );
			default:
				$a = $this->number( $value );
				$b = $this->number( $value2 );
				return $this->db->prepare( "{$has} AND {$num} BETWEEN %f AND %f", min( $a, $b ), max( $a, $b ) );
		}
	}

	private function quote_list( array $values ): string {
		return implode( ',', array_map( fn( $v ) => $this->db->prepare( '%s', (string) $v ), $values ) );
	}

	private function select_sql( string $expr, string $op, array $values ): string {
		$e = "COALESCE({$expr},'')";
		if ( 'empty' === $op ) {
			return "{$e} = ''";
		}
		if ( 'not_empty' === $op ) {
			return "{$e} <> ''";
		}
		if ( ! $values ) {
			return 'any' === $op ? '1=0' : '1=1';
		}
		$in = "{$e} IN ( " . $this->quote_list( $values ) . ' )';
		return 'any' === $op ? $in : "NOT ( {$in} )";
	}

	private function term_exists_sql( string $alias, string $taxonomy, string $field, array $values ): string {
		$match = '';
		if ( $values ) {
			$match = 'term_id' === $field
				? ' AND x.term_id IN ( ' . implode( ',', array_map( 'intval', $values ) ) . ' )'
				: ' AND t.slug IN ( ' . $this->quote_list( $values ) . ' )';
		}
		return $this->db->prepare(
			"EXISTS ( SELECT 1 FROM {$this->db->term_relationships} tr
				JOIN {$this->db->term_taxonomy} x ON x.term_taxonomy_id = tr.term_taxonomy_id AND x.taxonomy = %s
				JOIN {$this->db->terms} t ON t.term_id = x.term_id
				WHERE tr.object_id = {$alias}.ID{$match} )",
			$taxonomy
		);
	}

	private function taxonomy_sql( string $alias, string $taxonomy, string $field, string $op, array $values ): string {
		if ( 'empty' === $op ) {
			return 'NOT ' . $this->term_exists_sql( $alias, $taxonomy, $field, array() );
		}
		if ( 'not_empty' === $op ) {
			return $this->term_exists_sql( $alias, $taxonomy, $field, array() );
		}
		$values = array_values( array_unique( $values ) );
		if ( 'term_id' === $field ) {
			// The choice "0" means "has no term here" (No shipping class).
			$wants_none = in_array( '0', $values, true );
			$values     = array_values( array_filter( array_map( 'intval', array_filter( $values, 'is_numeric' ) ) ) );
			if ( $wants_none && 'all' !== $op ) {
				$none = 'NOT ' . $this->term_exists_sql( $alias, $taxonomy, $field, array() );
				$any  = $values ? "( {$none} OR " . $this->term_exists_sql( $alias, $taxonomy, $field, $values ) . ' )' : $none;
				return 'any' === $op ? $any : "NOT ( {$any} )";
			}
		}
		if ( ! $values ) {
			return 'none' === $op ? '1=1' : '1=0';
		}
		if ( 'any' === $op ) {
			return $this->term_exists_sql( $alias, $taxonomy, $field, $values );
		}
		if ( 'none' === $op ) {
			return 'NOT ' . $this->term_exists_sql( $alias, $taxonomy, $field, $values );
		}
		$match = 'term_id' === $field
			? 'x.term_id IN ( ' . implode( ',', $values ) . ' )'
			: 't.slug IN ( ' . $this->quote_list( $values ) . ' )';
		return $this->db->prepare(
			"( SELECT COUNT(DISTINCT x.term_id) FROM {$this->db->term_relationships} tr
				JOIN {$this->db->term_taxonomy} x ON x.term_taxonomy_id = tr.term_taxonomy_id AND x.taxonomy = %s
				JOIN {$this->db->terms} t ON t.term_id = x.term_id
				WHERE tr.object_id = {$alias}.ID AND {$match} ) = %d",
			$taxonomy,
			count( $values )
		);
	}

	private function visibility_sql( string $op, array $values ): string {
		if ( in_array( $op, array( 'empty', 'not_empty' ), true ) ) {
			return 'empty' === $op ? '1=0' : '1=1';
		}
		$no_catalog = $this->term_exists_sql( 'r', 'product_visibility', 'slug', array( 'exclude-from-catalog' ) );
		$no_search  = $this->term_exists_sql( 'r', 'product_visibility', 'slug', array( 'exclude-from-search' ) );
		$map        = array(
			'visible' => "( NOT {$no_catalog} AND NOT {$no_search} )",
			'catalog' => "( NOT {$no_catalog} AND {$no_search} )",
			'search'  => "( {$no_catalog} AND NOT {$no_search} )",
			'hidden'  => "( {$no_catalog} AND {$no_search} )",
		);
		$parts      = array();
		foreach ( $values as $value ) {
			if ( isset( $map[ $value ] ) ) {
				$parts[] = $map[ $value ];
			}
		}
		if ( ! $parts ) {
			return 'any' === $op ? '1=0' : '1=1';
		}
		$sql = '( ' . implode( ' OR ', $parts ) . ' )';
		return 'any' === $op ? $sql : "NOT {$sql}";
	}

	/**
	 * Attribute values. A product row is matched on the product's own attribute
	 * values; a variation row on the value that variation was built from.
	 */
	private function attribute_sql( string $name, string $op, array $values, bool $variation ): string {
		$attr = Attributes::get( $name );
		if ( ! $attr ) {
			throw new InvalidArgumentException( 'Unknown attribute.' );
		}
		if ( $variation ) {
			$expr = $this->meta_sql( 'r', 'attribute_' . $name );
			if ( 'all' === $op ) {
				return 1 === count( $values ) ? $this->select_sql( $expr, 'any', $values ) : '1=0';
			}
			return $this->select_sql( $expr, $op, $values );
		}
		if ( $attr['taxonomy'] ) {
			return $this->taxonomy_sql( 'r', $name, 'slug', $op, $values );
		}

		// Custom attributes live inside serialized meta, so matching happens in PHP.
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT post_id, meta_value FROM {$this->db->postmeta} WHERE meta_key = '_product_attributes' AND meta_value LIKE %s",
				'%' . $this->db->esc_like( '"' . $name . '"' ) . '%'
			)
		);
		$having = array();
		$match  = array();
		foreach ( (array) $rows as $row ) {
			$attrs = maybe_unserialize( $row->meta_value );
			if ( ! is_array( $attrs ) || empty( $attrs[ $name ] ) || ! empty( $attrs[ $name ]['is_taxonomy'] ) ) {
				continue;
			}
			$own = Attributes::split( (string) ( $attrs[ $name ]['value'] ?? '' ) );
			if ( ! $own ) {
				continue;
			}
			$having[] = (int) $row->post_id;
			$hits     = count( array_intersect( $values, $own ) );
			if ( ( 'all' === $op && $values && count( array_unique( $values ) ) === $hits ) || ( 'all' !== $op && $hits > 0 ) ) {
				$match[] = (int) $row->post_id;
			}
		}
		$list = static fn( array $ids ) => $ids ? 'r.ID IN ( ' . implode( ',', $ids ) . ' )' : '1=0';
		switch ( $op ) {
			case 'empty':
				return 'NOT ( ' . $list( $having ) . ' )';
			case 'not_empty':
				return $list( $having );
			case 'none':
				return 'NOT ( ' . $list( $match ) . ' )';
			default:
				return $list( $match );
		}
	}
}
