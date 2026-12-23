<?php
/*
	Plugin Name: PDF Thumbnail Generator
	Plugin URI: https://wp-speedup.eu
	Description: Generates thumbnail for PDF files
	Version: 1.6
	Requires at least: 5.5
	Requires PHP: 5.6
	Author: KubiQ
	Author URI: https://kubiq.sk
	License: GPLv2 or later
	License URI: http://www.gnu.org/licenses/gpl-2.0.html
	Text Domain: pdf-thumbnail-generator
	Domain Path: /languages
*/

defined('ABSPATH') || exit;

if( ! class_exists('pdf_thumbnail_generator') ){
	class pdf_thumbnail_generator{
		public $settings;

		function __construct(){
			add_action( 'admin_menu', array( $this, 'plugin_menu_link' ) );
			add_action( 'init', array( $this, 'plugin_init' ) );
			add_action( 'add_attachment', array( $this, 'generate_thumbnail' ), 11, 1 );
			add_action( 'delete_attachment', array( $this, 'delete' ) );
			add_action( 'wp_ajax_pdf_thumbnail_generate', array( $this, 'ajax_generate' ) );
			add_action( 'wp_ajax_pdf_thumbnail_regenerate', array( $this, 'ajax_regenerate' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'admin_enqueue_scripts' ) );
			add_action( 'wp_enqueue_media', array( $this, 'enqueue_regenerate_script' ) );
			add_filter( 'media_row_actions', array( $this, 'media_row_actions' ), 10, 2 );
			add_filter( 'attachment_fields_to_edit', array( $this, 'attachment_fields_to_edit' ), 10, 2 );
			add_filter( 'wp_mime_type_icon', array( $this, 'wp_mime_type_icon' ), 10, 3 );
			add_filter( 'wp_get_attachment_image_src', array( $this, 'wp_get_attachment_image_src' ), 10, 4 );

			add_shortcode( 'pdf_thumbnail', function( $atts ){
				if( empty( $atts['id'] ) ) return '';

				return get_pdf_thumbnail_image( intval( $atts['id'] ) );
			});

			add_shortcode( 'pdf_thumbnail_url', function( $atts ){
				if( empty( $atts['id'] ) ) return '';

				return esc_url( $this->get_url( intval( $atts['id'] ) ) );
			});

			add_shortcode( 'pdf_clickable_thumbnail', function( $atts ){
				if( empty( $atts['id'] ) ) return '';

				$pdf_id = intval( $atts['id'] );
				$image = get_pdf_thumbnail_image( $pdf_id );
				if( ! $image ) return '';

				return '<a href="' . esc_url( wp_get_attachment_url( $pdf_id ) ) . '" target="_blank" rel="noopener">' . $image . '</a>';
			});
		}

		function activate(){
			$error = $this->get_server_error();
			if( $error ){
				echo esc_html( $error );
				exit;
			}
		}

		function get_server_error(){
			if( ! extension_loaded('imagick') || ! class_exists('Imagick') ){
				return __( 'Imagick is missing on your server. PDF Thumbnail Generator can not work without it.', 'pdf-thumbnail-generator' );
			}
			if( ! Imagick::queryFormats('PDF') ){
				return __( 'Imagick on your server does not support PDF files. PDF Thumbnail Generator can not work without it.', 'pdf-thumbnail-generator' );
			}
			return '';
		}

		function plugin_menu_link(){
			add_submenu_page(
				'options-general.php',
				__( 'PDF Thumbnails', 'pdf-thumbnail-generator' ),
				__( 'PDF Thumbnails', 'pdf-thumbnail-generator' ),
				'manage_options',
				'pdf-thumbnail-generator.php',
				array( $this, 'admin_options_page' )
			);
			add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'filter_plugin_actions' ), 10, 2 );
		}

		function filter_plugin_actions( $links, $file ){
			array_unshift( $links, '<a href="' . esc_url( $this->get_settings_url() ) . '">' . esc_html__( 'Settings', 'pdf-thumbnail-generator' ) . '</a>' );
			return $links;
		}

		function get_settings_url(){
			return admin_url( 'options-general.php?page=pdf-thumbnail-generator.php' );
		}

		function plugin_init(){
			$this->settings = array_merge(
				array(
					'max_width' => 1024,
					'max_height' => 1024,
					'quality' => 80,
					'type' => 'png',
				),
				(array)get_option( 'pdf_thumbnail_generator_settings', array() )
			);
		}

		function get_pdfs( $only_missing = false ){
			$pdfs = get_posts( array(
				'post_type' => 'attachment',
				'post_mime_type' => 'application/pdf',
				'post_status' => 'any',
				'posts_per_page' => -1,
				'orderby' => 'ID',
				'order' => 'ASC',
				'fields' => 'ids',
			) );
			if( ! $only_missing ) return $pdfs;

			$missing = array();
			foreach( array_chunk( $pdfs, 500 ) as $chunk ){
				// load data for all files at once instead of separate queries for every file
				_prime_post_caches( $chunk, false, true );
				foreach( $chunk as $pdf_id ){
					if( ! $this->get_path( $pdf_id ) ){
						$missing[] = $pdf_id;
					}
				}
			}
			return $missing;
		}

		// thumbnails are generated one by one, so there is no timeout for a lot of files
		function ajax_generate(){
			check_ajax_referer( 'generate_pdf_thumbs' );
			if( ! current_user_can('manage_options') || empty( $_POST['pdf_id'] ) ){
				wp_send_json_error( null, 403 );
			}

			if( $this->generate_thumbnail( intval( $_POST['pdf_id'] ), ! empty( $_POST['regenerate'] ) ) ){
				wp_send_json_success();
			}
			wp_send_json_error();
		}

		function generate_page( $regenerate ){
			$pdfs = $this->get_pdfs( ! $regenerate );

			wp_register_script( 'pdf-thumbnail-generator', false, array(), '1.6', true );
			wp_enqueue_script('pdf-thumbnail-generator');
			wp_add_inline_script( 'pdf-thumbnail-generator', 'var pdfThumbnails = ' . wp_json_encode( array(
				'url' => admin_url('admin-ajax.php'),
				'nonce' => wp_create_nonce('generate_pdf_thumbs'),
				'regenerate' => $regenerate ? 1 : 0,
				'ids' => $pdfs,
				/* translators: %d: ID of the PDF file */
				'success' => __( 'New thumbnail was generated for %d', 'pdf-thumbnail-generator' ),
				/* translators: %d: ID of the PDF file */
				'error' => __( 'Thumbnail could not be generated for %d', 'pdf-thumbnail-generator' ),
			) ) . ';' . <<<'JS'

(function( data ){
	var list = document.getElementById('pdf-list'),
		done = document.getElementById('pdf-done'),
		generated = document.getElementById('pdf-generated'),
		finished = document.getElementById('pdf-finished'),
		index = 0,
		count = 0;

	function next(){
		if( index >= data.ids.length ){
			finished.style.display = '';
			return;
		}
		var id = data.ids[ index++ ],
			body = new URLSearchParams({
				action: 'pdf_thumbnail_generate',
				_ajax_nonce: data.nonce,
				pdf_id: id
			});
		if( data.regenerate ) body.append( 'regenerate', 1 );

		fetch( data.url, { method: 'POST', credentials: 'same-origin', body: body } ).then(function( response ){
			return response.json();
		}).catch(function(){
			return {};
		}).then(function( response ){
			var row = document.createElement('div');
			row.textContent = ( response.success ? data.success : data.error ).replace( '%d', id );
			if( ! response.success ) row.style.color = '#b32d2e';
			list.appendChild( row );
			if( response.success ) generated.textContent = ++count;
			done.textContent = index;
			next();
		});
	}

	next();
})( pdfThumbnails );
JS
			); ?>
			<div class="wrap">
				<h1><?php esc_html_e( 'Generating PDF thumbnails...', 'pdf-thumbnail-generator' ) ?></h1>
				<p><?php esc_html_e( 'Please keep this page open until it is finished.', 'pdf-thumbnail-generator' ) ?></p>
				<p>
					<?php esc_html_e( 'Processed files:', 'pdf-thumbnail-generator' ) ?> <strong><span id="pdf-done">0</span> / <?php echo count( $pdfs ) ?></strong><br>
					<?php esc_html_e( 'Generated thumbnails:', 'pdf-thumbnail-generator' ) ?> <strong id="pdf-generated">0</strong>
				</p>
				<p id="pdf-finished" role="status" style="display:none"><strong><?php esc_html_e( 'Finished.', 'pdf-thumbnail-generator' ) ?></strong></p>
				<div id="pdf-list"></div>
				<p><a href="<?php echo esc_url( $this->get_settings_url() ) ?>" class="button button-primary"><?php esc_html_e( 'Back to the settings', 'pdf-thumbnail-generator' ) ?></a></p>
			</div><?php
		}

		function get_regenerate_link( $pdf_id ){
			return sprintf(
				'<button type="button" class="button-link pdf-thumbnail-regenerate" data-id="%d" data-nonce="%s">%s</button> <span class="pdf-thumbnail-status" role="status"></span>',
				$pdf_id,
				esc_attr( wp_create_nonce( 'regenerate_pdf_thumb_' . $pdf_id ) ),
				$this->get_path( $pdf_id ) ? esc_html__( 'Regenerate thumbnail', 'pdf-thumbnail-generator' ) : esc_html__( 'Generate thumbnail', 'pdf-thumbnail-generator' )
			);
		}

		// Media library - list view
		function media_row_actions( $actions, $post ){
			if( $post->post_mime_type === 'application/pdf' && $post->post_status !== 'trash' && current_user_can( 'edit_post', $post->ID ) ){
				$actions['pdf_thumbnail'] = $this->get_regenerate_link( $post->ID );
			}
			return $actions;
		}

		// Media library - grid view, media popup and edit screen
		function attachment_fields_to_edit( $fields, $post ){
			if( $post->post_mime_type === 'application/pdf' && current_user_can( 'edit_post', $post->ID ) ){
				$url = $this->get_url( $post->ID );
				$fields['pdf_thumbnail'] = array(
					'label' => __( 'PDF thumbnail', 'pdf-thumbnail-generator' ),
					'input' => 'html',
					'html' => '<div class="pdf-thumbnail-field"><img src="' . esc_url( $url ) . '" alt="" style="display:' . ( $url ? 'block' : 'none' ) . ';max-width:150px;max-height:150px;margin-bottom:8px">' . $this->get_regenerate_link( $post->ID ) . '</div>',
				);
			}
			return $fields;
		}

		function ajax_regenerate(){
			$pdf_id = isset( $_POST['pdf_id'] ) ? absint( $_POST['pdf_id'] ) : 0;
			check_ajax_referer( 'regenerate_pdf_thumb_' . $pdf_id );
			if( ! $pdf_id || ! current_user_can( 'edit_post', $pdf_id ) ){
				wp_send_json_error( null, 403 );
			}

			if( $this->generate_thumbnail( $pdf_id, true ) ){
				wp_send_json_success( array( 'url' => $this->get_url( $pdf_id ) ) );
			}
			wp_send_json_error();
		}

		function admin_enqueue_scripts( $hook ){
			if( $hook === 'upload.php' || ( $hook === 'post.php' && get_post_type() === 'attachment' ) ){
				$this->enqueue_regenerate_script();
			}
		}

		function enqueue_regenerate_script(){
			if( wp_script_is( 'pdf-thumbnail-regenerate', 'registered' ) ) return;

			wp_register_script( 'pdf-thumbnail-regenerate', false, array(), '1.6', true );
			wp_enqueue_script('pdf-thumbnail-regenerate');
			wp_add_inline_script( 'pdf-thumbnail-regenerate', 'var pdfThumbnailRegenerate = ' . wp_json_encode( array(
				'url' => admin_url('admin-ajax.php'),
				'button' => __( 'Regenerate thumbnail', 'pdf-thumbnail-generator' ),
				'working' => __( 'Generating...', 'pdf-thumbnail-generator' ),
				'success' => __( 'Thumbnail was generated.', 'pdf-thumbnail-generator' ),
				'error' => __( 'Thumbnail could not be generated.', 'pdf-thumbnail-generator' ),
			) ) . ';' . <<<'JS'

document.addEventListener( 'click', function( event ){
	var data = pdfThumbnailRegenerate,
		button = event.target.closest ? event.target.closest('.pdf-thumbnail-regenerate') : null;
	if( ! button || button.getAttribute('aria-disabled') ) return;

	var status = button.parentNode.querySelector('.pdf-thumbnail-status'),
		field = button.closest('.pdf-thumbnail-field'),
		image = field ? field.querySelector('img') : null;

	button.setAttribute( 'aria-disabled', 'true' );
	status.style.color = '';
	status.textContent = data.working;

	fetch( data.url, {
		method: 'POST',
		credentials: 'same-origin',
		body: new URLSearchParams({
			action: 'pdf_thumbnail_regenerate',
			_ajax_nonce: button.dataset.nonce,
			pdf_id: button.dataset.id
		})
	}).then(function( response ){
		return response.json();
	}).catch(function(){
		return {};
	}).then(function( response ){
		button.removeAttribute('aria-disabled');
		status.textContent = response.success ? data.success : data.error;
		if( ! response.success ){
			status.style.color = '#b32d2e';
			return;
		}
		button.textContent = data.button;
		if( image && response.data.url ){
			// filename is usually the same, so browser would display the old image
			image.src = response.data.url + ( response.data.url.indexOf('?') < 0 ? '?' : '&' ) + 'time=' + Date.now();
			image.style.display = 'block';
		}
	});
});
JS
			);
		}

		function admin_options_page(){
			if( isset( $_GET['generate'] ) ){
				if( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( $_GET['_wpnonce'] ), 'generate_pdf_thumbs' ) ){
					wp_die( esc_html__( 'Security check failed', 'pdf-thumbnail-generator' ) );
				}
				$this->generate_page( $_GET['generate'] === 'all' );
			}else{
				$show_update_notice = false;
				if( isset( $_POST['plugin_sent'] ) ){
					if( check_admin_referer( 'save_these_settings', 'settings_nonce' ) ){

						$this->settings = array(
							'max_width' => isset( $_POST['max_width'] ) ? absint( $_POST['max_width'] ) : 1024,
							'max_height' => isset( $_POST['max_height'] ) ? absint( $_POST['max_height'] ) : 1024,
							'quality' => isset( $_POST['quality'] ) ? min( 100, max( 1, intval( $_POST['quality'] ) ) ) : 80,
							'type' => isset( $_POST['type'] ) && $_POST['type'] === 'jpg' ? 'jpg' : 'png',
						);

						update_option( 'pdf_thumbnail_generator_settings', $this->settings );
						$show_update_notice = true;
					}
				}
				$server_error = $this->get_server_error(); ?>
				<div class="wrap">
					<h1><?php esc_html_e( 'PDF Thumbnails', 'pdf-thumbnail-generator' ) ?></h1>
					<?php if( $show_update_notice ) echo '<div class="notice notice-success"><p>' . esc_html__( 'Settings saved.', 'pdf-thumbnail-generator' ) . '</p></div>'; ?>
					<?php if( $server_error ) echo '<div class="notice notice-error"><p>' . esc_html( $server_error ) . '</p></div>'; ?>
					<form method="post" action="<?php echo esc_url( $this->get_settings_url() ) ?>">
						<input type="hidden" name="plugin_sent" value="1">
						<?php wp_nonce_field( 'save_these_settings', 'settings_nonce' ) ?>
						<table class="form-table">
							<tr>
								<th>
									<label for="q_field_1"><?php esc_html_e( 'Max width', 'pdf-thumbnail-generator' ) ?></label> 
								</th>
								<td>
									<input type="number" min="0" name="max_width" value="<?php echo intval( $this->settings['max_width'] ) ?>" id="q_field_1"> px&emsp;<small>(<?php esc_html_e( '0 = no limit', 'pdf-thumbnail-generator' ) ?>)</small>
								</td>
							</tr>
							<tr>
								<th>
									<label for="q_field_2"><?php esc_html_e( 'Max height', 'pdf-thumbnail-generator' ) ?></label> 
								</th>
								<td>
									<input type="number" min="0" name="max_height" value="<?php echo intval( $this->settings['max_height'] ) ?>" id="q_field_2"> px&emsp;<small>(<?php esc_html_e( '0 = no limit', 'pdf-thumbnail-generator' ) ?>)</small>
								</td>
							</tr>
							<tr>
								<th>
									<label for="q_field_3"><?php esc_html_e( 'Quality', 'pdf-thumbnail-generator' ) ?></label> 
								</th>
								<td>
									<input type="number" min="1" max="100" name="quality" value="<?php echo intval( $this->settings['quality'] ) ?>" id="q_field_3"> %&emsp;<small>(1-100, <?php esc_html_e( 'only for jpg', 'pdf-thumbnail-generator' ) ?>)</small>
								</td>
							</tr>
							<tr>
								<th>
									<label><?php esc_html_e( 'Type', 'pdf-thumbnail-generator' ) ?></label> 
								</th>
								<td>
									<label>
										<input type="radio" name="type" value="png" <?php echo $this->settings['type'] == 'png' ? 'checked' : '' ?>> png
									</label>
									&emsp;
									<label>
										<input type="radio" name="type" value="jpg" <?php echo $this->settings['type'] == 'jpg' ? 'checked' : '' ?>> jpg
									</label>
								</td>
							</tr>
						</table>
						<p class="submit"><input type="submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Save', 'pdf-thumbnail-generator' ) ?>"></p>
					</form>

					<h2><?php esc_html_e( 'Generate thumbnails for already uploaded PDFs', 'pdf-thumbnail-generator' ) ?></h2>

					<p><?php esc_html_e( 'If you changed some settings, please save them firstly.', 'pdf-thumbnail-generator' ) ?></p>

					<?php $generate_url = add_query_arg( '_wpnonce', wp_create_nonce('generate_pdf_thumbs'), $this->get_settings_url() ) ?>
					<a href="<?php echo esc_url( add_query_arg( 'generate', 'missing', $generate_url ) ) ?>" class="button button-primary">
						<?php esc_html_e( 'Generate missing PDF thumbnails', 'pdf-thumbnail-generator' ) ?>
					</a>
					&emsp;
					<a href="<?php echo esc_url( add_query_arg( 'generate', 'all', $generate_url ) ) ?>" class="button button-primary">
						<?php esc_html_e( 'Regenerate all PDF thumbnails', 'pdf-thumbnail-generator' ) ?>
					</a>
				</div><?php
			}
		}

		// returns true only when new thumbnail was generated
		function generate_thumbnail( $pdf_id, $regenerate = false ){
			if( get_post_mime_type( $pdf_id ) !== 'application/pdf' ) return false;

			$old_path = $this->get_path( $pdf_id );
			if( $old_path && ! $regenerate ) return false;

			$filepath = get_attached_file( $pdf_id );
			if( ! $filepath || $this->get_server_error() || ! $this->is_pdf_file( $filepath ) ) return false;

			if( function_exists('set_time_limit') ){
				// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- big PDF files can take a long time
				set_time_limit( 0 );
			}

			$max_width = apply_filters( 'pdf_thumbnail_max_width', $this->settings['max_width'], $pdf_id );
			$max_width = max( 0, intval( $max_width ) );
			$max_height = apply_filters( 'pdf_thumbnail_max_height', $this->settings['max_height'], $pdf_id );
			$max_height = max( 0, intval( $max_height ) );
			if( ! $max_width && ! $max_height ){
				$max_width = $max_height = 1024;
			}
			$quality = apply_filters( 'pdf_thumbnail_quality', $this->settings['quality'], $pdf_id );
			$quality = min( 100, max( 1, intval( $quality ) ) );
			$type = apply_filters( 'pdf_thumbnail_type', $this->settings['type'], $pdf_id );
			$type = $type == 'jpg' ? 'jpg' : 'png';

			$page_number = apply_filters( 'pdf_thumbnail_page_number', 0, $pdf_id );
			$page_number = max( 0, intval( $page_number ) );

			$resolution = ceil( max( $max_height, $max_width ) * 0.16 );

			$bgcolor = apply_filters( 'pdf_thumbnail_bgcolor', 'white', $pdf_id );

			// only visible part of the page, same as in PDF readers
			$use_cropbox = (bool)apply_filters( 'pdf_thumbnail_use_cropbox', true, $pdf_id );

			$directory = dirname( $filepath );
			$temp_path = $directory . '/' . wp_unique_filename( $directory, 'pdf-thumbnail-' . $pdf_id . '-' . strtolower( wp_generate_password( 12, false ) ) . '.' . $type );

			try{
				$imagick = $this->read_page( $filepath, $page_number, $resolution, $use_cropbox );
				// without best fit, when one of the sizes is not limited
				$imagick->scaleImage( $max_width, $max_height, $max_width && $max_height );
				$imagick->setImageBackgroundColor( $bgcolor );
				$imagick->setImageAlphaChannel( defined('Imagick::ALPHACHANNEL_REMOVE') ? Imagick::ALPHACHANNEL_REMOVE : 11 );
				$imagick->setImageFormat( $type );
				if( $type === 'jpg' ){
					$imagick->setImageCompressionQuality( $quality );
				}
				$filtered = apply_filters( 'pdf_thumbnail_imagick', $imagick, $pdf_id );
				if( $filtered instanceof Imagick ){
					$imagick = $filtered;
				}
				$imagick->stripImage();
				$imagick->writeImage( $temp_path );
				$imagick->clear();
			}catch( Exception $err ){
				return $this->generating_failed( $err, $temp_path );
			}catch( Throwable $err ){
				return $this->generating_failed( $err, $temp_path );
			}

			// old thumbnail is deleted only when the new one is ready
			if( $old_path ){
				wp_delete_file( $old_path );
			}

			$new_filename = sanitize_file_name( wp_basename( $filepath ) . '.' . $type );
			$new_filename = wp_unique_filename( $directory, $new_filename );
			$filtered_filename = apply_filters( 'pdf_thumbnail_filename', $new_filename, $pdf_id );
			if( $filtered_filename && $filtered_filename !== $new_filename && validate_file( $filtered_filename ) === 0 ){
				// filename from the filter can already belong to another file
				$subdirectory = dirname( $filtered_filename );
				$subdirectory = $subdirectory === '.' ? '' : trailingslashit( $subdirectory );
				$new_filename = $subdirectory . wp_unique_filename( $directory . '/' . $subdirectory, wp_basename( $filtered_filename ) );
			}
			$new_filepath = $directory . '/' . $new_filename;

			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- WP_Filesystem is not available on frontend
			if( ! rename( $temp_path, $new_filepath ) ){
				wp_delete_file( $temp_path );
				return false;
			}

			update_post_meta( $pdf_id, '_pdf_thumbnail', $new_filename );
			do_action( 'pdf_thumbnail_generated', $new_filepath, $pdf_id );

			return true;
		}

		function generating_failed( $err, $temp_path ){
			if( file_exists( $temp_path ) ){
				wp_delete_file( $temp_path );
			}
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the only way to find out why it failed
			error_log( 'PDF Thumbnail Generator: ' . $err->getMessage() );
			return false;
		}

		// Imagick can run also other formats (e.g. SVG or PostScript) that are only renamed to .pdf
		function is_pdf_file( $filepath ){
			return is_readable( $filepath ) && file_get_contents( $filepath, false, null, 0, 5 ) === '%PDF-';
		}

		function read_page( $filepath, $page_number, $resolution, $use_cropbox ){
			$source = 'pdf:' . $filepath . '[' . $page_number . ']';
			try{
				return $this->read_page_box( $source, $resolution, $use_cropbox );
			}catch( ImagickException $err ){
				// crop box can fail for some files
				if( ! $use_cropbox ) throw $err;
				return $this->read_page_box( $source, $resolution, false );
			}
		}

		function read_page_box( $source, $resolution, $use_cropbox ){
			// find out the page size from a small preview
			$imagick = $this->read_source( $source, 36, $use_cropbox );
			$page_size = max( 1, $imagick->getImageWidth(), $imagick->getImageHeight() ) * 72 / 36;
			$imagick->clear();

			// render every page as big as A4 (842pt), big posters would need too much memory and small pages would be blurry
			return $this->read_source( $source, $resolution * 842 / $page_size, $use_cropbox );
		}

		function read_source( $source, $resolution, $use_cropbox ){
			$imagick = new Imagick();
			$imagick->setResolution( $resolution, $resolution );
			$imagick->setOption( 'pdf:use-cropbox', $use_cropbox ? 'true' : 'false' );
			$imagick->readImage( $source );
			return $imagick;
		}

		function wp_mime_type_icon( $icon, $mime, $pdf_id ){
			if( $mime === 'application/pdf' && $pdf_id ){
				$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
				if( strpos( $request_uri, '/wp-admin/upload.php' ) === false ){
					$thumbnail_url = $this->get_url( $pdf_id );
					if( $thumbnail_url ){
						return $thumbnail_url;
					}
				}
			}
			return $icon;
		}

		// WordPress is looking for the icon size only in its own directory, so it can't find our thumbnail
		function wp_get_attachment_image_src( $image, $pdf_id, $size, $icon ){
			if( ! $image && $icon && $pdf_id ){
				$thumbnail = get_pdf_thumbnail_image_src( $pdf_id );
				if( $thumbnail ){
					list( $width, $height ) = image_constrain_size_for_editor( $thumbnail[1], $thumbnail[2], $size );
					return array( $thumbnail[0], $width, $height, false );
				}
			}
			return $image;
		}

		function delete( $pdf_id ){
			$thumbnail_filepath = $this->get_path( $pdf_id );
			if( $thumbnail_filepath ){
				wp_delete_file( $thumbnail_filepath );
			}
		}

		function get_path( $pdf_id ){
			if( $pdf_id && get_post_mime_type( $pdf_id ) === 'application/pdf' ){
				$thumbnail = get_post_meta( $pdf_id, '_pdf_thumbnail', true );
				$filepath = get_attached_file( $pdf_id );
				// thumbnail can't be outside of the PDF directory
				if( $thumbnail && $filepath && validate_file( $thumbnail ) === 0 ){
					$thumbnail_filepath = dirname( $filepath ) . '/' . $thumbnail;
					if( is_file( $thumbnail_filepath ) ){
						return $thumbnail_filepath;
					}
				}
			}
			return false;
		}

		function get_url( $pdf_id ){
			if( $this->get_path( $pdf_id ) ){
				$url = wp_get_attachment_url( $pdf_id );
				$filename = wp_basename( get_attached_file( $pdf_id ) );
				$position = $url ? strrpos( $url, $filename ) : false;
				if( $position !== false ){
					return substr_replace( $url, get_post_meta( $pdf_id, '_pdf_thumbnail', true ), $position, strlen( $filename ) );
				}
			}
			return false;
		}

	}

	$pdf_thumbnail = new pdf_thumbnail_generator();
	register_activation_hook( __FILE__, array( $pdf_thumbnail, 'activate' ) );

	if( ! function_exists('get_pdf_thumbnail_url') ){
		function get_pdf_thumbnail_url( $pdf_id ){
			global $pdf_thumbnail;
			return $pdf_thumbnail->get_url( $pdf_id );
		}
	}

	if( ! function_exists('get_pdf_thumbnail_path') ){
		function get_pdf_thumbnail_path( $pdf_id ){
			global $pdf_thumbnail;
			return $pdf_thumbnail->get_path( $pdf_id );
		}
	}

	if( ! function_exists('get_pdf_thumbnail_image_src') ){
		function get_pdf_thumbnail_image_src( $pdf_id ){
			global $pdf_thumbnail;
			$thumbnail_url = $pdf_thumbnail->get_url( $pdf_id );
			if( $thumbnail_url ){
				$info = getimagesize( $pdf_thumbnail->get_path( $pdf_id ) );
				if( $info ){
					return array( $thumbnail_url, $info[0], $info[1] );
				}
			}
			return false;
		}
	}

	if( ! function_exists('get_pdf_thumbnail_image') ){
		function get_pdf_thumbnail_image( $pdf_id ){
			$thumbnail = get_pdf_thumbnail_image_src( $pdf_id );
			if( ! $thumbnail ) return '';

			$attr = array(
				'src' => $thumbnail[0],
				'class' => 'pdf-thumbnail',
				'alt' => trim( wp_strip_all_tags( get_the_title( $pdf_id ) ) ),
				'width' => $thumbnail[1],
				'height' => $thumbnail[2],
			);

			if( function_exists('wp_get_loading_optimization_attributes') ){
				// WP 6.3+
				$attr = array_merge( $attr, wp_get_loading_optimization_attributes( 'img', $attr, 'wp_get_attachment_image' ) );
			}elseif( wp_lazy_loading_enabled( 'img', 'wp_get_attachment_image' ) ){
				$attr['loading'] = 'lazy';
			}

			$attr = apply_filters( 'get_pdf_thumbnail_image_attributes', $attr, $pdf_id );

			$html = '<img';
			foreach( $attr as $name => $value ){
				if( $value === false || $value === null ) continue;
				$html .= ' ' . esc_attr( $name ) . '="' . ( $name === 'src' ? esc_url( $value ) : esc_attr( $value ) ) . '"';
			}
			return $html . '>';
		}
	}
}
