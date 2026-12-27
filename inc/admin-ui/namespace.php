<?php
/**
 * Figuren_Theater Production_Subsites.
 *
 * @package figuren-theater/theater-production-subsites
 */

namespace Figuren_Theater\Production_Subsites\Admin_UI;

use Figuren_Theater\Production_Subsites;
use Figuren_Theater\Production_Subsites\Registration;
use WP_Post;
use WP_Post_Type;
use WP_Query;
use WP_REST_Server;
use WP_REST_Request;
use function __;
use function add_action;
use function add_submenu_page;
use function add_query_arg;
use function admin_url;
use function current_user_can;
use function do_action;
use function get_post;
use function get_post_type;
use function is_network_admin;
use function is_user_admin;
use function sanitize_key;
use function wp_insert_post;
use function wp_nonce_url;
use function wp_safe_redirect;
use function wp_verify_nonce;

const ACTION = Production_Subsites\SUB_SUFFIX . '_as_draft';
const NONCE  = ACTION . '_nonce';

/**
 * Start the engines.
 *
 * @return void
 */
function bootstrap(): void {

	add_action( 'init', __NAMESPACE__ . '\\load_plugin', 12 ); // Needs to run after the post_type is registered, which happened on 11.         
}


/**
 * Conditionally load the plugin itself and its modifications.
 *
 * @return void
 */
function load_plugin(): void {

	// Do only load in "normal" admin view
	// and public views.
	// Not for:
	// - network-admin views
	// - user-admin views.
	if ( is_network_admin() || is_user_admin() ) {
		return;
	}

	// Add "New Subsite" link to the "+ New" menu of the Admin_Bar.
	add_action( 'wp_before_admin_bar_render', __NAMESPACE__ . '\\admin_bar_render' );
	
	// Handle the "New Production-Subsite" Action.
	add_action( 'admin_action_' . ACTION, __NAMESPACE__ . '\\admin_action_subsite_as_draft' );

	// Gutenberg looks up the parent through the subsite post type.
	$parent_type = Registration\get_production_post_type();
	$sub_type    = Registration\get_sub_type_slug( $parent_type );
	if ( rest_get_route_for_post_type_items( $parent_type ) ) {
		add_filter( "rest_{$sub_type}_query", __NAMESPACE__ . '\\rest_query', 10, 2 );
	}
	add_filter( 'rest_pre_dispatch', __NAMESPACE__ . '\\gatherpress_reroute_play_sub_to_play_rest', 10, 3 );

	if ( ! is_admin() ) {
		return;
	}

	// Add "New Production-Subsite" link to the quickedit row-actions.
	add_filter( 'page_row_actions', __NAMESPACE__ . '\\row_actions', 10, 2 );

	// Remove "Add New" Button from Admin List View.
	add_action( 'admin_head-edit.php', __NAMESPACE__ . '\\admin_head' );

	add_filter( 'posts_where', __NAMESPACE__ . '\\parent_admin_list__posts_where', 10, 2 );
	
	// whatever this does
	// it takes almost 1 sec !!!! in mysql
	// add_filter( 'posts_distinct', __NAMESPACE__ . '\\parent_admin_list__posts_distinct', 10, 2 ); !!


	// 1. Render the top-level parent filter dropdown.
	add_action( 'restrict_manage_posts', __NAMESPACE__ . '\\filter_by_parent_post', 10, 2 );
	// 2. Filter the query when an option is selected.
	add_action( 'pre_get_posts', __NAMESPACE__ . '\\filter_posts_by_parent_query' );
	// 3. Remove the "Months" dropdown from the post list table.
	add_filter( 'disable_months_dropdown', __NAMESPACE__ . '\\filter_disable_months_dropdown', 10, 2 );
}


/**
 * This adds a "New Subsite" Link to the "+ New" menu of the Admin_Bar
 * if the currently viewed URL is a singular production.
 * 
 * The wp_before_admin_bar_render action allows developers 
 * to modify the $wp_admin_bar object 
 * before it is used to render the Toolbar to the screen.
 *
 * Please note that you must declare the $wp_admin_bar global object, 
 * as this hook is primarily intended to give you direct access 
 * to this object before it is rendered to the screen.
 *
 * @see     https://developer.wordpress.org/reference/hooks/wp_before_admin_bar_render/
 *
 * @return void
 */
