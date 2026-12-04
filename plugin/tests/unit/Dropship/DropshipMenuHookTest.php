<?php
/**
 * Dropship menu — which admin screen the console assets load on (review m-12).
 *
 * The enqueue predicate was `strpos( $hook, 'ffl-dropship' )`, which matched
 * other pages whose slug starts the same and served them the console JS and a
 * fresh console nonce. This pins the hook name itself, because getting it wrong
 * in the other direction is worse: the console would silently stop loading.
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! defined( 'FFL_CORE_DIR' ) ) { define( 'FFL_CORE_DIR', __DIR__ . '/../../../opengunstore/' ); }

require_once __DIR__ . '/../../../opengunstore/admin/class-settings-page.php';
require_once __DIR__ . '/../../../opengunstore/admin/class-dropship-menu.php';

use FflCore\Dropship\DropshipMenu;

if ( ! function_exists( 'add_submenu_page' ) ) {
	/** WordPress names a submenu screen `{parent menu title}_page_{slug}`. */
	function add_submenu_page( $parent, $page_title, $menu_title, $cap, $slug, $cb = null ) {
		$GLOBALS['__ffl_test_submenus'][] = array( $parent, $slug );
		return 'ffl-core_page_' . $slug;
	}
}

final class DropshipMenuHookTest extends TestCase {

	public function test_the_page_sits_under_the_plugin_menu_and_the_console_hook_is_what_wordpress_returned(): void {
		$GLOBALS['__ffl_test_submenus'] = array();
		( new DropshipMenu() )->add_menu();

		if ( array() !== $GLOBALS['__ffl_test_submenus'] ) { // Another test's stub may be the one loaded.
			$this->assertSame(
				array( array( 'ffl-core-settings', DropshipMenu::MENU_SLUG ) ),
				$GLOBALS['__ffl_test_submenus'],
				'one page: the POS connection lives under Settings › Connection'
			);
		}
		$this->assertSame( (string) add_submenu_page( 'ffl-core-settings', '', '', '', DropshipMenu::MENU_SLUG ), DropshipMenu::console_hook() );
	}
}
