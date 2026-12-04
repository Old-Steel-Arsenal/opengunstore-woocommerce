<?php
/**
 * Unit tests for fcpf_term_tree_items(): the CATEGORY axis as an indented
 * tree, scoped to the current category's subtree on a product_cat archive.
 *
 * Fixture mirrors the osa-api tree shape (three levels) in get_terms() order
 * (menu_order), with front-end counts that already include descendants.
 */
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../../../opengunstore/includes/filter/helpers.php';

final class TermTreeItemsTest extends TestCase {

	private function t( int $id, int $parent, string $slug, int $count ): object {
		$o          = new stdClass();
		$o->term_id = $id;
		$o->parent  = $parent;
		$o->slug    = $slug;
		$o->name    = ucwords( str_replace( '-', ' ', $slug ) );
		$o->count   = $count;
		return $o;
	}

	/** Parts › Muzzle Devices › Flash Hiders / Compensators; Parts › Triggers; Accessories; Firearms › Pistols. */
	private function terms(): array {
		return [
			$this->t( 1, 0, 'firearms', 4 ),
			$this->t( 2, 0, 'parts', 7 ),
			$this->t( 3, 0, 'accessories', 2 ),
			$this->t( 4, 0, 'service', 0 ),
			$this->t( 10, 2, 'muzzle-devices', 5 ),
			$this->t( 11, 2, 'triggers', 2 ),
			$this->t( 12, 2, 'stocks', 0 ),
			$this->t( 20, 10, 'flash-hiders', 3 ),
			$this->t( 21, 10, 'compensators', 2 ),
			$this->t( 22, 10, 'brakes', 0 ),
			$this->t( 30, 1, 'pistols', 4 ),
		];
	}

	private function rows( array $items ): array {
		return array_map( static fn( $i ) => $i['value'] . ':' . $i['depth'], $items );
	}

	public function test_full_tree_nests_children_under_parents_in_order(): void {
		$this->assertSame(
			[ 'firearms:0', 'pistols:1', 'parts:0', 'muzzle-devices:1', 'flash-hiders:2', 'compensators:2', 'triggers:1', 'accessories:0' ],
			$this->rows( fcpf_term_tree_items( $this->terms() ) )
		);
	}

	public function test_category_archive_lists_only_its_subtree(): void {
		$this->assertSame(
			[ 'muzzle-devices:0', 'flash-hiders:1', 'compensators:1', 'triggers:0' ],
			$this->rows( fcpf_term_tree_items( $this->terms(), 2 ) )
		);
	}

	public function test_mid_level_archive_lists_its_children(): void {
		$this->assertSame( [ 'flash-hiders:0', 'compensators:0' ], $this->rows( fcpf_term_tree_items( $this->terms(), 10 ) ) );
	}

	public function test_leaf_archive_lists_nothing(): void {
		$this->assertSame( [], fcpf_term_tree_items( $this->terms(), 20 ) );
	}

	public function test_checked_value_outside_subtree_stays_listed_first(): void {
		$this->assertSame(
			[ 'pistols:0', 'muzzle-devices:0', 'flash-hiders:1', 'compensators:1', 'triggers:0' ],
			$this->rows( fcpf_term_tree_items( $this->terms(), 2, [ 'pistols' ] ) )
		);
	}

	public function test_checked_empty_term_stays_listed_in_place(): void {
		$this->assertSame(
			[ 'muzzle-devices:0', 'flash-hiders:1', 'compensators:1', 'brakes:1', 'triggers:0' ],
			$this->rows( fcpf_term_tree_items( $this->terms(), 2, [ 'brakes' ] ) )
		);
	}

	public function test_item_shape_matches_flat_builder_plus_depth(): void {
		$items = fcpf_term_tree_items( $this->terms(), 10 );
		$this->assertSame( [ 'value' => 'flash-hiders', 'label' => 'Flash Hiders', 'count' => 3, 'depth' => 0 ], $items[0] );
	}

	public function test_orphan_whose_parent_is_missing_still_shows_in_full_view(): void {
		$terms   = $this->terms();
		$terms[] = $this->t( 99, 555, 'orphan', 1 );
		$this->assertContains( 'orphan:0', $this->rows( fcpf_term_tree_items( $terms ) ) );
	}

	public function test_non_array_yields_empty(): void {
		$this->assertSame( [], fcpf_term_tree_items( null ) );
	}
}
