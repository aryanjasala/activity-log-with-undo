// WooCommerce prices: logged on quick edit, bulk edit and the REST API, and put back
// with the lookup table and the shop in step.
const { test, expect, wp, wpEval } = require( './utils' );

const FIXTURE = 'alu-e2e-fixture.php';

// The newest WooCommerce that runs on each WordPress the suite covers.
function wooVersion() {
	const [ major, minor ] = wp( 'core', 'version' ).split( '.' ).map( Number );
	if ( major > 7 || ( 7 === major && minor >= 1 ) ) {
		return '';
	}
	return major >= 7 || minor >= 9 ? '11.0.0' : '9.6.2';
}

let ids;

/** Stored prices and the lookup table row of each product. */
function snapshot( list ) {
	return JSON.parse(
		wpEval( `
			global $wpdb; wp_cache_flush(); $out = array();
			foreach ( array( ${ list.join( ',' ) } ) as $id ) {
				$meta = array();
				foreach ( array( '_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to', '_price' ) as $key ) {
					$meta[ $key ] = (string) get_post_meta( $id, $key, true );
				}
				$lookup = $wpdb->get_row( $wpdb->prepare( "SELECT min_price, max_price, onsale FROM {$wpdb->prefix}wc_product_meta_lookup WHERE product_id = %d", $id ), ARRAY_A );
				$out[ $id ] = array( 'meta' => $meta, 'lookup' => $lookup );
			}
			echo wp_json_encode( $out );
		` )
	);
}

/** Product names in the order the shop sorts them by price. */
async function shopByPrice( page, names ) {
	await page.goto( '/?post_type=product&orderby=price' );
	const text = await page.locator( 'body' ).innerText();
	return [ ...names ].sort( ( a, b ) => text.indexOf( a ) - text.indexOf( b ) );
}

/** Presses Undo on the newest row that names a product, and confirms. */
async function undoInLog( page, name ) {
	await page.goto( '/wp-admin/tools.php?page=activity-log-with-undo&alu_event=product_price_changed' );
	const row = page.locator( '#the-list tr', { hasText: name } ).first();
	await row.hover();
	await row.locator( 'a.alu-undo' ).click();
	await page.locator( '.alu-ask button.button-primary' ).click();
	await expect( page.locator( '.alu-notice.notice-success' ) ).toBeVisible();
}

