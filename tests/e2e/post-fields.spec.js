const { test, expect, wp, wpEval } = require( './utils' );

const PAGE = '/wp-admin/tools.php?page=activity-log-with-undo';

const entries = () => JSON.parse( wp( 'activity-log-with-undo', 'list', '--format=json', '--event=post_meta_changed', '--fields=id,event,description,undoable,undone_by' ) );

test.describe( 'Custom fields', () => {
	let postId;

	test.beforeAll( () => {
		postId = wp( 'post', 'create', '--post_title=Lemon tart', '--post_status=publish', '--porcelain' ).trim();
	} );

	test.beforeEach( () => {
		wpEval( 'AryanX\\Axle\\ActivityLogWithUndo\\Plugin::instance()->store()->truncate();' );
		wpEval( `wp_set_current_user( 1 ); update_post_meta( ${ postId }, '_yoast_wpseo_title', 'Old title' );` );
		wpEval( 'AryanX\\Axle\\ActivityLogWithUndo\\Plugin::instance()->store()->truncate();' );
	} );

	test.afterAll( () => {
		wp( 'post', 'delete', postId, '--force' );
	} );

	test( 'an SEO title change is logged and Undo puts the old title back', async ( { page } ) => {
		wpEval( `wp_set_current_user( 1 ); update_post_meta( ${ postId }, '_yoast_wpseo_title', 'New title' ); update_post_meta( ${ postId }, '_edit_lock', '1:1' );` );

		// Edit locks and other noise stay out.
		expect( entries() ).toHaveLength( 1 );
		expect( entries()[ 0 ].description ).toContain( '_yoast_wpseo_title' );

		await page.goto( PAGE );
		await page.locator( `a.alu-undo[data-alu-entry="${ entries()[ 0 ].id }"]` ).click();
		await page.locator( '.alu-ask .axle-actions button' ).first().click();
		await expect( page.locator( '.alu-notice' ).first() ).toContainText( /Undid 1 change/ );

		expect( wp( 'post', 'meta', 'get', postId, '_yoast_wpseo_title' ).trim() ).toBe( 'Old title' );
	} );

	test( 'a key added on the settings screen is logged too', () => {
		wpEval( `$s = get_option( 'activity_log_with_undo_settings', array() ); $s['meta_keys'] = array( 'event_date' ); update_option( 'activity_log_with_undo_settings', $s );` );
		wpEval( `wp_set_current_user( 1 ); update_post_meta( ${ postId }, 'event_date', '2026-12-01' );` );

		expect( entries() ).toHaveLength( 1 );
		wpEval( "delete_option( 'activity_log_with_undo_settings' );" );
	} );
} );
