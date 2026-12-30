<?php
/**
 * Plugin Name: WPRM Free JSON Exporter
 * Description: Adds a 1-click button under Tools > WPRM JSON Export to export all WP Recipe Maker recipes in WPRM's native JSON format.
 * Version: 1.0.0
 * Author: Custom Helper
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 1. Add submenu page under Tools.
add_action( 'admin_menu', function() {
	add_management_page(
		'WPRM JSON Export',
		'WPRM JSON Export',
		'manage_options',
		'wprm-free-json-export',
		'wprm_free_json_export_page'
	);
} );

// 2. Render the 1-click export page.
function wprm_free_json_export_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$wprm_active = class_exists( 'WPRM_Recipe_Manager' );
	$count       = wp_count_posts( 'wprm_recipe' );
	$total       = 0;
	if ( $count ) {
		foreach ( (array) $count as $status => $num ) {
			if ( 'auto-draft' !== $status && 'trash' !== $status ) {
				$total += (int) $num;
			}
		}
	}
	?>
	<div class="wrap">
		<h1>WP Recipe Maker — Free JSON Export</h1>
		<?php if ( ! $wprm_active ) : ?>
			<div class="notice notice-error"><p><strong>WP Recipe Maker</strong> does not appear to be active. Please activate it first.</p></div>
		<?php else : ?>
			<p>Found <strong><?php echo esc_html( $total ); ?></strong> recipe(s) ready to export in WPRM's native JSON schema.</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wprm_free_download_json">
				<?php wp_nonce_field( 'wprm_free_json_export_nonce', 'wprm_nonce' ); ?>
				<p>
					<label>
						<input type="checkbox" name="include_parent_post" value="1" checked>
						Include parent post data (ID, title, slug, status, content)
					</label>
				</p>
				<?php submit_button( 'Download Recipes JSON', 'primary', 'submit', false ); ?>
			</form>
		<?php endif; ?>
	</div>
	<?php
}

// 3. Handle the download request and stream the .json file.
add_action( 'admin_post_wprm_free_download_json', function() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Unauthorized.' );
	}
	check_admin_referer( 'wprm_free_json_export_nonce', 'wprm_nonce' );

	if ( ! class_exists( 'WPRM_Recipe_Manager' ) ) {
		wp_die( 'WP Recipe Maker is not active.' );
	}

	$include_parent = ! empty( $_POST['include_parent_post'] );

	$recipe_ids = get_posts( array(
		'post_type'      => 'wprm_recipe',
		'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'orderby'        => 'ID',
		'order'          => 'ASC',
	) );

	$export_data = array();

	foreach ( $recipe_ids as $recipe_id ) {
		$recipe = WPRM_Recipe_Manager::get_recipe( $recipe_id );
		if ( ! $recipe ) {
			continue;
		}

		// Use WPRM's built-in data serializer (matches WPRM's native JSON structure).
		$data = method_exists( $recipe, 'get_data' ) ? $recipe->get_data() : array();

		// Ensure core identifiers and media URLs are explicitly present for portability.
		$data['id']   = (int) $recipe_id;
		$data['slug'] = get_post_field( 'post_name', $recipe_id );

		if ( ! empty( $data['image_id'] ) && empty( $data['image_url'] ) ) {
			$data['image_url'] = wp_get_attachment_url( $data['image_id'] );
		}
		if ( ! empty( $data['pin_image_id'] ) && empty( $data['pin_image_url'] ) ) {
			$data['pin_image_url'] = wp_get_attachment_url( $data['pin_image_id'] );
		}

		// Optional parent post metadata matching WPRM's export structure.
		if ( $include_parent ) {
			$parent_id = method_exists( $recipe, 'parent_post_id' ) ? $recipe->parent_post_id() : get_post_meta( $recipe_id, 'wprm_parent_post_id', true );
			if ( $parent_id && ( $parent = get_post( $parent_id ) ) ) {
				$data['parent_post'] = array(
					'ID'           => (int) $parent->ID,
					'post_title'   => $parent->post_title,
					'post_name'    => $parent->post_name,
					'post_status'  => $parent->post_status,
					'post_type'    => $parent->post_type,
					'post_date'    => $parent->post_date,
					'post_content' => $parent->post_content,
				);
			}
		}

		$export_data[] = $data;
	}

	$filename = 'wprm-recipes-export-' . gmdate( 'Y-m-d-His' ) . '.json';

	nocache_headers();
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

	echo wp_json_encode( $export_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	exit;
} );