test.describe( 'WooCommerce prices', () => {
	test.beforeAll( () => {
		test.setTimeout( 240_000 );
		const version = wooVersion();
		wp( 'plugin', 'install', 'woocommerce', '--activate', '--force', ...( version ? [ `--version=${ version }` ] : [] ) );
		wp( 'option', 'update', 'woocommerce_coming_soon', 'no' );
		wpEval( `wp_mkdir_p( WPMU_PLUGIN_DIR ); copy( WP_PLUGIN_DIR . '/activity-log-with-undo/tests/e2e/fixtures/${ FIXTURE }', WPMU_PLUGIN_DIR . '/${ FIXTURE }' );` );
	} );

	test.afterAll( () => {
		wpEval( `foreach ( get_posts( array( 'post_type' => array( 'product', 'product_variation' ), 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids' ) ) as $id ) { wp_delete_post( $id, true ); }` );
		wp( 'plugin', 'deactivate', 'woocommerce' );
		wpEval( "delete_option( 'alu_e2e_price_batch' );" );
		wpEval( `wp_delete_file( WPMU_PLUGIN_DIR . '/${ FIXTURE }' );` );
	} );

	test.beforeEach( () => {
		wpEval( "delete_option( 'alu_e2e_price_batch' );" );
		ids = JSON.parse(
			wpEval( `
				global $wpdb;
				foreach ( get_posts( array( 'post_type' => array( 'product', 'product_variation' ), 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids' ) ) as $id ) { wp_delete_post( $id, true ); }
				$ids = array();
				foreach ( array( 'Anchor' => '20.00', 'Bolt' => '9.99', 'Crate' => '1234.56', 'Drill' => '3', 'Easel' => '50.00' ) as $name => $price ) {
					$p = new WC_Product_Simple(); $p->set_name( $name ); $p->set_status( 'publish' ); $p->set_regular_price( $price );
					if ( 'Anchor' === $name ) { $p->set_sale_price( '15.50' ); $p->set_date_on_sale_from( '2026-01-01 00:00:00' ); $p->set_date_on_sale_to( '2036-12-31 23:59:59' ); }
					$ids[ strtolower( $name ) ] = $p->save();
				}
				$tee = new WC_Product_Variable(); $tee->set_name( 'Tee' ); $tee->set_status( 'publish' );
				$size = new WC_Product_Attribute(); $size->set_name( 'size' ); $size->set_options( array( 'S', 'L' ) ); $size->set_variation( true );
				$tee->set_attributes( array( $size ) ); $ids['tee'] = $tee->save();
				foreach ( array( 'S' => '10.00', 'L' => '12.00' ) as $option => $price ) {
					$v = new WC_Product_Variation(); $v->set_parent_id( $ids['tee'] ); $v->set_attributes( array( 'size' => $option ) ); $v->set_status( 'publish' ); $v->set_regular_price( $price );
					$ids[ 'tee' . strtolower( $option ) ] = $v->save();
				}
				WC_Product_Variable::sync( $ids['tee'] );
				$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}activity_log_with_undo" );
				wp_cache_flush();
				echo wp_json_encode( $ids );
			` )
		);
	} );

	test( 'a quick edit is logged with both prices and undone', async ( { page } ) => {
		const before = snapshot( [ ids.bolt ] );

		await page.goto( '/wp-admin/edit.php?post_type=product' );
		await page.locator( `#post-${ ids.bolt }` ).hover();
		await page.locator( `#post-${ ids.bolt } .editinline` ).click();
		const form = page.locator( `#edit-${ ids.bolt }` );
		await form.locator( 'input[name="_regular_price"]' ).fill( '14.99' );
		await form.locator( 'input[name="_sale_price"]' ).fill( '11.00' );
		await form.locator( 'button.save' ).click();
		await expect( page.locator( `#post-${ ids.bolt }` ) ).toContainText( '11.00' );

		expect( snapshot( [ ids.bolt ] )[ ids.bolt ].meta._price ).toBe( '11.00' );
		await page.goto( '/wp-admin/tools.php?page=activity-log-with-undo' );
		await expect( page.locator( '#the-list' ) ).toContainText( 'Bolt: price $9.99 to $14.99, sale price none to $11.00' );

		await undoInLog( page, 'Bolt' );
		expect( snapshot( [ ids.bolt ] ) ).toEqual( before );
	} );

	test( 'a bulk edit is one change, and a price changed since is left alone', async ( { page } ) => {
		const simple = [ ids.anchor, ids.bolt, ids.crate, ids.drill, ids.easel ];
		const names = [ 'Anchor', 'Bolt', 'Crate', 'Drill', 'Easel' ];
		const before = snapshot( simple );
		const order = await shopByPrice( page, names );

		await page.goto( '/wp-admin/edit.php?post_type=product' );
		for ( const id of simple ) {
			await page.locator( `#cb-select-${ id }` ).check();
		}
		await page.locator( '#bulk-action-selector-top' ).selectOption( 'edit' );
		await page.locator( '#doaction' ).click();
		const form = page.locator( '#bulk-edit' );
		await form.locator( 'select[name="change_regular_price"]' ).selectOption( '2' );
		await form.locator( 'input[name="_regular_price"]' ).fill( '100%' );
		await Promise.all( [ page.waitForURL( /edit\.php/ ), form.locator( '#bulk_edit' ).click() ] );
		expect( snapshot( simple )[ ids.crate ].meta._regular_price ).toBe( '2469.12' );

		wpEval( `$p = wc_get_product( ${ ids.drill } ); $p->set_regular_price( '7.77' ); $p->save();` );

		// Undo from a row of a product that did not change again.
		await undoInLog( page, 'Easel' );

		const after = snapshot( simple );
		expect( after[ ids.drill ].meta._regular_price ).toBe( '7.77' );
		for ( const id of [ ids.anchor, ids.bolt, ids.crate, ids.easel ] ) {
			expect( after[ id ] ).toEqual( before[ id ] );
		}
		await expect( page.locator( '.alu-notice.notice-warning' ) ).toContainText( '1 change was changed again since' );
		expect( await shopByPrice( page, [ 'Anchor', 'Bolt', 'Crate', 'Easel' ] ) ).toEqual( order.filter( ( name ) => 'Drill' !== name ) );
	} );

	test( 'many prices go back through the roll back preview, a batch at a time', async ( { page } ) => {
		wp( 'option', 'update', 'alu_e2e_price_batch', '2' );
		const list = [ ids.tees, ids.teel, ids.bolt, ids.crate, ids.easel ];
		const before = snapshot( [ ...list, ids.tee ] );

		wpEval( `
			foreach ( array( ${ list.join( ',' ) } ) as $id ) { $p = wc_get_product( $id ); $p->set_regular_price( '99.95' ); $p->save(); }
		` );
		// Saved by one command, so one change set: a roll back of it restores all five.
		await page.goto( '/wp-admin/tools.php?page=activity-log-with-undo' );
		await page.locator( '#the-list tr' ).first().hover();
		await page.locator( '#the-list a.alu-undo-set' ).first().click();
		await expect( page.locator( '.alu-stats' ) ).toContainText( '5' );
		await page.getByRole( 'button', { name: 'Roll back 5 changes' } ).click();
		await expect( page.locator( '.alu-notice.notice-success' ) ).toContainText( 'Rolled back 5 changes', { timeout: 30_000 } );

		expect( snapshot( [ ...list, ids.tee ] ) ).toEqual( before );
	} );

	test( 'a variation changed over the REST API is put back with its parent', async ( { page, rest } ) => {
		const before = snapshot( [ ids.tees, ids.tee ] );
		await page.goto( '/wp-admin/' );

		const update = await rest( 'PUT', `/wc/v3/products/${ ids.tee }/variations/${ ids.tees }`, { regular_price: '99.00', sale_price: '80.00' } );
		expect( update.status ).toBe( 200 );
		const entry = Number( wpEval( `global $wpdb; echo (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}activity_log_with_undo WHERE recorder = 'product_prices'" );` ) );
		expect( entry ).toBeGreaterThan( 0 );

		const undo = await rest( 'POST', `/activity-log-with-undo/v1/entries/${ entry }/undo`, {} );
		expect( undo.status ).toBe( 200 );
		expect( snapshot( [ ids.tees, ids.tee ] ) ).toEqual( before );

		await page.goto( wpEval( `echo get_permalink( ${ ids.tee } );` ) );
		await expect( page.locator( 'body' ) ).toContainText( '$10.00' );
		await expect( page.locator( 'body' ) ).not.toContainText( '$99.00' );
	} );
} );