function admin_bar_render(): void {
	global $wp_admin_bar, $post;

	if ( ! is_a( $post, 'WP_Post' ) ) {
		return;
	}
	
	if ( ! Registration\is_post_allowed( $post ) ) {
		return;
	}  

	$wp_admin_bar->add_menu(
		array(
			'parent' => 'new-content',
			'id'     => Registration\get_sub_type_slug( 'new_' . $post->post_type ),
			'title'  => __( 'Subsite', 'theater-production-subsites' ),
			'href'   => get_add_new_url( $post ),
		)
	);
}


/**
 * Handles the "New Production-Subsite" Action
 * and creates a new "Production-Subsite" as draft.
 * 
 * Automatically sets post_parent based on 
 * the requesting production-post ID.
 * 
 * On Success, user is redirected to the edit screen.
 *
 * The FUNCTIONNAME is important as it is part of the 
 * called admin_{hook}. Be carefull on change!
 *
 * @return void
 */
function admin_action_subsite_as_draft(): void {

	if ( ! ( isset( $_GET['post'] ) || isset( $_POST['post'] ) || ( isset( $_REQUEST['action'] ) && ACTION === $_REQUEST['action'] ) ) ) {

		do_action( 'qm/error', 'Production-Subsite creation failed because there was no production ID.' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		return;
	}
	
	// Nonce verification.
	if ( ! isset( $_GET[ NONCE ] ) || ! \is_string( $_GET[ NONCE ] ) || false === wp_verify_nonce( sanitize_key( $_GET[ NONCE ] ), ACTION ) ) {
		return;
	}
	 
	// Get the original post id.
	$post_id = ( isset( $_GET['post'] ) ? absint( $_GET['post'] ) : absint( $_POST['post'] ) );
	
	// And all the original post data then.
	$post = get_post( $post_id );

	if ( ! $post instanceof WP_Post ) {
		do_action(
			'qm/error', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			'Production-Subsite creation failed, could not find original production with ID: {post_id}',
			[
				'post_id' => $post_id,
			] 
		);
		return;
	}

	// If post data exists, 
	// create the 'prod_subsite' post.
	// Note: post_title and post_content are required.
	$args = [
		// 'post_author' // Defaults to the current user ID.
		
		// A pre-filled title prevents the pattern-modal to trigger.
		'post_title'     => '', // This is required.
		'post_content'   => ' ', // This is required.

		'post_status'    => 'draft',
		'post_parent'    => $post->ID,
		'post_type'      => Registration\get_sub_type_slug( $post->post_type ),

		'comment_status' => 'closed',
		'ping_status'    => 'closed',
	];

	$new_post_id = wp_insert_post( $args );

	$_wp_redirect_url_args = [
		'action' => 'edit',
		'post'   => $new_post_id,
	];

	// Build a URL like this: wp-admin/post.php?action=edit&post=123 .
	$_wp_redirect_url = add_query_arg( 
		$_wp_redirect_url_args, 
		admin_url( 'post.php' )
	);
	
	// Finally, redirect to the edit post screen for the new draft.
	wp_safe_redirect( $_wp_redirect_url );
	exit;
}


/**
 * Add a "New Production-Subsite" Button
 * to the action list next to 'Quickedit'.
 *
 * Filters the array of row action links on the Pages list table.
 *
 * The filter is evaluated only for hierarchical post types.
 *
 * @see     https://developer.wordpress.org/reference/hooks/page_row_actions/
 * @see     https://core.trac.wordpress.org/browser/tags/5.9/src/wp-admin/includes/class-wp-posts-list-table.php#L1521
 *
 * @param  array<string, string> $actions An array of row action links. Defaults are
 *                                        'Edit', 'Quick Edit', 'Restore', 'Trash',
 *                                        'Delete Permanently', 'Preview', and 'View'.
 * @param  WP_Post               $post    The post object.
 * 
 * @return array<string, string>          List of Actions, now available to this PT on the edit.php
 */
function row_actions( array $actions, WP_Post $post ): array {
	
	if ( ! Registration\is_post_allowed( $post ) ) {
		return $actions;
	}   
		
	$actions[ ACTION ] = sprintf(
		'<a href="%1$s" title="%2$s">%3$s</a>',
		get_add_new_url( $post ),
		__( 'New Subsite', 'theater-production-subsites' ),
		__( 'New Subsite', 'theater-production-subsites' ),
	);

	return $actions;
}


/**
 * Remove "Add New" Button from Admin List View
 *
 * @see     /wp-admin/edit.php#L408
 * @see     https://developer.wordpress.org/reference/hooks/admin_head-hook_suffix/
 * 
 * @return void
 */
function admin_head(): void {
	global $typenow;

	if ( ! Registration\is_subtype_allowed( $typenow ) ) {
		return;
	}
	
	echo '<style type="text/css">'
		. 'a.page-title-action { display: none !important; }'
		. '</style>';
}


/**
 * Add "Production Subsites" PT to the list of
 * "Production" post_types hierachically listed
 * below their respective post_parent.
 *
 * To make this work at least the 
 * - 'parent' PT
 *    and
 * - 'sub' PT
 * needs to be registered as
 *   'hierachical' => true
 *
 * Filters the WHERE clause of the main query 
 * on an admin-page request of this kind:
 *
 * @example   wp-admin/edit.php?post_type=ft_production
 * 
 * @see       https://developer.wordpress.org/reference/hooks/posts_where/
 * @see       https://core.trac.wordpress.org/browser/tags/5.9/src/wp-includes/class-wp-query.php#L2625
 *  
 * @param     string   $where The WHERE clause of the query.
 * @param     WP_Query $query The WP_Query instance (passed by reference).
 *   
 * @return    string     $where The WHERE clause of the query.
 */
function parent_admin_list__posts_where( string $where, WP_Query $query ): string {
	global $pagenow;

	if ( 'edit.php' !== $pagenow ) {
		return $where;
	}
	// Only the default listing which has this invisible (default): 'orderby'-> query_var.
	if ( 'menu_order title' !== \get_query_var( 'orderby' ) ) {
		return $where;
	}      

	if ( ! isset( $query->query_vars['post_type'] ) ) {
		return $where;
	}

	if ( ! Registration\is_post_type_allowed( $query->query_vars['post_type'] ) ) {
		return $where;
	}

	// If all of the above guard clauses went fine, 
	// go on and add our post_type to the current query.
	return str_replace(
		"_posts.post_type = '" . $query->query_vars['post_type'] . "'",
		"_posts.post_type IN ('" . $query->query_vars['post_type'] . "', '" . Registration\get_sub_type_slug( $query->query_vars['post_type'] ) . "')",
		$where
	);
}



/**
 * Filters the DISTINCT clause of the query.
 *
 * @see     https://developer.wordpress.org/reference/hooks/posts_distinct/
 * @see     https://core.trac.wordpress.org/browser/tags/5.9/src/wp-includes/class-wp-query.php#L2803
 *
 * @param   string       $distinct The DISTINCT clause of the query.
 * @param   WP_Query     $query    The WP_Query instance (passed by reference).
 * 
 * @return  string       $distinct The DISTINCT clause of the query.
 *
function parent_admin_list__posts_distinct( string $distinct, \WP_Query $query ): string {
	global $pagenow;

	if ( 
		\is_admin() 
		&& 
		'edit.php' === $pagenow
		&&
		empty( \get_query_var('orderby') )
		&&
		isset( $_GET['post_type'] )
		&& 
		// self::PROD_PT_NAME === $_GET['post_type']
		Registration\is_post_type_allowed( $_GET['post_type'] )
	) {
		return "DISTINCT";
	}
	return $distinct;
}
 */


/**
 * Get an nonced Admin-URL to create a new 
 * "Production Subsite" based on a Production-post-ID
 *
 * @param   WP_Post $post This should be a "Production" post.
 * 
 * @return  string        Admin-URL 
 */
function get_add_new_url( WP_Post $post ): string {

	$_wp_action_url_args = [
		'action' => ACTION,
		'post'   => $post->ID,
	];

	$_wp_action_url = add_query_arg( 
		$_wp_action_url_args, 
		admin_url( 'admin.php' )
	);

	$_wp_nonce_url = wp_nonce_url(
		$_wp_action_url, 
		ACTION,
		NONCE
	);

	return $_wp_nonce_url;
}



/**
 * Render the top-level parent filter dropdown
 *
 * @param  string $post_type The post type slug.
 * @param  string $which     The location of the extra table nav markup:
 *                           'top' or 'bottom' for WP_Posts_List_Table, 'bar' for WP_Media_List_Table.
 *
 * @return void
 */
function filter_by_parent_post( string $post_type, string $which ): void {
	// Only run on the top filter bar and for our specific post type.
	if ( 'top' !== $which || ! Registration\is_subtype_allowed( $post_type ) ) {
		return;
	}

	$parent_post_type = get_post_type_object( Registration\get_parent_type_slug( $post_type ) );

	if ( ! $parent_post_type instanceof WP_Post_Type ) {
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Standard WordPress admin list table GET filter request.
	$selected = isset( $_GET['parent_filter'] ) ? absint( wp_unslash( $_GET['parent_filter'] ) ) : 0;

	wp_dropdown_pages(
		[
			'depth'             => 1, // Restrict list to top-level posts only (post_parent = 0).
			'selected'          => absint( $selected ),
			'name'              => 'parent_filter',
			'id'                => 'parent_filter',
			'show_option_none'  => esc_html( $parent_post_type->labels->all_items ),
			'option_none_value' => '0',
			'post_type'         => sanitize_key( $parent_post_type->name ),
			'hierarchical'      => false,
		] 
	);
}


/**
 * Filters whether to remove the 'Months' drop-down from the post list table.
 *
 * @param bool   $disable   Whether to disable the drop-down. Default false.
 * @param string $post_type The post type.
 * @return bool Whether to disable the drop-down. Default false.
 */
function filter_disable_months_dropdown( bool $disable, string $post_type ): bool {
	return Registration\is_subtype_allowed( $post_type ) ? true : $disable;
}


/**
 * Filter the query when a parent_post option is selected.
 *
 * @param  WP_Query $query The WP_Query instance (passed by reference).
 *
 * @return void
 */
function filter_posts_by_parent_query( WP_Query $query ): void {
	// Ensure we are in the admin, on the main query, and on the correct screen.
	if ( ! is_admin() || ! $query->is_main_query() ) {
		return;
	}

	global $pagenow, $typenow;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Standard WordPress admin list table GET filter request.
	if ( 'edit.php' === $pagenow && Registration\is_subtype_allowed( $typenow ) && isset( $_GET['parent_filter'] ) ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Standard WordPress admin list table GET filter request.
		$parent_id = absint( wp_unslash( $_GET['parent_filter'] ) );
		if ( $parent_id > 0 ) {
			$query->set( 'post_parent', $parent_id );
		}
	}
}

/**
 * Search productions in the subsite editor's parent picker.
 *
 * @param array<string, mixed>                                                              $args    Key-value array of WP_Query args.
 * @param WP_REST_Request<array{context:string, exclude:int|null, parent_exclude:int|null}> $request The REST request object.
 * @return array<string, mixed>
 */
function rest_query( array $args, WP_REST_Request $request ): array {
	// (Optional) Target only requests with context=edit or specific parameters.
	if ( 'edit' === $request->get_param( 'context' ) && ! empty( $request->get_param( 'exclude' ) ) && ! empty( $request->get_param( 'parent_exclude' ) ) ) {
		// Change post type to use the parent instead.
		$args['post_type'] = Registration\get_production_post_type();
	}

	return $args;
}



/**
 * Resolve the selected production through its own REST controller.
 *
 * The block editor requests the parent's ID on the subsite endpoint.
 * WordPress would normally return a 404 because the post types differ.
 *
 * @param mixed                                $result  Response to return instead of executing handler.
 * @param WP_REST_Server                       $server  REST server instance.
 * @param WP_REST_Request<array{mixed, mixed}> $request Request used to generate the response.
 * @return mixed
 */
function gatherpress_reroute_play_sub_to_play_rest( $result, $server, $request ) {
	$route   = $request->get_route();
	$is_read = in_array( $request->get_method(), array( 'GET', 'HEAD' ), true );

	if ( $is_read ) {
		if ( null !== $result ) {
			return $result;
		}
		$parent_type = Registration\get_production_post_type();
		$sub_route   = rest_get_route_for_post_type_items( Registration\get_sub_type_slug( $parent_type ) );
	} else {
		// Keep the existing write behaviour limited to the original routes.
		$parent_type = 'gatherpress_play';
		$sub_route   = '/wp/v2/gatherpress_play_sub';
	}

	if ( $sub_route && preg_match( '#^' . preg_quote( $sub_route, '#' ) . '/(\d+)$#', $route, $matches ) ) {
		$post_id = (int) $matches[1];
		$post    = get_post( $post_id );

		if ( $post && $parent_type === $post->post_type ) {
			$parent_route = $is_read ? rest_get_route_for_post( $post ) : '/wp/v2/gatherpress_play/' . $post_id;
			if ( ! $parent_route || $parent_route === $route ) {
				return $result;
			}
			$new_request = new WP_REST_Request( $request->get_method(), $parent_route );
			$new_request->set_query_params( $request->get_query_params() );
			$new_request->set_headers( $request->get_headers() );

			if ( in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) ) {
				$new_request->set_body_params( $request->get_body_params() );
			}

			return $server->dispatch( $new_request );
		}
	}

	return $result;
}
