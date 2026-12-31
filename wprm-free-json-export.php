<?php
/**
 * Plugin Name: WPRM Free JSON Exporter, Importer & Scheduled Backups
 * Description: 1-click JSON export, JSON import with parent-post relinking/recreation, and automated scheduled backups for WP Recipe Maker (Free).
 * Version: 1.2.0
 * Author: Custom Helper
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPRM_FREE_BACKUP_OPTION', 'wprm_free_json_backup_settings' );
define( 'WPRM_FREE_BACKUP_CRON_HOOK', 'wprm_free_json_scheduled_backup_event' );

// Register cleanup on plugin deactivation.
register_deactivation_hook( __FILE__, function() {
	wp_clear_scheduled_hook( WPRM_FREE_BACKUP_CRON_HOOK );
} );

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

// 2. Helper: Build export payload array.
function wprm_free_build_export_data( $include_parent = true ) {
	if ( ! class_exists( 'WPRM_Recipe_Manager' ) ) {
		return array();
	}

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

	return $export_data;
}

// 3. Helper: Ensure protected backup directory exists.
function wprm_free_get_backup_dir() {
	$upload_dir = wp_upload_dir();
	$backup_dir = trailingslashit( $upload_dir['basedir'] ) . 'wprm-json-backups';

	if ( ! file_exists( $backup_dir ) ) {
		wp_mkdir_p( $backup_dir );
	}

	// Block direct HTTP access via .htaccess (Apache/LiteSpeed) and index.php.
	$htaccess = trailingslashit( $backup_dir ) . '.htaccess';
	if ( ! file_exists( $htaccess ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $htaccess, "Order deny,allow\nDeny from all\n" );
	}

	$index_php = trailingslashit( $backup_dir ) . 'index.php';
	if ( ! file_exists( $index_php ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $index_php, "<?php\n// Silence is golden.\n" );
	}

	return $backup_dir;
}

// 4. Helper: Execute a backup file save + retention cleanup + optional email.
function wprm_free_run_scheduled_backup( $override_email = null ) {
	if ( ! class_exists( 'WPRM_Recipe_Manager' ) ) {
		return false;
	}

	$settings = wp_parse_args( get_option( WPRM_FREE_BACKUP_OPTION, array() ), array(
		'enabled'   => 0,
		'frequency' => 'daily',
		'keep'      => 10,
		'email'     => '',
	) );

	$export_data = wprm_free_build_export_data( true );
	$json_string = wp_json_encode( $export_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

	$backup_dir = wprm_free_get_backup_dir();
	$filename   = 'wprm-auto-backup-' . gmdate( 'Y-m-d-His' ) . '.json';
	$filepath   = trailingslashit( $backup_dir ) . $filename;

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$written = file_put_contents( $filepath, $json_string );
	if ( false === $written ) {
		return false;
	}

	// Retention cleanup: remove oldest backups beyond 'keep' limit.
	$keep  = max( 1, (int) $settings['keep'] );
	$files = glob( trailingslashit( $backup_dir ) . 'wprm-auto-backup-*.json' );
	if ( is_array( $files ) && count( $files ) > $keep ) {
		usort( $files, function( $a, $b ) {
			return filemtime( $a ) - filemtime( $b );
		} );
		$to_delete = array_slice( $files, 0, count( $files ) - $keep );
		foreach ( $to_delete as $old_file ) {
			if ( file_exists( $old_file ) ) {
				wp_delete_file( $old_file );
			}
		}
	}

	// Optional email delivery.
	$recipient = null !== $override_email ? $override_email : $settings['email'];
	if ( ! empty( $recipient ) && is_email( $recipient ) ) {
		$site_name = wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES );
		$subject   = sprintf( '[%s] WP Recipe Maker JSON Backup (%d recipes)', $site_name, count( $export_data ) );
		$body      = sprintf(
			"Attached is your automated WP Recipe Maker JSON backup generated on %s UTC.\nTotal recipes backed up: %d\nSaved on server at: %s",
			gmdate( 'Y-m-d H:i:s' ),
			count( $export_data ),
			$filepath
		);
		wp_mail( $recipient, $subject, $body, array(), array( $filepath ) );
	}

	update_option( 'wprm_free_last_backup_time', gmdate( 'Y-m-d H:i:s' ) . ' UTC' );
	return $filepath;
}
add_action( WPRM_FREE_BACKUP_CRON_HOOK, 'wprm_free_run_scheduled_backup' );

// 5. Render Admin UI.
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

	// Admin notices.
	if ( isset( $_GET['wprm_notice'] ) ) {
		$notice = sanitize_text_field( wp_unslash( $_GET['wprm_notice'] ) );
		if ( 'import_success' === $notice ) {
			$created         = isset( $_GET['created'] ) ? (int) $_GET['created'] : 0;
			$updated         = isset( $_GET['updated'] ) ? (int) $_GET['updated'] : 0;
			$skipped         = isset( $_GET['skipped'] ) ? (int) $_GET['skipped'] : 0;
			$parents_linked  = isset( $_GET['parents_linked'] ) ? (int) $_GET['parents_linked'] : 0;
			$parents_created = isset( $_GET['parents_created'] ) ? (int) $_GET['parents_created'] : 0;
			echo '<div class="notice notice-success is-dismissible"><p>';
			echo esc_html( sprintf(
				'Import complete: %d recipes created, %d updated, %d skipped. Parent posts: %d linked, %d newly created.',
				$created, $updated, $skipped, $parents_linked, $parents_created
			) );
			echo '</p></div>';
		} elseif ( 'error' === $notice ) {
			$msg = isset( $_GET['msg'] ) ? sanitize_text_field( wp_unslash( $_GET['msg'] ) ) : 'An error occurred.';
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		} elseif ( 'schedule_saved' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>Backup schedule settings saved.</p></div>';
		} elseif ( 'backup_now_ok' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>Manual server backup created successfully.</p></div>';
		} elseif ( 'backup_deleted' === $notice ) {
			echo '<div class="notice notice-info is-dismissible"><p>Backup file deleted.</p></div>';
		}
	}

	$settings = wp_parse_args( get_option( WPRM_FREE_BACKUP_OPTION, array() ), array(
		'enabled'   => 0,
		'frequency' => 'daily',
		'keep'      => 10,
		'email'     => '',
	) );

	$next_run    = wp_next_scheduled( WPRM_FREE_BACKUP_CRON_HOOK );
	$last_run    = get_option( 'wprm_free_last_backup_time', 'Never' );
	$backup_dir  = wprm_free_get_backup_dir();
	$saved_files = glob( trailingslashit( $backup_dir ) . 'wprm-auto-backup-*.json' );
	if ( is_array( $saved_files ) ) {
		usort( $saved_files, function( $a, $b ) {
			return filemtime( $b ) - filemtime( $a );
		} );
	} else {
		$saved_files = array();
	}
	?>
	<div class="wrap">
		<h1>WP Recipe Maker — Free JSON Export, Import &amp; Backups</h1>

		<?php if ( ! $wprm_active ) : ?>
			<div class="notice notice-error"><p><strong>WP Recipe Maker</strong> does not appear to be active or required WPRM classes are missing. Please activate it first.</p></div>
		<?php else : ?>

			<!-- 1. MANUAL EXPORT SECTION -->
			<div class="card" style="max-width: 780px; margin-top: 20px;">
				<h2>1. 1-Click Manual Export to JSON</h2>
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

			<!-- 2. IMPORT SECTION -->
			<div class="card" style="max-width: 780px; margin-top: 20px;">
				<h2>2. Import Recipes from JSON</h2>
				<p>Upload a <code>.json</code> file exported from this tool or WP Recipe Maker's official JSON export.</p>
				<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wprm_free_upload_json">
					<?php wp_nonce_field( 'wprm_free_json_import_nonce', 'wprm_import_nonce' ); ?>

					<p>
						<input type="file" name="wprm_json_file" accept=".json,application/json" required>
					</p>

					<p>
						<strong>Duplicate Recipe Handling:</strong><br>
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
						<strong>Parent Post Handling (if <code>parent_post</code> data is present):</strong><br>
						<label style="display:block; margin-top:6px;">
							<input type="radio" name="parent_mode" value="link_or_create" checked>
							Link to matching existing post (by ID or slug), or recreate post if missing
						</label>
						<label style="display:block; margin-top:4px;">
							<input type="radio" name="parent_mode" value="link_only">
							Link to matching existing post only (do not create new posts)
						</label>
						<label style="display:block; margin-top:4px;">
							<input type="radio" name="parent_mode" value="ignore">
							Ignore parent posts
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

			<!-- 3. SCHEDULED BACKUPS SECTION -->
			<div class="card" style="max-width: 780px; margin-top: 20px;">
				<h2>3. Automated Scheduled Backups</h2>
				<p>Backups are saved to a protected directory on your server (<code>wp-content/uploads/wprm-json-backups/</code>) and optionally emailed to you.</p>
				<p>
					<strong>Last Backup:</strong> <?php echo esc_html( $last_run ); ?> &nbsp;|&nbsp;
					<strong>Next Scheduled:</strong> <?php echo $next_run ? esc_html( gmdate( 'Y-m-d H:i:s', $next_run ) . ' UTC' ) : 'Not scheduled'; ?>
				</p>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wprm_free_save_backup_schedule">
					<?php wp_nonce_field( 'wprm_free_schedule_nonce', 'wprm_schedule_nonce' ); ?>

					<p>
						<label>
							<input type="checkbox" name="backup_enabled" value="1" <?php checked( 1, (int) $settings['enabled'] ); ?>>
							<strong>Enable Automated Scheduled Backups</strong>
						</label>
					</p>

					<p>
						<label for="backup_frequency"><strong>Frequency:</strong></label><br>
						<select name="backup_frequency" id="backup_frequency">
							<option value="daily" <?php selected( 'daily', $settings['frequency'] ); ?>>Daily</option>
							<option value="twicedaily" <?php selected( 'twicedaily', $settings['frequency'] ); ?>>Twice Daily</option>
							<option value="weekly" <?php selected( 'weekly', $settings['frequency'] ); ?>>Weekly</option>
						</select>
					</p>

					<p>
						<label for="backup_keep"><strong>Max Server Backups to Retain:</strong></label><br>
						<input type="number" name="backup_keep" id="backup_keep" min="1" max="100" value="<?php echo esc_attr( $settings['keep'] ); ?>" style="width: 80px;">
					</p>

					<p>
						<label for="backup_email"><strong>Email Backup Attachment To (optional):</strong></label><br>
						<input type="email" name="backup_email" id="backup_email" value="<?php echo esc_attr( $settings['email'] ); ?>" placeholder="you@example.com" class="regular-text">
					</p>

					<?php submit_button( 'Save Backup Schedule', 'primary', 'submit', false ); ?>
				</form>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top: 12px;">
					<input type="hidden" name="action" value="wprm_free_run_backup_now">
					<?php wp_nonce_field( 'wprm_free_run_now_nonce', 'wprm_run_now_nonce' ); ?>
					<?php submit_button( 'Run Server Backup Now', 'secondary', 'submit', false ); ?>
				</form>

				<?php if ( ! empty( $saved_files ) ) : ?>
					<h3 style="margin-top: 24px;">Saved Server Backups (<?php echo esc_html( count( $saved_files ) ); ?>)</h3>
					<table class="widefat striped">
						<thead>
							<tr>
								<th>Filename</th>
								<th>Size</th>
								<th>Date (UTC)</th>
								<th>Actions</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $saved_files as $file ) :
								$basename = basename( $file );
								$dl_url   = wp_nonce_url( admin_url( 'admin-post.php?action=wprm_free_download_saved_backup&file=' . rawurlencode( $basename ) ), 'wprm_dl_backup_' . $basename );
								$del_url  = wp_nonce_url( admin_url( 'admin-post.php?action=wprm_free_delete_saved_backup&file=' . rawurlencode( $basename ) ), 'wprm_del_backup_' . $basename );
								?>
								<tr>
									<td><code><?php echo esc_html( $basename ); ?></code></td>
									<td><?php echo esc_html( size_format( filesize( $file ) ) ); ?></td>
									<td><?php echo esc_html( gmdate( 'Y-m-d H:i:s', filemtime( $file ) ) ); ?></td>
									<td>
										<a href="<?php echo esc_url( $dl_url ); ?>" class="button button-small">Download</a>
										<a href="<?php echo esc_url( $del_url ); ?>" class="button button-small" onclick="return confirm('Delete this backup file?');">Delete</a>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>

		<?php endif; ?>
	</div>
	<?php
}

// 6. Handle Manual 1-Click Download.
add_action( 'admin_post_wprm_free_download_json', function() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Unauthorized.' );
	}
	check_admin_referer( 'wprm_free_json_export_nonce', 'wprm_nonce' );

	$include_parent = ! empty( $_POST['include_parent_post'] );
	$export_data    = wprm_free_build_export_data( $include_parent );
	$filename       = 'wprm-recipes-export-' . gmdate( 'Y-m-d-His' ) . '.json';

	nocache_headers();
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

	echo wp_json_encode( $export_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	exit;
} );

// 7. Handle JSON Import (with Parent Post Linking & Recreation).
add_action( 'admin_post_wprm_free_upload_json', function() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Unauthorized.' );
	}
	check_admin_referer( 'wprm_free_json_import_nonce', 'wprm_import_nonce' );

	$redirect_base = admin_url( 'tools.php?page=wprm-free-json-export' );

	if ( ! class_exists( 'WPRM_Recipe_Saver' ) || ! class_exists( 'WPRM_Recipe_Sanitizer' ) ) {
		wp_safe_redirect( add_query_arg( array(
			'wprm_notice' => 'error',
			'msg'         => rawurlencode( 'WPRM_Recipe_Saver or WPRM_Recipe_Sanitizer class not found.' ),
		), $redirect_base ) );
		exit;
	}

	if ( empty( $_FILES['wprm_json_file']['tmp_name'] ) || UPLOAD_ERR_OK !== $_FILES['wprm_json_file']['error'] ) {
		wp_safe_redirect( add_query_arg( array(
			'wprm_notice' => 'error',
			'msg'         => rawurlencode( 'File upload failed. Please select a valid .json file.' ),
		), $redirect_base ) );
		exit;
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$raw_json = file_get_contents( $_FILES['wprm_json_file']['tmp_name'] );
	$recipes  = json_decode( $raw_json, true );

	if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $recipes ) ) {
		wp_safe_redirect( add_query_arg( array(
			'wprm_notice' => 'error',
			'msg'         => rawurlencode( 'Invalid JSON syntax: ' . json_last_error_msg() ),
		), $redirect_base ) );
		exit;
	}

	if ( isset( $recipes['name'] ) || isset( $recipes['ingredients_flat'] ) ) {
		$recipes = array( $recipes );
	}

	$import_mode     = isset( $_POST['import_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['import_mode'] ) ) : 'create_new';
	$parent_mode     = isset( $_POST['parent_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['parent_mode'] ) ) : 'link_or_create';
	$sideload_images = ! empty( $_POST['sideload_images'] );

	if ( $sideload_images ) {
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}

	$created         = 0;
	$updated         = 0;
	$skipped         = 0;
	$parents_linked  = 0;
	$parents_created = 0;

	// Track recreated parent posts during this batch so multiple recipes sharing 1 post don't duplicate it.
	$recreated_parent_map = array();

	foreach ( $recipes as $raw_recipe ) {
		if ( ! is_array( $raw_recipe ) ) {
			$skipped++;
			continue;
		}

		$old_recipe_id = isset( $raw_recipe['id'] ) ? (int) $raw_recipe['id'] : 0;
		$parent_data   = isset( $raw_recipe['parent_post'] ) && is_array( $raw_recipe['parent_post'] ) ? $raw_recipe['parent_post'] : null;

		$raw_recipe['image_id']     = wprm_free_resolve_image_id( $raw_recipe, 'image_id', 'image_url', $sideload_images );
		$raw_recipe['pin_image_id'] = wprm_free_resolve_image_id( $raw_recipe, 'pin_image_id', 'pin_image_url', $sideload_images );

		$sanitized_recipe = WPRM_Recipe_Sanitizer::sanitize( $raw_recipe );
		$final_recipe_id  = 0;

		if ( 'update_existing' === $import_mode && $old_recipe_id > 0 && 'wprm_recipe' === get_post_type( $old_recipe_id ) ) {
			WPRM_Recipe_Saver::update_recipe( $old_recipe_id, $sanitized_recipe );
			$final_recipe_id = $old_recipe_id;
			$updated++;
		} else {
			$new_id = WPRM_Recipe_Saver::create_recipe( $sanitized_recipe );
			if ( $new_id ) {
				$final_recipe_id = (int) $new_id;
				$created++;
			} else {
				$skipped++;
				continue;
			}
		}

		// Handle Parent Post Linking / Recreation.
		if ( $final_recipe_id > 0 && $parent_data && 'ignore' !== $parent_mode ) {
			$resolved_parent_id = wprm_free_resolve_or_create_parent_post(
				$parent_data,
				$parent_mode,
				$old_recipe_id,
				$final_recipe_id,
				$recreated_parent_map,
				$parents_linked,
				$parents_created
			);

			if ( $resolved_parent_id > 0 ) {
				update_post_meta( $final_recipe_id, 'wprm_parent_post_id', $resolved_parent_id );
			}
		}
	}

	wp_safe_redirect( add_query_arg( array(
		'wprm_notice'     => 'import_success',
		'created'         => $created,
		'updated'         => $updated,
		'skipped'         => $skipped,
		'parents_linked'  => $parents_linked,
		'parents_created' => $parents_created,
	), $redirect_base ) );
	exit;
} );

// 8. Handle Saving Backup Schedule Settings.
add_action( 'admin_post_wprm_free_save_backup_schedule', function() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Unauthorized.' );
	}
	check_admin_referer( 'wprm_free_schedule_nonce', 'wprm_schedule_nonce' );

	$enabled   = ! empty( $_POST['backup_enabled'] ) ? 1 : 0;
	$frequency = isset( $_POST['backup_frequency'] ) && in_array( $_POST['backup_frequency'], array( 'daily', 'twicedaily', 'weekly' ), true )
		? sanitize_text_field( wp_unslash( $_POST['backup_frequency'] ) )
		: 'daily';
	$keep      = isset( $_POST['backup_keep'] ) ? max( 1, min( 100, (int) $_POST['backup_keep'] ) ) : 10;
	$email     = isset( $_POST['backup_email'] ) ? sanitize_email( wp_unslash( $_POST['backup_email'] ) ) : '';

	update_option( WPRM_FREE_BACKUP_OPTION, array(
		'enabled'   => $enabled,
		'frequency' => $frequency,
		'keep'      => $keep,
		'email'     => $email,
	) );

	wp_clear_scheduled_hook( WPRM_FREE_BACKUP_CRON_HOOK );
	if ( $enabled ) {
		wp_schedule_event( time() + 60, $frequency, WPRM_FREE_BACKUP_CRON_HOOK );
	}

	wp_safe_redirect( add_query_arg( 'wprm_notice', 'schedule_saved', admin_url( 'tools.php?page=wprm-free-json-export' ) ) );
	exit;
} );

// 9. Handle "Run Server Backup Now" Button.
add_action( 'admin_post_wprm_free_run_backup_now', function() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Unauthorized.' );
	}
	check_admin_referer( 'wprm_free_run_now_nonce', 'wprm_run_now_nonce' );

	$result = wprm_free_run_scheduled_backup();
	$notice = $result ? 'backup_now_ok' : 'error';

	wp_safe_redirect( add_query_arg( array(
		'wprm_notice' => $notice,
		'msg'         => $result ? '' : rawurlencode( 'Failed to write backup file to uploads directory.' ),
	), admin_url( 'tools.php?page=wprm-free-json-export' ) ) );
	exit;
} );

// 10. Handle Downloading or Deleting a Saved Server Backup.
add_action( 'admin_post_wprm_free_download_saved_backup', function() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Unauthorized.' );
	}
	$file = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
	check_admin_referer( 'wprm_dl_backup_' . $file );

	$filepath = trailingslashit( wprm_free_get_backup_dir() ) . $file;
	if ( ! $file || ! file_exists( $filepath ) ) {
		wp_die( 'Backup file not found.' );
	}

	nocache_headers();
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="' . $file . '"' );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
	readfile( $filepath );
	exit;
} );

add_action( 'admin_post_wprm_free_delete_saved_backup', function() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Unauthorized.' );
	}
	$file = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
	check_admin_referer( 'wprm_del_backup_' . $file );

	$filepath = trailingslashit( wprm_free_get_backup_dir() ) . $file;
	if ( $file && file_exists( $filepath ) ) {
		wp_delete_file( $filepath );
	}

	wp_safe_redirect( add_query_arg( 'wprm_notice', 'backup_deleted', admin_url( 'tools.php?page=wprm-free-json-export' ) ) );
	exit;
} );

// Helper: Resolve or recreate a recipe's parent post and update embedded recipe IDs.
function wprm_free_resolve_or_create_parent_post( $parent_data, $parent_mode, $old_recipe_id, $new_recipe_id, &$recreated_map, &$linked_count, &$created_count ) {
	$orig_id     = ! empty( $parent_data['ID'] ) ? (int) $parent_data['ID'] : 0;
	$post_slug   = ! empty( $parent_data['post_name'] ) ? sanitize_title( $parent_data['post_name'] ) : '';
	$post_type   = ! empty( $parent_data['post_type'] ) && post_type_exists( $parent_data['post_type'] ) ? $parent_data['post_type'] : 'post';
	$target_post = null;

	// 1. Check if we already recreated this parent post earlier in the same import batch.
	if ( $orig_id > 0 && isset( $recreated_map[ $orig_id ] ) ) {
		$target_post = get_post( $recreated_map[ $orig_id ] );
	}

	// 2. Try matching by exact original ID (if post type and slug/title align).
	if ( ! $target_post && $orig_id > 0 ) {
		$candidate = get_post( $orig_id );
		if ( $candidate && $candidate->post_type === $post_type && 'trash' !== $candidate->post_status ) {
			if ( empty( $post_slug ) || $candidate->post_name === $post_slug ) {
				$target_post = $candidate;
			}
		}
	}

	// 3. Try matching by post slug (post_name).
	if ( ! $target_post && ! empty( $post_slug ) ) {
		$found = get_posts( array(
			'name'           => $post_slug,
			'post_type'      => $post_type,
			'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
			'posts_per_page' => 1,
		) );
		if ( ! empty( $found ) ) {
			$target_post = $found[0];
		}
	}

	// 4. If found, link it (and update recipe ID inside post content if recipe ID changed).
	if ( $target_post ) {
		if ( $old_recipe_id > 0 && $old_recipe_id !== $new_recipe_id ) {
			$updated_content = wprm_free_replace_recipe_id_in_content( $target_post->post_content, $old_recipe_id, $new_recipe_id );
			if ( $updated_content !== $target_post->post_content ) {
				wp_update_post( array(
					'ID'           => $target_post->ID,
					'post_content' => $updated_content,
				) );
			}
		}
		$linked_count++;
		return (int) $target_post->ID;
	}

	// 5. Not found: recreate the parent post if allowed by user's selected mode.
	if ( 'link_or_create' === $parent_mode ) {
		$content = isset( $parent_data['post_content'] ) ? $parent_data['post_content'] : '';
		if ( $old_recipe_id > 0 && $old_recipe_id !== $new_recipe_id ) {
			$content = wprm_free_replace_recipe_id_in_content( $content, $old_recipe_id, $new_recipe_id );
		}

		$new_post_id = wp_insert_post( array(
			'post_title'   => ! empty( $parent_data['post_title'] ) ? wp_strip_all_tags( $parent_data['post_title'] ) : 'Imported Recipe Post',
			'post_name'    => $post_slug,
			'post_content' => $content,
			'post_status'  => ! empty( $parent_data['post_status'] ) ? $parent_data['post_status'] : 'draft',
			'post_type'    => $post_type,
			'post_date'    => ! empty( $parent_data['post_date'] ) ? $parent_data['post_date'] : current_time( 'mysql' ),
		), true );

		if ( ! is_wp_error( $new_post_id ) && $new_post_id > 0 ) {
			if ( $orig_id > 0 ) {
				$recreated_map[ $orig_id ] = (int) $new_post_id;
			}
			$created_count++;
			return (int) $new_post_id;
		}
	}

	return 0;
}

// Helper: Swap old recipe ID to new recipe ID inside WPRM shortcodes and Gutenberg blocks.
function wprm_free_replace_recipe_id_in_content( $content, $old_id, $new_id ) {
	if ( empty( $content ) || $old_id === $new_id ) {
		return $content;
	}

	// Replace Gutenberg block JSON attribute: <!-- wp:wp-recipe-maker/recipe {"id":123} -->
	$content = preg_replace(
		'/(<!--\s*wp:wp-recipe-maker\/recipe\s+\{[^}]*"id"\s*:\s*)' . preg_quote( (string) $old_id, '/' ) . '(\b)/',
		'${1}' . $new_id . '${2}',
		$content
	);

	// Replace classic shortcode: [wprm-recipe id="123"]
	$content = preg_replace(
		'/(\[wprm-recipe[^\]]*\bid\s*=\s*["\']?)' . preg_quote( (string) $old_id, '/' ) . '(["\'\s\]])/i',
		'${1}' . $new_id . '${2}',
		$content
	);

	return $content;
}

// Helper: Match local attachment or optionally sideload image from URL.
function wprm_free_resolve_image_id( $recipe_data, $id_key, $url_key, $sideload ) {
	$image_id  = ! empty( $recipe_data[ $id_key ] ) ? (int) $recipe_data[ $id_key ] : 0;
	$image_url = ! empty( $recipe_data[ $url_key ] ) ? esc_url_raw( $recipe_data[ $url_key ] ) : '';

	if ( $image_id > 0 && 'attachment' === get_post_type( $image_id ) ) {
		return $image_id;
	}

	if ( $image_url ) {
		$found_id = attachment_url_to_postid( $image_url );
		if ( $found_id > 0 ) {
			return (int) $found_id;
		}

		if ( $sideload ) {
			$sideloaded_id = media_sideload_image( $image_url, 0, null, 'id' );
			if ( ! is_wp_error( $sideloaded_id ) ) {
				return (int) $sideloaded_id;
			}
		}
	}

	return 0;
}
