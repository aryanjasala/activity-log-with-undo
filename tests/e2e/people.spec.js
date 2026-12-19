const { test, expect, wp, wpEval } = require( './utils' );

const PAGE = '/wp-admin/tools.php?page=activity-log-with-undo';
const PEOPLE = `${ PAGE }&tab=people`;

const reset = () => {
	wpEval( 'AryanX\\Axle\\ActivityLogWithUndo\\Plugin::instance()->store()->truncate();' );
	wp( 'transient', 'delete', '--all' );
};
// A change made as the first user, the way a signed-in person would.
const asAdmin = ( code ) => wpEval( `wp_set_current_user( 1 ); ${ code }` );

test.describe( 'What did they change', () => {
	test.beforeEach( () => {
		reset();
		wpEval( "update_option( 'posts_per_page', 10 );" );
		reset();
	} );

	test.afterAll( () => {
		reset();
	} );

	test( 'lists one person\'s changes in words and links to the CSV and the roll back preview', async ( { page } ) => {
		asAdmin( "update_option( 'posts_per_page', 7 );" );

		await page.goto( `${ PEOPLE }&pe_user=1&pe_from=2020-01-01` );
		const rows = page.locator( 'table.alu-people tbody tr' );
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toContainText( 'Changed Blog pages show at most' );
		await expect( page.getByRole( 'link', { name: 'Download CSV' } ) ).toHaveAttribute( 'href', /action=activity_log_with_undo_report_csv/ );

		await page.getByRole( 'link', { name: 'Preview rolling back these changes' } ).click();
		await expect( page.locator( 'table.alu-plan tbody tr' ) ).toHaveCount( 1 );
		// Nothing was undone by looking.
		expect( wp( 'option', 'get', 'posts_per_page' ) ).toBe( '7' );
	} );

	test( 'the list command prints the same lines', () => {
		asAdmin( "update_option( 'posts_per_page', 7 );" );
		const out = wp( 'activity-log-with-undo', 'report', '--by=1', '--format=json' );
		expect( JSON.parse( out )[ 0 ].change ).toContain( 'Blog pages show at most' );
	} );
} );
