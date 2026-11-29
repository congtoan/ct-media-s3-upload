<?php
/**
 * Dashboard page "Media S3 Buckets": list, add, edit, enable/disable, delete buckets.
 * A bucket can only be saved after a successful connection test (re-run on the server at save time).
 *
 * Multisite: Network Admin → Settings (capability manage_network_options).
 * Single site: Settings (capability manage_options).
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CT_Media_S3_Admin {
	const SLUG  = 'ct-media-s3-buckets';
	const NONCE = 'ct_media_s3_admin';

	private $hook      = '';
	private $site_hook = '';

	public function __construct() {
		if ( is_multisite() ) {
			add_action( 'network_admin_menu', [ $this, 'menu' ] );
			// Read-only view in each site's Settings menu.
			add_action( 'admin_menu', [ $this, 'site_menu' ] );
		} else {
			add_action( 'admin_menu', [ $this, 'menu' ] );
		}
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( CT_MEDIA_S3_FILE ), [ $this, 'action_links' ] );

		foreach ( [ 'test', 'save', 'toggle', 'delete' ] as $a ) {
			add_action( 'wp_ajax_ct_media_s3_' . $a, [ $this, 'ajax_' . $a ] );
		}
	}

	public static function capability() {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	public static function page_url() {
		return is_multisite()
			? network_admin_url( 'settings.php?page=' . self::SLUG )
			: admin_url( 'options-general.php?page=' . self::SLUG );
	}

	public function menu() {
		$title      = __( 'Media S3 Buckets', 'ct-media-s3-upload' );
		$parent     = is_multisite() ? 'settings.php' : 'options-general.php';
		$this->hook = add_submenu_page( $parent, $title, $title, self::capability(), self::SLUG, [ $this, 'render' ] );
	}

	/** Multisite: read-only page under each site's Settings. */
	public function site_menu() {
		$title           = __( 'Media S3 Buckets', 'ct-media-s3-upload' );
		$this->site_hook = add_options_page( $title, $title, 'manage_options', self::SLUG, [ $this, 'render_site' ] );
	}

	public function action_links( $links ) {
		if ( current_user_can( self::capability() ) ) {
			$url = self::page_url();
		} elseif ( is_multisite() && current_user_can( 'manage_options' ) ) {
			$url = admin_url( 'options-general.php?page=' . self::SLUG );
		} else {
			return $links;
		}
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Buckets', 'ct-media-s3-upload' ) . '</a>' );
		return $links;
	}

	public function assets( $hook ) {
		$url = plugins_url( 'assets/', CT_MEDIA_S3_FILE );
		if ( $this->site_hook && $hook === $this->site_hook ) {
			wp_enqueue_style( 'ct-media-s3-admin', $url . 'admin.css', [], CT_MEDIA_S3_VERSION );
			return;
		}
		if ( ! $this->hook || $hook !== $this->hook ) {
			return;
		}
		wp_enqueue_style( 'ct-media-s3-admin', $url . 'admin.css', [], CT_MEDIA_S3_VERSION );
		wp_enqueue_script( 'ct-media-s3-admin', $url . 'admin.js', [ 'jquery' ], CT_MEDIA_S3_VERSION, true );
		wp_localize_script( 'ct-media-s3-admin', 'ctMediaS3', [
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::NONCE ),
			'i18n'    => [
				'addTitle'      => __( 'Add bucket', 'ct-media-s3-upload' ),
				'editTitle'     => __( 'Edit bucket', 'ct-media-s3-upload' ),
				'testing'       => __( 'Testing connection…', 'ct-media-s3-upload' ),
				'testOk'        => __( 'Connection OK. You can save this bucket.', 'ct-media-s3-upload' ),
				'testFail'      => __( 'Connection failed. Fix the settings and test again.', 'ct-media-s3-upload' ),
				'saving'        => __( 'Testing again and saving…', 'ct-media-s3-upload' ),
				'changed'       => __( 'Settings changed: test the connection again before saving.', 'ct-media-s3-upload' ),
				'secretKeep'    => __( 'Leave empty to keep the saved secret key', 'ct-media-s3-upload' ),
				'confirmDelete' => __( 'Remove this bucket from the list? Files already in the bucket are NOT deleted.', 'ct-media-s3-upload' ),
				'requestError'  => __( 'Request failed:', 'ct-media-s3-upload' ),
			],
		] );
	}

	/* ---------------------------------------------------------------------
	 * Page
	 * ------------------------------------------------------------------- */

	private static function sites() {
		if ( ! is_multisite() ) {
			return [];
		}
		$network_active = (array) get_site_option( 'active_sitewide_plugins', [] );
		$basename       = plugin_basename( CT_MEDIA_S3_FILE );
		$out            = [];
		foreach ( get_sites( [ 'number' => 500, 'deleted' => 0 ] ) as $site ) {
			$active = isset( $network_active[ $basename ] )
				|| in_array( $basename, (array) get_blog_option( $site->blog_id, 'active_plugins', [] ), true );
			$out[]  = [
				'id'     => (int) $site->blog_id,
				'name'   => get_blog_option( $site->blog_id, 'blogname' ),
				'path'   => $site->domain . $site->path,
				'active' => $active,
			];
		}
		return $out;
	}

	private static function format_time( $ts ) {
		if ( ! $ts ) {
			return '—';
		}
		/* translators: %s: human readable time difference, e.g. "5 mins" */
		return sprintf( __( '%s ago', 'ct-media-s3-upload' ), human_time_diff( $ts ) );
	}

	public function render_site() {
		$this->render( true );
	}

	/**
	 * @param bool $readonly true = site view on multisite (no forms, no actions)
	 */
	public function render( $readonly = false ) {
		if ( ! current_user_can( $readonly ? 'manage_options' : self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'ct-media-s3-upload' ) );
		}
		$this_blog = get_current_blog_id();
		$buckets = CT_Media_S3_Buckets::all();
		$status  = CT_Media_S3_Buckets::all_status();
		$sites   = self::sites();
		$names   = [];
		foreach ( $sites as $s ) {
			$names[ $s['id'] ] = $s['path'];
		}
		$mc = CT_Media_S3_Buckets::media_cloud_target();
		?>
		<div class="wrap ct-media-s3">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Media S3 Buckets', 'ct-media-s3-upload' ); ?></h1>
			<?php if ( ! $readonly ) : ?>
				<button type="button" class="page-title-action" id="ct-s3-add"><?php esc_html_e( 'Add bucket', 'ct-media-s3-upload' ); ?></button>
			<?php elseif ( current_user_can( 'manage_network_options' ) ) : ?>
				<a class="page-title-action" href="<?php echo esc_url( network_admin_url( 'settings.php?page=' . self::SLUG ) ); ?>"><?php esc_html_e( 'Edit in Network Admin', 'ct-media-s3-upload' ); ?></a>
			<?php endif; ?>
			<hr class="wp-header-end">

			<?php if ( $readonly ) : ?>
				<div class="notice notice-info inline">
					<p>
						<?php esc_html_e( 'Read-only view. Buckets are shared by all sites of the network and are managed by network administrators.', 'ct-media-s3-upload' ); ?>
						<?php if ( current_user_can( 'manage_network_options' ) ) : ?>
							<a href="<?php echo esc_url( network_admin_url( 'settings.php?page=' . self::SLUG ) ); ?>"><?php esc_html_e( 'Add or edit buckets in Network Admin → Settings → Media S3 Buckets', 'ct-media-s3-upload' ); ?></a>
						<?php endif; ?>
					</p>
				</div>
			<?php endif; ?>

			<p class="description">
				<?php esc_html_e( 'Every new upload (original file + all thumbnail sizes) is copied to each enabled bucket, using the same path as inside wp-content/uploads (plus the bucket prefix, if any). Overwriting a file uploads it again; deleting an attachment deletes its files in the buckets that have "Delete objects" on. Media uploaded earlier is not copied.', 'ct-media-s3-upload' ); ?>
			</p>
			<?php if ( $mc ) : ?>
				<p class="description">
					<?php
					/* translators: 1: bucket name, 2: endpoint */
					printf( esc_html__( 'Media Cloud uploads to %1$s at %2$s itself; do not add that bucket here.', 'ct-media-s3-upload' ), '<code>' . esc_html( $mc['bucket'] ) . '</code>', '<code>' . esc_html( $mc['endpoint'] ) . '</code>' );
					?>
				</p>
			<?php endif; ?>

			<table class="widefat striped ct-s3-table">
				<thead>
				<tr>
					<th><?php esc_html_e( 'Name', 'ct-media-s3-upload' ); ?></th>
					<th><?php esc_html_e( 'Endpoint / bucket', 'ct-media-s3-upload' ); ?></th>
					<th><?php esc_html_e( 'Prefix', 'ct-media-s3-upload' ); ?></th>
					<?php if ( is_multisite() ) : ?>
						<th><?php esc_html_e( 'Sites', 'ct-media-s3-upload' ); ?></th>
					<?php endif; ?>
					<th><?php esc_html_e( 'Status', 'ct-media-s3-upload' ); ?></th>
					<th><?php esc_html_e( 'Last activity', 'ct-media-s3-upload' ); ?></th>
					<?php if ( ! $readonly ) : ?>
						<th><?php esc_html_e( 'Actions', 'ct-media-s3-upload' ); ?></th>
					<?php endif; ?>
				</tr>
				</thead>
				<tbody>
				<?php if ( ! $buckets ) : ?>
					<tr><td colspan="7"><?php echo $readonly ? esc_html__( 'No bucket yet.', 'ct-media-s3-upload' ) : esc_html__( 'No bucket yet. Click "Add bucket".', 'ct-media-s3-upload' ); ?></td></tr>
				<?php endif; ?>
				<?php
				foreach ( $buckets as $id => $b ) :
					$st         = isset( $status[ $id ] ) ? $status[ $id ] : [];
					$decrypt_ok = CT_Media_S3_Crypto::decrypt( $b['secret'] ) !== false;
					$edit       = [
						'id'             => $b['id'],
						'label'          => $b['label'],
						'endpoint'       => $b['endpoint'],
						'region'         => $b['region'],
						'bucket'         => $b['bucket'],
						'access_key'     => $b['access_key'],
						'acl'            => $b['acl'],
						'path_style'     => (bool) $b['path_style'],
						'prefix'         => $b['prefix'],
						'delete_objects' => (bool) $b['delete_objects'],
						'sites'          => $b['sites'],
					];
					?>
					<tr class="<?php echo $b['enabled'] ? '' : 'ct-s3-disabled'; ?>">
						<td>
							<strong><?php echo esc_html( $b['label'] ); ?></strong>
							<?php if ( $b['source'] === 'legacy' ) : ?>
								<br><span class="description"><?php esc_html_e( 'imported from the 1.x configuration', 'ct-media-s3-upload' ); ?></span>
							<?php endif; ?>
						</td>
						<td>
							<code><?php echo esc_html( $b['endpoint'] ); ?></code><br>
							<code><?php echo esc_html( $b['bucket'] ); ?></code>
							<span class="description">· <?php echo esc_html( $b['region'] ); ?> · ACL: <?php echo esc_html( $b['acl'] !== '' ? $b['acl'] : __( 'bucket default', 'ct-media-s3-upload' ) ); ?></span>
						</td>
						<td><?php echo $b['prefix'] !== '' ? '<code>' . esc_html( $b['prefix'] ) . '/</code>' : '—'; ?></td>
						<?php if ( is_multisite() ) : ?>
							<td>
								<?php
								if ( $b['sites'] === 'all' ) {
									esc_html_e( 'All sites', 'ct-media-s3-upload' );
								} else {
									echo esc_html( implode( ', ', array_map( function ( $sid ) use ( $names ) {
										return isset( $names[ $sid ] ) ? $names[ $sid ] : '#' . $sid;
									}, (array) $b['sites'] ) ) );
								}
								if ( $readonly ) {
									$applies = $b['sites'] === 'all' || in_array( $this_blog, array_map( 'intval', (array) $b['sites'] ), true );
									echo '<br>' . ( $applies && $b['enabled']
										? '<span class="ct-s3-badge ct-s3-on">' . esc_html__( 'Used by this site', 'ct-media-s3-upload' ) . '</span>'
										: '<span class="ct-s3-badge ct-s3-off">' . esc_html__( 'Not used by this site', 'ct-media-s3-upload' ) . '</span>' );
								}
								?>
							</td>
						<?php endif; ?>
						<td>
							<?php if ( $b['enabled'] ) : ?>
								<span class="ct-s3-badge ct-s3-on"><?php esc_html_e( 'Enabled', 'ct-media-s3-upload' ); ?></span>
							<?php else : ?>
								<span class="ct-s3-badge ct-s3-off"><?php esc_html_e( 'Disabled', 'ct-media-s3-upload' ); ?></span>
							<?php endif; ?>
							<br><span class="description"><?php echo $b['delete_objects'] ? esc_html__( 'Delete objects: on', 'ct-media-s3-upload' ) : esc_html__( 'Delete objects: off', 'ct-media-s3-upload' ); ?></span>
							<?php if ( ! $decrypt_ok ) : ?>
								<br><span class="ct-s3-err"><?php echo $readonly ? esc_html__( 'Secret key cannot be decrypted', 'ct-media-s3-upload' ) : esc_html__( 'Secret key cannot be decrypted, edit and enter it again', 'ct-media-s3-upload' ); ?></span>
							<?php endif; ?>
						</td>
						<td>
							<?php esc_html_e( 'OK:', 'ct-media-s3-upload' ); ?> <?php echo esc_html( self::format_time( isset( $st['last_ok'] ) ? $st['last_ok'] : 0 ) ); ?>
							<?php if ( ! empty( $st['last_error'] ) ) : ?>
								<br><span class="ct-s3-err" title="<?php echo esc_attr( isset( $st['last_error_msg'] ) ? $st['last_error_msg'] : '' ); ?>">
									<?php esc_html_e( 'Error:', 'ct-media-s3-upload' ); ?> <?php echo esc_html( self::format_time( $st['last_error'] ) ); ?>
								</span>
							<?php endif; ?>
						</td>
						<?php if ( ! $readonly ) : ?>
						<td class="ct-s3-actions">
							<button type="button" class="button button-small ct-s3-edit" data-bucket="<?php echo esc_attr( wp_json_encode( $edit ) ); ?>"><?php esc_html_e( 'Edit', 'ct-media-s3-upload' ); ?></button>
							<button type="button" class="button button-small ct-s3-toggle" data-id="<?php echo esc_attr( $id ); ?>" data-enable="<?php echo $b['enabled'] ? '0' : '1'; ?>">
								<?php echo $b['enabled'] ? esc_html__( 'Disable', 'ct-media-s3-upload' ) : esc_html__( 'Enable', 'ct-media-s3-upload' ); ?>
							</button>
							<button type="button" class="button button-small button-link-delete ct-s3-delete" data-id="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Delete', 'ct-media-s3-upload' ); ?></button>
						</td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<?php if ( $readonly ) : ?>
		</div>
				<?php
				return;
			endif;
			?>

			<div id="ct-s3-form-wrap" class="ct-s3-card" hidden>
				<h2 id="ct-s3-form-title"><?php esc_html_e( 'Add bucket', 'ct-media-s3-upload' ); ?></h2>
				<form id="ct-s3-form" autocomplete="off">
					<input type="hidden" name="id" value="">
					<table class="form-table" role="presentation">
						<tr>
							<th><label for="ct-s3-label"><?php esc_html_e( 'Name', 'ct-media-s3-upload' ); ?></label></th>
							<td><input id="ct-s3-label" name="label" type="text" class="regular-text" placeholder="Chicago">
								<p class="description"><?php esc_html_e( 'Optional, shown in this list and in the logs.', 'ct-media-s3-upload' ); ?></p></td>
						</tr>
						<tr>
							<th><label for="ct-s3-endpoint"><?php esc_html_e( 'Endpoint', 'ct-media-s3-upload' ); ?> *</label></th>
							<td><input id="ct-s3-endpoint" name="endpoint" type="text" class="regular-text code" placeholder="https://us-ord-1.linodeobjects.com" required></td>
						</tr>
						<tr>
							<th><label for="ct-s3-region"><?php esc_html_e( 'Region', 'ct-media-s3-upload' ); ?> *</label></th>
							<td><input id="ct-s3-region" name="region" type="text" class="regular-text code" placeholder="us-ord-1" required></td>
						</tr>
						<tr>
							<th><label for="ct-s3-bucket"><?php esc_html_e( 'Bucket', 'ct-media-s3-upload' ); ?> *</label></th>
							<td><input id="ct-s3-bucket" name="bucket" type="text" class="regular-text code" placeholder="cdn.example.com" required></td>
						</tr>
						<tr>
							<th><label for="ct-s3-access"><?php esc_html_e( 'Access key', 'ct-media-s3-upload' ); ?> *</label></th>
							<td><input id="ct-s3-access" name="access_key" type="text" class="regular-text code" autocomplete="off" required></td>
						</tr>
						<tr>
							<th><label for="ct-s3-secret"><?php esc_html_e( 'Secret key', 'ct-media-s3-upload' ); ?> *</label></th>
							<td><input id="ct-s3-secret" name="secret" type="password" class="regular-text code" autocomplete="new-password">
								<p class="description"><?php esc_html_e( 'Stored encrypted. Never shown again after saving.', 'ct-media-s3-upload' ); ?></p></td>
						</tr>
						<tr>
							<th><label for="ct-s3-acl"><?php esc_html_e( 'ACL', 'ct-media-s3-upload' ); ?></label></th>
							<td><select id="ct-s3-acl" name="acl">
									<option value="public-read">public-read</option>
									<option value="private">private</option>
									<option value=""><?php esc_html_e( 'bucket default (no ACL header, e.g. Cloudflare R2)', 'ct-media-s3-upload' ); ?></option>
								</select></td>
						</tr>
						<tr>
							<th><label for="ct-s3-prefix"><?php esc_html_e( 'Prefix', 'ct-media-s3-upload' ); ?></label></th>
							<td><input id="ct-s3-prefix" name="prefix" type="text" class="regular-text code" placeholder="">
								<p class="description"><?php esc_html_e( 'Optional folder inside the bucket. Empty = same keys as wp-content/uploads (required when a CDN expects identical paths).', 'ct-media-s3-upload' ); ?></p></td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'Options', 'ct-media-s3-upload' ); ?></th>
							<td>
								<label><input name="path_style" type="checkbox" value="1" checked> <?php esc_html_e( 'Path-style endpoint (Linode, MinIO…)', 'ct-media-s3-upload' ); ?></label><br>
								<label><input name="delete_objects" type="checkbox" value="1" checked> <?php esc_html_e( 'Delete objects in this bucket when an attachment is deleted', 'ct-media-s3-upload' ); ?></label>
							</td>
						</tr>
						<?php if ( is_multisite() ) : ?>
							<tr>
								<th><?php esc_html_e( 'Sites', 'ct-media-s3-upload' ); ?></th>
								<td>
									<label><input type="radio" name="sites_mode" value="all" checked> <?php esc_html_e( 'All sites', 'ct-media-s3-upload' ); ?></label><br>
									<label><input type="radio" name="sites_mode" value="selected"> <?php esc_html_e( 'Only these sites:', 'ct-media-s3-upload' ); ?></label>
									<div class="ct-s3-sites">
										<?php foreach ( $sites as $s ) : ?>
											<label><input type="checkbox" name="sites[]" value="<?php echo (int) $s['id']; ?>">
												<?php echo esc_html( $s['path'] . ' — ' . $s['name'] ); ?>
												<?php if ( ! $s['active'] ) : ?>
													<em class="description">(<?php esc_html_e( 'plugin not active on this site', 'ct-media-s3-upload' ); ?>)</em>
												<?php endif; ?>
											</label><br>
										<?php endforeach; ?>
									</div>
									<p class="description"><?php esc_html_e( 'The plugin must also be active on a site for its uploads to be copied.', 'ct-media-s3-upload' ); ?></p>
								</td>
							</tr>
						<?php endif; ?>
					</table>

					<div id="ct-s3-result" class="ct-s3-result" hidden></div>

					<p class="submit">
						<button type="button" class="button" id="ct-s3-test"><?php esc_html_e( 'Test connection', 'ct-media-s3-upload' ); ?></button>
						<button type="submit" class="button button-primary" id="ct-s3-save" disabled><?php esc_html_e( 'Save bucket', 'ct-media-s3-upload' ); ?></button>
						<button type="button" class="button-link" id="ct-s3-cancel"><?php esc_html_e( 'Cancel', 'ct-media-s3-upload' ); ?></button>
					</p>
					<p class="description"><?php esc_html_e( 'The test checks access to the bucket, writes a small file in .ct-media-s3-test/ and deletes it. Save is enabled only after a successful test.', 'ct-media-s3-upload' ); ?></p>
				</form>
			</div>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * AJAX
	 * ------------------------------------------------------------------- */

	private function guard() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'ct-media-s3-upload' ) ], 403 );
		}
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed. Reload the page.', 'ct-media-s3-upload' ) ], 403 );
		}
	}

	/** @return array|null existing bucket when editing; sends an error if the id is unknown */
	private function existing_from_request() {
		$id = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		if ( $id === '' ) {
			return null;
		}
		$b = CT_Media_S3_Buckets::get( $id );
		if ( ! $b ) {
			wp_send_json_error( [ 'message' => __( 'Bucket not found. Reload the page.', 'ct-media-s3-upload' ) ] );
		}
		return $b;
	}

	private function bucket_from_request() {
		$existing = $this->existing_from_request();
		$b        = CT_Media_S3_Buckets::from_input( wp_unslash( $_POST ), $existing ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( is_wp_error( $b ) ) {
			wp_send_json_error( [ 'message' => $b->get_error_message() ] );
		}
		return $b;
	}

	public function ajax_test() {
		$this->guard();
		$b = $this->bucket_from_request();
		wp_send_json_success( CT_Media_S3_Buckets::test( $b ) );
	}

	public function ajax_save() {
		$this->guard();
		$b      = $this->bucket_from_request();
		$result = CT_Media_S3_Buckets::test( $b );
		if ( ! $result['ok'] ) {
			wp_send_json_error( [ 'message' => __( 'Connection test failed, bucket not saved.', 'ct-media-s3-upload' ), 'test' => $result ] );
		}
		CT_Media_S3_Buckets::put( CT_Media_S3_Buckets::prepare_for_storage( $b ) );
		wp_send_json_success( [ 'test' => $result ] );
	}

	public function ajax_toggle() {
		$this->guard();
		$b = $this->existing_from_request();
		if ( ! $b ) {
			wp_send_json_error( [ 'message' => __( 'Bucket not found. Reload the page.', 'ct-media-s3-upload' ) ] );
		}
		$b['enabled'] = ! empty( $_POST['enable'] ) && $_POST['enable'] === '1';
		$b['updated'] = time();
		CT_Media_S3_Buckets::put( $b );
		wp_send_json_success();
	}

	public function ajax_delete() {
		$this->guard();
		$b = $this->existing_from_request();
		if ( ! $b ) {
			wp_send_json_error( [ 'message' => __( 'Bucket not found. Reload the page.', 'ct-media-s3-upload' ) ] );
		}
		CT_Media_S3_Buckets::delete( $b['id'] );
		wp_send_json_success();
	}
}
