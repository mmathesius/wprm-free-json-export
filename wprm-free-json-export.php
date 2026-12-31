<?php
/**
 * Plugin Name: WPRM Free JSON Exporter & Importer
 * Description: Adds a 1-click JSON export and JSON importer under Tools > WPRM JSON Export/Import using WP Recipe Maker's native schema.
 * Version: 1.1.0
 * Author: Custom Helper
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 1. Add submenu page under Tools.
add_action( 'admin_menu', function() {
	add_management_page(
		'WPRM JSON Export / Import',
		'WPRM JSON Export/Import',
		'manage_options',
		'wprm-free-json-export',
		'wprm_free_json_export_import_page'
	);
} );

// 2. Render the Admin UI (Export + Import).
function wprm_free_json_export_import_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$wprm_active = class_exists( 'WPRM_Recipe_Manager' ) && class_exists( 'WPRM_Recipe_Saver' ) && class_exists( 'WPRM_Recipe_Sanitizer' );
	$count       = wp_count_posts( 'wprm_recipe' );
	$total       = 0;
	if ( $count ) {
		foreach ( (array) $count as $status => $num ) {
			if ( 'auto-draft' !== $status && 'trash' !== $status ) {
				$total += (int) $num;
			}
		}
	}

	// Display import status notices if redirected back from an import.
	if ( isset( $_GET['wprm_import_status'] ) ) {
		$status  = sanitize_text_field( wp_unslash( $_GET['wprm_import_status'] ) );
		$created = isset( $_GET['created'] ) ? (int) $_GET['created'] : 0;
		$updated = isset( $_GET['updated'] ) ? (int) $_GET['updated'] : 0;
		$skipped = isset( $_GET['skipped'] ) ? (int) $_GET['skipped'] : 0;

		if ( 'success' === $status ) {
			echo '<div class="notice notice-success is-dismissible"><p>';
			echo esc_html( sprintf( 'Import complete: %d created, %d updated, %d skipped.', $created, $updated, $skipped ) );
			echo '</p></div>';
		} elseif ( 'error' === $status ) {
			$msg = isset( $_GET['msg'] ) ? sanitize_text_field( wp_unslash( $_GET['msg'] ) ) : 'Invalid JSON file.';
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
	}
	?>
	<div class="wrap">
		<h1>WP Recipe Maker — Free JSON Export &amp; Import</h1>

		<?php if ( ! $wprm_active ) : ?>
			<div class="notice notice-error"><p><strong>WP Recipe Maker</strong> does not appear to be active or required WPRM classes are missing. Please activate it first.</p></div>
		<?php else : ?>

			<!-- EXPORT SECTION -->
			<div class="card" style="max-width: 720px; margin-top: 20px;">
				<h2>1. Export Recipes to JSON</h2>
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
			</div>

			<!-- IMPORT SECTION -->
			<div class="card" style="max-width: 720px; margin-top: 20px;">
				<h2>2. Import Recipes from JSON</h2>
				<p>Upload a <code>.json</code> file exported from this tool or WP Recipe Maker's official JSON export.</p>
				<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wprm_free_upload_json">
					<?php wp_nonce_field( 'wprm_free_json_import_nonce', 'wprm_import_nonce' ); ?>

					<p>
						<input type="file" name="wprm_json_file" accept=".json,application/json" required>
					</p>

					<p>
						<strong>Duplicate Handling (when a recipe ID already exists on this site):</strong><br>
						<label style="display:block; margin-top:6px;">
							<input type="radio" name="import_mode" value="create_new" checked>
							Create as new recipes (safest — avoids overwriting existing recipes)
						</label>
						<label style="display:block; margin-top:4px;">
							<input type="radio" name="import_mode" value="update_existing">
							Update existing recipes if matching ID is found (otherwise create new)
						</label>
					</p>

					<p>
						<label>
							<input type="checkbox" name="sideload_images" value="1">
							Download &amp; sideload external recipe images if attachment ID doesn't exist locally (slower for large files)
						</label>
					</p>

					<?php submit_button( 'Upload & Import JSON', 'secondary', 'submit', false ); ?>
				</form>
			</div>

		<?php endif; ?>
	</div>
	<?php
}

// 3. Handle JSON Export.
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

		$data         = method_exists( $recipe, 'get_data' ) ? $recipe->get_data() : array();
		$data['id']   = (int) $recipe_id;
		$data['slug'] = get_post_field( 'post_name', $recipe_id );

		if ( ! empty( $data['image_id'] ) && empty( $data['image_url'] ) ) {
			$data['image_url'] = wp_get_attachment_url( $data['image_id'] );
		}
		if ( ! empty( $data['pin_image_id'] ) && empty( $data['pin_image_url'] ) ) {
			$data['pin_image_url'] = wp_get_attachment_url( $data['pin_image_id'] );
		}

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

// 4. Handle JSON Import.
add_action( 'admin_post_wprm_free_upload_json', function() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Unauthorized.' );
	}
	check_admin_referer( 'wprm_free_json_import_nonce', 'wprm_import_nonce' );

	$redirect_base = admin_url( 'tools.php?page=wprm-free-json-export' );

	if ( ! class_exists( 'WPRM_Recipe_Saver' ) || ! class_exists( 'WPRM_Recipe_Sanitizer' ) ) {
		wp_safe_redirect( add_query_arg( array(
			'wprm_import_status' => 'error',
			'msg'                => rawurlencode( 'WPRM_Recipe_Saver or WPRM_Recipe_Sanitizer class not found.' ),
		), $redirect_base ) );
		exit;
	}

	if ( empty( $_FILES['wprm_json_file']['tmp_name'] ) || UPLOAD_ERR_OK !== $_FILES['wprm_json_file']['error'] ) {
		wp_safe_redirect( add_query_arg( array(
			'wprm_import_status' => 'error',
			'msg'                => rawurlencode( 'File upload failed. Please select a valid .json file.' ),
		), $redirect_base ) );
		exit;
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$raw_json = file_get_contents( $_FILES['wprm_json_file']['tmp_name'] );
	$recipes  = json_decode( $raw_json, true );

	if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $recipes ) ) {
		wp_safe_redirect( add_query_arg( array(
			'wprm_import_status' => 'error',
			'msg'                => rawurlencode( 'Invalid JSON syntax: ' . json_last_error_msg() ),
		), $redirect_base ) );
		exit;
	}

	// Support single recipe object as well as an array of recipes.
	if ( isset( $recipes['name'] ) || isset( $recipes['ingredients_flat'] ) ) {
		$recipes = array( $recipes );
	}

	$import_mode     = isset( $_POST['import_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['import_mode'] ) ) : 'create_new';
	$sideload_images = ! empty( $_POST['sideload_images'] );

	if ( $sideload_images ) {
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}

	$created = 0;
	$updated = 0;
	$skipped = 0;

	foreach ( $recipes as $raw_recipe ) {
		if ( ! is_array( $raw_recipe ) ) {
			$skipped++;
			continue;
		}

		$existing_id = isset( $raw_recipe['id'] ) ? (int) $raw_recipe['id'] : 0;

		// Resolve image IDs (check local attachment first, optionally sideload from URL).
		$raw_recipe['image_id']     = wprm_free_resolve_image_id( $raw_recipe, 'image_id', 'image_url', $sideload_images );
		$raw_recipe['pin_image_id'] = wprm_free_resolve_image_id( $raw_recipe, 'pin_image_id', 'pin_image_url', $sideload_images );

		// Sanitize through WPRM's native sanitizer.
		$sanitized_recipe = WPRM_Recipe_Sanitizer::sanitize( $raw_recipe );

		if ( 'update_existing' === $import_mode && $existing_id > 0 && 'wprm_recipe' === get_post_type( $existing_id ) ) {
			WPRM_Recipe_Saver::update_recipe( $existing_id, $sanitized_recipe );
			$updated++;
		} else {
			$new_id = WPRM_Recipe_Saver::create_recipe( $sanitized_recipe );
			if ( $new_id ) {
				$created++;
			} else {
				$skipped++;
			}
		}
	}

	wp_safe_redirect( add_query_arg( array(
		'wprm_import_status' => 'success',
		'created' => $created,
		'updated' => $updated,
		'skipped' => $skipped,
		), $redirect_base ) );
	exit;
} );

// Helper: Match local attachment or optionally sideload image from URL.
function wprm_free_resolve_image_id( $recipe_data, $id_key, $url_key, $sideload ) {
	$image_id = ! empty( $recipe_data[ $id_key ] ) ? (int) $recipe_data[ $id_key ] : 0;
	$image_url = ! empty( $recipe_data[ $url_key ] ) ? esc_url_raw( $recipe_data[ $url_key ] ) : '';

	// 1. If the attachment ID exists locally and is an image, keep it.
	if ( $image_id > 0 && 'attachment' === get_post_type( $image_id ) ) {
		return $image_id;
	}

	// 2. Try finding an existing media library attachment by URL.
	if ( $image_url ) {
		$found_id = attachment_url_to_postid( $image_url );
		if ( $found_id > 0 ) {
			return (int) $found_id;
		}

		// 3. Optionally download and sideload from the URL (useful when migrating to a new domain).
		if ( $sideload ) {
			$sideloaded_id = media_sideload_image( $image_url, 0, null, 'id' );
			if ( ! is_wp_error( $sideloaded_id ) ) {
				return (int) $sideloaded_id;
			}
		}
	}

	return 0;
}
